<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Bonus Requests page to the Payroll menu, right after Salary Advances, and the permissions behind it.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_12_18_100000, with:
 *     php artisan db:seed --class=BonusRequestsMenuSeeder
 *
 * Who gets what is below. HR Manager ("hr_manager") can see, ask for a bonus and change the settings; the Directors ("directors") can do the
 * same and also approve (nobody approves their own request or a bonus for themselves); the Accountant ("accountant") can only see. Changing
 * who can do what is done afterwards on the roles screen. Safe to run again: it only adds what is missing, and moves later menu entries down
 * just once (when it first adds the entry).
 */
class BonusRequestsMenuSeeder extends Seeder
{
    private const URL = '/payroll/bonus-requests';

    /** Permission name => what it allows. The names are what the screens check. */
    public const PERMISSIONS = [
        'read_bonus_requests' => 'See the bonus requests and the bonus settings',
        'create_bonus_requests' => 'Ask for a bonus for a staff member',
        'approve_bonus_requests' => 'Approve or reject a bonus request, or cancel one',
        'manage_bonus_settings' => 'Change the bonus settings (the share of basic pay each performance level earns, and the cap)',
    ];

    /** Role => the permissions it gets, and the Payroll menu entry goes to the same roles. */
    public const ROLES = [
        'hr_manager' => ['read_bonus_requests', 'create_bonus_requests', 'manage_bonus_settings'],
        'directors' => ['read_bonus_requests', 'create_bonus_requests', 'approve_bonus_requests', 'manage_bonus_settings'],
        'accountant' => ['read_bonus_requests'],
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $payrollModule = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/salary-advances')->value('module_id')
                ?: (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/helbloans')->value('module_id')
                ?: (int) DB::table('cb_modules')->where('module_name', 'Payroll Mgt')->value('id');
            if (!$payrollModule) {
                $log[] = 'The Payroll module was not found, so nothing was added.';

                return;
            }

            $entry = $this->addEntry('Bonus Requests', self::URL, $payrollModule, '/payroll/salary-advances', $now, $log);

            $permissionIds = [];
            foreach (self::PERMISSIONS as $name => $description) {
                DB::table('cb_permissions')->upsert(
                    [['name' => $name, 'display_name' => $name, 'description' => $description, 'module_id' => $payrollModule, 'created_at' => $now, 'updated_at' => $now]],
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
                $this->giveMenu((int) $roleId, $entry, $roleName, $now, $log);
                foreach ($permissions as $name) {
                    $pair = ['permission_id' => $permissionIds[$name], 'role_id' => $roleId];
                    if (!DB::table('cb_permission_role')->where($pair)->exists()) {
                        DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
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

    private function giveMenu(int $roleId, int $subModuleId, string $label, $now, array &$log): void
    {
        $pair = ['role_id' => $roleId, 'sub_module_id' => $subModuleId];
        if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
            DB::table('cb_sub_module_permissions')->insert($pair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $log[] = "  menu entry {$subModuleId} given to {$label}";
        }
    }
}
