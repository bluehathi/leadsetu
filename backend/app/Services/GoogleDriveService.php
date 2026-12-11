<?php

namespace App\Services;

use App\Models\GoogleDriveConnection;
use App\Models\GoogleDriveFile;
use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use RuntimeException;

class GoogleDriveService
{
    public function __construct(
        protected SocialOAuthSyncService $socialSync,
    ) {
    }

    public function getAuthUrl(User $user): string
    {
        $clientId = config('services.youtube.client_id');
        $redirect = config('services.youtube.redirect') ?: url('/api/v1/social/oauth/youtube/callback');
        if (! $clientId) {
            throw new RuntimeException('YOUTUBE_CLIENT_ID is not configured in backend .env.');
        }

        $state = Crypt::encryptString(json_encode([
            'flow' => 'google_drive',
            'user_id' => $user->id,
            'workspace_id' => $user->workspace_id,
            'issued_at' => now()->timestamp,
        ]));

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive https://www.googleapis.com/auth/userinfo.email',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    public function isDriveState(string $encryptedState): bool
    {
        try {
            $payload = json_decode(Crypt::decryptString($encryptedState), true);
            return is_array($payload) && ($payload['flow'] ?? null) === 'google_drive';
        } catch (\Throwable) {
            return false;
        }
    }

    public function handleCallback(string $code, string $encryptedState): GoogleDriveConnection
    {
        $payload = json_decode(Crypt::decryptString($encryptedState), true);
        if (! is_array($payload) || ($payload['flow'] ?? null) !== 'google_drive') {
            throw new RuntimeException('Invalid Google Drive OAuth state.');
        }

        $workspaceId = (int) $payload['workspace_id'];
        $userId = (int) $payload['user_id'];
        $redirect = config('services.youtube.redirect') ?: url('/api/v1/social/oauth/youtube/callback');

        $tokenResp = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.youtube.client_id'),
            'client_secret' => config('services.youtube.client_secret'),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirect,
        ]);

        if (! $tokenResp->successful()) {
            throw new RuntimeException('Failed to exchange Google Drive OAuth code.');
        }

        $tokens = $tokenResp->json();
        $accessToken = $tokens['access_token'] ?? null;
        $refreshToken = $tokens['refresh_token'] ?? null;
        $expiresAt = isset($tokens['expires_in']) ? now()->addSeconds((int) $tokens['expires_in']) : null;

        $userInfo = Http::withToken($accessToken)->get('https://www.googleapis.com/oauth2/v2/userinfo');
        $email = $userInfo->successful() ? ($userInfo->json('email') ?: null) : null;

        $conn = GoogleDriveConnection::withoutGlobalScopes()->firstOrNew([
            'workspace_id' => $workspaceId,
        ]);

        $conn->forceFill([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'google_email' => $email ?: $conn->google_email,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken ?: $conn->refresh_token,
            'token_expires_at' => $expiresAt,
        ]);
        $conn->save();

        return $conn;
    }

    public function ensureFreshToken(GoogleDriveConnection $conn): string
    {
        if (! $conn->access_token) {
            throw new RuntimeException('Google Drive is not connected.');
        }

        if ($conn->token_expires_at && $conn->token_expires_at->isPast()) {
            if (! $conn->refresh_token) {
                throw new RuntimeException('Google Drive token expired. Please reconnect Google Drive.');
            }

            $refreshResp = Http::asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.youtube.client_id'),
                'client_secret' => config('services.youtube.client_secret'),
                'refresh_token' => $conn->refresh_token,
                'grant_type' => 'refresh_token',
            ]);

            if (! $refreshResp->successful()) {
                throw new RuntimeException('Google Drive token expired. Please reconnect Google Drive.');
            }

            $conn->access_token = $refreshResp->json('access_token');
            if ($expiresIn = $refreshResp->json('expires_in')) {
                $conn->token_expires_at = now()->addSeconds((int) $expiresIn);
            }
            $conn->save();
        }

        return $conn->access_token;
    }

    public function listFiles(
        GoogleDriveConnection $conn,
        ?string $folderId = null,
        ?string $search = null,
        bool $forceRefresh = false,
        bool $setupMode = false
    ): array {
        $isLocked = (bool) ($conn->lock_to_default_folder && $conn->default_folder_id);
        if (! $setupMode) {
            $this->assertDriveLocked($conn);
        }

        $parent = $folderId ?: 'root';

        if ($isLocked) {
            if (! $folderId || $folderId === 'root') {
                $parent = $conn->default_folder_id;
            } elseif (! $this->isFolderWithinTree($conn->workspace_id, $conn->default_folder_id, $parent)) {
                throw new RuntimeException('Access is locked to the default Google Drive folder.');
            }
        }

        if (! $forceRefresh) {
            $query = GoogleDriveFile::query();
            if ($setupMode && ! $isLocked) {
                $query->where('is_folder', true);
            }
            if ($search) {
                $query->where('name', 'like', "%{$search}%");
                if ($isLocked) {
                    $allowedParents = $this->getDescendantFolderIds($conn->workspace_id, $conn->default_folder_id);
                    $query->whereIn('parent_folder_id', $allowedParents);
                }
            } else {
                $query->where('parent_folder_id', $parent);
            }

            $cached = $query->orderByDesc('is_folder')->orderByDesc('modified_time')->get();
            if ($cached->isNotEmpty()) {
                return [
                    'items' => $cached->map(fn (GoogleDriveFile $f) => [
                        'id' => $f->drive_file_id,
                        'name' => $f->name,
                        'mime_type' => $f->mime_type,
                        'is_folder' => $f->is_folder,
                        'is_video' => $f->is_video,
                        'is_image' => $f->is_image,
                        'size' => $f->size,
                        'thumbnail_url' => $f->thumbnail_url,
                        'web_view_url' => $f->web_view_url,
                        'modified_time' => $f->modified_time?->toIso8601String(),
                        'duration_millis' => $f->duration_millis,
                    ])->values()->all(),
                    'source' => 'cache',
                    'synced_at' => $cached->max('synced_at')?->toIso8601String(),
                ];
            }
        }

        $token = $this->ensureFreshToken($conn);

        $clauses = ['trashed = false'];
        if ($search) {
            $escaped = str_replace("'", "\\'", $search);
            $clauses[] = "name contains '{$escaped}'";
            if ($conn->lock_to_default_folder && $conn->default_folder_id) {
                $clauses[] = "'{$conn->default_folder_id}' in parents";
            }
        } else {
            $clauses[] = "'{$parent}' in parents";
        }
        $clauses[] = ($setupMode && ! $isLocked)
            ? "mimeType = 'application/vnd.google-apps.folder'"
            : "(mimeType = 'application/vnd.google-apps.folder' or mimeType contains 'video/' or mimeType contains 'image/')";

        $resp = Http::withToken($token)->get('https://www.googleapis.com/drive/v3/files', [
            'q' => implode(' and ', $clauses),
            'fields' => 'files(id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,videoMediaMetadata,parents)',
            'orderBy' => 'folder,modifiedTime desc',
            'pageSize' => 100,
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ]);

        if (! $resp->successful()) {
            $msg = $resp->json('error.message') ?: 'Failed to list Google Drive files.';
            throw new RuntimeException($msg);
        }

        $now = now();
        $items = collect($resp->json('files', []))->map(function (array $f) use ($conn, $parent, $search, $now) {
            $isFolder = ($f['mimeType'] ?? '') === 'application/vnd.google-apps.folder';
            $isVideo = str_starts_with((string) ($f['mimeType'] ?? ''), 'video/');
            $isImage = str_starts_with((string) ($f['mimeType'] ?? ''), 'image/');
            $itemParent = $search ? ($f['parents'][0] ?? $parent) : $parent;

            // Cache only folder/file metadata in DB — never copy file contents.
            $record = GoogleDriveFile::withoutGlobalScopes()->firstOrNew([
                'workspace_id' => $conn->workspace_id,
                'drive_file_id' => $f['id'],
            ]);
            $record->forceFill([
                'workspace_id' => $conn->workspace_id,
                'drive_file_id' => $f['id'],
                'parent_folder_id' => $itemParent,
                'name' => $f['name'],
                'mime_type' => $f['mimeType'],
                'is_folder' => $isFolder,
                'is_video' => $isVideo,
                'is_image' => $isImage,
                'size' => isset($f['size']) ? (int) $f['size'] : null,
                'thumbnail_url' => $f['thumbnailLink'] ?? null,
                'web_view_url' => $f['webViewLink'] ?? null,
                'modified_time' => isset($f['modifiedTime']) ? \Illuminate\Support\Carbon::parse($f['modifiedTime']) : null,
                'duration_millis' => isset($f['videoMediaMetadata']['durationMillis'])
                    ? (int) $f['videoMediaMetadata']['durationMillis']
                    : null,
                'synced_at' => $now,
            ])->save();

            return [
                'id' => $f['id'],
                'name' => $f['name'],
                'mime_type' => $f['mimeType'],
                'is_folder' => $isFolder,
                'is_video' => $isVideo,
                'is_image' => $isImage,
                'size' => isset($f['size']) ? (int) $f['size'] : null,
                'thumbnail_url' => $f['thumbnailLink'] ?? null,
                'web_view_url' => $f['webViewLink'] ?? null,
                'modified_time' => $f['modifiedTime'] ?? null,
                'duration_millis' => isset($f['videoMediaMetadata']['durationMillis'])
                    ? (int) $f['videoMediaMetadata']['durationMillis']
                    : null,
            ];
        })->values()->all();

        if (! $search) {
            $fetchedIds = array_column($items, 'id');
            GoogleDriveFile::withoutGlobalScopes()
                ->where('workspace_id', $conn->workspace_id)
                ->where('parent_folder_id', $parent)
                ->when(count($fetchedIds) > 0, fn ($q) => $q->whereNotIn('drive_file_id', $fetchedIds))
                ->delete();
        }

        return [
            'items' => $items,
            'source' => 'live',
            'synced_at' => $now->toIso8601String(),
        ];
    }

    public function isFolderWithinTree(int $workspaceId, string $rootFolderId, string $targetFolderId): bool
    {
        return in_array($targetFolderId, $this->getDescendantFolderIds($workspaceId, $rootFolderId), true);
    }

    /**
     * Return a cached GoogleDriveFile or fetch & cache its metadata directly from Google Drive API.
     */
    public function findOrFetchFile(GoogleDriveConnection $conn, string $fileId): ?GoogleDriveFile
    {
        $cached = GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $conn->workspace_id)
            ->where('drive_file_id', $fileId)
            ->first();

        if ($cached) {
            return $cached;
        }

        $token = $this->ensureFreshToken($conn);
        $resp = Http::withToken($token)->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
            'fields' => 'id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,videoMediaMetadata,parents,trashed',
            'supportsAllDrives' => 'true',
        ]);

        if (! $resp->successful()) {
            return null;
        }

        $f = $resp->json();
        if (empty($f['id']) || ! empty($f['trashed'])) {
            return null;
        }

        $mimeType = (string) ($f['mimeType'] ?? '');
        $record = GoogleDriveFile::withoutGlobalScopes()->firstOrNew([
            'workspace_id' => $conn->workspace_id,
            'drive_file_id' => $f['id'],
        ]);
        $record->forceFill([
            'workspace_id' => $conn->workspace_id,
            'drive_file_id' => $f['id'],
            'parent_folder_id' => $f['parents'][0] ?? 'root',
            'name' => (string) ($f['name'] ?? 'Untitled'),
            'mime_type' => $mimeType,
            'is_folder' => $mimeType === 'application/vnd.google-apps.folder',
            'is_video' => str_starts_with($mimeType, 'video/'),
            'is_image' => str_starts_with($mimeType, 'image/'),
            'size' => isset($f['size']) ? (int) $f['size'] : null,
            'thumbnail_url' => $f['thumbnailLink'] ?? null,
            'web_view_url' => $f['webViewLink'] ?? null,
            'modified_time' => isset($f['modifiedTime']) ? \Illuminate\Support\Carbon::parse($f['modifiedTime']) : null,
            'duration_millis' => isset($f['videoMediaMetadata']['durationMillis'])
                ? (int) $f['videoMediaMetadata']['durationMillis']
                : null,
            'synced_at' => now(),
        ])->save();

        return $record;
    }

    /**
     * Check whether a Drive item's parent folder sits inside the locked default folder tree,
     * walking up uncached parent folders on demand when needed.
     */
    public function isParentAllowedInLockedTree(GoogleDriveConnection $conn, ?string $parentFolderId): bool
    {
        if (! $conn->lock_to_default_folder || ! $conn->default_folder_id) {
            return true;
        }
        if (! $parentFolderId || $parentFolderId === 'root') {
            return false;
        }

        $allowed = $this->getDescendantFolderIds($conn->workspace_id, $conn->default_folder_id);
        if (in_array($parentFolderId, $allowed, true)) {
            return true;
        }

        $cursor = $parentFolderId;
        for ($hop = 0; $hop < 10; $hop++) {
            if ($cursor === $conn->default_folder_id || in_array($cursor, $allowed, true)) {
                return true;
            }
            if (! $cursor || $cursor === 'root') {
                return false;
            }
            $folder = $this->findOrFetchFile($conn, $cursor);
            if (! $folder) {
                return false;
            }
            $cursor = $folder->parent_folder_id;
        }

        return false;
    }

    public function getDescendantFolderIds(int $workspaceId, string $rootFolderId): array
    {
        $allFolders = GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->where('is_folder', true)
            ->get(['drive_file_id', 'parent_folder_id'])
            ->groupBy('parent_folder_id');

        $result = [$rootFolderId];
        $queue = [$rootFolderId];
        while ($queue) {
            $current = array_shift($queue);
            foreach ($allFolders->get($current, []) as $child) {
                if (! in_array($child->drive_file_id, $result, true)) {
                    $result[] = $child->drive_file_id;
                    $queue[] = $child->drive_file_id;
                }
            }
        }

        return $result;
    }

    public function publishContentToYouTube(
        SocialContent $content,
        GoogleDriveConnection $driveConn,
        string $privacyStatus = 'private'
    ): SocialContent {
        $this->assertDriveLocked($driveConn);
        if (! $content->drive_file_id) {
            throw new RuntimeException('No Google Drive video file is attached to this content.');
        }

        $content->loadMissing('account.brand');
        $account = $content->account;
        if (! $account || $account->platform !== 'youtube') {
            throw new RuntimeException('Selected content must belong to a connected YouTube channel.');
        }

        $ytToken = $this->socialSync->getFreshYouTubeToken($account);
        if (! $ytToken) {
            throw new RuntimeException('YouTube channel token is missing or expired. Please reconnect your YouTube channel.');
        }

        $driveToken = $this->ensureFreshToken($driveConn);
        $tempVideoPath = tempnam(sys_get_temp_dir(), 'yt_drive_');
        $tempThumbPath = null;

        try {
            // Stream video from Google Drive directly to disk to avoid loading large files into memory.
            $downloadResp = Http::withToken($driveToken)
                ->timeout(300)
                ->sink($tempVideoPath)
                ->get("https://www.googleapis.com/drive/v3/files/{$content->drive_file_id}", [
                    'alt' => 'media',
                    'supportsAllDrives' => 'true',
                ]);

            if (! $downloadResp->successful() || ! file_exists($tempVideoPath) || filesize($tempVideoPath) === 0) {
                throw new RuntimeException('Failed to download video file from Google Drive.');
            }

            $fileSize = filesize($tempVideoPath);
            $mimeType = $content->drive_mime_type ?: 'video/mp4';

            $description = $this->appendMissingHashtags((string) ($content->description ?? ''), $content->hashtags);

            // Step 1: Initiate YouTube resumable upload session.
            $initResp = Http::withToken($ytToken)
                ->withHeaders([
                    'X-Upload-Content-Length' => (string) $fileSize,
                    'X-Upload-Content-Type' => $mimeType,
                ])
                ->post('https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', [
                    'snippet' => [
                        'title' => mb_substr($content->title, 0, 100),
                        'description' => mb_substr($description, 0, 5000),
                        'tags' => array_values(array_slice($content->tags ?? [], 0, 30)),
                    ],
                    'status' => [
                        'privacyStatus' => in_array($privacyStatus, ['private', 'unlisted', 'public'], true) ? $privacyStatus : 'private',
                        'containsSyntheticMedia' => (bool) $content->contains_ai_content,
                        'selfDeclaredMadeForKids' => (bool) ($account->brand?->made_for_kids ?? false),
                    ],
                ]);

            if ($initResp->status() === 401 || $initResp->status() === 403) {
                $msg = $initResp->json('error.message') ?: 'YouTube upload permission missing. Please reconnect your YouTube channel to grant upload permission.';
                throw new RuntimeException($msg);
            }

            $uploadUrl = $initResp->header('Location');
            if (! $initResp->successful() || ! $uploadUrl) {
                throw new RuntimeException('Failed to initialize YouTube upload: '.($initResp->json('error.message') ?: $initResp->status()));
            }

            // Step 2: Upload the video file stream to the resumable upload URL.
            $stream = fopen($tempVideoPath, 'rb');
            $uploadResp = Http::withHeaders([
                'Content-Type' => $mimeType,
                'Content-Length' => (string) $fileSize,
            ])
                ->timeout(600)
                ->withBody($stream, $mimeType)
                ->put($uploadUrl);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $uploadResp->successful()) {
                throw new RuntimeException('YouTube video upload failed: '.($uploadResp->json('error.message') ?: $uploadResp->status()));
            }

            $youtubeVideoId = $uploadResp->json('id');
            $thumbStatus = null;
            $thumbError = null;
            $thumbSyncedAt = null;

            // Step 3: Optionally upload custom thumbnail if attached from Drive.
            if ($youtubeVideoId && $content->drive_thumbnail_file_id) {
                $tempThumbPath = tempnam(sys_get_temp_dir(), 'yt_thumb_');
                $thumbDownload = Http::withToken($driveToken)
                    ->timeout(60)
                    ->sink($tempThumbPath)
                    ->get("https://www.googleapis.com/drive/v3/files/{$content->drive_thumbnail_file_id}", [
                        'alt' => 'media',
                        'supportsAllDrives' => 'true',
                    ]);

                if ($thumbDownload->successful() && file_exists($tempThumbPath) && filesize($tempThumbPath) > 0) {
                    $thumbMime = strtolower((string) strtok((string) ($thumbDownload->header('Content-Type') ?: 'image/jpeg'), ';'));
                    if (! str_starts_with($thumbMime, 'image/')) {
                        $thumbMime = 'image/jpeg';
                    }
                    $thumbStream = fopen($tempThumbPath, 'rb');
                    $thumbSetResp = Http::withToken($ytToken)
                        ->withBody($thumbStream, $thumbMime)
                        ->post("https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId={$youtubeVideoId}");
                    if (is_resource($thumbStream)) {
                        fclose($thumbStream);
                    }
                    if (! $thumbSetResp->successful()) {
                        $thumbErr = $thumbSetResp->json('error.message') ?: ('HTTP ' . $thumbSetResp->status());
                        $thumbStatus = 'failed';
                        $thumbError = $thumbErr;
                        \Illuminate\Support\Facades\Log::warning("YouTube thumbnail upload failed for content #{$content->id} ({$youtubeVideoId}): {$thumbErr}");
                        app(NotificationService::class)->notifyWorkspace(
                            (int) $content->workspace_id,
                            'social_publish',
                            'youtube_thumbnail_failed',
                            'warning',
                            'YouTube thumbnail upload failed',
                            "Video '{$content->title}' published, but custom thumbnail failed: {$thumbErr}",
                            '/social?tab=content',
                            ['social_content_id' => $content->id, 'youtube_video_id' => $youtubeVideoId]
                        );
                    } else {
                        $thumbStatus = $content->content_type === 'short' ? 'ignored_on_short' : 'uploaded';
                        $thumbSyncedAt = now();
                    }
                } else {
                    $thumbStatus = 'failed';
                    $thumbError = 'Failed to download thumbnail from Google Drive.';
                    \Illuminate\Support\Facades\Log::warning("Failed to download Drive thumbnail {$content->drive_thumbnail_file_id} for content #{$content->id}");
                }
            }

            $content->forceFill([
                'youtube_video_id' => $youtubeVideoId,
                'status' => 'published',
                'published_at' => now(),
                'thumbnail_status' => $thumbStatus,
                'thumbnail_error' => $thumbError,
                'thumbnail_synced_at' => $thumbSyncedAt,
            ])->save();

            $this->tryPostFirstComment($content);

            return $content->fresh()->load('account:id,platform,account_name,handle');
        } finally {
            if ($tempVideoPath && file_exists($tempVideoPath)) {
                @unlink($tempVideoPath);
            }
            if ($tempThumbPath && file_exists($tempThumbPath)) {
                @unlink($tempThumbPath);
            }
        }
    }

    /**
     * Refresh Drive metadata cache for a root folder and its subfolders (up to $maxFolders).
     */
    public function syncFolderTree(GoogleDriveConnection $conn, ?string $rootFolderId = null, int $maxFolders = 100): int
    {
        $queue = [$rootFolderId ?: 'root'];
        $visited = [];
        $syncedFolders = 0;

        while (! empty($queue) && $syncedFolders < $maxFolders) {
            $folderId = array_shift($queue);
            if (isset($visited[$folderId])) {
                continue;
            }
            $visited[$folderId] = true;

            $result = $this->listFiles($conn, $folderId === 'root' ? null : $folderId, null, true);
            $syncedFolders++;

            foreach ($result['items'] ?? [] as $item) {
                if (! empty($item['is_folder']) && ! empty($item['id']) && ! isset($visited[$item['id']])) {
                    $queue[] = $item['id'];
                }
            }
        }

        return $syncedFolders;
    }

    public function streamFileForSignedProxy(int $workspaceId, string $fileId): array
    {
        $conn = GoogleDriveConnection::withoutGlobalScopes()->where('workspace_id', $workspaceId)->first();
        if (! $conn) {
            throw new RuntimeException('Google Drive is not connected.');
        }
        $this->assertDriveLocked($conn);

        $token = $this->ensureFreshToken($conn);
        $resp = Http::withToken($token)
            ->timeout(300)
            ->withOptions(['stream' => true])
            ->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
                'alt' => 'media',
                'supportsAllDrives' => 'true',
            ]);

        if (! $resp->successful()) {
            throw new RuntimeException('Failed to stream Google Drive media.');
        }

        return [
            'stream' => $resp->toPsrResponse()->getBody(),
            'content_type' => $resp->header('Content-Type') ?: 'application/octet-stream',
            'content_length' => $resp->header('Content-Length'),
        ];
    }

    public function publishContentToInstagram(SocialContent $content, GoogleDriveConnection $driveConn): SocialContent
    {
        $this->assertDriveLocked($driveConn);
        $fileId = $content->drive_file_id ?: $content->drive_thumbnail_file_id;
        if (! $fileId) {
            throw new RuntimeException('Attach a video or image from Google Drive first.');
        }

        $account = $content->account;
        if (! $account || $account->platform !== 'instagram' || ! $account->external_id) {
            throw new RuntimeException('Selected content must belong to a connected Instagram Business account.');
        }
        if (! $account->access_token) {
            throw new RuntimeException('Instagram token is missing. Please reconnect your Instagram account.');
        }

        $version = config('services.instagram.graph_version', 'v21.0');
        $mediaUrl = URL::temporarySignedRoute('social.drive.temp-media', now()->addMinutes(15), [
            'workspaceId' => $content->workspace_id,
            'fileId' => $fileId,
        ]);

        $caption = $this->appendMissingHashtags(
            trim((string) ($content->title ? "{$content->title}\n\n" : '').(string) ($content->description ?? '')),
            $content->hashtags
        );

        $isVideo = (bool) $content->drive_file_id && str_starts_with((string) ($content->drive_mime_type ?? 'video/'), 'video/');
        $containerParams = [
            'caption' => mb_substr($caption, 0, 2200),
            'access_token' => $account->access_token,
        ];
        if ($isVideo) {
            $containerParams['media_type'] = 'REELS';
            $containerParams['video_url'] = $mediaUrl;
            if ($content->drive_thumbnail_file_id) {
                $containerParams['cover_url'] = URL::temporarySignedRoute('social.drive.temp-media', now()->addMinutes(15), [
                    'workspaceId' => $content->workspace_id,
                    'fileId' => $content->drive_thumbnail_file_id,
                ]);
            } elseif ($content->thumbnail_url) {
                $containerParams['cover_url'] = $content->thumbnail_url;
            }
        } else {
            $containerParams['image_url'] = $mediaUrl;
        }
        if ($content->contains_ai_content) {
            $containerParams['is_ai_generated'] = true;
        }
        if ($isVideo && $content->is_trial_reel) {
            $strategy = in_array($content->trial_graduation_strategy, SocialContent::TRIAL_STRATEGIES, true)
                ? $content->trial_graduation_strategy
                : 'SS_PERFORMANCE';
            $containerParams['trial_params'] = [
                'graduation_strategy' => $strategy,
            ];
        }

        $createResp = Http::post("https://graph.facebook.com/{$version}/{$account->external_id}/media", $containerParams);
        if (! $createResp->successful() || ! ($creationId = $createResp->json('id'))) {
            $msg = $createResp->json('error.message') ?: 'Failed to create Instagram media container.';
            throw new RuntimeException($msg);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        // Poll container status until FINISHED (large Reels can take 60-120s to process).
        $lastStatusCode = null;
        for ($i = 0; $i < 40; $i++) {
            $statusResp = Http::get("https://graph.facebook.com/{$version}/{$creationId}", [
                'fields' => 'status_code',
                'access_token' => $account->access_token,
            ]);
            $code = $statusResp->json('status_code');
            $lastStatusCode = $code;
            if ($code === 'FINISHED') {
                break;
            }
            if ($code === 'ERROR') {
                throw new RuntimeException('Instagram rejected or failed to process the media file.');
            }
            sleep(3);
        }

        if ($lastStatusCode !== 'FINISHED') {
            throw new RuntimeException('Instagram is still processing this video (status: ' . ($lastStatusCode ?: 'IN_PROGRESS') . '). Please retry in a moment.');
        }

        $publishResp = Http::post("https://graph.facebook.com/{$version}/{$account->external_id}/media_publish", [
            'creation_id' => $creationId,
            'access_token' => $account->access_token,
        ]);

        if (! $publishResp->successful() && str_contains((string) $publishResp->json('error.message'), 'Media ID is not available')) {
            sleep(3);
            $publishResp = Http::post("https://graph.facebook.com/{$version}/{$account->external_id}/media_publish", [
                'creation_id' => $creationId,
                'access_token' => $account->access_token,
            ]);
        }

        if (! $publishResp->successful() || ! ($mediaId = $publishResp->json('id'))) {
            $msg = $publishResp->json('error.message') ?: 'Failed to publish Instagram post.';
            throw new RuntimeException($msg);
        }

        $permalinkResp = Http::get("https://graph.facebook.com/{$version}/{$mediaId}", [
            'fields' => 'permalink',
            'access_token' => $account->access_token,
        ]);

        $hasIgCover = $isVideo && (bool) $content->drive_thumbnail_file_id;
        $content->forceFill([
            'instagram_media_id' => $mediaId,
            'published_url' => $permalinkResp->successful() ? ($permalinkResp->json('permalink') ?: null) : null,
            'status' => 'published',
            'published_at' => now(),
            'thumbnail_status' => $hasIgCover ? 'uploaded' : null,
            'thumbnail_error' => null,
            'thumbnail_synced_at' => $hasIgCover ? now() : null,
        ])->save();

        $this->tryPostFirstComment($content);

        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    public function publishContentToFacebook(SocialContent $content, GoogleDriveConnection $driveConn): SocialContent
    {
        $account = $content->account;
        if (! $account || $account->platform !== 'facebook' || ! $account->external_id) {
            throw new RuntimeException('Selected content must belong to a connected Facebook Page.');
        }
        if (! $account->access_token) {
            throw new RuntimeException('Facebook Page token is missing. Please reconnect your Facebook Page.');
        }

        $version = config('services.instagram.graph_version', 'v21.0');
        $message = $this->appendMissingHashtags(
            trim((string) ($content->title ? "{$content->title}\n\n" : '').(string) ($content->description ?? '')),
            $content->hashtags
        );

        $fileId = $content->drive_file_id ?: $content->drive_thumbnail_file_id;
        $isVideo = (bool) $content->drive_file_id && str_starts_with((string) ($content->drive_mime_type ?? 'video/'), 'video/');

        if ($fileId) {
            $this->assertDriveLocked($driveConn);
            $mediaUrl = URL::temporarySignedRoute('social.drive.temp-media', now()->addMinutes(15), [
                'workspaceId' => $content->workspace_id,
                'fileId' => $fileId,
            ]);

            if ($isVideo) {
                $resp = Http::timeout(120)->post("https://graph-video.facebook.com/{$version}/{$account->external_id}/videos", [
                    'file_url' => $mediaUrl,
                    'title' => mb_substr($content->title, 0, 255),
                    'description' => $message,
                    'access_token' => $account->access_token,
                ]);
            } else {
                $resp = Http::timeout(60)->post("https://graph.facebook.com/{$version}/{$account->external_id}/photos", [
                    'url' => $mediaUrl,
                    'caption' => $message,
                    'access_token' => $account->access_token,
                ]);
            }
        } else {
            $resp = Http::post("https://graph.facebook.com/{$version}/{$account->external_id}/feed", [
                'message' => $message,
                'access_token' => $account->access_token,
            ]);
        }

        if (! $resp->successful()) {
            $msg = $resp->json('error.message') ?: 'Failed to publish to Facebook Page.';
            throw new RuntimeException($msg);
        }

        $fbVideoId = $isVideo ? $resp->json('id') : null;
        $fbThumbStatus = null;
        $fbThumbSyncedAt = null;
        if ($fbVideoId && $content->drive_thumbnail_file_id) {
            $this->tryUploadFacebookVideoThumbnail($driveConn, $account, (string) $fbVideoId, $content->drive_thumbnail_file_id, $version);
            $fbThumbStatus = 'uploaded';
            $fbThumbSyncedAt = now();
        }

        $postId = $resp->json('post_id') ?: $resp->json('id');
        $content->forceFill([
            'published_url' => $postId ? "https://www.facebook.com/{$postId}" : "https://www.facebook.com/{$account->external_id}",
            'status' => 'published',
            'published_at' => now(),
            'thumbnail_status' => $fbThumbStatus,
            'thumbnail_error' => null,
            'thumbnail_synced_at' => $fbThumbSyncedAt,
        ])->save();

        $this->tryPostFirstComment($content, $postId);

        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    protected function tryUploadFacebookVideoThumbnail(
        GoogleDriveConnection $driveConn,
        SocialAccount $account,
        string $fbVideoId,
        string $driveThumbFileId,
        string $version
    ): void {
        $tempThumbPath = tempnam(sys_get_temp_dir(), 'fb_thumb_');
        try {
            $driveToken = $this->ensureFreshToken($driveConn);
            $download = Http::withToken($driveToken)
                ->timeout(60)
                ->sink($tempThumbPath)
                ->get("https://www.googleapis.com/drive/v3/files/{$driveThumbFileId}", [
                    'alt' => 'media',
                    'supportsAllDrives' => 'true',
                ]);

            if (! $download->successful() || ! file_exists($tempThumbPath) || filesize($tempThumbPath) === 0) {
                return;
            }

            $stream = fopen($tempThumbPath, 'rb');
            try {
                Http::timeout(60)
                    ->attach('source', $stream, 'thumbnail.jpg')
                    ->post("https://graph.facebook.com/{$version}/{$fbVideoId}/thumbnails", [
                        'is_preferred' => 'true',
                        'access_token' => $account->access_token,
                    ]);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } catch (\Throwable) {
            // Do not fail video publish if thumbnail upload fails.
        } finally {
            if ($tempThumbPath && file_exists($tempThumbPath)) {
                @unlink($tempThumbPath);
            }
        }
    }

    protected function tryPostFirstComment(SocialContent $content, ?string $fbPostId = null): void
    {
        if (! trim((string) $content->first_comment)) {
            return;
        }

        try {
            $this->postOrUpdateFirstComment($content, $fbPostId);
        } catch (\Throwable $e) {
            $content->forceFill(['first_comment_error' => $e->getMessage()])->save();
        }
    }

    /**
     * Post or update the first comment on a published YouTube, Instagram, or Facebook post.
     * Note: YouTube/Instagram/Facebook public APIs do not expose a comment-pinning endpoint.
     */
    public function postOrUpdateFirstComment(SocialContent $content, ?string $fbPostId = null): SocialContent
    {
        $text = trim((string) $content->first_comment);
        if ($text === '') {
            throw new RuntimeException('First comment text cannot be empty.');
        }

        $account = $content->account;
        if (! $account || ! $account->access_token) {
            throw new RuntimeException('Connected account token is missing.');
        }

        $version = config('services.instagram.graph_version', 'v21.0');
        $commentId = $content->first_comment_id;

        if ($account->platform === 'youtube') {
            if (! $content->youtube_video_id) {
                throw new RuntimeException('YouTube video is not published yet.');
            }
            $ytToken = $this->socialSync->getFreshYouTubeToken($account);
            if (! $ytToken) {
                throw new RuntimeException('YouTube token expired. Please reconnect your channel.');
            }

            if (! $commentId) {
                $existingOwner = $this->fetchYouTubeOwnerComment($ytToken, $content->youtube_video_id, $account->external_id);
                if ($existingOwner && $existingOwner['id'] !== '') {
                    $commentId = $existingOwner['id'];
                }
            }

            if ($commentId) {
                $resp = Http::withToken($ytToken)->put('https://www.googleapis.com/youtube/v3/comments?part=snippet', [
                    'id' => $commentId,
                    'snippet' => ['textOriginal' => $text],
                ]);
                if (! $resp->successful()) {
                    throw new RuntimeException($resp->json('error.message') ?: 'Failed to update YouTube comment.');
                }
            } else {
                $resp = Http::withToken($ytToken)->post('https://www.googleapis.com/youtube/v3/commentThreads?part=snippet', [
                    'snippet' => [
                        'videoId' => $content->youtube_video_id,
                        'topLevelComment' => [
                            'snippet' => ['textOriginal' => $text],
                        ],
                    ],
                ]);
                if (! $resp->successful()) {
                    throw new RuntimeException($resp->json('error.message') ?: 'Failed to post YouTube comment (ensure youtube.force-ssl permission is granted).');
                }
                $commentId = $resp->json('snippet.topLevelComment.id') ?: $resp->json('id');
            }
        } elseif ($account->platform === 'instagram') {
            if (! $content->instagram_media_id) {
                throw new RuntimeException('Instagram post is not published yet.');
            }
            if ($commentId) {
                Http::delete("https://graph.facebook.com/{$version}/{$commentId}", [
                    'access_token' => $account->access_token,
                ]);
            }
            $resp = Http::post("https://graph.facebook.com/{$version}/{$content->instagram_media_id}/comments", [
                'message' => $text,
                'access_token' => $account->access_token,
            ]);
            if (! $resp->successful()) {
                throw new RuntimeException($resp->json('error.message') ?: 'Failed to post Instagram comment.');
            }
            $commentId = $resp->json('id');
        } elseif ($account->platform === 'facebook') {
            $postId = $fbPostId;
            if (! $postId && $content->published_url && preg_match('/facebook\.com\/([^\/\?]+)/', $content->published_url, $m)) {
                $postId = $m[1];
            }
            if (! $postId) {
                throw new RuntimeException('Facebook post ID not found.');
            }

            if ($commentId) {
                $resp = Http::post("https://graph.facebook.com/{$version}/{$commentId}", [
                    'message' => $text,
                    'access_token' => $account->access_token,
                ]);
                if (! $resp->successful()) {
                    throw new RuntimeException($resp->json('error.message') ?: 'Failed to update Facebook comment.');
                }
            } else {
                $resp = Http::post("https://graph.facebook.com/{$version}/{$postId}/comments", [
                    'message' => $text,
                    'access_token' => $account->access_token,
                ]);
                if (! $resp->successful()) {
                    throw new RuntimeException($resp->json('error.message') ?: 'Failed to post Facebook comment.');
                }
                $commentId = $resp->json('id');
            }
        }

        $content->forceFill([
            'first_comment_id' => $commentId,
            'first_comment_error' => null,
        ])->save();

        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    /**
     * Publish a Content Planner item immediately to its target platform,
     * clearing publish_error on success or recording it on failure.
     */
    public function publishContent(SocialContent $content, string $privacyStatus = 'public'): SocialContent
    {
        $content->loadMissing('account');
        $account = $content->account;
        if (! $account) {
            throw new RuntimeException('Target social account not found.');
        }

        $alreadyPublished = ($account->platform === 'youtube' && ! empty($content->youtube_video_id))
            || ($account->platform === 'instagram' && ! empty($content->instagram_media_id))
            || ($account->platform === 'facebook' && $content->status === 'published' && ! empty($content->published_url));

        if ($alreadyPublished) {
            throw new RuntimeException('Content is already published.');
        }

        $driveConn = GoogleDriveConnection::withoutGlobalScopes()
            ->where('workspace_id', $content->workspace_id)
            ->first();

        try {
            if ($account->platform === 'youtube') {
                if (! $driveConn) {
                    throw new RuntimeException('Google Drive is not connected.');
                }
                $updated = $this->publishContentToYouTube($content, $driveConn, $privacyStatus);
            } elseif ($account->platform === 'instagram') {
                if (! $driveConn) {
                    throw new RuntimeException('Google Drive is not connected.');
                }
                $updated = $this->publishContentToInstagram($content, $driveConn);
            } elseif ($account->platform === 'facebook') {
                $hasMedia = (bool) ($content->drive_file_id ?: $content->drive_thumbnail_file_id);
                if ($hasMedia && ! $driveConn) {
                    throw new RuntimeException('Google Drive is not connected for attached media.');
                }
                $updated = $this->publishContentToFacebook($content, $driveConn ?? new GoogleDriveConnection());
            } else {
                throw new RuntimeException("Unsupported platform for publishing: {$account->platform}");
            }

            $updated->forceFill(['publish_error' => null])->save();

            return $updated->fresh()->load('account:id,platform,account_name,handle');
        } catch (Throwable $e) {
            $content->forceFill(['publish_error' => $e->getMessage()])->save();
            throw $e;
        }
    }

    public function createFolder(GoogleDriveConnection $conn, string $name, ?string $parentFolderId = null): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new RuntimeException('Folder name is required.');
        }

        $parent = $parentFolderId ?: ($conn->default_folder_id ?: 'root');
        $this->assertFolderAllowed($conn, $parent);

        $token = $this->ensureFreshToken($conn);
        $resp = Http::withToken($token)->post('https://www.googleapis.com/drive/v3/files?fields=id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,parents&supportsAllDrives=true', [
            'name' => $name,
            'mimeType' => 'application/vnd.google-apps.folder',
            'parents' => [$parent],
        ]);
        $this->assertDriveWriteResponse($resp, 'Failed to create Google Drive folder.');

        return $this->upsertCachedDriveFile($conn, $resp->json(), $parent);
    }

    public function uploadFile(GoogleDriveConnection $conn, UploadedFile $file, ?string $parentFolderId = null): array
    {
        $parent = $parentFolderId ?: ($conn->default_folder_id ?: 'root');
        $this->assertFolderAllowed($conn, $parent);

        $token = $this->ensureFreshToken($conn);
        $mimeType = $file->getMimeType() ?: 'application/octet-stream';
        $fileName = $file->getClientOriginalName() ?: ('upload_'.now()->timestamp);
        $size = (int) $file->getSize();

        $initResp = Http::withToken($token)
            ->withHeaders([
                'X-Upload-Content-Type' => $mimeType,
                'X-Upload-Content-Length' => (string) $size,
            ])
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,parents&supportsAllDrives=true', [
                'name' => $fileName,
                'parents' => [$parent],
            ]);
        $this->assertDriveWriteResponse($initResp, 'Failed to initialize Google Drive file upload.');

        $uploadUrl = $initResp->header('Location');
        if (! $uploadUrl) {
            throw new RuntimeException('Google Drive did not return an upload URL.');
        }

        $stream = fopen($file->getRealPath(), 'rb');
        try {
            $uploadResp = Http::withToken($token)
                ->timeout(300)
                ->withHeaders([
                    'Content-Type' => $mimeType,
                    'Content-Length' => (string) $size,
                ])
                ->withBody($stream, $mimeType)
                ->put($uploadUrl);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->assertDriveWriteResponse($uploadResp, 'Failed to upload file to Google Drive.');

        return $this->upsertCachedDriveFile($conn, $uploadResp->json(), $parent);
    }

    public function renameFile(GoogleDriveConnection $conn, string $fileId, string $newName): array
    {
        $newName = trim($newName);
        if ($newName === '') {
            throw new RuntimeException('New file name is required.');
        }
        if ($conn->lock_to_default_folder && $conn->default_folder_id && $fileId === $conn->default_folder_id) {
            throw new RuntimeException('Cannot rename the locked default Google Drive folder.');
        }

        $token = $this->ensureFreshToken($conn);
        $this->assertFileAllowed($conn, $fileId, $token);

        $resp = Http::withToken($token)->patch("https://www.googleapis.com/drive/v3/files/{$fileId}?fields=id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,parents&supportsAllDrives=true", [
            'name' => $newName,
        ]);
        $this->assertDriveWriteResponse($resp, 'Failed to rename Google Drive file.');

        $data = $resp->json();
        $parent = $data['parents'][0] ?? ($conn->default_folder_id ?: 'root');

        return $this->upsertCachedDriveFile($conn, $data, $parent);
    }

    public function moveFile(GoogleDriveConnection $conn, string $fileId, string $targetFolderId): array
    {
        if ($conn->lock_to_default_folder && $conn->default_folder_id && $fileId === $conn->default_folder_id) {
            throw new RuntimeException('Cannot move the locked default Google Drive folder.');
        }

        $token = $this->ensureFreshToken($conn);
        $this->assertFileAllowed($conn, $fileId, $token);
        $this->assertFolderAllowed($conn, $targetFolderId);

        $metaResp = Http::withToken($token)->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
            'fields' => 'parents',
            'supportsAllDrives' => 'true',
        ]);
        $this->assertDriveWriteResponse($metaResp, 'Failed to inspect Google Drive file.');
        $previousParents = implode(',', $metaResp->json('parents', []));

        $query = array_filter([
            'addParents' => $targetFolderId,
            'removeParents' => $previousParents !== '' ? $previousParents : null,
            'fields' => 'id,name,mimeType,size,thumbnailLink,webViewLink,modifiedTime,parents',
            'supportsAllDrives' => 'true',
        ]);

        $resp = Http::withToken($token)->patch("https://www.googleapis.com/drive/v3/files/{$fileId}?".http_build_query($query), []);
        $this->assertDriveWriteResponse($resp, 'Failed to move Google Drive file.');

        return $this->upsertCachedDriveFile($conn, $resp->json(), $targetFolderId);
    }

    public function deleteFile(GoogleDriveConnection $conn, string $fileId, bool $permanent = false): array
    {
        if ($conn->lock_to_default_folder && $conn->default_folder_id && $fileId === $conn->default_folder_id) {
            throw new RuntimeException('Cannot delete the locked default Google Drive folder.');
        }

        $token = $this->ensureFreshToken($conn);
        $this->assertFileAllowed($conn, $fileId, $token);

        if ($permanent) {
            $resp = Http::withToken($token)->delete("https://www.googleapis.com/drive/v3/files/{$fileId}?supportsAllDrives=true");
        } else {
            $resp = Http::withToken($token)->patch("https://www.googleapis.com/drive/v3/files/{$fileId}?supportsAllDrives=true", [
                'trashed' => true,
            ]);
        }
        $this->assertDriveWriteResponse($resp, 'Failed to delete Google Drive file.');

        GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $conn->workspace_id)
            ->where(function ($q) use ($fileId) {
                $q->where('drive_file_id', $fileId)
                    ->orWhere('parent_folder_id', $fileId);
            })
            ->delete();

        return [
            'deleted' => true,
            'permanent' => $permanent,
            'drive_file_id' => $fileId,
        ];
    }

    public function assertDriveLocked(GoogleDriveConnection $conn): void
    {
        if (! $conn->lock_to_default_folder || ! $conn->default_folder_id) {
            throw new RuntimeException('Google Drive is disabled until a default folder is selected and locked in Growth Studio.');
        }
    }

    public function pruneOutsideLockedFolder(GoogleDriveConnection $conn): void
    {
        if (! $conn->default_folder_id) {
            return;
        }

        $allowedParents = $this->getDescendantFolderIds($conn->workspace_id, $conn->default_folder_id);
        GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $conn->workspace_id)
            ->where('drive_file_id', '!=', $conn->default_folder_id)
            ->whereNotIn('parent_folder_id', $allowedParents)
            ->delete();
    }

    protected function assertFolderAllowed(GoogleDriveConnection $conn, string $folderId): void
    {
        $this->assertDriveLocked($conn);
        if (! $this->isFolderWithinTree($conn->workspace_id, $conn->default_folder_id, $folderId)) {
            throw new RuntimeException('Access is locked to the default Google Drive folder.');
        }
    }

    protected function assertFileAllowed(GoogleDriveConnection $conn, string $fileId, string $token): void
    {
        $this->assertDriveLocked($conn);

        $allowed = $this->getDescendantFolderIds($conn->workspace_id, $conn->default_folder_id);
        $cached = GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $conn->workspace_id)
            ->where('drive_file_id', $fileId)
            ->first();

        if ($cached && in_array($cached->parent_folder_id, $allowed, true)) {
            return;
        }

        $metaResp = Http::withToken($token)->get("https://www.googleapis.com/drive/v3/files/{$fileId}", [
            'fields' => 'parents',
            'supportsAllDrives' => 'true',
        ]);
        if ($metaResp->successful()) {
            $parents = $metaResp->json('parents', []);
            foreach ($parents as $parentId) {
                if (in_array($parentId, $allowed, true)) {
                    return;
                }
            }
        }

        throw new RuntimeException('Access is locked to the default Google Drive folder.');
    }

    protected function assertDriveWriteResponse($resp, string $fallbackMessage): void
    {
        if ($resp->successful()) {
            return;
        }

        $msg = (string) ($resp->json('error.message') ?: $fallbackMessage);
        $reason = (string) ($resp->json('error.errors.0.reason') ?? '');
        if ($resp->status() === 403 && (str_contains(strtolower($reason), 'insufficient') || str_contains(strtolower($msg), 'insufficient'))) {
            throw new RuntimeException('Google Drive write permission is required. Please disconnect and reconnect Google Drive in Growth Studio to grant file management access.');
        }

        throw new RuntimeException($msg);
    }

    protected function upsertCachedDriveFile(GoogleDriveConnection $conn, array $f, string $parentFolderId): array
    {
        $mimeType = (string) ($f['mimeType'] ?? '');
        $isFolder = $mimeType === 'application/vnd.google-apps.folder';
        $isVideo = str_starts_with($mimeType, 'video/');
        $isImage = str_starts_with($mimeType, 'image/');
        $now = now();

        $record = GoogleDriveFile::withoutGlobalScopes()->firstOrNew([
            'workspace_id' => $conn->workspace_id,
            'drive_file_id' => $f['id'],
        ]);
        $record->forceFill([
            'workspace_id' => $conn->workspace_id,
            'drive_file_id' => $f['id'],
            'parent_folder_id' => $f['parents'][0] ?? $parentFolderId,
            'name' => $f['name'] ?? '',
            'mime_type' => $mimeType,
            'is_folder' => $isFolder,
            'is_video' => $isVideo,
            'is_image' => $isImage,
            'size' => isset($f['size']) ? (int) $f['size'] : null,
            'thumbnail_url' => $f['thumbnailLink'] ?? null,
            'web_view_url' => $f['webViewLink'] ?? null,
            'modified_time' => isset($f['modifiedTime']) ? \Illuminate\Support\Carbon::parse($f['modifiedTime']) : null,
            'synced_at' => $now,
        ])->save();

        return [
            'drive_file_id' => $record->drive_file_id,
            'parent_folder_id' => $record->parent_folder_id,
            'name' => $record->name,
            'mime_type' => $record->mime_type,
            'is_folder' => $record->is_folder,
            'is_video' => $record->is_video,
            'is_image' => $record->is_image,
            'size' => $record->size,
            'web_view_url' => $record->web_view_url,
            'modified_time' => $record->modified_time?->toIso8601String(),
        ];
    }

    /**
     * Push updated title, description, tags, and optional privacy status to a live YouTube video.
     */
    public function updateLiveYouTubeVideo(SocialContent $content, ?string $privacyStatus = null): SocialContent
    {
        $content->loadMissing('account.brand');
        $account = $content->account;
        if (! $account || $account->platform !== 'youtube') {
            throw new RuntimeException('Selected content must belong to a connected YouTube channel.');
        }

        $videoId = trim((string) $content->youtube_video_id);
        if ($videoId === '' && $content->published_url) {
            if (preg_match('/(?:v=|youtu\.be\/|shorts\/)([A-Za-z0-9_-]{6,})/', $content->published_url, $m)) {
                $videoId = $m[1];
            }
        }
        if ($videoId === '') {
            throw new RuntimeException('No youtube_video_id is linked to this content item.');
        }

        $ytToken = $this->socialSync->getFreshYouTubeToken($account);
        if (! $ytToken) {
            throw new RuntimeException('YouTube channel token is missing or expired. Please reconnect your YouTube channel.');
        }

        $getResp = Http::withToken($ytToken)->get('https://www.googleapis.com/youtube/v3/videos', [
            'part' => 'snippet,status',
            'id' => $videoId,
        ]);
        if (! $getResp->successful()) {
            throw new RuntimeException($getResp->json('error.message') ?: 'Failed to fetch live YouTube video details.');
        }

        $videoItem = $getResp->json('items.0');
        if (! $videoItem) {
            throw new RuntimeException("YouTube video {$videoId} was not found or is not accessible by this channel.");
        }

        $existingSnippet = $videoItem['snippet'] ?? [];
        $existingStatus = $videoItem['status'] ?? [];

        $description = $this->appendMissingHashtags((string) ($content->description ?? ''), $content->hashtags);

        $snippet = [
            'title' => mb_substr((string) ($content->title ?: ($existingSnippet['title'] ?? 'Untitled')), 0, 100),
            'description' => $description !== '' ? $description : (string) ($existingSnippet['description'] ?? ''),
            'categoryId' => (string) ($existingSnippet['categoryId'] ?? '22'),
        ];

        $tags = is_array($content->tags) && count($content->tags) > 0
            ? array_values(array_filter(array_map('strval', $content->tags)))
            : ($existingSnippet['tags'] ?? []);
        if (! empty($tags)) {
            $snippet['tags'] = array_slice($tags, 0, 30);
        }

        $statusPayload = [
            'privacyStatus' => $privacyStatus && in_array($privacyStatus, ['public', 'unlisted', 'private'], true)
                ? $privacyStatus
                : ($existingStatus['privacyStatus'] ?? 'public'),
            'containsSyntheticMedia' => (bool) $content->contains_ai_content,
            'selfDeclaredMadeForKids' => $account->brand
                ? (bool) $account->brand->made_for_kids
                : (bool) ($existingStatus['selfDeclaredMadeForKids'] ?? false),
        ];

        $putResp = Http::withToken($ytToken)->put('https://www.googleapis.com/youtube/v3/videos?part=snippet,status', [
            'id' => $videoId,
            'snippet' => $snippet,
            'status' => $statusPayload,
        ]);

        if (! $putResp->successful()) {
            throw new RuntimeException($putResp->json('error.message') ?: 'Failed to update live YouTube video.');
        }

        if ($content->drive_thumbnail_file_id) {
            $this->uploadYouTubeThumbnailFromDrive($content, $ytToken, $videoId, true);
        }

        $content->forceFill([
            'youtube_video_id' => $videoId,
            'published_url' => $content->published_url ?: "https://www.youtube.com/watch?v={$videoId}",
            'status' => 'published',
            'published_at' => $content->published_at ?: now(),
        ])->save();

        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    /**
     * Upload a Drive image (respecting mandatory Drive folder lock) as a live YouTube video's thumbnail.
     */
    public function uploadYouTubeThumbnailFromDrive(
        SocialContent $content,
        string $ytToken,
        string $videoId,
        bool $strict = true
    ): void {
        if (! $content->drive_thumbnail_file_id) {
            return;
        }

        $driveConn = GoogleDriveConnection::withoutGlobalScopes()
            ->where('workspace_id', $content->workspace_id)
            ->first();
        if (! $driveConn) {
            if ($strict) {
                throw new RuntimeException('Google Drive is not connected.');
            }
            return;
        }

        $this->assertDriveLocked($driveConn);
        $driveToken = $this->ensureFreshToken($driveConn);
        $tempThumbPath = tempnam(sys_get_temp_dir(), 'yt_thumb_');

        try {
            $thumbDownload = Http::withToken($driveToken)
                ->timeout(60)
                ->sink($tempThumbPath)
                ->get("https://www.googleapis.com/drive/v3/files/{$content->drive_thumbnail_file_id}", [
                    'alt' => 'media',
                    'supportsAllDrives' => 'true',
                ]);

            if (! $thumbDownload->successful() || ! file_exists($tempThumbPath) || filesize($tempThumbPath) === 0) {
                $content->forceFill([
                    'thumbnail_status' => 'failed',
                    'thumbnail_error' => 'Failed to download thumbnail image from Google Drive.',
                ])->save();
                if ($strict) {
                    throw new RuntimeException('Failed to download thumbnail image from Google Drive.');
                }
                return;
            }

            $thumbMime = strtolower((string) strtok((string) ($thumbDownload->header('Content-Type') ?: 'image/jpeg'), ';'));
            if (! str_starts_with($thumbMime, 'image/')) {
                $thumbMime = 'image/jpeg';
            }

            $thumbStream = fopen($tempThumbPath, 'rb');
            try {
                $resp = Http::withToken($ytToken)
                    ->withBody($thumbStream, $thumbMime)
                    ->post("https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId={$videoId}");
            } finally {
                if (is_resource($thumbStream)) {
                    fclose($thumbStream);
                }
            }

            if (! $resp->successful()) {
                $err = $resp->json('error.message') ?: 'Failed to update YouTube thumbnail.';
                $content->forceFill([
                    'thumbnail_status' => 'failed',
                    'thumbnail_error' => $err,
                ])->save();
                if ($strict) {
                    throw new RuntimeException($err);
                }
                return;
            }

            $content->forceFill([
                'thumbnail_status' => $content->content_type === 'short' ? 'ignored_on_short' : 'uploaded',
                'thumbnail_error' => null,
                'thumbnail_synced_at' => now(),
            ])->save();
        } finally {
            if ($tempThumbPath && file_exists($tempThumbPath)) {
                @unlink($tempThumbPath);
            }
        }
    }

    /**
     * Update the caption/message on an already-published Facebook Page post.
     */
    public function updateLiveFacebookPost(SocialContent $content): SocialContent
    {
        $content->loadMissing('account');
        $account = $content->account;
        if (! $account || $account->platform !== 'facebook' || ! $account->access_token) {
            throw new RuntimeException('Selected content must belong to a connected Facebook Page.');
        }

        $postId = null;
        if ($content->published_url && preg_match('/facebook\.com\/([^\/\?]+)/', $content->published_url, $m)) {
            $postId = $m[1];
        }
        if (! $postId) {
            throw new RuntimeException('Facebook post ID not found in published_url.');
        }

        $message = $this->appendMissingHashtags(
            trim((string) ($content->title ? "{$content->title}\n\n" : '').(string) ($content->description ?? '')),
            $content->hashtags
        );

        $version = config('services.instagram.graph_version', 'v21.0');
        $resp = Http::post("https://graph.facebook.com/{$version}/{$postId}", [
            'message' => $message,
            'access_token' => $account->access_token,
        ]);
        if (! $resp->successful()) {
            throw new RuntimeException($resp->json('error.message') ?: 'Failed to update Facebook post caption.');
        }

        return $content->fresh()->load('account:id,platform,account_name,handle');
    }

    /**
     * Sync existing live YouTube videos into Content Planner, linking matching unlinked items
     * and importing missing videos with their real youtube_video_id.
     */
    public function syncYouTubeVideosToPlanner(SocialAccount $account, int $limit = 200): array
    {
        if ($account->platform !== 'youtube') {
            throw new RuntimeException('Selected account must be a connected YouTube channel.');
        }

        $ytToken = $this->socialSync->getFreshYouTubeToken($account);
        if (! $ytToken) {
            throw new RuntimeException('YouTube channel token is missing or expired. Please reconnect your YouTube channel.');
        }

        $chResp = Http::withToken($ytToken)->get('https://www.googleapis.com/youtube/v3/channels', [
            'part' => 'contentDetails',
            'mine' => 'true',
        ]);
        if (! $chResp->successful()) {
            throw new RuntimeException($chResp->json('error.message') ?: 'Failed to fetch YouTube channel uploads playlist.');
        }

        $uploadsPlaylistId = $chResp->json('items.0.contentDetails.relatedPlaylists.uploads');
        if (! $uploadsPlaylistId) {
            return ['linked' => 0, 'imported' => 0, 'updated' => 0, 'items' => []];
        }

        $limit = max(1, min(500, $limit));
        $videoIds = [];
        $pageToken = null;

        while (count($videoIds) < $limit) {
            $batchSize = min(50, $limit - count($videoIds));
            $params = [
                'part' => 'contentDetails',
                'playlistId' => $uploadsPlaylistId,
                'maxResults' => $batchSize,
            ];
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $plResp = Http::withToken($ytToken)->get('https://www.googleapis.com/youtube/v3/playlistItems', $params);
            if (! $plResp->successful()) {
                throw new RuntimeException($plResp->json('error.message') ?: 'Failed to list YouTube uploads.');
            }

            foreach ($plResp->json('items', []) as $item) {
                if ($vid = $item['contentDetails']['videoId'] ?? null) {
                    $videoIds[] = $vid;
                }
            }

            $pageToken = $plResp->json('nextPageToken');
            if (! $pageToken) {
                break;
            }
        }

        $videoIds = array_values(array_unique(array_slice($videoIds, 0, $limit)));
        if (empty($videoIds)) {
            return ['linked' => 0, 'imported' => 0, 'updated' => 0, 'items' => []];
        }

        $allVideos = [];
        foreach (array_chunk($videoIds, 50) as $chunk) {
            $videosResp = Http::withToken($ytToken)->get('https://www.googleapis.com/youtube/v3/videos', [
                'part' => 'snippet,statistics,contentDetails',
                'id' => implode(',', $chunk),
            ]);
            if (! $videosResp->successful()) {
                throw new RuntimeException($videosResp->json('error.message') ?: 'Failed to fetch YouTube video details.');
            }
            foreach ($videosResp->json('items', []) as $v) {
                $allVideos[] = $v;
            }
        }

        $growth = app(SocialGrowthService::class);
        $linked = 0;
        $imported = 0;
        $updated = 0;
        $syncedItems = [];

        foreach ($allVideos as $video) {
            $vid = (string) ($video['id'] ?? '');
            if ($vid === '') {
                continue;
            }
            $snippet = $video['snippet'] ?? [];
            $stats = $video['statistics'] ?? [];
            $title = trim((string) ($snippet['title'] ?? 'Untitled'));
            $description = (string) ($snippet['description'] ?? '');
            $tags = array_values(array_filter(array_map('strval', $snippet['tags'] ?? [])));
            $thumbs = $snippet['thumbnails'] ?? [];
            $thumbUrl = $thumbs['maxres']['url']
                ?? $thumbs['high']['url']
                ?? $thumbs['medium']['url']
                ?? ($thumbs['default']['url'] ?? null);
            $publishedAt = isset($snippet['publishedAt']) ? \Illuminate\Support\Carbon::parse($snippet['publishedAt']) : now();
            $publishedUrl = "https://www.youtube.com/watch?v={$vid}";
            $views = (int) ($stats['viewCount'] ?? 0);
            $likes = (int) ($stats['likeCount'] ?? 0);
            $comments = (int) ($stats['commentCount'] ?? 0);

            $durationStr = (string) ($video['contentDetails']['duration'] ?? '');
            $durationSec = 0;
            if (preg_match('/PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?/', $durationStr, $dm)) {
                $durationSec = ((int) ($dm[1] ?? 0) * 3600) + ((int) ($dm[2] ?? 0) * 60) + (int) ($dm[3] ?? 0);
            }
            $isShort = ($durationSec > 0 && $durationSec <= 60) || str_contains(strtolower($title.' '.$description), '#short');

            $existingByVid = SocialContent::where('social_account_id', $account->id)
                ->where('youtube_video_id', $vid)
                ->first();

            if ($existingByVid) {
                $fill = [
                    'published_url' => $existingByVid->published_url ?: $publishedUrl,
                    'thumbnail_url' => $existingByVid->thumbnail_url ?: $thumbUrl,
                    'views_count' => $views,
                    'likes_count' => $likes,
                    'comments_count' => $comments,
                ];
                if (($comments > 0) && (! $existingByVid->first_comment_id || ! $existingByVid->first_comment)) {
                    if ($ownerComment = $this->fetchYouTubeOwnerComment($ytToken, $vid, $account->external_id)) {
                        $fill['first_comment_id'] = $existingByVid->first_comment_id ?: $ownerComment['id'];
                        $fill['first_comment'] = $existingByVid->first_comment ?: $ownerComment['text'];
                        $fill['first_comment_error'] = null;
                    }
                }
                $existingByVid->forceFill($fill)->save();
                $updated++;
                $syncedItems[] = $existingByVid;
                continue;
            }

            // Try matching an unlinked planner item by exact case-insensitive title.
            $unlinkedMatch = SocialContent::where('social_account_id', $account->id)
                ->whereNull('youtube_video_id')
                ->whereRaw('LOWER(TRIM(title)) = ?', [mb_strtolower($title)])
                ->first();

            if ($unlinkedMatch) {
                $fill = [
                    'youtube_video_id' => $vid,
                    'published_url' => $publishedUrl,
                    'thumbnail_url' => $unlinkedMatch->thumbnail_url ?: $thumbUrl,
                    'status' => 'published',
                    'published_at' => $unlinkedMatch->published_at ?: $publishedAt,
                    'views_count' => $views,
                    'likes_count' => $likes,
                    'comments_count' => $comments,
                    'publish_error' => null,
                ];
                if (($comments > 0) && (! $unlinkedMatch->first_comment_id || ! $unlinkedMatch->first_comment)) {
                    if ($ownerComment = $this->fetchYouTubeOwnerComment($ytToken, $vid, $account->external_id)) {
                        $fill['first_comment_id'] = $unlinkedMatch->first_comment_id ?: $ownerComment['id'];
                        $fill['first_comment'] = $unlinkedMatch->first_comment ?: $ownerComment['text'];
                        $fill['first_comment_error'] = null;
                    }
                }
                $unlinkedMatch->forceFill($fill)->save();
                $linked++;
                $syncedItems[] = $unlinkedMatch;
                continue;
            }

            $ownerComment = $comments > 0 ? $this->fetchYouTubeOwnerComment($ytToken, $vid, $account->external_id) : null;
            $data = [
                'social_account_id' => $account->id,
                'platform' => 'youtube',
                'content_type' => $isShort ? 'short' : 'video',
                'title' => $title,
                'description' => $description,
                'first_comment' => $ownerComment['text'] ?? null,
                'tags' => $tags,
                'hashtags' => [],
                'thumbnail_url' => $thumbUrl,
                'youtube_video_id' => $vid,
                'published_url' => $publishedUrl,
                'first_comment_id' => $ownerComment['id'] ?? null,
                'status' => 'published',
                'published_at' => $publishedAt,
                'views_count' => $views,
                'likes_count' => $likes,
                'comments_count' => $comments,
            ];
            $scored = $growth->scoreContent($data);
            $created = SocialContent::create(array_merge($data, $scored));
            $imported++;
            $syncedItems[] = $created;
        }

        return [
            'linked' => $linked,
            'imported' => $imported,
            'updated' => $updated,
            'total_processed' => count($syncedItems),
        ];
    }

    protected function fetchYouTubeOwnerComment(string $ytToken, string $videoId, ?string $channelId): ?array
    {
        if (! $channelId) {
            return null;
        }

        $resp = Http::withToken($ytToken)->get('https://www.googleapis.com/youtube/v3/commentThreads', [
            'part' => 'snippet',
            'videoId' => $videoId,
            'maxResults' => 20,
            'order' => 'relevance',
        ]);

        if (! $resp->successful()) {
            return null;
        }

        foreach ($resp->json('items', []) as $thread) {
            $top = $thread['snippet']['topLevelComment'] ?? null;
            if (! $top) {
                continue;
            }
            $authorChannelId = $top['snippet']['authorChannelId']['value'] ?? null;
            if ($authorChannelId === $channelId) {
                return [
                    'id' => (string) ($top['id'] ?? ''),
                    'text' => (string) ($top['snippet']['textOriginal'] ?? $top['snippet']['textDisplay'] ?? ''),
                ];
            }
        }

        return null;
    }

    /**
     * Append only hashtags that are not already present in the text (case-insensitive).
     */
    protected function appendMissingHashtags(string $text, ?array $hashtags): string
    {
        $text = trim($text);
        if (! is_array($hashtags) || count($hashtags) === 0) {
            return $text;
        }

        preg_match_all('/#[\p{L}\p{N}_]+/u', $text, $matches);
        $existing = array_flip(array_map('mb_strtolower', $matches[0] ?? []));

        $missing = [];
        $seen = [];
        foreach ($hashtags as $raw) {
            $tag = trim((string) $raw);
            if ($tag === '') {
                continue;
            }
            if (! str_starts_with($tag, '#')) {
                $tag = "#{$tag}";
            }
            $lower = mb_strtolower($tag);
            if (isset($existing[$lower]) || isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $missing[] = $tag;
        }

        if (empty($missing)) {
            return $text;
        }

        $tagsLine = implode(' ', $missing);

        return $text === '' ? $tagsLine : trim($text."\n\n".$tagsLine);
    }
}
