<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The staff, contract, termination and payroll report pages now ask for the permission they always had a name for. Until now only
 * Directors and Office Admin (Payments) held the staff, contract and termination ones, so the HR Manager and the Accountant, who work
 * with these pages, are given theirs here and are not locked out the day the checks arrive.
 *
 *  - HR Manager: see and change staff, contracts and terminations (not delete them, and not add staff: that needs the create users permission).
 *  - Accountant: see contracts.
 *
 * Only grants that are missing are added, and only to roles and permissions that exist. Who holds what can be changed afterwards on the
 * roles screen, and nothing here is taken back when this migration is rolled back.
 */
return new class extends Migration
{
    private const GRANTS = [
        'hr_manager' => [
            'read_staff', 'update_staff',
            'read_contracts', 'create_contracts', 'update_contracts',
            'read_employee_terminations', 'create_employee_terminations', 'update_employee_terminations',
        ],
        'accountant' => ['read_contracts'],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::GRANTS as $roleName => $permissions) {
            $roleId = DB::table('cb_roles')->where('name', $roleName)->value('id');
            if (!$roleId) {
                continue;
            }

            foreach ($permissions as $permission) {
                $permissionId = DB::table('cb_permissions')->where('name', $permission)->value('id');
                if (!$permissionId) {
                    continue;
                }

                $pair = ['permission_id' => $permissionId, 'role_id' => $roleId];
                if (!DB::table('cb_permission_role')->where($pair)->exists()) {
                    DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep the grants: they may have been changed on the roles screen since, and taking them back would lock people out.
    }
};
