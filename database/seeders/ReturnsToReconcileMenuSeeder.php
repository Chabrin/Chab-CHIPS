<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReturnsToReconcileMenuSeeder extends Seeder
{
    /**
     * Add "Returns to Reconcile" (/accounting/returns-to-reconcile) under the Accounting module and give it to the roles that
     * can already open Create Payment Voucher (the accounts team that pays returns). Also create the reconcile_returns
     * permission, who may add late expenses to an approved return, granted to the same roles and to directors; more roles can
     * be given it in the role settings. Safe to re-run: the sub-module is matched by URL, the permission by name and the
     * grants by pair. After running it, clear the cache (php artisan cache:clear) and sign in again.
     */
    public function run(): void
    {
        $now = now();

        $moduleId = DB::table('cb_modules')->where('module_name', 'Accounting')->value('id');
        if (!$moduleId) {
            return;
        }

        $existing = DB::table('cb_sub_modules')->where('sub_module_url', '/accounting/returns-to-reconcile')->first();
        $voucherPage = DB::table('cb_sub_modules')->where('sub_module_url', '/create/payment/voucher')->first();

        DB::table('cb_sub_modules')->updateOrInsert(
            ['sub_module_url' => '/accounting/returns-to-reconcile'],
            [
                'sub_module_name' => 'Returns to Reconcile',
                'icon' => $voucherPage->icon ?? 'file',
                'order' => $existing->order ?? (int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1,
                'added_by' => 'amos',
                'added_on' => $now,
                'module_id' => $moduleId,
                'created_at' => $existing->created_at ?? $now,
                'updated_at' => $now,
            ]
        );

        $subModuleId = DB::table('cb_sub_modules')->where('sub_module_url', '/accounting/returns-to-reconcile')->value('id');
        $roleIds = $voucherPage ? DB::table('cb_sub_module_permissions')->where('sub_module_id', $voucherPage->id)->pluck('role_id') : collect();

        foreach ($roleIds as $roleId) {
            $pair = ['role_id' => $roleId, 'sub_module_id' => $subModuleId];
            if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
                DB::table('cb_sub_module_permissions')->insert($pair + ['added_on' => $now, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        DB::table('cb_permissions')->upsert([[
            'name' => 'reconcile_returns',
            'display_name' => 'reconcile_returns',
            'module_id' => $moduleId,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['name'], ['display_name', 'module_id', 'updated_at']);

        $permissionId = DB::table('cb_permissions')->where('name', 'reconcile_returns')->value('id');
        $directorRoleId = DB::table('cb_roles')->where('name', 'directors')->value('id');

        if ($permissionId) {
            foreach ($roleIds->push($directorRoleId)->filter()->unique() as $roleId) {
                DB::table('cb_permission_role')->upsert([[
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]], ['permission_id', 'role_id'], ['updated_at']);
            }
        }
    }
}
