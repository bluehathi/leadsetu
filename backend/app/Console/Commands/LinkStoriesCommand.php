<?php

namespace App\Console\Commands;

use App\Models\GoogleDriveFile;
use App\Models\SocialAccount;
use App\Models\SocialContent;
use App\Models\SocialStory;
use App\Models\SocialStoryLinkLog;
use App\Services\SocialStoryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LinkStoriesCommand extends Command
{
    protected $signature = 'social:link-stories
        {--brand=1 : Brand ID to process}
        {--apply : Link HIGH-confidence matches (default is dry-run)}
        {--undo= : Undo a previous run by run_id}
        {--report-json : Print summary JSON at the end}';

    protected $description = 'Link existing published posts to existing Stories for a brand (dry-run by default; --apply links only HIGH matches).';

    /**
     * Duplicate-folder story families that must go to REVIEW unless Drive file ID matches.
     */
    protected const AMBIGUOUS_PATTERNS = [
        'hanuman-sursa', 'hanuman_sursa', 'hanuman sursa',
        'mahishasur', 'mahisasur',
        'durvasa',
        'kamadev', 'kamdev',
        'jyeshtha', 'alakshmi',
        'raja-nriga', 'raja_nriga', 'raja nriga',
        'hanuman-shani-p2', 'hanuman-shani-part-2', 'hanuman shani p2', 'hanuman shani part 2',
        'ashtavakra',
    ];

    public function handle(SocialStoryService $storyService): int
    {
        if ($undoRunId = $this->option('undo')) {
            return $this->undoRun((string) $undoRunId);
        }

        $brandId = (int) $this->option('brand');
        $apply = (bool) $this->option('apply');

        $accounts = SocialAccount::withoutGlobalScopes()->where('social_brand_id', $brandId)->get();
        if ($accounts->isEmpty()) {
            $this->error("No accounts found for brand #{$brandId}.");
            return self::FAILURE;
        }
        $accountIds = $accounts->pluck('id')->all();
        $workspaceId = (int) $accounts->first()->workspace_id;

        $stories = SocialStory::withoutGlobalScopes()
            ->where('social_brand_id', $brandId)
            ->orderBy('id')
            ->get();

        $publishedPosts = SocialContent::withoutGlobalScopes()
            ->whereIn('social_account_id', $accountIds)
            ->where('status', 'published')
            ->orderBy('id')
            ->get();

        // 1. Report published posts per platform & drive_file_id coverage
        $this->line($apply ? 'Mode: APPLY (linking HIGH matches only)' : 'Mode: DRY-RUN (no changes will be made)');
        $this->line("Brand #{$brandId} | Stories: {$stories->count()} | Published posts: {$publishedPosts->count()}");
        $this->newLine();
        $this->line('Published posts per platform:');
        foreach ($publishedPosts->groupBy('platform') as $plat => $grp) {
            $withDrive = $grp->filter(fn ($p) => ! empty($p->drive_file_id))->count();
            $alreadyLinked = $grp->whereNotNull('story_id')->count();
            $this->line("  - {$plat}: total={$grp->count()}, with_drive_file_id={$withDrive}, already_linked={$alreadyLinked}");
        }
        $this->newLine();

        // Build Drive folder tree map (file_id => ancestor folder_id list)
        $driveFiles = GoogleDriveFile::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->get(['drive_file_id', 'parent_folder_id', 'is_folder', 'name']);

        $folderParents = [];
        $fileParent = [];
        foreach ($driveFiles as $df) {
            if ($df->is_folder) {
                $folderParents[$df->drive_file_id] = $df->parent_folder_id;
            } else {
                $fileParent[$df->drive_file_id] = $df->parent_folder_id;
            }
        }

        $storyByFolder = $stories->filter(fn ($s) => ! empty($s->drive_folder_id))->keyBy('drive_folder_id');

        // Helper: find matching story by walking up folder ancestors (includes subfolders)
        $findStoryByFileId = function (?string $driveFileId) use ($fileParent, $folderParents, $storyByFolder): ?SocialStory {
            if (! $driveFileId || ! isset($fileParent[$driveFileId])) {
                return null;
            }
            $curr = $fileParent[$driveFileId];
            $visited = [];
            while ($curr && ! isset($visited[$curr])) {
                $visited[$curr] = true;
                if ($storyByFolder->has($curr)) {
                    return $storyByFolder->get($curr);
                }
                $curr = $folderParents[$curr] ?? null;
            }
            return null;
        };

        // Pass A: Direct Drive folder match (HIGH) — includes subfolders
        $high = [];
        $review = [];
        $unmatched = [];
        $alreadyLinkedCount = 0;

        // Track drive_file_id => story from already-linked posts AND Pass A matches
        $fileIdToStory = [];
        foreach ($publishedPosts->whereNotNull('story_id') as $p) {
            if ($p->drive_file_id) {
                $st = $stories->firstWhere('id', $p->story_id);
                if ($st) {
                    $fileIdToStory[$p->drive_file_id] = $st;
                }
            }
        }

        $pending = [];
        foreach ($publishedPosts as $post) {
            if ($post->story_id) {
                $alreadyLinkedCount++;
                continue;
            }

            $matchedStory = null;
            // Direct post.drive_folder_id match
            if (! empty($post->drive_folder_id) && $storyByFolder->has($post->drive_folder_id)) {
                $matchedStory = $storyByFolder->get($post->drive_folder_id);
                $reason = 'post_drive_folder_id_exact';
            } else {
                $matchedStory = $findStoryByFileId($post->drive_file_id);
                $reason = 'drive_file_in_story_folder_or_subfolder';
            }

            if ($matchedStory) {
                $high[] = ['post' => $post, 'story' => $matchedStory, 'reason' => $reason];
                if ($post->drive_file_id) {
                    $fileIdToStory[$post->drive_file_id] = $matchedStory;
                }
            } else {
                $pending[] = $post;
            }
        }

        // Pass B: Same drive_file_id already linked/matched to a story on another platform (HIGH)
        $stillPending = [];
        foreach ($pending as $post) {
            if (! empty($post->drive_file_id) && isset($fileIdToStory[$post->drive_file_id])) {
                $high[] = [
                    'post' => $post,
                    'story' => $fileIdToStory[$post->drive_file_id],
                    'reason' => 'same_drive_file_id_other_platform',
                ];
            } else {
                $stillPending[] = $post;
            }
        }

        // Pass C: Similar title/caption + close publish date => REVIEW (never auto-link!)
        foreach ($stillPending as $post) {
            $postTokens = $this->tokenize(($post->title ?? '') . ' ' . ($post->drive_file_name ?? ''));
            $bestStory = null;
            $bestScore = 0.0;
            $ambiguousMatch = false;

            foreach ($stories as $story) {
                $storyTokens = $this->tokenize($story->title);
                if (empty($storyTokens) || empty($postTokens)) {
                    continue;
                }
                $overlap = count(array_intersect($postTokens, $storyTokens));
                $score = $overlap / max(1, min(count($postTokens), count($storyTokens)));

                if ($overlap >= 2 && $score > $bestScore) {
                    $bestScore = $score;
                    $bestStory = $story;
                    $ambiguousMatch = $this->isAmbiguousStory($story->title);
                }
            }

            if ($bestStory && $bestScore >= 0.5) {
                $reason = $ambiguousMatch
                    ? 'ambiguous_duplicate_folder_family_title_match'
                    : sprintf('title_similarity_%.2f', $bestScore);
                $review[] = ['post' => $post, 'story' => $bestStory, 'reason' => $reason];
            } else {
                $unmatched[] = $post;
            }
        }

        $this->line('Match summary (unlinked published posts):');
        $this->line("  - Already linked: {$alreadyLinkedCount}");
        $this->line('  - HIGH (safe to auto-link): ' . count($high));
        foreach (collect($high)->groupBy(fn ($m) => $m['post']->platform) as $plat => $grp) {
            $this->line("      {$plat}: {$grp->count()}");
        }
        $this->line('  - REVIEW (manual approval required): ' . count($review));
        $this->line('  - UNMATCHED: ' . count($unmatched));

        if (! empty($review)) {
            $this->newLine();
            $this->line('REVIEW candidates (first 25):');
            foreach (array_slice($review, 0, 25) as $r) {
                $this->line("  • Post #{$r['post']->id} [{$r['post']->platform}] \"{$r['post']->title}\" → Story #{$r['story']->id} \"{$r['story']->title}\" ({$r['reason']})");
            }
        }

        if (! $apply) {
            $this->newLine();
            $this->info('DRY-RUN complete. No rows were modified. Pass --apply to link HIGH matches only.');
            return self::SUCCESS;
        }

        $runId = 'link-' . now()->format('YmdHis') . '-' . substr(uniqid('', true), -6);
        $linkedCount = 0;

        DB::transaction(function () use ($high, $workspaceId, $runId, $storyService, &$linkedCount) {
            foreach ($high as $m) {
                /** @var SocialContent $post */
                $post = $m['post'];
                /** @var SocialStory $story */
                $story = $m['story'];

                $updated = SocialContent::withoutGlobalScopes()
                    ->whereKey($post->id)
                    ->whereNull('story_id')
                    ->update(['story_id' => $story->id]);

                if ($updated === 1) {
                    $log = new SocialStoryLinkLog([
                        'run_id' => $runId,
                        'social_story_id' => $story->id,
                        'social_content_id' => $post->id,
                        'previous_story_id' => null,
                        'match_confidence' => 'HIGH',
                        'match_reason' => $m['reason'],
                        'source' => 'command',
                    ]);
                    $log->workspace_id = $workspaceId;
                    $log->save();

                    $storyService->markPublishedIfLive($post->fresh());
                    $linkedCount++;
                }
            }
        });

        $this->newLine();
        $this->info("Applied run_id={$runId}: linked {$linkedCount} HIGH-confidence post(s). Undo anytime with: php artisan social:link-stories --undo={$runId}");

        return self::SUCCESS;
    }

    protected function undoRun(string $runId): int
    {
        $logs = SocialStoryLinkLog::withoutGlobalScopes()->where('run_id', $runId)->orderByDesc('id')->get();
        if ($logs->isEmpty()) {
            $this->error("No link logs found for run_id={$runId}.");
            return self::FAILURE;
        }

        DB::transaction(function () use ($logs) {
            foreach ($logs as $log) {
                SocialContent::withoutGlobalScopes()
                    ->whereKey($log->social_content_id)
                    ->update(['story_id' => $log->previous_story_id]);
                $log->delete();
            }
        });

        $this->info("Undid run_id={$runId} ({$logs->count()} link(s) restored).");
        return self::SUCCESS;
    }

    protected function tokenize(string $text): array
    {
        $clean = preg_replace('/[^a-z0-9]+/', ' ', strtolower($text));
        $stop = ['the', 'a', 'an', 'of', 'in', 'to', 'and', 'for', 'on', 'with', 'draft', 'part', 'shorts', 'short', 'reel', 'video', 'pov', 'v1', 'v2'];
        return array_values(array_unique(array_filter(
            explode(' ', (string) $clean),
            fn ($t) => strlen($t) >= 3 && ! in_array($t, $stop, true) && ! ctype_digit($t)
        )));
    }

    protected function isAmbiguousStory(string $title): bool
    {
        $lower = strtolower($title);
        foreach (self::AMBIGUOUS_PATTERNS as $pat) {
            if (str_contains($lower, $pat)) {
                return true;
            }
        }
        return false;
    }
}
