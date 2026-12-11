<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->boolean('is_trial_reel')->default(false)->after('contains_ai_content');
            $table->string('trial_graduation_strategy', 30)->default('SS_PERFORMANCE')->after('is_trial_reel');
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropColumn(['is_trial_reel', 'trial_graduation_strategy']);
        });
    }
};
