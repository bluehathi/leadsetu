<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialBrand;
use App\Models\SocialContent;
use App\Models\SocialStory;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SocialStoryService
{
    public function __construct(
        protected ProductionStageService $stageService,
        protected SocialGrowthService $growth,
    ) {
    }

    /**
     * Validate that a story's Drive folder has at least one video and one thumbnail before moving to 'ready'.
     *
     * @throws InvalidArgumentException with clear message naming what is missing.
     */
    public function assertReadyAssets(SocialStory $story, ?string $folderId = null): array
    {
        $folder = $folderId !== null ? $folderId : $story->drive_folder_id;
        if (! $folder) {
            throw new InvalidArgumentException("Cannot mark story as 'ready': no Drive folder is linked. Missing video and thumbnail.");
        }

        $inspection = $this->stageService->inspectFolder($folder, $story->script_approved_at);
        $missing = [];
        if (empty($inspection['assets']['has_video'])) {
            $missing[] = 'video';
        }
        if (empty($inspection['assets']['has_thumbnail'])) {
            $missing[] = 'thumbnail';
        }

        if (! empty($missing)) {
            $list = implode(' and ', $missing);
            throw new InvalidArgumentException("Cannot mark story as 'ready': Drive folder is missing {$list}.");
        }

        return $inspection;
    }

    /**
     * Validate that a post belonging to a story can be scheduled or published.
     *
     * @throws InvalidArgumentException
     */
    public function assertStoryReadyForPost(?int $storyId, string $action = 'scheduled'): void
    {
        if (! $storyId) {
            return;
        }

        $story = SocialStory::withoutGlobalScopes()->find($storyId);
        if (! $story) {
            return;
        }

        if (! in_array($story->production_stage, ['ready', 'published'], true)) {
            throw new InvalidArgumentException(
                "Only posts whose story is in the 'ready' or 'published' stage can be {$action} (story '{$story->title}' is currently '{$story->production_stage}')."
            );
        }
    }

    /**
     * Ensure a story does not already have another unpublished post for the same social account.
     * Published posts do not count (a story can be re-posted as a new version).
     *
     * @throws InvalidArgumentException
     */
    public function assertUniqueUnpublishedAccount(?int $storyId, int $accountId, ?int $exceptContentId = null): void
    {
        if (! $storyId) {
            return;
        }

        $exists = SocialContent::query()
            ->where('story_id', $storyId)
            ->where('social_account_id', $accountId)
            ->where('status', '!=', 'published')
            ->when($exceptContentId, fn ($q) => $q->whereKeyNot($exceptContentId))
            ->exists();

        if ($exists) {
            $account = SocialAccount::find($accountId);
            $label = $account ? "{$account->account_name} ({$account->platform})" : "account #{$accountId}";
            throw new InvalidArgumentException("This story already has an unpublished post for {$label}. Publish or delete it first.");
        }
    }

    /**
     * Automatically move a story to 'published' when any linked post goes live.
     * Includes trial reels. Does NOT auto-move stories in 'dropped'.
     */
    public function markPublishedIfLive(SocialContent $post): void
    {
        if (! $post->story_id) {
            return;
        }
        if ($post->status !== 'published' && ! $post->isLive()) {
            return;
        }

        $story = SocialStory::withoutGlobalScopes()->find($post->story_id);
        if (! $story || $story->production_stage === 'dropped' || $story->production_stage === 'published') {
            return;
        }

        $story->forceFill(['production_stage' => 'published'])->save();
    }

    /**
     * Link existing posts to a story with brand check, force flag, and undo log.
     *
     * @return array{linked: array, skipped: array, run_id: string}
     */
    public function linkPosts(SocialStory $story, array $postIds, bool $force = false, string $source = 'manual'): array
    {
        $runId = $source . '-' . now()->format('YmdHis') . '-' . substr(uniqid('', true), -6);
        $linked = [];
        $skipped = [];

        DB::transaction(function () use ($story, $postIds, $force, $source, $runId, &$linked, &$skipped) {
            foreach (array_unique(array_map('intval', $postIds)) as $postId) {
                $post = SocialContent::with('account:id,social_brand_id,platform,account_name')->find($postId);
                if (! $post) {
                    throw new InvalidArgumentException("Post #{$postId} was not found in this workspace.");
                }
                if (! $post->account || (int) $post->account->social_brand_id !== (int) $story->social_brand_id) {
                    throw new InvalidArgumentException("Post #{$postId} belongs to a different brand and cannot be linked to story #{$story->id}.");
                }
                if ($post->story_id && (int) $post->story_id === (int) $story->id) {
                    $skipped[] = ['post_id' => $post->id, 'reason' => 'already_linked_to_this_story'];
                    continue;
                }
                if ($post->story_id && ! $force) {
                    throw new InvalidArgumentException("Post #{$postId} is already linked to story #{$post->story_id}. Pass force=true to move it.");
                }

                $prevStoryId = $post->story_id;
                \App\Models\SocialStoryLinkLog::create([
                    'run_id' => $runId,
                    'social_story_id' => $story->id,
                    'social_content_id' => $post->id,
                    'previous_story_id' => $prevStoryId,
                    'match_confidence' => 'MANUAL',
                    'match_reason' => $force && $prevStoryId ? "forced_move_from_{$prevStoryId}" : 'manual_link',
                    'source' => $source,
                ]);

                $post->forceFill(['story_id' => $story->id])->save();
                $this->markPublishedIfLive($post);
                $linked[] = $post->id;
            }
        });

        return ['run_id' => $runId, 'linked' => $linked, 'skipped' => $skipped];
    }

    /**
     * Unlink a post from its story (records undo log). Never modifies platform status/title/date.
     */
    public function unlinkPost(SocialContent $post, string $source = 'manual'): array
    {
        $prevStoryId = $post->story_id;
        if (! $prevStoryId) {
            return ['post_id' => $post->id, 'previous_story_id' => null, 'unlinked' => false];
        }

        $runId = $source . '-unlink-' . now()->format('YmdHis') . '-' . substr(uniqid('', true), -6);
        \App\Models\SocialStoryLinkLog::create([
            'run_id' => $runId,
            'social_story_id' => null,
            'social_content_id' => $post->id,
            'previous_story_id' => $prevStoryId,
            'match_confidence' => 'MANUAL',
            'match_reason' => 'manual_unlink',
            'source' => $source,
        ]);

        $post->forceFill(['story_id' => null])->save();

        return ['run_id' => $runId, 'post_id' => $post->id, 'previous_story_id' => $prevStoryId, 'unlinked' => true];
    }

    /**
     * Return scheduled posts belonging to a story (used to warn when moving a story away from 'ready').
     */
    public function scheduledPostsWarning(SocialStory $story, string $previousStage, string $newStage): ?array
    {
        if ($previousStage !== 'ready' || in_array($newStage, ['ready', 'published'], true)) {
            return null;
        }

        $scheduled = $story->posts()
            ->with('account:id,platform,account_name,handle')
            ->where('status', 'scheduled')
            ->orderBy('scheduled_at')
            ->get(['id', 'social_account_id', 'platform', 'title', 'scheduled_at', 'status']);

        if ($scheduled->isEmpty()) {
            return null;
        }

        return [
            'message' => "Warning: story moved from 'ready' to '{$newStage}', but {$scheduled->count()} scheduled post(s) were NOT unscheduled.",
            'scheduled_posts' => $scheduled->map(fn (SocialContent $p) => [
                'id' => $p->id,
                'platform' => $p->platform,
                'account' => $p->account?->account_name,
                'title' => $p->title,
                'scheduled_at' => $p->scheduled_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Create a new story with validation and optional script approval.
     */
    public function create(array $data, bool $scriptApproved = false): SocialStory
    {
        SocialBrand::findOrFail((int) $data['social_brand_id']);

        $labels = $this->normalizeLabels($data['labels'] ?? []);
        $stage = $data['production_stage'] ?? 'script';
        if (! in_array($stage, SocialStory::PRODUCTION_STAGES, true)) {
            throw new InvalidArgumentException('production_stage must be one of: ' . implode(', ', SocialStory::PRODUCTION_STAGES));
        }

        $story = new SocialStory([
            'social_brand_id' => (int) $data['social_brand_id'],
            'title' => trim((string) $data['title']),
            'drive_folder_id' => ! empty($data['drive_folder_id']) ? trim((string) $data['drive_folder_id']) : null,
            'production_stage' => $stage,
            'script_approved_at' => $scriptApproved ? now() : ($data['script_approved_at'] ?? null),
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : null,
            'series' => ! empty($data['series']) ? trim((string) $data['series']) : null,
            'labels' => $labels,
        ]);

        if ($story->title === '') {
            throw new InvalidArgumentException('title is required.');
        }

        if ($stage === 'ready') {
            $this->assertReadyAssets($story);
        }

        $story->save();

        return $story->fresh(['brand:id,name', 'posts.account:id,platform,account_name,handle']);
    }

    /**
     * Update a story, enforcing 'ready' asset check and returning warning if leaving 'ready' with scheduled posts.
     *
     * @return array{story: SocialStory, warning: ?array, inspection: array}
     */
    public function update(SocialStory $story, array $data, ?bool $scriptApproved = null): array
    {
        $previousStage = $story->production_stage ?: 'script';
        $updates = [];

        foreach (['title', 'drive_folder_id', 'notes', 'series'] as $field) {
            if (array_key_exists($field, $data)) {
                $val = $data[$field];
                $updates[$field] = is_string($val) ? (trim($val) === '' && $field !== 'title' ? null : trim($val)) : $val;
            }
        }
        if (array_key_exists('social_brand_id', $data)) {
            SocialBrand::findOrFail((int) $data['social_brand_id']);
            $updates['social_brand_id'] = (int) $data['social_brand_id'];
        }
        if (array_key_exists('labels', $data)) {
            $updates['labels'] = $this->normalizeLabels($data['labels']);
        }
        if (array_key_exists('production_stage', $data) && $data['production_stage'] !== null) {
            if (! in_array($data['production_stage'], SocialStory::PRODUCTION_STAGES, true)) {
                throw new InvalidArgumentException('production_stage must be one of: ' . implode(', ', SocialStory::PRODUCTION_STAGES));
            }
            $updates['production_stage'] = $data['production_stage'];
        }
        if ($scriptApproved !== null) {
            $updates['script_approved_at'] = $scriptApproved ? ($story->script_approved_at ?? now()) : null;
        } elseif (array_key_exists('script_approved_at', $data)) {
            $updates['script_approved_at'] = $data['script_approved_at'];
        }

        if (isset($updates['title']) && $updates['title'] === '') {
            throw new InvalidArgumentException('title cannot be empty.');
        }

        $nextStage = $updates['production_stage'] ?? $previousStage;
        $nextFolder = array_key_exists('drive_folder_id', $updates) ? $updates['drive_folder_id'] : $story->drive_folder_id;

        if ($nextStage === 'ready') {
            $this->assertReadyAssets($story, $nextFolder);
        }

        $story->update($updates);
        $story = $story->fresh(['brand:id,name', 'posts.account:id,platform,account_name,handle']);

        $warning = $this->scheduledPostsWarning($story, $previousStage, $nextStage);
        $inspection = $this->stageService->inspectStory($story);

        return [
            'story' => $story,
            'warning' => $warning,
            'inspection' => $inspection,
        ];
    }

    /**
     * Atomically create draft posts for a story. Never schedules or publishes.
     * If any post is invalid (or duplicates an unpublished account on the story), nothing is saved.
     *
     * @param  array<int, array>  $postsInput
     * @return array<int, SocialContent>
     */
    public function createPosts(SocialStory $story, array $postsInput): array
    {
        if (empty($postsInput)) {
            throw new InvalidArgumentException('posts array must contain at least one post.');
        }

        return DB::transaction(function () use ($story, $postsInput) {
            $seenAccounts = [];
            $created = [];

            foreach ($postsInput as $idx => $post) {
                $accountId = (int) ($post['social_account_id'] ?? 0);
                if ($accountId <= 0) {
                    throw new InvalidArgumentException("posts[{$idx}]: social_account_id is required.");
                }

                $account = SocialAccount::find($accountId);
                if (! $account) {
                    throw new InvalidArgumentException("posts[{$idx}]: social account #{$accountId} was not found in this workspace.");
                }

                if (in_array($accountId, $seenAccounts, true)) {
                    throw new InvalidArgumentException("posts[{$idx}]: duplicate social_account_id #{$accountId} in this request.");
                }
                $seenAccounts[] = $accountId;

                $this->assertUniqueUnpublishedAccount($story->id, $accountId);

                $contentType = $post['content_type'] ?? $this->defaultContentType($account->platform);
                if (! in_array($contentType, SocialContent::TYPES, true)) {
                    throw new InvalidArgumentException("posts[{$idx}]: invalid content_type '{$contentType}'.");
                }

                $title = trim((string) ($post['title'] ?? $story->title));
                if ($title === '') {
                    throw new InvalidArgumentException("posts[{$idx}]: title is required.");
                }

                $data = [
                    'social_account_id' => $account->id,
                    'story_id' => $story->id,
                    'platform' => $account->platform,
                    'content_type' => $contentType,
                    'title' => $title,
                    'description' => $post['description'] ?? null,
                    'hashtags' => is_array($post['hashtags'] ?? null) ? array_values($post['hashtags']) : [],
                    'tags' => is_array($post['tags'] ?? null) ? array_values($post['tags']) : [],
                    'hook' => $post['hook'] ?? null,
                    'first_comment' => $post['first_comment'] ?? null,
                    'pin_first_comment' => array_key_exists('pin_first_comment', $post) ? (bool) $post['pin_first_comment'] : true,
                    'is_trial_reel' => $account->platform === 'instagram' && (bool) ($post['is_trial_reel'] ?? false),
                    'trial_graduation_strategy' => 'SS_PERFORMANCE',
                    'contains_ai_content' => (bool) ($post['contains_ai_content'] ?? false),
                    'drive_folder_id' => $story->drive_folder_id,
                    'drive_file_id' => ! empty($post['drive_file_id']) ? (string) $post['drive_file_id'] : null,
                    'drive_file_name' => ! empty($post['drive_file_name']) ? (string) $post['drive_file_name'] : null,
                    'drive_file_url' => ! empty($post['drive_file_url']) ? (string) $post['drive_file_url'] : null,
                    'drive_mime_type' => ! empty($post['drive_mime_type']) ? (string) $post['drive_mime_type'] : null,
                    'drive_thumbnail_file_id' => ! empty($post['drive_thumbnail_file_id']) ? (string) $post['drive_thumbnail_file_id'] : null,
                    // Drafts only; never schedule or publish.
                    'status' => 'draft',
                    'production_stage' => $story->production_stage ?: 'script',
                    'scheduled_at' => null,
                ];

                $scored = $this->growth->scoreContent($data);
                $created[] = SocialContent::create(array_merge($data, $scored))->load('account:id,platform,account_name,handle');
            }

            return $created;
        });
    }

    /**
     * Format a story for API / MCP responses with Drive inspection, suggested stage, and platform chips.
     */
    public function present(SocialStory $story, ?array $inspection = null, bool $includeFiles = false): array
    {
        $inspection ??= $this->stageService->inspectStory($story);
        $posts = $story->relationLoaded('posts')
            ? $story->posts
            : $story->posts()->with('account:id,platform,account_name,handle,analytics_synced_at,last_synced_at')->get();

        $viewsValues = $posts->map(fn (SocialContent $p) => $p->views_count)->filter(fn ($v) => $v !== null);
        $likesValues = $posts->map(fn (SocialContent $p) => $p->likes_count)->filter(fn ($v) => $v !== null);
        $totalViews = $viewsValues->isEmpty() ? null : (int) $viewsValues->sum();
        $totalLikes = $likesValues->isEmpty() ? null : (int) $likesValues->sum();

        $platformsLive = $posts
            ->filter(fn (SocialContent $p) => $p->status === 'published' || $p->isLive())
            ->pluck('platform')
            ->unique()
            ->values()
            ->all();

        $platformStatuses = [];
        foreach (['instagram', 'facebook', 'youtube'] as $plat) {
            $platPosts = $posts->where('platform', $plat);
            $status = match (true) {
                $platPosts->isEmpty() => 'not_posted',
                $platPosts->contains(fn (SocialContent $p) => $p->status === 'published' || $p->isLive()) => 'live',
                $platPosts->contains(fn (SocialContent $p) => $p->publish_state === 'failed' || ! empty($p->publish_error)) => 'failed',
                $platPosts->contains(fn (SocialContent $p) => $p->status === 'scheduled') => 'scheduled',
                default => 'draft',
            };
            $platformStatuses[$plat] = $status;
        }

        $arr = [
            'id' => $story->id,
            'social_brand_id' => $story->social_brand_id,
            'brand' => $story->relationLoaded('brand') && $story->brand
                ? ['id' => $story->brand->id, 'name' => $story->brand->name]
                : null,
            'title' => $story->title,
            'drive_folder_id' => $story->drive_folder_id,
            'production_stage' => $story->production_stage ?: 'script',
            'suggested_production_stage' => $inspection['suggested_stage'],
            'production_assets' => $inspection['assets'],
            'script_approved_at' => $story->script_approved_at?->toIso8601String(),
            'notes' => $story->notes,
            'series' => $story->series,
            'labels' => array_values($story->labels ?? []),
            'total_views' => $totalViews,
            'total_likes' => $totalLikes,
            'platforms_live' => $platformsLive,
            'platform_statuses' => $platformStatuses,
            'posts_count' => $posts->count(),
            'posts' => $posts->map(fn (SocialContent $p) => [
                'id' => $p->id,
                'social_account_id' => $p->social_account_id,
                'account' => $p->relationLoaded('account') && $p->account
                    ? $p->account->only(['id', 'platform', 'account_name', 'handle'])
                    : null,
                'platform' => $p->platform,
                'content_type' => $p->content_type,
                'title' => $p->title,
                'status' => $p->status,
                'publish_state' => $p->publish_state,
                'publish_error' => $p->publish_error,
                'scheduled_at' => $p->scheduled_at?->toIso8601String(),
                'published_at' => $p->published_at?->toIso8601String(),
                'published_url' => $p->published_url,
                'drive_file_id' => $p->drive_file_id,
                'drive_file_name' => $p->drive_file_name,
                'drive_thumbnail_file_id' => $p->drive_thumbnail_file_id,
                'is_trial_reel' => (bool) $p->is_trial_reel,
                'seo_score' => $p->seo_score,
                'views' => $p->views_count,
                'likes' => $p->likes_count,
                'comments' => $p->comments_count,
                'shares' => $p->shares_count,
                'saves' => $p->saves_count,
                'reposts' => $p->reposts_count,
                'last_synced_at' => ($p->relationLoaded('account') && $p->account?->analytics_synced_at)
                    ? $p->account->analytics_synced_at->toIso8601String()
                    : ($p->relationLoaded('account') && $p->account?->last_synced_at
                        ? $p->account->last_synced_at->toIso8601String()
                        : null),
            ])->values()->all(),
            'created_at' => $story->created_at?->toIso8601String(),
            'updated_at' => $story->updated_at?->toIso8601String(),
        ];

        if ($includeFiles) {
            $arr['drive_files'] = $inspection['files'];
        }

        return $arr;
    }

    public function normalizeLabels(mixed $labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        return collect($labels)
            ->map(fn ($l) => trim((string) $l))
            ->filter()
            ->unique(fn ($l) => strtolower($l))
            ->values()
            ->all();
    }

    protected function defaultContentType(string $platform): string
    {
        return match ($platform) {
            'youtube' => 'short',
            'instagram' => 'reel',
            default => 'reel',
        };
    }
}
