<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            // Instagram carousel slides in order: [{id, name, mime_type, size}]
            $table->json('drive_media')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', fn (Blueprint $table) => $table->dropColumn('drive_media'));
    }
};
