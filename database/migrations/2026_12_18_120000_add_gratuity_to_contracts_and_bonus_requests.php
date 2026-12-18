<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gratuity. A contract can carry gratuity terms (whether it earns one, how it is worked out and the rate), and a bonus request can pay out the
 * gratuity owed on a contract.
 *
 * On the contract: gratuity_enabled, gratuity_basis (percent: a percentage of the basic pay earned during the contract; days: days of basic pay for
 * each year served) and gratuity_rate. On a bonus request: the contract it pays gratuity on, and a note of how the amount was worked out.
 * Nothing existing changes: every contract starts without gratuity. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sys_hr_employee_contracts')) {
            Schema::table('sys_hr_employee_contracts', function (Blueprint $table) {
                if (!Schema::hasColumn('sys_hr_employee_contracts', 'gratuity_enabled')) {
                    $table->boolean('gratuity_enabled')->default(false);
                }
                if (!Schema::hasColumn('sys_hr_employee_contracts', 'gratuity_basis')) {
                    $table->string('gratuity_basis', 10)->nullable();
                }
                if (!Schema::hasColumn('sys_hr_employee_contracts', 'gratuity_rate')) {
                    $table->decimal('gratuity_rate', 8, 2)->nullable();
                }
            });
        }

        if (Schema::hasTable('sys_hr_bonus_requests')) {
            Schema::table('sys_hr_bonus_requests', function (Blueprint $table) {
                if (!Schema::hasColumn('sys_hr_bonus_requests', 'contract_id')) {
                    $table->unsignedBigInteger('contract_id')->nullable()->index();
                }
                if (!Schema::hasColumn('sys_hr_bonus_requests', 'basis_note')) {
                    $table->text('basis_note')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sys_hr_bonus_requests')) {
            Schema::table('sys_hr_bonus_requests', function (Blueprint $table) {
                foreach (['contract_id', 'basis_note'] as $column) {
                    if (Schema::hasColumn('sys_hr_bonus_requests', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
        if (Schema::hasTable('sys_hr_employee_contracts')) {
            Schema::table('sys_hr_employee_contracts', function (Blueprint $table) {
                foreach (['gratuity_enabled', 'gratuity_basis', 'gratuity_rate'] as $column) {
                    if (Schema::hasColumn('sys_hr_employee_contracts', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
