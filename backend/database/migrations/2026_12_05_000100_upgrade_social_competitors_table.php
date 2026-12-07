<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_competitors', function (Blueprint $table) {
            $table->foreignId('social_brand_id')->nullable()->after('social_account_id')->constrained('social_brands')->nullOnDelete();
            $table->string('avatar_url', 500)->nullable()->after('external_id');
            $table->unsignedInteger('posts_count')->default(0)->after('followers_count');
            $table->decimal('upload_frequency_per_week', 5, 2)->default(0)->after('engagement_rate');
            $table->string('top_video_id', 120)->nullable()->after('top_video_title');
            $table->string('top_video_url', 500)->nullable()->after('top_video_views');
            $table->timestamp('top_video_published_at')->nullable()->after('top_video_url');
            $table->json('recent_videos_cache')->nullable()->after('top_video_published_at');
            $table->text('sync_error')->nullable()->after('recent_videos_cache');
        });

        Schema::create('social_competitor_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_competitor_id')->constrained('social_competitors')->cascadeOnDelete();
            $table->unsignedBigInteger('followers_count')->default(0);
            $table->unsignedBigInteger('avg_views')->default(0);
            $table->decimal('engagement_rate', 6, 2)->default(0);
            $table->unsignedInteger('posts_count')->default(0);
            $table->date('recorded_date');
            $table->timestamps();

            $table->unique(['social_competitor_id', 'recorded_date'], 'competitor_snapshots_unique_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_competitor_snapshots');

        Schema::table('social_competitors', function (Blueprint $table) {
            $table->dropConstrainedForeignId('social_brand_id');
            $table->dropColumn([
                'avatar_url',
                'posts_count',
                'upload_frequency_per_week',
                'top_video_id',
                'top_video_url',
                'top_video_published_at',
                'recent_videos_cache',
                'sync_error',
            ]);
        });
    }
};
