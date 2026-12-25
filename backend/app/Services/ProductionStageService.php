<?php

namespace App\Services;

use App\Models\GoogleDriveFile;
use App\Models\SocialContent;
use App\Models\SocialStory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ProductionStageService
{
    /**
     * Detect Drive assets for a single SocialContent item and return stage suggestion.
     */
    public function inspect(SocialContent $content): array
    {
        $folderFiles = $content->drive_folder_id
            ? GoogleDriveFile::query()
                ->where('parent_folder_id', $content->drive_folder_id)
                ->where('is_folder', false)
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image', 'size', 'thumbnail_url', 'web_view_url'])
            : collect();

        $scriptApprovedAt = $content->story_id ? $content->story?->script_approved_at : null;

        return $this->evaluateFiles(
            $folderFiles,
            hasAttachedVideo: (bool) $content->drive_file_id,
            hasAttachedThumb: (bool) $content->drive_thumbnail_file_id,
            scriptApprovedAt: $scriptApprovedAt,
        );
    }

    /**
     * Detect Drive assets and stage suggestion for a SocialStory folder.
     */
    public function inspectStory(SocialStory $story): array
    {
        $res = $this->inspectFolder($story->drive_folder_id, $story->script_approved_at);
        if ($this->storyHasLivePost($story)) {
            $res['suggested_stage'] = 'published';
        }

        return $res;
    }

    protected function storyHasLivePost(SocialStory $story): bool
    {
        if ($story->relationLoaded('posts')) {
            return $story->posts->contains(fn (SocialContent $p) => $p->status === 'published' || $p->isLive());
        }

        return $story->posts()
            ->where(fn ($q) => $q->where('status', 'published')->orWhereNotNull('youtube_video_id')->orWhereNotNull('instagram_media_id'))
            ->exists();
    }

    /**
     * Inspect a Drive folder ID (from cached GoogleDriveFile records) and return files, assets, and suggested stage.
     */
    public function inspectFolder(?string $folderId, ?Carbon $scriptApprovedAt = null): array
    {
        $folderFiles = $folderId
            ? GoogleDriveFile::query()
                ->where('parent_folder_id', $folderId)
                ->where('is_folder', false)
                ->orderBy('name')
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image', 'size', 'thumbnail_url', 'web_view_url'])
            : collect();

        return $this->evaluateFiles(
            $folderFiles,
            hasAttachedVideo: false,
            hasAttachedThumb: false,
            scriptApprovedAt: $scriptApprovedAt,
        );
    }

    /**
     * Batch-compute suggested_production_stage for a collection of SocialContent items (1 DB query).
     *
     * @return array<int, array{suggested_stage: string, assets: array, files: array}>
     */
    public function inspectMany(Collection $items): array
    {
        $folderIds = $items->pluck('drive_folder_id')->filter()->unique()->values()->all();
        $filesByFolder = ! empty($folderIds)
            ? GoogleDriveFile::query()
                ->whereIn('parent_folder_id', $folderIds)
                ->where('is_folder', false)
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image', 'size', 'thumbnail_url', 'web_view_url'])
                ->groupBy('parent_folder_id')
            : collect();

        $out = [];
        foreach ($items as $item) {
            $folderFiles = $item->drive_folder_id
                ? $filesByFolder->get($item->drive_folder_id, collect())
                : collect();
            $scriptApprovedAt = $item->story_id ? $item->story?->script_approved_at : null;
            $out[$item->id] = $this->evaluateFiles(
                $folderFiles,
                hasAttachedVideo: (bool) $item->drive_file_id,
                hasAttachedThumb: (bool) $item->drive_thumbnail_file_id,
                scriptApprovedAt: $scriptApprovedAt,
            );
        }

        return $out;
    }

    /**
     * Batch-compute inspection results for a collection of SocialStory items (1 DB query).
     *
     * @return array<int, array{suggested_stage: string, assets: array, files: array}>
     */
    public function inspectStories(Collection $stories): array
    {
        $folderIds = $stories->pluck('drive_folder_id')->filter()->unique()->values()->all();
        $filesByFolder = ! empty($folderIds)
            ? GoogleDriveFile::query()
                ->whereIn('parent_folder_id', $folderIds)
                ->where('is_folder', false)
                ->orderBy('name')
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image', 'size', 'thumbnail_url', 'web_view_url'])
                ->groupBy('parent_folder_id')
            : collect();

        $out = [];
        foreach ($stories as $story) {
            $folderFiles = $story->drive_folder_id
                ? $filesByFolder->get($story->drive_folder_id, collect())
                : collect();
            $out[$story->id] = $this->evaluateFiles(
                $folderFiles,
                hasAttachedVideo: false,
                hasAttachedThumb: false,
                scriptApprovedAt: $story->script_approved_at,
            );
            if ($this->storyHasLivePost($story)) {
                $out[$story->id]['suggested_stage'] = 'published';
            }
        }

        return $out;
    }

    /**
     * Resolve the stage to store when Drive files/folders are attached or refreshed.
     * - Manual 'hold' and 'dropped' are never overridden.
     * - Script approval stays manual: a script file alone never auto-advances 'script' -> 'voiceover'.
     */
    public function resolveAutoStage(?string $currentStage, array $assets, bool $explicitlySet = false, ?Carbon $scriptApprovedAt = null): string
    {
        $stage = in_array($currentStage, SocialContent::PRODUCTION_STAGES, true) ? $currentStage : 'script';
        if ($explicitlySet || in_array($stage, ['hold', 'dropped'], true)) {
            return $stage;
        }

        $suggested = $this->suggestStageFromAssets($assets, $scriptApprovedAt !== null);

        // Script approval stays manual when no audio/video exists.
        if ($stage === 'script' && $suggested === 'voiceover' && $scriptApprovedAt === null) {
            return 'script';
        }

        return $suggested;
    }

    public function evaluateFiles(
        Collection $folderFiles,
        bool $hasAttachedVideo = false,
        bool $hasAttachedThumb = false,
        ?Carbon $scriptApprovedAt = null,
    ): array {
        $hasVideo = $hasAttachedVideo;
        $hasThumb = $hasAttachedThumb;
        $hasAudio = false;
        $hasScript = false;

        $videos = [];
        $thumbnails = [];
        $audios = [];
        $scripts = [];
        $ignored = [];

        foreach ($folderFiles as $file) {
            $name = (string) ($file->name ?? '');
            $lowerName = strtolower($name);
            $mime = strtolower((string) ($file->mime_type ?? ''));
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            $summary = [
                'id' => $file->drive_file_id,
                'name' => $name,
                'mime_type' => $file->mime_type,
                'size' => $file->size,
                'thumbnail_url' => $file->thumbnail_url,
                'web_view_url' => $file->web_view_url,
            ];

            if ($file->is_video || str_starts_with($mime, 'video/')) {
                $hasVideo = true;
                $videos[] = $summary;
            } elseif ($file->is_image || str_starts_with($mime, 'image/')) {
                $hasThumb = true;
                $thumbnails[] = $summary;
            } elseif (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'm4a'], true)) {
                if (str_contains($lowerName, 'sfx_only') || str_contains($lowerName, 'final_audio')) {
                    $ignored[] = $summary + ['reason' => 'ignored_audio'];
                    continue;
                }
                $hasAudio = true;
                $audios[] = $summary;
            } elseif (
                $mime === 'application/vnd.google-apps.document'
                || str_starts_with($mime, 'text/')
                || $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                || in_array($ext, ['txt', 'md', 'docx'], true)
            ) {
                if (str_contains($lowerName, 'publish') || str_contains($lowerName, 'hooks')) {
                    $ignored[] = $summary + ['reason' => 'ignored_script'];
                    continue;
                }
                $hasScript = true;
                $scripts[] = $summary;
            }
        }

        $assets = [
            'has_script' => $hasScript,
            'has_audio' => $hasAudio,
            'has_video' => $hasVideo,
            'has_thumbnail' => $hasThumb,
        ];

        return [
            'suggested_stage' => $this->suggestStageFromAssets($assets, $scriptApprovedAt !== null),
            'assets' => $assets,
            'files' => [
                'videos' => $videos,
                'thumbnails' => $thumbnails,
                'audios' => $audios,
                'scripts' => $scripts,
                'ignored' => $ignored,
            ],
        ];
    }

    /**
     * Suggest stage based on detected assets:
     * - video + thumbnail => ready
     * - video (no thumbnail) => thumbnail
     * - audio (no video) => video
     * - script (no audio) => voiceover ONLY when script is approved; otherwise script
     * - none => script
     */
    public function suggestStageFromAssets(array $assets, bool $scriptApproved = true): string
    {
        if (! empty($assets['has_video']) && ! empty($assets['has_thumbnail'])) {
            return 'ready';
        }
        if (! empty($assets['has_video'])) {
            return 'thumbnail';
        }
        if (! empty($assets['has_audio'])) {
            return 'video';
        }
        if (! empty($assets['has_script'])) {
            return $scriptApproved ? 'voiceover' : 'script';
        }

        return 'script';
    }
}
