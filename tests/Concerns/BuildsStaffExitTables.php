<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables and people the staff exit tests need, with only the columns they use.
 *
 * Staff 10 (Field Officer, hired 2020-03-01, basic 30,000, open-ended contract 100) is the one leaving; 11 is a colleague, 60 the HR manager,
 * 70 the accountant and 80 a director. Every one of them has a login with the id 1000 plus the staff id. Payroll months: November 2026
 * (period 1) and December 2026 (period 2), each from the 1st to the last day.
 */
trait BuildsStaffExitTables
{
    protected const NOVEMBER = 1;
    protected const DECEMBER = 2;

    /** @param bool $withRoleUser false when the plain page layout already made cb_role_user */
    protected function buildStaffExitTables(bool $withRoleUser = true): void
    {
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            $t->string('staff_number')->nullable();
            $t->string('full_names')->nullable();
            $t->integer('position_id')->nullable();
            $t->integer('department_id')->nullable();
            $t->integer('current_status_id')->default(1);
            $t->string('hire_date')->nullable();
            $t->date('exit_date')->nullable();
            $t->string('exit_type')->nullable();
            $t->string('exit_reason')->nullable();
            $t->boolean('exit_date_estimated')->default(false);
            $t->string('kins_names')->nullable();
            $t->string('kins_relationship')->nullable();
            $t->string('kins_mobile_number')->nullable();
            $t->string('email_address')->nullable();
            $t->string('personal_email')->nullable();
        });
        Schema::create('sys_set_staff_positions', function (Blueprint $t) {
            $t->id();
            $t->string('position_name');
            $t->integer('department_id')->nullable();
            $t->integer('reports_to_id')->nullable();
        });
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->integer('staff_id')->nullable();
            $t->string('staff_number')->nullable();
            $t->dateTime('date_start')->nullable();
            $t->dateTime('date_end')->nullable();
            $t->integer('current_status_id')->default(5);
            $t->integer('position_id')->nullable();
            $t->decimal('basic_salary', 12, 2)->nullable();
            $t->integer('created_by')->nullable();
            $t->integer('probation_months')->nullable();
            $t->date('probation_end')->nullable();
        });
        Schema::create('hr_employment_termination', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->integer('staff_id')->nullable();
            $t->integer('contract_id')->nullable();
            $t->decimal('years_served', 8, 2)->nullable();
            $t->decimal('pay_per_year', 14, 2)->nullable();
            $t->decimal('severerance_payment', 14, 2)->nullable();
            $t->string('termination_reason_id')->nullable();
            $t->string('documents')->nullable();
            $t->integer('current_status_id')->nullable();
            $t->integer('created_by_id')->nullable();
            $t->unsignedBigInteger('discipline_case_id')->nullable();
            $t->unsignedBigInteger('discipline_outcome_id')->nullable();
        });
        Schema::create('hr_employment_termination_repeat_documents', function (Blueprint $t) {
            $t->id();
            $t->integer('parent_id');
            $t->string('documents')->nullable();
            $t->string('params')->nullable();
            $t->timestamps();
        });
        Schema::create('hr_employment_termination_305_repeat', function (Blueprint $t) {
            $t->id();
            $t->integer('parent_id');
            $t->integer('element_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
        });
        (require database_path('migrations/2026_07_24_000009_create_hr_exit_interviews_and_final_dues_tables.php'))->up();
        (require database_path('migrations/2026_12_11_100000_add_exit_process_to_employment_termination.php'))->up();
        (require database_path('migrations/2026_12_11_120000_add_past_exits_and_remove_exit_dates_page.php'))->up();
        (require database_path('migrations/2026_12_14_100000_create_exit_final_dues_tables.php'))->up();

        Schema::create('josya_users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->integer('block')->default(0);
            $t->integer('activation')->default(1);
            $t->integer('staff_id')->nullable();
            $t->rememberToken();
        });
        Schema::create('sys_user_staff_links', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->integer('staff_id');
        });
        Schema::create('cb_roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('display_name')->nullable();
            $t->string('description')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('display_name')->nullable();
            $t->string('description')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_permission_role', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('role_id');
        });
        Schema::create('cb_permission_user', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('user_id');
            $t->string('user_type');
        });
        if ($withRoleUser) {
            Schema::create('cb_role_user', function (Blueprint $t) {
                $t->integer('role_id');
                $t->integer('user_id');
                $t->string('user_type');
            });
        }
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->string('type')->nullable();
            $t->string('notifiable_type');
            $t->integer('notifiable_id');
            $t->text('data')->nullable();
            $t->string('title')->nullable();
            $t->text('message')->nullable();
            $t->string('action_url')->nullable();
            $t->dateTime('read_at')->nullable();
            $t->timestamps();
        });
        Schema::create('sys_hr_payroll_periods', function (Blueprint $t) {
            $t->id();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->integer('current_status_id')->default(5);
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->integer('period_id');
            $t->string('status')->default('draft');
        });
        Schema::create('sys_hr_payroll_summary', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->integer('period_id')->nullable();
            $t->dateTime('period')->nullable();
            $t->decimal('total_earnings', 14, 2)->default(0);
            $t->decimal('net_pay', 14, 2)->default(0);
        });
        Schema::create('sys_helb_deductions', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->decimal('loan_balance', 12, 2)->default(0);
            $t->decimal('monthly_deduction', 12, 2)->default(0);
            $t->integer('current_status_id')->default(5);
            $t->integer('cleared')->default(0);
            $t->integer('suspended')->default(0);
        });
        Schema::create('sys_hr_leave_types', function (Blueprint $t) {
            $t->id();
            $t->string('type_name');
        });
        Schema::create('sys_hr_leave_requests', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->integer('leave_type_id')->nullable();
            $t->dateTime('start_date');
            $t->dateTime('end_date');
            $t->decimal('days', 6, 2)->default(0);
            $t->decimal('recalled_days', 6, 2)->nullable();
            $t->integer('current_status_id')->default(1);
            $t->integer('handover_staff_id')->nullable();
        });
        (require database_path('migrations/2026_11_20_100000_create_scheduled_deduction_tables.php'))->up();
        (require database_path('migrations/2026_12_09_100000_create_salary_advance_tables.php'))->up();

        $this->seedStaffExitPeople($withRoleUser);
    }

    private function seedStaffExitPeople(bool $withRoleUser): void
    {
        DB::table('sys_set_staff_positions')->insert([
            ['id' => 1, 'position_name' => 'Field Officer'], ['id' => 2, 'position_name' => 'HR Manager'], ['id' => 3, 'position_name' => 'Accountant'],
        ]);
        $people = [10 => [1, '2020-03-01'], 11 => [1, '2021-01-10'], 60 => [2, '2019-01-01'], 70 => [3, '2019-01-01'], 80 => [null, '2015-01-01']];
        foreach ($people as $staffId => [$position, $hired]) {
            DB::table('sys_staff')->insert(['id' => $staffId, 'staff_number' => 'E-' . $staffId, 'full_names' => 'Person ' . $staffId, 'position_id' => $position,
                'department_id' => 1, 'current_status_id' => 1, 'hire_date' => $hired]);
            DB::table('josya_users')->insert(['id' => 1000 + $staffId, 'name' => 'User ' . $staffId, 'staff_id' => $staffId]);
            DB::table('sys_user_staff_links')->insert(['user_id' => 1000 + $staffId, 'staff_id' => $staffId]);
        }
        DB::table('sys_hr_employee_contracts')->insert([
            ['id' => 100, 'staff_id' => 10, 'staff_number' => 'E-10', 'date_start' => '2020-03-01 00:00:00', 'date_end' => null, 'current_status_id' => 5, 'position_id' => 1, 'basic_salary' => 30000],
            ['id' => 110, 'staff_id' => 11, 'staff_number' => 'E-11', 'date_start' => '2021-01-10 00:00:00', 'date_end' => null, 'current_status_id' => 5, 'position_id' => 1, 'basic_salary' => 28000],
        ]);
        DB::table('sys_hr_payroll_periods')->insert([
            ['id' => self::NOVEMBER, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30'],
            ['id' => self::DECEMBER, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31'],
        ]);
        DB::table('sys_hr_leave_types')->insert([['id' => 1, 'type_name' => 'Annual Leave'], ['id' => 2, 'type_name' => 'Sick Leave']]);

        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'accountant'], ['id' => 3, 'name' => 'directors']]);
        if ($withRoleUser) {
            DB::table('cb_role_user')->insert([
                ['role_id' => 1, 'user_id' => 1060, 'user_type' => User::class],
                ['role_id' => 2, 'user_id' => 1070, 'user_type' => User::class],
                ['role_id' => 3, 'user_id' => 1080, 'user_type' => User::class],
            ]);
        }
    }

    /** The final dues of an exit are worked out, sent by HR (60) and approved by the accountant (70): the last thing an exit needs before it can be completed. */
    protected function approveDues(\App\Models\EmployeeTermination $exit): \App\Models\ExitDues
    {
        $service = app(\App\Services\Exits\FinalDues::class);
        $dues = $service->prepare($exit->fresh(['staff', 'contract']), 1060);
        $dues = $service->submit($dues, 1060);

        return $service->approve($dues, User::findOrFail(1070), null);
    }

    /** The payroll of a month has been approved. */
    protected function approvePayroll(int $periodId, string $status = 'approved'): void
    {
        DB::table('payroll_runs')->insert(['period_id' => $periodId, 'status' => $status]);
    }

    protected function login(int $staffId): User
    {
        return User::findOrFail(1000 + $staffId);
    }
}
