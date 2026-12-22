<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Performance\PerformanceMetrics;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables and people the Risk and Compliance tests need, in the SQLite test database. Today is 25 November 2026.
 *
 * Departments 1 Property Management and 2 Accounting & Finance; positions 5 "Operations & HR Manager" and 6 Field Officer.
 * Users 101 HR manager, 102 Director, 105 Accountant. addStaff() gives a complete record, so a test only sets what it is about.
 */
trait BuildsRiskTables
{
    /** @var array<int, array> the raw figures PerformanceMetrics::figures returns per staff id, when a test sets them */
    protected array $fakeFigures = [];

    protected function buildRiskTables(bool $withPlainLayoutRoleTable = false): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        if (!$withPlainLayoutRoleTable) {
            DB::purge('sqlite');
        }
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables

        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            foreach (['full_names', 'staff_number', 'hire_date', 'pin_number', 'nssf_number', 'nhif_number', 'national_id', 'passport', 'work_permit_number', 'disability', 'photo'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('current_status_id')->default(1);
            $t->integer('position_id')->nullable();
            $t->integer('department_id')->nullable();
            $t->date('work_permit_expiry')->nullable();
            $t->date('disability_exemption_expiry')->nullable();
            $t->boolean('is_helb_beneficiary')->nullable();
            $t->dateTime('helb_certificate_exception_at')->nullable();
        });
        Schema::create('sys_set_departments', function (Blueprint $t) { $t->id(); $t->string('department_name'); });
        Schema::create('sys_set_staff_positions', function (Blueprint $t) { $t->id(); $t->string('position_name')->nullable(); $t->integer('reports_to_id')->nullable(); });
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->integer('staff_id')->nullable();
            $t->dateTime('date_start')->nullable();
            $t->dateTime('date_end')->nullable();
            $t->integer('current_status_id')->default(5);
            $t->integer('position_id')->nullable();
            $t->integer('created_by')->nullable();
            $t->decimal('basic_salary', 12, 2)->default(0);
            $t->string('staff_number')->nullable();
            $t->integer('period_value')->nullable();
            $t->string('period_unit')->nullable();
            $t->integer('probation_months')->nullable();
            $t->date('probation_end')->nullable();
        });
        // Cost per hire works out gross salary from the contract and the items paid to all staff
        Schema::create('sys_hr_payroll_elements', function (Blueprint $t) {
            $t->id();
            $t->string('element_name')->nullable();
            $t->string('element_key')->nullable();
            $t->string('element_type');
            $t->integer('current_status_id')->default(5);
            $t->integer('formula_id')->default(1);
            $t->decimal('amount', 14, 4)->default(0);
            $t->string('recurrence')->default('recurring');
            $t->string('applies_to')->default('specific');
        });
        Schema::create('sys_hr_employee_contracts_279_repeat', function (Blueprint $t) {
            $t->id();
            $t->integer('parent_id');
            $t->integer('element_id');
            $t->integer('entry_type_id')->nullable();
            $t->decimal('amount', 14, 2)->default(0);
            $t->string('frequency')->default('monthly');
            $t->date('once_month')->nullable();
            $t->boolean('prorate')->nullable();
        });
        Schema::create('contract_element_exclusions', function (Blueprint $t) {
            $t->id();
            $t->integer('contract_id');
            $t->integer('element_id');
            $t->string('reason')->nullable();
            $t->integer('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('sys_hr_payroll_summary', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->date('period')->nullable();
            $t->decimal('total_earnings', 14, 2)->default(0);
            $t->decimal('nssf', 14, 2)->default(0);
            $t->decimal('housing_levy', 14, 2)->default(0);
        });
        // What the Returns module records: the commission of each return, in the month it covers
        Schema::create('cb_returns_summary', function (Blueprint $t) {
            $t->id();
            $t->string('return_type')->nullable();
            $t->integer('year');
            $t->integer('month');
            $t->decimal('commission_amount', 14, 2)->default(0);
            $t->integer('paid_status')->default(0);
            $t->integer('approved_status')->default(0);
        });
        Schema::create('josya_users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->integer('block')->default(0);
            $t->integer('activation')->default(1);
            $t->integer('staff_id')->nullable();
        });
        Schema::create('sys_user_staff_links', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->integer('staff_id'); });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        if (!Schema::hasTable('cb_role_user')) {
            Schema::create('cb_role_user', function (Blueprint $t) { $t->integer('user_id'); $t->integer('role_id'); $t->string('user_type')->nullable(); });
        } else {
            Schema::table('cb_role_user', function (Blueprint $t) { $t->string('user_type')->nullable(); });
        }
        Schema::create('document_types', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('employee_documents', function (Blueprint $t) {
            $t->id();
            $t->integer('employee_id');
            $t->integer('contract_id')->nullable();
            $t->integer('document_type_id');
            $t->string('title')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->integer('file_size')->nullable();
            $t->string('mime_type')->nullable();
            $t->integer('uploaded_by')->nullable();
            $t->timestamps();
        });
        Schema::create('sys_hr_employees_attendance', function (Blueprint $t) { $t->id(); $t->string('employee_id'); });
        Schema::create('sys_hr_employees_attendance_255_repeat', function (Blueprint $t) {
            $t->id();
            $t->integer('parent_id');
            $t->dateTime('date')->nullable();
            $t->string('time_in')->nullable();
            $t->string('time_out')->nullable();
            $t->decimal('hours', 6, 2)->nullable();
        });
        (require database_path('migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_11_25_100000_create_probation_review_tables.php'))->up();
        (require database_path('migrations/2026_11_26_100000_create_risk_compliance_tables.php'))->up();

        DB::table('sys_set_departments')->insert([['id' => 1, 'department_name' => 'Property Management'], ['id' => 2, 'department_name' => 'Accounting & Finance']]);
        DB::table('sys_set_staff_positions')->insert([['id' => 5, 'position_name' => 'Operations & HR Manager'], ['id' => 6, 'position_name' => 'Field Officer']]);
        DB::table('document_types')->insert(['id' => 99, 'name' => 'HELB Compliance Certificate']);
        DB::table('josya_users')->insert([['id' => 101, 'name' => 'Hannah HR'], ['id' => 102, 'name' => 'Daniel Director'], ['id' => 105, 'name' => 'Alice Accountant']]);
        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'directors'], ['id' => 3, 'name' => 'accountant']]);
        DB::table('cb_role_user')->insert([
            ['user_id' => 101, 'role_id' => 1, 'user_type' => User::class], ['user_id' => 102, 'role_id' => 2, 'user_type' => User::class], ['user_id' => 105, 'role_id' => 3, 'user_type' => User::class],
        ]);
    }

    protected function clock(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'Africa/Nairobi'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($date, 'Africa/Nairobi'));
    }

    protected function clearClock(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    /** A complete staff record unless the test says otherwise. */
    protected function addStaff(array $attributes = []): int
    {
        static $n = 0;
        $n++;

        return DB::table('sys_staff')->insertGetId($attributes + [
            'full_names' => 'STAFF ' . $n, 'staff_number' => 'S-' . str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'hire_date' => '2020-01-01', 'pin_number' => 'A' . $n, 'nssf_number' => 'N' . $n,
            'nhif_number' => 'H' . $n, 'national_id' => '1000' . $n, 'current_status_id' => 1, 'position_id' => 6, 'department_id' => 1, 'helb_certificate_exception_at' => '2026-01-01 00:00:00',
        ]);
    }

    protected function addContract(int $staffId, float $basic = 100000, array $over = []): int
    {
        return DB::table('sys_hr_employee_contracts')->insertGetId($over + [
            'staff_id' => $staffId, 'date_start' => '2020-01-01 00:00:00', 'current_status_id' => 5, 'basic_salary' => $basic,
        ]);
    }

    /** What PerformanceMetrics::figures answers: the attendance and leave figures per staff id, or an empty person when a test gives none. */
    protected function fakePerformanceFigures(array $byStaff = []): void
    {
        $this->fakeFigures = $byStaff;
        $this->mock(PerformanceMetrics::class, function ($mock) {
            $mock->shouldReceive('figures')->andReturnUsing(fn ($staff) => $this->fakeFigures[$staff->id] ?? [
                'scheduled_days' => 0.0, 'normal_hours' => 0.0, 'has_attendance' => false, 'absent_days' => 0.0, 'worked_hours' => 0.0, 'leave_allocated' => null, 'leave_taken' => 0.0,
            ]);
        });
    }
}
