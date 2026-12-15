<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Final Dues page to the Payroll menu (after Salary Advances), and the permissions behind it:
 *  - read_final_dues: see the final dues of staff who are leaving;
 *  - approve_final_dues: approve them or send them back, and record the payment.
 *
 * HR works the figures out and sends them with the permission it already has to update employee terminations.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_12_14_100000, with:
 *     php artisan db:seed --class=FinalDuesMenuSeeder
 *
 * HR Manager ("hr_manager") can see them; the Accountant ("accountant"), the Chief Accountant ("chief_accountant") and Directors ("directors") can see,
 * approve and record the payment. The menu entry goes to the same roles. Changing who can do what is done afterwards on the roles screen. Safe to run
 * again: it only adds what is missing.
 */
class FinalDuesMenuSeeder extends Seeder
{
    private const URL = '/payroll/final-dues';

    public const PERMISSIONS = [
        'read_final_dues' => 'See the final dues of staff who are leaving',
        'approve_final_dues' => 'Approve final dues or send them back to HR, and record that they were paid',
    ];

    public const ROLES = [
        'hr_manager' => ['read_final_dues'],
        'accountant' => ['read_final_dues', 'approve_final_dues'],
        'chief_accountant' => ['read_final_dues', 'approve_final_dues'],
        'directors' => ['read_final_dues', 'approve_final_dues'],
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $moduleId = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/salary-advances')->value('module_id')
                ?: (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/helbloans')->value('module_id')
                ?: (int) DB::table('cb_modules')->where('module_name', 'Payroll Mgt')->value('id');
            if (!$moduleId) {
                $log[] = 'The Payroll module was not found, so nothing was added.';

                return;
            }

            $entryId = $this->addEntry('Final Dues', self::URL, $moduleId, '/payroll/salary-advances', $now, $log);

            $permissionIds = [];
            foreach (self::PERMISSIONS as $name => $description) {
                DB::table('cb_permissions')->upsert(
                    [['name' => $name, 'display_name' => $name, 'description' => $description, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now]],
                    ['name'],
                    ['description', 'module_id', 'updated_at']
                );
                $permissionIds[$name] = (int) DB::table('cb_permissions')->where('name', $name)->value('id');
            }

            foreach (self::ROLES as $roleName => $permissions) {
                $roleId = DB::table('cb_roles')->where('name', $roleName)->value('id');
                if (!$roleId) {
                    $log[] = "role not found, skipped: {$roleName}";

                    continue;
                }
                $pair = ['role_id' => $roleId, 'sub_module_id' => $entryId];
                if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
                    DB::table('cb_sub_module_permissions')->insert($pair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
                    $log[] = "  menu entry given to {$roleName}";
                }
                foreach ($permissions as $name) {
                    $grant = ['permission_id' => $permissionIds[$name], 'role_id' => $roleId];
                    if (!DB::table('cb_permission_role')->where($grant)->exists()) {
                        DB::table('cb_permission_role')->insert($grant + ['created_at' => $now, 'updated_at' => $now]);
                        $log[] = "  {$name} given to {$roleName}";
                    }
                }
            }
        });

        foreach ($log as $line) {
            $this->command?->line($line);
        }
    }

    /** The menu entry in its module, right after another entry (later entries move down one place, only when the entry is first added). */
    private function addEntry(string $name, string $url, int $moduleId, string $after, $now, array &$log): int
    {
        $existing = DB::table('cb_sub_modules')->where('sub_module_url', $url)->value('id');
        if ($existing) {
            $log[] = "menu entry exists: {$name}";

            return (int) $existing;
        }

        $afterOrder = DB::table('cb_sub_modules')->where('sub_module_url', $after)->where('module_id', $moduleId)->value('order');
        $order = $afterOrder !== null ? (int) $afterOrder + 1 : (int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1;
        if ($afterOrder !== null) {
            DB::table('cb_sub_modules')->where('module_id', $moduleId)->where('order', '>=', $order)->increment('order');
        }
        $id = DB::table('cb_sub_modules')->insertGetId([
            'sub_module_name' => $name, 'sub_module_url' => $url, 'icon' => null, 'order' => $order, 'added_by' => 'system',
            'added_on' => $now, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $log[] = "menu entry added: {$name} (place {$order})";

        return (int) $id;
    }
}
