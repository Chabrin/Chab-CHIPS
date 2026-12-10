<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Adds the two Salary Advances pages to the menu, and the permissions behind them:
 *  - "Salary Advances" in the Payroll menu, after Akiba Deductions Upload, where HR and the accountant decide, pay and override;
 *  - "My Salary Advancements" in Self Service, after My Payslips, where staff ask for an advance and supervisors and relievers decide.
 *
 * NOT part of DatabaseSeeder. Run it once on each database, after the migration 2026_12_09_100000, with:
 *     php artisan db:seed --class=SalaryAdvancesMenuSeeder
 *
 * Who gets what is below. HR Manager ("hr_manager") and Directors ("directors") can see, enter, approve, override and change the settings;
 * the Accountant ("accountant") can see and pay. Every role that already has My Payslips gets My Salary Advancements. Changing who can do
 * what is done afterwards on the roles screen. Safe to run again: it only adds what is missing, and moves later menu entries down
 * just once (when it first adds an entry).
 */
class SalaryAdvancesMenuSeeder extends Seeder
{
    private const PAYROLL_URL = '/payroll/salary-advances';

    private const SELF_URL = '/self-service/my-salary-advancements';

    /** Permission name => what it allows. The names are what the screens check. */
    public const PERMISSIONS = [
        'read_salary_advances' => 'See all salary advance requests, the emergency overrides and the settings',
        'create_salary_advances' => 'Enter a salary advance request for a staff member',
        'approve_salary_advances' => 'Approve, lower or reject a salary advance for HR',
        'pay_salary_advances' => 'Record that a salary advance was paid, or decline to pay it',
        'override_salary_advances' => 'Give an emergency override on a salary advance, with a written reason',
        'manage_salary_advance_settings' => 'Change the salary advance settings (opening day, limits, emergencies, probation)',
    ];

    /** Role => the permissions it gets, and the Payroll menu entry goes to the same roles. */
    public const ROLES = [
        'hr_manager' => ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings'],
        'directors' => ['read_salary_advances', 'create_salary_advances', 'approve_salary_advances', 'override_salary_advances', 'manage_salary_advance_settings'],
        'accountant' => ['read_salary_advances', 'pay_salary_advances'],
    ];

    public function run(): void
    {
        $now = now();
        $log = [];

        DB::transaction(function () use ($now, &$log) {
            $payrollModule = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/helbloans')->value('module_id')
                ?: (int) DB::table('cb_modules')->where('module_name', 'Payroll Mgt')->value('id');
            if (!$payrollModule) {
                $log[] = 'The Payroll module was not found, so nothing was added.';

                return;
            }

            $payrollEntry = $this->addEntry('Salary Advances', self::PAYROLL_URL, $payrollModule, '/payroll/akiba-uploads', $now, $log);

            $selfModule = (int) DB::table('cb_sub_modules')->where('sub_module_url', '/self-service/my-payslip')->value('module_id')
                ?: (int) DB::table('cb_modules')->where('module_name', 'Self Service')->value('id');
            $selfEntry = $selfModule ? $this->addEntry('My Salary Advancements', self::SELF_URL, $selfModule, '/self-service/my-payslip', $now, $log) : null;
            if (!$selfModule) {
                $log[] = 'The Self Service module was not found, so My Salary Advancements was not added.';
            }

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
                $this->giveMenu($roleId, $payrollEntry, $roleName, $now, $log);
                foreach ($permissions as $name) {
                    $pair = ['permission_id' => $permissionIds[$name], 'role_id' => $roleId];
                    if (!DB::table('cb_permission_role')->where($pair)->exists()) {
                        DB::table('cb_permission_role')->insert($pair + ['created_at' => $now, 'updated_at' => $now]);
                        $log[] = "  {$name} given to {$roleName}";
                    }
                }
            }

            // Everyone who already has My Payslips can ask for an advance and, as a supervisor or reliever, decide one
            if ($selfEntry) {
                $payslipEntry = DB::table('cb_sub_modules')->where('sub_module_url', '/self-service/my-payslip')->value('id');
                $roleIds = $payslipEntry ? DB::table('cb_sub_module_permissions')->where('sub_module_id', $payslipEntry)->pluck('role_id')->unique() : collect();
                foreach ($roleIds as $roleId) {
                    $this->giveMenu((int) $roleId, $selfEntry, 'role ' . $roleId, $now, $log);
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

    private function giveMenu(int|string $roleId, int $subModuleId, string $label, $now, array &$log): void
    {
        $pair = ['role_id' => $roleId, 'sub_module_id' => $subModuleId];
        if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
            DB::table('cb_sub_module_permissions')->insert($pair + ['added_by' => 'system', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $log[] = "  menu entry {$subModuleId} given to {$label}";
        }
    }
}
