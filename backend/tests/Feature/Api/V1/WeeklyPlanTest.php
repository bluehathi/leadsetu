<?php

namespace Tests\Feature\Api\V1;

use App\Models\SocialAccount;
use App\Models\SocialAccountSnapshot;
use App\Models\SocialContent;
use App\Models\SocialIdea;
use App\Models\SocialPlanProposal;
use App\Models\SocialPostSnapshot;
use App\Models\Workspace;
use App\Services\McpServerService;
use App\Services\SocialOAuthSyncService;
use App\Services\SocialPerformanceService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class WeeklyPlanTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private SocialAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-12-28 10:00', 'Asia/Kolkata')->utc());
        $this->workspace = Workspace::factory()->create();
        $this->account = $this->account('Katha', ['growth_strategy' => ['best_times' => ['07:00', '19:00']]]);
    }

    private function account(string $name, array $values = []): SocialAccount
    {
        $account = (new SocialAccount())->forceFill($values + [
            'workspace_id' => $this->workspace->id, 'platform' => 'youtube', 'account_name' => $name, 'handle' => "@{$name}",
            'status' => 'connected', 'followers_count' => 100, 'views_count' => 1000,
        ]);
        $account->save();

        return $account;
    }

    private function mcp(string $tool, array $args = [], array $scopes = ['content:write'], ?Workspace $workspace = null): array
    {
        return WorkspaceContext::run(($workspace ?? $this->workspace)->id, fn () => json_decode(
            app(McpServerService::class)->callTool($tool, $args, $scopes)[0]['text'], true
        ));
    }

    private function record(array $items, ?SocialAccount $account = null): void
    {
        app(SocialPerformanceService::class)->record(($account ?? $this->account)->refresh(), $items);
    }

    private function video(string $id, float $ageHours, ?int $views, array $extra = []): array
    {
        return $extra + ['id' => $id, 'title' => "Video {$id}", 'type' => 'short', 'views' => $views, 'likes' => 1, 'comments' => 0,
            'published_at' => now()->subMinutes((int) round($ageHours * 60))->toIso8601String(), 'url' => 'https://youtu.be/'.$id];
    }

    private function draft(array $values = []): SocialContent
    {
        $content = (new SocialContent())->forceFill($values + [
            'workspace_id' => $this->workspace->id, 'social_account_id' => $this->account->id, 'platform' => 'youtube',
            'content_type' => 'short', 'title' => 'Ready draft', 'status' => 'draft', 'drive_file_id' => 'file1',
        ]);
        $content->save();

        return $content;
    }

    public function test_sync_records_history(): void
    {
        $this->account->forceFill(['external_id' => 'UC1', 'access_token' => 'tok', 'token_expires_at' => now()->addHour()])->save();
        Http::fake([
            '*youtube/v3/channels*' => Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'Katha'], 'statistics' => ['subscriberCount' => 150, 'viewCount' => 5000, 'videoCount' => 3], 'contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU1']]]]]),
            '*youtube/v3/playlistItems*' => Http::response(['items' => [['contentDetails' => ['videoId' => 'v1']]]]),
            '*youtube/v3/videos*' => Http::response(['items' => [['id' => 'v1', 'snippet' => ['title' => 'One', 'publishedAt' => now()->subHours(25)->toIso8601String()], 'statistics' => ['viewCount' => 700], 'contentDetails' => ['duration' => 'PT30S']]]]),
            '*' => Http::response([], 403),
        ]);

        WorkspaceContext::run($this->workspace->id, fn () => app(SocialOAuthSyncService::class)->getChannelAnalytics($this->account, true));

        $this->assertSame(150, SocialAccountSnapshot::withoutGlobalScopes()->sole()->followers_count);
        $post = SocialPostSnapshot::withoutGlobalScopes()->sole();
        $this->assertSame([24, 700, $this->workspace->id], [$post->milestone_hours, $post->views, $post->workspace_id]);
    }

    public function test_growth_keeps_one_row_per_local_day_and_reports_change(): void
    {
        $this->assertNull($this->mcp('get_channel_growth')[0]['followers_change']);
        $this->record([]);
        $this->account->forceFill(['followers_count' => 105])->save();
        $this->record([]);
        $this->assertSame(1, SocialAccountSnapshot::withoutGlobalScopes()->count());

        // 00:30 in India is still the previous day in UTC.
        $this->travelTo(Carbon::parse('2026-12-29 00:30', 'Asia/Kolkata')->utc());
        $this->account->forceFill(['followers_count' => 98])->save();
        $this->record([]);

        $growth = $this->mcp('get_channel_growth', [], ['readonly'])[0];
        $this->assertSame(['2026-12-28', '2026-12-29'], array_column($growth['daily'], 'date'));
        $this->assertSame([-7, 0, '2026-12-28'], [$growth['followers_change'], $growth['lifetime_views_change'], $growth['tracking_since']]);
    }

    public function test_only_on_time_first_readings_are_kept(): void
    {
        $this->record([$this->video('early', 23.9, 1), $this->video('ok', 24.5, 100), $this->video('late', 27.5, 900), $this->video('week', 170, 50)]);
        $this->record([$this->video('ok', 25, 150)]);
        $meta = $this->account('Page', ['platform' => 'facebook']);
        $this->record([$this->video('fb', 24.2, 0)], $meta);

        $rows = SocialPostSnapshot::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([['ok', 24, 100], ['week', 168, 50], ['fb', 24, null]], $rows->map(fn ($r) => [$r->external_id, $r->milestone_hours, $r->views])->all());
        $this->assertNull(SocialAccountSnapshot::withoutGlobalScopes()->where('social_account_id', $meta->id)->sole()->lifetime_views);
    }

    public function test_posts_are_compared_with_the_channel_median(): void
    {
        $this->record([$this->video('a', 48.1, 100), $this->video('b', 48.2, 100), $this->video('c', 48.3, 100), $this->video('d', 48.4, 100)]);
        $this->assertNull($this->mcp('get_post_performance')['posts'][0]['vs_usual_48h'], 'Four posts are too few to compare.');

        $this->record([$this->video('hit', 48.5, 300)]);
        $content = $this->draft(['youtube_video_id' => 'hit', 'status' => 'published']);
        $result = $this->mcp('get_post_performance', ['limit' => 2], ['readonly']);

        $this->assertSame(5, $result['posts_measured']);
        $this->assertCount(2, $result['posts']);
        $this->assertSame(['hit', $content->id], [$result['posts'][0]['external_id'], $result['posts'][0]['content_id']]);
        $this->assertEquals(3, $result['posts'][0]['vs_usual_48h']);
        $this->assertNull($result['posts'][0]['views_7d']);
    }

    public function test_brief_lists_open_slots_and_skips_channels_without_a_strategy(): void
    {
        $this->account('Extra');
        $this->draft(['title' => 'Planned', 'status' => 'scheduled', 'scheduled_at' => Carbon::parse('2026-12-28 19:20', 'Asia/Kolkata')->utc()]);
        $ready = $this->draft();

        $brief = $this->mcp('get_weekly_plan_brief', ['days' => 2], ['readonly']);

        $this->assertSame(['Katha'], array_column($brief['channels'], 'channel'));
        $this->assertSame(['Extra'], array_column($brief['channels_left_out'], 'channel'));
        // 07:00 today has passed and 19:00 today is taken.
        $this->assertSame(['2026-12-29 07:00', '2026-12-29 19:00'], $brief['channels'][0]['open_slots']);
        $this->assertSame([['content_id' => $ready->id, 'title' => 'Ready draft', 'has_media' => true]], $brief['channels'][0]['drafts']);

        $this->expectExceptionMessage('in the past');
        $this->mcp('get_weekly_plan_brief', ['start_date' => '2026-12-01']);
    }

    public function test_nothing_is_scheduled_until_approved(): void
    {
        $draft = $this->draft();
        $idea = SocialIdea::forceCreate(['workspace_id' => $this->workspace->id, 'social_account_id' => $this->account->id, 'platform' => 'youtube', 'title' => 'Idea', 'status' => 'new']);
        $items = [
            ['content_id' => $draft->id, 'scheduled_at' => '2026-12-29 07:00', 'reason' => 'Best hour'],
            ['idea_id' => $idea->id, 'scheduled_at' => '2026-12-29 19:00', 'reason' => 'Follow-up', 'content_type' => 'short'],
            ['title' => 'Clash', 'social_account_id' => $this->account->id, 'scheduled_at' => '2026-12-29 19:30', 'reason' => 'x'],
            ['title' => 'Past', 'social_account_id' => $this->account->id, 'scheduled_at' => '2026-12-28 09:00', 'reason' => 'x'],
            ['title' => 'Both', 'idea_id' => $idea->id, 'scheduled_at' => '2026-12-30 09:00', 'reason' => 'x'],
            ['content_id' => $draft->id, 'scheduled_at' => '2026-12-31 09:00', 'reason' => 'again'],
        ];
        $result = $this->mcp('propose_weekly_plan', ['items' => $items]);

        $this->assertCount(2, $result['proposed']);
        $this->assertSame(['Clash', 'Past', 'Both', "content #{$draft->id}"], array_column($result['skipped'], 'item'));
        $this->assertSame(['draft', null], [$draft->refresh()->status, $draft->scheduled_at]);
        $this->assertSame(1, SocialContent::withoutGlobalScopes()->count());

        $ids = array_column($this->mcp('list_weekly_plan', [], ['readonly']), 'proposal_id');
        $approved = $this->mcp('approve_weekly_plan', ['proposal_ids' => $ids])['results'];

        $this->assertSame(['scheduled', 'draft_needs_media'], array_column($approved, 'result'));
        $draft->refresh();
        $this->assertSame(['scheduled', '2026-12-29 01:30'], [$draft->status, $draft->scheduled_at->utc()->format('Y-m-d H:i')]);
        $new = SocialContent::withoutGlobalScopes()->findOrFail($approved[1]['content_id']);
        $this->assertSame(['draft', 'short', '2026-12-29 13:30'], [$new->status, $new->content_type, $new->scheduled_at->utc()->format('Y-m-d H:i')]);
        $this->assertSame('converted', $idea->refresh()->status);

        // A second approval does nothing.
        $this->assertSame('not_approved', $this->mcp('approve_weekly_plan', ['proposal_ids' => [$ids[0]]])['results'][0]['result']);
        $this->assertSame(2, SocialContent::withoutGlobalScopes()->count());

        // The dated draft without a video is flagged.
        $this->assertSame(['draft_due_soon'], array_column($this->mcp('get_attention_items')['posts'], 'problem'));
    }

    public function test_failed_approval_leaves_the_proposal_pending(): void
    {
        $draft = $this->draft();
        $id = $this->mcp('propose_weekly_plan', ['items' => [['content_id' => $draft->id, 'scheduled_at' => '2026-12-29 07:00', 'reason' => 'x']]])['proposed'][0]['proposal_id'];

        $this->travelTo(Carbon::parse('2026-12-30 10:00', 'Asia/Kolkata')->utc());
        $this->assertTrue($this->mcp('list_weekly_plan')[0]['expired']);
        $result = $this->mcp('approve_weekly_plan', ['proposal_ids' => [$id]])['results'][0];

        $this->assertStringContainsString('has passed', $result['reason']);
        $this->assertSame('pending', SocialPlanProposal::withoutGlobalScopes()->find($id)->status);
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertSame([$id], $this->mcp('reject_weekly_plan', ['proposal_ids' => [$id]])['rejected']);
    }

    public function test_plans_are_workspace_and_scope_bound(): void
    {
        $id = $this->mcp('propose_weekly_plan', ['items' => [['content_id' => $this->draft()->id, 'scheduled_at' => '2026-12-29 07:00', 'reason' => 'x']]])['proposed'][0]['proposal_id'];
        $other = Workspace::factory()->create();

        $this->assertSame([], $this->mcp('list_weekly_plan', [], ['readonly'], $other));
        $this->assertSame('not_approved', $this->mcp('approve_weekly_plan', ['proposal_ids' => [$id]], ['content:write'], $other)['results'][0]['result']);
        try {
            $this->mcp('get_channel_growth', ['social_account_id' => $this->account->id], ['readonly'], $other);
            $this->fail('Growth crossed workspaces.');
        } catch (InvalidArgumentException) {
        }

        $this->expectExceptionMessage("requires the 'content:write' scope");
        $this->mcp('approve_weekly_plan', ['proposal_ids' => [$id]], ['readonly']);
    }
}
