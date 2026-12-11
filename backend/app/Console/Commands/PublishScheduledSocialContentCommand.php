<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveConnection;
use App\Models\SocialContent;
use App\Services\ActivityLogService;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;

class PublishScheduledSocialContentCommand extends Command
{
    protected $signature = 'social:publish-scheduled';

    protected $description = 'Automatically publish scheduled Content Planner items whose scheduled_at time has arrived';

    public function handle(GoogleDriveService $drive, ActivityLogService $audit, NotificationService $notifications): int
    {
        $due = SocialContent::withoutGlobalScopes()
            ->with('account')
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->whereNull('publish_error')
            ->orderBy('scheduled_at')
            ->limit(20)
            ->get();

        $published = 0;
        $failed = 0;

        foreach ($due as $content) {
            WorkspaceContext::run((int) $content->workspace_id, function () use ($content, $drive, $audit, $notifications, &$published, &$failed) {
                try {
                    $updated = $drive->publishContent($content, 'public');
                    $audit->log('social_content_auto_published', $updated, "Auto-published '{$updated->title}' to {$updated->platform}");
                    $thumbNote = match ($updated->thumbnail_status) {
                        'uploaded' => ' (thumbnail uploaded)',
                        'ignored_on_short' => ' (thumbnail sent; Shorts use video frame)',
                        'failed' => ' (thumbnail failed: ' . ($updated->thumbnail_error ?: 'upload error') . ')',
                        default => '',
                    };
                    $notifications->notifyWorkspace(
                        (int) $content->workspace_id,
                        'social_publish',
                        'post_published',
                        $updated->thumbnail_status === 'failed' ? 'warning' : 'success',
                        'Scheduled post published (' . ucfirst($updated->platform) . ')',
                        "'{$updated->title}' was automatically published{$thumbNote}.",
                        '/social?tab=content',
                        ['social_content_id' => $updated->id, 'platform' => $updated->platform, 'published_url' => $updated->published_url]
                    );
                    if ($updated->first_comment_error) {
                        $notifications->notifyWorkspace(
                            (int) $content->workspace_id,
                            'social_publish',
                            'first_comment_failed',
                            'warning',
                            'First comment failed (' . ucfirst($updated->platform) . ')',
                            "'{$updated->title}' published, but first comment failed: {$updated->first_comment_error}",
                            '/social?tab=content',
                            ['social_content_id' => $updated->id, 'platform' => $updated->platform]
                        );
                    }
                    $published++;
                } catch (\Throwable $e) {
                    $failed++;
                    report($e);
                    $this->warn("Content #{$content->id} failed: {$e->getMessage()}");
                    $notifications->notifyWorkspace(
                        (int) $content->workspace_id,
                        'social_publish',
                        'post_failed',
                        'error',
                        'Scheduled publish failed (' . ucfirst($content->platform) . ')',
                        "'{$content->title}' failed: {$e->getMessage()}",
                        '/social?tab=content',
                        ['social_content_id' => $content->id, 'platform' => $content->platform]
                    );
                }
            });
        }

        if ($published > 0 || $failed > 0) {
            $this->info("Scheduled publish complete: {$published} published, {$failed} failed.");
        }

        return self::SUCCESS;
    }
}
