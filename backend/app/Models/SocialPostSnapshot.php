<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/** A post's numbers at a fixed age, so posts can be compared fairly. Written by SocialPerformanceService. */
class SocialPostSnapshot extends Model
{
    use BelongsToWorkspace;

    protected $casts = [
        'milestone_hours' => 'integer',
        'age_hours' => 'float',
        'published_at' => 'datetime',
        'views' => 'integer',
        'likes' => 'integer',
        'comments' => 'integer',
        'reposts' => 'integer',
        'saves' => 'integer',
        'shares' => 'integer',
    ];
}
