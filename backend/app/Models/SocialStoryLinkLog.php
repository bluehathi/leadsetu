<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialStoryLinkLog extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'run_id',
        'social_story_id',
        'social_content_id',
        'previous_story_id',
        'match_confidence',
        'match_reason',
        'source',
    ];

    public function story(): BelongsTo
    {
        return $this->belongsTo(SocialStory::class, 'social_story_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(SocialContent::class, 'social_content_id');
    }
}
