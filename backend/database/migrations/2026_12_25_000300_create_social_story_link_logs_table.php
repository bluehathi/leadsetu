<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_story_link_logs', function (Blueprint $table) {
            $table->id();
            $table->string('run_id', 64)->index();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_story_id')->nullable()->constrained('social_stories')->nullOnDelete();
            $table->foreignId('social_content_id')->constrained('social_contents')->cascadeOnDelete();
            $table->foreignId('previous_story_id')->nullable()->constrained('social_stories')->nullOnDelete();
            $table->string('match_confidence', 20)->nullable();
            $table->string('match_reason', 255)->nullable();
            $table->string('source', 30)->default('command');
            $table->timestamps();

            $table->index(['workspace_id', 'social_story_id']);
            $table->index(['workspace_id', 'social_content_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_story_link_logs');
    }
};
