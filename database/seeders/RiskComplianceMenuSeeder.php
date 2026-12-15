<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds the Risk and Compliance module to the HR menu, just below Performance Review, with its five pages and its two permissions.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_11_26_100000, with:
 *     php artisan db:seed --class=RiskComplianceMenuSeeder
 *
 * The pages and both permissions go to the HR Manager ("hr_manager") and Directors ("directors") roles, and nobody else: both may see everything
 * and both may change the targets, enter the finance figures and confirm exit dates. Add anyone else afterwards on the roles screen. Safe to run
 * again: it only adds what is missing and never removes or changes anything.
 */
class RiskComplianceMenuSeeder extends Seeder
{
    private const HR_SUPER_MODULE = 3;

    private const MODULE_NAME = 'Risk and Compliance';

    private const AFTER_MODULE = 'Performance Review';

    private const ROLES = ['hr_manager', 'directors'];

    /** Permission name => what it allows. */
    public const PERMISSIONS = [
        'read_risk_compliance' => 'See the Risk and Compliance scorecard, checklist, targets, finance figures and Risk Committee, and download them',
        'update_risk_compliance' => 'Change the targets, enter the monthly finance figures and choose the Risk Committee',
    ];

    /** [page name, url] in the order they appear. */
    public const PAGES = [
        ['Risk Scorecard', '/hr/risk-compliance'],
        ['Compliance Checklist', '/hr/risk-compliance/checklist'],
        ['Targets and Definitions', '/hr/risk-compliance/targets'],
        ['Finance Inputs', '/hr/risk-compliance/finance'],
        ['Risk Committee', '/hr/risk-compliance/committee'],
        // Exit Dates was here: exit dates now come from Employee Termination (2026_12_11_120000 removes the menu entry)
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $moduleId = $this->module($now, $log);

            $permissionIds = [];
            foreach (self::PERMISSIONS as $name => $description) {
                DB::table('cb_permissions')->upsert(
                    [['name' => $name, 'display_name' => $name, 'description' => $description, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now]],
                    ['name'],
                    ['description', 'module_id', 'updated_at']
                );
                $permissionIds[$name] = (int) DB::table('cb_permissions')->where('name', $name)->value('id');
            }

            $roleIds = [];
            foreach (self::ROLES as $roleName) {
                $roleId = DB::table('cb_roles')->where('name', $roleName)->value('id');
                if (!$roleId) {
                    $log[] = "role not found, skipped: {$roleName}";

                    continue;
                }
                $roleIds[$roleName] = (int) $roleId;
                foreach ($permissionIds as $name => $permissionId) {
                    $pair = ['permission_id' => $permissionId, 'role_id' => $roleId];
                    if (!DB::table('cb_permission_role')->where($pair)->exists()) {
                        DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
                        $log[] = "  {$name} given to {$roleName}";
                    }
                }
            }

            foreach (self::PAGES as $index => [$name, $url]) {
                $pageId = DB::table('cb_sub_modules')->where('sub_module_url', $url)->value('id');
                if ($pageId) {
                    $log[] = "page exists: {$name}";
                } else {
                    $pageId = DB::table('cb_sub_modules')->insertGetId([
                        'sub_module_name' => $name, 'sub_module_url' => $url, 'icon' => null, 'order' => $index + 1,
                        'added_by' => 'system', 'added_on' => $now, 'module_id' => $moduleId, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $log[] = "page added: {$name}";
                }
                foreach ($roleIds as $roleName => $roleId) {
                    $pair = ['role_id' => $roleId, 'sub_module_id' => $pageId];
                    if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
                        DB::table('cb_sub_module_permissions')->insert($pair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
                        $log[] = "  {$name} given to {$roleName}";
                    }
                }
            }
        });

        foreach ($log as $line) {
            $this->command?->line($line);
        }
    }

    /** The Risk and Compliance module, made just below Performance Review when it is not there yet. */
    private function module($now, array &$log): int
    {
        $existing = DB::table('cb_modules')->where('module_name', self::MODULE_NAME)->where('super_module_id', self::HR_SUPER_MODULE)->value('id');
        if ($existing) {
            $log[] = 'module exists: ' . self::MODULE_NAME;

            return (int) $existing;
        }

        $after = DB::table('cb_modules')->where('module_name', self::AFTER_MODULE)->where('super_module_id', self::HR_SUPER_MODULE)->value('module_order');
        $order = $after !== null ? (int) $after + 1 : 6;

        $id = DB::table('cb_modules')->insertGetId([
            'module_name' => self::MODULE_NAME, 'module_url' => null, 'icon' => 'gpp_maybe', 'module_order' => $order, 'added_by' => 'system', 'added_on' => $now,
            'created_at' => $now, 'updated_at' => $now, 'deleted' => 0, 'super_module_id' => self::HR_SUPER_MODULE,
        ]);
        $log[] = 'module added: ' . self::MODULE_NAME . " (order {$order}, below " . self::AFTER_MODULE . ')';

        return (int) $id;
    }
}
