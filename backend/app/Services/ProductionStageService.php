<?php

namespace App\Services;

use App\Models\GoogleDriveFile;
use App\Models\SocialContent;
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
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image'])
            : collect();

        return $this->evaluate($content, $folderFiles);
    }

    /**
     * Batch-compute suggested_production_stage for a collection of SocialContent items (1 DB query).
     *
     * @return array<int, array{suggested_stage: string, assets: array}>
     */
    public function inspectMany(Collection $items): array
    {
        $folderIds = $items->pluck('drive_folder_id')->filter()->unique()->values()->all();
        $filesByFolder = ! empty($folderIds)
            ? GoogleDriveFile::query()
                ->whereIn('parent_folder_id', $folderIds)
                ->where('is_folder', false)
                ->get(['drive_file_id', 'parent_folder_id', 'name', 'mime_type', 'is_video', 'is_image'])
                ->groupBy('parent_folder_id')
            : collect();

        $out = [];
        foreach ($items as $item) {
            $folderFiles = $item->drive_folder_id
                ? $filesByFolder->get($item->drive_folder_id, collect())
                : collect();
            $out[$item->id] = $this->evaluate($item, $folderFiles);
        }

        return $out;
    }

    /**
     * Resolve the stage to store when Drive files/folders are attached or refreshed.
     * - Manual 'hold' and 'dropped' are never overridden.
     * - Script approval stays manual: a script file alone never auto-advances 'script' -> 'voiceover'.
     */
    public function resolveAutoStage(?string $currentStage, array $assets, bool $explicitlySet = false): string
    {
        $stage = in_array($currentStage, SocialContent::PRODUCTION_STAGES, true) ? $currentStage : 'script';
        if ($explicitlySet || in_array($stage, ['hold', 'dropped'], true)) {
            return $stage;
        }

        $suggested = $this->suggestStageFromAssets($assets);

        // Script approval stays manual.
        if ($stage === 'script' && $suggested === 'voiceover') {
            return 'script';
        }

        return $suggested;
    }

    protected function evaluate(SocialContent $content, Collection $folderFiles): array
    {
        $hasVideo = (bool) $content->drive_file_id;
        $hasThumb = (bool) $content->drive_thumbnail_file_id;
        $hasAudio = false;
        $hasScript = false;

        foreach ($folderFiles as $file) {
            $mime = strtolower((string) ($file->mime_type ?? ''));
            $ext = strtolower(pathinfo((string) ($file->name ?? ''), PATHINFO_EXTENSION));

            if ($file->is_video || str_starts_with($mime, 'video/')) {
                $hasVideo = true;
            } elseif ($file->is_image || str_starts_with($mime, 'image/')) {
                $hasThumb = true;
            } elseif (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac'], true)) {
                $hasAudio = true;
            } elseif (
                str_starts_with($mime, 'text/')
                || $mime === 'application/vnd.google-apps.document'
                || $mime === 'application/pdf'
                || in_array($ext, ['txt', 'md', 'doc', 'docx', 'rtf', 'pdf'], true)
            ) {
                $hasScript = true;
            }
        }

        $assets = [
            'has_script' => $hasScript,
            'has_audio' => $hasAudio,
            'has_video' => $hasVideo,
            'has_thumbnail' => $hasThumb,
        ];

        return [
            'suggested_stage' => $this->suggestStageFromAssets($assets),
            'assets' => $assets,
        ];
    }

    public function suggestStageFromAssets(array $assets): string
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
            return 'voiceover';
        }

        return 'script';
    }
}
