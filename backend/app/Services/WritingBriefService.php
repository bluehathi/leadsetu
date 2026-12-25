<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\SocialKeyword;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** Collects what the connected AI needs to write titles and captions in a channel's own voice. */
class WritingBriefService
{
    /** Fewer posts than this cannot show what works and what does not. */
    protected const MIN_POSTS = 6;

    /** How each platform uses the saved fields when LeadSetu publishes. */
    protected const RULES = [
        'youtube' => 'Published as: title (max 100 characters, keep it under 70), description + hashtags (max 5000), and up to 30 tags. hook is a planning note and is not published.',
        'instagram' => 'Published as one caption: title, blank line, description, then hashtags (max 2200 characters and 30 hashtags in all). The title is the first line people see, so do not repeat it in description. tags and hook are not published.',
        'facebook' => 'Published as one text: title, blank line, description, then hashtags (use 0-5). The title is the first line people see, so do not repeat it in description. tags and hook are not published.',
    ];

    /** @param int[] $contentIds planner posts to write for */
    public function forPosts(array $contentIds): array
    {
        $contentIds = array_values(array_unique($contentIds));
        $posts = SocialContent::query()->with('account')->whereIn('id', $contentIds)->get();
        if ($missing = array_values(array_diff($contentIds, $posts->modelKeys()))) {
            throw new InvalidArgumentException('Planner post not found: '.implode(', ', $missing).'.');
        }
        [$live, $open] = $posts->toBase()->partition(fn ($p) => $p->status === 'published' || $p->isLive() || $p->isPublishLocked() || ! $p->account);

        return [
            'channels' => $open->groupBy('social_account_id')->map(fn (Collection $group) => $this->channel($group->first()->account) + [
                'posts_to_write' => $group->map(fn ($p) => [
                    'content_id' => $p->id,
                    ...$p->only(['content_type', 'title', 'hook', 'script', 'description', 'target_keyword', 'tags', 'hashtags', 'first_comment']),
                    'file_name' => $p->drive_file_name,
                    'slide_names' => array_column($p->drive_media ?? [], 'name'),
                ])->values()->all(),
            ])->values()->all(),
            'skipped' => $live->map(fn ($p) => ['content_id' => $p->id, 'title' => $p->title, 'reason' => 'Already published or being published.'])->values()->all(),
        ];
    }

    public function forChannel(SocialAccount $account): array
    {
        return ['channels' => [$this->channel($account)]];
    }

    protected function channel(SocialAccount $account): array
    {
        $cache = is_array($account->analytics_cache) ? $account->analytics_cache : [];
        $measured = collect($cache['recent_items'] ?? [])
            ->filter(fn ($p) => ($p['views'] ?? null) !== null && ! empty($p['title']))
            ->map(fn ($p) => [
                'title' => $p['title'],
                'type' => $p['type'] ?? null,
                'views' => (int) $p['views'],
                'published_at' => $p['published_at'] ?? null,
            ])
            ->sortByDesc('views')->values();
        $enough = $measured->count() >= self::MIN_POSTS;

        $strategy = $account->resolvedGrowthStrategy();

        return [
            'social_account_id' => $account->id,
            'channel' => $account->account_name,
            'platform' => $account->platform,
            'niche' => $account->niche,
            'strategy_is_only_a_default' => empty($account->growth_strategy),
            'strategy' => array_intersect_key($strategy, array_flip([
                'goal', 'content_focus', 'title_or_hook_rule', 'default_tags', 'default_hashtags', 'description_footer', 'default_first_comment',
            ])),
            'how_it_is_published' => self::RULES[$account->platform] ?? null,
            'most_viewed_recent_posts' => $measured->take($enough ? 5 : self::MIN_POSTS)->all(),
            'least_viewed_recent_posts' => $enough ? $measured->slice(5)->reverse()->take(3)->values()->all() : [],
            'past_captions' => SocialContent::query()->where('social_account_id', $account->id)->where('status', 'published')
                ->whereNotNull('description')->where('description', '!=', '')
                ->orderByDesc('views_count')->latest('published_at')->limit(3)->get()
                ->map(fn ($c) => [
                    'title' => $c->title,
                    'description' => mb_strimwidth((string) $c->description, 0, 1200, '…'),
                    'hashtags' => $c->hashtags ?? [],
                ])->all(),
            'titles_already_used' => SocialContent::query()->where('social_account_id', $account->id)
                ->latest('id')->limit(20)->pluck('title')->filter()->unique()->values()->all(),
            'keywords' => SocialKeyword::query()
                ->where(fn ($q) => $q->where('social_account_id', $account->id)
                    ->orWhere(fn ($q) => $q->whereNull('social_account_id')->whereIn('platform', [$account->platform, 'both'])))
                ->orderByDesc('overall_score')->limit(20)->get()
                ->map(fn ($k) => $k->only(['keyword', 'search_volume', 'competition_score', 'overall_score', 'trend']))->all(),
        ];
    }
}
