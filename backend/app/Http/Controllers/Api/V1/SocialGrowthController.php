<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Social\AnalyzeKeywordRequest;
use App\Http\Requests\Social\GenerateIdeasRequest;
use App\Http\Requests\Social\StoreCompetitorRequest;
use App\Models\SocialAccount;
use App\Models\SocialCompetitor;
use App\Models\SocialIdea;
use App\Models\SocialKeyword;
use App\Services\CompetitorSyncService;
use App\Services\SocialGrowthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SocialGrowthController extends Controller
{
    public function __construct(
        protected SocialGrowthService $growth,
        protected CompetitorSyncService $competitorSync,
    ) {
    }

    public function keywords(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SocialKeyword::class);

        $query = SocialKeyword::query()->with('account:id,platform,account_name,handle');
        if ($platform = $request->query('platform')) {
            $query->where('platform', $platform);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function analyzeKeyword(AnalyzeKeywordRequest $request): JsonResponse
    {
        Gate::authorize('create', SocialKeyword::class);

        $data = $request->validated();
        $keyword = $this->growth->analyzeKeyword(
            $data['keyword'],
            $data['platform'],
            $data['social_account_id'] ?? null,
        );

        return response()->json(['data' => $keyword], 201);
    }

    public function destroyKeyword(SocialKeyword $socialKeyword): JsonResponse
    {
        Gate::authorize('delete', $socialKeyword);
        $socialKeyword->delete();

        return response()->json(null, 204);
    }

    public function competitors(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SocialCompetitor::class);

        $query = SocialCompetitor::query()
            ->with([
                'account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache',
                'brand:id,name',
            ]);
        if ($platform = $request->query('platform')) {
            $query->where('platform', $platform);
        }
        if ($brandId = $request->query('social_brand_id')) {
            $query->where('social_brand_id', (int) $brandId);
        }

        $items = $query->latest()->get()->map(function (SocialCompetitor $c) {
            $arr = $c->toArray();
            $arr['benchmark'] = $this->competitorSync->buildBenchmark($c);
            return $arr;
        });

        return response()->json(['data' => $items]);
    }

    public function showCompetitor(Request $request, SocialCompetitor $socialCompetitor): JsonResponse
    {
        Gate::authorize('view', $socialCompetitor);

        if ($request->boolean('refresh')) {
            try {
                $socialCompetitor = $this->competitorSync->syncCompetitor($socialCompetitor);
            } catch (\Throwable $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } else {
            $socialCompetitor->load([
                'account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache',
                'brand:id,name',
                'snapshots' => fn ($q) => $q->latest('recorded_date')->limit(30),
            ]);
        }

        $arr = $socialCompetitor->toArray();
        $arr['benchmark'] = $this->competitorSync->buildBenchmark($socialCompetitor);

        return response()->json(['data' => $arr]);
    }

    public function syncCompetitor(SocialCompetitor $socialCompetitor): JsonResponse
    {
        Gate::authorize('update', $socialCompetitor);

        try {
            $synced = $this->competitorSync->syncCompetitor($socialCompetitor);
            $arr = $synced->toArray();
            $arr['benchmark'] = $this->competitorSync->buildBenchmark($synced);

            return response()->json(['data' => $arr]);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function storeCompetitor(StoreCompetitorRequest $request): JsonResponse
    {
        Gate::authorize('create', SocialCompetitor::class);

        $data = $request->validated();
        $autoFetch = (bool) ($data['auto_fetch'] ?? true);
        unset($data['auto_fetch']);

        if (empty($data['channel_name'])) {
            $data['channel_name'] = ltrim((string) $data['handle'], '@');
        }

        $competitor = SocialCompetitor::create(array_merge(
            $data,
            ['last_checked_at' => now()],
        ));

        if ($autoFetch && in_array($competitor->platform, ['youtube', 'instagram'], true)) {
            try {
                $competitor = $this->competitorSync->syncCompetitor($competitor);
            } catch (\Throwable $e) {
                if (empty($request->input('channel_name')) && (int) $competitor->followers_count === 0) {
                    $competitor->delete();
                    return response()->json(['message' => $e->getMessage()], 422);
                }
            }
        }

        app(\App\Services\NotificationService::class)->notifyWorkspace(
            (int) $request->user()?->workspace_id,
            'growth_studio',
            'competitor_added',
            'info',
            'Competitor tracking added',
            "Now tracking {$competitor->channel_name} ({$competitor->platform}).",
            '/social?tab=competitors'
        );

        $arr = $competitor->load([
            'account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache',
            'brand:id,name',
        ])->toArray();
        $arr['benchmark'] = $this->competitorSync->buildBenchmark($competitor);

        return response()->json(['data' => $arr], 201);
    }

    public function destroyCompetitor(SocialCompetitor $socialCompetitor): JsonResponse
    {
        Gate::authorize('delete', $socialCompetitor);
        $socialCompetitor->delete();

        return response()->json(null, 204);
    }

    public function ideas(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SocialIdea::class);

        $query = SocialIdea::query()->with('account:id,platform,account_name,handle');
        if ($platform = $request->query('platform')) {
            $query->where('platform', $platform);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json(['data' => $query->latest()->get()]);
    }

    public function generateIdeas(GenerateIdeasRequest $request): JsonResponse
    {
        Gate::authorize('create', SocialIdea::class);

        $data = $request->validated();
        $account = isset($data['social_account_id'])
            ? SocialAccount::findOrFail($data['social_account_id'])
            : null;

        $ideas = $this->growth->generateIdeas(
            $account,
            $data['platform'] ?? null,
            $data['niche'] ?? null,
        );

        app(\App\Services\NotificationService::class)->notifyWorkspace(
            (int) $request->user()?->workspace_id,
            'ai_ideas',
            'ideas_generated',
            'success',
            count($ideas) . ' Daily AI Ideas ready',
            'Fresh content ideas have been generated in Growth Studio.',
            '/social?tab=ideas'
        );

        return response()->json(['data' => $ideas], 201);
    }

    public function updateIdeaStatus(Request $request, SocialIdea $socialIdea): JsonResponse
    {
        Gate::authorize('update', $socialIdea);

        $validated = $request->validate([
            'status' => ['required', Rule::in(SocialIdea::STATUSES)],
        ]);

        $socialIdea->update($validated);

        return response()->json(['data' => $socialIdea->fresh()]);
    }

    public function convertIdea(Request $request, SocialIdea $socialIdea): JsonResponse
    {
        Gate::authorize('update', $socialIdea);

        $workspaceId = $request->user()?->workspace_id;
        $validated = $request->validate([
            'social_account_id' => [
                'required',
                'integer',
                Rule::exists('social_accounts', 'id')->where('workspace_id', $workspaceId),
            ],
        ]);

        $content = $this->growth->convertIdeaToDraft($socialIdea, (int) $validated['social_account_id']);

        return response()->json(['data' => $content], 201);
    }

    public function bestPostingTimes(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SocialAccount::class);

        $data = $this->growth->getBestPostingTimes(
            $request->query('social_brand_id') ? (int) $request->query('social_brand_id') : null,
            $request->query('social_account_id') ? (int) $request->query('social_account_id') : null,
            $request->query('platform') ?: null,
        );

        return response()->json(['data' => $data]);
    }
}
