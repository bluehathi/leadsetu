<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // null = the platform did not report it, which is not the same as zero
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->unsignedBigInteger('reposts_count')->nullable();
            $table->unsignedBigInteger('saves_count')->nullable();
            $table->unsignedBigInteger('shares_count')->nullable();
        });
        Schema::table('social_post_snapshots', function (Blueprint $table) {
            $table->unsignedBigInteger('reposts')->nullable();
            $table->unsignedBigInteger('saves')->nullable();
            $table->unsignedBigInteger('shares')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', fn (Blueprint $table) => $table->dropColumn(['reposts_count', 'saves_count', 'shares_count']));
        Schema::table('social_post_snapshots', fn (Blueprint $table) => $table->dropColumn(['reposts', 'saves', 'shares']));
    }
};
