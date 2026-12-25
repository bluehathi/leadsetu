<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialContent extends Model
{
    use BelongsToWorkspace, HasFactory;

    public const PLATFORMS = ['youtube', 'instagram', 'facebook'];
    public const TYPES = ['video', 'short', 'reel', 'post', 'carousel'];
    public const STATUSES = ['idea', 'competitor_idea', 'draft', 'scheduled', 'published'];
    public const PRODUCTION_STAGES = ['script', 'voiceover', 'video', 'thumbnail', 'ready', 'hold', 'dropped'];
    public const MIN_SLIDES = 2;
    public const MAX_SLIDES = 20;
    public const TRIAL_STRATEGIES = ['SS_PERFORMANCE', 'MANUAL'];

    public const CLEARED_PUBLISH_STATE = [
        'publish_state' => null,
        'publish_state_at' => null,
        'publish_attempts' => 0,
        'next_publish_attempt_at' => null,
        'publish_last_error' => null,
        'publish_error' => null,
        'publish_stage' => null,
        'publish_ref' => null,
        'publish_ref_at' => null,
    ];

    /** Fields baked into an Instagram container when it is created. */
    protected const UPLOADED_FIELDS = [
        'social_account_id', 'title', 'description', 'hashtags', 'content_type', 'drive_file_id', 'drive_mime_type',
        'drive_thumbnail_file_id', 'drive_media', 'thumbnail_url', 'contains_ai_content', 'is_trial_reel', 'trial_graduation_strategy',
    ];

    protected $hidden = ['publish_ref'];

    protected $fillable = [
        'social_account_id',
        'story_id',
        'platform',
        'content_type',
        'title',
        'description',
        'notes',
        'first_comment',
        'pin_first_comment',
        'contains_ai_content',
        'is_trial_reel',
        'trial_graduation_strategy',
        'hook',
        'script',
        'tags',
        'hashtags',
        'thumbnail_url',
        'drive_folder_id',
        'drive_folder_name',
        'drive_file_id',
        'drive_file_name',
        'drive_file_url',
        'drive_mime_type',
        'drive_thumbnail_file_id',
        'drive_media',
        'thumbnail_status',
        'thumbnail_error',
        'thumbnail_synced_at',
        'pre_publish_issues',
        'pre_publish_checked_at',
        'youtube_video_id',
        'instagram_media_id',
        'published_url',
        'first_comment_id',
        'publish_error',
        'first_comment_error',
        'target_keyword',
        'status',
        'production_stage',
        'scheduled_at',
        'published_at',
        'seo_score',
        'seo_breakdown',
        'views_count',
        'likes_count',
        'comments_count',
        'reposts_count',
        'saves_count',
        'shares_count',
    ];

    protected $casts = [
        'tags' => 'array',
        'hashtags' => 'array',
        'seo_breakdown' => 'array',
        'drive_media' => 'array',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'thumbnail_synced_at' => 'datetime',
        'pre_publish_issues' => 'array',
        'pre_publish_checked_at' => 'datetime',
        'publish_state_at' => 'datetime',
        'next_publish_attempt_at' => 'datetime',
        'publish_ref_at' => 'datetime',
        'publish_attempts' => 'integer',
        'pin_first_comment' => 'boolean',
        'contains_ai_content' => 'boolean',
        'is_trial_reel' => 'boolean',
        'seo_score' => 'integer',
        'views_count' => 'integer',
        'likes_count' => 'integer',
        'comments_count' => 'integer',
        'reposts_count' => 'integer',
        'saves_count' => 'integer',
        'shares_count' => 'integer',
    ];

    protected static function booted(): void
    {
        // A Facebook post has photos or one video, so the latest choice replaces the other.
        static::saving(function (SocialContent $content) {
            if ($content->platform !== 'facebook' || ! $content->drive_media || ! $content->drive_file_id) {
                return;
            }
            $content->forceFill($content->isDirty('drive_file_id') && ! $content->isDirty('drive_media')
                ? ['drive_media' => null]
                : ['drive_file_id' => null, 'drive_file_name' => null, 'drive_file_url' => null, 'drive_mime_type' => null]);
        });

        static::updating(function (SocialContent $content) {
            if ($content->isDirty('publish_state')) {
                return;
            }

            // Rescheduling a failed post, or marking it published by hand, starts it fresh.
            $rescheduled = $content->isDirty(['status', 'scheduled_at'])
                && ($content->publish_state === null ? $content->publish_error !== null : in_array($content->publish_state, ['failed', 'retrying'], true));
            $markedPublished = $content->isDirty('status') && $content->status === 'published' && $content->publish_state === 'needs_review';
            if ($rescheduled || $markedPublished) {
                $content->forceFill(self::CLEARED_PUBLISH_STATE);

                return;
            }

            // An unpublished container holds the old caption and media, so an edit must discard it.
            if ($content->publish_stage === 'container' && $content->publish_state !== 'publishing' && $content->isDirty(self::UPLOADED_FIELDS)) {
                $content->forceFill(['publish_stage' => null, 'publish_ref' => null, 'publish_ref_at' => null]);
            }
        });
    }

    public function isCarousel(): bool
    {
        return $this->platform === 'instagram' && $this->content_type === 'carousel';
    }

    /** Publishes drive_media: an Instagram carousel, or a Facebook post with photos. */
    public function usesSlides(): bool
    {
        return $this->isCarousel() || ($this->platform === 'facebook' && ! empty($this->drive_media));
    }

    /** Why the slides cannot be published, or null when they can. */
    public function slidesProblem(): ?string
    {
        $count = count($this->drive_media ?? []);

        return match (true) {
            ! $this->usesSlides() => null,
            $this->platform === 'facebook' => match (true) {
                $count > self::MAX_SLIDES => 'A Facebook post can have at most '.self::MAX_SLIDES." photos here (it has {$count}).",
                collect($this->drive_media)->contains(fn ($s) => str_starts_with($s['mime_type'], 'video/')) => 'Facebook photo posts cannot include videos.',
                default => null,
            },
            $count < self::MIN_SLIDES => 'A carousel needs at least '.self::MIN_SLIDES." slides (it has {$count}).",
            $count > self::MAX_SLIDES => 'A carousel can have at most '.self::MAX_SLIDES." slides (it has {$count}).",
            default => null,
        };
    }

    /** The platform has confirmed this post exists. */
    public function isLive(): bool
    {
        return match ($this->platform) {
            'youtube' => ! empty($this->youtube_video_id),
            'instagram' => ! empty($this->instagram_media_id) || ($this->status === 'published' && ! empty($this->published_url)),
            default => $this->status === 'published' && ! empty($this->published_url),
        };
    }

    /** Something was sent to the platform and we do not know yet whether it became a post. */
    public function hasUploadInFlight(): bool
    {
        return in_array($this->publish_stage, ['uploading', 'submitting'], true);
    }

    /** Edits now would not reach the post that is on its way out. */
    public function isPublishLocked(): bool
    {
        return in_array($this->publish_state, ['queued', 'publishing'], true)
            || ($this->publish_state === 'retrying' && $this->hasUploadInFlight());
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function story(): BelongsTo
    {
        return $this->belongsTo(SocialStory::class, 'story_id');
    }

    public function effectiveProductionStage(): string
    {
        if ($this->story_id && $this->story) {
            return (string) ($this->story->production_stage ?: 'script');
        }

        return (string) ($this->production_stage ?: 'script');
    }

    public function effectiveNotes(): ?string
    {
        if ($this->story_id && $this->story) {
            return $this->story->notes;
        }

        return $this->notes;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
