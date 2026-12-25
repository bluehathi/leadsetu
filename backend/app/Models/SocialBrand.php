<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SocialBrand extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'name',
        'niche',
        'description',
        'made_for_kids',
    ];

    protected $casts = [
        'made_for_kids' => 'boolean',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class, 'social_brand_id');
    }

    public function stories(): HasMany
    {
        return $this->hasMany(SocialStory::class, 'social_brand_id');
    }
}
