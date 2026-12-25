<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VideoRetention extends Model
{
    use BelongsToWorkspace;

    protected $table = 'video_retention';

    protected $fillable = [
        'workspace_id',
        'social_account_id',
        'platform',
        'video_id',
        'second',
        'elapsed_ratio',
        'watch_ratio',
        'relative_performance',
        'reels_skip_rate',
        'avg_watch_time_ms',
        'total_watch_time_ms',
        'duration_seconds',
        'curve',
        'curve_saved_at',
        'fetched_at',
    ];

    protected $casts = [
        'second' => 'integer',
        'elapsed_ratio' => 'float',
        'watch_ratio' => 'float',
        'relative_performance' => 'float',
        'reels_skip_rate' => 'float',
        'avg_watch_time_ms' => 'integer',
        'total_watch_time_ms' => 'integer',
        'duration_seconds' => 'integer',
        'curve' => 'array',
        'curve_saved_at' => 'datetime',
        'fetched_at' => 'datetime',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }
}
