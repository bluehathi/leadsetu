<?php

namespace App\Console\Commands;

use App\Models\SocialCompetitor;
use App\Services\CompetitorSyncService;
use Illuminate\Console\Command;

class SyncCompetitorsCommand extends Command
{
    protected $signature = 'social:sync-competitors';

    protected $description = 'Refresh tracked YouTube and Instagram competitors and record daily snapshots';

    public function handle(CompetitorSyncService $competitorSync): int
    {
        $synced = 0;
        $failed = 0;

        $competitors = SocialCompetitor::withoutGlobalScopes()
            ->whereIn('platform', ['youtube', 'instagram'])
            ->cursor();

        foreach ($competitors as $competitor) {
            try {
                $competitorSync->syncCompetitor($competitor);
                $synced++;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                $this->warn("Competitor #{$competitor->id} ({$competitor->handle}) failed: {$e->getMessage()}");
            }
        }

        $this->info("Synced {$synced} competitor(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
