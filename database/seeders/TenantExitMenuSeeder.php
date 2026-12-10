<?php

namespace Database\Seeders;

use App\Models\TenantExitReview;
use App\Services\TenantExitReviewService;
use App\Services\TenantReviewAccess;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantExitMenuSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $management = DB::table('cb_modules')->where('module_name', 'Management');
            $inactiveProperties = DB::table('cb_sub_modules')->where('sub_module_url', '/inactive/properties')->select('module_id');
            $moduleId = (clone $management)->whereIn('id', $inactiveProperties)->value('id') ?? $management->sole()->id;

            $tenantExit = $this->registerMenu($moduleId, '/tenant-exit', 'Tenant Exit');
            $exitedTenants = $this->registerMenu($moduleId, '/tenant-exit/exited', 'Exited Tenants');

            $reviewerRoles = array_merge([
                'field_officer', 'Field Officer', 'zone_manager', 'Zone Manager',
                'internal_auditor', 'Internal Auditor', 'directors', 'Directors',
            ], TenantExitReviewService::ASSISTANT_AUDITORS, TenantExitReviewService::ACCOUNTS_ROLES);
            $reviewerIds = $this->roleIds($reviewerRoles);
            $supportIds = $this->roleIds(TenantExitReviewService::PREPARATION_SUPPORT_ROLES);
            $this->grantAccess($tenantExit, $reviewerIds->merge($supportIds)->unique());

            // The Tenant Exit page already links to the register for all its users.
            $this->grantAccess($exitedTenants, DB::table('cb_sub_module_permissions')
                ->where('sub_module_id', $tenantExit)->distinct()->pluck('role_id'));

            $approvalControl = DB::table('cb_modules')->where('module_name', 'Approval Control')->value('id');
            if (!$approvalControl) {
                throw new \RuntimeException('Approval Control must exist before registering Tenant Exit menus.');
            }
            $this->grantAccess($this->registerMenu($approvalControl, TenantExitReview::PAGE, 'Tenant Exit Approvals'), $reviewerIds);
            $this->grantAccess($this->registerMenu($approvalControl, TenantReviewAccess::SETUP, 'Approval Setup'), $reviewerIds);
        });
    }

    private function roleIds(array $roles): \Illuminate\Support\Collection
    {
        return DB::table('cb_roles')->whereIn('name', $roles)->orWhereIn('display_name', $roles)->pluck('id');
    }

    private function registerMenu(int $moduleId, string $url, string $label): int
    {
        $menu = DB::table('cb_sub_modules')->where('sub_module_url', $url);
        $existing = $menu->first();
        if ($existing) {
            if ((int) $existing->module_id !== $moduleId || $existing->sub_module_name !== $label) {
                $menu->update(['sub_module_name' => $label, 'module_id' => $moduleId, 'updated_at' => now()]);
            }

            return $existing->id;
        }

        $now = now();

        return DB::table('cb_sub_modules')->insertGetId([
            'sub_module_url' => $url, 'sub_module_name' => $label, 'module_id' => $moduleId,
            'order' => (int) DB::table('cb_sub_modules')->where('module_id', $moduleId)->max('order') + 1,
            'added_by' => 'seeder', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function grantAccess(int $menuId, iterable $roleIds): void
    {
        foreach ($roleIds as $roleId) {
            $grant = DB::table('cb_sub_module_permissions')->where('role_id', $roleId)->where('sub_module_id', $menuId);
            if (!$grant->exists()) {
                $now = now();
                DB::table('cb_sub_module_permissions')->insert([
                    'role_id' => $roleId, 'sub_module_id' => $menuId,
                    'added_by' => 'seeder', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
