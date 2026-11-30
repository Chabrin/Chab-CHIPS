<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds "Probation Reviews" to the Human Resource menu (just after Learning and Development / the last entry), with its permissions.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_11_25_100000, with:
 *     php artisan db:seed --class=ProbationReviewsMenuSeeder
 *
 * The menu entry and both permissions go to the HR Manager ("hr_manager") and Directors ("directors") roles, and nobody else. Add anyone else
 * afterwards on the roles screen. Safe to run again: it only adds what is missing.
 */
class ProbationReviewsMenuSeeder extends Seeder
{
    private const URL = '/hr/probation-reviews';

    private const ROLES = ['hr_manager', 'directors'];

    /** Permission name => what it allows. */
    public const PERMISSIONS = [
        'read_probation_reviews' => 'See the probation reviews, their history and the documents list',
        'update_probation_reviews' => 'Schedule a probation review meeting and record the outcome (confirm, extend, terminate)',
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $moduleId = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/hr/employees')->value('module_id')
                ?: (int) DB::table('cb_modules')->whereRaw('LOWER(module_name) = ?', ['human resource'])->value('id');
            if (!$moduleId) {
                $log[] = 'The Human Resource module was not found, so nothing was added.';

                return;
            }

            $subModuleId = DB::table('cb_sub_modules')->where('sub_module_url', self::URL)->value('id');
            if (!$subModuleId) {
                $order = (int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1;
                $subModuleId = DB::table('cb_sub_modules')->insertGetId([
                    'sub_module_name' => 'Probation Reviews',
                    'sub_module_url' => self::URL,
                    'icon' => null,
                    'order' => $order,
                    'added_by' => 'system',
                    'added_on' => $now,
                    'module_id' => $moduleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $log[] = "menu entry added to Human Resource: Probation Reviews (place {$order})";
            } else {
                $log[] = 'menu entry exists: Probation Reviews';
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
