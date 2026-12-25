<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialStory extends Model
{
    use BelongsToWorkspace, HasFactory;

    public const PRODUCTION_STAGES = ['script', 'voiceover', 'video', 'thumbnail', 'ready', 'published', 'hold', 'dropped'];

    protected $fillable = [
        'social_brand_id',
        'title',
        'drive_folder_id',
        'production_stage',
        'script_approved_at',
        'notes',
        'series',
        'labels',
    ];

    protected $casts = [
        'labels' => 'array',
        'script_approved_at' => 'datetime',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(SocialBrand::class, 'social_brand_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(SocialContent::class, 'story_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isReady(): bool
    {
        return $this->production_stage === 'ready';
    }

    public function isSchedulable(): bool
    {
        return in_array($this->production_stage, ['ready', 'published'], true);
    }
}
