<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_account_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained('social_accounts')->cascadeOnDelete();
            $table->date('recorded_on'); // day in the workspace timezone; the last sync of the day wins
            $table->unsignedBigInteger('followers_count');
            $table->unsignedBigInteger('lifetime_views')->nullable(); // YouTube only
            $table->unsignedInteger('posts_count')->default(0);
            $table->decimal('engagement_rate', 7, 2)->default(0);
            $table->timestamps();

            $table->unique(['social_account_id', 'recorded_on'], 'social_account_snapshots_day_unique');
        });

        Schema::create('social_post_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained('social_accounts')->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->unsignedSmallInteger('milestone_hours'); // 24 | 48 | 168
            $table->decimal('age_hours', 6, 1); // actual age when measured
            $table->string('title')->nullable();
            $table->string('type', 30)->nullable();
            $table->string('url', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedBigInteger('views')->nullable(); // null = the platform did not report it
            $table->unsignedBigInteger('likes')->default(0);
            $table->unsignedBigInteger('comments')->default(0);
            $table->timestamps();

            $table->unique(['social_account_id', 'external_id', 'milestone_hours'], 'social_post_snapshots_milestone_unique');
            $table->index(['social_account_id', 'published_at'], 'social_post_snapshots_published_index');
        });

        Schema::create('social_plan_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained('social_accounts')->cascadeOnDelete();
            $table->foreignId('social_content_id')->nullable()->constrained('social_contents')->cascadeOnDelete();
            $table->foreignId('social_idea_id')->nullable()->constrained('social_ideas')->nullOnDelete();
            $table->string('title');
            $table->string('content_type', 20)->nullable();
            $table->text('hook')->nullable();
            $table->text('description')->nullable();
            $table->string('target_keyword', 120)->nullable();
            $table->text('reason');
            $table->timestamp('scheduled_at')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_plan_proposals');
        Schema::dropIfExists('social_post_snapshots');
        Schema::dropIfExists('social_account_snapshots');
    }
};
