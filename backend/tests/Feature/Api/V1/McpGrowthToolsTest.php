<?php

namespace Tests\Feature\Api\V1;

use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\SocialIdea;
use App\Models\SocialKeyword;
use App\Models\Workspace;
use App\Services\McpServerService;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class McpGrowthToolsTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->workspace = Workspace::factory()->create();
    }

    private function mcp(string $tool, array $args = [], array $scopes = ['content:write'], ?Workspace $workspace = null): array
    {
        return WorkspaceContext::run(($workspace ?? $this->workspace)->id, fn () => json_decode(
            app(McpServerService::class)->callTool($tool, $args, $scopes)[0]['text'], true
        ));
    }

    private function account(array $values = []): SocialAccount
    {
        $account = (new SocialAccount())->forceFill($values + [
            'workspace_id' => $this->workspace->id, 'platform' => 'youtube', 'account_name' => 'Katha', 'handle' => '@katha', 'status' => 'connected',
        ]);
        $account->save();

        return $account;
    }

    private function planned(SocialAccount $account, array $values): SocialContent
    {
        $post = (new SocialContent())->forceFill($values + [
            'workspace_id' => $this->workspace->id, 'social_account_id' => $account->id, 'platform' => $account->platform,
            'content_type' => 'short', 'title' => 'Post', 'status' => 'scheduled', 'scheduled_at' => now()->addDay(),
        ]);
        $post->save();

        return $post;
    }

    public function test_tools_follow_token_scope_and_every_listed_tool_is_handled(): void
    {
        $mcp = app(McpServerService::class);
        $readonly = array_column($mcp->tools(['readonly']), 'name');
        $all = array_column($mcp->tools(['content:write']), 'name');

        $this->assertContains('get_attention_items', $readonly);
        $this->assertNotContains('save_ideas', $readonly);
        $this->assertContains('save_ideas', $all);
        $this->assertSame($all, array_unique($all));

        $this->expectExceptionMessage("requires the 'content:write' scope");
        $this->mcp('save_ideas', [], ['readonly']);
    }

    public function test_ideas_are_saved_deduplicated_and_converted(): void
    {
        $account = $this->account();
        $ideas = [['title' => 'अर्जुन की कथा', 'rationale' => 'Part 1 was the top Short', 'target_keyword' => 'arjun', 'source' => 'channel analytics'], ['title' => 'Two', 'rationale' => 'x']];

        $this->assertCount(2, $this->mcp('save_ideas', ['social_account_id' => $account->id, 'ideas' => $ideas])['saved']);
        $this->assertSame(['अर्जुन की कथा', 'Two'], $this->mcp('save_ideas', ['social_account_id' => $account->id, 'ideas' => $ideas])['skipped_duplicates']);

        $id = SocialIdea::withoutGlobalScopes()->where('title', 'Two')->value('id');
        $this->assertSame('dismissed', $this->mcp('update_idea', ['idea_id' => $id, 'status' => 'dismissed'])['status']);
        $new = $this->mcp('list_ideas', ['status' => 'new']);
        $this->assertCount(1, $new);
        $this->assertNull($new[0]['predicted_score']);

        $draft = $this->mcp('convert_idea_to_draft', ['idea_id' => $new[0]['id']]);
        $this->assertSame(['draft', 'youtube', 'arjun'], [$draft['status'], $draft['platform'], $draft['target_keyword']]);
        $this->expectExceptionMessage('already converted');
        $this->mcp('convert_idea_to_draft', ['idea_id' => $new[0]['id']]);
    }

    public function test_ideas_can_be_deleted_only_in_their_own_workspace(): void
    {
        $account = $this->account();
        $saved = $this->mcp('save_ideas', ['social_account_id' => $account->id, 'ideas' => [['title' => 'A', 'rationale' => 'x'], ['title' => 'B', 'rationale' => 'x']]])['saved'];
        $ids = array_column($saved, 'id');

        $this->assertSame(['deleted' => [], 'not_found' => $ids], $this->mcp('delete_ideas', ['idea_ids' => $ids], ['content:write'], Workspace::factory()->create()));
        $this->assertSame(['deleted' => [$ids[0]], 'not_found' => [9999]], $this->mcp('delete_ideas', ['idea_ids' => [$ids[0], 9999]]));
        $this->assertSame(['B'], array_column($this->mcp('list_ideas'), 'title'));

        $this->expectExceptionMessage("requires the 'content:write' scope");
        $this->mcp('delete_ideas', ['idea_ids' => $ids], ['readonly']);
    }

    public function test_keyword_metrics_need_a_source_and_updates_keep_other_fields(): void
    {
        $this->mcp('save_keywords', ['keywords' => [['keyword' => 'ramayan', 'platform' => 'youtube', 'search_volume' => 900, 'source' => 'vidIQ']]]);
        $this->mcp('save_keywords', ['keywords' => [['keyword' => 'ramayan', 'platform' => 'youtube', 'notes' => 'Series']]]);

        $rows = $this->mcp('list_keywords');
        $this->assertCount(1, $rows);
        $this->assertSame([900, 'vidIQ', 'Series', null], [$rows[0]['search_volume'], $rows[0]['source'], $rows[0]['notes'], $rows[0]['competition_score']]);

        try {
            $this->mcp('save_keywords', ['keywords' => [['keyword' => 'ok', 'platform' => 'youtube'], ['keyword' => 'guess', 'platform' => 'youtube', 'search_volume' => 5]]]);
            $this->fail('Metrics without a source must be refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no source', $e->getMessage());
        }
        $this->assertSame(1, SocialKeyword::withoutGlobalScopes()->count());

        $this->mcp('delete_keyword', ['keyword_id' => $rows[0]['id']]);
        $this->assertSame([], $this->mcp('list_keywords'));
    }

    public function test_attention_items_cover_each_problem_and_nothing_healthy(): void
    {
        $this->assertTrue($this->mcp('get_attention_items')['all_clear']);

        $account = $this->account(['status' => 'needs_reauth', 'connection_error' => 'invalid_grant']);
        $expected = [
            $this->planned($account, ['publish_state' => 'needs_review', 'publish_error' => 'x'])->id => 'may_already_be_live',
            $this->planned($account, ['publish_state' => 'retrying', 'publish_last_error' => 'x'])->id => 'retrying',
            $this->planned($account, ['publish_state' => 'failed', 'publish_error' => 'x'])->id => 'publish_failed',
            $this->planned($account, ['status' => 'published', 'published_at' => now(), 'first_comment_error' => 'x'])->id => 'first_comment_failed',
            $this->planned($account, ['scheduled_at' => now()->subHour()])->id => 'overdue',
            $this->planned($account, ['pre_publish_issues' => ['No file.']])->id => 'will_fail_when_due',
        ];
        $this->planned($account, ['pre_publish_issues' => []]);
        $this->planned($account, ['status' => 'draft', 'scheduled_at' => null]);

        $result = $this->mcp('get_attention_items', [], ['readonly']);
        $this->assertEquals($expected, array_column($result['posts'], 'problem', 'content_id'));
        $this->assertSame('disconnected', $result['channels'][0]['problem']);
        $this->assertSame('invalid_grant', $result['channels'][0]['detail']);
    }

    public function test_unconfirmed_post_can_be_resolved_and_other_workspaces_are_isolated(): void
    {
        $account = $this->account();
        $post = $this->planned($account, ['publish_state' => 'needs_review', 'publish_error' => 'x']);
        $other = Workspace::factory()->create();

        $this->assertTrue($this->mcp('get_attention_items', [], ['readonly'], $other)['all_clear']);
        foreach ([['resolve_publish_review', ['content_id' => $post->id, 'is_live' => false]], ['save_ideas', ['social_account_id' => $account->id, 'ideas' => [['title' => 't', 'rationale' => 'r']]]]] as [$tool, $args]) {
            try {
                $this->mcp($tool, $args, ['content:write'], $other);
                $this->fail("{$tool} crossed workspaces.");
            } catch (ModelNotFoundException) {
            }
        }

        $this->assertSame('published', $this->mcp('resolve_publish_review', ['content_id' => $post->id, 'is_live' => true])['status']);
    }

    // ---- writing brief ---------------------------------------------------------------------

    public function test_writing_brief_gives_the_post_and_the_channels_own_evidence(): void
    {
        $items = array_map(fn ($i) => ['id' => "p{$i}", 'title' => "Katha {$i}", 'type' => 'short', 'views' => $i * 100, 'published_at' => now()->toIso8601String()], range(1, 9));
        $account = $this->account(['analytics_cache' => ['recent_items' => [...$items, ['id' => 'x', 'title' => 'Unknown views', 'views' => null]]]]);
        $other = $this->account(['platform' => 'instagram', 'growth_strategy' => ['title_or_hook_rule' => 'Hindi hook']]);
        $draft = $this->planned($account, ['status' => 'draft', 'title' => 'Karna ka daan', 'script' => 'Karna ne kavach diya', 'drive_file_name' => 'karna.mp4']);
        $reel = $this->planned($other, ['status' => 'draft', 'content_type' => 'reel', 'title' => 'Reel']);
        $live = $this->planned($account, ['status' => 'published', 'title' => 'Live', 'description' => 'Purani katha', 'youtube_video_id' => 'yt1']);
        foreach ([[$account->id, 'youtube', 'karna story'], [null, 'both', 'mahabharat'], [null, 'instagram', 'reels only'], [$other->id, 'youtube', 'other channel']] as [$id, $platform, $word]) {
            (new SocialKeyword())->forceFill(['workspace_id' => $this->workspace->id, 'social_account_id' => $id, 'platform' => $platform, 'keyword' => $word])->save();
        }

        $brief = $this->mcp('get_writing_brief', ['content_ids' => [$draft->id, $reel->id, $live->id]], []);
        $this->assertSame([$live->id], array_column($brief['skipped'], 'content_id'));
        $channels = array_column($brief['channels'], null, 'social_account_id');
        $yt = $channels[$account->id];
        $this->assertSame(['Karna ne kavach diya', 'karna.mp4'], [$yt['posts_to_write'][0]['script'], $yt['posts_to_write'][0]['file_name']]);
        $this->assertSame(['Katha 9', 'Katha 8', 'Katha 7', 'Katha 6', 'Katha 5'], array_column($yt['most_viewed_recent_posts'], 'title'));
        $this->assertSame(['Katha 1', 'Katha 2', 'Katha 3'], array_column($yt['least_viewed_recent_posts'], 'title'));
        $this->assertSame('Purani katha', $yt['past_captions'][0]['description']);
        $this->assertContains('Karna ka daan', $yt['titles_already_used']);
        $this->assertEqualsCanonicalizing(['karna story', 'mahabharat'], array_column($yt['keywords'], 'keyword'));
        $this->assertTrue($yt['strategy_is_only_a_default']);
        $this->assertFalse($channels[$other->id]['strategy_is_only_a_default']);
        $this->assertSame('Hindi hook', $channels[$other->id]['strategy']['title_or_hook_rule']);
        $this->assertStringContainsString('2200', $channels[$other->id]['how_it_is_published']);

        // For a post that is not in the planner yet.
        $new = $this->mcp('get_writing_brief', ['social_account_id' => $other->id], []);
        $this->assertSame([], $new['channels'][0]['most_viewed_recent_posts']);
        $this->assertArrayNotHasKey('posts_to_write', $new['channels'][0]);
    }

    public function test_writing_brief_stays_in_the_workspace_and_needs_one_input(): void
    {
        $post = $this->planned($this->account(), ['status' => 'draft']);
        foreach ([[[], null], [['content_ids' => [$post->id], 'social_account_id' => 1], null], [['content_ids' => [$post->id]], Workspace::factory()->create()]] as [$args, $workspace]) {
            try {
                $this->mcp('get_writing_brief', $args, [], $workspace);
                $this->fail('Expected a refusal.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
