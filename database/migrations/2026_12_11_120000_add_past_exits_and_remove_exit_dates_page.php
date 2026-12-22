<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Exit dates now come only from the exit process (Human Resource > Employee Termination):
 *
 *   - an exit can be recorded for someone who had already left before the exit process existed (a "past exit"), saved as completed straight
 *     away; past_record marks those;
 *   - the Risk and Compliance "Exit Dates" page, where dates were typed in, is removed from the menu with the roles' access to it.
 *
 * Safe to run more than once.
 */
return new class extends Migration
{
    private const EXIT_DATES_URL = '/hr/risk-compliance/exits';

    public function up(): void
    {
        if (Schema::hasTable('hr_employment_termination') && !Schema::hasColumn('hr_employment_termination', 'past_record')) {
            Schema::table('hr_employment_termination', function (Blueprint $table) {
                $table->boolean('past_record')->default(false);
            });
        }

        if (Schema::hasTable('cb_sub_modules') && Schema::hasColumn('cb_sub_modules', 'sub_module_url')) {
            $pages = DB::table('cb_sub_modules')->where('sub_module_url', self::EXIT_DATES_URL)->pluck('id');
            if ($pages->isNotEmpty()) {
                if (Schema::hasTable('cb_sub_module_permissions')) {
                    DB::table('cb_sub_module_permissions')->whereIn('sub_module_id', $pages)->delete();
                }
                DB::table('cb_sub_modules')->whereIn('id', $pages)->delete();
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hr_employment_termination', 'past_record')) {
            Schema::table('hr_employment_termination', function (Blueprint $table) {
                $table->dropColumn('past_record');
            });
        }
        // The Exit Dates menu entry is not put back: its page and its code are gone.
    }
};
