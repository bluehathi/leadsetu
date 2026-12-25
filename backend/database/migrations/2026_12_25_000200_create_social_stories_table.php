<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_stories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('social_brand_id')->constrained('social_brands')->cascadeOnDelete();
            $table->string('title');
            $table->string('drive_folder_id')->nullable();
            $table->string('production_stage', 30)->default('script');
            $table->timestamp('script_approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->string('series', 120)->nullable();
            $table->json('labels')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'social_brand_id']);
            $table->index(['workspace_id', 'production_stage']);
            $table->index(['workspace_id', 'series']);
            $table->index(['workspace_id', 'drive_folder_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_stories');
    }
};
