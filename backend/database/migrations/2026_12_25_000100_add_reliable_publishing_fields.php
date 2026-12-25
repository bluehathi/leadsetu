<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            // null | queued | publishing | retrying | needs_review | failed
            $table->string('publish_state', 20)->nullable()->index();
            $table->timestamp('publish_state_at')->nullable();
            $table->unsignedTinyInteger('publish_attempts')->default(0);
            $table->timestamp('next_publish_attempt_at')->nullable();
            $table->string('publish_privacy', 20)->nullable();
            $table->text('publish_last_error')->nullable();
            // Progress on the platform, so a retry resumes the same upload instead of starting another.
            $table->string('publish_stage', 20)->nullable();
            $table->text('publish_ref')->nullable();
            $table->timestamp('publish_ref_at')->nullable();
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            $table->text('connection_error')->nullable();
            $table->timestamp('connection_error_at')->nullable();
            $table->timestamp('connection_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('social_contents', function (Blueprint $table) {
            $table->dropIndex(['publish_state']);
            $table->dropColumn([
                'publish_state', 'publish_state_at', 'publish_attempts', 'next_publish_attempt_at',
                'publish_privacy', 'publish_last_error', 'publish_stage', 'publish_ref', 'publish_ref_at',
            ]);
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            $table->dropColumn(['connection_error', 'connection_error_at', 'connection_checked_at']);
        });
    }
};
