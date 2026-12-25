<?php

namespace App\Jobs;

use App\Services\SocialPublishService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Publishes one planner item. Retries are scheduled by SocialPublishService, not the queue,
 * and a duplicate job does nothing because only one can claim the item.
 */
class PublishSocialContent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Must stay below retry_after of the "social" queue connection. */
    public int $timeout = 1500;

    public bool $failOnTimeout = true;

    public function __construct(public int $contentId)
    {
        $this->onConnection('social');
    }

    public function handle(SocialPublishService $publisher): void
    {
        $publisher->run($this->contentId);
    }

    public function failed(?Throwable $e): void
    {
        app(SocialPublishService::class)->interrupted($this->contentId);
    }
}
