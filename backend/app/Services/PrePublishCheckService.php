<?php

namespace App\Services;

use App\Models\GoogleDriveConnection;
use App\Models\SocialContent;

class PrePublishCheckService
{
    public function __construct(
        protected SocialOAuthSyncService $oauthSync,
        protected GoogleDriveService $driveService,
    ) {
    }

    /**
     * Run pre-publish health checks on a SocialContent item and persist the result.
     */
    public function check(SocialContent $content): array
    {
        $content->loadMissing('account');
        $issues = [];
        $warnings = [];

        $account = $content->account;
        if (! $account) {
            $issues[] = 'Target social account is missing.';
        } else {
            if ($account->status === 'needs_reauth') {
                $issues[] = ucfirst($account->platform).' token expired — reconnect account before publish.';
            } elseif (! $account->access_token) {
                $issues[] = ucfirst($account->platform).' access token is missing — connect via OAuth.';
            } elseif ($account->platform === 'youtube') {
                $ytToken = $this->oauthSync->getFreshYouTubeToken($account);
                if (! $ytToken && $account->fresh()?->status !== 'needs_reauth') {
                    $warnings[] = 'YouTube could not be reached to check the login. LeadSetu will try again.';
                } elseif (! $ytToken) {
                    $issues[] = 'YouTube token expired — reconnect channel before publish.';
                }
            } elseif (in_array($account->platform, ['instagram', 'facebook'], true) && ! $account->external_id) {
                $issues[] = ucfirst($account->platform).' account/page ID is missing.';
            }
        }

        $title = trim((string) $content->title);
        if ($title === '') {
            $issues[] = 'Title is empty.';
        } elseif ($content->platform === 'youtube' && mb_strlen($title) > 100) {
            $warnings[] = 'YouTube title exceeds 100 chars and will be truncated on upload.';
        }

        if ($content->platform === 'instagram') {
            $captionLen = mb_strlen(trim(($title ? "{$title}\n\n" : '').(string) ($content->description ?? '')));
            if ($captionLen > 2200) {
                $warnings[] = 'Instagram caption exceeds 2,200 chars and will be truncated.';
            }
        }

        $needsDriveMedia = in_array($content->platform, ['youtube', 'instagram'], true);
        if ($content->platform === 'youtube' && ! $content->drive_file_id) {
            $issues[] = 'No Google Drive video file attached for YouTube upload.';
        } elseif ($content->usesSlides()) {
            if ($problem = $content->slidesProblem()) {
                $issues[] = $problem;
            }
        } elseif ($content->platform === 'instagram' && ! $content->drive_file_id && ! $content->drive_thumbnail_file_id) {
            $issues[] = 'No Google Drive video or image attached for Instagram publish.';
        }

        if ($content->usesSlides() || $content->drive_file_id || $content->drive_thumbnail_file_id || $needsDriveMedia) {
            $driveConn = GoogleDriveConnection::withoutGlobalScopes()
                ->where('workspace_id', $content->workspace_id)
                ->first();

            if (! $driveConn) {
                if ($content->usesSlides() || $content->drive_file_id || $content->drive_thumbnail_file_id) {
                    $issues[] = 'Google Drive is disconnected — reconnect Drive to access attached media.';
                }
            } else {
                if (! $driveConn->lock_to_default_folder || ! $driveConn->default_folder_id) {
                    $issues[] = 'Google Drive folder lock is not configured in Growth Studio.';
                } else {
                    try {
                        $this->driveService->ensureFreshToken($driveConn);
                        if ($content->drive_file_id) {
                            $videoFile = $this->driveService->findOrFetchFile($driveConn, $content->drive_file_id);
                            if (! $videoFile) {
                                $issues[] = 'Attached Google Drive video file was not found (may have been deleted/trashed).';
                            }
                        }
                        foreach ($content->usesSlides() ? ($content->drive_media ?? []) : [] as $i => $slide) {
                            if (! $this->driveService->findOrFetchFile($driveConn, $slide['id'])) {
                                $issues[] = 'Slide '.($i + 1)." ({$slide['name']}) was not found in Google Drive.";
                            }
                        }
                        if ($content->drive_thumbnail_file_id) {
                            $thumbFile = $this->driveService->findOrFetchFile($driveConn, $content->drive_thumbnail_file_id);
                            if (! $thumbFile) {
                                $warnings[] = 'Attached Google Drive thumbnail image was not found.';
                            }
                        }
                    } catch (\Throwable $e) {
                        $issues[] = 'Google Drive error: '.$e->getMessage();
                    }
                }
            }
        }

        $now = now();
        $content->forceFill([
            'pre_publish_issues' => $issues,
            'pre_publish_checked_at' => $now,
        ])->save();

        return [
            'ok' => empty($issues),
            'issues' => $issues,
            'warnings' => $warnings,
            'checked_at' => $now->toIso8601String(),
        ];
    }
}
