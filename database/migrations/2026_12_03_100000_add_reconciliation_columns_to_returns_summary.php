<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A return can be reconciled after its final approval and before its voucher: the expenses posted to the client account
 * since it was generated are added to it (see ReturnReconciliationService). These columns record who did it, when, and
 * how much was added. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cb_returns_summary')) {
            return;
        }

        Schema::table('cb_returns_summary', function (Blueprint $table) {
            if (!Schema::hasColumn('cb_returns_summary', 'reconciled_by')) {
                $table->string('reconciled_by', 255)->nullable();
            }
            if (!Schema::hasColumn('cb_returns_summary', 'reconciled_at')) {
                $table->timestamp('reconciled_at')->nullable();
            }
            if (!Schema::hasColumn('cb_returns_summary', 'reconciled_total')) {
                $table->decimal('reconciled_total', 18, 2)->default(0);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cb_returns_summary')) {
            return;
        }

        Schema::table('cb_returns_summary', function (Blueprint $table) {
            foreach (['reconciled_by', 'reconciled_at', 'reconciled_total'] as $column) {
                if (Schema::hasColumn('cb_returns_summary', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
