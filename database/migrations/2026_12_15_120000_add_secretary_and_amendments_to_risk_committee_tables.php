<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One person writes down the Risk Committee's decision, so there is one conclusion:
 *   risk_committee_members.is_secretary  the committee secretary (one at a time; the HR Manager by default)
 *   risk_escalations.decision_history    the earlier versions of the decision note, kept when it is amended
 *   risk_escalations.amendment_reason    why the latest amendment was made
 * Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('risk_committee_members') && !Schema::hasColumn('risk_committee_members', 'is_secretary')) {
            Schema::table('risk_committee_members', function (Blueprint $table) {
                $table->boolean('is_secretary')->default(false);
            });
        }
        if (Schema::hasTable('risk_escalations')) {
            foreach (['decision_history', 'amendment_reason'] as $column) {
                if (!Schema::hasColumn('risk_escalations', $column)) {
                    Schema::table('risk_escalations', function (Blueprint $table) use ($column) {
                        $table->text($column)->nullable();
                    });
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('risk_committee_members', 'is_secretary')) {
            Schema::table('risk_committee_members', fn (Blueprint $table) => $table->dropColumn('is_secretary'));
        }
        foreach (['decision_history', 'amendment_reason'] as $column) {
            if (Schema::hasColumn('risk_escalations', $column)) {
                Schema::table('risk_escalations', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
