<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A suggested post for the weekly plan. Nothing is scheduled until it is approved. */
class SocialPlanProposal extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'social_account_id', 'social_content_id', 'social_idea_id', 'title', 'content_type', 'hook', 'description',
        'target_keyword', 'reason', 'scheduled_at', 'status', 'decided_at',
    ];

    protected $casts = ['scheduled_at' => 'datetime', 'decided_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(SocialAccount::class, 'social_account_id');
    }

    public function content(): BelongsTo
    {
        return $this->belongsTo(SocialContent::class, 'social_content_id');
    }

    public function idea(): BelongsTo
    {
        return $this->belongsTo(SocialIdea::class, 'social_idea_id');
    }
}
