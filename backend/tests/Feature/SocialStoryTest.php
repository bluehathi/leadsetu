<?php

namespace Tests\Feature;

use App\Models\GoogleDriveFile;
use App\Models\SocialAccount;
use App\Models\SocialBrand;
use App\Models\SocialContent;
use App\Models\SocialPlanProposal;
use App\Models\SocialStory;
use App\Models\User;
use App\Models\Workspace;
use App\Services\McpServerService;
use App\Services\ProductionStageService;
use App\Services\SocialStoryService;
use App\Services\WeeklyPlanService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SocialStoryTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $wsA;
    protected Workspace $wsB;
    protected User $userA;
    protected User $userB;
    protected SocialBrand $brandA;
    protected SocialBrand $brandB;
    protected SocialAccount $igA;
    protected SocialAccount $ytA;
    protected SocialAccount $fbA;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'view_social_accounts', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'manage_social_content', 'guard_name' => 'web']);

        $this->wsA = Workspace::create(['name' => 'Workspace A', 'timezone' => 'Asia/Kolkata']);
        $this->wsB = Workspace::create(['name' => 'Workspace B', 'timezone' => 'Asia/Kolkata']);

        $this->userA = User::factory()->create(['workspace_id' => $this->wsA->id, 'email_verified_at' => now()]);
        $this->userB = User::factory()->create(['workspace_id' => $this->wsB->id, 'email_verified_at' => now()]);
        $this->userA->givePermissionTo(['view_social_accounts', 'manage_social_content']);
        $this->userB->givePermissionTo(['view_social_accounts', 'manage_social_content']);

        WorkspaceContext::run($this->wsA->id, function () {
            $this->brandA = SocialBrand::create(['name' => 'Brand A']);
            $this->igA = SocialAccount::create(['social_brand_id' => $this->brandA->id, 'platform' => 'instagram', 'account_name' => 'IG A', 'handle' => '@iga', 'status' => 'connected']);
            $this->ytA = SocialAccount::create(['social_brand_id' => $this->brandA->id, 'platform' => 'youtube', 'account_name' => 'YT A', 'handle' => '@yta', 'status' => 'connected']);
            $this->fbA = SocialAccount::create(['social_brand_id' => $this->brandA->id, 'platform' => 'facebook', 'account_name' => 'FB A', 'handle' => '@fba', 'status' => 'connected']);
        });

        WorkspaceContext::run($this->wsB->id, function () {
            $this->brandB = SocialBrand::create(['name' => 'Brand B']);
        });
    }

    protected function addDriveFile(string $folderId, string $fileId, string $name, string $mime, bool $isVideo = false, bool $isImage = false): GoogleDriveFile
    {
        return GoogleDriveFile::create([
            'drive_file_id' => $fileId,
            'parent_folder_id' => $folderId,
            'name' => $name,
            'mime_type' => $mime,
            'is_folder' => false,
            'is_video' => $isVideo,
            'is_image' => $isImage,
            'synced_at' => now(),
        ]);
    }

    public function test_non_ready_story_post_cannot_be_scheduled_via_api_mcp_or_weekly_plan(): void
    {
        $story = SocialStory::create([
            'social_brand_id' => $this->brandA->id,
            'title' => 'Test Story',
            'production_stage' => 'video',
        ]);

        $post = SocialContent::create([
            'social_account_id' => $this->igA->id,
            'story_id' => $story->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'title' => 'IG Draft',
            'drive_file_id' => 'vid-1',
            'status' => 'draft',
            'production_stage' => 'ready', // even if post column says ready, story controls it
        ]);

        // API
        $this->actingAs($this->userA)
            ->putJson("/api/v1/social/contents/{$post->id}", [
                'status' => 'scheduled',
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertStatus(422);

        // MCP
        $mcp = app(McpServerService::class);
        $this->expectException(InvalidArgumentException::class);
        try {
            $mcp->callTool('update_content_plan', [
                'content_id' => $post->id,
                'status' => 'scheduled',
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ], ['readonly', 'content:write']);
        } finally {
            // Weekly Plan
            $proposal = SocialPlanProposal::create([
                'social_account_id' => $this->igA->id,
                'social_content_id' => $post->id,
                'title' => 'IG Draft',
                'scheduled_at' => now()->addDays(2),
                'status' => 'pending',
            ]);
            $res = app(WeeklyPlanService::class)->approve([$proposal->id]);
            $this->assertSame('not_approved', $res[0]['result']);
            $this->assertSame('draft', $post->fresh()->status);
        }
    }

    public function test_standalone_posts_without_story_behave_as_before(): void
    {
        $post = SocialContent::create([
            'social_account_id' => $this->igA->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'title' => 'Standalone Post',
            'drive_file_id' => 'vid-1',
            'status' => 'draft',
            'production_stage' => 'ready',
        ]);

        $this->actingAs($this->userA)
            ->putJson("/api/v1/social/contents/{$post->id}", [
                'status' => 'scheduled',
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'scheduled');
    }

    public function test_suggested_stage_for_file_combinations_and_ignored_files(): void
    {
        $service = app(ProductionStageService::class);

        // Empty => script
        $this->assertSame('script', $service->inspectFolder('f-empty', null)['suggested_stage']);

        // Only ignored script files (publish pack & hooks) => script even when approved
        $this->addDriveFile('f-ignored', 'i1', 'story_publish_pack.md', 'text/markdown');
        $this->addDriveFile('f-ignored', 'i2', 'story_hooks.txt', 'text/plain');
        $this->assertSame('script', $service->inspectFolder('f-ignored', now())['suggested_stage']);

        // Real script but NOT approved => script
        $this->addDriveFile('f-script', 's1', 'story_script.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->assertSame('script', $service->inspectFolder('f-script', null)['suggested_stage']);
        // Approved => voiceover
        $this->assertSame('voiceover', $service->inspectFolder('f-script', now())['suggested_stage']);

        // Only ignored audio (sfx_only / final_audio) => still voiceover (not video)
        $this->addDriveFile('f-sfx', 's2', 'story.txt', 'text/plain');
        $this->addDriveFile('f-sfx', 'a1', 'sfx_only.mp3', 'audio/mpeg');
        $this->addDriveFile('f-sfx', 'a2', 'final_audio.wav', 'audio/wav');
        $this->assertSame('voiceover', $service->inspectFolder('f-sfx', now())['suggested_stage']);

        // Real voiceover audio (no video) => video (even without script_approved_at)
        $this->addDriveFile('f-audio', 'a3', 'narration.m4a', 'audio/mp4');
        $this->assertSame('video', $service->inspectFolder('f-audio', null)['suggested_stage']);

        // Video (no thumbnail) => thumbnail
        $this->addDriveFile('f-video', 'v1', 'final.mp4', 'video/mp4', isVideo: true);
        $this->assertSame('thumbnail', $service->inspectFolder('f-video', null)['suggested_stage']);

        // Video + thumbnail => ready
        $this->addDriveFile('f-ready', 'v2', 'final.mp4', 'video/mp4', isVideo: true);
        $this->addDriveFile('f-ready', 't1', 'thumb.png', 'image/png', isImage: true);
        $this->assertSame('ready', $service->inspectFolder('f-ready', null)['suggested_stage']);
    }

    public function test_deleting_story_keeps_posts(): void
    {
        $story = SocialStory::create([
            'social_brand_id' => $this->brandA->id,
            'title' => 'Keep Posts Story',
            'production_stage' => 'script',
        ]);
        $post = SocialContent::create([
            'social_account_id' => $this->igA->id,
            'story_id' => $story->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'title' => 'Child Post',
            'status' => 'draft',
        ]);

        $this->actingAs($this->userA)
            ->deleteJson("/api/v1/social/stories/{$story->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('social_stories', ['id' => $story->id]);
        $this->assertDatabaseHas('social_contents', ['id' => $post->id, 'story_id' => null]);
    }

    public function test_create_story_posts_is_atomic_when_one_post_is_invalid(): void
    {
        $story = SocialStory::create([
            'social_brand_id' => $this->brandA->id,
            'title' => 'Atomic Story',
            'production_stage' => 'script',
        ]);

        $service = app(SocialStoryService::class);
        $caught = false;
        try {
            $service->createPosts($story, [
                ['social_account_id' => $this->igA->id, 'title' => 'Valid IG'],
                ['social_account_id' => 999999, 'title' => 'Invalid Account'],
            ]);
        } catch (InvalidArgumentException) {
            $caught = true;
        }

        $this->assertTrue($caught);
        $this->assertSame(0, SocialContent::where('story_id', $story->id)->count());
    }

    public function test_workspace_scoping_blocks_cross_workspace_access(): void
    {
        $storyB = WorkspaceContext::run($this->wsB->id, fn () => SocialStory::create([
            'social_brand_id' => $this->brandB->id,
            'title' => 'Private WS B Story',
            'production_stage' => 'script',
        ]));

        $this->actingAs($this->userA)
            ->getJson("/api/v1/social/stories/{$storyB->id}")
            ->assertNotFound();

        $this->actingAs($this->userA)
            ->putJson("/api/v1/social/stories/{$storyB->id}", ['title' => 'Hacked'])
            ->assertNotFound();
    }

    public function test_group_stories_command_dry_run_and_idempotent_apply(): void
    {
        $p1 = SocialContent::create([
            'social_account_id' => $this->igA->id,
            'platform' => 'instagram',
            'content_type' => 'reel',
            'title' => 'Story Post IG',
            'drive_folder_id' => 'grp-folder-1',
            'drive_folder_name' => 'My Grouped Folder',
            'status' => 'published',
        ]);
        $p2 = SocialContent::create([
            'social_account_id' => $this->ytA->id,
            'platform' => 'youtube',
            'content_type' => 'short',
            'title' => 'Story Post YT',
            'drive_folder_id' => 'grp-folder-1',
            'drive_folder_name' => 'My Grouped Folder',
            'status' => 'draft',
        ]);
        $noFolder = SocialContent::create([
            'social_account_id' => $this->fbA->id,
            'platform' => 'facebook',
            'content_type' => 'post',
            'title' => 'No Folder Post',
            'status' => 'draft',
        ]);

        // Dry run creates nothing
        $this->artisan('social:group-stories', ['--workspace' => $this->wsA->id])->assertExitCode(0);
        $this->assertSame(0, SocialStory::count());
        $this->assertNull($p1->fresh()->story_id);

        // Apply creates 1 story (stage=ready because IG post is published)
        $this->artisan('social:group-stories', ['--apply' => true, '--workspace' => $this->wsA->id])->assertExitCode(0);
        $this->assertSame(1, SocialStory::count());
        $story = SocialStory::first();
        $this->assertSame('ready', $story->production_stage);
        $this->assertSame($story->id, $p1->fresh()->story_id);
        $this->assertSame($story->id, $p2->fresh()->story_id);
        $this->assertNull($noFolder->fresh()->story_id);

        // Running apply twice creates no duplicates
        $this->artisan('social:group-stories', ['--apply' => true, '--workspace' => $this->wsA->id])->assertExitCode(0);
        $this->assertSame(1, SocialStory::count());
    }
}
