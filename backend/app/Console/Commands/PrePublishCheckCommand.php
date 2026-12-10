<?php

namespace App\Console\Commands;

use App\Models\SocialContent;
use App\Services\NotificationService;
use App\Services\PrePublishCheckService;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;

class PrePublishCheckCommand extends Command
{
    protected $signature = 'social:pre-publish-check';

    protected $description = 'Verify OAuth tokens and Google Drive media for posts scheduled within the next 2 hours';

    public function handle(PrePublishCheckService $checker, NotificationService $notifications): int
    {
        $upcoming = SocialContent::withoutGlobalScopes()
            ->with('account')
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->whereNull('publish_error')
            ->whereBetween('scheduled_at', [now(), now()->addHours(2)])
            ->where(function ($q) {
                $q->whereNull('pre_publish_checked_at')
                    ->orWhere('pre_publish_checked_at', '<', now()->subMinutes(30));
            })
            ->orderBy('scheduled_at')
            ->limit(30)
            ->get();

        $checked = 0;
        $flagged = 0;

        foreach ($upcoming as $content) {
            WorkspaceContext::run((int) $content->workspace_id, function () use ($content, $checker, $notifications, &$checked, &$flagged) {
                $previousIssues = is_array($content->pre_publish_issues) ? $content->pre_publish_issues : [];
                $result = $checker->check($content);
                $checked++;

                if (! $result['ok']) {
                    $flagged++;
                    if ($result['issues'] !== $previousIssues) {
                        $summary = implode(' · ', $result['issues']);
                        $notifications->notifyWorkspace(
                            (int) $content->workspace_id,
                            'social_publish',
                            'pre_publish_warning',
                            'warning',
                            'Scheduled post needs attention (' . ucfirst($content->platform) . ')',
                            "'{$content->title}' is scheduled soon, but pre-publish check found: {$summary}",
                            '/social?tab=content',
                            ['social_content_id' => $content->id, 'platform' => $content->platform]
                        );
                    }
                }
            });
        }

        if ($checked > 0 || $flagged > 0) {
            $this->info("Pre-publish check complete: {$checked} checked, {$flagged} with issues.");
        }

        return self::SUCCESS;
    }
}
