<?php

namespace App\Http\Requests\Social;

use App\Models\SocialContent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSocialContentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspaceId = $this->user()?->workspace_id;

        return [
            'social_account_id' => [
                'sometimes',
                'integer',
                Rule::exists('social_accounts', 'id')->where('workspace_id', $workspaceId),
            ],
            'story_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('social_stories', 'id')->where('workspace_id', $workspaceId),
            ],
            'platform' => ['sometimes', Rule::in(SocialContent::PLATFORMS)],
            'content_type' => ['sometimes', Rule::in(SocialContent::TYPES)],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'first_comment' => ['nullable', 'string', 'max:2000'],
            'pin_first_comment' => ['sometimes', 'boolean'],
            'contains_ai_content' => ['sometimes', 'boolean'],
            'is_trial_reel' => ['sometimes', 'boolean'],
            'trial_graduation_strategy' => ['nullable', Rule::in(SocialContent::TRIAL_STRATEGIES)],
            'hook' => ['nullable', 'string', 'max:1000'],
            'script' => ['nullable', 'string', 'max:20000'],
            'tags' => ['nullable', 'array', 'max:30'],
            'tags.*' => ['string', 'max:60'],
            'hashtags' => ['nullable', 'array', 'max:30'],
            'hashtags.*' => ['string', 'max:60'],
            'thumbnail_url' => ['nullable', 'url', 'max:500'],
            'drive_folder_id' => ['nullable', 'string', 'max:255'],
            'drive_folder_name' => ['nullable', 'string', 'max:255'],
            'drive_file_id' => ['nullable', 'string', 'max:255'],
            'drive_file_name' => ['nullable', 'string', 'max:255'],
            'drive_file_url' => ['nullable', 'url', 'max:500'],
            'drive_mime_type' => ['nullable', 'string', 'max:100'],
            'drive_thumbnail_file_id' => ['nullable', 'string', 'max:255'],
            'youtube_video_id' => ['nullable', 'string', 'max:100'],
            'instagram_media_id' => ['nullable', 'string', 'max:100'],
            'published_url' => ['nullable', 'url', 'max:500'],
            'drive_media_ids' => ['sometimes', 'array', 'max:'.SocialContent::MAX_SLIDES],
            'drive_media_ids.*' => ['string', 'max:255'],
            'target_keyword' => ['nullable', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(SocialContent::STATUSES)],
            'production_stage' => ['sometimes', 'nullable', Rule::in(SocialContent::PRODUCTION_STAGES)],
            'scheduled_at' => ['nullable', 'date'],
        ];
    }
}
