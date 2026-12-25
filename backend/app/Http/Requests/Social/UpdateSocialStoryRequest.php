<?php

namespace App\Http\Requests\Social;

use App\Models\SocialStory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSocialStoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $workspaceId = $this->user()?->workspace_id;

        return [
            'social_brand_id' => [
                'sometimes',
                'integer',
                Rule::exists('social_brands', 'id')->where('workspace_id', $workspaceId),
            ],
            'title' => ['sometimes', 'string', 'max:255'],
            'drive_folder_id' => ['nullable', 'string', 'max:255'],
            'production_stage' => ['sometimes', 'nullable', Rule::in(SocialStory::PRODUCTION_STAGES)],
            'script_approved' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'series' => ['nullable', 'string', 'max:120'],
            'labels' => ['nullable', 'array', 'max:20'],
            'labels.*' => ['string', 'max:60'],
        ];
    }
}
