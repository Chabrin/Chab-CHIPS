<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Return due dates: the date a return was flagged paid, so the day it was paid can be set against its due date.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cb_returns_summary') && ! Schema::hasColumn('cb_returns_summary', 'paid_at')) {
            Schema::table('cb_returns_summary', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cb_returns_summary') && Schema::hasColumn('cb_returns_summary', 'paid_at')) {
            Schema::table('cb_returns_summary', function (Blueprint $table) {
                $table->dropColumn('paid_at');
            });
        }
    }
};
