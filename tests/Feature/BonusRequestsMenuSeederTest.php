<?php

namespace Tests\Feature;

use Database\Seeders\BonusRequestsMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Bonus Requests goes in the Payroll menu right after Salary Advances, for HR Manager, Directors and the Accountant. Only the Directors can approve.
 */
class BonusRequestsMenuSeederTest extends TestCase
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

        DB::table('cb_modules')->insert([['id' => self::PAYROLL, 'module_name' => 'Payroll Mgt']]);
        foreach ([['HELB Loans', '/payroll/helbloans', 6], ['Salary Advances', '/payroll/salary-advances', 9], ['Prorated Deductions', '/payroll/prorated/deductions', 10], ['Monthly Payroll Items', '/payroll/monthly-items', 11]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::PAYROLL]);
        }
        foreach (['hr_manager', 'directors', 'accountant', 'field_officer'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    private function granted(string $role): array
    {
        return DB::table('cb_permission_role')->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
            ->where('cb_permission_role.role_id', $this->roleId($role))->pluck('cb_permissions.name')->all();
    }

    public function test_the_entry_goes_right_after_salary_advances_for_the_three_roles(): void
    {
        $this->seed(BonusRequestsMenuSeeder::class);

        $this->assertSame(
            ['HELB Loans', 'Salary Advances', 'Bonus Requests', 'Prorated Deductions', 'Monthly Payroll Items'],
            DB::table('cb_sub_modules')->where('module_id', self::PAYROLL)->orderBy('order')->pluck('sub_module_name')->all()
        );
        $entry = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/bonus-requests')->value('id');
        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors'), $this->roleId('accountant')],
            DB::table('cb_sub_module_permissions')->where('sub_module_id', $entry)->pluck('role_id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_only_the_directors_can_approve_and_each_role_gets_only_its_part(): void
    {
        $this->seed(BonusRequestsMenuSeeder::class);

        $this->assertEqualsCanonicalizing(['read_bonus_requests', 'create_bonus_requests', 'manage_bonus_settings'], $this->granted('hr_manager'));
        $this->assertEqualsCanonicalizing(['read_bonus_requests', 'create_bonus_requests', 'approve_bonus_requests', 'manage_bonus_settings'], $this->granted('directors'));
        $this->assertSame(['read_bonus_requests'], $this->granted('accountant'));
        $this->assertSame([], $this->granted('field_officer'));
        $this->assertSame(4, DB::table('cb_permissions')->where('module_id', self::PAYROLL)->count(), 'they sit under the Payroll module on the roles screen');
    }

    public function test_running_it_again_adds_nothing_and_does_not_move_the_menu_again(): void
    {
        $this->seed(BonusRequestsMenuSeeder::class);
        $orders = DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all();
        $grants = DB::table('cb_permission_role')->count();
        $menus = DB::table('cb_sub_module_permissions')->count();

        $this->seed(BonusRequestsMenuSeeder::class);

        $this->assertSame($orders, DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all());
        $this->assertSame($grants, DB::table('cb_permission_role')->count());
        $this->assertSame($menus, DB::table('cb_sub_module_permissions')->count());
        $this->assertSame(4, DB::table('cb_permissions')->count());
    }

    public function test_a_role_that_does_not_exist_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'accountant')->delete();

        $this->seed(BonusRequestsMenuSeeder::class);

        $entry = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/bonus-requests')->value('id');
        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors')],
            DB::table('cb_sub_module_permissions')->where('sub_module_id', $entry)->pluck('role_id')->map(fn ($id) => (int) $id)->all()
        );
    }
}
