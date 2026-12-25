<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('video_retention', function (Blueprint $table) {
            // Instagram has no API for the retention graph, so it is copied from a screenshot: [{second, percent}]
            $table->json('curve')->nullable();
            $table->timestamp('curve_saved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('video_retention', fn (Blueprint $table) => $table->dropColumn(['curve', 'curve_saved_at']));
    }
};
