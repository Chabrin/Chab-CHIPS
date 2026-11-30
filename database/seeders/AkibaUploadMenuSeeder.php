<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds "Akiba Deductions Upload" to the Payroll menu, just after Scheduled Deductions, with its permissions.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_11_24_100000, with:
 *     php artisan db:seed --class=AkibaUploadMenuSeeder
 *
 * The menu entry and both permissions go to the HR Manager ("hr_manager") and Directors ("directors") roles, and nobody else. Add the
 * Accountant (or anyone else) afterwards on the roles screen. Safe to run again: it only adds what is missing, and moves the later menu
 * entries down by one place just once (when it first adds the entry).
 */
class AkibaUploadMenuSeeder extends Seeder
{
    private const URL = '/payroll/akiba-uploads';

    private const AFTER_URL = '/payroll/scheduled-deductions';

    private const ROLES = ['hr_manager', 'directors'];

    /** Permission name => what it allows. */
    public const PERMISSIONS = [
        'read_akiba_uploads' => 'See the Akiba uploads, download the sheet and the monthly report',
        'create_akiba_uploads' => 'Upload the Akiba sheet, confirm it and drop an upload',
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $moduleId = (int) DB::table('cb_sub_modules')->where('sub_module_url', self::AFTER_URL)->value('module_id')
                ?: (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/helbloans')->value('module_id')
                ?: (int) DB::table('cb_modules')->where('module_name', 'Payroll Mgt')->value('id');
            if (!$moduleId) {
                $log[] = 'The Payroll module was not found, so nothing was added.';

                return;
            }

            $subModuleId = DB::table('cb_sub_modules')->where('sub_module_url', self::URL)->value('id');
            if (!$subModuleId) {
                $afterOrder = DB::table('cb_sub_modules')->where('sub_module_url', self::AFTER_URL)->value('order');
                $order = $afterOrder !== null ? (int) $afterOrder + 1 : ((int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1);
                if ($afterOrder !== null) {
                    DB::table('cb_sub_modules')->where('module_id', $moduleId)->where('order', '>=', $order)->increment('order');
                }
                $subModuleId = DB::table('cb_sub_modules')->insertGetId([
                    'sub_module_name' => 'Akiba Deductions Upload',
                    'sub_module_url' => self::URL,
                    'icon' => null,
                    'order' => $order,
                    'added_by' => 'system',
                    'added_on' => $now,
                    'module_id' => $moduleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $log[] = "menu entry added: Akiba Deductions Upload (place {$order})";
            } else {
                $log[] = 'menu entry exists: Akiba Deductions Upload';
            }

            $permissionIds = [];
            foreach (self::PERMISSIONS as $name => $description) {
                DB::table('cb_permissions')->upsert(
                    [['name' => $name, 'display_name' => $name, 'description' => $description, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now]],
                    ['name'],
                    ['description', 'module_id', 'updated_at']
                );
                $permissionIds[$name] = (int) DB::table('cb_permissions')->where('name', $name)->value('id');
            }

            foreach (self::ROLES as $roleName) {
                $roleId = DB::table('cb_roles')->where('name', $roleName)->value('id');
                if (!$roleId) {
                    $log[] = "role not found, skipped: {$roleName}";

                    continue;
                }

                $menuPair = ['role_id' => $roleId, 'sub_module_id' => $subModuleId];
                if (!DB::table('cb_sub_module_permissions')->where($menuPair)->exists()) {
                    DB::table('cb_sub_module_permissions')->insert($menuPair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
                    $log[] = "  menu entry given to {$roleName}";
                }

                foreach ($permissionIds as $name => $permissionId) {
                    $pair = ['permission_id' => $permissionId, 'role_id' => $roleId];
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
}
