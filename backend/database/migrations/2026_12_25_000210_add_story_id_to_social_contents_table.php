<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->foreignId('story_id')
                ->nullable()
                ->after('social_account_id')
                ->constrained('social_stories')
                ->nullOnDelete();
            $table->index(['workspace_id', 'story_id']);
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'story_id']);
            $table->dropConstrainedForeignId('story_id');
        });
    }
};
