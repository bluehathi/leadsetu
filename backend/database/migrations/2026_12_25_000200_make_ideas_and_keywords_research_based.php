<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_keywords', function (Blueprint $table) {
            $table->unsignedInteger('search_volume')->nullable()->default(null)->change();
            $table->unsignedTinyInteger('competition_score')->nullable()->default(null)->change();
            $table->unsignedTinyInteger('overall_score')->nullable()->default(null)->change();
            $table->string('trend', 20)->nullable()->default(null)->change();
            $table->string('source', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('researched_at')->nullable();
        });

        Schema::table('social_ideas', function (Blueprint $table) {
            $table->unsignedTinyInteger('predicted_score')->nullable()->default(null)->change();
            $table->string('target_keyword', 120)->nullable();
            $table->text('rationale')->nullable();
            $table->string('source', 100)->nullable();
        });

        // Every number stored so far was computed from a hash or a fixed template, not measured.
        // Keep the keywords and ideas themselves.
        DB::table('social_keywords')->update([
            'search_volume' => null, 'competition_score' => null, 'overall_score' => null, 'trend' => null, 'related_tags' => null,
        ]);
        DB::table('social_ideas')->update(['predicted_score' => null, 'source' => 'template']);
    }

    /** The metric columns stay nullable: the removed numbers cannot be restored. */
    public function down(): void
    {
        Schema::table('social_keywords', fn (Blueprint $table) => $table->dropColumn(['source', 'notes', 'researched_at']));
        Schema::table('social_ideas', fn (Blueprint $table) => $table->dropColumn(['target_keyword', 'rationale', 'source']));
    }
};
