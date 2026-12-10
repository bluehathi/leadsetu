<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->json('pre_publish_issues')->nullable()->after('thumbnail_synced_at');
            $table->timestamp('pre_publish_checked_at')->nullable()->after('pre_publish_issues');
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropColumn(['pre_publish_issues', 'pre_publish_checked_at']);
        });
    }
};
