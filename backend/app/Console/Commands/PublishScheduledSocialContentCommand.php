<?php

namespace App\Console\Commands;

use App\Services\SocialPublishService;
use Illuminate\Console\Command;

class PublishScheduledSocialContentCommand extends Command
{
    protected $signature = 'social:publish-scheduled';

    protected $description = 'Queue Content Planner items that are due, and retry temporary publish failures';

    public function handle(SocialPublishService $publisher): int
    {
        if ($count = $publisher->dispatchDue()) {
            $this->info("Queued {$count} post(s) for publishing.");
        }

        return self::SUCCESS;
    }
}
