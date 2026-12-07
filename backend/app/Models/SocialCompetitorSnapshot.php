<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialCompetitorSnapshot extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'social_competitor_id',
        'followers_count',
        'avg_views',
        'engagement_rate',
        'posts_count',
        'recorded_date',
    ];

    protected $casts = [
        'followers_count' => 'integer',
        'avg_views' => 'integer',
        'engagement_rate' => 'float',
        'posts_count' => 'integer',
        'recorded_date' => 'date',
    ];

    public function competitor(): BelongsTo
    {
        return $this->belongsTo(SocialCompetitor::class, 'social_competitor_id');
    }
}
