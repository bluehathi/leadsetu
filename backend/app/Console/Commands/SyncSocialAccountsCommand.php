<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveConnection;
use App\Models\SocialAccount;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use App\Services\SocialConnectionService;
use App\Services\SocialOAuthSyncService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

class SyncSocialAccountsCommand extends Command
{
    protected $signature = 'social:sync {--platform= : Optional platform filter (youtube|instagram)}';

    protected $description = 'Auto-sync all connected YouTube & Instagram accounts and Drive metadata cache across workspaces';

    public function handle(SocialOAuthSyncService $syncService, GoogleDriveService $driveService, SocialConnectionService $connections, NotificationService $notifications): int
    {
        $query = SocialAccount::withoutGlobalScopes()
            // Recheck disconnected accounts now and then, so one flagged by mistake recovers by itself.
            ->where(fn ($q) => $q->where('status', 'connected')->orWhere(
                fn ($q) => $q->where('status', 'needs_reauth')->where(
                    fn ($q) => $q->whereNull('connection_checked_at')->orWhere('connection_checked_at', '<', now()->subHours(6))
                )
            ));

        if ($platform = $this->option('platform')) {
            $query->where('platform', $platform);
        }

        $count = 0;
        $failed = 0;
        foreach ($query->cursor() as $account) {
            // One broken account (network error, revoked token) must not stop the rest.
            try {
                $syncService->syncAccount($account);
                $count++;
            } catch (\Throwable $e) {
                $failed++;
                report($e);
                // The original message can contain the request URL, including the access token.
                $reason = $e instanceof ConnectionException
                    ? 'Could not reach '.ucfirst($account->platform).'.'
                    : 'Sync failed: '.$e->getMessage();
                $connections->recordTemporaryFailure($account, $reason);
                $this->warn("Account #{$account->id} ({$account->platform}) failed: {$reason}");
            }
        }

        $driveCount = 0;
        if (! $platform) {
            foreach (GoogleDriveConnection::withoutGlobalScopes()->cursor() as $conn) {
                if (\App\Models\Workspace::where('id', $conn->workspace_id)->value('is_active') === false) {
                    continue;
                }
                try {
                    $driveCount += $driveService->syncFolderTree($conn, $conn->default_folder_id ?: null, 100);
                } catch (\Throwable $e) {
                    report($e);
                    $this->warn("Drive #{$conn->id} failed: {$e->getMessage()}");
                    $notifications->notifyWorkspace(
                        (int) $conn->workspace_id,
                        'drive',
                        'drive_sync_failed',
                        'warning',
                        'Google Drive sync failed',
                        "Could not refresh Drive folder cache: {$e->getMessage()}",
                        '/social?tab=drive'
                    );
                }
            }
        }

        $this->info("Synced {$count} social account(s), {$driveCount} Drive folder(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
