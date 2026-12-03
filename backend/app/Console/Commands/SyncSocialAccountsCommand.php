<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveConnection;
use App\Models\SocialAccount;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use App\Services\SocialOAuthSyncService;
use Illuminate\Console\Command;

class SyncSocialAccountsCommand extends Command
{
    protected $signature = 'social:sync {--platform= : Optional platform filter (youtube|instagram)}';

    protected $description = 'Auto-sync all connected YouTube & Instagram accounts and Drive metadata cache across workspaces';

    public function handle(SocialOAuthSyncService $syncService, GoogleDriveService $driveService, NotificationService $notifications): int
    {
        $query = SocialAccount::withoutGlobalScopes()
            ->where('status', 'connected');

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
                if (preg_match('/expired|reconnect|re-auth|reauth|authorization|invalid_grant|token/i', $e->getMessage())) {
                    $account->update(['status' => 'needs_reauth']);
                }
                $this->warn("Account #{$account->id} ({$account->platform}) failed: {$e->getMessage()}");
                $notifications->notifyWorkspace(
                    (int) $account->workspace_id,
                    'oauth',
                    'account_sync_failed',
                    'warning',
                    ucfirst($account->platform) . ' account sync failed',
                    "{$account->account_name} ({$account->handle}) needs attention: {$e->getMessage()}",
                    '/social?tab=accounts',
                    ['social_account_id' => $account->id, 'platform' => $account->platform]
                );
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
