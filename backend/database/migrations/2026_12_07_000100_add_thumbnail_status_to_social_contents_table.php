<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->string('thumbnail_status', 30)->nullable()->after('drive_thumbnail_file_id');
            $table->text('thumbnail_error')->nullable()->after('thumbnail_status');
            $table->timestamp('thumbnail_synced_at')->nullable()->after('thumbnail_error');
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropColumn(['thumbnail_status', 'thumbnail_error', 'thumbnail_synced_at']);
        });
    }
};
