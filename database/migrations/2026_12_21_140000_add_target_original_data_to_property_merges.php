<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cb_property_merges', function (Blueprint $table) {
            $table->json('target_original_data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cb_property_merges', function (Blueprint $table) {
            $table->dropColumn('target_original_data');
        });
    }
};
