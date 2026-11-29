<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class GrowthStudioNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly int $workspaceId,
        public readonly string $category,
        public readonly string $event,
        public readonly string $severity,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $actionUrl = null,
        public readonly array $meta = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'category' => $this->category,
            'event' => $this->event,
            'severity' => $this->severity,
            'title' => $this->title,
            'body' => $this->body,
            'action_url' => $this->actionUrl,
            'meta' => $this->meta,
        ];
    }
}
