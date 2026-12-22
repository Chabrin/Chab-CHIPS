<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The HR Manager and the Accountant are given the staff, contract and termination permissions the pages now ask for, so they are not
 * locked out when the checks arrive. Nobody else is given anything, and nothing is taken away.
 */
class HrAccessGrantsMigrationTest extends TestCase
{
    private const HR_MANAGER_GETS = [
        'read_staff', 'update_staff', 'read_contracts', 'create_contracts', 'update_contracts',
        'read_employee_terminations', 'create_employee_terminations', 'update_employee_terminations',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_permissions', function (Blueprint $t) { $t->id(); $t->string('name')->unique(); });
        Schema::create('cb_permission_role', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('role_id');
            $t->timestamps();
        });

        foreach (['hr_manager', 'accountant', 'directors', 'field_officer'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
        foreach (array_merge(self::HR_MANAGER_GETS, ['delete_staff', 'delete_contracts', 'delete_employee_terminations', 'create_staff', 'read_payroll_processing']) as $permission) {
            DB::table('cb_permissions')->insert(['name' => $permission]);
        }
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_10_100000_grant_hr_staff_contract_and_termination_permissions.php'))->up();
    }

    private function held(string $role): array
    {
        return DB::table('cb_permission_role')
            ->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
            ->join('cb_roles', 'cb_roles.id', '=', 'cb_permission_role.role_id')
            ->where('cb_roles.name', $role)->pluck('cb_permissions.name')->sort()->values()->all();
    }

    public function test_the_hr_manager_can_see_and_change_staff_contracts_and_terminations_but_not_delete_them(): void
    {
        $this->migrate();

        $held = $this->held('hr_manager');
        $this->assertEqualsCanonicalizing(self::HR_MANAGER_GETS, $held);
        foreach (['delete_staff', 'delete_contracts', 'delete_employee_terminations', 'create_staff'] as $notGiven) {
            $this->assertNotContains($notGiven, $held);
        }
    }

    public function test_the_accountant_can_see_contracts_and_nothing_else_new(): void
    {
        $this->migrate();

        $this->assertSame(['read_contracts'], $this->held('accountant'));
    }

    public function test_no_one_else_is_given_anything(): void
    {
        $this->migrate();

        $this->assertSame([], $this->held('directors'));
        $this->assertSame([], $this->held('field_officer'));
    }

    public function test_running_it_again_adds_nothing_and_takes_nothing_away(): void
    {
        $this->migrate();
        // The roles screen was used afterwards: the accountant also got read staff, and the HR manager lost update contracts
        DB::table('cb_permission_role')->insert(['permission_id' => DB::table('cb_permissions')->where('name', 'read_staff')->value('id'), 'role_id' => DB::table('cb_roles')->where('name', 'accountant')->value('id')]);
        DB::table('cb_permission_role')->where('permission_id', DB::table('cb_permissions')->where('name', 'update_contracts')->value('id'))->delete();
        $before = DB::table('cb_permission_role')->count();

        $this->migrate();

        // Only what is missing is added back: the one the HR manager lost, and not twice
        $this->assertSame($before + 1, DB::table('cb_permission_role')->count());
        $this->assertSame(['read_contracts', 'read_staff'], $this->held('accountant'));
    }

    public function test_a_role_or_permission_that_does_not_exist_is_skipped(): void
    {
        DB::table('cb_roles')->where('name', 'accountant')->delete();
        DB::table('cb_permissions')->where('name', 'update_staff')->delete();

        $this->migrate();

        $this->assertEqualsCanonicalizing(array_diff(self::HR_MANAGER_GETS, ['update_staff']), $this->held('hr_manager'));
    }
}
