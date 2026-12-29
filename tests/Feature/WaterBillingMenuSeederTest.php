<?php

namespace Tests\Feature;

use Database\Seeders\WaterBillingMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WaterBillingMenuSeederTest extends TestCase
{
    public function test_menu_is_added_after_generate_invoices_only_for_existing_property_read_roles(): void
    {
        config(['database.default'=>'water_menu_test','database.connections.water_menu_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('water_menu_test');
        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->string('module_name'); });
        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id(); $t->integer('module_id'); $t->string('sub_module_name'); $t->string('sub_module_url'); $t->integer('order');
            $t->string('added_by')->nullable(); $t->dateTime('added_on')->nullable(); $t->timestamps();
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->integer('role_id'); $t->integer('sub_module_id'); $t->string('added_by')->nullable(); $t->dateTime('added_on')->nullable(); $t->timestamps();
        });
        Schema::create('cb_permissions', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_permission_role', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('role_id'); });
        DB::table('cb_modules')->insert(['id'=>1,'module_name'=>'Tenant Trans']);
        DB::table('cb_sub_modules')->insert([
            ['module_id'=>1,'sub_module_name'=>'Generate Invoices','sub_module_url'=>'/generate','order'=>6],
            ['module_id'=>1,'sub_module_name'=>'Bank Statements','sub_module_url'=>'/tenant/bank-statements','order'=>7],
        ]);
        DB::table('cb_permissions')->insert([['id'=>1,'name'=>'read_properties'],['id'=>2,'name'=>'create_invoices']]);
        DB::table('cb_permission_role')->insert([['permission_id'=>1,'role_id'=>4],['permission_id'=>1,'role_id'=>5],['permission_id'=>2,'role_id'=>8]]);
        $this->seed(WaterBillingMenuSeeder::class);
        $this->seed(WaterBillingMenuSeeder::class);
        $this->assertSame(['Generate Invoices','Water Billing','Bank Statements'],DB::table('cb_sub_modules')->orderBy('order')->pluck('sub_module_name')->all());
        $id=DB::table('cb_sub_modules')->where('sub_module_url','/property/water-billing')->sole()->id;
        $this->assertEquals([4,5],DB::table('cb_sub_module_permissions')->where('sub_module_id',$id)->orderBy('role_id')->pluck('role_id')->all());
        $this->assertSame(3,DB::table('cb_permission_role')->count());
    }
}
