<?php

namespace App\Services;

use App\Exceptions\PublishException;
use App\Jobs\PublishSocialContent;
use App\Models\SocialContent;
use App\Support\WorkspaceContext;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * The only way a planner item gets published.
 *
 * Every step that hands an item over is an atomic state change, so two workers, or a worker and
 * a "Publish now" click, can never publish the same item at once.
 */
class SocialPublishService
{
    public const MAX_ATTEMPTS = 4;

    /** Minutes to wait after attempt 1, 2 and 3. */
    public const RETRY_DELAYS = [2, 10, 30];

    /** Longer than the job timeout, so a live worker is never treated as dead. */
    public const STALE_PUBLISHING_MINUTES = 35;

    public const STALE_QUEUED_MINUTES = 15;

    public function __construct(
        protected GoogleDriveService $drive,
        protected NotificationService $notifications,
        protected ActivityLogService $audit,
    ) {
    }

    /** Publish in the background as soon as a worker is free. */
    public function queue(SocialContent $content, string $privacy = 'public'): SocialContent
    {
        $this->reserve($content, $privacy);
        $this->dispatch($content);

        return $this->reload($content);
    }

    /** Publish during this request and throw if it does not succeed. Temporary failures are still retried later. */
    public function publishNow(SocialContent $content, string $privacy = 'public'): SocialContent
    {
        $this->reserve($content, $privacy);

        if ($error = $this->run((int) $content->id, notifySuccess: false)) {
            throw $error;
        }

        return $this->reload($content);
    }

    /** Queue everything that is due: scheduled posts, retries, and work left behind by a dead worker. */
    public function dispatchDue(): int
    {
        $count = 0;

        $due = SocialContent::withoutGlobalScopes()
            ->where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->whereNull('publish_error')
            ->whereNull('publish_state')
            ->orderBy('scheduled_at')
            ->limit(50)
            ->get();
        foreach ($due as $content) {
            if ($content->story_id) {
                $story = \App\Models\SocialStory::withoutGlobalScopes()->find($content->story_id);
                if ($story && ! in_array($story->production_stage, ['ready', 'published'], true)) {
                    continue;
                }
            }
            $claimed = SocialContent::withoutGlobalScopes()
                ->whereKey($content->id)
                ->where('status', 'scheduled')
                ->where('scheduled_at', '<=', now())
                ->whereNull('publish_state')
                ->update($this->queuedValues('public'));
            $count += $this->dispatchIf($claimed, $content);
        }

        $retries = SocialContent::withoutGlobalScopes()
            ->where('publish_state', 'retrying')
            ->where('next_publish_attempt_at', '<=', now())
            ->orderBy('next_publish_attempt_at')
            ->limit(50)
            ->get();
        foreach ($retries as $content) {
            $claimed = SocialContent::withoutGlobalScopes()
                ->whereKey($content->id)
                ->where('publish_state', 'retrying')
                ->update(['publish_state' => 'queued', 'publish_state_at' => now(), 'next_publish_attempt_at' => null]);
            $count += $this->dispatchIf($claimed, $content);
        }

        // The queued job was lost. A second job is harmless because only one can claim the item.
        $lost = SocialContent::withoutGlobalScopes()
            ->where('publish_state', 'queued')
            ->where('publish_state_at', '<', now()->subMinutes(self::STALE_QUEUED_MINUTES))
            ->limit(50)
            ->get();
        foreach ($lost as $content) {
            $claimed = SocialContent::withoutGlobalScopes()
                ->whereKey($content->id)
                ->where('publish_state', 'queued')
                ->update(['publish_state_at' => now()]);
            $count += $this->dispatchIf($claimed, $content);
        }

        SocialContent::withoutGlobalScopes()
            ->where('publish_state', 'publishing')
            ->where('publish_state_at', '<', now()->subMinutes(self::STALE_PUBLISHING_MINUTES))
            ->limit(50)
            ->pluck('id')
            ->each(fn ($id) => $this->interrupted((int) $id));

        return $count;
    }

    /** Claim a queued item and publish it. Returns the error if it failed, null otherwise. */
    public function run(int $contentId, bool $notifySuccess = true): ?Throwable
    {
        $claimed = SocialContent::withoutGlobalScopes()
            ->whereKey($contentId)
            ->where('publish_state', 'queued')
            ->increment('publish_attempts', 1, ['publish_state' => 'publishing', 'publish_state_at' => now()]);

        if ($claimed !== 1) {
            return null; // another worker has it, or it was deleted
        }

        $content = SocialContent::withoutGlobalScopes()->with('account')->findOrFail($contentId);

        return WorkspaceContext::run((int) $content->workspace_id, function () use ($content, $notifySuccess) {
            $wasScheduled = $content->status === 'scheduled';

            try {
                $this->drive->publishContent($content, $content->publish_privacy ?: 'public');
            } catch (Throwable $e) {
                $current = $content->fresh();
                if (! $current) {
                    return $e;
                }
                // If the platform ID was saved, the post is live and only a later step failed.
                if ($current->status !== 'published' || ! $current->isLive()) {
                    return $this->handleFailure($current, $e);
                }
                report($e);
            }

            $this->handleSuccess($content->fresh(), $wasScheduled, $notifySuccess);

            return null;
        });
    }

    /** A worker died or timed out while publishing this item. */
    public function interrupted(int $contentId): void
    {
        $content = SocialContent::withoutGlobalScopes()->with('account')->find($contentId);
        if (! $content || $content->publish_state !== 'publishing') {
            return;
        }

        WorkspaceContext::run((int) $content->workspace_id, function () use ($content) {
            if ($content->status === 'published') {
                $this->handleSuccess($content, true, true);
            } else {
                $this->handleFailure($content, PublishException::temporary('Publishing was interrupted.'));
            }
        });
    }

    /** A person checked the platform and told us whether an uncertain post is live. */
    public function resolveReview(SocialContent $content, bool $isLive, ?string $publishedUrl = null): SocialContent
    {
        $values = $isLive
            ? array_merge($this->clearedValues(), [
                'status' => 'published',
                'published_at' => $content->publish_ref_at ?? now(),
                'published_url' => $publishedUrl ?: $content->published_url,
            ])
            : $this->queuedValues($content->publish_privacy ?: 'public') + [
                'publish_stage' => null, 'publish_ref' => null, 'publish_ref_at' => null,
            ];

        $claimed = SocialContent::withoutGlobalScopes()
            ->whereKey($content->id)
            ->where('publish_state', 'needs_review')
            ->update($values);

        if ($claimed !== 1) {
            throw PublishException::permanent('This post is not waiting for review.');
        }
        if (! $isLive) {
            $this->dispatch($content);
        }

        return $this->reload($content);
    }

    protected function reserve(SocialContent $content, string $privacy): void
    {
        $current = $content->fresh();
        if (! $current || $current->isLive()) {
            throw PublishException::permanent('Content is already published.');
        }
        if ($current->story_id) {
            $story = \App\Models\SocialStory::withoutGlobalScopes()->find($current->story_id);
            if ($story && ! in_array($story->production_stage, ['ready', 'published'], true)) {
                throw PublishException::permanent("Cannot publish: story '{$story->title}' is '{$story->production_stage}', not 'ready' or 'published'.");
            }
        }

        $claimed = SocialContent::withoutGlobalScopes()
            ->whereKey($content->id)
            ->where(fn ($q) => $q->whereNull('publish_state')->orWhereIn('publish_state', ['failed', 'retrying']))
            ->update($this->queuedValues($privacy));

        if ($claimed !== 1) {
            throw PublishException::permanent($content->fresh()?->publish_state === 'needs_review'
                ? 'This post may already be live. Check the channel, then confirm it in the Content Planner.'
                : 'This post is already being published.');
        }
    }

    protected function handleSuccess(SocialContent $content, bool $wasScheduled, bool $notify): void
    {
        $content->forceFill($this->clearedValues())->save();
        app(SocialStoryService::class)->markPublishedIfLive($content);

        $platform = ucfirst($content->platform);
        $meta = ['social_content_id' => $content->id, 'platform' => $content->platform, 'published_url' => $content->published_url];
        $this->audit->log(
            $wasScheduled ? 'social_content_auto_published' : 'social_content_published',
            $content,
            "Published '{$content->title}' to {$content->platform}",
        );

        if ($notify) {
            $thumbNote = match ($content->thumbnail_status) {
                'uploaded' => ' (thumbnail uploaded)',
                'ignored_on_short' => ' (thumbnail sent; Shorts use video frame)',
                'failed' => ' (thumbnail failed: '.($content->thumbnail_error ?: 'upload error').')',
                default => '',
            };
            $this->notify(
                $content,
                'post_published',
                $content->thumbnail_status === 'failed' ? 'warning' : 'success',
                ($wasScheduled ? 'Scheduled post published' : 'Post published')." ({$platform})",
                "'{$content->title}' is now live{$thumbNote}.",
                $meta,
            );
        }

        if ($content->first_comment_error) {
            $this->notify(
                $content,
                'first_comment_failed',
                'warning',
                "First comment failed ({$platform})",
                "'{$content->title}' published, but first comment failed: {$content->first_comment_error}",
                $meta,
            );
        }
    }

    protected function handleFailure(SocialContent $content, Throwable $e): Throwable
    {
        $platform = ucfirst($content->platform);

        if ($e instanceof ConnectionException) {
            // The original message can contain the request URL, including the access token.
            $e = PublishException::temporary("Could not reach {$platform} or Google Drive.");
        } elseif (! $e instanceof PublishException) {
            report($e);
        }

        $kind = match (true) {
            $e instanceof PublishException => $e->kind,
            // Unknown error mid-upload: the next attempt checks the platform before sending anything.
            $content->hasUploadInFlight() => PublishException::TEMPORARY,
            default => PublishException::PERMANENT,
        };
        $attempts = (int) $content->publish_attempts;

        if ($kind === PublishException::TEMPORARY && $attempts < self::MAX_ATTEMPTS) {
            $minutes = self::RETRY_DELAYS[max(0, $attempts - 1)] ?? 30;
            $content->forceFill([
                'publish_state' => 'retrying',
                'publish_state_at' => now(),
                'next_publish_attempt_at' => now()->addMinutes($minutes),
                'publish_last_error' => $e->getMessage(),
                'publish_error' => null,
            ])->save();

            return PublishException::temporary("{$e->getMessage()} LeadSetu will retry automatically in {$minutes} minutes.");
        }

        $review = $kind === PublishException::UNCERTAIN
            || ($kind === PublishException::TEMPORARY && $content->hasUploadInFlight());
        $message = $kind === PublishException::TEMPORARY
            ? "Failed after {$attempts} attempts. {$e->getMessage()}"
            : $e->getMessage();

        $content->forceFill([
            'publish_state' => $review ? 'needs_review' : 'failed',
            'publish_state_at' => now(),
            'next_publish_attempt_at' => null,
            'publish_last_error' => $e->getMessage(),
            'publish_error' => $message,
        ])->save();

        $this->notify(
            $content,
            $review ? 'post_needs_review' : 'post_failed',
            $review ? 'warning' : 'error',
            $review ? "Check whether this post is live ({$platform})" : "Publish failed ({$platform})",
            $review
                ? "'{$content->title}' may already be live, so LeadSetu stopped to avoid posting it twice. Check {$platform}, then confirm in the planner."
                : "'{$content->title}' failed: {$message}",
        );

        return $review ? PublishException::uncertain($message) : PublishException::permanent($message);
    }

    protected function queuedValues(string $privacy): array
    {
        return [
            'publish_state' => 'queued',
            'publish_state_at' => now(),
            'publish_attempts' => 0,
            'next_publish_attempt_at' => null,
            'publish_privacy' => $privacy,
            'publish_last_error' => null,
            'publish_error' => null,
        ];
    }

    protected function clearedValues(): array
    {
        return SocialContent::CLEARED_PUBLISH_STATE;
    }

    protected function dispatchIf(int $claimed, SocialContent $content): int
    {
        if ($claimed !== 1) {
            return 0;
        }
        $this->dispatch($content);

        return 1;
    }

    protected function dispatch(SocialContent $content): void
    {
        PublishSocialContent::dispatch((int) $content->id);
    }

    protected function reload(SocialContent $content): SocialContent
    {
        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    protected function notify(SocialContent $content, string $event, string $severity, string $title, string $body, array $meta = []): void
    {
        $this->notifications->notifyWorkspace(
            (int) $content->workspace_id,
            'social_publish',
            $event,
            $severity,
            $title,
            $body,
            '/social?tab=content',
            $meta ?: ['social_content_id' => $content->id, 'platform' => $content->platform],
        );
    }
}
