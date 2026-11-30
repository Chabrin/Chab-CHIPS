<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Risk and Compliance (HR METRICS document).
 *
 * - risk_metric_targets: the numbers a metric is judged against, only where HR changed them from the document's own. A metric with no row uses
 *   the document's numbers (App\Services\Risk\RiskMetricDefinitions).
 * - risk_target_changes: who changed which target, when, from what to what.
 * - risk_finance_inputs: the figures that come from accounts, entered once a month (revenue, expenses, premiums, training and recruitment costs).
 * - risk_metric_snapshots: each metric's figure for a whole month, saved so a past month does not change when records are edited later.
 * - sys_staff.exit_date / exit_type / exit_reason / exit_date_estimated: when and how someone left, and whether the date is still a proposal. Where it is not recorded, the metrics estimate the date from the
 *   last payslip and say so.
 *
 * Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('risk_metric_targets')) {
            Schema::create('risk_metric_targets', function (Blueprint $table) {
                $table->id();
                $table->string('metric_key', 60)->unique();
                $table->decimal('green_low', 14, 4)->nullable();
                $table->decimal('green_high', 14, 4)->nullable();
                $table->decimal('red_low', 14, 4)->nullable();
                $table->decimal('red_high', 14, 4)->nullable();
                $table->decimal('team_red_high', 14, 4)->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('risk_target_changes')) {
            Schema::create('risk_target_changes', function (Blueprint $table) {
                $table->id();
                $table->string('metric_key', 60)->index();
                $table->string('field', 30);
                $table->string('old_value', 40)->nullable();
                $table->string('new_value', 40)->nullable();
                $table->unsignedBigInteger('changed_by')->nullable();
                $table->dateTime('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('risk_finance_inputs')) {
            Schema::create('risk_finance_inputs', function (Blueprint $table) {
                $table->id();
                $table->date('month')->unique();
                $table->decimal('gross_revenue', 16, 2)->nullable();
                $table->decimal('total_operating_expenses', 16, 2)->nullable();
                $table->decimal('hr_operating_expenses', 16, 2)->nullable();
                $table->decimal('human_capital_expenses', 16, 2)->nullable();
                $table->decimal('health_insurance_premiums', 16, 2)->nullable();
                $table->decimal('wiba_premiums', 16, 2)->nullable();
                $table->unsignedInteger('employees_covered')->nullable();
                $table->decimal('training_costs', 16, 2)->nullable();
                $table->decimal('training_benefits', 16, 2)->nullable();
                $table->decimal('recruitment_internal', 16, 2)->nullable();
                $table->decimal('recruitment_external', 16, 2)->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('entered_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('risk_metric_snapshots')) {
            Schema::create('risk_metric_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('period', 7);
                $table->string('metric_key', 60);
                $table->decimal('value', 18, 4)->nullable();
                $table->string('status', 10);
                $table->text('detail')->nullable();
                $table->dateTime('taken_at')->nullable();
                $table->unique(['period', 'metric_key']);
            });
        }

        if (Schema::hasTable('sys_staff')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                if (!Schema::hasColumn('sys_staff', 'exit_date')) {
                    $table->date('exit_date')->nullable();
                }
                if (!Schema::hasColumn('sys_staff', 'exit_type')) {
                    $table->string('exit_type', 20)->nullable();
                }
                if (!Schema::hasColumn('sys_staff', 'exit_reason')) {
                    $table->string('exit_reason', 255)->nullable();
                }
                // True while the exit date is a proposed one (from the last payslip or contract) that HR has not confirmed
                if (!Schema::hasColumn('sys_staff', 'exit_date_estimated')) {
                    $table->boolean('exit_date_estimated')->default(false);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('risk_metric_snapshots');
        Schema::dropIfExists('risk_finance_inputs');
        Schema::dropIfExists('risk_target_changes');
        Schema::dropIfExists('risk_metric_targets');
        if (Schema::hasTable('sys_staff')) {
            Schema::table('sys_staff', function (Blueprint $table) {
                foreach (['exit_date_estimated', 'exit_reason', 'exit_type', 'exit_date'] as $column) {
                    if (Schema::hasColumn('sys_staff', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
