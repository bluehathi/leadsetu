<?php

namespace App\Policies;

use App\Models\SocialStory;
use App\Models\User;
use App\Policies\Concerns\ChecksWorkspace;

class SocialStoryPolicy
{
    use ChecksWorkspace;

    public function viewAny(User $user): bool
    {
        return $user->workspace_id !== null && $user->can('view_social_accounts');
    }

    public function view(User $user, SocialStory $story): bool
    {
        return $this->sameWorkspace($user, $story) && $user->can('view_social_accounts');
    }

    public function create(User $user): bool
    {
        return $user->workspace_id !== null && $user->can('manage_social_content');
    }

    public function update(User $user, SocialStory $story): bool
    {
        return $this->sameWorkspace($user, $story) && $user->can('manage_social_content');
    }

    public function delete(User $user, SocialStory $story): bool
    {
        return $this->sameWorkspace($user, $story) && $user->can('manage_social_content');
    }
}
