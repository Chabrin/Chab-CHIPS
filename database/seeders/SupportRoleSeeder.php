<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\TicketSupport;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SupportRoleSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (['support_developer' => 'Support Developer', 'support_lead' => 'System Support Administrator'] as $name => $label) {
                Role::firstOrCreate(['name' => $name], ['display_name' => $label, 'description' => $label]);
            }
            $meta = ['added_by' => 'system', 'added_on' => now(), 'created_at' => now(), 'updated_at' => now()];
            foreach (['/tickets' => ['Self Service', 'My Tickets', TicketSupport::CLIENT], '/admin/tickets' => ['IT Settings', 'Support Tickets', TicketSupport::TEAM]] as $url => [$module,$label,$roles]) {
                $id = DB::table('cb_sub_modules')->where('sub_module_url', $url)->value('id');
                if (! $id) {
                    $parent = DB::table('cb_modules')->where('module_name', $module)->firstOrFail();
                    $id = DB::table('cb_sub_modules')->insertGetId($meta + ['module_id' => $parent->id, 'sub_module_name' => $label, 'sub_module_url' => $url, 'order' => 99]);
                }
                $allowed = Role::whereIn('name', $roles)->pluck('id');
                if ($allowed->isEmpty()) {
                    throw new \RuntimeException('Missing support roles');
                }
                $links = DB::table('cb_sub_module_permissions')->where('sub_module_id', $id);
                (clone $links)->whereNotIn('role_id', $allowed)->delete();
                foreach ($allowed as $role) {
                    if (! (clone $links)->where('role_id', $role)->exists()) {
                        DB::table('cb_sub_module_permissions')->insert($meta + ['role_id' => $role, 'sub_module_id' => $id]);
                    }
                }
            }
        });
    }
}
