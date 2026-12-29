<?php

namespace Tests\Feature;

use App\Models\{Client, DebtorInvoice, LeaseAgreement, Property, Unit, User};
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

class WaterBillingPageTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout();
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function page(?string $mode, bool $canWrite = true, bool $posted = false): string
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->id = 7;
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => $permission === 'read_properties' || $canWrite);
        $this->actingAs($user);
        $property = (new Property)->forceFill(['id'=>1,'property_name'=>'Test property','client_id'=>10]);
        $unit = (new Unit)->forceFill(['id'=>2,'unit_code'=>'A-02','unit_number'=>'02']);
        $tenant = (new Client)->forceFill(['id'=>3,'names'=>'Example tenant']);
        $tenant->setRelation('tenantRecord', null);
        $lease = (new LeaseAgreement)->forceFill(['id'=>4,'unit_id'=>2,'lease_status'=>'Active']);
        $lease->setRelation('unit',$unit)->setRelation('tenant',$tenant);
        $invoice = (new DebtorInvoice)->forceFill(['reference_number'=>'WATER-001','total_amount'=>1500,'current_balance'=>500,'water_payment_rule'=>'fully_collected','water_bill_period'=>'2026-11-01']);
        $invoice->setRelation('unit',$unit)->setRelation('tenant',$tenant);
        return view('property.water-billing.show',[
            'property'=>$property,'month'=>'2026-12','period'=>$mode==='previous'?'2026-10-01':($mode==='current'?'2026-11-01':'2026-12-01'),
            'policy'=>$mode===null?null:(object)['id'=>1,'mode'=>$mode,'effective_month'=>'2026-12-01','payment_rule'=>$mode==='previous'?'collected':'advance'],
            'units'=>collect([$unit]),'leases'=>collect([$lease]),'rates'=>[2=>750],
            'invoices'=>$posted?collect([$invoice]):collect(),'existing'=>$posted?collect([4=>0]):collect(),'hasPolicies'=>$mode!==null,
        ])->render();
    }

    public function test_actual_water_billing_page_has_correct_periods_and_upload_controls(): void
    {
        $page=$this->page('previous');
        $this->assertStringContainsString('Water period: October 2026',$page);
        $this->assertStringContainsString('invoice month: December 2026',$page);
        $this->assertStringContainsString('Download Excel template',$page);
        $this->assertStringContainsString('name="amounts[4]"',$page);
        $this->assertStringContainsString('Confirm &amp; post water invoices',$page);
        $this->assertStringContainsString('Month to invoice or review',$page);
        $this->assertStringContainsString('Start using this method from',$page);
        $this->assertStringContainsString('Find unit or tenant',$page);
        $this->assertStringContainsString('Water period: November 2026',$this->page('current'));
    }

    public function test_fixed_water_billing_page_has_one_time_rate_upload_and_recurring_invoices(): void
    {
        $page=$this->page('fixed');
        $this->assertStringContainsString('Generate fixed water invoices',$page);
        $this->assertStringContainsString('Fixed unit rates are saved once.',$page);
        $this->assertStringContainsString('750.00',$page);
        $this->assertStringNotContainsString('Download Excel template',$page);
        $this->assertStringContainsString('Download fixed-rate Excel template',$page);
        $this->assertStringContainsString('Review fixed rates',$page);
        $this->assertStringNotContainsString('Only after tenant pays in full',$page);
        $this->assertStringNotContainsString('name="amounts[4]"',$page);
    }

    public function test_posted_invoice_is_visible_and_cannot_be_entered_again(): void
    {
        $page=$this->page('previous',true,true);
        $this->assertStringContainsString('Already invoiced',$page);
        $this->assertStringNotContainsString('name="amounts[4]"',$page);
        $this->assertStringContainsString('WATER-001',$page);
        $this->assertStringContainsString('Amount paid by tenant',$page);
        $this->assertStringContainsString('How landlord is paid',$page);
        $this->assertStringContainsString('1,500.00',$page);
        $this->assertStringContainsString('500.00',$page);
    }

    public function test_read_only_user_has_no_settings_or_posting_form(): void
    {
        $page=$this->page('previous',false);
        $this->assertStringNotContainsString('id="water-settings"',$page);
        $this->assertStringNotContainsString('id="water-post"',$page);
        $this->assertStringContainsString('Water invoice register',$page);
    }

    public function test_setup_is_one_time_and_does_not_default_to_disabled(): void
    {
        $unconfigured=$this->page(null);
        $this->assertStringContainsString('One-time setup for this property',$unconfigured);
        $this->assertSame(4,substr_count($unconfigured,'type="radio" name="mode"'));
        $this->assertStringContainsString('Pay landlord what tenants have paid',$unconfigured);
        $this->assertStringContainsString('Pay landlord last month&#039;s water bill in full',$unconfigured);
        $this->assertStringContainsString('Same water charge every month',$unconfigured);
        $this->assertStringContainsString('Pay for water from two months back. Payments for older bills count as water arrears. Partial payments count; last month&#039;s water waits until the next return.',$unconfigured);
        $this->assertStringContainsString('Do not include the same payment twice.',$unconfigured);
        $this->assertStringNotContainsString('A December return will mainly include October water payments',$unconfigured);
        $this->assertStringContainsString('If a tenant owes KES 1,000 and pays KES 600, include KES 600 in the return.',$unconfigured);
        $this->assertStringContainsString('Water not billed through CHIPS',$unconfigured);
        $this->assertStringNotContainsString('id="water-post"',$this->page('disabled'));
        $this->assertDoesNotMatchRegularExpression('/<input type="radio" name="mode"[^>]*checked/', $unconfigured);
        $this->assertStringContainsString('Setup needed',$unconfigured);
        $this->assertStringContainsString('Choose and save a billing method before creating water invoices.',$unconfigured);
        $this->assertStringNotContainsString('alert-warning',$unconfigured);
        $this->assertStringContainsString('class="wb-notice mt-3" id="water-method-help"',$unconfigured);
        $this->assertStringNotContainsString('id="water-post"',$unconfigured);
        $configured=$this->page('previous');
        $this->assertStringContainsString('Saved property setting',$configured);
        $this->assertMatchesRegularExpression('/<input type="radio" name="mode" value="previous"[^>]*checked/', $configured);
        $this->assertStringContainsString('It applies every month until authorized staff change it.',$configured);
        $this->assertDoesNotMatchRegularExpression('/<details[^>]+\bopen\b/', $configured);
    }

    public function test_property_directory_displays_search_and_paginated_results(): void
    {
        $property=(new Property)->forceFill(['id'=>1,'property_name'=>'Eastleigh','reference_number'=>'259E']);
        $properties=new \Illuminate\Pagination\LengthAwarePaginator([$property],21,20,1,['path'=>'/property/water-billing']);
        $page=view('property.water-billing.index',['properties'=>$properties,'search'=>'259E','month'=>'2026-12','clientId'=>10])->render();
        $this->assertStringContainsString('name="q"',$page);
        $this->assertStringContainsString('value="259E"',$page);
        $this->assertStringContainsString('21 properties found',$page);
        $this->assertStringContainsString('page=2',$page);
        $this->assertStringContainsString('Manage billing',$page);
        $this->assertStringContainsString('All properties',$page);
    }
}
