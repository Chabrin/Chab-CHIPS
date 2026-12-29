<?php

namespace Tests\Feature;

use App\Models\{Client, DebtorInvoice, InvoiceableItem, LeaseAgreement, Property, ServiceAgreement, TenantAccountTransaction, Unit};
use App\Services\WaterBillingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Event, Schema};
use Tests\TestCase;

class WaterBillingInvoicingTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        config(['database.default'=>'water_test','database.connections.water_test'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''],'accounting.post_invoice_journals'=>false]);
        DB::purge('water_test');
        Event::fake();
        foreach ([new Client,new DebtorInvoice,new InvoiceableItem,new LeaseAgreement,new Property,new ServiceAgreement,new TenantAccountTransaction,new Unit,new \App\Models\TenantPayment,new \App\Models\GlAccountSetup] as $model) {
            Schema::create($model->getTable(),function(Blueprint $table) use($model) {
                $table->id();
                if($model instanceof Property) $table->boolean('active')->default(true);
                foreach(array_diff($model->getFillable(),['id','water_policy_id','water_bill_period','water_payment_rule']) as $field) $table->text($field)->nullable();
            });
        }
        (require database_path('migrations/2026_12_28_160000_add_water_billing_policies.php'))->up();
        foreach ([
            'cb_tenant_records'=>'names',
            'sys_pm_tenants_payments_invoices' => 'date_time payment_id invoice_id amount_allocated prev_unallocated_balance new_unallocated_balance invoice_amount new_invoice_balance trans_date_time client_id tenant_id lease_id property_id unit_id sla_id zone_id field_officer_id zone_supervisor_id zone_manager_id',
            'sys_pm_recoveries'=>'offset_invoice_id type_id current_status_id amount',
            'sys_set_transactions_types'=>'item_code',
            'sys_pm_clients_returns'=>'invoice_id',
            'sys_gl_transactions'=>'date_time journal_date reference currency_id accounting_period_id trans_details current_status_id trans_type_id entered_by',
            'sys_gl_transactions_91_repeat'=>'parent_id account_id entry_type narration amount',
        ] as $table=>$fields) {
            Schema::create($table,function(Blueprint $t) use($fields){$t->id();foreach(explode(' ',$fields) as $field)$t->text($field)->nullable();});
        }
        DB::table('sys_gl_accounts_setup')->insert(['id'=>1,'active_fiscal_year_id'=>1,'clients_bank_account_id'=>101,'earned_commission_acc_id'=>102,'business_bank_account_id'=>103]);

        DB::table('sys_pm_properties')->insert([
            ['id'=>1,'property_name'=>'Previous actual','client_id'=>10],
            ['id'=>2,'property_name'=>'Fixed','client_id'=>10],
        ]);
        DB::table('sys_pm_units')->insert([
            ['id'=>1,'property_id'=>1,'unit_code'=>'P1-A','rent_amount'=>17000,'vat_able'=>'No'],
            ['id'=>2,'property_id'=>2,'unit_code'=>'P2-A','rent_amount'=>25000,'vat_able'=>'No'],
        ]);
        DB::table('sys_pm_lease_agreements')->insert([
            ['id'=>1,'property_id'=>1,'unit_id'=>1,'tenant_id'=>1,'client_id'=>10,'lease_status'=>'Terminated','current_status_id'=>28,'date_start'=>'2026-01-01','date_end'=>'2026-11-30'],
            ['id'=>2,'property_id'=>2,'unit_id'=>2,'tenant_id'=>2,'client_id'=>10,'lease_status'=>'Active','current_status_id'=>5,'date_start'=>'2026-01-01','date_end'=>null],
        ]);
        DB::table('sys_pm_service_agreements')->insert([
            ['id'=>1,'property_id'=>1,'client_d'=>10,'commission_percentage'=>6,'date_start'=>'2026-01-01'],
            ['id'=>2,'property_id'=>2,'client_d'=>10,'commission_percentage'=>6,'date_start'=>'2026-01-01'],
        ]);
        DB::table('sys_set_invoiceable_items')->insert(['id'=>3,'billing_code'=>'0003','item_name'=>'Water Bill','commissionable'=>'Yes','advance_payable'=>'Yes']);
    }

    private function policy(int $property,string $mode,string $rule,string $month='2026-12-01',array $rates=[]): int {
        return DB::table('property_water_billing_policies')->insertGetId([
            'property_id'=>$property,'effective_month'=>$month,'mode'=>$mode,'payment_rule'=>$rule,'unit_amounts'=>json_encode($rates)
        ]);
    }

    public function test_property_search_matches_name_and_reference_and_preserves_client_scope(): void {
        DB::table('sys_pm_properties')->where('id',1)->update(['reference_number'=>'259E']);
        DB::table('sys_pm_properties')->insert(['id'=>3,'property_name'=>'Other previous actual','reference_number'=>'259E','client_id'=>20]);
        $actor=new class {public function isAbleTo($permission){return true;}};
        $controller=app(\App\Http\Controllers\WaterBillingController::class);
        foreach (['previous','259e'] as $search) {
            $request=\Illuminate\Http\Request::create('/','GET',['q'=>$search,'client'=>10,'month'=>'2026-12']);
            $request->setUserResolver(fn()=>$actor);
            $data=$controller->index($request)->getData();
            $this->assertSame(1,$data['properties']->total());
            $this->assertEquals(1,$data['properties']->items()[0]->id);
            $this->assertSame('2026-12',$data['month']);
        }
        $request=\Illuminate\Http\Request::create('/','GET',['q'=>'%']);
        $request->setUserResolver(fn()=>$actor);
        $this->assertSame(0,$controller->index($request)->getData()['properties']->total());
    }

    public function test_one_saved_property_policy_applies_to_later_invoice_months(): void {
        $policy=$this->policy(1,'previous','fully_collected');
        foreach (['2026-12-01','2027-01-01','2027-06-01'] as $month) {
            $this->assertEquals($policy,WaterBillingService::policy(1,$month)->id);
        }
        $newPolicy=$this->policy(1,'current','advance','2027-07-01');
        $this->assertEquals($policy,WaterBillingService::policy(1,'2027-06-01')->id);
        $this->assertEquals($newPolicy,WaterBillingService::policy(1,'2027-08-01')->id);
    }

    public function test_previous_period_invoice_posts_actual_amount_to_former_tenant_and_freezes_rule(): void {
        $id=$this->policy(1,'previous','fully_collected');
        $service=app(WaterBillingService::class);
        $invoice=$service->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1500,$id);
        $this->assertSame('2026-10-01',$invoice->water_bill_period);
        $this->assertSame('2026-12-01',$invoice->returns_period);
        $this->assertSame('Water Bill FOR October 2026',$invoice->narration);
        $this->assertEquals(1500,$invoice->total_amount);
        $this->assertEquals(1500,$invoice->current_balance);
        $this->assertEquals(0,$invoice->comm_ammount);
        $this->assertEquals(0,$invoice->vat_ammount);
        $this->assertSame('collected',$invoice->water_payment_rule);
        $ledger=DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id',$invoice->id)->sole();
        $this->assertEquals(1500,$ledger->debit_amount);
        $this->assertSame('Water Bill',$ledger->pay_for);
        $this->policy(1,'current','advance','2027-01-01');
        $this->assertSame('collected',$invoice->fresh()->water_payment_rule);
        $this->assertSame('current',WaterBillingService::policy(1,'2027-01-01')->mode);
    }

    public function test_fixed_amount_is_property_specific_and_regeneration_is_idempotent(): void {
        $this->policy(1,'previous','fully_collected');
        $this->policy(2,'fixed','advance','2026-12-01',[2=>750]);
        $service=app(WaterBillingService::class);
        $this->assertSame(1,$service->generateFixed('2026-12-01','2026-12-01'));
        $this->assertSame(0,$service->generateFixed('2026-12-01','2026-12-01'));
        $invoice=DebtorInvoice::sole();
        $this->assertEquals(750,$invoice->total_amount);
        $this->assertSame('advance',$invoice->water_payment_rule);
        $this->assertEquals(2,$invoice->property_id);
        $this->assertSame(1,DB::table('sys_pm_tenants_accounts_trans')->count());
    }

    public function test_duplicate_manual_post_is_rejected_without_duplicate_debit(): void {
        $id=$this->policy(1,'previous','fully_collected');
        $service=app(WaterBillingService::class);
        $service->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1500,$id);
        try {
            $service->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1500,$id);
            $this->fail('Duplicate invoice should be rejected.');
        } catch(\RuntimeException $e) { $this->assertStringContainsString('already exists',$e->getMessage()); }
        $this->assertSame(1,DebtorInvoice::count());
        $this->assertSame(1,DB::table('sys_pm_tenants_accounts_trans')->count());
    }

    public function test_existing_legacy_water_invoice_prevents_duplicate_post(): void {
        $id=$this->policy(1,'previous','fully_collected');
        DB::table('sys_pm_debtors_invoices')->insert([
            'property_id'=>1,'unit_id'=>1,'tenant_id'=>1,'returns_period'=>'2026-12-01',
            'narration'=>'WATER BILL FOR October 2026','total_amount'=>1500,
        ]);
        try {
            app(WaterBillingService::class)->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1500,$id);
            $this->fail('Legacy invoice should prevent duplicate posting.');
        } catch(\RuntimeException $e) { $this->assertStringContainsString('already exists',$e->getMessage()); }
        $this->assertSame(1,DebtorInvoice::count());
    }

    public function test_payments_allocate_to_water_invoice_and_credit_tenant_statement(): void {
        $id=$this->policy(1,'previous','fully_collected');
        $invoice=app(WaterBillingService::class)->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1500,$id);
        foreach ([1000,500] as $i=>$amount) {
            $payment=9+$i;
            DB::table('sys_pm_tenants_payments')->insert([
                'id'=>$payment,'reference'=>'WATER-'.$payment,'payment_date'=>$i===0?'2026-12-05':'2027-01-05',
                'amount'=>$amount,'current_status_id'=>11,'invoice_id'=>$invoice->id,'created_by'=>7,
                'property_id'=>1,'unit_id'=>1,'lease_id'=>1,'tenant_id'=>1,'client_id'=>10,'sla_id'=>1,
            ]);
            $result=app(\App\Services\PaymentAllocationService::class)->manualAllocate($payment,$invoice->id);
            $this->assertTrue($result['success'],json_encode($result));
            $this->assertEquals($i===0?500:0,$invoice->fresh()->current_balance);
        }
        $this->assertEquals(9,$invoice->fresh()->current_status_id);
        $this->assertEquals(1500,DB::table('sys_pm_tenants_payments_invoices')->where('invoice_id',$invoice->id)->sum('amount_allocated'));
        $this->assertEquals(1500,DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id',$invoice->id)->where('dr_cr','CR')->sum('credit_amount'));
        $this->assertSame(2,DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id',$invoice->id)->where('dr_cr','CR')->where('pay_for','WATER BILL')->count());
    }

    public function test_excel_template_upload_is_preview_only_then_posts_on_confirmation(): void {
        $id=$this->policy(1,'previous','fully_collected');
        DB::table('sys_pm_clients')->insert([['id'=>1,'names'=>'Tenant One'],['id'=>3,'names'=>'Tenant Two'],['id'=>10,'names'=>'Example Landlord']]);
        DB::table('sys_pm_units')->insert(['id'=>3,'property_id'=>1,'unit_code'=>'P1-B','rent_amount'=>17000,'vat_able'=>'No']);
        DB::table('sys_pm_lease_agreements')->insert(['id'=>3,'property_id'=>1,'unit_id'=>3,'tenant_id'=>3,'client_id'=>10,'lease_status'=>'Active','current_status_id'=>5,'date_start'=>'2026-01-01']);
        $controller=app(\App\Http\Controllers\WaterBillingController::class);
        $actor=new class {public int $id=7; public function isAbleTo($permission){return true;}};
        $request=\Illuminate\Http\Request::create('/','GET',['month'=>'2026-12']);
        $request->setUserResolver(fn()=>$actor);
        $response=$controller->template($request,1);
        ob_start(); $response->sendContent(); $xlsx=ob_get_clean();
        $path=tempnam(sys_get_temp_dir(),'water');
        try {
            file_put_contents($path,$xlsx);
            $book=\PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($path);
            $sheet=$book->getActiveSheet();
            $this->assertEquals(1,$sheet->getCell('B1')->getValue());
            $this->assertSame('2026-12',$sheet->getCell('D1')->getValue());
            $this->assertSame('2026-10-01',$sheet->getCell('H1')->getValue());
            $this->assertEquals('Example Landlord',$sheet->getCell('B4')->getValue());
            $this->assertSame('October 2026',$sheet->getCell('B5')->getValue());
            $this->assertSame('December 2026',$sheet->getCell('B6')->getValue());
            $this->assertSame('P1-A',$sheet->getCell('A9')->getValue());
            $this->assertSame('Tenant One',$sheet->getCell('B9')->getValue());
            $this->assertEquals(1,$sheet->getCell('D9')->getValue());
            $this->assertSame('P1-B',$sheet->getCell('A10')->getValue());
            $this->assertSame('Tenant Two',$sheet->getCell('B10')->getValue());
            $this->assertEquals(3,$sheet->getCell('D10')->getValue());
            $this->assertNull($sheet->getCell('C10')->getValue());
            foreach (['A9','B9','C9','C10'] as $cell) {
                $this->assertSame('thin',$sheet->getStyle($cell)->getBorders()->getBottom()->getBorderStyle());
                $this->assertSame('thin',$sheet->getStyle($cell)->getBorders()->getRight()->getBorderStyle());
            }
            $this->assertFalse($sheet->getColumnDimension('D')->getVisible());
            $this->assertFalse($sheet->getRowDimension(1)->getVisible());
            $this->assertTrue($sheet->getProtection()->getSheet());
            $this->assertSame('unprotected',$sheet->getStyle('C9')->getProtection()->getLocked());
            $sheet->setCellValue('C9',1350);
            // An old scenario-1 template labelled November must not be posted as October.
            $sheet->setCellValue('H1','2026-11-01');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $stale=new \Illuminate\Http\UploadedFile($path,'old-water.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
            $request=\Illuminate\Http\Request::create('/','POST',['month'=>'2026-12'],[],['file'=>$stale]);
            $request->setUserResolver(fn()=>$actor);
            $controller->preview($request,1);
            $this->assertStringContainsString('Download a fresh template',session('errors')->first('file'));
            $this->assertSame(0,DebtorInvoice::count());
            $sheet->setCellValue('H1','2026-10-01');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $upload=new \Illuminate\Http\UploadedFile($path,'water.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
            $request=\Illuminate\Http\Request::create('/','POST',['month'=>'2026-12'],[],['file'=>$upload]);
            $request->setUserResolver(fn()=>$actor);
            $controller->preview($request,1);
            $this->assertEquals([1=>1350],session('preview_amounts'));
            $this->assertSame(0,DebtorInvoice::count());
            $request=\Illuminate\Http\Request::create('/','POST',['month'=>'2026-12','due'=>'2026-12-10','policy_id'=>$id,'amounts_json'=>'{"1":"1350"}']);
            $request->setUserResolver(fn()=>$actor);
            $controller->post($request,1);
            $this->assertEquals(1350,DebtorInvoice::sole()->total_amount);
        } finally { @unlink($path); }
    }

    public function test_scenario_two_template_still_uses_one_month_back(): void {
        $this->policy(1,'current','advance');
        DB::table('sys_pm_clients')->insert([['id'=>1,'names'=>'Tenant One'],['id'=>10,'names'=>'Example Landlord']]);
        $request=\Illuminate\Http\Request::create('/','GET',['month'=>'2026-12']);
        $request->setUserResolver(fn()=>new class {public int $id=7; public function isAbleTo($permission){return true;}});
        $response=app(\App\Http\Controllers\WaterBillingController::class)->template($request,1);
        ob_start(); $response->sendContent(); $xlsx=ob_get_clean();
        $path=tempnam(sys_get_temp_dir(),'water-advance');
        try {
            file_put_contents($path,$xlsx);
            $sheet=\PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($path)->getActiveSheet();
            $this->assertSame('November 2026',$sheet->getCell('B5')->getValue());
            $this->assertSame('December 2026',$sheet->getCell('B6')->getValue());
            $this->assertSame('2026-11-01',$sheet->getCell('H1')->getValue());
            $this->assertSame('thin',$sheet->getStyle('C9')->getBorders()->getBottom()->getBorderStyle());
        } finally { @unlink($path); }
    }

    public function test_template_redirects_with_explanation_instead_of_downloading_empty_sheet(): void {
        $this->policy(2,'previous','fully_collected');
        DB::table('sys_pm_lease_agreements')->where('id',2)->update(['date_start'=>'2026-12-01']);
        $request=\Illuminate\Http\Request::create('/','GET',['month'=>'2026-12']);
        $request->setUserResolver(fn()=>new class {public function isAbleTo($permission){return true;}});
        $response=app(\App\Http\Controllers\WaterBillingController::class)->template($request,2);
        $this->assertInstanceOf(\Illuminate\Http\RedirectResponse::class,$response);
        $this->assertStringContainsString('No eligible tenancies were found for October 2026',session('errors')->first('file'));
    }

    public function test_monthly_run_skips_only_the_property_with_a_faulty_water_setup(): void {
        \Illuminate\Support\Facades\Queue::fake();
        // Property 2: its first unit has a rate, its second does not. Property 3: two leases share one unit. Property 4 is fine.
        DB::table('sys_pm_properties')->insert([['id'=>3,'property_name'=>'Shared','client_id'=>10],['id'=>4,'property_name'=>'Good','client_id'=>10]]);
        foreach ([3=>[2,'P2-B'],4=>[3,'P3-A'],5=>[4,'P4-A']] as $unit=>[$property,$code]) {
            DB::table('sys_pm_units')->insert(['id'=>$unit,'property_id'=>$property,'unit_code'=>$code,'rent_amount'=>10000,'vat_able'=>'No']);
        }
        foreach ([3=>[2,3],4=>[3,4],5=>[3,4],6=>[4,5]] as $lease=>[$property,$unit]) {
            DB::table('sys_pm_lease_agreements')->insert(['id'=>$lease,'property_id'=>$property,'unit_id'=>$unit,'tenant_id'=>$lease,'client_id'=>10,'lease_status'=>'Active','current_status_id'=>5,'date_start'=>'2026-01-01']);
        }
        $this->policy(2,'fixed','advance','2026-12-01',[2=>750]);
        $this->policy(3,'fixed','advance','2026-12-01',[4=>600]);
        $this->policy(4,'fixed','advance','2026-12-01',[5=>900]);

        $run=app(WaterBillingService::class)->generateFixedForRun('2026-12-01','2026-12-01');

        $this->assertSame(1,$run['count']);
        $this->assertEquals([4],DebtorInvoice::pluck('property_id')->all());
        $this->assertSame(1,DB::table('sys_pm_tenants_accounts_trans')->count());
        $this->assertCount(2,$run['skipped']);
        $this->assertStringContainsString('Fixed',$run['skipped'][0]);
        $this->assertStringContainsString('unit P2-B',$run['skipped'][0]);
        $this->assertStringContainsString('Shared',$run['skipped'][1]);
        $this->assertStringContainsString('P3-A',$run['skipped'][1]);

        // Once the missing amount is saved, the property is billed from Water Billing without repeating anyone else
        $this->policy(2,'fixed','advance','2026-12-01',[2=>750,3=>800]);
        $this->assertSame(2,app(WaterBillingService::class)->generateFixed('2026-12-01','2026-12-01',2));
        $this->assertSame(3,DebtorInvoice::count());
    }

    public function test_missing_unit_rate_and_stale_policy_cannot_post(): void {
        $old=$this->policy(2,'fixed','advance');
        $new=$this->policy(2,'fixed','fully_collected');
        $service=app(WaterBillingService::class);
        try {
            $service->post(Property::findOrFail(2),2,'2026-12-01','2026-12-10',null,$old);
            $this->fail('Stale policy must be rejected.');
        } catch(\RuntimeException $e) { $this->assertStringContainsString('settings changed',$e->getMessage()); }
        $this->assertNull($service->post(Property::findOrFail(2),2,'2026-12-01','2026-12-10',null,$new));
        $this->assertSame(0,$service->generateFixed('2026-12-01','2026-12-01',2));
        $this->assertSame(0,DebtorInvoice::count());
    }

    public function test_previous_month_advance_and_disabled_policy(): void {
        $id=$this->policy(1,'current','advance');
        $invoice=app(WaterBillingService::class)->post(Property::findOrFail(1),1,'2026-12-01','2026-12-10',1600,$id);
        $this->assertSame('2026-11-01',$invoice->water_bill_period);
        $this->assertSame('advance',$invoice->water_payment_rule);
        $this->policy(2,'disabled','advance');
        $this->assertSame(0,app(WaterBillingService::class)->generateFixed('2026-12-01','2026-12-01',2));
        $this->expectExceptionMessage('Configure an enabled water billing policy');
        app(WaterBillingService::class)->post(Property::findOrFail(2),2,'2026-12-01','2026-12-10',500);
    }

    public function test_fixed_template_upload_saves_rates_only_then_recurs_and_blank_units_are_skipped(): void {
        DB::table('sys_pm_clients')->insert(['id'=>10,'names'=>'Example Landlord']);
        DB::table('sys_pm_units')->insert(['id'=>3,'property_id'=>2,'unit_code'=>'P2-B','unit_number'=>'02','rent_amount'=>17000]);
        DB::table('sys_pm_lease_agreements')->insert(['id'=>3,'property_id'=>2,'unit_id'=>3,'tenant_id'=>3,'client_id'=>10,'lease_status'=>'Active','current_status_id'=>5,'date_start'=>'2026-01-01']);
        $controller=app(\App\Http\Controllers\WaterBillingController::class);
        $actor=new class {public int $id=7; public function isAbleTo($permission){return true;}};
        $request=\Illuminate\Http\Request::create('/','GET',['month'=>'2026-12','kind'=>'fixed']);
        $request->setUserResolver(fn()=>$actor);
        $response=$controller->template($request,2);
        ob_start(); $response->sendContent(); $xlsx=ob_get_clean();
        $path=tempnam(sys_get_temp_dir(),'fixedwater');
        try {
            file_put_contents($path,$xlsx);
            $book=\PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($path);
            $sheet=$book->getActiveSheet();
            $this->assertSame('fixed-water-v1',$sheet->getCell('D1')->getValue());
            $this->assertSame('Example Landlord',$sheet->getCell('B4')->getValue());
            $this->assertSame('P2-A',$sheet->getCell('A9')->getValue());
            $this->assertEquals(2,$sheet->getCell('D9')->getValue());
            $this->assertNull($sheet->getCell('C10')->getValue());
            foreach (['A9','B9','C9','C10'] as $cell) {
                $this->assertSame('thin',$sheet->getStyle($cell)->getBorders()->getBottom()->getBorderStyle());
                $this->assertSame('thin',$sheet->getStyle($cell)->getBorders()->getRight()->getBorderStyle());
            }
            $sheet->setCellValue('C9',750);
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $upload=new \Illuminate\Http\UploadedFile($path,'fixed.xlsx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
            $request=\Illuminate\Http\Request::create('/','POST',['month'=>'2026-12','kind'=>'fixed'],[],['file'=>$upload]);
            $request->setUserResolver(fn()=>$actor);
            $controller->preview($request,2);
            $this->assertEquals([2=>750],session('preview_rates'));
            $this->assertSame(0,DebtorInvoice::count());
            $request=\Illuminate\Http\Request::create('/','POST',['mode'=>'fixed','effective_month'=>'2026-12','rates_json'=>'{"2":"750"}']);
            $request->setUserResolver(fn()=>$actor);
            $controller->settings($request,2);
            $this->assertSame(0,DebtorInvoice::count());
            $service=app(WaterBillingService::class);
            $this->assertSame(1,$service->generateFixed('2026-12-01','2026-12-01',2));
            $this->assertSame(1,$service->generateFixed('2027-01-01','2027-01-01',2));
            $this->assertSame(0,$service->generateFixed('2027-01-01','2027-01-01',2));
            $this->assertEquals(1500,DebtorInvoice::sum('total_amount'));
            $this->assertSame(['advance'],DebtorInvoice::distinct()->pluck('water_payment_rule')->all());
        } finally { @unlink($path); }
    }
}
