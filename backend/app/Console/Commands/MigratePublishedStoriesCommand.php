<?php

namespace App\Console\Commands;

use App\Models\SocialStory;
use Illuminate\Console\Command;

class MigratePublishedStoriesCommand extends Command
{
    protected $signature = 'social:migrate-published-stories
        {--brand=1 : Brand ID to migrate}
        {--apply : Save changes (default is dry-run)}';

    protected $description = 'Move stories carrying the "published" label to the "published" production stage (keeps the label; dry-run by default).';

    public function handle(): int
    {
        $brandId = (int) $this->option('brand');
        $apply = (bool) $this->option('apply');

        $stories = SocialStory::withoutGlobalScopes()
            ->where('social_brand_id', $brandId)
            ->orderBy('id')
            ->get()
            ->filter(fn (SocialStory $s) => collect($s->labels ?? [])->contains(fn ($l) => strtolower(trim((string) $l)) === 'published'));

        $toMove = $stories->filter(fn (SocialStory $s) => $s->production_stage !== 'published')->values();
        $already = $stories->count() - $toMove->count();

        $this->line($apply ? 'Mode: APPLY (writing to DB)' : 'Mode: DRY-RUN (no changes will be made)');
        $this->line("Brand #{$brandId}: {$stories->count()} story(ies) with label 'published' ({$already} already in stage 'published', {$toMove->count()} to move).");

        $byStage = $toMove->groupBy('production_stage')->map->count()->toArray();
        $this->line('Breakdown by current stage: ' . json_encode($byStage));

        if (! $apply) {
            $this->newLine();
            $this->info("DRY-RUN complete. Would move {$toMove->count()} story(ies) to 'published'. Pass --apply to save.");
            return self::SUCCESS;
        }

        foreach ($toMove as $story) {
            $story->forceFill(['production_stage' => 'published'])->save();
        }

        $this->info("Applied: moved {$toMove->count()} story(ies) to 'published'.");
        return self::SUCCESS;
    }
}
