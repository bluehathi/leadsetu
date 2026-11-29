<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\GrowthStudioNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class NotificationService
{
    /**
     * Send an in-app database notification to all users in a workspace.
     * Never throws so caller workflows (publishing, syncing, AI) are never disrupted.
     */
    public function notifyWorkspace(
        ?int $workspaceId,
        string $category,
        string $event,
        string $severity,
        string $title,
        string $body,
        ?string $actionUrl = null,
        array $meta = [],
    ): void {
        if (! $workspaceId) {
            return;
        }

        try {
            $users = User::query()->where('workspace_id', $workspaceId)->get();
            if ($users->isEmpty()) {
                return;
            }

            Notification::send(
                $users,
                new GrowthStudioNotification(
                    workspaceId: $workspaceId,
                    category: $category,
                    event: $event,
                    severity: $severity,
                    title: $title,
                    body: $body,
                    actionUrl: $actionUrl,
                    meta: $meta,
                )
            );
        } catch (Throwable $e) {
            Log::warning("NotificationService::notifyWorkspace failed ({$event}): " . $e->getMessage());
        }
    }

    public function notifyUser(
        ?User $user,
        string $category,
        string $event,
        string $severity,
        string $title,
        string $body,
        ?string $actionUrl = null,
        array $meta = [],
    ): void {
        if (! $user || ! $user->workspace_id) {
            return;
        }

        try {
            $user->notify(
                new GrowthStudioNotification(
                    workspaceId: (int) $user->workspace_id,
                    category: $category,
                    event: $event,
                    severity: $severity,
                    title: $title,
                    body: $body,
                    actionUrl: $actionUrl,
                    meta: $meta,
                )
            );
        } catch (Throwable $e) {
            Log::warning("NotificationService::notifyUser failed ({$event}): " . $e->getMessage());
        }
    }
}
