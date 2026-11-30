<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The Human Resource menu entry for the training pages (/hr/training-materials) is called "Learning and Development" from now on.
 *
 * NOT part of DatabaseSeeder. Run it once on each database with:
 *     php artisan db:seed --class=LearningAndDevelopmentMenuSeeder
 *
 * The entry already exists on every database that ran the 2026_11_05_200000 menu migration (as "Training Materials"), so this renames it,
 * and keeps every role's access exactly as it was. When an entry for that page is missing, it is added at the end of the Human Resource
 * module and given to the roles that migration gives it to. An entry that sits in another module is moved into Human Resource.
 * The page address does not change, so bookmarks and access keep working. Safe to run again.
 */
class LearningAndDevelopmentMenuSeeder extends Seeder
{
    private const URL = '/hr/training-materials';

    public const NAME = 'Learning and Development';

    /** The roles the 2026_11_05_200000 migration gives the entry, used only when the entry has to be created. */
    private const ROLES = ['directors', 'hr_manager', 'field_officer', 'senior_field_officer', 'accountant', 'it_department', 'property_manager', 'internal_auditor'];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $moduleId = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/hr/employees')->value('module_id')
                ?: (int) DB::table('cb_modules')->whereRaw('LOWER(module_name) = ?', ['human resource'])->value('id');
            if (!$moduleId) {
                $log[] = 'The Human Resource module was not found, so nothing was changed.';

                return;
            }

            $entries = DB::table('cb_sub_modules')->orderBy('id')->get()->filter(fn ($row) => $this->canonicalUrl($row->sub_module_url) === self::URL)->values();

            if ($entries->isEmpty()) {
                $entryId = DB::table('cb_sub_modules')->insertGetId([
                    'sub_module_name' => self::NAME,
                    'sub_module_url' => self::URL,
                    'icon' => null,
                    'order' => (int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1,
                    'added_by' => 'system',
                    'added_on' => $now,
                    'module_id' => $moduleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $log[] = 'menu entry added to Human Resource: ' . self::NAME;

                foreach (DB::table('cb_roles')->whereIn('name', self::ROLES)->pluck('id') as $roleId) {
                    DB::table('cb_sub_module_permissions')->insert([
                        'role_id' => $roleId, 'sub_module_id' => $entryId, 'added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                return;
            }

            foreach ($entries as $entry) {
                $changes = [];
                if ($entry->sub_module_name !== self::NAME) {
                    $changes['sub_module_name'] = self::NAME;
                    $log[] = "menu entry renamed: \"{$entry->sub_module_name}\" -> \"" . self::NAME . '"';
                }
                if ((int) $entry->module_id !== $moduleId) {
                    $changes['module_id'] = $moduleId;
                    $log[] = 'menu entry moved into the Human Resource module';
                }
                if ($changes) {
                    DB::table('cb_sub_modules')->where('id', $entry->id)->update($changes + ['updated_at' => $now]);
                }
            }
            if (!$log) {
                $log[] = 'menu entry already called ' . self::NAME;
            }
        });

        foreach ($log as $line) {
            $this->command?->line($line);
        }
    }

    /** A URL as a page address only, so a full link, capitals and a trailing slash all compare equal to "/hr/training-materials". */
    private function canonicalUrl(?string $url): string
    {
        $path = parse_url(trim((string) $url), PHP_URL_PATH) ?: '';

        return '/' . trim(mb_strtolower($path), '/');
    }
}
