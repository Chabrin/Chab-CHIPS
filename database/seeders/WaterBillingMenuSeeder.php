<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Expose the existing water-billing page without granting new property or invoice permissions. */
class WaterBillingMenuSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $module = DB::table('cb_modules')->where('module_name', 'Tenant Trans')->value('id');
            $permission = DB::table('cb_permissions')->where('name', 'read_properties')->value('id');
            if (!$module || !$permission) {
                throw new \RuntimeException('Tenant Trans and read_properties must exist before installing the Water Billing menu.');
            }
            $now = now();
            $menu = DB::table('cb_sub_modules')->where('sub_module_url', '/property/water-billing')->first();
            if (!$menu || (int) $menu->module_id !== (int) $module) {
                $generateOrder = DB::table('cb_sub_modules')->where('module_id', $module)->where('sub_module_name', 'Generate Invoices')->value('order');
                $order = $generateOrder === null ? (int) DB::table('cb_sub_modules')->where('module_id', $module)->max('order') + 1 : (int) $generateOrder + 1;
                // Only move the following siblings on initial insertion. A re-run preserves menu order.
                foreach (DB::table('cb_sub_modules')->where('module_id', $module)->where('order', '>=', $order)->orderByDesc('order')->get(['id','order']) as $sibling) {
                    DB::table('cb_sub_modules')->where('id', $sibling->id)->update(['order' => $sibling->order + 1]);
                }
                if ($menu) {
                    DB::table('cb_sub_modules')->where('id', $menu->id)->update(['module_id'=>$module,'order'=>$order,'sub_module_name'=>'Water Billing','updated_at'=>$now]);
                    $menuId = $menu->id;
                } else {
                    $menuId = DB::table('cb_sub_modules')->insertGetId([
                        'module_id'=>$module,'sub_module_name'=>'Water Billing','sub_module_url'=>'/property/water-billing',
                        'order'=>$order,'added_by'=>'seeder','added_on'=>$now,'created_at'=>$now,'updated_at'=>$now,
                    ]);
                }
            } else {
                $menuId = $menu->id;
            }
            foreach (DB::table('cb_permission_role')->where('permission_id', $permission)->distinct()->pluck('role_id') as $roleId) {
                $pair = ['role_id'=>$roleId,'sub_module_id'=>$menuId];
                if (!DB::table('cb_sub_module_permissions')->where($pair)->exists()) {
                    DB::table('cb_sub_module_permissions')->insert($pair + ['added_by'=>'seeder','added_on'=>$now,'created_at'=>$now,'updated_at'=>$now]);
                }
            }
        });
    }
}
