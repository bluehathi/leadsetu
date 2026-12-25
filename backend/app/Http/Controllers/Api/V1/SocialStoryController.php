<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\AppliesResourcePolicy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Social\StoreSocialStoryRequest;
use App\Http\Requests\Social\UpdateSocialStoryRequest;
use App\Models\SocialContent;
use App\Models\SocialStory;
use App\Services\ActivityLogService;
use App\Services\ProductionStageService;
use App\Services\SocialStoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class SocialStoryController extends Controller implements HasMiddleware
{
    use AppliesResourcePolicy;

    public function __construct(
        protected SocialStoryService $stories,
        protected ProductionStageService $stageService,
        protected ActivityLogService $audit,
    ) {
    }

    public static function middleware(): array
    {
        return static::resourcePolicy(SocialStory::class, 'social_story');
    }

    public function index(Request $request): JsonResponse
    {
        $query = SocialStory::query()
            ->with([
                'brand:id,name',
                'posts' => fn ($q) => $q->with('account:id,platform,account_name,handle,analytics_synced_at,last_synced_at')->orderBy('id'),
            ]);

        if ($brandId = $request->query('brand_id') ?: $request->query('social_brand_id')) {
            $query->where('social_brand_id', (int) $brandId);
        }
        if ($stage = $request->query('production_stage')) {
            $query->where('production_stage', $stage);
        }
        if ($series = $request->query('series')) {
            $query->where('series', $series);
        }
        if ($label = $request->query('label')) {
            $query->whereJsonContains('labels', $label);
        }
        if ($missingPlatform = $request->query('missing_platform')) {
            $query->where('production_stage', 'published')
                ->whereDoesntHave('posts', fn ($pq) => $pq->where('platform', $missingPlatform)->where('status', 'published'));
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($sub) use ($search) {
                $sub->where('title', 'like', "%{$search}%")
                    ->orWhere('series', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $items = $query->latest()->get();
        $inspections = $this->stageService->inspectStories($items);

        $data = $items->map(fn (SocialStory $story) => $this->stories->present($story, $inspections[$story->id] ?? null));

        if ($request->query('sort') === 'total_views') {
            $data = $data->sortByDesc(fn ($s) => $s['total_views'] ?? -1)->values();
        }

        return response()->json(['data' => $data]);
    }

    public function store(StoreSocialStoryRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $scriptApproved = (bool) ($validated['script_approved'] ?? false);

        try {
            $story = $this->stories->create($validated, $scriptApproved);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->log('social_story_created', $story, "Created story: {$story->title}");
        $inspection = $this->stageService->inspectStory($story);

        return response()->json([
            'data' => $this->stories->present($story, $inspection, true),
        ], 201);
    }

    public function show(SocialStory $socialStory): JsonResponse
    {
        $socialStory->load([
            'brand:id,name',
            'posts' => fn ($q) => $q->with('account:id,platform,account_name,handle,analytics_synced_at,last_synced_at')->orderBy('id'),
        ]);
        $inspection = $this->stageService->inspectStory($socialStory);

        return response()->json([
            'data' => $this->stories->present($socialStory, $inspection, true),
        ]);
    }

    public function update(UpdateSocialStoryRequest $request, SocialStory $socialStory): JsonResponse
    {
        $validated = $request->validated();
        $scriptApproved = array_key_exists('script_approved', $validated) ? (bool) $validated['script_approved'] : null;

        try {
            $result = $this->stories->update($socialStory, $validated, $scriptApproved);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->log('social_story_updated', $result['story'], "Updated story: {$result['story']->title}");

        $payload = [
            'data' => $this->stories->present($result['story'], $result['inspection'], true),
        ];
        if ($result['warning']) {
            $payload['warning'] = $result['warning'];
        }

        return response()->json($payload);
    }

    public function destroy(SocialStory $socialStory): JsonResponse
    {
        $title = $socialStory->title;
        // DB FK is nullOnDelete; detach explicitly too for clarity.
        SocialContent::query()->where('story_id', $socialStory->id)->update(['story_id' => null]);
        $socialStory->delete();
        $this->audit->log('social_story_deleted', $socialStory, "Deleted story (posts kept): {$title}");

        return response()->json(null, 204);
    }

    public function createPosts(Request $request, SocialStory $socialStory): JsonResponse
    {
        Gate::authorize('create', SocialContent::class);
        Gate::authorize('view', $socialStory);

        $workspaceId = $request->user()?->workspace_id;
        $validated = $request->validate([
            'posts' => ['required', 'array', 'min:1', 'max:20'],
            'posts.*.social_account_id' => [
                'required',
                'integer',
                Rule::exists('social_accounts', 'id')->where('workspace_id', $workspaceId),
            ],
            'posts.*.content_type' => ['sometimes', 'nullable', Rule::in(SocialContent::TYPES)],
            'posts.*.title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'posts.*.description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'posts.*.hashtags' => ['sometimes', 'nullable', 'array', 'max:30'],
            'posts.*.hashtags.*' => ['string', 'max:60'],
            'posts.*.tags' => ['sometimes', 'nullable', 'array', 'max:30'],
            'posts.*.tags.*' => ['string', 'max:60'],
            'posts.*.hook' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'posts.*.first_comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'posts.*.pin_first_comment' => ['sometimes', 'boolean'],
            'posts.*.is_trial_reel' => ['sometimes', 'boolean'],
            'posts.*.contains_ai_content' => ['sometimes', 'boolean'],
            'posts.*.drive_file_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'posts.*.drive_file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'posts.*.drive_file_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'posts.*.drive_mime_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'posts.*.drive_thumbnail_file_id' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $created = $this->stories->createPosts($socialStory, $validated['posts']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->log('social_story_posts_created', $socialStory, "Created " . count($created) . " draft post(s) for story: {$socialStory->title}");

        return response()->json([
            'data' => $created,
        ], 201);
    }

    public function linkPosts(Request $request, SocialStory $socialStory): JsonResponse
    {
        Gate::authorize('update', $socialStory);

        $validated = $request->validate([
            'post_ids' => ['required', 'array', 'min:1', 'max:50'],
            'post_ids.*' => ['integer'],
            'force' => ['sometimes', 'boolean'],
        ]);

        try {
            $result = $this->stories->linkPosts($socialStory, $validated['post_ids'], (bool) ($validated['force'] ?? false), 'ui');
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->audit->log('social_story_posts_linked', $socialStory, 'Linked '.count($result['linked'])." post(s) to story: {$socialStory->title}");

        return response()->json(['data' => $result]);
    }

    public function unlinkPost(SocialContent $socialContent): JsonResponse
    {
        Gate::authorize('update', $socialContent);

        $result = $this->stories->unlinkPost($socialContent, 'ui');
        $this->audit->log('social_story_post_unlinked', $socialContent, "Unlinked post #{$socialContent->id} from story");

        return response()->json(['data' => $result]);
    }
}
