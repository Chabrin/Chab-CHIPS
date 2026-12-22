<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Who can do what in the disciplinary process. Only adds; nothing already granted is taken away. Safe to run more than once.
 *   HR Manager  runs the process (the discipline permissions, and the Lapsed Deadlines and Appeals pages)
 *   Directors   decide appeals
 *   every role  can open My Disciplinary Cases, so that any employee can read their letters, reply, appeal and report an incident
 */
class DisciplineAccessSeeder extends Seeder
{
    public const HR_PERMISSIONS = ['create_discipline_records', 'read_discipline_records', 'update_discipline_records', 'extend_discipline_response_deadline'];

    public const APPEAL_PERMISSION = 'decide_discipline_appeals';

    public const OWN_PAGE = '/self-service/my-disciplinary-cases';

    public const HR_PAGES = ['/discipline/tracker/appeals', '/discipline/tracker/reports/lapsed-deadlines'];

    public function run(): void
    {
        $log = [];
        DB::transaction(function () use (&$log) {
            $now = now();
            $hr = DB::table('cb_roles')->where('name', 'hr_manager')->value('id');
            $directors = DB::table('cb_roles')->where('name', 'directors')->value('id');

            // The appeal permission sits in the same module as the other discipline permissions
            $moduleId = DB::table('cb_permissions')->where('name', 'update_discipline_records')->value('module_id');
            DB::table('cb_permissions')->upsert(
                [['name' => self::APPEAL_PERMISSION, 'display_name' => self::APPEAL_PERMISSION, 'description' => 'Decide appeals against disciplinary decisions', 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now]],
                ['name'],
                ['description', 'updated_at']
            );

            $grant = function (?int $roleId, string $permission) use ($now, &$log) {
                $permissionId = DB::table('cb_permissions')->where('name', $permission)->value('id');
                if (!$roleId || !$permissionId) {
                    $log[] = "skipped (role or permission not found): {$permission}";

                    return;
                }
                $pair = ['permission_id' => $permissionId, 'role_id' => $roleId];
                if (!DB::table('cb_permission_role')->where($pair)->exists()) {
                    DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
                    $log[] = "{$permission} given to role {$roleId}";
                }
            };
            foreach (self::HR_PERMISSIONS as $permission) {
                $grant($hr, $permission);
            }
            $grant($directors, self::APPEAL_PERMISSION);

            $open = function (int $roleId, string $url) use ($now, &$log) {
                $pageId = DB::table('cb_sub_modules')->where('sub_module_url', $url)->value('id');
                if (!$pageId) {
                    $log[] = "page not found: {$url}";

                    return;
                }
                $pair = ['role_id' => $roleId, 'sub_module_id' => $pageId];
                if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
                    DB::table('cb_sub_module_permissions')->insert($pair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
                }
            };
            foreach (DB::table('cb_roles')->pluck('id') as $roleId) {
                $open((int) $roleId, self::OWN_PAGE);
            }
            if ($hr) {
                foreach (self::HR_PAGES as $url) {
                    $open((int) $hr, $url);
                }
            }
        });

        foreach ($log as $line) {
            $this->command?->line($line);
        }
    }
}
