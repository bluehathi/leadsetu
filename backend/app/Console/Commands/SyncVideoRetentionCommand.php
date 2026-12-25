<?php

namespace App\Console\Commands;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\VideoRetention;
use App\Services\VideoRetentionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SyncVideoRetentionCommand extends Command
{
    protected $signature = 'social:sync-retention {--force : Re-fetch retention even if already synced for the 48h/7d milestone}';

    protected $description = 'Fetch YouTube retention curves and Instagram Reels retention metrics 48 hours and 7 days after publish';

    public function handle(VideoRetentionService $retentionService): int
    {
        $force = (bool) $this->option('force');
        $candidates = $this->collectCandidateVideos();

        $synced = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($candidates as $item) {
            /** @var SocialAccount $account */
            $account = $item['account'];
            $videoId = $item['video_id'];
            $publishedAt = $item['published_at'];
            $duration = $item['duration_seconds'];

            if (! $force && ! $this->needsMilestoneSync($account->id, $videoId, $publishedAt)) {
                $skipped++;
                continue;
            }

            try {
                $retentionService->getVideoRetention($account, $videoId, true, $duration);
                $synced++;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $this->warn("Retention sync failed for {$account->platform} {$videoId} (account #{$account->id}): {$e->getMessage()}");
            }
        }

        $this->info("Video retention sync complete: {$synced} synced, {$skipped} skipped, {$failed} failed.");
        $this->info('Reel lengths filled in: '.$retentionService->fillMissingReelLengths().'.');

        return self::SUCCESS;
    }

    protected function needsMilestoneSync(int $accountId, string $videoId, ?Carbon $publishedAt): bool
    {
        if (! $publishedAt) {
            return false;
        }

        $ageHours = $publishedAt->diffInHours(now(), false);
        if ($ageHours < 48) {
            return false;
        }

        $lastFetched = VideoRetention::withoutGlobalScopes()
            ->where('social_account_id', $accountId)
            ->where('video_id', $videoId)
            ->max('fetched_at');

        $lastFetchedAt = $lastFetched ? Carbon::parse($lastFetched) : null;

        // 7-day milestone
        if ($ageHours >= 168) {
            $sevenDayMark = $publishedAt->copy()->addDays(7);
            return ! $lastFetchedAt || $lastFetchedAt->lt($sevenDayMark);
        }

        // 48-hour milestone
        $fortyEightHourMark = $publishedAt->copy()->addHours(48);
        return ! $lastFetchedAt || $lastFetchedAt->lt($fortyEightHourMark);
    }

    /**
     * Collect published videos from SocialContent and cached channel recent_videos.
     */
    protected function collectCandidateVideos(): array
    {
        $map = [];

        $accounts = SocialAccount::withoutGlobalScopes()
            ->where('status', 'connected')
            ->whereIn('platform', ['youtube', 'instagram'])
            ->get()
            ->keyBy('id');

        // 1. Published items from Content Planner
        $contents = SocialContent::withoutGlobalScopes()
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->whereIn('platform', ['youtube', 'instagram'])
            ->where('published_at', '<=', now()->subHours(48))
            ->where('published_at', '>=', now()->subDays(30))
            ->get();

        foreach ($contents as $c) {
            $acc = $accounts->get($c->social_account_id);
            if (! $acc) {
                continue;
            }
            $videoId = $c->platform === 'youtube' ? $c->youtube_video_id : $c->instagram_media_id;
            if (! $videoId) {
                continue;
            }
            $key = "{$acc->id}:{$videoId}";
            $map[$key] = [
                'account' => $acc,
                'video_id' => $videoId,
                'published_at' => $c->published_at,
                'duration_seconds' => null,
            ];
        }

        // 2. Recent videos from each account's analytics_cache
        foreach ($accounts as $acc) {
            $cache = is_array($acc->analytics_cache) ? $acc->analytics_cache : [];
            $items = array_merge($cache['recent_videos'] ?? [], $cache['recent_items'] ?? []);
            foreach ($items as $v) {
                $videoId = $v['id'] ?? null;
                $pub = $v['published_at'] ?? ($v['timestamp'] ?? null);
                if (! $videoId || ! $pub) {
                    continue;
                }
                $publishedAt = Carbon::parse($pub);
                if ($publishedAt->gt(now()->subHours(48)) || $publishedAt->lt(now()->subDays(30))) {
                    continue;
                }
                $key = "{$acc->id}:{$videoId}";
                if (! isset($map[$key])) {
                    $map[$key] = [
                        'account' => $acc,
                        'video_id' => (string) $videoId,
                        'published_at' => $publishedAt,
                        'duration_seconds' => isset($v['duration_seconds']) ? (int) $v['duration_seconds'] : null,
                    ];
                }
            }
        }

        return array_values($map);
    }
}
