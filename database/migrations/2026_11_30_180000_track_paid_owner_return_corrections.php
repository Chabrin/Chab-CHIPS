<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cb_returns_summary', function (Blueprint $table) {
            $table->boolean('paid_owner_correction_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('cb_returns_summary', function (Blueprint $table) {
            $table->dropColumn('paid_owner_correction_pending');
        });
    }
};
