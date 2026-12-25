<?php

namespace Tests\Feature\Api\V1;

use App\Models\SocialAccount;
use App\Models\VideoRetention;
use App\Services\McpServerService;
use App\Services\VideoRetentionService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class ReelWatchTest extends TestCase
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
            'external_id' => 'ext', 'access_token' => 't', 'status' => 'connected',
            'analytics_cache' => ['recent_items' => array_map(fn ($i) => [
                'id' => "r{$i}", 'title' => "Reel {$i}", 'published_at' => now()->subDays($i + 2)->toIso8601String(), 'views' => 100 * $i, 'url' => 'https://instagram.com/x',
            ], range(1, 6))],
        ])->save();
    }

    private function mcp(string $tool, array $args, array $scopes = ['content:write'], ?int $workspaceId = null): array
    {
        return WorkspaceContext::run($workspaceId ?? $this->user->workspace_id, fn () => json_decode(
            app(McpServerService::class)->callTool($tool, $args, $scopes)[0]['text'], true
        ));
    }

    private function watch(string $id, float $skip, int $avgMs, ?int $duration = 40): void
    {
        (new VideoRetention())->forceFill([
            'workspace_id' => $this->user->workspace_id, 'social_account_id' => $this->account->id, 'platform' => 'instagram', 'video_id' => $id,
            'second' => 0, 'elapsed_ratio' => 0, 'reels_skip_rate' => $skip, 'avg_watch_time_ms' => $avgMs, 'duration_seconds' => $duration,
            'watch_ratio' => $duration ? $avgMs / 1000 / $duration : null, 'fetched_at' => now(),
        ])->save();
    }

    /** A video file whose header sits after $padding bytes of video data. */
    private function mp4(int $padding, int $milliseconds): string
    {
        $mvhd = pack('N', 108).'mvhd'.pack('NNNNN', 0, 0, 0, 1000, $milliseconds).str_repeat("\0", 80);

        return pack('N', 16).'ftypisom'.pack('N', 0).pack('N', 8 + $padding).'mdat'.str_repeat('x', $padding).pack('N', 8 + strlen($mvhd)).'moov'.$mvhd;
    }

    private function fakeInstagram(string $file, array $media = ['media_type' => 'VIDEO', 'media_url' => 'https://cdn.example/v.mp4'], bool $insightsWork = true): void
    {
        Http::fake([
            '*/r1/insights*' => $insightsWork ? Http::response(['data' => [
                ['name' => 'reels_skip_rate', 'values' => [['value' => 20.4]]],
                ['name' => 'ig_reels_avg_watch_time', 'values' => [['value' => 22083]]],
                ['name' => 'ig_reels_video_view_total_time', 'values' => [['value' => 193076159]]],
            ]]) : Http::response(['error' => ['message' => 'down']], 500),
            'https://cdn.example/*' => function ($request) use ($file) {
                preg_match('/bytes=(\d+)-(\d+)/', $request->header('Range')[0], $m);

                return Http::response(substr($file, (int) $m[1], $m[2] - $m[1] + 1), 206);
            },
            '*/r1?*' => Http::response($media),
        ]);
    }

    public function test_reel_length_is_read_from_the_file_and_gives_percent_watched(): void
    {
        $this->fakeInstagram($this->mp4(500_000, 44_166));
        $data = app(VideoRetentionService::class)->getVideoRetention($this->account, 'r1', true);
        $this->assertSame(44, $data['duration_seconds']);
        $this->assertEqualsWithDelta(0.5019, $data['summary']['completion_ratio'], 0.0001);
        $this->assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), 'cdn.example')), 'Only two small pieces are downloaded.');
    }

    public function test_reel_without_a_file_link_still_saves_watch_time(): void
    {
        $this->fakeInstagram('', ['media_type' => 'VIDEO']);
        $data = app(VideoRetentionService::class)->getVideoRetention($this->account, 'r1', true);
        $this->assertNull($data['duration_seconds']);
        $this->assertNull($data['summary']['completion_ratio']);
        $this->assertSame(22083, $data['summary']['ig_reels_avg_watch_time_ms']);
    }

    public function test_hourly_job_fills_missing_lengths_and_keeps_other_numbers(): void
    {
        $this->watch('r1', 20, 22083, null);
        $this->watch('r2', 20, 20000, 40);
        VideoRetention::withoutGlobalScopes()->update(['fetched_at' => now()->subHour()->startOfSecond()]);
        $before = VideoRetention::withoutGlobalScopes()->where('video_id', 'r1')->first();
        $this->fakeInstagram($this->mp4(500_000, 44_166));

        $this->assertSame(1, app(VideoRetentionService::class)->fillMissingReelLengths());
        $after = $before->fresh();
        $this->assertSame(44, $after->duration_seconds);
        $this->assertEqualsWithDelta(0.5019, $after->watch_ratio, 0.0001);
        $this->assertSame(22083, $after->avg_watch_time_ms);
        $this->assertEquals($before->fetched_at, $after->fetched_at, 'The 48-hour and 7-day readings must still run.');
        $this->assertCount(0, Http::recorded(fn ($r) => str_contains($r->url(), '/insights') || str_contains($r->url(), '/r2')));
    }

    public function test_reel_that_cannot_be_measured_is_retried_only_daily(): void
    {
        $this->watch('r1', 20, 20000, null);
        $this->account->forceFill(['analytics_cache' => null])->save();
        $this->fakeInstagram('', ['media_type' => 'VIDEO']);
        foreach ([1, 1, 2] as $run => $requests) {
            if ($run === 2) {
                $this->travel(25)->hours();
            }
            $this->artisan('social:sync-retention')->assertSuccessful();
            $this->assertCount($requests, Http::recorded());
        }
    }

    public function test_broken_video_file_is_ignored(): void
    {
        $this->fakeInstagram(str_repeat("\0", 200));
        $this->assertNull(app(VideoRetentionService::class)->getVideoRetention($this->account, 'r1', true)['duration_seconds']);
    }

    public function test_failed_refresh_keeps_earlier_numbers_and_graph(): void
    {
        $this->watch('r1', 20, 20000);
        $this->mcp('save_reel_retention_curve', ['social_account_id' => $this->account->id, 'video_id' => 'r1', 'points' => $this->points()]);
        $this->fakeInstagram('', insightsWork: false);
        $data = app(VideoRetentionService::class)->getVideoRetention($this->account, 'r1', true);
        $this->assertSame(20000, $data['summary']['ig_reels_avg_watch_time_ms']);
        $this->assertCount(5, $data['points']);
    }

    private function points(): array
    {
        return [['second' => 0, 'percent' => 100], ['second' => 2.5, 'percent' => 70], ['second' => 10, 'percent' => 60], ['second' => 20, 'percent' => 35], ['second' => 40, 'percent' => 30]];
    }

    public function test_report_compares_reels_with_the_channels_usual(): void
    {
        $this->watch('r1', 40, 20000);
        $this->watch('r2', 20, 8000);
        foreach (['r3', 'r4'] as $id) {
            $this->watch($id, 20, 20000);
        }
        $this->watch('stranger', 1, 1); // not a known post of this channel
        $this->assertNull($this->mcp('get_reel_watch_report', ['social_account_id' => $this->account->id], [])['usual']['skip_rate_3s'], 'Four Reels are too few to compare.');

        $this->watch('r5', 10, 20000, null);
        $report = $this->mcp('get_reel_watch_report', ['social_account_id' => $this->account->id], []);
        $this->assertSame(['r1', 'r2', 'r3', 'r4', 'r5'], array_column($report['reels'], 'video_id'));
        $this->assertEquals(20, $report['usual']['skip_rate_3s']);
        $this->assertNull($report['usual']['percent_watched'], 'Only four have a known length.');
        $this->assertSame(['weak_opening', 'usual', 'usual', 'usual', 'holds_better_than_usual'], array_column($report['reels'], 'finding'));

        $this->watch('r6', 20, 20000);
        $findings = array_column($this->mcp('get_reel_watch_report', ['social_account_id' => $this->account->id], [])['reels'], 'finding', 'video_id');
        $this->assertSame('loses_viewers_later', $findings['r2']);

        $this->actingAs($this->user, 'sanctum')->getJson("/api/v1/social/accounts/{$this->account->id}/reel-watch?days=4")->assertOk()->assertJsonCount(1, 'data.reels');
        $this->actingAs($this->tenantUser(['view_social_accounts']), 'sanctum')->getJson("/api/v1/social/accounts/{$this->account->id}/reel-watch")->assertNotFound();
    }

    public function test_graph_from_a_screenshot_is_stored_with_its_biggest_drops(): void
    {
        $this->watch('r1', 20, 20000);
        $args = ['social_account_id' => $this->account->id, 'video_id' => 'r1', 'points' => $this->points()];
        $data = $this->mcp('save_reel_retention_curve', $args);
        $this->assertCount(5, $data['points']);
        $this->assertEquals(0.7, $data['points'][1]['watch_ratio']);
        $this->assertEquals([2.5, 20, 10], array_column($data['biggest_drops'], 'second'));
        $this->assertStringContainsString('approximate', $data['note']);
        $this->assertTrue($this->mcp('get_reel_watch_report', ['social_account_id' => $this->account->id])['reels'][0]['has_retention_graph']);
        $this->assertSame(1, VideoRetention::withoutGlobalScopes()->count());

        // A Reel with no watch data yet needs its length.
        $new = ['video_id' => 'r2'] + $args;
        $this->assertRefused($new, 'duration_seconds');
        $this->assertCount(5, $this->mcp('save_reel_retention_curve', $new + ['duration_seconds' => 40])['points']);
        $this->assertRefused(['video_id' => 'unknown', 'duration_seconds' => 40] + $args, 'not found');
        $this->assertRefused(['points' => array_reverse($this->points())] + $args, 'time order');
        $this->assertRefused(['points' => [...$this->points(), ['second' => 90, 'percent' => 1]]] + $args, 'past the end');
        $this->assertRefused($args, 'content:write', []);
    }

    private function assertRefused(array $args, string $message, array $scopes = ['content:write']): void
    {
        try {
            $this->mcp('save_reel_retention_curve', $args, $scopes);
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail("Expected a refusal about: {$message}");
    }
}
