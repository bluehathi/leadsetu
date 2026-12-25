<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\PublishException;
use App\Http\Controllers\Controller;
use App\Models\GoogleDriveConnection;
use App\Models\GoogleDriveFile;
use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Services\ActivityLogService;
use App\Services\GoogleDriveService;
use App\Services\NotificationService;
use App\Services\SocialPublishService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Throwable;

class GoogleDriveController extends Controller
{
    public function __construct(
        protected GoogleDriveService $drive,
        protected SocialPublishService $publisher,
        protected ActivityLogService $audit,
        protected NotificationService $notifications,
    ) {
    }

    public function status(): JsonResponse
    {
        Gate::authorize('viewAny', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();

        $needsReconnect = false;
        $reconnectReason = null;
        if ($conn) {
            if (! $conn->access_token) {
                $needsReconnect = true;
                $reconnectReason = 'Google Drive is not connected.';
            } elseif ($conn->token_expires_at && $conn->token_expires_at->isPast()) {
                try {
                    $this->drive->ensureFreshToken($conn);
                    $conn->refresh();
                } catch (Throwable $e) {
                    $needsReconnect = true;
                    $reconnectReason = $e->getMessage();
                }
            }
        }

        return response()->json([
            'data' => $conn ? [
                'connected' => true,
                'needs_reconnect' => $needsReconnect,
                'reconnect_reason' => $reconnectReason,
                'google_email' => $conn->google_email,
                'default_folder_id' => $conn->default_folder_id,
                'default_folder_name' => $conn->default_folder_name,
                'favorite_folders' => $conn->favorite_folders ?? [],
                'lock_to_default_folder' => (bool) $conn->lock_to_default_folder,
                'connected_at' => $conn->updated_at?->toIso8601String(),
            ] : [
                'connected' => false,
                'needs_reconnect' => false,
                'reconnect_reason' => null,
                'google_email' => null,
                'default_folder_id' => null,
                'default_folder_name' => null,
                'favorite_folders' => [],
                'lock_to_default_folder' => false,
            ],
        ]);
    }

    public function toggleFavorite(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        $folderId = (string) $request->input('folder_id');
        $folderName = (string) $request->input('folder_name');
        if (! $folderId || ! $folderName) {
            return response()->json(['message' => 'folder_id and folder_name are required.'], 422);
        }

        if ($conn->lock_to_default_folder && $conn->default_folder_id) {
            if (! $this->drive->isFolderWithinTree($conn->workspace_id, $conn->default_folder_id, $folderId)) {
                return response()->json(['message' => 'Access is locked to the default Google Drive folder.'], 403);
            }
        }

        $favorites = collect($conn->favorite_folders ?? []);
        $exists = $favorites->contains(fn ($f) => ($f['id'] ?? null) === $folderId);

        if ($exists) {
            $favorites = $favorites->reject(fn ($f) => ($f['id'] ?? null) === $folderId)->values();
            if ($conn->default_folder_id === $folderId) {
                $conn->default_folder_id = null;
                $conn->default_folder_name = null;
            }
        } else {
            $favorites->push(['id' => $folderId, 'name' => $folderName]);
        }

        $conn->favorite_folders = $favorites->all();
        $conn->save();

        return response()->json([
            'data' => [
                'default_folder_id' => $conn->default_folder_id,
                'default_folder_name' => $conn->default_folder_name,
                'favorite_folders' => $conn->favorite_folders ?? [],
            ],
        ]);
    }

    public function setDefaultFolder(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        if ($conn->lock_to_default_folder) {
            return response()->json(['message' => 'Unlock the folder with your portal password before changing the default folder.'], 403);
        }

        $folderId = $request->input('folder_id') ?: null;
        $folderName = $request->input('folder_name') ?: null;

        $conn->default_folder_id = $folderId;
        $conn->default_folder_name = $folderName;
        $conn->lock_to_default_folder = (bool) $folderId;

        if ($folderId && $folderName) {
            $favorites = collect($conn->favorite_folders ?? []);
            if (! $favorites->contains(fn ($f) => ($f['id'] ?? null) === $folderId)) {
                $favorites->push(['id' => $folderId, 'name' => $folderName]);
                $conn->favorite_folders = $favorites->all();
            }
        }

        $conn->save();

        if ($conn->lock_to_default_folder) {
            $this->drive->pruneOutsideLockedFolder($conn);
        }

        return response()->json([
            'data' => [
                'default_folder_id' => $conn->default_folder_id,
                'default_folder_name' => $conn->default_folder_name,
                'favorite_folders' => $conn->favorite_folders ?? [],
                'lock_to_default_folder' => (bool) $conn->lock_to_default_folder,
            ],
        ]);
    }

    public function toggleLockFolder(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        $locked = $request->boolean('locked');
        if ($locked && ! $conn->default_folder_id) {
            return response()->json(['message' => 'Set a default folder before locking access.'], 422);
        }

        if (! $locked && $conn->lock_to_default_folder) {
            $password = (string) $request->input('password', '');
            if ($password === '' || ! Hash::check($password, (string) $request->user()?->password)) {
                return response()->json(['message' => 'Incorrect portal password.'], 422);
            }
        }

        $conn->lock_to_default_folder = $locked;
        $conn->save();

        if ($locked) {
            $this->drive->pruneOutsideLockedFolder($conn);
        }

        return response()->json([
            'data' => [
                'lock_to_default_folder' => (bool) $conn->lock_to_default_folder,
            ],
        ]);
    }

    public function oauthUrl(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        try {
            return response()->json([
                'data' => ['url' => $this->drive->getAuthUrl($request->user())],
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function files(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $files = $this->drive->listFiles(
                $conn,
                $request->query('folder_id') ?: null,
                $request->query('search') ?: null,
                $request->boolean('refresh'),
                $request->boolean('setup'),
            );

            return response()->json(['data' => $files]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function createFolder(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_folder_id' => ['nullable', 'string', 'max:255'],
        ]);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $folder = $this->drive->createFolder($conn, $validated['name'], $validated['parent_folder_id'] ?? null);
            $this->audit->log('google_drive_folder_created', $conn, "Created Google Drive folder '{$folder['name']}'");

            return response()->json(['data' => $folder], 201);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function uploadFile(Request $request): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:512000'],
            'parent_folder_id' => ['nullable', 'string', 'max:255'],
        ]);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $uploaded = $this->drive->uploadFile($conn, $request->file('file'), $validated['parent_folder_id'] ?? null);
            $this->audit->log('google_drive_file_uploaded', $conn, "Uploaded '{$uploaded['name']}' to Google Drive");

            return response()->json(['data' => $uploaded], 201);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function renameFile(Request $request, string $fileId): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $updated = $this->drive->renameFile($conn, $fileId, $validated['name']);
            $this->audit->log('google_drive_file_renamed', $conn, "Renamed Google Drive item {$fileId} to '{$updated['name']}'");

            return response()->json(['data' => $updated]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function moveFile(Request $request, string $fileId): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $validated = $request->validate([
            'target_folder_id' => ['required', 'string', 'max:255'],
        ]);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $updated = $this->drive->moveFile($conn, $fileId, $validated['target_folder_id']);
            $this->audit->log('google_drive_file_moved', $conn, "Moved Google Drive item {$fileId} to {$validated['target_folder_id']}");

            return response()->json(['data' => $updated]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function deleteFile(Request $request, string $fileId): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if (! $conn) {
            return response()->json(['message' => 'Google Drive is not connected.'], 422);
        }

        try {
            $permanent = $request->boolean('permanent');
            $result = $this->drive->deleteFile($conn, $fileId, $permanent);
            $this->audit->log('google_drive_file_deleted', $conn, ($permanent ? 'Permanently deleted' : 'Trashed')." Google Drive item {$fileId}");

            return response()->json(['data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function disconnect(): JsonResponse
    {
        Gate::authorize('create', SocialAccount::class);

        $conn = GoogleDriveConnection::query()->first();
        if ($conn?->lock_to_default_folder) {
            return response()->json(['message' => 'Unlock the folder with your portal password before disconnecting Google Drive.'], 403);
        }

        GoogleDriveFile::query()->delete();
        GoogleDriveConnection::query()->delete();

        return response()->json(null, 204);
    }

    public function tempMedia(Request $request, int $workspaceId, string $fileId)
    {
        try {
            if ($request->query('format') === 'jpg') {
                return response($this->drive->jpegForSignedProxy($workspaceId, $fileId), 200, ['Content-Type' => 'image/jpeg']);
            }
            $media = $this->drive->streamFileForSignedProxy($workspaceId, $fileId);
            $headers = ['Content-Type' => $media['content_type']];
            if (! empty($media['content_length'])) {
                $headers['Content-Length'] = $media['content_length'];
            }

            return response()->stream(function () use ($media) {
                $stream = $media['stream'];
                while (! $stream->eof()) {
                    echo $stream->read(65536);
                    flush();
                }
            }, 200, $headers);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function publishToYouTube(Request $request, SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $validated = $request->validate([
            'privacy_status' => ['nullable', 'in:public,unlisted,private'],
        ]);

        try {
            $queued = $this->publisher->queue($socialContent, $validated['privacy_status'] ?? 'private');
        } catch (PublishException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->log('social_content_publish_requested', $queued, "Requested publishing of '{$queued->title}' to {$queued->platform}");

        return response()->json(['data' => $queued], 202);
    }

    /** Record whether a post that LeadSetu could not confirm is live. */
    public function resolvePublish(Request $request, SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $validated = $request->validate([
            'is_live' => ['required', 'boolean'],
            'published_url' => ['nullable', 'url', 'max:500'],
        ]);

        try {
            $updated = $this->publisher->resolveReview($socialContent, (bool) $validated['is_live'], $validated['published_url'] ?? null);
        } catch (PublishException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->audit->log(
            'social_content_publish_resolved',
            $updated,
            $validated['is_live'] ? "Confirmed '{$updated->title}' is live" : "Confirmed '{$updated->title}' is not live and requested publishing again",
        );

        return response()->json(['data' => $updated]);
    }

    public function updateLiveYouTube(Request $request, SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $validated = $request->validate([
            'privacy_status' => ['nullable', 'in:public,unlisted,private'],
        ]);

        try {
            $updated = $this->drive->updateLiveYouTubeVideo($socialContent, $validated['privacy_status'] ?? null);
            $this->audit->log('youtube_video_updated', $updated, "Updated live YouTube video metadata for {$updated->title} ({$updated->youtube_video_id})");

            return response()->json(['data' => $updated]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updateLiveFacebook(SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        try {
            $updated = $this->drive->updateLiveFacebookPost($socialContent);
            $this->audit->log('facebook_post_updated', $updated, "Updated live Facebook post caption for {$updated->title}");

            return response()->json(['data' => $updated]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function syncYouTubeToPlanner(Request $request, SocialAccount $socialAccount): JsonResponse
    {
        Gate::authorize('create', SocialContent::class);

        $limit = max(1, min(500, (int) $request->input('limit', 200)));

        try {
            $result = $this->drive->syncYouTubeVideosToPlanner($socialAccount, $limit);
            $this->audit->log('youtube_videos_synced_to_planner', $socialAccount, "Synced YouTube videos to Content Planner ({$result['linked']} linked, {$result['imported']} imported)");
            $this->notifications->notifyWorkspace(
                (int) $socialAccount->workspace_id,
                'growth_studio',
                'youtube_planner_synced',
                'info',
                'YouTube synced to Content Planner',
                "{$socialAccount->account_name}: {$result['imported']} imported, {$result['linked']} linked, {$result['updated']} updated.",
                '/social?tab=content',
                ['social_account_id' => $socialAccount->id, 'platform' => 'youtube']
            );

            return response()->json(['data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function syncInstagramToPlanner(
        Request $request,
        SocialAccount $socialAccount,
        \App\Services\SocialOAuthSyncService $socialSync
    ): JsonResponse {
        Gate::authorize('create', SocialContent::class);

        $limit = max(1, min(1000, (int) $request->input('limit', 500)));
        $fullSync = $request->boolean('full');

        try {
            $result = $socialSync->syncInstagramMediaToPlanner($socialAccount, $limit, $fullSync);
            $this->audit->log('instagram_media_synced_to_planner', $socialAccount, "Synced Instagram media to Content Planner ({$result['linked']} linked, {$result['imported']} imported)");
            $this->notifications->notifyWorkspace(
                (int) $socialAccount->workspace_id,
                'growth_studio',
                'instagram_planner_synced',
                'info',
                'Instagram synced to Content Planner',
                "{$socialAccount->handle}: {$result['imported']} imported, {$result['linked']} linked, {$result['updated']} updated.",
                '/social?tab=content',
                ['social_account_id' => $socialAccount->id, 'platform' => 'instagram']
            );

            return response()->json(['data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
