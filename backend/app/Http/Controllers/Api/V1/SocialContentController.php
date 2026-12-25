<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AppliesResourcePolicy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\StoreSocialContentRequest;
use App\Http\Requests\Social\UpdateSocialContentRequest;
use App\Models\GoogleDriveFile;
use App\Models\SocialAccount;
use App\Models\SocialContent;
use RuntimeException;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;
use App\Models\GoogleDriveConnection;
use App\Models\Workspace;
use App\Services\ActivityLogService;
use App\Services\GoogleDriveService;
use App\Services\PrePublishCheckService;
use App\Services\ProductionStageService;
use App\Services\SocialGrowthService;
use App\Services\SocialPublishService;
use App\Services\SocialStoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Throwable;

class SocialContentController extends Controller implements HasMiddleware
{
    use AppliesResourcePolicy;

    public function __construct(
        protected SocialGrowthService $growth,
        protected GoogleDriveService $drive,
        protected SocialPublishService $publisher,
        protected ActivityLogService $audit,
        protected ProductionStageService $stageService,
        protected SocialStoryService $storyService,
    ) {
    }

    public static function middleware(): array
    {
        return static::resourcePolicy(SocialContent::class, 'social_content');
    }

    public function index(Request $request): JsonResponse
    {
        $query = SocialContent::query()->with([
            'account:id,platform,account_name,handle',
            'story:id,title,production_stage,notes,series,labels,drive_folder_id,script_approved_at',
        ]);

        if ($accountId = $request->query('social_account_id')) {
            $query->where('social_account_id', $accountId);
        }
        if ($storyId = $request->query('story_id')) {
            $query->where('story_id', (int) $storyId);
        }
        if ($platform = $request->query('platform')) {
            $query->where('platform', $platform);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($stage = $request->query('production_stage')) {
            $query->where(function ($sub) use ($stage) {
                $sub->whereHas('story', fn ($sq) => $sq->where('production_stage', $stage))
                    ->orWhere(fn ($pq) => $pq->whereNull('story_id')->where('production_stage', $stage));
            });
        }

        $items = $query->latest()->get();
        $stageInfo = $this->stageService->inspectMany($items);
        $thumbIds = $items->pluck('drive_thumbnail_file_id')
            ->concat($items->pluck('drive_media')->filter()->flatten(1)->pluck('id'))->filter()->unique()->values()->all();
        $thumbFiles = ! empty($thumbIds)
            ? GoogleDriveFile::query()->whereIn('drive_file_id', $thumbIds)->get()->keyBy('drive_file_id')
            : collect();

        $data = $items->map(fn (SocialContent $item) => $this->enrichContent($item, $thumbFiles, $stageInfo));

        return response()->json([
            'data' => $data,
        ]);
    }

    public function store(StoreSocialContentRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (array_key_exists('scheduled_at', $data)) {
            $tz = $request->user()?->workspace?->resolvedTimezone();
            $data['scheduled_at'] = Workspace::parseInTimezone($data['scheduled_at'], $tz);
        }
        $data = $this->withCarouselSlides($data, $data['platform']);

        $draftModel = new SocialContent($data);
        $inspection = $this->stageService->inspect($draftModel);
        $explicitStage = array_key_exists('production_stage', $data) && $data['production_stage'] !== null;
        $data['production_stage'] = $this->stageService->resolveAutoStage(
            $data['production_stage'] ?? 'script',
            $inspection['assets'],
            $explicitStage
        );

        if (! empty($data['story_id'])) {
            try {
                if (($data['status'] ?? 'draft') !== 'published') {
                    $this->storyService->assertUniqueUnpublishedAccount((int) $data['story_id'], (int) $data['social_account_id']);
                }
                if (($data['status'] ?? 'draft') === 'scheduled') {
                    $this->storyService->assertStoryReadyForPost((int) $data['story_id'], 'scheduled');
                }
            } catch (InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } elseif (($data['status'] ?? 'draft') === 'scheduled' && $data['production_stage'] !== 'ready') {
            return response()->json([
                'message' => "Only items in the 'ready' production stage can be scheduled (current stage: {$data['production_stage']}).",
            ], 422);
        }

        $scored = $this->growth->scoreContent($data);

        $content = SocialContent::create(array_merge($data, $scored));
        $this->audit->log('social_content_created', $content, "Created {$content->platform} content: {$content->title}");

        $arr = $content->load([
            'account:id,platform,account_name,handle',
            'story:id,title,production_stage,notes,series,labels,drive_folder_id,script_approved_at',
        ])->toArray();
        $arr['suggested_production_stage'] = $inspection['suggested_stage'];
        $arr['production_assets'] = $inspection['assets'];

        return response()->json([
            'data' => $arr,
        ], 201);
    }

    public function show(SocialContent $socialContent): JsonResponse
    {
        $socialContent->load([
            'account:id,platform,account_name,handle',
            'story:id,title,production_stage,notes,series,labels,drive_folder_id,script_approved_at',
        ]);
        $items = collect([$socialContent]);
        $stageInfo = $this->stageService->inspectMany($items);
        $thumbIds = collect([$socialContent->drive_thumbnail_file_id])
            ->concat(collect($socialContent->drive_media ?? [])->pluck('id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $thumbFiles = ! empty($thumbIds)
            ? GoogleDriveFile::query()->whereIn('drive_file_id', $thumbIds)->get()->keyBy('drive_file_id')
            : collect();

        return response()->json([
            'data' => $this->enrichContent($socialContent, $thumbFiles, $stageInfo),
        ]);
    }

    protected function enrichContent(SocialContent $item, \Illuminate\Support\Collection $thumbFiles, array $stageInfo): array
    {
        $arr = $item->toArray();
        $info = $stageInfo[$item->id] ?? null;
        if ($item->story_id && $item->story) {
            $arr['production_stage'] = $item->story->production_stage ?: 'script';
            $arr['notes'] = $item->story->notes;
        }
        $arr['suggested_production_stage'] = $info['suggested_stage'] ?? $arr['production_stage'];
        $arr['production_assets'] = $info['assets'] ?? null;
        $arr['drive_media'] = array_map(
            fn ($slide) => $slide + ['thumbnail_url' => $thumbFiles->get($slide['id'])?->thumbnail_url],
            $item->drive_media ?? []
        );
        if ($item->drive_thumbnail_file_id) {
            $file = $thumbFiles->get($item->drive_thumbnail_file_id);
            $arr['drive_thumbnail_meta'] = [
                'file_id' => $item->drive_thumbnail_file_id,
                'name' => $file?->name ?? 'Attached Drive Thumbnail',
                'mime_type' => $file?->mime_type,
                'size' => $file?->size,
                'thumbnail_url' => $file?->thumbnail_url ?: URL::temporarySignedRoute('social.drive.temp-media', now()->addMinutes(60), [
                    'workspaceId' => $item->workspace_id,
                    'fileId' => $item->drive_thumbnail_file_id,
                ]),
                'web_view_url' => $file?->web_view_url,
            ];
        } else {
            $arr['drive_thumbnail_meta'] = null;
        }

        return $arr;
    }

    public function update(UpdateSocialContentRequest $request, SocialContent $socialContent): JsonResponse
    {
        if ($socialContent->isPublishLocked()) {
            return response()->json(['message' => 'This post is being published. Wait for it to finish, then try again.'], 409);
        }

        $data = $request->validated();
        if (array_key_exists('scheduled_at', $data)) {
            $tz = $request->user()?->workspace?->resolvedTimezone();
            $data['scheduled_at'] = Workspace::parseInTimezone($data['scheduled_at'], $tz);
        }
        $data = $this->withCarouselSlides($data, $data['platform'] ?? $socialContent->platform);
        $merged = array_merge($socialContent->toArray(), $data);

        $tempModel = new SocialContent($merged);
        $inspection = $this->stageService->inspect($tempModel);
        $explicitStage = array_key_exists('production_stage', $data) && $data['production_stage'] !== null;
        $data['production_stage'] = $this->stageService->resolveAutoStage(
            $data['production_stage'] ?? $socialContent->production_stage,
            $inspection['assets'],
            $explicitStage
        );

        $nextStatus = $data['status'] ?? $socialContent->status;
        $nextStoryId = array_key_exists('story_id', $data) ? $data['story_id'] : $socialContent->story_id;
        $nextAccountId = $data['social_account_id'] ?? $socialContent->social_account_id;

        if ($nextStoryId) {
            try {
                if ($nextStatus !== 'published') {
                    $this->storyService->assertUniqueUnpublishedAccount((int) $nextStoryId, (int) $nextAccountId, $socialContent->id);
                }
                if ($nextStatus === 'scheduled') {
                    $this->storyService->assertStoryReadyForPost((int) $nextStoryId, 'scheduled');
                }
            } catch (InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } elseif ($nextStatus === 'scheduled' && $data['production_stage'] !== 'ready') {
            return response()->json([
                'message' => "Only items in the 'ready' production stage can be scheduled (current stage: {$data['production_stage']}).",
            ], 422);
        }

        $merged = array_merge($socialContent->toArray(), $data);
        $scored = $this->growth->scoreContent($merged);

        $socialContent->update(array_merge($data, $scored));
        if ($socialContent->status === 'published') {
            $this->storyService->markPublishedIfLive($socialContent);
        }
        $this->audit->log('social_content_updated', $socialContent, "Updated {$socialContent->platform} content: {$socialContent->title}");

        $arr = $socialContent->fresh()->load([
            'account:id,platform,account_name,handle',
            'story:id,title,production_stage,notes,series,labels,drive_folder_id,script_approved_at',
        ])->toArray();
        $arr['suggested_production_stage'] = $inspection['suggested_stage'];
        $arr['production_assets'] = $inspection['assets'];

        return response()->json([
            'data' => $arr,
        ]);
    }

    public function destroy(SocialContent $socialContent): JsonResponse
    {
        if ($socialContent->isPublishLocked()) {
            return response()->json(['message' => 'This post is being published. Wait for it to finish, then try again.'], 409);
        }

        $title = $socialContent->title;
        $socialContent->delete();
        $this->audit->log('social_content_deleted', $socialContent, "Deleted social content: {$title}");

        return response()->json(null, 204);
    }

    public function share(Request $request, SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('create', SocialContent::class);

        $workspaceId = $request->user()?->workspace_id;
        $validated = $request->validate([
            'target_account_ids' => ['required', 'array', 'min:1'],
            'target_account_ids.*' => [
                'integer',
                Rule::exists('social_accounts', 'id')->where('workspace_id', $workspaceId),
            ],
            'publish_now' => ['sometimes', 'boolean'],
            'youtube_privacy' => ['sometimes', Rule::in(['private', 'unlisted', 'public'])],
        ]);

        $publishNow = (bool) ($validated['publish_now'] ?? false);
        $ytPrivacy = $validated['youtube_privacy'] ?? 'private';

        $created = [];
        $errors = [];

        foreach (array_unique($validated['target_account_ids']) as $accountId) {
            $target = SocialAccount::find($accountId);
            if (! $target) {
                continue;
            }

            $data = $this->growth->adaptContentForAccount($socialContent, $target);

            $scored = $this->growth->scoreContent($data);
            $clone = SocialContent::create(array_merge($data, $scored));

            if ($publishNow) {
                try {
                    $clone = $this->publisher->queue($clone, $ytPrivacy);
                } catch (Throwable $e) {
                    $errors[] = "{$target->account_name} ({$target->platform}): {$e->getMessage()}";
                }
            }

            $created[] = $clone->load('account:id,platform,account_name,handle');
        }

        $this->audit->log('social_content_shared', $socialContent, "Shared '{$socialContent->title}' to ".count($created).' channel(s)');
        app(\App\Services\NotificationService::class)->notifyWorkspace(
            (int) $workspaceId,
            'social_publish',
            count($errors) > 0 ? 'post_share_partial' : 'post_shared',
            count($errors) > 0 ? 'warning' : 'success',
            'Cross-posted to ' . count($created) . ' channel(s)',
            count($errors) > 0
                ? "Shared '{$socialContent->title}' with " . count($errors) . ' error(s).'
                : "'{$socialContent->title}' was cloned/shared across " . count($created) . ' channel(s).',
            '/social?tab=content',
            ['social_content_id' => $socialContent->id]
        );

        return response()->json([
            'data' => [
                'created' => $created,
                'errors' => $errors,
            ],
        ], 201);
    }

    public function updateFirstComment(Request $request, SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $validated = $request->validate([
            'first_comment' => ['required', 'string', 'max:2000'],
            'pin_first_comment' => ['sometimes', 'boolean'],
        ]);

        $socialContent->update([
            'first_comment' => $validated['first_comment'],
            'pin_first_comment' => $validated['pin_first_comment'] ?? $socialContent->pin_first_comment,
        ]);

        try {
            $updated = $this->drive->postOrUpdateFirstComment($socialContent->fresh());
            $this->audit->log('social_first_comment_updated', $updated, "Updated first comment on '{$updated->title}'");

            return response()->json(['data' => $updated]);
        } catch (Throwable $e) {
            $socialContent->forceFill(['first_comment_error' => $e->getMessage()])->save();
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function duplicate(SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('create', SocialContent::class);

        $copyTitle = mb_substr($socialContent->title ?: 'Untitled', 0, 248) . ' (Copy)';
        $data = [
            'social_account_id' => $socialContent->social_account_id,
            'platform' => $socialContent->platform,
            'content_type' => $socialContent->content_type,
            'title' => $copyTitle,
            'description' => $socialContent->description,
            'notes' => $socialContent->notes,
            'first_comment' => $socialContent->first_comment,
            'pin_first_comment' => $socialContent->pin_first_comment,
            'contains_ai_content' => $socialContent->contains_ai_content,
            'is_trial_reel' => $socialContent->is_trial_reel,
            'trial_graduation_strategy' => $socialContent->trial_graduation_strategy ?: 'SS_PERFORMANCE',
            'hook' => $socialContent->hook,
            'script' => $socialContent->script,
            'tags' => $socialContent->tags ?? [],
            'hashtags' => $socialContent->hashtags ?? [],
            'thumbnail_url' => $socialContent->thumbnail_url,
            'drive_folder_id' => $socialContent->drive_folder_id,
            'drive_folder_name' => $socialContent->drive_folder_name,
            'drive_file_id' => $socialContent->drive_file_id,
            'drive_file_name' => $socialContent->drive_file_name,
            'drive_file_url' => $socialContent->drive_file_url,
            'drive_mime_type' => $socialContent->drive_mime_type,
            'drive_thumbnail_file_id' => $socialContent->drive_thumbnail_file_id,
            'drive_media' => $socialContent->drive_media,
            'target_keyword' => $socialContent->target_keyword,
            'status' => 'draft',
            'production_stage' => $socialContent->production_stage ?: 'script',
            'scheduled_at' => null,
            'published_at' => null,
            'youtube_video_id' => null,
            'instagram_media_id' => null,
            'published_url' => null,
            'first_comment_id' => null,
            'publish_error' => null,
            'first_comment_error' => null,
            'views_count' => 0,
            'likes_count' => 0,
            'comments_count' => 0,
        ];

        $scored = $this->growth->scoreContent($data);
        $copy = SocialContent::create(array_merge($data, $scored));
        $this->audit->log('social_content_duplicated', $copy, "Duplicated #{$socialContent->id} as #{$copy->id}: {$copy->title}");

        return response()->json([
            'data' => $copy->load('account:id,platform,account_name,handle'),
        ], 201);
    }

    public function prePublishCheck(SocialContent $socialContent, PrePublishCheckService $checker): JsonResponse
    {
        Gate::authorize('view', $socialContent);

        $result = $checker->check($socialContent);

        return response()->json([
            'data' => array_merge($result, [
                'content' => $socialContent->fresh()->load('account:id,platform,account_name,handle'),
            ]),
        ]);
    }

    /** Turn the chosen Drive file IDs into stored slides. */
    protected function withCarouselSlides(array $data, string $platform): array
    {
        if (! array_key_exists('drive_media_ids', $data)) {
            return $data;
        }
        $ids = $data['drive_media_ids'];
        unset($data['drive_media_ids']);
        if ($ids && $platform === 'youtube') {
            throw ValidationException::withMessages(['drive_media_ids' => 'YouTube does not support photo posts.']);
        }
        try {
            $data['drive_media'] = app(GoogleDriveService::class)->resolveSlides(GoogleDriveConnection::query()->first(), $ids, $platform) ?: null;
        } catch (InvalidArgumentException | RuntimeException $e) {
            throw ValidationException::withMessages(['drive_media_ids' => $e->getMessage()]);
        }

        return $data;
    }

    public function detectProductionStage(SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $inspection = $this->stageService->inspect($socialContent);
        $resolved = $this->stageService->resolveAutoStage($socialContent->production_stage, $inspection['assets'], false);

        if ($resolved !== $socialContent->production_stage) {
            $socialContent->forceFill(['production_stage' => $resolved])->save();
        }

        $arr = $socialContent->fresh()->load('account:id,platform,account_name,handle')->toArray();
        $arr['suggested_production_stage'] = $inspection['suggested_stage'];
        $arr['production_assets'] = $inspection['assets'];

        return response()->json(['data' => $arr]);
    }

    protected function mapContentTypeForPlatform(string $type, string $platform): string
    {
        if ($platform === 'youtube') {
            return in_array($type, ['reel', 'short'], true) ? 'short' : 'video';
        }
        if ($platform === 'instagram') {
            return in_array($type, ['short', 'video', 'reel'], true) ? 'reel' : (in_array($type, ['carousel', 'post'], true) ? $type : 'post');
        }

        return in_array($type, ['reel', 'post', 'video'], true) ? $type : 'post';
    }
}
