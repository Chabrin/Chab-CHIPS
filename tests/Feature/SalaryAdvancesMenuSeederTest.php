<?php

namespace Tests\Feature;

use Database\Seeders\SalaryAdvancesMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Salary Advances goes in the Payroll menu after Akiba Deductions Upload (HR Manager, Directors and the Accountant), and My Salary Advancements
 * goes in Self Service after My Payslips for every role that already has My Payslips.
 */
class SalaryAdvancesMenuSeederTest extends TestCase
{
    private const PAYROLL = 6;
    private const SELF = 17;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->string('module_name')->nullable(); });
        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id();
            $t->string('sub_module_name');
            $t->string('sub_module_url');
            $t->string('icon')->nullable();
            $t->integer('order')->nullable();
            $t->string('added_by')->nullable();
            $t->dateTime('added_on')->nullable();
            $t->integer('module_id')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('sub_module_id');
            $t->string('added_by')->nullable();
            $t->dateTime('added_on')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('display_name')->nullable();
            $t->string('description')->nullable();
            $t->integer('module_id')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_permission_role', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('role_id');
            $t->timestamps();
        });

        DB::table('cb_modules')->insert([['id' => self::PAYROLL, 'module_name' => 'Payroll Mgt'], ['id' => self::SELF, 'module_name' => 'Self Service']]);
        foreach ([['HELB Loans', '/payroll/helbloans', 6], ['Akiba Deductions Upload', '/payroll/akiba-uploads', 8], ['Prorated Deductions', '/payroll/prorated/deductions', 9], ['Monthly Payroll Items', '/payroll/monthly-items', 11]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::PAYROLL]);
        }
        foreach ([['My Leave', '/self-service/my-leave', 1], ['My Payslips', '/self-service/my-payslip', 2], ['My Disciplinary Cases', '/self-service/my-disciplinary-cases', 3], ['Notifications', '/notifications', 5]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::SELF]);
        }
        foreach (['hr_manager', 'directors', 'accountant', 'field_officer', 'caretaker'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
        // My Payslips is held by Directors, HR Manager and field officers, not by the caretaker
        $payslips = DB::table('cb_sub_modules')->where('sub_module_url', '/self-service/my-payslip')->value('id');
        foreach (['hr_manager', 'directors', 'field_officer'] as $role) {
            DB::table('cb_sub_module_permissions')->insert(['role_id' => $this->roleId($role), 'sub_module_id' => $payslips]);
        }
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    private function menu(int $module): array
    {
        return DB::table('cb_sub_modules')->where('module_id', $module)->orderBy('order')->pluck('sub_module_name')->all();
    }

    private function entry(string $url): int
    {
        return (int) DB::table('cb_sub_modules')->where('sub_module_url', $url)->value('id');
    }

    private function menuRoles(string $url): array
    {
        return DB::table('cb_sub_module_permissions')->where('sub_module_id', $this->entry($url))->pluck('role_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_the_two_entries_go_where_they_belong(): void
    {
        $this->seed(SalaryAdvancesMenuSeeder::class);

        $this->assertSame(['HELB Loans', 'Akiba Deductions Upload', 'Salary Advances', 'Prorated Deductions', 'Monthly Payroll Items'], $this->menu(self::PAYROLL));
        $this->assertSame(['My Leave', 'My Payslips', 'My Salary Advancements', 'My Disciplinary Cases', 'Notifications'], $this->menu(self::SELF));
    }

    public function test_the_payroll_page_goes_to_hr_the_directors_and_the_accountant_and_the_staff_page_to_everyone_with_my_payslips(): void
    {
        $this->seed(SalaryAdvancesMenuSeeder::class);

        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors'), $this->roleId('accountant')],
            $this->menuRoles('/payroll/salary-advances')
        );
        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors'), $this->roleId('field_officer')],
            $this->menuRoles('/self-service/my-salary-advancements')
        );
    }

    public function test_each_role_gets_only_the_permissions_for_its_part(): void
    {
        $this->seed(SalaryAdvancesMenuSeeder::class);

        $granted = fn (string $role) => DB::table('cb_permission_role')->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
            ->where('cb_permission_role.role_id', $this->roleId($role))->pluck('cb_permissions.name')->all();

        $hr = ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings'];
        $this->assertEqualsCanonicalizing($hr, $granted('hr_manager'));
        $this->assertEqualsCanonicalizing($hr, $granted('directors'));
        $this->assertEqualsCanonicalizing(['read_salary_advances', 'pay_salary_advances'], $granted('accountant'));
        $this->assertSame([], $granted('field_officer'));
        $this->assertEqualsCanonicalizing(array_keys(SalaryAdvancesMenuSeeder::PERMISSIONS), array_unique(array_merge($granted('hr_manager'), $granted('accountant'))));
        $this->assertSame(6, DB::table('cb_permissions')->where('module_id', self::PAYROLL)->count(), 'they sit under the Payroll module on the roles screen');
    }

    public function test_running_it_again_adds_nothing_and_does_not_move_the_menu_again(): void
    {
        $this->seed(SalaryAdvancesMenuSeeder::class);
        $orders = DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all();
        $grants = DB::table('cb_permission_role')->count();
        $menus = DB::table('cb_sub_module_permissions')->count();

        $this->seed(SalaryAdvancesMenuSeeder::class);

        $this->assertSame($orders, DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all());
        $this->assertSame($grants, DB::table('cb_permission_role')->count());
        $this->assertSame($menus, DB::table('cb_sub_module_permissions')->count());
        $this->assertSame(6, DB::table('cb_permissions')->count());
    }

    public function test_a_role_that_does_not_exist_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'accountant')->delete();

        $this->seed(SalaryAdvancesMenuSeeder::class);

        $this->assertEqualsCanonicalizing([$this->roleId('hr_manager'), $this->roleId('directors')], $this->menuRoles('/payroll/salary-advances'));
    }
}
