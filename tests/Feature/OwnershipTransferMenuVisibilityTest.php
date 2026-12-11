<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Transfer Ownership sidebar entry shows only to a role that has the page and the view permission, so nobody is
 * offered a menu item that ends in a 403.
 */
class OwnershipTransferMenuVisibilityTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    private const ROLE = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout();

        foreach (['cb_modules', 'cb_super_modules', 'cb_sub_modules', 'cb_sub_module_permissions'] as $table) {
            Schema::drop($table);
        }
        Schema::create('cb_modules', function (Blueprint $t) {
            $t->id();
            $t->string('module_name');
            $t->string('icon')->nullable();
            $t->string('module_url')->nullable();
            $t->integer('module_order')->nullable();
            $t->integer('super_module_id')->nullable();
        });
        Schema::create('cb_super_modules', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('icon')->nullable();
            $t->integer('order')->nullable();
        });
        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id();
            $t->string('sub_module_name');
            $t->string('sub_module_url')->nullable();
            $t->integer('module_id')->nullable();
            $t->integer('order')->nullable();
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('sub_module_id');
        });
        Schema::create('cb_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('cb_permission_role', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('permission_id');
        });
        Schema::create('cb_permission_user', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('user_id');
            $t->string('user_type')->nullable();
        });

        DB::table('cb_super_modules')->insert(['id' => 1, 'name' => 'Management', 'order' => 1]);
        DB::table('cb_modules')->insert(['id' => 16, 'module_name' => 'Property Actions', 'module_order' => 1, 'super_module_id' => 1]);
        DB::table('cb_sub_modules')->insert([
            ['id' => 1, 'sub_module_name' => 'Transfer Ownership', 'sub_module_url' => '/property/ownership-transfers', 'module_id' => 16, 'order' => 1],
            ['id' => 2, 'sub_module_name' => 'Properties', 'sub_module_url' => '/property/properties', 'module_id' => 16, 'order' => 2],
        ]);
        DB::table('cb_sub_module_permissions')->insert([['role_id' => self::ROLE, 'sub_module_id' => 1], ['role_id' => self::ROLE, 'sub_module_id' => 2]]);
        DB::table('cb_role_user')->insert(['user_id' => 1, 'role_id' => self::ROLE]);
        DB::table('cb_permissions')->insert(['id' => 1, 'name' => 'view_property_transfers']);

        $this->actingAs((new User())->forceFill(['id' => 1, 'block' => 0]));
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function sidebarEntries(): array
    {
        $view = view('layouts.main');
        $view->render();

        return collect($view->getData()['superModuleMenus'])->flatMap(fn ($group) => collect($group['modules'])->flatMap(fn ($module) => $module['submenus']))
            ->pluck('sub_module_name')->all();
    }

    public function test_a_role_with_the_page_but_not_the_view_permission_does_not_see_the_entry(): void
    {
        $this->assertSame(['Properties'], $this->sidebarEntries());
    }

    public function test_a_role_with_the_page_and_the_view_permission_sees_the_entry(): void
    {
        DB::table('cb_permission_role')->insert(['role_id' => self::ROLE, 'permission_id' => 1]);

        $this->assertSame(['Transfer Ownership', 'Properties'], $this->sidebarEntries());
    }
}
