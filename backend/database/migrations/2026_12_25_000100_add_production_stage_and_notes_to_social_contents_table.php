<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->string('production_stage', 20)->default('script')->after('status');
            $table->text('notes')->nullable()->after('description');
            $table->index(['workspace_id', 'production_stage'], 'social_contents_ws_prod_stage_idx');
        });

        // Existing scheduled/published items are already ready for/past publishing.
        DB::table('social_contents')
            ->whereIn('status', ['scheduled', 'published'])
            ->update(['production_stage' => 'ready']);
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropIndex('social_contents_ws_prod_stage_idx');
            $table->dropColumn(['production_stage', 'notes']);
        });
    }
};
