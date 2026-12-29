<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The notice to clear (Human Resource > Employee Termination): for a way of leaving such as Absconded, the person is told in writing to come
 * and clear within 14 days. This adds what the exit keeps about that notice, and the switch on each way of leaving that says whether it sends one.
 *
 * Absconded is the one built-in way that sends a notice; HR can switch it on or off for any way under Ways of leaving. Switching it on for
 * Absconded happens only the first time this runs, so running it again never undoes what HR chose. Nothing is deleted. Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hr_exit_ways') && ! Schema::hasColumn('hr_exit_ways', 'sends_clearance_notice')) {
            Schema::table('hr_exit_ways', function (Blueprint $table) {
                $table->boolean('sends_clearance_notice')->default(false);
            });
            DB::table('hr_exit_ways')->where('key', 'absconded')->where('is_builtin', true)->update(['sends_clearance_notice' => true]);
        }

        if (Schema::hasTable('hr_employment_termination') && ! Schema::hasColumn('hr_employment_termination', 'clearance_notice_status')) {
            Schema::table('hr_employment_termination', function (Blueprint $table) {
                $table->string('clearance_notice_via', 10)->nullable();          // email, or other (given by phone, by hand...)
                $table->string('clearance_notice_status', 12)->nullable();       // sending, sent or failed
                $table->text('clearance_notice_to')->nullable();                 // the addresses it was emailed to (JSON list)
                $table->text('clearance_notice_note')->nullable();               // how it was given, when it was not emailed
                $table->dateTime('clearance_notice_sent_at')->nullable();        // when it went out, or the day it was given
                $table->date('clearance_notice_due')->nullable();                // the last day the person has to clear
                $table->unsignedBigInteger('clearance_notice_by')->nullable();   // who gave it
                $table->dateTime('clearance_notice_reminded_at')->nullable();    // HR was told the days are nearly up
                $table->dateTime('clearance_notice_lapsed_at')->nullable();      // HR was told the days are over
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('hr_employment_termination', 'clearance_notice_status')) {
            Schema::table('hr_employment_termination', function (Blueprint $table) {
                $table->dropColumn([
                    'clearance_notice_via', 'clearance_notice_status', 'clearance_notice_to', 'clearance_notice_note', 'clearance_notice_sent_at',
                    'clearance_notice_due', 'clearance_notice_by', 'clearance_notice_reminded_at', 'clearance_notice_lapsed_at',
                ]);
            });
        }
        if (Schema::hasColumn('hr_exit_ways', 'sends_clearance_notice')) {
            Schema::table('hr_exit_ways', function (Blueprint $table) {
                $table->dropColumn('sends_clearance_notice');
            });
        }
    }
};
