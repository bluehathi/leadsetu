<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_brands', function (Blueprint $table) {
            $table->boolean('made_for_kids')->default(false)->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('social_brands', function (Blueprint $table) {
            $table->dropColumn('made_for_kids');
        });
    }
};
