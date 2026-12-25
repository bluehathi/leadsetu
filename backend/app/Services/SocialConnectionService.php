<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use Illuminate\Http\Client\Response;

/**
 * Tracks whether a social account's login still works, and alerts once when it stops working.
 */
class SocialConnectionService
{
    /** Keep quiet about brief outages; alert when a connection has been failing for this long. */
    public const OUTAGE_ALERT_MINUTES = 60;

    public function __construct(protected NotificationService $notifications)
    {
    }

    /** Facebook and Instagram answer HTTP 400 for many reasons; only these mean the login is dead. */
    public static function isMetaLoginError(Response $resp): bool
    {
        return $resp->status() === 401 || in_array((int) $resp->json('error.code'), [102, 190], true);
    }

    /** The login is dead: only a person reconnecting can fix it. */
    public function markNeedsReauth(SocialAccount $account, string $reason): void
    {
        $changed = SocialAccount::withoutGlobalScopes()
            ->whereKey($account->id)
            ->where('status', '!=', 'needs_reauth')
            ->update(['status' => 'needs_reauth']);

        $account->forceFill([
            'status' => 'needs_reauth',
            'connection_error' => $reason,
            'connection_error_at' => $account->connection_error_at ?? now(),
            'connection_checked_at' => now(),
        ])->save();

        if ($changed !== 1) {
            return; // already reported
        }

        $this->alert(
            $account,
            'account_needs_reauth',
            'error',
            ucfirst($account->platform).' needs reconnecting',
            "{$account->account_name} ({$account->handle}) is disconnected: {$reason}",
        );
    }

    /** The login may be fine but the platform could not be reached. Keeps the account connected. */
    public function recordTemporaryFailure(SocialAccount $account, string $reason): void
    {
        $previous = $account->connection_error_at;
        $since = $previous ?? now();
        $alertAt = $since->copy()->addMinutes(self::OUTAGE_ALERT_MINUTES);
        $lastChecked = $account->connection_checked_at;

        $account->forceFill([
            'connection_error' => $reason,
            'connection_error_at' => $since,
            'connection_checked_at' => now(),
        ])->save();

        // Alert only on the check that crosses the threshold.
        if ($previous && $account->status === 'connected' && now()->gte($alertAt) && (! $lastChecked || $lastChecked->lt($alertAt))) {
            $this->alert(
                $account,
                'account_connection_failing',
                'warning',
                ucfirst($account->platform).' connection is failing',
                "{$account->account_name} ({$account->handle}) has not responded for over an hour. LeadSetu keeps trying. Last error: {$reason}",
            );
        }
    }

    public function markHealthy(SocialAccount $account): void
    {
        if ($account->connection_error === null && $account->status === 'connected') {
            return;
        }

        $account->forceFill([
            'status' => 'connected',
            'connection_error' => null,
            'connection_error_at' => null,
            'connection_checked_at' => now(),
        ])->save();
    }

    protected function alert(SocialAccount $account, string $event, string $severity, string $title, string $body): void
    {
        $waiting = SocialContent::withoutGlobalScopes()
            ->where('social_account_id', $account->id)
            ->where('status', 'scheduled')
            ->count();

        if ($waiting > 0) {
            $body .= " {$waiting} scheduled post(s) are affected.";
        }

        $this->notifications->notifyWorkspace(
            (int) $account->workspace_id,
            'oauth',
            $event,
            $severity,
            $title,
            $body,
            '/social?tab=accounts',
            ['social_account_id' => $account->id, 'platform' => $account->platform, 'scheduled_posts' => $waiting],
        );
    }
}
