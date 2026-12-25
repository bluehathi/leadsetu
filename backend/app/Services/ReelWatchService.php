<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialPostSnapshot;
use App\Models\VideoRetention;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** Compares how well Instagram Reels hold viewers, and stores retention graphs copied from Instagram. */
class ReelWatchService
{
    /** Below this many Reels, a channel's "usual" says little. */
    public const MIN_BASELINE = 5;

    /** Reels published in the last $days with watch data, newest first. */
    public function report(SocialAccount $account, int $days = 30): array
    {
        $posts = $this->posts($account);
        $rows = VideoRetention::query()
            ->where('social_account_id', $account->id)
            ->where('platform', 'instagram')
            ->where(fn ($q) => $q->whereNotNull('avg_watch_time_ms')->orWhereNotNull('reels_skip_rate')->orWhereNotNull('curve'))
            ->get()
            ->filter(fn ($r) => $posts->has($r->video_id));

        $usualSkip = $this->usual($rows->pluck('reels_skip_rate'));
        $usualSeconds = $this->usual($rows->pluck('avg_watch_time_ms')->map(fn ($ms) => $ms === null ? null : $ms / 1000));
        $usualPercent = $this->usual($rows->pluck('watch_ratio')->map(fn ($r) => $r === null ? null : $r * 100));

        $reels = $rows
            ->filter(fn ($r) => $posts[$r->video_id]['published_at']->gte(now()->subDays($days)))
            ->sortByDesc(fn ($r) => $posts[$r->video_id]['published_at']->timestamp)
            ->map(function ($r) use ($posts, $usualSkip, $usualPercent) {
                $percent = $r->watch_ratio === null ? null : round($r->watch_ratio * 100, 1);

                return [
                    'video_id' => $r->video_id,
                    'title' => $posts[$r->video_id]['title'],
                    'url' => $posts[$r->video_id]['url'],
                    'published_at' => $posts[$r->video_id]['published_at']->toIso8601String(),
                    'views' => $posts[$r->video_id]['views'],
                    'reposts' => $posts[$r->video_id]['reposts'],
                    'skip_rate_3s' => $r->reels_skip_rate,
                    'avg_watch_seconds' => $r->avg_watch_time_ms === null ? null : round($r->avg_watch_time_ms / 1000, 1),
                    'duration_seconds' => $r->duration_seconds,
                    'percent_watched' => $percent,
                    'has_retention_graph' => ! empty($r->curve),
                    'finding' => $this->finding($r->reels_skip_rate, $usualSkip, $percent, $usualPercent),
                    'measured_at' => $r->fetched_at?->toIso8601String(),
                ];
            })->values()->all();

        return [
            'social_account_id' => $account->id,
            'channel' => $account->account_name,
            'days' => $days,
            'usual' => [
                'skip_rate_3s' => $usualSkip,
                'avg_watch_seconds' => $usualSeconds,
                'percent_watched' => $usualPercent,
                'min_reels_needed' => self::MIN_BASELINE,
            ],
            'reels' => $reels,
        ];
    }

    /** @param array<array{second: int|float, percent: int|float}> $points read off Instagram's retention graph */
    public function saveCurve(SocialAccount $account, string $videoId, array $points, ?int $durationSeconds = null): void
    {
        if ($account->platform !== 'instagram') {
            throw new InvalidArgumentException('Only Instagram Reels need this. YouTube graphs are fetched automatically.');
        }
        $row = VideoRetention::query()->where('social_account_id', $account->id)->where('video_id', $videoId)->first();
        if (! $row && ! $this->posts($account)->has($videoId)) {
            throw new InvalidArgumentException('That Reel was not found on this channel. Use a video_id from get_reel_watch_report.');
        }

        $duration = $durationSeconds ?: $row?->duration_seconds;
        if (! $duration) {
            throw new InvalidArgumentException('The Reel length is not known yet. Pass duration_seconds.');
        }
        foreach (array_values($points) as $i => $point) {
            if ($i > 0 && $point['second'] <= $points[$i - 1]['second']) {
                throw new InvalidArgumentException('Points must be in time order, one per second at most.');
            }
            if ($point['second'] > $duration + 1) {
                throw new InvalidArgumentException("A point at {$point['second']}s is past the end of this {$duration}s Reel.");
            }
        }

        $row ??= new VideoRetention([
            'workspace_id' => $account->workspace_id, 'social_account_id' => $account->id,
            'platform' => 'instagram', 'video_id' => $videoId, 'second' => 0, 'elapsed_ratio' => 0,
        ]);
        $row->fill([
            'curve' => array_map(fn ($p) => ['second' => round((float) $p['second'], 1), 'percent' => round((float) $p['percent'], 1)], array_values($points)),
            'curve_saved_at' => now(),
            'duration_seconds' => $duration,
            'watch_ratio' => $row->avg_watch_time_ms !== null ? round($row->avg_watch_time_ms / 1000 / $duration, 4) : $row->watch_ratio,
        ])->save();
    }

    /** Known posts of this channel, keyed by Instagram media ID. */
    protected function posts(SocialAccount $account): Collection
    {
        $snapshots = SocialPostSnapshot::query()->where('social_account_id', $account->id)->orderBy('milestone_hours')->get()->toBase()
            ->map(fn ($s) => ['id' => $s->external_id] + $s->only(['title', 'url', 'published_at', 'views', 'reposts']));
        $cache = is_array($account->analytics_cache) ? $account->analytics_cache : [];

        return $snapshots->concat($cache['recent_items'] ?? [])
            ->filter(fn ($p) => ! empty($p['id']) && ! empty($p['published_at']))
            ->mapWithKeys(fn ($p) => [(string) $p['id'] => [
                'title' => $p['title'] ?? null,
                'url' => $p['url'] ?? null,
                'published_at' => Carbon::parse($p['published_at']),
                'views' => $p['views'] ?? null,
                'reposts' => $p['reposts'] ?? null,
            ]]);
    }

    protected function usual(Collection $values): ?float
    {
        $values = $values->filter(fn ($v) => $v !== null);

        return $values->count() >= self::MIN_BASELINE ? round((float) $values->median(), 1) : null;
    }

    protected function finding(?float $skip, ?float $usualSkip, ?float $percent, ?float $usualPercent): ?string
    {
        $skipRatio = $skip !== null && $usualSkip ? $skip / $usualSkip : null;
        $watchRatio = $percent !== null && $usualPercent ? $percent / $usualPercent : null;

        return match (true) {
            $skipRatio === null && $watchRatio === null => null,
            $skipRatio !== null && $skipRatio >= 1.15 => 'weak_opening',
            $watchRatio !== null && $watchRatio <= 0.85 => 'loses_viewers_later',
            ($skipRatio !== null && $skipRatio <= 0.85) || ($watchRatio !== null && $watchRatio >= 1.15) => 'holds_better_than_usual',
            default => 'usual',
        };
    }
}
