<?php

namespace App\Services;

use App\Models\SocialAccount;
use App\Models\SocialCompetitor;
use App\Models\SocialCompetitorSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CompetitorSyncService
{
    public function __construct(
        protected SocialOAuthSyncService $oauthSync,
    ) {
    }

    /**
     * Sync live metrics and recent videos for a competitor from YouTube or Instagram.
     */
    public function syncCompetitor(SocialCompetitor $competitor): SocialCompetitor
    {
        try {
            $updated = match ($competitor->platform) {
                'youtube' => $this->syncYouTube($competitor),
                'instagram' => $this->syncInstagram($competitor),
                default => throw new RuntimeException('Live auto-sync is only supported for YouTube and Instagram competitors.'),
            };

            $updated->forceFill([
                'sync_error' => null,
                'last_checked_at' => now(),
            ])->save();

            SocialCompetitorSnapshot::withoutGlobalScopes()->updateOrCreate(
                [
                    'social_competitor_id' => $updated->id,
                    'recorded_date' => now()->toDateString(),
                ],
                [
                    'workspace_id' => $updated->workspace_id,
                    'followers_count' => (int) $updated->followers_count,
                    'avg_views' => (int) $updated->avg_views,
                    'engagement_rate' => (float) $updated->engagement_rate,
                    'posts_count' => (int) $updated->posts_count,
                ]
            );

            return $updated->fresh(['account:id,platform,account_name,handle,followers_count,views_count,posts_count,engagement_rate,analytics_cache', 'brand:id,name']);
        } catch (\Throwable $e) {
            $competitor->forceFill([
                'sync_error' => $e->getMessage(),
                'last_checked_at' => now(),
            ])->save();

            throw $e;
        }
    }

    /**
     * Build a side-by-side benchmark comparison between a competitor and your own channel.
     */
    public function buildBenchmark(SocialCompetitor $competitor): ?array
    {
        $own = $competitor->account;
        if (! $own) {
            $own = SocialAccount::withoutGlobalScopes()
                ->where('workspace_id', $competitor->workspace_id)
                ->where('platform', $competitor->platform)
                ->where('status', 'connected')
                ->first();
        }
        if (! $own) {
            return null;
        }

        $ownAvgViews = (int) ($own->analytics_cache['summary']['avg_views_per_video'] ?? 0);
        if ($ownAvgViews <= 0 && $own->posts_count > 0 && $own->views_count > 0) {
            $ownAvgViews = (int) round($own->views_count / $own->posts_count);
        }

        return [
            'own_account' => [
                'id' => $own->id,
                'account_name' => $own->account_name,
                'handle' => $own->handle,
                'followers_count' => (int) $own->followers_count,
                'avg_views' => $ownAvgViews,
                'engagement_rate' => (float) $own->engagement_rate,
                'posts_count' => (int) $own->posts_count,
            ],
            'deltas' => [
                'followers_diff' => (int) $own->followers_count - (int) $competitor->followers_count,
                'avg_views_diff' => $ownAvgViews - (int) $competitor->avg_views,
                'engagement_diff' => round((float) $own->engagement_rate - (float) $competitor->engagement_rate, 2),
            ],
        ];
    }

    protected function syncYouTube(SocialCompetitor $competitor): SocialCompetitor
    {
        [$token, $apiKey] = $this->resolveYouTubeAuth($competitor);

        $identifier = $this->parseYouTubeIdentifier($competitor->external_id ?: $competitor->handle);
        $params = ['part' => 'snippet,statistics,contentDetails'];
        if ($identifier['type'] === 'id') {
            $params['id'] = $identifier['value'];
        } else {
            $params['forHandle'] = ltrim($identifier['value'], '@');
        }

        $chResp = $this->youtubeGet('https://www.googleapis.com/youtube/v3/channels', $params, $token, $apiKey);
        if (! $chResp->successful()) {
            throw new RuntimeException($chResp->json('error.message') ?: 'Failed to look up YouTube competitor channel.');
        }

        $channel = $chResp->json('items.0');
        if (! $channel) {
            throw new RuntimeException("YouTube channel not found for '{$competitor->handle}'. Try using @handle or UC... channel ID.");
        }

        $snippet = $channel['snippet'] ?? [];
        $stats = $channel['statistics'] ?? [];
        $uploadsPlaylistId = $channel['contentDetails']['relatedPlaylists']['uploads'] ?? null;

        $recentVideos = [];
        if ($uploadsPlaylistId) {
            $plResp = $this->youtubeGet('https://www.googleapis.com/youtube/v3/playlistItems', [
                'part' => 'contentDetails',
                'playlistId' => $uploadsPlaylistId,
                'maxResults' => 15,
            ], $token, $apiKey);

            $videoIds = collect($plResp->json('items', []))
                ->map(fn ($item) => $item['contentDetails']['videoId'] ?? null)
                ->filter()
                ->values()
                ->all();

            if (! empty($videoIds)) {
                $vResp = $this->youtubeGet('https://www.googleapis.com/youtube/v3/videos', [
                    'part' => 'snippet,statistics,contentDetails',
                    'id' => implode(',', $videoIds),
                ], $token, $apiKey);

                foreach ($vResp->json('items', []) as $v) {
                    $vSnippet = $v['snippet'] ?? [];
                    $vStats = $v['statistics'] ?? [];
                    $recentVideos[] = [
                        'id' => (string) ($v['id'] ?? ''),
                        'title' => (string) ($vSnippet['title'] ?? 'Untitled'),
                        'views' => (int) ($vStats['viewCount'] ?? 0),
                        'likes' => (int) ($vStats['likeCount'] ?? 0),
                        'comments' => (int) ($vStats['commentCount'] ?? 0),
                        'duration_seconds' => $this->oauthSync->parseIsoDurationSeconds((string) ($v['contentDetails']['duration'] ?? '')),
                        'published_at' => $vSnippet['publishedAt'] ?? null,
                        'thumbnail_url' => $vSnippet['thumbnails']['medium']['url'] ?? ($vSnippet['thumbnails']['default']['url'] ?? null),
                        'url' => 'https://www.youtube.com/watch?v='.($v['id'] ?? ''),
                    ];
                }
            }
        }

        $count = count($recentVideos);
        $avgViews = $count > 0 ? (int) round(collect($recentVideos)->avg('views')) : 0;
        $engRates = collect($recentVideos)->map(function ($v) {
            $views = max(1, (int) $v['views']);
            return (($v['likes'] + $v['comments']) / $views) * 100;
        });
        $avgEng = $count > 0 ? round((float) $engRates->avg(), 2) : 0.0;
        $topVideo = collect($recentVideos)->sortByDesc('views')->first();
        $freqPerWeek = $this->computeUploadFrequencyPerWeek($recentVideos);

        $handle = $snippet['customUrl'] ?? $competitor->handle;
        if ($handle && ! str_starts_with($handle, '@')) {
            $handle = "@{$handle}";
        }

        $competitor->fill([
            'external_id' => (string) ($channel['id'] ?? $competitor->external_id),
            'channel_name' => (string) ($snippet['title'] ?? $competitor->channel_name),
            'handle' => $handle ?: $competitor->handle,
            'avatar_url' => $snippet['thumbnails']['high']['url'] ?? ($snippet['thumbnails']['default']['url'] ?? $competitor->avatar_url),
            'followers_count' => (int) ($stats['subscriberCount'] ?? 0),
            'posts_count' => (int) ($stats['videoCount'] ?? 0),
            'avg_views' => $avgViews,
            'engagement_rate' => $avgEng,
            'upload_frequency_per_week' => $freqPerWeek,
            'top_video_id' => $topVideo['id'] ?? null,
            'top_video_title' => $topVideo ? mb_strimwidth($topVideo['title'], 0, 250, '…') : null,
            'top_video_views' => (int) ($topVideo['views'] ?? 0),
            'top_video_url' => $topVideo['url'] ?? null,
            'top_video_published_at' => ! empty($topVideo['published_at']) ? Carbon::parse($topVideo['published_at']) : null,
            'recent_videos_cache' => array_slice($recentVideos, 0, 12),
        ]);

        return $competitor;
    }

    protected function syncInstagram(SocialCompetitor $competitor): SocialCompetitor
    {
        $igAccount = null;
        if ($competitor->account && $competitor->account->platform === 'instagram' && $competitor->account->access_token) {
            $igAccount = $competitor->account;
        }
        if (! $igAccount) {
            $igAccount = SocialAccount::withoutGlobalScopes()
                ->where('workspace_id', $competitor->workspace_id)
                ->where('platform', 'instagram')
                ->where('status', 'connected')
                ->whereNotNull('access_token')
                ->whereNotNull('external_id')
                ->first();
        }

        if (! $igAccount) {
            throw new RuntimeException('Connect an Instagram Business account in Growth Studio to auto-sync Instagram competitors.');
        }

        $username = $this->parseInstagramUsername($competitor->handle);
        if ($username === '') {
            throw new RuntimeException('Valid Instagram @username is required.');
        }

        $version = config('services.instagram.graph_version', 'v21.0');
        $fields = "business_discovery.username({$username}){id,username,name,profile_picture_url,followers_count,media_count,media.limit(12){id,caption,media_type,media_product_type,permalink,thumbnail_url,media_url,timestamp,like_count,comments_count}}";

        $resp = Http::get("https://graph.facebook.com/{$version}/{$igAccount->external_id}", [
            'fields' => $fields,
            'access_token' => $igAccount->access_token,
        ]);

        if (! $resp->successful()) {
            $msg = $resp->json('error.message') ?: 'Instagram Business Discovery failed. Note: only public Business/Creator accounts can be discovered.';
            throw new RuntimeException($msg);
        }

        $bd = $resp->json('business_discovery');
        if (! is_array($bd)) {
            throw new RuntimeException("Instagram Business/Creator profile '@{$username}' not found.");
        }

        $followers = (int) ($bd['followers_count'] ?? 0);
        $mediaItems = $bd['media']['data'] ?? [];
        $recentVideos = [];
        foreach ($mediaItems as $m) {
            $caption = trim((string) ($m['caption'] ?? ''));
            $likes = (int) ($m['like_count'] ?? 0);
            $comments = (int) ($m['comments_count'] ?? 0);
            $recentVideos[] = [
                'id' => (string) ($m['id'] ?? ''),
                'title' => $caption !== '' ? mb_strimwidth($caption, 0, 120, '…') : ucfirst(strtolower((string) ($m['media_product_type'] ?? $m['media_type'] ?? 'Post'))),
                'views' => 0, // IG Business Discovery does not expose play counts for third-party accounts
                'likes' => $likes,
                'comments' => $comments,
                'duration_seconds' => null,
                'published_at' => $m['timestamp'] ?? null,
                'thumbnail_url' => $m['thumbnail_url'] ?? ($m['media_url'] ?? null),
                'url' => $m['permalink'] ?? null,
                'media_type' => strtolower((string) ($m['media_product_type'] ?? $m['media_type'] ?? 'post')),
            ];
        }

        $count = count($recentVideos);
        $avgEng = 0.0;
        if ($count > 0 && $followers > 0) {
            $totalInteractions = collect($recentVideos)->sum(fn ($v) => $v['likes'] + $v['comments']);
            $avgEng = round((($totalInteractions / $count) / $followers) * 100, 2);
        }

        $topItem = collect($recentVideos)->sortByDesc(fn ($v) => $v['likes'] + $v['comments'])->first();
        $freqPerWeek = $this->computeUploadFrequencyPerWeek($recentVideos);

        $competitor->fill([
            'external_id' => (string) ($bd['id'] ?? $competitor->external_id),
            'channel_name' => (string) ($bd['name'] ?: ($bd['username'] ?? $competitor->channel_name)),
            'handle' => '@'.($bd['username'] ?? $username),
            'avatar_url' => $bd['profile_picture_url'] ?? $competitor->avatar_url,
            'followers_count' => $followers,
            'posts_count' => (int) ($bd['media_count'] ?? 0),
            'engagement_rate' => $avgEng,
            'upload_frequency_per_week' => $freqPerWeek,
            'top_video_id' => $topItem['id'] ?? null,
            'top_video_title' => $topItem ? mb_strimwidth($topItem['title'], 0, 250, '…') : null,
            'top_video_views' => (int) ($topItem['likes'] ?? 0),
            'top_video_url' => $topItem['url'] ?? null,
            'top_video_published_at' => ! empty($topItem['published_at']) ? Carbon::parse($topItem['published_at']) : null,
            'recent_videos_cache' => $recentVideos,
        ]);

        return $competitor;
    }

    protected function resolveYouTubeAuth(SocialCompetitor $competitor): array
    {
        $ytAccount = null;
        if ($competitor->account && $competitor->account->platform === 'youtube') {
            $ytAccount = $competitor->account;
        }
        if (! $ytAccount) {
            $ytAccount = SocialAccount::withoutGlobalScopes()
                ->where('workspace_id', $competitor->workspace_id)
                ->where('platform', 'youtube')
                ->where('status', 'connected')
                ->whereNotNull('access_token')
                ->first();
        }

        $token = $ytAccount ? $this->oauthSync->getFreshYouTubeToken($ytAccount) : null;
        $apiKey = config('services.youtube.api_key');

        if (! $token && ! $apiKey) {
            throw new RuntimeException('Connect a YouTube channel in Growth Studio (or configure YOUTUBE_API_KEY) to auto-sync YouTube competitors.');
        }

        return [$token, $apiKey];
    }

    protected function youtubeGet(string $url, array $params, ?string $token, ?string $apiKey)
    {
        if ($token) {
            return Http::withToken($token)->get($url, $params);
        }

        return Http::get($url, array_merge($params, ['key' => $apiKey]));
    }

    protected function parseYouTubeIdentifier(string $input): array
    {
        $raw = trim($input);
        if (preg_match('/youtube\.com\/channel\/(UC[A-Za-z0-9_-]+)/i', $raw, $m)) {
            return ['type' => 'id', 'value' => $m[1]];
        }
        if (preg_match('/^UC[A-Za-z0-9_-]{10,}$/', $raw)) {
            return ['type' => 'id', 'value' => $raw];
        }
        if (preg_match('/youtube\.com\/(@[A-Za-z0-9._-]+)/i', $raw, $m)) {
            return ['type' => 'handle', 'value' => $m[1]];
        }

        return ['type' => 'handle', 'value' => $raw];
    }

    protected function parseInstagramUsername(string $input): string
    {
        $raw = trim($input);
        if (preg_match('/instagram\.com\/([A-Za-z0-9._]+)/i', $raw, $m)) {
            return ltrim($m[1], '@');
        }

        return ltrim(explode('/', $raw)[0], '@');
    }

    protected function computeUploadFrequencyPerWeek(array $videos): float
    {
        $dates = collect($videos)
            ->pluck('published_at')
            ->filter()
            ->map(fn ($d) => Carbon::parse($d))
            ->sort()
            ->values();

        if ($dates->count() < 2) {
            return 0.0;
        }

        $days = max(1, (int) $dates->first()->diffInDays($dates->last()));
        $weeks = max(1.0, $days / 7);

        return round($dates->count() / $weeks, 2);
    }
}
