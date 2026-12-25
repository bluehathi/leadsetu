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
}
