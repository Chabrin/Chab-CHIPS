<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salary advances ("My Salary Advancements"): a staff member asks for part of their pay early, it is approved by their supervisor (or a
 * reliever), HR and the accountant, and once the accountant has paid it, payroll takes it back as a one-month deduction.
 *
 * Four tables: the requests, what was done to each (history), the emergency overrides HR granted on them, and the few settings HR can change.
 * Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sys_hr_salary_advances')) {
            Schema::create('sys_hr_salary_advances', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('staff_id')->index();
                // The payroll month the advance comes out of: the first day of the month, and the period that month is on the calendar
                $table->date('payroll_month')->index();
                $table->unsignedBigInteger('period_id')->nullable()->index();
                $table->decimal('amount', 12, 2);
                // What HR approved, when it is less than was asked for
                $table->decimal('approved_amount', 12, 2)->nullable();
                $table->text('reason');
                $table->boolean('is_emergency')->default(false);
                $table->text('emergency_reason')->nullable();
                // The rules this request breaks and HR must override to approve it: date, company_limit, second_advance, after_payroll
                $table->text('needs_overrides')->nullable();
                // with_supervisor, with_hr, with_accountant, paid, rejected, cancelled
                $table->string('status', 20)->default('with_supervisor')->index();
                $table->unsignedBigInteger('applied_by')->nullable();
                $table->timestamp('declaration_at')->nullable();
                // The figures the limit was worked out from when the request was made, kept for the record
                $table->text('limit_snapshot')->nullable();
                $table->unsignedBigInteger('supervisor_by')->nullable();
                $table->timestamp('supervisor_at')->nullable();
                $table->text('supervisor_note')->nullable();
                $table->unsignedBigInteger('hr_by')->nullable();
                $table->timestamp('hr_at')->nullable();
                $table->text('hr_note')->nullable();
                $table->unsignedBigInteger('paid_by')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->date('payment_date')->nullable();
                $table->string('payment_reference')->nullable();
                $table->unsignedBigInteger('rejected_by')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->string('rejected_stage', 20)->nullable();
                $table->text('rejected_reason')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                // The month payroll takes it back (the payroll month, or the month after when it was paid after payroll) and the deduction made for it
                $table->date('recover_month')->nullable();
                $table->unsignedBigInteger('scheduled_deduction_id')->nullable()->index();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sys_hr_salary_advance_events')) {
            Schema::create('sys_hr_salary_advance_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('advance_id')->index();
                $table->string('event', 30);
                $table->text('reason')->nullable();
                $table->text('details')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('sys_hr_salary_advance_overrides')) {
            Schema::create('sys_hr_salary_advance_overrides', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('advance_id')->index();
                $table->string('rule', 30);
                $table->text('reason');
                $table->unsignedBigInteger('granted_by')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('sys_hr_salary_advance_settings')) {
            Schema::create('sys_hr_salary_advance_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->string('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_hr_salary_advance_settings');
        Schema::dropIfExists('sys_hr_salary_advance_overrides');
        Schema::dropIfExists('sys_hr_salary_advance_events');
        Schema::dropIfExists('sys_hr_salary_advances');
    }
};
