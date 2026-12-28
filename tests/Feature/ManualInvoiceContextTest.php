<?php

namespace Tests\Feature;

use App\Http\Controllers\ManualInvoiceContextController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ManualInvoiceContextTest extends TestCase
{
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'manual_invoice_context_test', 'database.connections.manual_invoice_context_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('manual_invoice_context_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Event::fake();
        $this->travelTo(now()->setDate(2026, 11, 20)->startOfDay());
        foreach ([
            'josya_users' => 'name block', 'cb_roles' => 'name is_global', 'cb_role_user' => 'role_id user_id',
            'cb_sub_modules' => 'sub_module_url', 'cb_sub_module_permissions' => 'role_id sub_module_id',
            'sys_user_staff_links' => 'user_id staff_id', 'sys_set_zones' => 'zone_manager_id zone_supervisor_id',
            'sys_pm_properties' => 'active property_name reference_number acquisition_date field_officer_id zone_manager_id zone_supervisor_id zone_id',
            'sys_pm_units' => 'property_id unit_code unit_name rent_amount',
            'sys_pm_clients' => 'type_id names mobile_number reference_number pin_number national_id passport_number',
            'cb_tenant_records' => 'names phone kra_pin national_id passport_number',
            'sys_pm_lease_agreements' => 'tenant_id property_id unit_id lease_status ref_number date_start date_end current_status_id',
            'sys_pm_lease_agreements_27_repeat' => 'parent_id item_id amount',
            'sys_set_invoiceable_items' => 'item_name billing_code applies_to',
            'sys_pm_debtors_invoices' => 'tenant_id property_id unit_id lease_id debtor_type_id current_status_id current_balance total_amount item_type_id return_type_id narration returns_period reference_number',
        ] as $name => $fields) {
            Schema::create($name, function (Blueprint $t) use ($fields) {
                $t->id();
                foreach (explode(' ', $fields) as $field) {
                    if (in_array($field, ['active', 'block', 'is_global', 'type_id', 'debtor_type_id', 'current_status_id'], true) || str_ends_with($field, '_id') && $field !== 'national_id' && $field !== 'return_type_id') $t->integer($field)->nullable();
                    elseif (in_array($field, ['rent_amount', 'amount', 'total_amount', 'current_balance'], true)) $t->decimal($field,18,2)->nullable();
                    else $t->text($field)->nullable();
                }
            });
        }
        DB::table('josya_users')->insert(['id'=>7,'name'=>'Accountant','block'=>0]);
        DB::table('cb_roles')->insert(['id'=>7,'name'=>'accountant','is_global'=>1]);
        DB::table('cb_role_user')->insert(['role_id'=>7,'user_id'=>7]);
        DB::table('cb_sub_modules')->insert(['id'=>1,'sub_module_url'=>'/tenants/invoiceitems']);
        DB::table('cb_sub_module_permissions')->insert(['role_id'=>7,'sub_module_id'=>1]);
        DB::table('sys_pm_properties')->insert([['id'=>1,'active'=>1,'property_name'=>'Sunrise Court','reference_number'=>'P01','acquisition_date'=>'2026-11-01','field_officer_id'=>99],['id'=>2,'active'=>1,'property_name'=>'Greenview Court','reference_number'=>'P02','acquisition_date'=>'2026-08-01','field_officer_id'=>100]]);
        DB::table('sys_pm_units')->insert([['id'=>1,'property_id'=>1,'unit_code'=>'A12','unit_name'=>'12','rent_amount'=>25000],['id'=>2,'property_id'=>2,'unit_code'=>'B04','unit_name'=>'4','rent_amount'=>32000]]);
        DB::table('sys_pm_clients')->insert(['id'=>1,'type_id'=>2,'names'=>'John Kamau','reference_number'=>'TEN001','mobile_number'=>'0700000000','national_id'=>'TEST123']);
        DB::table('cb_tenant_records')->insert(['id'=>1,'names'=>'John Kamau','phone'=>'0700000000']);
        DB::table('sys_pm_lease_agreements')->insert([
            ['id'=>1,'tenant_id'=>1,'property_id'=>1,'unit_id'=>1,'lease_status'=>'Active','ref_number'=>'LEASE1','date_start'=>'2026-11-01','current_status_id'=>5],
            ['id'=>2,'tenant_id'=>1,'property_id'=>2,'unit_id'=>2,'lease_status'=>'Terminated','ref_number'=>'LEASE2','date_start'=>'2026-08-01','current_status_id'=>5],
            ['id'=>3,'tenant_id'=>1,'property_id'=>1,'unit_id'=>1,'lease_status'=>'Cancelled','ref_number'=>'LEASE3','date_start'=>'2026-07-01','current_status_id'=>5],
        ]);
        DB::table('sys_set_invoiceable_items')->insert(['id'=>24,'item_name'=>'RENT','billing_code'=>'0024','applies_to'=>'TENANT']);
        DB::table('sys_pm_lease_agreements_27_repeat')->insert(['parent_id'=>2,'item_id'=>24,'amount'=>20000]);
        DB::table('sys_pm_debtors_invoices')->insert(['id'=>11,'tenant_id'=>1,'property_id'=>1,'unit_id'=>1,'lease_id'=>1,'debtor_type_id'=>2,'current_status_id'=>8,'current_balance'=>5000,'total_amount'=>25000,'return_type_id'=>'RENT','narration'=>'RENT FOR October 2026','returns_period'=>'2026-10-01','reference_number'=>'OLD-RENT']);
        $this->actor = User::findOrFail(7);
        $this->actingAs($this->actor);
    }

    private function request(string $action, array $data): array
    {
        $request = Request::create('/', 'GET', $data);
        $request->setUserResolver(fn () => $this->actor);
        return app(ManualInvoiceContextController::class)->$action($request)->getData(true);
    }

    public function test_search_by_property_unit_tenant_and_status_and_exact_prefill(): void
    {
        $this->assertSame([1], array_column($this->request('search',['q'=>'Sunrise A12 Kamau'])['results'],'lease_id'));
        $this->assertSame([2], array_column($this->request('search',['tenant_id'=>1,'status'=>'former'])['results'],'lease_id'));
        $this->assertSame([1,2], array_column($this->request('search',['q'=>'TEN001'])['results'],'lease_id'));
        $this->assertSame([1], array_column($this->request('search',['lease_id'=>1])['results'],'lease_id'));
        $this->assertSame([], $this->request('search',['q'=>'%%'])['results']);
        DB::table('sys_pm_clients')->where('id',1)->update(['type_id'=>null]);
        $this->assertSame([1,2], array_column($this->request('search',['q'=>'TEN001'])['results'],'lease_id'));
    }

    public function test_preview_reports_existing_invoice_and_does_not_infer_historical_amount(): void
    {
        $preview = $this->request('preview',['lease_id'=>1,'item_type_id'=>24,'billing_month'=>'2026-10']);
        $this->assertSame('OLD-RENT',$preview['duplicate']['reference']);
        $this->assertStringContainsString('/tenants/invoiceitems/', $preview['duplicate']['url']);
        $this->assertEquals(5000,$preview['outstanding_invoices']);
        $this->assertNull($preview['suggested_amount']);
        $this->assertEquals(25000,$this->request('preview',['lease_id'=>1,'item_type_id'=>24,'billing_month'=>'2026-11'])['suggested_amount']);
        $old = $this->request('preview',['lease_id'=>2,'item_type_id'=>24,'billing_month'=>'2026-09']);
        $this->assertEquals(20000,$old['rent_reference']);
        $this->assertNull($old['suggested_amount']);
        $this->assertSame(1,DB::table('sys_pm_debtors_invoices')->count());
    }

    public function test_staff_cannot_search_or_preview_an_unassigned_property(): void
    {
        DB::table('cb_roles')->where('id',7)->update(['is_global'=>0]);
        DB::table('sys_user_staff_links')->insert(['user_id'=>7,'staff_id'=>99]);
        $this->assertSame([1],array_column($this->request('search',['tenant_id'=>1])['results'],'lease_id'));
        try { $this->request('preview',['lease_id'=>2]); $this->fail('Expected property scope denial'); }
        catch (HttpException $e) { $this->assertSame(404,$e->getStatusCode()); }
    }

    public function test_menu_permission_is_required_for_lookup(): void
    {
        DB::table('cb_sub_module_permissions')->delete();
        try { $this->request('search',['q'=>'Kamau']); $this->fail('Expected permission denial'); }
        catch (HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
    }
}
