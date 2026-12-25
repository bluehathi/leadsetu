<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\SocialIdea;
use App\Models\SocialPlanProposal;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Weekly autopilot. The connected AI reads the brief and proposes posts; only approved
 * proposals reach the Content Planner.
 */
class WeeklyPlanService
{
    /** Two posts on one channel closer than this count as the same slot. */
    protected const SLOT_MINUTES = 60;

    /** A posting hour needs this many past posts before it is offered as evidence. */
    protected const MIN_SLOT_SAMPLES = 3;

    public function __construct(
        protected SocialPerformanceService $performance,
        protected SocialGrowthService $growth,
    ) {
    }

    /** Everything needed to plan the coming days, per channel. */
    public function brief(Collection $accounts, ?string $startDate, int $days): array
    {
        $tz = $this->timezone();
        $today = now($tz)->startOfDay();
        $start = $startDate ? Carbon::parse($startDate, $tz)->startOfDay() : $today;
        if ($start->lt($today)) {
            throw new InvalidArgumentException('start_date is in the past.');
        }
        $end = $start->copy()->addDays($days);

        return [
            'timezone' => $tz,
            'from' => $start->toDateString(),
            'to' => $end->copy()->subDay()->toDateString(),
            'channels' => $accounts->map(fn (SocialAccount $a) => $this->channelBrief($a, $start, $days, $end, $tz))->values()->all(),
        ];
    }

    protected function channelBrief(SocialAccount $account, Carbon $start, int $days, Carbon $end, string $tz): array
    {
        $strategy = $account->resolvedGrowthStrategy();
        $posts = $this->performance->posts(collect([$account]), 28)
            ->map(fn ($p) => array_intersect_key($p, array_flip(['content_id', 'title', 'type', 'url', 'published_at', 'views_48h', 'vs_usual_48h', 'likes', 'comments'])))
            ->whereNotNull('views_48h')->sortByDesc('views_48h')->values();

        $taken = $this->takenTimes($account->id, $start, $end);
        $open = [];
        for ($d = 0; $d < $days; $d++) {
            foreach ((array) ($strategy['best_times'] ?? []) as $time) {
                if (! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim((string) $time), $m)) {
                    continue;
                }
                $slot = $start->copy()->addDays($d)->setTime((int) $m[1], (int) $m[2]);
                if ($slot->isFuture() && ! $this->clashes($slot, $taken)) {
                    $open[] = $slot->format('Y-m-d H:i');
                }
            }
        }

        $slots = collect($this->growth->getBestPostingTimes(null, $account->id)['slots'] ?? [])
            ->filter(fn ($s) => ($s['views_sample_size'] ?? 0) >= self::MIN_SLOT_SAMPLES)
            ->take(5)
            ->map(fn ($s) => ['slot' => $s['label'], 'median_views' => $s['median_views'], 'posts' => $s['views_sample_size']])
            ->values()->all();

        return [
            'social_account_id' => $account->id,
            'channel' => $account->account_name,
            'platform' => $account->platform,
            'connected' => $account->status === 'connected',
            'strategy' => array_intersect_key($strategy, array_flip(['goal', 'cadence', 'best_times', 'content_focus', 'title_or_hook_rule'])),
            'last_7_days' => $this->performance->channelGrowth($account, 7, false),
            'best_posts_28_days' => $posts->take(3)->all(),
            'weakest_posts_28_days' => $posts->count() > 3 ? $posts->slice(3)->reverse()->take(3)->values()->all() : [],
            'proven_posting_hours' => $slots,
            'already_planned' => $taken->map(fn ($t) => ['title' => $t['title'], 'at' => $t['at']->copy()->timezone($tz)->format('Y-m-d H:i'), 'state' => $t['state']])->values()->all(),
            'open_slots' => $open,
            'drafts' => SocialContent::query()->where('social_account_id', $account->id)->where('status', 'draft')->whereNull('scheduled_at')
                ->latest('id')->limit(10)->get()
                ->map(fn ($c) => ['content_id' => $c->id, 'title' => $c->title, 'has_media' => $this->hasMedia($c)])->all(),
            'ideas' => SocialIdea::query()->where('social_account_id', $account->id)->whereIn('status', ['new', 'saved'])
                ->latest('id')->limit(10)->get(['id', 'title', 'hook', 'rationale', 'source'])
                ->map(fn ($i) => ['idea_id' => $i->id] + $i->only(['title', 'hook', 'rationale', 'source']))->all(),
        ];
    }

    /** @param array $items validated proposal rows */
    public function propose(array $items): array
    {
        $saved = [];
        $skipped = [];

        foreach ($items as $item) {
            $label = $item['title'] ?? (isset($item['content_id']) ? "content #{$item['content_id']}" : 'idea #'.($item['idea_id'] ?? '?'));
            try {
                $saved[] = $this->present($this->proposeOne($item));
            } catch (InvalidArgumentException $e) {
                $skipped[] = ['item' => $label, 'reason' => $e->getMessage()];
            }
        }

        return ['proposed' => $saved, 'skipped' => $skipped];
    }

    protected function proposeOne(array $item): SocialPlanProposal
    {
        if (count(array_filter([$item['content_id'] ?? null, $item['idea_id'] ?? null, $item['title'] ?? null])) !== 1) {
            throw new InvalidArgumentException('Give exactly one of content_id, idea_id or title.');
        }

        $at = $this->futureTime(Workspace::parseInTimezone($item['scheduled_at'], $this->timezone()));
        $content = isset($item['content_id']) ? $this->plannable(SocialContent::findOrFail($item['content_id'])) : null;
        $idea = isset($item['idea_id']) ? SocialIdea::findOrFail($item['idea_id']) : null;
        if ($idea && ! in_array($idea->status, ['new', 'saved'], true)) {
            throw new InvalidArgumentException("This idea is already {$idea->status}.");
        }

        $accountId = $content?->social_account_id ?? $item['social_account_id'] ?? $idea?->social_account_id;
        if (! $accountId) {
            throw new InvalidArgumentException('social_account_id is required.');
        }
        $account = SocialAccount::findOrFail($accountId);
        if (($item['content_type'] ?? null) === 'carousel' && $account->platform !== 'instagram') {
            throw new InvalidArgumentException('Carousels only work on Instagram.');
        }

        $pending = SocialPlanProposal::query()->where('status', 'pending');
        if (($content && (clone $pending)->where('social_content_id', $content->id)->exists())
            || ($idea && (clone $pending)->where('social_idea_id', $idea->id)->exists())) {
            throw new InvalidArgumentException('This is already in the plan.');
        }
        $this->assertFree($account->id, $at, $content?->id);

        return SocialPlanProposal::create([
            'social_account_id' => $account->id,
            'social_content_id' => $content?->id,
            'social_idea_id' => $idea?->id,
            'title' => $content?->title ?? $idea?->title ?? trim($item['title']),
            'content_type' => $content?->content_type ?? $item['content_type'] ?? null,
            'hook' => $item['hook'] ?? $idea?->hook,
            'description' => $item['description'] ?? null,
            'target_keyword' => $item['target_keyword'] ?? $idea?->target_keyword,
            'reason' => $item['reason'],
            'scheduled_at' => $at,
            'status' => 'pending',
        ]);
    }

    public function list(string $status, int $limit): array
    {
        return SocialPlanProposal::query()->with(['account', 'content'])->where('status', $status)
            ->orderBy('scheduled_at')->limit($limit)->get()
            ->map(fn ($p) => $this->present($p))->all();
    }

    /** Move approved proposals into the Content Planner. Each one succeeds or fails on its own. */
    public function approve(array $ids): array
    {
        $results = [];
        foreach (array_unique($ids) as $id) {
            try {
                $results[] = DB::transaction(fn () => $this->approveOne((int) $id));
            } catch (InvalidArgumentException $e) {
                $results[] = ['proposal_id' => (int) $id, 'result' => 'not_approved', 'reason' => $e->getMessage()];
            }
        }

        return $results;
    }

    protected function approveOne(int $id): array
    {
        $proposal = $this->claim($id, 'approved');
        $at = $this->futureTime($proposal->scheduled_at);
        $this->assertFree($proposal->social_account_id, $at, $proposal->social_content_id, $proposal->id);

        $content = match (true) {
            $proposal->social_content_id !== null => $this->plannable($proposal->content),
            $proposal->idea && in_array($proposal->idea->status, ['new', 'saved'], true) => $this->growth->convertIdeaToDraft($proposal->idea, $proposal->social_account_id),
            default => $this->growth->createDraft($proposal->social_account_id, $proposal->title),
        };

        $values = ['scheduled_at' => $at];
        if ($proposal->social_content_id === null) {
            $values += array_filter($proposal->only(['content_type', 'hook', 'description', 'target_keyword']), fn ($v) => $v !== null);
            $values += $this->growth->scoreContent(array_merge($content->toArray(), $values));
        }
        // Without media (or when linked to a story that isn't ready/published), it cannot be scheduled yet.
        $storyNotReady = $content->story_id
            && ($story = \App\Models\SocialStory::withoutGlobalScopes()->find($content->story_id))
            && ! in_array($story->production_stage, ['ready', 'published'], true);
        if ($storyNotReady) {
            throw new InvalidArgumentException("Story '{$story->title}' is currently '{$story->production_stage}'. Only 'ready' or 'published' stories can be scheduled.");
        }
        $ready = $this->hasMedia($content->fill($values));
        $content->fill(['status' => $ready ? 'scheduled' : 'draft'])->save();
        $proposal->update(['social_content_id' => $content->id]);

        return [
            'proposal_id' => $proposal->id,
            'content_id' => $content->id,
            'title' => $content->title,
            'scheduled_at' => $this->local($at),
            'result' => $ready ? 'scheduled' : 'draft_needs_media',
            'next_step' => $ready ? null : 'Attach the Drive media with update_content_plan (carousel slides and Facebook photos go in drive_media_ids) and set status to scheduled. It will not publish before that.',
        ];
    }

    public function reject(array $ids): array
    {
        $rejected = [];
        foreach (array_unique($ids) as $id) {
            try {
                $rejected[] = $this->claim((int) $id, 'rejected')->id;
            } catch (InvalidArgumentException) {
                // already decided
            }
        }

        return $rejected;
    }

    /** Atomic, so a proposal can only be decided once. */
    protected function claim(int $id, string $status): SocialPlanProposal
    {
        $claimed = SocialPlanProposal::query()->whereKey($id)->where('status', 'pending')
            ->update(['status' => $status, 'decided_at' => now()]);
        if ($claimed !== 1) {
            throw new InvalidArgumentException('No pending proposal with this ID.');
        }

        return SocialPlanProposal::with(['content', 'idea'])->findOrFail($id);
    }

    /** Whether the post has everything it needs to publish. */
    public function hasMedia(SocialContent $content): bool
    {
        if ($content->usesSlides()) {
            return $content->slidesProblem() === null;
        }

        return match ($content->platform) {
            'youtube' => ! empty($content->drive_file_id),
            'instagram' => ! empty($content->drive_file_id)
                || (! empty($content->drive_thumbnail_file_id) && ! in_array($content->content_type, ['reel', 'video', 'short'], true)),
            default => ! empty($content->drive_file_id) || ! in_array($content->content_type, ['reel', 'video', 'short'], true),
        };
    }

    protected function plannable(SocialContent $content): SocialContent
    {
        if ($content->status === 'published' || $content->isLive()) {
            throw new InvalidArgumentException('This post is already published.');
        }
        if ($content->isPublishLocked() || $content->publish_state === 'needs_review') {
            throw new InvalidArgumentException('This post is being published or waiting for review.');
        }

        return $content;
    }

    protected function futureTime(?Carbon $at): Carbon
    {
        if (! $at || $at->lte(now())) {
            throw new InvalidArgumentException('The scheduled time has passed.');
        }

        return $at;
    }

    protected function assertFree(int $accountId, Carbon $at, ?int $exceptContentId, ?int $exceptProposalId = null): void
    {
        $near = $this->takenTimes($accountId, $at->copy()->subDay(), $at->copy()->addDay(), $exceptContentId, $exceptProposalId);
        if ($clash = $near->first(fn ($t) => $this->clashes($at, collect([$t])))) {
            throw new InvalidArgumentException("Too close to '{$clash['title']}' at {$this->local($clash['at'])}.");
        }
    }

    /** Posts and pending proposals already holding a time on this channel. */
    protected function takenTimes(int $accountId, Carbon $from, Carbon $to, ?int $exceptContentId = null, ?int $exceptProposalId = null): Collection
    {
        $range = [$from->copy()->utc(), $to->copy()->utc()];

        return SocialContent::query()->where('social_account_id', $accountId)->whereIn('status', ['draft', 'scheduled'])
            ->whereBetween('scheduled_at', $range)
            ->when($exceptContentId, fn ($q) => $q->whereKeyNot($exceptContentId))
            ->get()->toBase()
            ->map(fn ($c) => ['title' => $c->title, 'at' => $c->scheduled_at, 'state' => $c->status])
            ->concat(
                SocialPlanProposal::query()->where('social_account_id', $accountId)->where('status', 'pending')
                    ->whereBetween('scheduled_at', $range)
                    ->when($exceptProposalId, fn ($q) => $q->whereKeyNot($exceptProposalId))
                    ->get()->toBase()
                    ->map(fn ($p) => ['title' => $p->title, 'at' => $p->scheduled_at, 'state' => 'awaiting approval'])
            )
            ->sortBy('at')->values();
    }

    protected function clashes(Carbon $at, Collection $taken): bool
    {
        return $taken->contains(fn ($t) => abs($t['at']->diffInMinutes($at, false)) < self::SLOT_MINUTES);
    }

    protected function present(SocialPlanProposal $p): array
    {
        return [
            'proposal_id' => $p->id,
            'channel' => $p->account?->account_name,
            'platform' => $p->account?->platform,
            'scheduled_at' => $this->local($p->scheduled_at),
            'title' => $p->title,
            'hook' => $p->hook,
            'reason' => $p->reason,
            'content_id' => $p->social_content_id,
            'idea_id' => $p->social_idea_id,
            'has_media' => $p->content ? $this->hasMedia($p->content) : false,
            'expired' => $p->status === 'pending' && $p->scheduled_at?->isPast(),
            'status' => $p->status,
        ];
    }

    protected function local(?Carbon $at): ?string
    {
        return $at?->copy()->timezone($this->timezone())->format('D d M Y, H:i');
    }

    protected function timezone(): string
    {
        return Workspace::find(WorkspaceContext::id())?->resolvedTimezone() ?? 'Asia/Kolkata';
    }
}
