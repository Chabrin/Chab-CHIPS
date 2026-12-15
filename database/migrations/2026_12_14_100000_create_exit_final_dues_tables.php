<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Final dues of a staff exit (part 2 of the exit process): what is owed to the person and what they owe, line by line, worked out by the
 * system, adjusted by HR with a reason, approved by the accountant before the exit can be completed, then recorded as paid.
 *
 * hr_exit_dues is one record per exit; hr_exit_dues_lines are its lines. The old hr_final_dues table (a form typed in by hand) is left as it is.
 * Safe to run more than once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hr_exit_dues')) {
            Schema::create('hr_exit_dues', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('termination_id')->index();
                $table->unsignedBigInteger('staff_id')->nullable()->index();
                // draft (with HR), with_accountant, approved, paid, cancelled (the exit was cancelled)
                $table->string('status', 20)->default('draft')->index();
                // The pay the daily rate comes from: the monthly basic of the contract the exit is about, divided by the divisor
                $table->decimal('basic_salary', 14, 2)->nullable();
                $table->unsignedSmallInteger('days_divisor')->default(30);
                $table->decimal('daily_rate', 14, 2)->nullable();
                // The exit details the figures were worked out from: if they change afterwards the figures are out of date and must be worked out again
                $table->date('for_last_day')->nullable();
                $table->unsignedSmallInteger('for_way')->nullable();
                $table->date('for_notice')->nullable();
                // Who receives it when it is not the person (a death: the next of kin)
                $table->text('payee_note')->nullable();
                $table->unsignedBigInteger('prepared_by')->nullable();
                $table->dateTime('prepared_at')->nullable();
                $table->unsignedBigInteger('submitted_by')->nullable();
                $table->dateTime('submitted_at')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->dateTime('approved_at')->nullable();
                $table->text('approval_note')->nullable();
                $table->unsignedBigInteger('returned_by')->nullable();
                $table->dateTime('returned_at')->nullable();
                $table->text('returned_reason')->nullable();
                $table->unsignedBigInteger('paid_by')->nullable();
                $table->dateTime('paid_at')->nullable();
                $table->date('payment_date')->nullable();
                $table->string('payment_reference')->nullable();
                // What the lines add up to, kept with the record
                $table->decimal('total_earnings', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->decimal('net_amount', 14, 2)->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('hr_exit_dues_lines')) {
            Schema::create('hr_exit_dues_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('dues_id')->index();
                $table->string('line_key', 40);
                // earning (owed to them) or deduction (owed by them)
                $table->string('direction', 10);
                $table->string('label');
                // What the system worked out (null for a line only HR can fill in), what the line is now, and how the system worked it out
                $table->decimal('system_amount', 14, 2)->nullable();
                $table->decimal('amount', 14, 2)->default(0);
                $table->text('basis')->nullable();
                // Why HR changed the system's figure, and the description of a line HR filled in
                $table->text('reason')->nullable();
                $table->text('note')->nullable();
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_exit_dues_lines');
        Schema::dropIfExists('hr_exit_dues');
    }
};
