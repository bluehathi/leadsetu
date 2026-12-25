<?php

namespace Tests\Feature\Api\V1;

use App\Exceptions\PublishException;
use App\Jobs\PublishSocialContent;
use App\Models\GoogleDriveConnection;
use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Services\SocialPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

class SocialPublishTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private $user;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $this->user = $this->tenantUser(['view_social_accounts', 'manage_social_content']);
    }

    private function item(string $platform = 'facebook', array $content = [], array $account = []): SocialContent
    {
        $acc = new SocialAccount();
        $acc->forceFill($account + [
            'workspace_id' => $this->user->workspace_id, 'platform' => $platform, 'account_name' => 'Page', 'handle' => '@page',
            'external_id' => 'ext1', 'access_token' => 'secret-token', 'refresh_token' => 'refresh', 'token_expires_at' => now()->addDay(),
            'status' => 'connected',
        ])->save();

        if ($platform !== 'facebook' && ! GoogleDriveConnection::withoutGlobalScopes()->exists()) {
            (new GoogleDriveConnection())->forceFill([
                'workspace_id' => $this->user->workspace_id, 'access_token' => 'drive', 'token_expires_at' => now()->addDay(),
                'default_folder_id' => 'folder', 'default_folder_name' => 'Folder', 'lock_to_default_folder' => true,
            ])->save();
        }

        $item = new SocialContent();
        $item->forceFill($content + [
            'workspace_id' => $this->user->workspace_id, 'social_account_id' => $acc->id, 'platform' => $platform,
            'content_type' => $platform === 'facebook' ? 'post' : 'reel', 'title' => 'Hello', 'status' => 'scheduled',
            'scheduled_at' => now()->subMinute(), 'drive_file_id' => $platform === 'facebook' ? null : 'file1', 'drive_mime_type' => 'video/mp4',
        ])->save();

        return $item;
    }

    private function service(): SocialPublishService
    {
        return app(SocialPublishService::class);
    }

    /** Queue due work and run it, as the scheduler and a worker would. */
    private function tick(SocialContent $item): SocialContent
    {
        $this->service()->dispatchDue();
        $this->service()->run($item->id);

        return $item->fresh();
    }

    private function sent(string $urlPart, string $method = 'POST'): int
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), $urlPart) && $r->method() === $method)->count();
    }

    public function test_due_post_is_queued_once_and_published_once(): void
    {
        $item = $this->item();
        Http::fake(['*/ext1/feed' => Http::response(['id' => 'p1'])]);

        $this->artisan('social:publish-scheduled')->assertExitCode(0);
        $this->artisan('social:publish-scheduled')->assertExitCode(0);
        Queue::assertPushed(PublishSocialContent::class, 1);
        $this->assertSame('social', Queue::pushed(PublishSocialContent::class)->first()->connection);

        $this->service()->run($item->id);
        $this->service()->run($item->id); // duplicate job

        $item->refresh();
        $this->assertSame('published', $item->status);
        $this->assertNull($item->publish_state);
        $this->assertSame(1, $this->sent('/ext1/feed'));
        $this->assertSame(1, $this->user->notifications()->count());
    }

    public function test_publish_now_is_refused_while_another_worker_is_publishing(): void
    {
        $item = $this->item();
        $item->forceFill(['publish_state' => 'publishing', 'publish_state_at' => now()])->save();
        $this->actingAs($this->user, 'sanctum');

        $this->postJson("/api/v1/social/contents/{$item->id}/publish-from-drive")->assertStatus(422);
        $this->putJson("/api/v1/social/contents/{$item->id}", ['title' => 'Changed'])->assertStatus(409);
        $this->deleteJson("/api/v1/social/contents/{$item->id}")->assertStatus(409);
        Queue::assertNothingPushed();
    }

    public function test_publish_now_returns_immediately_and_hides_upload_reference(): void
    {
        $item = $this->item('facebook', ['status' => 'draft', 'scheduled_at' => null]);

        $this->actingAs($this->user, 'sanctum')->postJson("/api/v1/social/contents/{$item->id}/publish-from-drive")
            ->assertStatus(202)->assertJsonPath('data.publish_state', 'queued')->assertJsonMissingPath('data.publish_ref');
        Queue::assertPushed(PublishSocialContent::class, 1);
    }

    public function test_rate_limit_retries_with_backoff_then_fails_with_one_alert(): void
    {
        $item = $this->item();
        Http::fake(['*/ext1/feed' => Http::response(['error' => ['code' => 32, 'message' => 'Rate limit']], 400)]);

        foreach (SocialPublishService::RETRY_DELAYS as $minutes) {
            $item = $this->tick($item);
            $this->assertSame('retrying', $item->publish_state);
            $this->assertEqualsWithDelta($minutes * 60, now()->diffInSeconds($item->next_publish_attempt_at), 2);
            $this->assertSame(0, $this->user->notifications()->count());
            $this->assertSame(0, $this->service()->dispatchDue()); // not due yet
            $this->travel($minutes)->minutes();
        }
        $item = $this->tick($item);

        $this->assertSame('failed', $item->publish_state);
        $this->assertStringContainsString('Failed after 4 attempts', $item->publish_error);
        $this->assertSame(4, $this->sent('/ext1/feed'));
        $this->assertSame(1, $this->user->notifications()->count());

        $this->assertSame(0, $this->service()->dispatchDue());
        $item->update(['scheduled_at' => now()->subSecond()]); // rescheduling starts it fresh
        $this->assertSame(1, $this->service()->dispatchDue());
    }

    public function test_permanent_error_does_not_retry_and_expired_login_alerts(): void
    {
        $item = $this->item();
        Http::fake(['*/ext1/feed' => Http::response(['error' => ['code' => 190, 'message' => 'Session expired']], 400)]);

        $item = $this->tick($item);

        $this->assertSame('failed', $item->publish_state);
        $this->assertSame('needs_reauth', $item->account->status);
        $events = $this->user->notifications->pluck('data.event');
        $this->assertEqualsCanonicalizing(['account_needs_reauth', 'post_failed'], $events->all());
    }

    public function test_lost_facebook_reply_is_found_on_the_page_instead_of_posting_twice(): void
    {
        $item = $this->item();
        $posts = 0;
        Http::fake([
            '*/ext1/feed' => function () use (&$posts) {
                $posts++;
                throw new ConnectionException('timeout for url?access_token=secret-token');
            },
            '*/ext1/published_posts*' => fn () => Http::response(['data' => [
                ['id' => 'old', 'message' => 'Hello', 'created_time' => now()->subDays(3)->toIso8601String()],
                ['id' => 'p9', 'message' => 'Hello', 'created_time' => now()->toIso8601String()],
            ]]),
        ]);

        $item = $this->tick($item);
        $this->assertSame('retrying', $item->publish_state);
        $this->assertStringNotContainsString('secret-token', $item->publish_last_error);

        $this->travel(2)->minutes();
        $item = $this->tick($item);
        $this->assertSame('published', $item->status);
        $this->assertStringEndsWith('/p9', $item->published_url);
        $this->assertSame(1, $posts);
    }

    public function test_unconfirmed_facebook_post_waits_for_a_person(): void
    {
        $item = $this->item();
        Http::fake([
            '*/ext1/feed' => Http::response(['error' => ['code' => 1, 'message' => 'Unknown error']], 500),
            '*/ext1/published_posts*' => Http::response(['data' => []]),
        ]);

        $this->tick($item);
        $this->travel(2)->minutes();
        $item = $this->tick($item);

        $this->assertSame('needs_review', $item->publish_state);
        $this->assertSame(1, $this->sent('/ext1/feed'));
        $this->assertSame(0, $this->service()->dispatchDue());

        $this->actingAs($this->user, 'sanctum');
        $this->postJson("/api/v1/social/contents/{$item->id}/publish-from-drive")->assertStatus(422);
        $this->postJson("/api/v1/social/contents/{$item->id}/resolve-publish", ['is_live' => true])
            ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.publish_state', null);
        $this->postJson("/api/v1/social/contents/{$item->id}/resolve-publish", ['is_live' => false])->assertStatus(422);
    }

    public function test_another_workspace_cannot_resolve_a_post(): void
    {
        $item = $this->item();
        $item->forceFill(['publish_state' => 'needs_review'])->save();
        $intruder = $this->tenantUser(['view_social_accounts', 'manage_social_content']);

        $this->actingAs($intruder, 'sanctum')
            ->postJson("/api/v1/social/contents/{$item->id}/resolve-publish", ['is_live' => true])->assertNotFound();
    }

    public function test_instagram_retry_reuses_the_same_container(): void
    {
        $item = $this->item('instagram');
        $status = 'IN_PROGRESS';
        Http::fake([
            '*/ext1/media' => Http::response(['id' => 'c1']),
            '*/c1?*' => function () use (&$status) { return Http::response(['status_code' => $status]); },
            '*/ext1/media_publish' => Http::response(['id' => 'm1']),
            '*/m1?*' => Http::response(['permalink' => 'https://instagram.com/p/x']),
        ]);

        $item = $this->tick($item);
        $this->assertSame(['retrying', 'container'], [$item->publish_state, $item->publish_stage]);

        $status = 'FINISHED';
        $this->travel(2)->minutes();
        $item = $this->tick($item);

        $this->assertSame('m1', $item->instagram_media_id);
        $this->assertSame(1, $this->sent('/ext1/media') - $this->sent('/ext1/media_publish'));
    }

    public function test_editing_an_instagram_post_between_retries_discards_the_old_container(): void
    {
        $item = $this->item('instagram');
        $item->forceFill(['publish_state' => 'retrying', 'publish_stage' => 'container', 'publish_ref' => 'c1', 'publish_ref_at' => now()])->save();

        $item->fresh()->update(['title' => 'New caption']);

        $this->assertNull($item->fresh()->publish_ref);
        $this->assertSame('retrying', $item->fresh()->publish_state);
    }

    public function test_lost_instagram_reply_does_not_publish_again(): void
    {
        $item = $this->item('instagram');
        $status = 'FINISHED';
        $publishes = 0;
        Http::fake([
            '*/ext1/media' => Http::response(['id' => 'c1']),
            '*/c1?*' => function () use (&$status) { return Http::response(['status_code' => $status]); },
            '*/ext1/media_publish' => function () use (&$publishes) {
                $publishes++;
                throw new ConnectionException('timeout');
            },
            '*/ext1/media?*' => fn () => Http::response(['data' => [
                ['id' => 'm7', 'caption' => 'Hello', 'permalink' => 'https://instagram.com/p/m7', 'timestamp' => now()->toIso8601String()],
            ]]),
        ]);

        $this->tick($item);
        $status = 'PUBLISHED';
        $this->travel(2)->minutes();
        $item = $this->tick($item);

        $this->assertSame(['published', 'm7'], [$item->status, $item->instagram_media_id]);
        $this->assertSame(1, $publishes);
    }

    public function test_youtube_upload_resumes_from_the_last_received_byte(): void
    {
        $item = $this->item('youtube', ['content_type' => 'short']);
        $puts = [];
        Http::fake([
            'www.googleapis.com/drive/*' => fn () => Http::response('0123456789'),
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response([], 200, ['Location' => 'https://upload.test/session']),
            'upload.test/*' => function ($request) use (&$puts) {
                $puts[] = [$request->header('Content-Range')[0] ?? null, $request->body()];

                return match (count($puts)) {
                    1 => throw new ConnectionException('dropped'),
                    2 => Http::response('', 308, ['Range' => 'bytes=0-3']),
                    default => Http::response(['id' => 'yt1']),
                };
            },
        ]);

        $item = $this->tick($item);
        $this->assertSame(['retrying', 'uploading'], [$item->publish_state, $item->publish_stage]);
        $this->travel(2)->minutes();
        $item = $this->tick($item);

        $this->assertSame('yt1', $item->youtube_video_id);
        $this->assertSame([[null, '0123456789'], ['bytes */10', ''], ['bytes 4-9/10', '456789']], $puts);
        $this->assertSame(1, $this->sent('/upload/youtube/v3/videos'));
    }

    public function test_dead_worker_is_recovered(): void
    {
        $item = $this->item();
        $item->forceFill(['publish_state' => 'publishing', 'publish_state_at' => now()->subMinutes(36), 'publish_attempts' => 1])->save();

        $this->service()->dispatchDue();
        $this->assertSame('retrying', $item->fresh()->publish_state);

        $live = $this->item('facebook', ['status' => 'published', 'published_url' => 'https://www.facebook.com/p1']);
        $live->forceFill(['publish_state' => 'publishing', 'publish_state_at' => now()])->save();
        (new PublishSocialContent($live->id))->failed(null);
        $this->assertNull($live->fresh()->publish_state);
        $this->assertSame('published', $live->fresh()->status);
    }

    public function test_publish_during_request_reports_the_pending_retry(): void
    {
        $item = $this->item();
        Http::fake(['*/ext1/feed' => Http::response(['error' => ['code' => 4, 'message' => 'Busy.']], 400)]);

        try {
            $this->service()->publishNow($item);
            $this->fail('Expected a PublishException.');
        } catch (PublishException $e) {
            $this->assertStringContainsString('retry automatically', $e->getMessage());
        }
        $this->assertSame('retrying', $item->fresh()->publish_state);
    }

    public function test_youtube_outage_keeps_the_channel_connected_but_revoked_login_alerts_once(): void
    {
        $account = $this->item('youtube', ['scheduled_at' => now()->addDay()], ['token_expires_at' => now()->subHour()])->account;
        GoogleDriveConnection::withoutGlobalScopes()->delete();
        $token = Http::response('', 503);
        Http::fake(['oauth2.googleapis.com/*' => function () use (&$token) { return $token; }]);

        $this->artisan('social:sync');
        $this->assertSame('connected', $account->fresh()->status);
        $this->assertSame(0, $this->user->notifications()->count());

        $this->travel(61)->minutes();
        $this->artisan('social:sync');
        $this->artisan('social:sync');
        $this->assertSame(['account_connection_failing'], $this->user->notifications()->get()->pluck('data.event')->all());

        $token = Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400);
        $this->artisan('social:sync');
        $this->travel(7)->hours();
        $this->artisan('social:sync');

        $account->refresh();
        $this->assertSame('needs_reauth', $account->status);
        $this->assertStringContainsString('invalid_grant', $account->connection_error);
        $alerts = $this->user->notifications()->get()->where('data.event', 'account_needs_reauth');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('1 scheduled post(s)', $alerts->first()->data['body']);
    }

    public function test_facebook_rate_limit_during_sync_does_not_disconnect_and_false_flag_recovers(): void
    {
        $account = $this->item('facebook', ['scheduled_at' => now()->addDay()])->account;
        $limited = true;
        Http::fake(['graph.facebook.com/*' => function () use (&$limited) {
            return $limited
                ? Http::response(['error' => ['code' => 4, 'message' => 'Limit reached']], 400)
                : Http::response(['id' => 'ext1', 'name' => 'Page', 'followers_count' => 5, 'data' => []]);
        }]);

        $this->artisan('social:sync');
        $this->assertSame('connected', $account->fresh()->status);

        $account->fresh()->forceFill(['status' => 'needs_reauth', 'connection_checked_at' => null])->save();
        $limited = false;
        $this->artisan('social:sync');
        $this->assertSame('connected', $account->fresh()->status);
        $this->assertNull($account->fresh()->connection_error);
    }

    // ---- carousels --------------------------------------------------------------------------

    private function slide(int $n, string $mime = 'image/jpeg', ?int $size = 1000): array
    {
        return ['id' => "s{$n}", 'name' => "slide{$n}", 'mime_type' => $mime, 'size' => $size];
    }

    private function carousel(array $slides): SocialContent
    {
        return $this->item('instagram', ['content_type' => 'carousel', 'drive_file_id' => null, 'drive_mime_type' => null, 'drive_media' => $slides, 'contains_ai_content' => true]);
    }

    private function driveFile(string $id, string $mime, string $parent = 'folder'): void
    {
        (new \App\Models\GoogleDriveFile())->forceFill([
            'workspace_id' => $this->user->workspace_id, 'drive_file_id' => $id, 'parent_folder_id' => $parent, 'name' => $id, 'mime_type' => $mime,
            'is_folder' => false, 'is_video' => str_starts_with($mime, 'video/'), 'is_image' => str_starts_with($mime, 'image/'), 'size' => 10, 'synced_at' => now(),
        ])->save();
    }

    public function test_carousel_publishes_every_slide_in_order_as_one_post(): void
    {
        $item = $this->carousel([$this->slide(1), $this->slide(2, 'video/mp4'), $this->slide(3, 'image/png'), $this->slide(4, 'image/jpeg', 9_000_000)]);
        Http::fake([
            '*/ext1/media_publish' => Http::response(['id' => 'm1']),
            '*/ext1/media' => Http::sequence()->push(['id' => 'c1'])->push(['id' => 'c2'])->push(['id' => 'c3'])->push(['id' => 'c4'])->push(['id' => 'parent']),
            '*/c2?*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
            '*/m1?*' => Http::response(['permalink' => 'https://instagram.com/p/x']),
            '*' => Http::response(['status_code' => 'FINISHED']),
        ]);

        $item = $this->tick($item);
        $this->assertSame(['published', 'm1'], [$item->status, $item->instagram_media_id]);

        $sent = Http::recorded(fn ($r) => str_ends_with($r->url(), '/ext1/media'))->map(fn ($x) => $x[0]->data())->values();
        $this->assertCount(5, $sent);
        $this->assertSame([false, null, true, true], $sent->take(4)->map(fn ($d) => isset($d['image_url']) ? str_contains($d['image_url'], 'format=jpg') : null)->all());
        $this->assertSame('VIDEO', $sent[1]['media_type']);
        foreach ($sent->take(4) as $child) {
            $this->assertTrue($child['is_carousel_item']);
            $this->assertArrayNotHasKey('caption', $child);
            $this->assertArrayNotHasKey('is_ai_generated', $child);
        }
        $this->assertSame(['CAROUSEL', 'c1,c2,c3,c4', 'Hello', true], [$sent[4]['media_type'], $sent[4]['children'], $sent[4]['caption'], $sent[4]['is_ai_generated']]);
        $this->assertSame(1, $this->sent('/media_publish'));
    }

    public function test_carousel_failures_name_the_slide_and_never_publish(): void
    {
        $item = $this->carousel([$this->slide(1), $this->slide(2)]);
        Http::fake(['*/ext1/media' => Http::sequence()->push(['id' => 'c1'])->push(['error' => ['message' => 'Bad aspect ratio', 'code' => 36003]], 400)]);
        $item = $this->tick($item);
        $this->assertSame('failed', $item->publish_state);
        $this->assertStringContainsString('Slide 2 (slide2): Bad aspect ratio', $item->publish_error);
        $this->assertSame(0, $this->sent('/media_publish'));

        $short = new SocialContent();
        $short->forceFill($item->only(['workspace_id', 'social_account_id', 'platform', 'content_type']) + ['title' => 'x', 'status' => 'scheduled', 'scheduled_at' => now()->subMinute(), 'drive_media' => [$this->slide(1)]])->save();
        $this->assertStringContainsString('at least 2 slides', $this->tick($short)->publish_error);
    }

    public function test_carousel_retry_after_the_parent_exists_does_not_upload_slides_again(): void
    {
        $item = $this->carousel([$this->slide(1), $this->slide(2)]);
        Http::fake([
            '*/ext1/media_publish' => Http::sequence()->push(['error' => ['message' => 'Busy', 'code' => 2]], 500)->push(['id' => 'm1']),
            '*/ext1/media' => Http::sequence()->push(['id' => 'c1'])->push(['id' => 'c2'])->push(['id' => 'parent']),
            '*/m1?*' => Http::response(['permalink' => 'https://instagram.com/p/x']),
            '*' => Http::response(['status_code' => 'FINISHED']),
        ]);
        $this->assertSame('retrying', $this->tick($item)->publish_state);
        $this->travel(3)->minutes();
        $this->assertSame('published', $this->tick($item)->status);
        $this->assertSame(3, Http::recorded(fn ($r) => str_ends_with($r->url(), '/ext1/media'))->count());
    }

    public function test_slides_are_checked_when_saved(): void
    {
        $item = $this->carousel([]);
        $this->driveFile('a', 'image/png');
        $this->driveFile('b', 'video/mp4');
        $this->driveFile('heic', 'image/heic');
        $this->driveFile('outside', 'image/jpeg', 'elsewhere');
        Http::fake(['*drive/v3/files/elsewhere*' => Http::response(['id' => 'elsewhere', 'name' => 'x', 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => []]), '*' => Http::response([], 404)]);
        $this->actingAs($this->user, 'sanctum');
        $url = "/api/v1/social/contents/{$item->id}";

        $this->putJson($url, ['drive_media_ids' => ['b', 'a']])->assertOk()->assertJsonPath('data.drive_media.0.id', 'b')->assertJsonPath('data.drive_media.1.mime_type', 'image/png');
        $this->putJson($url, ['title' => 'Kept'])->assertOk()->assertJsonCount(2, 'data.drive_media');
        $this->getJson('/api/v1/social/contents')->assertOk()->assertJsonPath('data.0.drive_media.0.name', 'b');
        foreach (['heic', 'outside', 'missing'] as $bad) {
            $this->putJson($url, ['drive_media_ids' => ['a', $bad]])->assertUnprocessable()->assertJsonValidationErrors('drive_media_ids');
        }
        $this->putJson($url, ['drive_media_ids' => array_fill(0, 21, 'a')])->assertUnprocessable();
        $this->assertCount(2, $item->fresh()->drive_media);
    }

    public function test_mcp_saves_and_queues_a_carousel(): void
    {
        $item = $this->carousel([]);
        $this->driveFile('a', 'image/png');
        $this->driveFile('b', 'image/jpeg');
        $mcp = fn (string $tool, array $args) => \App\Support\WorkspaceContext::run($this->user->workspace_id, fn () => json_decode(
            app(\App\Services\McpServerService::class)->callTool($tool, $args, ['content:write'])[0]['text'], true
        ));

        $made = $mcp('create_content_plan', ['social_account_id' => $item->social_account_id, 'title' => 'C', 'content_type' => 'carousel', 'drive_media_ids' => ['a', 'b']]);
        $this->assertSame(['a', 'b'], array_column($made['drive_media'], 'id'));
        $this->assertSame('queued', $mcp('publish_content_now', ['content_id' => $made['id']])['publish_state']);
        Queue::assertPushed(PublishSocialContent::class, 1);

        $this->expectExceptionMessage('at least 2 slides');
        $mcp('publish_content_now', ['content_id' => $item->id]);
    }

    public function test_png_is_converted_to_a_jpeg_instagram_accepts(): void
    {
        $this->carousel([]);
        $png = imagecreatetruecolor(2000, 1000);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
        ob_start();
        imagepng($png);
        Http::fake(['*drive/v3/files/a*' => Http::response(ob_get_clean(), 200, ['Content-Type' => 'image/png'])]);

        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('social.drive.temp-media', now()->addMinute(), ['workspaceId' => $this->user->workspace_id, 'fileId' => 'a', 'format' => 'jpg']);
        $resp = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $size = getimagesizefromstring($resp->getContent());
        $this->assertSame([1440, 720, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->assertGreaterThan(0xF00000, imagecolorat(imagecreatefromstring($resp->getContent()), 5, 5), 'Transparent areas become white.');
        $this->get(str_replace('format=jpg', 'format=png', $url))->assertForbidden();
    }

    public function test_sharing_carries_photos_between_instagram_and_facebook(): void
    {
        $share = fn (SocialContent $item, string $platform) => app(\App\Services\SocialGrowthService::class)
            ->adaptContentForAccount($item, (new SocialAccount())->forceFill(['id' => 9, 'platform' => $platform]));

        $item = $this->carousel([$this->slide(1, 'video/mp4'), $this->slide(2), $this->slide(3)]);
        $fb = $share($item, 'facebook');
        $this->assertSame(['post', ['s2', 's3'], null], [$fb['content_type'], array_column($fb['drive_media'], 'id'), $fb['drive_file_id']]);
        $this->assertCount(3, $share($item, 'instagram')['drive_media']);
        $yt = $share($item, 'youtube');
        $this->assertSame(['s2', null], [$yt['drive_thumbnail_file_id'], $yt['drive_media']]);

        $videos = $share($this->carousel([$this->slide(4, 'video/mp4'), $this->slide(5, 'video/mp4')]), 'facebook');
        $this->assertSame(['s4', null], [$videos['drive_file_id'], $videos['drive_media']]);

        $post = $this->item('facebook', ['drive_media' => [$this->slide(1), $this->slide(2)]]);
        $this->assertSame('carousel', $share($post, 'instagram')['content_type']);
        $post->update(['drive_media' => [$this->slide(1)]]);
        $ig = $share($post, 'instagram');
        $this->assertSame(['post', 's1', null], [$ig['content_type'], $ig['drive_thumbnail_file_id'], $ig['drive_media']]);
    }

    private function photoPost(array $slides): SocialContent
    {
        $item = $this->item('facebook', ['drive_media' => $slides]);
        (new GoogleDriveConnection())->forceFill([
            'workspace_id' => $this->user->workspace_id, 'access_token' => 'drive', 'token_expires_at' => now()->addDay(),
            'default_folder_id' => 'folder', 'default_folder_name' => 'Folder', 'lock_to_default_folder' => true,
        ])->save();

        return $item;
    }

    public function test_facebook_publishes_all_photos_in_one_post(): void
    {
        $item = $this->photoPost([$this->slide(1), $this->slide(2, 'image/png'), $this->slide(3, 'image/webp'), $this->slide(4, 'image/png', 12_000_000)]);
        Http::fake([
            '*/ext1/photos' => Http::sequence()->push(['id' => 'p1'])->push(['id' => 'p2'])->push(['id' => 'p3'])->push(['id' => 'p4']),
            '*/ext1/feed' => Http::response(['id' => 'ext1_9']),
        ]);

        $item = $this->tick($item);
        $this->assertSame(['published', 'https://www.facebook.com/ext1_9'], [$item->status, $item->published_url]);
        $photos = Http::recorded(fn ($r) => str_ends_with($r->url(), '/photos'))->map(fn ($x) => $x[0]->data())->values();
        $this->assertSame([false, false, false, false], $photos->pluck('published')->all());
        $this->assertSame([false, false, true, true], $photos->map(fn ($p) => str_contains($p['url'], 'format=jpg'))->all());
        $post = Http::recorded(fn ($r) => str_ends_with($r->url(), '/feed'));
        $this->assertCount(1, $post);
        $this->assertSame(['Hello', ['p1', 'p2', 'p3', 'p4']], [$post->first()[0]['message'], array_column($post->first()[0]['attached_media'], 'media_fbid')]);
    }

    public function test_a_rejected_facebook_photo_stops_the_post_and_is_named(): void
    {
        $item = $this->photoPost([$this->slide(1), $this->slide(2)]);
        Http::fake(['*/ext1/photos' => Http::sequence()->push(['id' => 'p1'])->push(['error' => ['message' => 'Missing or invalid image file', 'code' => 324]], 400)]);
        $item = $this->tick($item);
        $this->assertSame('failed', $item->publish_state);
        $this->assertStringContainsString('Photo 2 (slide2): Missing or invalid image file', $item->publish_error);
        $this->assertNull($item->publish_stage);
        $this->assertSame(0, $this->sent('/feed'));
    }

    public function test_lost_reply_for_a_photo_post_does_not_post_twice(): void
    {
        $item = $this->photoPost([$this->slide(1), $this->slide(2)]);
        $posts = 0;
        Http::fake([
            '*/ext1/photos' => Http::sequence()->push(['id' => 'p1'])->push(['id' => 'p2']),
            '*/ext1/feed' => function () use (&$posts) {
                $posts++;
                throw new ConnectionException('timeout');
            },
            '*/ext1/published_posts*' => fn () => Http::response(['data' => [['id' => 'ext1_9', 'message' => 'Hello', 'created_time' => now()->toIso8601String()]]]),
        ]);
        $this->tick($item);
        $this->travel(3)->minutes();
        $item = $this->tick($item);
        $this->assertSame(['published', 'https://www.facebook.com/ext1_9'], [$item->status, $item->published_url]);
        $this->assertSame([2, 1], [$this->sent('/photos'), $posts]);
    }

    public function test_facebook_photos_and_video_replace_each_other(): void
    {
        $item = $this->photoPost([]);
        $this->driveFile('a', 'image/png');
        $this->driveFile('v', 'video/mp4');
        $this->actingAs($this->user, 'sanctum');
        $url = "/api/v1/social/contents/{$item->id}";

        $this->putJson($url, ['drive_file_id' => 'v', 'drive_mime_type' => 'video/mp4'])->assertOk();
        $this->putJson($url, ['drive_media_ids' => ['a']])->assertOk()->assertJsonPath('data.drive_file_id', null)->assertJsonCount(1, 'data.drive_media');
        $this->putJson($url, ['drive_file_id' => 'v'])->assertOk()->assertJsonPath('data.drive_media', null)->assertJsonPath('data.drive_file_id', 'v');
        $this->putJson($url, ['drive_media_ids' => ['a', 'v']])->assertUnprocessable()->assertJsonValidationErrors('drive_media_ids');
        $yt = $this->item('youtube');
        $this->putJson("/api/v1/social/contents/{$yt->id}", ['drive_media_ids' => ['a']])->assertUnprocessable();
    }

    public function test_mcp_creates_and_queues_a_facebook_photo_post(): void
    {
        $item = $this->photoPost([]);
        $this->driveFile('a', 'image/png');
        $this->driveFile('b', 'image/jpeg');
        $mcp = fn (string $tool, array $args) => \App\Support\WorkspaceContext::run($this->user->workspace_id, fn () => json_decode(
            app(\App\Services\McpServerService::class)->callTool($tool, $args, ['content:write'])[0]['text'], true
        ));
        $made = $mcp('create_content_plan', ['social_account_id' => $item->social_account_id, 'title' => 'P', 'drive_media_ids' => ['b', 'a']]);
        $this->assertSame(['b', 'a'], array_column($made['drive_media'], 'id'));
        $this->assertSame('queued', $mcp('publish_content_now', ['content_id' => $made['id']])['publish_state']);
        $this->assertTrue(app(\App\Services\WeeklyPlanService::class)->hasMedia(SocialContent::withoutGlobalScopes()->find($made['id'])));
    }
}
