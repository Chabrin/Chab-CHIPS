<?php

namespace Database\Seeders;

use App\Models\UnitChange;
use App\Services\UnitChangeWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UnitChangeMenuSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $workflow = app(UnitChangeWorkflow::class);
            $roles = $workflow->roles();
            $ids = $roles->filter(fn ($role) => in_array($workflow->label($role), [
                'Director', 'Zone Manager', 'Property Manager', 'Internal Auditor', 'Assistant Auditor', 'Field Officer',
            ]))->keys();
            $module = DB::table('cb_sub_modules')->where('sub_module_url', '/tenant/movements')->value('module_id')
                ?? DB::table('cb_modules')->where('module_name', 'Management')->sole()->id;
            $approvals = DB::table('cb_modules')->where('module_name', 'Approval Control')->sole()->id;
            $this->grantAccess($this->registerMenu($approvals, UnitChange::PAGE, 'Unit Change Approvals'), $ids);
            foreach (UnitChange::LABELS as $kind => $name) {
                // A threshold override is asked for on the return and decided in Unit Change Approvals: it has no menu of its own.
                if ($kind === 'override') {
                    continue;
                }
                $url = match ($kind) {
                    'movement' => '/tenant/movements', 'rent' => '/property/escalations', default => '/unit-changes/'.$kind
                };
                $this->grantAccess($this->registerMenu($module, $url, $name), $ids);
            }
        });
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
            if (! $grant->exists()) {
                $now = now();
                DB::table('cb_sub_module_permissions')->insert([
                    'role_id' => $roleId, 'sub_module_id' => $menuId,
                    'added_by' => 'seeder', 'added_on' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
