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
    public const TRIAL_STRATEGIES = ['SS_PERFORMANCE', 'MANUAL'];

    protected $fillable = [
        'social_account_id',
        'platform',
        'content_type',
        'title',
        'description',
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
        'scheduled_at',
        'published_at',
        'seo_score',
        'seo_breakdown',
        'views_count',
        'likes_count',
        'comments_count',
    ];

    protected $casts = [
        'tags' => 'array',
        'hashtags' => 'array',
        'seo_breakdown' => 'array',
        'scheduled_at' => 'datetime',
        'published_at' => 'datetime',
        'thumbnail_synced_at' => 'datetime',
        'pre_publish_issues' => 'array',
        'pre_publish_checked_at' => 'datetime',
        'pin_first_comment' => 'boolean',
        'contains_ai_content' => 'boolean',
        'is_trial_reel' => 'boolean',
        'seo_score' => 'integer',
        'views_count' => 'integer',
        'likes_count' => 'integer',
        'comments_count' => 'integer',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
