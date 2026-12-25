<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Publishing comes first so slower syncs never delay a due post.
Schedule::command('social:publish-scheduled')->everyMinute()->withoutOverlapping(5);

// Two workers, so one long video upload does not hold up other posts. The scheduler restarts them
// every minute, so no separate worker process has to be installed on the server.
foreach ([1, 2] as $worker) {
    Schedule::command("queue:work social --name=social-{$worker} --queue=social --sleep=2 --max-time=55 --timeout=1500")
        ->everyMinute()
        ->withoutOverlapping(30)
        ->runInBackground();
}

Schedule::command('social:sync')->everyTenMinutes()->withoutOverlapping();
Schedule::command('social:sync-retention')->hourly()->withoutOverlapping();
Schedule::command('social:sync-competitors')->daily()->withoutOverlapping();
Schedule::command('social:pre-publish-check')->everyFifteenMinutes()->withoutOverlapping();
