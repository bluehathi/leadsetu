<?php

namespace Tests\Feature\Api\V1;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Services\McpServerService;
use App\Services\SocialOAuthSyncService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class InstagramRepostsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private $user;

    private SocialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = $this->tenantUser(['view_social_accounts']);
        $this->account = new SocialAccount();
        $this->account->forceFill([
            'workspace_id' => $this->user->workspace_id, 'platform' => 'instagram', 'account_name' => 'K', 'handle' => '@k',
            'external_id' => 'ext', 'access_token' => 't', 'status' => 'connected', 'followers_count' => 100,
        ])->save();
    }

    private function fakeInstagram(mixed $counts): void
    {
        $post = fn ($id) => ['id' => $id, 'caption' => "Post {$id}", 'media_type' => 'VIDEO', 'media_product_type' => 'REELS', 'timestamp' => now()->subHours(25)->toIso8601String(), 'like_count' => 5, 'comments_count' => 1];
        Http::fake([
            '*ids=*' => $counts,
            '*/ext/media*' => Http::response(['data' => [$post('101'), $post('102')]]),
            '*/ext?*' => Http::response(['followers_count' => 100, 'media_count' => 2]),
            '*/101/insights*' => Http::response(['data' => []]),
            '*/101/comments*' => Http::response(['data' => []]),
            '*/101?*' => Http::response($post('101')),
        ]);
    }

    private function content(string $mediaId, array $values = []): SocialContent
    {
        $content = new SocialContent();
        $content->forceFill($values + [
            'workspace_id' => $this->user->workspace_id, 'social_account_id' => $this->account->id, 'platform' => 'instagram', 'content_type' => 'reel',
            'title' => "Planned {$mediaId}", 'status' => 'published', 'instagram_media_id' => $mediaId,
        ])->save();

        return $content;
    }

    private function sync(): array
    {
        return WorkspaceContext::run($this->user->workspace_id, fn () => app(SocialOAuthSyncService::class)->getChannelAnalytics($this->account->fresh(), true));
    }

    public function test_reposts_are_fetched_once_and_reach_the_planner_history_and_claude(): void
    {
        $known = $this->content('101');
        $hidden = $this->content('102', ['reposts_count' => 4]);
        $this->fakeInstagram(Http::response(['101' => ['id' => '101', 'reposts_count' => 7, 'saved_count' => 0, 'shares_count' => 12], '102' => ['id' => '102']]));

        $items = array_column($this->sync()['recent_items'], null, 'id');
        $this->assertSame([7, 0, 12], [$items['101']['reposts'], $items['101']['saves'], $items['101']['shares']]);
        $this->assertNull($items['102']['reposts'], 'A hidden count is unknown, not zero.');
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'ids=')));

        $this->assertSame([7, 0, 12], array_values($known->fresh()->only(['reposts_count', 'saves_count', 'shares_count'])));
        $this->assertSame(4, $hidden->fresh()->reposts_count, 'An unknown count keeps the last known one.');

        $report = WorkspaceContext::run($this->user->workspace_id, fn () => json_decode(
            app(McpServerService::class)->callTool('get_post_performance', ['sort' => 'reposts'], [])[0]['text'], true
        ));
        $this->assertSame(['101', 7, 0, 12], array_values(array_intersect_key($report['posts'][0], array_flip(['external_id', 'reposts', 'saves', 'shares']))));
        $this->assertNull($report['posts'][1]['reposts']);
    }

    public function test_a_failed_repost_request_does_not_stop_the_sync(): void
    {
        foreach ([Http::response(['error' => ['message' => 'Unsupported']], 400), fn () => throw new ConnectionException('timeout')] as $failure) {
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::preventStrayRequests();
            $this->fakeInstagram($failure);
            $result = $this->sync();
            $this->assertCount(2, $result['recent_items']);
            $this->assertNull($result['recent_items'][0]['reposts']);
            $this->assertSame(5, $result['recent_items'][0]['likes']);
        }
    }

    public function test_post_page_and_planner_import_include_reposts(): void
    {
        $this->fakeInstagram(Http::response(['101' => ['id' => '101', 'reposts_count' => 7], '102' => ['id' => '102', 'reposts_count' => 0]]));
        $service = app(SocialOAuthSyncService::class);
        WorkspaceContext::run($this->user->workspace_id, function () use ($service) {
            $this->assertSame(7, $service->getInstagramMediaAnalytics($this->account, '101', true)['metrics']['reposts']);
            $service->syncInstagramMediaToPlanner($this->account);
        });
        $this->assertEquals(['101' => 7, '102' => 0], SocialContent::withoutGlobalScopes()->pluck('reposts_count', 'instagram_media_id')->all());
    }
}
