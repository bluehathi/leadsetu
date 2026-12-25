<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialVideoAnalytic;
use App\Models\VideoRetention;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class VideoRetentionService
{
    public function __construct(
        protected SocialOAuthSyncService $oauthSync,
    ) {
    }

    /**
     * Return DB-cached retention data, or fetch live from YouTube Analytics / Instagram Insights.
     */
    public function getVideoRetention(
        SocialAccount $account,
        string $videoId,
        bool $forceRefresh = false,
        ?int $durationHintSeconds = null
    ): array {
        if (! in_array($account->platform, ['youtube', 'instagram'], true)) {
            throw new RuntimeException('Video retention is supported only for YouTube and Instagram.');
        }

        if (! $forceRefresh) {
            $cached = VideoRetention::withoutGlobalScopes()
                ->where('social_account_id', $account->id)
                ->where('video_id', $videoId)
                ->orderBy('elapsed_ratio')
                ->get();

            if ($cached->isNotEmpty()) {
                return $this->formatResponse($account, $videoId, $cached, 'cache');
            }
        }

        $rows = match ($account->platform) {
            'instagram' => $this->fetchInstagramRetention($account, $videoId, $durationHintSeconds),
            default => $this->fetchYouTubeRetention($account, $videoId, $durationHintSeconds),
        };

        return $this->formatResponse($account, $videoId, $rows, 'live');
    }

    protected function fetchYouTubeRetention(SocialAccount $account, string $videoId, ?int $durationHintSeconds = null): Collection
    {
        $accessToken = $this->oauthSync->getFreshYouTubeToken($account);
        if (! $accessToken) {
            throw new RuntimeException('YouTube token is missing or expired. Please reconnect your channel.');
        }

        [$durationSeconds, $publishedAt] = $this->resolveYouTubeVideoMeta($account, $videoId, $accessToken, $durationHintSeconds);

        $startDate = $publishedAt
            ? $publishedAt->copy()->subDay()->toDateString()
            : now()->subDays(90)->toDateString();

        $resp = Http::withToken($accessToken)->get('https://youtubeanalytics.googleapis.com/v2/reports', [
            'ids' => 'channel==MINE',
            'startDate' => $startDate,
            'endDate' => now()->toDateString(),
            'metrics' => 'audienceWatchRatio,relativeRetentionPerformance',
            'dimensions' => 'elapsedVideoTimeRatio',
            'filters' => "video=={$videoId}",
            'sort' => 'elapsedVideoTimeRatio',
        ]);

        if ($resp->status() === 401) {
            app(SocialConnectionService::class)->markNeedsReauth($account, ucfirst($account->platform).' rejected the login.');
            throw new RuntimeException('YouTube authorization expired. Please reconnect your channel.');
        }

        if (! $resp->successful()) {
            $errMsg = $resp->json('error.message') ?: 'Failed to fetch YouTube audience retention.';
            throw new RuntimeException($errMsg);
        }

        $headers = collect($resp->json('columnHeaders', []))->pluck('name')->values()->all();
        $ratioIdx = array_search('elapsedVideoTimeRatio', $headers, true);
        $watchIdx = array_search('audienceWatchRatio', $headers, true);
        $relIdx = array_search('relativeRetentionPerformance', $headers, true);

        $now = now();
        $records = [];
        foreach ($resp->json('rows', []) as $row) {
            $ratio = $ratioIdx !== false ? (float) ($row[$ratioIdx] ?? 0) : 0.0;
            $watchRatio = $watchIdx !== false && isset($row[$watchIdx]) ? (float) $row[$watchIdx] : null;
            $relPerf = $relIdx !== false && isset($row[$relIdx]) ? (float) $row[$relIdx] : null;

            $records[] = [
                'workspace_id' => $account->workspace_id,
                'social_account_id' => $account->id,
                'platform' => 'youtube',
                'video_id' => $videoId,
                'second' => $durationSeconds > 0 ? (int) round($ratio * $durationSeconds) : (int) round($ratio * 100),
                'elapsed_ratio' => round($ratio, 4),
                'watch_ratio' => $watchRatio !== null ? round($watchRatio, 4) : null,
                'relative_performance' => $relPerf !== null ? round($relPerf, 4) : null,
                'reels_skip_rate' => null,
                'avg_watch_time_ms' => null,
                'total_watch_time_ms' => null,
                'duration_seconds' => $durationSeconds > 0 ? $durationSeconds : null,
                'fetched_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (! empty($records)) {
            DB::transaction(function () use ($account, $videoId, $records) {
                VideoRetention::withoutGlobalScopes()
                    ->where('social_account_id', $account->id)
                    ->where('video_id', $videoId)
                    ->delete();

                VideoRetention::withoutGlobalScopes()->insert($records);
            });
        }

        return VideoRetention::withoutGlobalScopes()
            ->where('social_account_id', $account->id)
            ->where('video_id', $videoId)
            ->orderBy('elapsed_ratio')
            ->get();
    }

    protected function fetchInstagramRetention(SocialAccount $account, string $mediaId, ?int $durationHintSeconds = null): Collection
    {
        if (! $account->access_token) {
            throw new RuntimeException('Instagram token is missing. Please reconnect your Instagram account.');
        }

        $version = config('services.instagram.graph_version', 'v21.0');
        $metricNames = ['reels_skip_rate', 'ig_reels_avg_watch_time', 'ig_reels_video_view_total_time'];
        $metrics = array_fill_keys($metricNames, null);

        $insightsResp = Http::get("https://graph.facebook.com/{$version}/{$mediaId}/insights", [
            'metric' => implode(',', $metricNames),
            'access_token' => $account->access_token,
        ]);

        if ($insightsResp->status() === 401) {
            app(SocialConnectionService::class)->markNeedsReauth($account, ucfirst($account->platform).' rejected the login.');
            throw new RuntimeException('Instagram authorization expired. Please reconnect your Instagram account.');
        }

        if ($insightsResp->successful()) {
            foreach ($insightsResp->json('data', []) as $m) {
                $name = $m['name'] ?? null;
                $val = $m['values'][0]['value'] ?? null;
                if ($name && array_key_exists($name, $metrics) && $val !== null) {
                    $metrics[$name] = is_numeric($val) ? (float) $val : null;
                }
            }
        } else {
            // Query each metric individually so one unsupported metric never blocks the rest.
            foreach ($metricNames as $metric) {
                $singleResp = Http::get("https://graph.facebook.com/{$version}/{$mediaId}/insights", [
                    'metric' => $metric,
                    'access_token' => $account->access_token,
                ]);
                if ($singleResp->successful()) {
                    $val = $singleResp->json('data.0.values.0.value');
                    if ($val !== null && is_numeric($val)) {
                        $metrics[$metric] = (float) $val;
                    }
                }
            }
        }

        $existing = VideoRetention::withoutGlobalScopes()
            ->where('social_account_id', $account->id)->where('video_id', $mediaId)->first();
        $durationSeconds = $existing?->duration_seconds
            ?? $this->resolveInstagramDurationSeconds($account, $mediaId, $durationHintSeconds);
        // A failed request must not wipe an earlier reading.
        $avgWatchMs = $metrics['ig_reels_avg_watch_time'] !== null ? (int) round($metrics['ig_reels_avg_watch_time']) : $existing?->avg_watch_time_ms;
        $totalWatchMs = $metrics['ig_reels_video_view_total_time'] !== null ? (int) round($metrics['ig_reels_video_view_total_time']) : $existing?->total_watch_time_ms;
        $skipRate = $metrics['reels_skip_rate'] !== null ? round($metrics['reels_skip_rate'], 2) : $existing?->reels_skip_rate;
        $completionRatio = ($durationSeconds && $durationSeconds > 0 && $avgWatchMs !== null)
            ? round(($avgWatchMs / 1000) / $durationSeconds, 4)
            : null;

        $now = now();
        VideoRetention::withoutGlobalScopes()->updateOrCreate(
            [
                'social_account_id' => $account->id,
                'video_id' => $mediaId,
                'elapsed_ratio' => 0,
            ],
            [
                'workspace_id' => $account->workspace_id,
                'platform' => 'instagram',
                'second' => 0,
                'watch_ratio' => $completionRatio,
                'relative_performance' => null,
                'reels_skip_rate' => $skipRate,
                'avg_watch_time_ms' => $avgWatchMs,
                'total_watch_time_ms' => $totalWatchMs,
                'duration_seconds' => $durationSeconds,
                'fetched_at' => $now,
            ]
        );

        return VideoRetention::withoutGlobalScopes()
            ->where('social_account_id', $account->id)
            ->where('video_id', $mediaId)
            ->orderBy('elapsed_ratio')
            ->get();
    }

    /**
     * Resolve video duration (seconds) and published_at from cached analytics or YouTube Data API.
     */
    protected function resolveYouTubeVideoMeta(
        SocialAccount $account,
        string $videoId,
        string $accessToken,
        ?int $durationHintSeconds
    ): array {
        $cached = SocialVideoAnalytic::withoutGlobalScopes()
            ->where('social_account_id', $account->id)
            ->where('external_video_id', $videoId)
            ->first();

        $duration = (int) ($durationHintSeconds ?: ($cached?->payload['video']['duration_seconds'] ?? 0));
        $publishedStr = $cached?->payload['video']['published_at'] ?? null;
        $publishedAt = $publishedStr ? Carbon::parse($publishedStr) : null;

        if ($duration > 0 && $publishedAt) {
            return [$duration, $publishedAt];
        }

        $resp = Http::withToken($accessToken)->get('https://www.googleapis.com/youtube/v3/videos', [
            'part' => 'contentDetails,snippet',
            'id' => $videoId,
        ]);

        if ($resp->successful() && ($item = $resp->json('items.0'))) {
            if ($duration <= 0) {
                $duration = $this->oauthSync->parseIsoDurationSeconds((string) ($item['contentDetails']['duration'] ?? ''));
            }
            if (! $publishedAt && ! empty($item['snippet']['publishedAt'])) {
                $publishedAt = Carbon::parse($item['snippet']['publishedAt']);
            }
        }

        return [$duration, $publishedAt];
    }

    protected function resolveInstagramDurationSeconds(SocialAccount $account, string $mediaId, ?int $durationHintSeconds): ?int
    {
        if ($durationHintSeconds && $durationHintSeconds > 0) {
            return $durationHintSeconds;
        }

        $cached = SocialVideoAnalytic::withoutGlobalScopes()
            ->where('social_account_id', $account->id)
            ->where('external_video_id', $mediaId)
            ->first();

        $duration = (int) ($cached?->payload['video']['duration_seconds'] ?? 0);

        return $duration > 0 ? $duration : $this->measureInstagramDuration($account, $mediaId);
    }

    /**
     * Measure Reels whose watch time was saved without a length, leaving their other numbers as they are.
     * Some Reels can never be measured, so each one is tried at most once a day.
     */
    public function fillMissingReelLengths(int $limit = 100): int
    {
        $accounts = SocialAccount::withoutGlobalScopes()
            ->where('platform', 'instagram')->where('status', 'connected')->whereNotNull('access_token')->get()->keyBy('id');
        $rows = VideoRetention::withoutGlobalScopes()
            ->whereIn('social_account_id', $accounts->keys())
            ->whereNull('duration_seconds')
            ->whereNotNull('avg_watch_time_ms')
            ->latest('id')
            ->lazy();

        $filled = 0;
        $tried = 0;
        foreach ($rows as $row) {
            if ($tried >= $limit) {
                break;
            }
            if (! Cache::add("reel-length-tried:{$row->id}", true, now()->addDay())) {
                continue;
            }
            $tried++;
            $seconds = $this->resolveInstagramDurationSeconds($accounts[$row->social_account_id], $row->video_id, null);
            if ($seconds) {
                $row->update(['duration_seconds' => $seconds, 'watch_ratio' => round($row->avg_watch_time_ms / 1000 / $seconds, 4)]);
                $filled++;
            }
        }

        return $filled;
    }

    /** Instagram does not report a Reel's length, so read it from the start of the video file. */
    protected function measureInstagramDuration(SocialAccount $account, string $mediaId): ?int
    {
        try {
            $version = config('services.instagram.graph_version', 'v21.0');
            $media = Http::get("https://graph.facebook.com/{$version}/{$mediaId}", [
                'fields' => 'media_type,media_url',
                'access_token' => $account->access_token,
            ]);
            // media_url is left out for Reels with licensed music.
            if ($media->json('media_type') !== 'VIDEO' || ! ($url = $media->json('media_url'))) {
                return null;
            }
            $seconds = $this->mp4Duration($url);

            return $seconds ? max(1, (int) round($seconds)) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Find the MP4 "mvhd" header, downloading only small pieces of the file. */
    protected function mp4Duration(string $url): ?float
    {
        $offset = 0;
        for ($hop = 0; $hop < 8; $hop++) {
            $resp = Http::timeout(20)->withOptions(['stream' => true])->withHeaders(['Range' => "bytes={$offset}-".($offset + 65535)])->get($url);
            if (! $resp->successful() || ($offset > 0 && $resp->status() !== 206)) {
                return null;
            }
            $body = $resp->toPsrResponse()->getBody();
            $data = '';
            while (strlen($data) < 65536 && ! $body->eof()) {
                $data .= $body->read(65536 - strlen($data));
            }
            $body->close();

            $pos = 0;
            while ($pos + 48 <= strlen($data)) {
                $size = unpack('N', $data, $pos)[1];
                $type = substr($data, $pos + 4, 4);
                if ($type === 'moov') {
                    $pos += 8; // look inside it
                    continue;
                }
                if ($type === 'mvhd') {
                    [$scale, $length] = ord($data[$pos + 8]) === 1
                        ? [unpack('N', $data, $pos + 28)[1], unpack('J', $data, $pos + 32)[1]]
                        : [unpack('N', $data, $pos + 20)[1], unpack('N', $data, $pos + 24)[1]];

                    return $scale > 0 ? $length / $scale : null;
                }
                if ($size === 1) {
                    $size = unpack('J', $data, $pos + 8)[1];
                }
                if ($size < 8) {
                    return null;
                }
                $pos += $size;
            }
            if ($pos === 0) {
                return null;
            }
            $offset += $pos;
        }

        return null;
    }

    protected function formatResponse(SocialAccount $account, string $videoId, Collection $rows, string $source): array
    {
        $fetchedAt = $rows->max('fetched_at')?->toIso8601String();
        $durationSeconds = $rows->first()?->duration_seconds;

        if ($account->platform === 'instagram') {
            $row = $rows->first();
            $avgWatchSec = $row?->avg_watch_time_ms !== null ? round($row->avg_watch_time_ms / 1000, 2) : null;
            $totalWatchSec = $row?->total_watch_time_ms !== null ? round($row->total_watch_time_ms / 1000, 2) : null;

            return [
                'account_id' => $account->id,
                'platform' => 'instagram',
                'video_id' => $videoId,
                'source' => $source,
                'fetched_at' => $fetchedAt,
                'duration_seconds' => $durationSeconds,
                'summary' => $row ? [
                    'reels_skip_rate' => $row->reels_skip_rate,
                    'ig_reels_avg_watch_time_ms' => $row->avg_watch_time_ms,
                    'ig_reels_avg_watch_time_seconds' => $avgWatchSec,
                    'ig_reels_video_view_total_time_ms' => $row->total_watch_time_ms,
                    'ig_reels_video_view_total_time_seconds' => $totalWatchSec,
                    'completion_ratio' => $row->watch_ratio,
                ] : null,
                'points' => $curve = array_map(fn ($p) => [
                    'second' => $p['second'],
                    'elapsed_ratio' => $durationSeconds ? round($p['second'] / $durationSeconds, 4) : null,
                    'watch_ratio' => round($p['percent'] / 100, 4),
                    'relative_performance' => null,
                ], $row?->curve ?? []),
                'biggest_drops' => $this->computeBiggestDrops($curve, 3),
                'curve_saved_at' => $row?->curve_saved_at?->toIso8601String(),
                'note' => $curve
                    ? 'The graph was read from an Instagram screenshot, so its values are approximate.'
                    : 'Instagram does not share its retention graph with other apps. Send Claude a screenshot of the Reel\'s retention graph to store it here.',
            ];
        }

        $points = $rows->map(fn (VideoRetention $r) => [
            'second' => $r->second,
            'elapsed_ratio' => $r->elapsed_ratio,
            'watch_ratio' => $r->watch_ratio,
            'relative_performance' => $r->relative_performance,
        ])->values()->all();

        return [
            'account_id' => $account->id,
            'platform' => 'youtube',
            'video_id' => $videoId,
            'source' => $source,
            'fetched_at' => $fetchedAt,
            'duration_seconds' => $durationSeconds,
            'points' => $points,
            'biggest_drops' => $this->computeBiggestDrops($points, 3),
            'summary' => null,
            'note' => empty($points)
                ? 'YouTube Analytics retention data typically has a 48–72 hour reporting lag for newly published videos. It will be synced automatically once available.'
                : null,
        ];
    }

    /**
     * Find the top 2–3 seconds with the sharpest audience watch ratio drop.
     */
    protected function computeBiggestDrops(array $points, int $limit = 3): array
    {
        if (count($points) < 2) {
            return [];
        }

        $drops = [];
        for ($i = 1; $i < count($points); $i++) {
            $prev = $points[$i - 1];
            $curr = $points[$i];
            if ($prev['watch_ratio'] === null || $curr['watch_ratio'] === null) {
                continue;
            }
            $drop = round($prev['watch_ratio'] - $curr['watch_ratio'], 4);
            if ($drop > 0) {
                $drops[] = [
                    'second' => $curr['second'],
                    'elapsed_ratio' => $curr['elapsed_ratio'],
                    'drop' => $drop,
                    'from_ratio' => $prev['watch_ratio'],
                    'to_ratio' => $curr['watch_ratio'],
                ];
            }
        }

        usort($drops, fn ($a, $b) => $b['drop'] <=> $a['drop']);

        $picked = [];
        $seenSeconds = [];
        foreach ($drops as $d) {
            if (isset($seenSeconds[(string) $d['second']])) {
                continue;
            }
            $seenSeconds[(string) $d['second']] = true;
            $picked[] = $d;
            if (count($picked) >= $limit) {
                break;
            }
        }

        return $picked;
    }
}
