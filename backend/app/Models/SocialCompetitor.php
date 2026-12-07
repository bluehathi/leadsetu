<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialCompetitor extends Model
{
    use BelongsToWorkspace, HasFactory;

    public const PLATFORMS = ['youtube', 'instagram', 'facebook'];

    protected $fillable = [
        'social_account_id',
        'social_brand_id',
        'platform',
        'channel_name',
        'handle',
        'external_id',
        'avatar_url',
        'followers_count',
        'posts_count',
        'avg_views',
        'engagement_rate',
        'upload_frequency_per_week',
        'top_video_title',
        'top_video_id',
        'top_video_views',
        'top_video_url',
        'top_video_published_at',
        'recent_videos_cache',
        'sync_error',
        'last_checked_at',
    ];

    protected $casts = [
        'followers_count' => 'integer',
        'posts_count' => 'integer',
        'avg_views' => 'integer',
        'engagement_rate' => 'float',
        'upload_frequency_per_week' => 'float',
        'top_video_views' => 'integer',
        'top_video_published_at' => 'datetime',
        'recent_videos_cache' => 'array',
        'last_checked_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(SocialBrand::class, 'social_brand_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(SocialCompetitorSnapshot::class, 'social_competitor_id');
    }
}
