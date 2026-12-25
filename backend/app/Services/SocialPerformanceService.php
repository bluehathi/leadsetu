<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialAccountSnapshot;
use App\Models\SocialContent;
use App\Models\SocialPostSnapshot;
use App\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Keeps history the platforms do not: daily channel totals, and each post's numbers at fixed ages. */
class SocialPerformanceService
{
    /**
     * Milestone => how many hours late a reading may be. A later one is skipped, because it would
     * make the post look better than posts measured on time.
     */
    public const MILESTONES = [24 => 3, 48 => 3, 168 => 12];

    /** Below this many posts, a median says little. */
    public const MIN_BASELINE = 5;

    protected const LABELS = [24 => '24h', 48 => '48h', 168 => '7d'];

    /** @param array $items recent_items from a live channel sync */
    public function record(SocialAccount $account, array $items): void
    {
        $now = now();
        $timezone = Workspace::find($account->workspace_id)?->resolvedTimezone() ?? 'Asia/Kolkata';

        DB::table('social_account_snapshots')->upsert([[
            'workspace_id' => $account->workspace_id,
            'social_account_id' => $account->id,
            'recorded_on' => $now->copy()->timezone($timezone)->toDateString(),
            'followers_count' => (int) $account->followers_count,
            // For Instagram and Facebook, views_count only sums recent posts, so it is not a running total.
            'lifetime_views' => $account->platform === 'youtube' ? (int) $account->views_count : null,
            'posts_count' => (int) $account->posts_count,
            'engagement_rate' => (float) $account->engagement_rate,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['social_account_id', 'recorded_on'], ['followers_count', 'lifetime_views', 'posts_count', 'engagement_rate', 'updated_at']);

        $rows = [];
        foreach ($items as $item) {
            if (empty($item['id']) || empty($item['published_at'])) {
                continue;
            }
            $publishedAt = Carbon::parse($item['published_at'])->utc();
            $age = $publishedAt->diffInMinutes($now, false) / 60;
            foreach (self::MILESTONES as $hours => $tolerance) {
                if ($age < $hours || $age > $hours + $tolerance) {
                    continue;
                }
                $likes = (int) ($item['likes'] ?? 0);
                $comments = (int) ($item['comments'] ?? 0);
                $views = isset($item['views']) ? (int) $item['views'] : null;
                // Meta reports 0 when it has no view data for a post.
                if ($views === 0 && ($account->platform !== 'youtube' || $likes + $comments > 0)) {
                    $views = null;
                }
                $rows[] = [
                    'workspace_id' => $account->workspace_id,
                    'social_account_id' => $account->id,
                    'external_id' => (string) $item['id'],
                    'milestone_hours' => $hours,
                    'age_hours' => round($age, 1),
                    'title' => mb_substr((string) ($item['title'] ?? ''), 0, 255),
                    'type' => $item['type'] ?? null,
                    'url' => isset($item['url']) ? mb_substr((string) $item['url'], 0, 500) : null,
                    'published_at' => $publishedAt,
                    'views' => $views,
                    'likes' => $likes,
                    'comments' => $comments,
                    'reposts' => $item['reposts'] ?? null,
                    'saves' => $item['saves'] ?? null,
                    'shares' => $item['shares'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if ($rows) {
            DB::table('social_post_snapshots')->insertOrIgnore($rows); // the first reading is the closest to the milestone
        }
    }

    public function channelGrowth(SocialAccount $account, int $days, bool $withSeries = true): array
    {
        $all = SocialAccountSnapshot::query()->where('social_account_id', $account->id)->orderBy('recorded_on')->get();
        $timezone = Workspace::find($account->workspace_id)?->resolvedTimezone() ?? 'Asia/Kolkata';
        $from = now($timezone)->subDays($days)->toDateString();
        $rows = $all->filter(fn ($r) => substr((string) $r->recorded_on, 0, 10) >= $from)->values();
        $first = $rows->first();
        $last = $rows->last();
        $change = fn (string $field) => $rows->count() > 1 && $first->$field !== null && $last->$field !== null
            ? $last->$field - $first->$field
            : null;

        return [
            'social_account_id' => $account->id,
            'channel' => $account->account_name,
            'platform' => $account->platform,
            'followers_now' => (int) $account->followers_count,
            'followers_change' => $change('followers_count'),
            'lifetime_views_change' => $change('lifetime_views'),
            'measured_from' => $first ? substr((string) $first->recorded_on, 0, 10) : null,
            'measured_to' => $last ? substr((string) $last->recorded_on, 0, 10) : null,
            'tracking_since' => $all->first() ? substr((string) $all->first()->recorded_on, 0, 10) : null,
        ] + ($withSeries ? ['daily' => $rows->map(fn ($r) => [
            'date' => substr((string) $r->recorded_on, 0, 10),
            'followers' => $r->followers_count,
            'lifetime_views' => $r->lifetime_views,
        ])->all()] : []);
    }

    /** Posts published in the last $days, each compared with the channel's usual result at the same age. */
    public function posts(Collection $accounts, int $days): Collection
    {
        $names = $accounts->keyBy('id');
        $snapshots = SocialPostSnapshot::query()
            ->whereIn('social_account_id', $names->keys())
            ->where('published_at', '>=', now()->subDays(max(90, $days)))
            ->get();

        $baselines = $snapshots->whereNotNull('views')
            ->groupBy(fn ($s) => "{$s->social_account_id}|{$s->type}|{$s->milestone_hours}")
            ->map(fn ($g) => $g->count() >= self::MIN_BASELINE ? (float) $g->median('views') : null);

        $recent = $snapshots->filter(fn ($s) => $s->published_at->gte(now()->subDays($days)));
        $contentIds = SocialContent::query()
            ->with('story:id,series,labels')
            ->whereIn('social_account_id', $names->keys())
            ->where(fn ($q) => $q->whereIn('youtube_video_id', $recent->pluck('external_id'))->orWhereIn('instagram_media_id', $recent->pluck('external_id')))
            ->get(['id', 'social_account_id', 'story_id', 'youtube_video_id', 'instagram_media_id'])
            ->keyBy(fn ($c) => $c->social_account_id.'|'.($c->youtube_video_id ?: $c->instagram_media_id));

        return $recent->groupBy(fn ($s) => "{$s->social_account_id}|{$s->external_id}")
            ->map(function (Collection $rows, string $key) use ($names, $baselines, $contentIds) {
                $post = $rows->sortBy('milestone_hours')->last();
                $content = $contentIds->get($key);
                $row = [
                    'content_id' => $content?->id,
                    'story_id' => $content?->story_id,
                    'series' => $content?->story?->series,
                    'labels' => array_values($content?->story?->labels ?? []),
                    'external_id' => $post->external_id,
                    'channel' => $names[$post->social_account_id]->account_name,
                    'social_account_id' => $post->social_account_id,
                    'platform' => $names[$post->social_account_id]->platform,
                    'type' => $post->type,
                    'title' => $post->title,
                    'url' => $post->url,
                    'published_at' => $post->published_at->toIso8601String(),
                    'likes' => $post->likes,
                    'comments' => $post->comments,
                    'reposts' => $post->reposts,
                    'saves' => $post->saves,
                    'shares' => $post->shares,
                ];
                foreach (self::LABELS as $hours => $label) {
                    $views = $rows->firstWhere('milestone_hours', $hours)?->views;
                    $median = $baselines->get("{$post->social_account_id}|{$post->type}|{$hours}");
                    $row["views_{$label}"] = $views;
                    $row["vs_usual_{$label}"] = $views !== null && $median ? round($views / $median, 2) : null;
                }
                $row['views_gained_24h_to_7d'] = $row['views_24h'] !== null && $row['views_7d'] !== null
                    ? $row['views_7d'] - $row['views_24h'] : null;

                return $row;
            })->values();
    }
}
