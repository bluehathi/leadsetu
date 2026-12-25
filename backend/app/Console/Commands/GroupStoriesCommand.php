<?php

namespace App\Console\Commands;

use App\Models\SocialContent;
use App\Models\SocialStory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GroupStoriesCommand extends Command
{
    protected $signature = 'social:group-stories
        {--apply : Create stories and link posts (default is dry-run)}
        {--workspace= : Limit to a specific workspace ID}';

    protected $description = 'Group existing SocialContent posts of the same brand sharing a Drive folder into Stories (dry-run by default).';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $workspaceOpt = $this->option('workspace');

        $posts = SocialContent::withoutGlobalScopes()
            ->with('account:id,social_brand_id,platform,account_name')
            ->whereNotNull('drive_folder_id')
            ->where('drive_folder_id', '!=', '')
            ->when($workspaceOpt !== null && $workspaceOpt !== '', fn ($q) => $q->where('workspace_id', (int) $workspaceOpt))
            ->orderBy('id')
            ->get();

        $groups = $posts
            ->filter(fn (SocialContent $p) => $p->account && $p->account->social_brand_id)
            ->groupBy(fn (SocialContent $p) => "{$p->workspace_id}|{$p->account->social_brand_id}|{$p->drive_folder_id}");

        if ($groups->isEmpty()) {
            $this->info('No posts with a Drive folder and brand found.');
            return self::SUCCESS;
        }

        $this->line($apply ? 'Mode: APPLY (writing changes to DB)' : 'Mode: DRY-RUN (no changes will be made)');
        $this->newLine();

        $createdStories = 0;
        $reusedStories = 0;
        $linkedPosts = 0;
        $alreadyLinkedPosts = 0;

        foreach ($groups as $key => $items) {
            [$workspaceId, $brandId, $folderId] = explode('|', $key, 3);
            $workspaceId = (int) $workspaceId;
            $brandId = (int) $brandId;

            $unlinked = $items->whereNull('story_id')->values();
            $alreadyLinkedPosts += $items->whereNotNull('story_id')->count();

            $existing = SocialStory::withoutGlobalScopes()
                ->where('workspace_id', $workspaceId)
                ->where('social_brand_id', $brandId)
                ->where('drive_folder_id', $folderId)
                ->first();

            $anyPublished = $items->contains(fn (SocialContent $p) => $p->status === 'published');
            $first = $items->first();
            $suggestedTitle = $existing?->title
                ?: ($first->drive_folder_name ?: $first->title ?: "Story {$folderId}");
            $suggestedStage = $existing?->production_stage
                ?: ($anyPublished ? 'ready' : ($first->production_stage ?: 'script'));

            $postSummary = $items->map(function (SocialContent $p) {
                $tag = $p->story_id ? "story#{$p->story_id}" : 'unlinked';
                return "#{$p->id} {$p->platform}:{$p->status} ({$tag})";
            })->implode(', ');

            $actionLabel = $existing
                ? "REUSE story #{$existing->id}"
                : 'CREATE story';

            $this->line("• [WS {$workspaceId} / Brand {$brandId}] Folder {$folderId} → {$actionLabel} \"{$suggestedTitle}\" (stage: {$suggestedStage})");
            $this->line("    Posts ({$items->count()}): {$postSummary}");

            if ($unlinked->isEmpty()) {
                $this->line('    Nothing to link (all posts already linked).');
                continue;
            }

            if (! $apply) {
                if ($existing) {
                    $reusedStories++;
                } else {
                    $createdStories++;
                }
                $linkedPosts += $unlinked->count();
                continue;
            }

            DB::transaction(function () use ($workspaceId, $brandId, $folderId, $suggestedTitle, $suggestedStage, $existing, $unlinked, $anyPublished, &$createdStories, &$reusedStories, &$linkedPosts) {
                if ($existing) {
                    $story = $existing;
                    if ($anyPublished && $story->production_stage !== 'ready') {
                        $story->forceFill(['production_stage' => 'ready'])->save();
                    }
                    $reusedStories++;
                } else {
                    $story = new SocialStory([
                        'social_brand_id' => $brandId,
                        'title' => mb_substr((string) $suggestedTitle, 0, 255),
                        'drive_folder_id' => $folderId,
                        'production_stage' => $suggestedStage,
                        'labels' => [],
                    ]);
                    $story->workspace_id = $workspaceId;
                    $story->save();
                    $createdStories++;
                }

                // Only update local story_id FK; never modify published status or external platform posts.
                SocialContent::withoutGlobalScopes()
                    ->whereIn('id', $unlinked->pluck('id')->all())
                    ->whereNull('story_id')
                    ->update(['story_id' => $story->id]);

                $linkedPosts += $unlinked->count();
            });
        }

        $this->newLine();
        $prefix = $apply ? 'Applied' : 'Would apply';
        $this->info("{$prefix}: {$createdStories} new story(ies), {$reusedStories} reused, {$linkedPosts} post(s) linked, {$alreadyLinkedPosts} already linked.");

        return self::SUCCESS;
    }
}
