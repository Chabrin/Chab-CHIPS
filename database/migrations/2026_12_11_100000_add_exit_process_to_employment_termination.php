<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The staff exit process (Human Resource > Employee Termination): start the exit with the last working day, clearance, the exit interview
 * or the reason it was skipped, then complete it. Adds the fields to the existing termination table and a history table. Nothing is deleted.
 *
 * Records already marked Confirmed (current_status_id 5) become completed exits; their last working day is taken from the staff record's
 * exit date when one was recorded there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hr_employment_termination', function (Blueprint $table) {
            $table->string('exit_status', 20)->default('open')->index();
            $table->date('notice_date')->nullable();
            $table->date('last_working_day')->nullable();
            $table->text('reason_details')->nullable();
            // Each contract's end date before the exit changed it, so cancelling the exit can put it back (JSON: contract id => date or null)
            $table->text('contract_ends_before')->nullable();
            $table->string('assets_status', 20)->nullable();
            $table->text('assets_notes')->nullable();
            $table->string('handover_status', 20)->nullable();
            $table->unsignedBigInteger('handover_staff_id')->nullable();
            $table->text('handover_notes')->nullable();
            $table->dateTime('clearance_done_at')->nullable();
            $table->unsignedBigInteger('clearance_done_by')->nullable();
            $table->text('interview_skipped_reason')->nullable();
            $table->dateTime('interview_skipped_at')->nullable();
            $table->unsignedBigInteger('interview_skipped_by')->nullable();
            $table->dateTime('login_blocked_at')->nullable();
            // The logins this exit switched off, so cancelling it switches back on only those (JSON list of user ids)
            $table->text('blocked_user_ids')->nullable();
            $table->dateTime('ready_notified_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->integer('staff_status_before')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->text('cancel_reason')->nullable();
        });

        Schema::create('hr_employment_termination_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('termination_id')->index();
            $table->unsignedBigInteger('staff_id')->nullable()->index();
            $table->string('type', 40);
            $table->text('summary');
            $table->text('data')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->dateTime('created_at')->nullable();
        });

        DB::table('hr_employment_termination')->where('current_status_id', 5)->update(['exit_status' => 'completed']);
        if (Schema::hasColumn('sys_staff', 'exit_date')) {
            $completed = DB::table('hr_employment_termination')->where('exit_status', 'completed')->whereNull('last_working_day')->whereNotNull('staff_id')->get(['id', 'staff_id']);
            foreach ($completed as $row) {
                $exitDate = DB::table('sys_staff')->where('id', $row->staff_id)->value('exit_date');
                if ($exitDate) {
                    DB::table('hr_employment_termination')->where('id', $row->id)->update(['last_working_day' => substr((string) $exitDate, 0, 10)]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_employment_termination_events');
        Schema::table('hr_employment_termination', function (Blueprint $table) {
            $table->dropIndex(['exit_status']);
            $table->dropColumn([
                'exit_status', 'notice_date', 'last_working_day', 'reason_details', 'contract_ends_before', 'assets_status', 'assets_notes',
                'handover_status', 'handover_staff_id', 'handover_notes', 'clearance_done_at', 'clearance_done_by', 'interview_skipped_reason',
                'interview_skipped_at', 'interview_skipped_by', 'login_blocked_at', 'blocked_user_ids', 'ready_notified_at', 'completed_at',
                'completed_by', 'staff_status_before', 'cancelled_at', 'cancelled_by', 'cancel_reason',
            ]);
        });
    }
};
