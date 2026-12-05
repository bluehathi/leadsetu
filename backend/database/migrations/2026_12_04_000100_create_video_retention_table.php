<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_retention', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_account_id')->constrained('social_accounts')->cascadeOnDelete();
            $table->string('platform', 20);
            $table->string('video_id', 120);
            $table->unsignedInteger('second')->default(0);
            $table->decimal('elapsed_ratio', 6, 4)->default(0);
            $table->decimal('watch_ratio', 8, 4)->nullable();
            $table->decimal('relative_performance', 8, 4)->nullable();
            $table->decimal('reels_skip_rate', 6, 2)->nullable();
            $table->unsignedBigInteger('avg_watch_time_ms')->nullable();
            $table->unsignedBigInteger('total_watch_time_ms')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['social_account_id', 'video_id', 'elapsed_ratio'], 'video_retention_account_video_ratio_unique');
            $table->index(['workspace_id', 'platform', 'video_id'], 'video_retention_ws_platform_video_idx');
            $table->index(['social_account_id', 'video_id', 'second'], 'video_retention_account_video_sec_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_retention');
    }
};
