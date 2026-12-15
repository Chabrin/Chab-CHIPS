<?php

namespace Tests\Feature;

use Database\Seeders\FinalDuesMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Final Dues goes in the Payroll menu after Salary Advances, for the HR Manager (see them) and the Accountant, Chief Accountant and Directors (see,
 * approve and record the payment). Safe to run twice.
 */
class FinalDuesMenuSeederTest extends TestCase
{
    private const PAYROLL = 6;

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

        DB::table('cb_modules')->insert(['id' => self::PAYROLL, 'module_name' => 'Payroll Mgt']);
        foreach ([['HELB Loans', '/payroll/helbloans', 6], ['Salary Advances', '/payroll/salary-advances', 9], ['Monthly Payroll Items', '/payroll/monthly-items', 10], ['Payslips', '/payroll/payslips', 11]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::PAYROLL]);
        }
        foreach (['hr_manager', 'directors', 'accountant', 'chief_accountant', 'field_officer'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    private function has(string $role, string $permission): bool
    {
        return DB::table('cb_permission_role')->where('role_id', $this->roleId($role))->where('permission_id', DB::table('cb_permissions')->where('name', $permission)->value('id'))->exists();
    }

    public function test_the_page_goes_in_the_payroll_menu_right_after_salary_advances(): void
    {
        $this->seed(FinalDuesMenuSeeder::class);

        $menu = DB::table('cb_sub_modules')->where('module_id', self::PAYROLL)->orderBy('order')->pluck('sub_module_url')->all();
        $this->assertSame(['/payroll/helbloans', '/payroll/salary-advances', '/payroll/final-dues', '/payroll/monthly-items', '/payroll/payslips'], $menu);
    }

    public function test_who_sees_the_page_and_who_can_approve(): void
    {
        $this->seed(FinalDuesMenuSeeder::class);

        foreach (['hr_manager', 'accountant', 'chief_accountant', 'directors'] as $role) {
            $this->assertTrue($this->has($role, 'read_final_dues'), "{$role} sees final dues");
            $this->assertTrue(DB::table('cb_sub_module_permissions')->where('role_id', $this->roleId($role))
                ->where('sub_module_id', DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/final-dues')->value('id'))->exists(), "{$role} has the menu entry");
        }
        foreach (['accountant', 'chief_accountant', 'directors'] as $role) {
            $this->assertTrue($this->has($role, 'approve_final_dues'), "{$role} approves");
        }
        $this->assertFalse($this->has('hr_manager', 'approve_final_dues'), 'HR works them out and cannot approve them');
        $this->assertFalse($this->has('field_officer', 'read_final_dues'));
        $this->assertSame(0, DB::table('cb_sub_module_permissions')->where('role_id', $this->roleId('field_officer'))->count());
    }

    public function test_running_it_twice_adds_nothing_more(): void
    {
        $this->seed(FinalDuesMenuSeeder::class);
        $before = [DB::table('cb_sub_modules')->count(), DB::table('cb_sub_module_permissions')->count(), DB::table('cb_permissions')->count(), DB::table('cb_permission_role')->count()];
        $menu = DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'id')->all();

        $this->seed(FinalDuesMenuSeeder::class);

        $this->assertSame($before, [DB::table('cb_sub_modules')->count(), DB::table('cb_sub_module_permissions')->count(), DB::table('cb_permissions')->count(), DB::table('cb_permission_role')->count()]);
        $this->assertSame($menu, DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'id')->all(), 'later menu entries move down only once');
    }

    public function test_a_missing_role_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'chief_accountant')->delete();

        $this->seed(FinalDuesMenuSeeder::class);

        $this->assertTrue($this->has('accountant', 'approve_final_dues'));
        $this->assertSame(1, DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/final-dues')->count());
    }
}
