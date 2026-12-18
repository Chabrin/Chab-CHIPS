<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonus requests: HR asks for a bonus for a staff member for one payroll month, a second person approves it, and on approval the amount is
 * added to that month's one-time items so payroll pays it with the salary.
 *
 * Three tables: the requests, what was done to each (history), and the few settings HR can change (the share of basic pay each performance
 * level earns, and an optional cap). Safe to run again. Nothing here touches the payroll tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sys_hr_bonus_requests')) {
            Schema::create('sys_hr_bonus_requests', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('staff_id')->index();
                // The payroll month it is paid in: the period on the calendar, and the first day of its month
                $table->unsignedBigInteger('period_id')->index();
                $table->date('payroll_month')->index();
                // The one-time earning it is paid as
                $table->unsignedBigInteger('element_id');
                // fixed (HR types the amount), percent (a share of basic pay) or review (the share set for the level of a finalised performance review)
                $table->string('basis', 10)->default('fixed');
                $table->decimal('percent', 8, 2)->nullable();
                // The basic pay the percent was worked out from, kept for the record
                $table->decimal('basic_salary', 12, 2)->nullable();
                $table->unsignedBigInteger('review_id')->nullable()->index();
                $table->string('level_key', 20)->nullable();
                $table->decimal('amount', 12, 2);
                $table->text('reason');
                // with_approver, approved, rejected, cancelled
                $table->string('status', 20)->default('with_approver')->index();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->text('approver_note')->nullable();
                $table->unsignedBigInteger('rejected_by')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->text('rejected_reason')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                // The one-time item added to the month's payroll when it was approved
                $table->unsignedBigInteger('period_item_id')->nullable()->index();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sys_hr_bonus_request_events')) {
            Schema::create('sys_hr_bonus_request_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('request_id')->index();
                $table->string('event', 30);
                $table->text('reason')->nullable();
                $table->text('details')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (!Schema::hasTable('sys_hr_bonus_settings')) {
            Schema::create('sys_hr_bonus_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->string('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_hr_bonus_settings');
        Schema::dropIfExists('sys_hr_bonus_request_events');
        Schema::dropIfExists('sys_hr_bonus_requests');
    }
};
