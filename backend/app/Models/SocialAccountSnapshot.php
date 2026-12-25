<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** One row per channel per day. Written by SocialPerformanceService. */
class SocialAccountSnapshot extends Model
{
    use BelongsToWorkspace;

    protected $casts = [
        'followers_count' => 'integer',
        'lifetime_views' => 'integer',
        'posts_count' => 'integer',
        'engagement_rate' => 'float',
    ];
}
