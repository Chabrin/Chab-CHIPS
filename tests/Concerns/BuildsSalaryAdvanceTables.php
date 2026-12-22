<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Services\SalaryAdvances\AdvanceLimits;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables, people and permissions the salary advance tests need, with only the columns they use.
 *
 * Org (reports to): Field Officer -> Senior Officer -> Zone Manager. Staff 10 and 11 are field officers, 20 the senior officer (their
 * supervisor), 30 the zone manager, 60 an HR manager, 70 the accountant, 80 a director and 90 a second HR manager. Every one of them has a
 * login with the id 1000 plus the staff id. The month is December 2026, on the calendar from the 1st to the 31st.
 */
trait BuildsSalaryAdvanceTables
{
    protected const POS_FIELD = 1;
    protected const POS_SENIOR = 2;
    protected const POS_ZONE = 3;
    protected const POS_HR = 4;
    protected const POS_ACCOUNTANT = 5;

    protected const ROLE_HR = 1;
    protected const ROLE_ACCOUNTANT = 2;
    protected const ROLE_DIRECTORS = 3;
    protected const ROLE_STAFF = 4;

    protected const PERIOD = 1;

    /** @param bool $withRoles false when something else (the plain page layout) already made the role tables */
    protected function buildSalaryAdvanceTables(bool $withRoles = true): void
    {
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            $t->string('staff_number')->nullable();
            $t->string('full_names')->nullable();
            $t->integer('position_id')->nullable();
            $t->integer('department_id')->nullable();
            $t->integer('current_status_id')->default(1);
        });
        Schema::create('sys_set_staff_positions', function (Blueprint $t) {
            $t->id();
            $t->string('position_name');
            $t->integer('reports_to_id')->nullable();
        });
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
        if ($withRoles) {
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
        Schema::create('sys_hr_leave_requests', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->dateTime('start_date');
            $t->dateTime('end_date');
            $t->integer('current_status_id')->default(1);
            $t->integer('handover_staff_id')->nullable();
        });
        Schema::create('sys_hr_payroll_periods', function (Blueprint $t) {
            $t->id();
            $t->integer('calendar_id')->nullable();
            $t->integer('period_number')->nullable();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->string('period_month')->nullable();
            $t->integer('current_status_id')->default(5);
            $t->integer('created_by')->nullable();
            $t->dateTime('date_time')->nullable();
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->integer('period_id');
            $t->string('status')->default('draft');
        });
        (require database_path('migrations/2026_11_20_100000_create_scheduled_deduction_tables.php'))->up();
        (require database_path('migrations/2026_12_09_100000_create_salary_advance_tables.php'))->up();

        $this->seedSalaryAdvanceOrg($withRoles);
    }

    private function seedSalaryAdvanceOrg(bool $withRoles): void
    {
        DB::table('sys_set_staff_positions')->insert([
            ['id' => self::POS_FIELD, 'position_name' => 'Field Officer', 'reports_to_id' => self::POS_SENIOR],
            ['id' => self::POS_SENIOR, 'position_name' => 'Senior Officer', 'reports_to_id' => self::POS_ZONE],
            ['id' => self::POS_ZONE, 'position_name' => 'Zone Manager', 'reports_to_id' => null],
            ['id' => self::POS_HR, 'position_name' => 'HR Manager', 'reports_to_id' => null],
            ['id' => self::POS_ACCOUNTANT, 'position_name' => 'Accountant', 'reports_to_id' => null],
        ]);
        $people = [10 => self::POS_FIELD, 11 => self::POS_FIELD, 20 => self::POS_SENIOR, 30 => self::POS_ZONE, 60 => self::POS_HR, 70 => self::POS_ACCOUNTANT, 80 => null, 90 => self::POS_HR];
        foreach ($people as $staffId => $position) {
            DB::table('sys_staff')->insert(['id' => $staffId, 'staff_number' => 'E-' . $staffId, 'full_names' => 'Person ' . $staffId, 'position_id' => $position, 'department_id' => 1, 'current_status_id' => 1]);
            DB::table('josya_users')->insert(['id' => 1000 + $staffId, 'name' => 'User ' . $staffId, 'staff_id' => $staffId]);
            DB::table('sys_user_staff_links')->insert(['user_id' => 1000 + $staffId, 'staff_id' => $staffId]);
        }

        DB::table('sys_hr_payroll_periods')->insert([
            'id' => self::PERIOD, 'calendar_id' => 1, 'period_number' => 1, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'period_month' => 'December', 'current_status_id' => 5,
        ]);

        DB::table('cb_roles')->insert([
            ['id' => self::ROLE_HR, 'name' => 'hr_manager'], ['id' => self::ROLE_ACCOUNTANT, 'name' => 'accountant'],
            ['id' => self::ROLE_DIRECTORS, 'name' => 'directors'], ['id' => self::ROLE_STAFF, 'name' => 'staff'],
        ]);
        $permissions = ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'pay_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings'];
        foreach ($permissions as $i => $name) {
            DB::table('cb_permissions')->insert(['id' => $i + 1, 'name' => $name]);
        }
        $grant = function (int $role, array $names) use ($permissions) {
            foreach ($names as $name) {
                DB::table('cb_permission_role')->insert(['permission_id' => array_search($name, $permissions) + 1, 'role_id' => $role]);
            }
        };
        $grant(self::ROLE_HR, ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings']);
        $grant(self::ROLE_DIRECTORS, ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings']);
        $grant(self::ROLE_ACCOUNTANT, ['read_salary_advances', 'pay_salary_advances']);

        if ($withRoles) {
            foreach ([10, 11, 20, 30] as $staffId) {
                DB::table('cb_role_user')->insert(['role_id' => self::ROLE_STAFF, 'user_id' => 1000 + $staffId, 'user_type' => User::class]);
            }
            DB::table('cb_role_user')->insert([
                ['role_id' => self::ROLE_HR, 'user_id' => 1060, 'user_type' => User::class],
                ['role_id' => self::ROLE_ACCOUNTANT, 'user_id' => 1070, 'user_type' => User::class],
                ['role_id' => self::ROLE_DIRECTORS, 'user_id' => 1080, 'user_type' => User::class],
                ['role_id' => self::ROLE_HR, 'user_id' => 1090, 'user_type' => User::class],
            ]);
        }
    }

    /** The limits payroll would work out, fixed so a test can say what the pay looks like. */
    protected function fakeLimits(float $gross = 30000, float $basic = 30000, float $deductions = 4000, float $loans = 0): object
    {
        $fake = new class extends AdvanceLimits {
            public float $gross = 30000;
            public float $basic = 30000;
            public float $deductions = 4000;
            public float $loans = 0;
            public bool $noContract = false;
            /** @var float[] the pending amounts each question was asked with */
            public array $pending = [];

            public function forStaff(int $staffId, \App\Models\PayrollPeriod $period, float $pending = 0.0): ?array
            {
                $this->pending[] = $pending;

                return $this->noContract ? null : self::calculate($this->gross, $this->basic, $this->deductions + $pending, $this->loans + $pending);
            }
        };
        $fake->gross = $gross;
        $fake->basic = $basic;
        $fake->deductions = $deductions;
        $fake->loans = $loans;
        app()->instance(AdvanceLimits::class, $fake);

        return $fake;
    }

    protected function login(int $staffId): User
    {
        return User::findOrFail(1000 + $staffId);
    }
}
