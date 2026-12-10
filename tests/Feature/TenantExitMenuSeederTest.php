<?php

namespace Tests\Feature;

use Database\Seeders\TenantExitMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantExitMenuSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cb_modules', function (Blueprint $table) {
            $table->id();
            $table->string('module_name');
        });
        Schema::create('cb_sub_modules', function (Blueprint $table) {
            $table->id();
            $table->string('sub_module_name');
            $table->string('sub_module_url')->unique();
            $table->unsignedBigInteger('module_id');
            $table->integer('order');
            $table->string('added_by')->nullable();
            $table->timestamp('added_on')->nullable();
            $table->timestamps();
        });
        Schema::create('cb_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name');
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('sub_module_id');
            $table->string('added_by')->nullable();
            $table->timestamp('added_on')->nullable();
            $table->timestamps();
            $table->unique(['role_id', 'sub_module_id']);
        });
        Schema::create('cb_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('cb_permission_role', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        DB::table('cb_modules')->insert([
            ['id' => 1, 'module_name' => 'Management'],
            ['id' => 3, 'module_name' => 'Approval Control'],
        ]);
        DB::table('cb_permissions')->insert(['id' => 1, 'name' => 'reconcile_tenant_exit_charges']);
        DB::table('cb_permission_role')->insert(['permission_id' => 1, 'role_id' => 17]);
        DB::table('cb_roles')->insert([
            ['id' => 10, 'name' => 'legacy_director_role', 'display_name' => 'Directors'],
            ['id' => 11, 'name' => 'field_officer', 'display_name' => 'Field Officer'],
            ['id' => 12, 'name' => 'guest', 'display_name' => 'Guest'],
            ['id' => 14, 'name' => 'zone_manager', 'display_name' => 'Zone Manager'],
            ['id' => 15, 'name' => 'internal_auditor', 'display_name' => 'Internal Auditor'],
            ['id' => 16, 'name' => 'assistant_internal_auditor', 'display_name' => 'Assistant Internal Auditor'],
            ['id' => 17, 'name' => 'finance_user', 'display_name' => 'Accountant'],
        ]);
    }

    public function test_all_four_links_are_available_to_each_tenant_exit_role_after_reseeding(): void
    {
        $this->seed(TenantExitMenuSeeder::class);
        $this->seed(TenantExitMenuSeeder::class);

        $links = DB::table('cb_sub_modules')->where('module_id', 1)->orderBy('order')->get();
        $this->assertSame(['Tenant Exit', 'Exited Tenants'], $links->pluck('sub_module_name')->all());
        $this->assertSame(['/tenant-exit', '/tenant-exit/exited'], $links->pluck('sub_module_url')->all());
        $approvalLinks = DB::table('cb_sub_modules')->where('module_id', 3)->orderBy('order')->get();
        $this->assertSame(['/approvals/tenant-exits', '/approvals/setup'], $approvalLinks->pluck('sub_module_url')->all());
        foreach ($links->concat($approvalLinks) as $link) {
            $this->assertSame([10, 11, 14, 15, 16, 17], DB::table('cb_sub_module_permissions')
                ->where('sub_module_id', $link->id)->orderBy('role_id')->pluck('role_id')->all());
        }
        $this->assertSame([17], DB::table('cb_permission_role')->where('permission_id', 1)->pluck('role_id')->all());
    }

    public function test_existing_link_keeps_its_id_and_grants_when_moved_to_the_visible_management_menu(): void
    {
        DB::table('cb_modules')->insert(['id' => 2, 'module_name' => 'Management']);
        DB::table('cb_sub_modules')->insert([
            ['id' => 3, 'sub_module_name' => 'Inactive Properties', 'sub_module_url' => '/inactive/properties', 'module_id' => 2, 'order' => 8],
            ['id' => 4, 'sub_module_name' => 'Tenant Exit', 'sub_module_url' => '/tenant-exit', 'module_id' => 1, 'order' => 10],
        ]);
        DB::table('cb_roles')->insert(['id' => 13, 'name' => 'custom_management', 'display_name' => 'Custom Management']);
        DB::table('cb_sub_module_permissions')->insert(['sub_module_id' => 4, 'role_id' => 13, 'added_by' => 'administrator']);

        $this->seed(TenantExitMenuSeeder::class);

        $this->assertDatabaseHas('cb_sub_modules', ['id' => 4, 'module_id' => 2, 'sub_module_url' => '/tenant-exit', 'order' => 10]);
        $this->assertDatabaseHas('cb_sub_module_permissions', ['sub_module_id' => 4, 'role_id' => 13, 'added_by' => 'administrator']);
        $exited = DB::table('cb_sub_modules')->where('sub_module_url', '/tenant-exit/exited')->sole();
        $this->assertSame(2, $exited->module_id);
        $this->assertDatabaseHas('cb_sub_module_permissions', ['sub_module_id' => $exited->id, 'role_id' => 13]);
    }
}
