<?php

namespace Tests\Integration;

use App\Traits\ReturnsRentLinesTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

class WaterBillingReturnsPostgresTest extends TestCase
{
    use PostgresReturnFixtures;

    private function invoice(string $rule, float $balance, string $waterPeriod='2026-10-01'): void {
        DB::table('sys_set_invoiceable_items')->insert(['id'=>2,'item_name'=>'Water Bill','advance_payable'=>'Yes']);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id'=>4,'property_id'=>2,'unit_id'=>2,'tenant_id'=>10,'lease_id'=>2,'client_id'=>1,
            'item_type_id'=>2,'return_type_id'=>'Water Bill','narration'=>'Water Bill FOR '.CarbonImmutable::parse($waterPeriod)->format('F Y'),
            'created_by'=>1,'debtor_type_id'=>'2','current_status_id'=>$balance===0.0?9:8,
            'returns_period'=>'2026-12-01','total_amount'=>1500,'current_balance'=>$balance,'reference_number'=>'WATER-4',
            'water_policy_id'=>1,'water_payment_rule'=>$rule,'water_bill_period'=>$waterPeriod,
        ]);
    }

    private function allocate(float $amount,string $date): void {
        DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id'=>4,'amount_allocated'=>$amount,'trans_date_time'=>$date,'date_time'=>$date]);
    }

    private function runReturn(string $period,int $sequence=1): void {
        $generator=new class {
            use ReturnsRentLinesTrait;
            public function run(string $period,int $sequence): void {
                $date=CarbonImmutable::createFromFormat('!Ym',$period);
                $this->insertRentLines($period,$date->toDateString(),$date->format('d-M-Y'),100,1,$date->format('F'),$date->year,2,$sequence);
            }
        };
        $generator->run($period,$sequence);
    }

    private function returned(?int $period=null): float {
        return (float) DB::table('cb_returns_clients')->where('invoice_id',4)->when($period,fn($q)=>$q->where('return_period',$period))->sum('net_amount');
    }

    public function test_partial_payment_is_remitted_and_late_payment_is_remitted_once(): void {
        $this->invoice('collected',500);
        $this->allocate(1000,'2026-12-05');
        $this->runReturn('202612');
        $this->assertSame(1000.0,$this->returned(202612));
        $this->assertSame('Water Bill',DB::table('cb_returns_clients')->where('invoice_id',4)->where('return_period',202612)->value('entry_type'));
        $this->allocate(500,'2027-01-05');
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['current_balance'=>0,'current_status_id'=>9]);
        $this->runReturn('202701');
        $this->assertSame(500.0,$this->returned(202701));
        $this->assertSame('WATER BILL ARREARS',DB::table('cb_returns_clients')->where('invoice_id',4)->where('return_period',202701)->value('entry_type'));
        $this->runReturn('202701',2);
        $this->runReturn('202702');
        $this->assertSame(1500.0,$this->returned());
    }

    public function test_later_collection_does_not_backdate_to_december(): void {
        $this->invoice('fully_collected',0);
        $this->allocate(1000,'2026-12-05');
        $this->allocate(500,'2027-01-05');
        $this->runReturn('202612');
        $this->assertSame(1000.0,$this->returned());
    }

    public function test_early_payment_for_last_month_is_held_until_the_next_return(): void {
        // An existing invoice created under the former one-month offset must retain its actual water month.
        $this->invoice('collected',1000,'2026-11-01');
        $this->allocate(500,'2026-12-01');
        DB::table('sys_pm_debtors_invoices')->where('id',3)->delete();
        $generator=new class {
            use ReturnsRentLinesTrait;
            public function countForMonth(string $month): int { return $this->countApprovedInvoices($month,2); }
        };
        $this->assertSame(0,$generator->countForMonth('2026-12-01'));
        $this->runReturn('202612');
        $this->runReturn('202612',2);
        $this->assertSame(0.0,$this->returned(202612));
        $this->assertSame(1,$generator->countForMonth('2027-01-01'));
        $this->runReturn('202701');
        $this->assertSame(500.0,$this->returned(202701));
        $this->assertSame('Water Bill',DB::table('cb_returns_clients')->where('invoice_id',4)->where('return_period',202701)->value('entry_type'));
        $this->runReturn('202701',2);
        $this->runReturn('202702');
        $this->assertSame(500.0,$this->returned());
    }

    public function test_advance_is_paid_in_full_when_unpaid_then_not_paid_again(): void {
        $this->invoice('advance',1500,'2026-11-01');
        $this->runReturn('202612');
        $this->assertSame(1500.0,$this->returned());
        $this->allocate(1500,'2027-01-10');
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['current_balance'=>0,'current_status_id'=>9]);
        $this->runReturn('202701');
        $this->runReturn('202701',2);
        $this->assertSame(1500.0,$this->returned());
    }

    public function test_full_payment_can_be_returned_even_if_original_month_had_no_return(): void {
        $this->invoice('fully_collected',0);
        $this->allocate(1500,'2027-01-05');
        $this->runReturn('202701',2);
        $this->assertSame(1500.0,$this->returned());
        // Regenerating a main return for the same month must count money already on the mini.
        $this->runReturn('202701');
        $this->assertSame(1500.0,$this->returned());
    }

    public function test_current_and_older_water_collections_are_included_in_main_and_mini_without_duplicates(): void {
        $this->invoice('collected',1500,'2026-09-01');
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['returns_period'=>'2026-11-01']);
        $this->allocate(400,'2026-12-05');
        $this->runReturn('202612');
        $this->assertSame(400.0,$this->returned(202612));
        $line=DB::table('cb_returns_clients')->where('invoice_id',4)->sole();
        $this->assertSame('WATER BILL ARREARS',$line->entry_type);
        $this->assertStringContainsString('September 2026 (invoiced November 2026)',$line->narration);
        $this->assertSame(400.0,(float)$line->amount_payable_landlord);
        $this->allocate(350,'2026-12-20');
        $this->runReturn('202612',2);
        $this->assertSame(750.0,$this->returned(202612));
        $this->runReturn('202612',3);
        $this->assertSame(750.0,$this->returned());
        $this->allocate(750,'2027-01-03');
        $this->runReturn('202701');
        $this->assertSame(750.0,$this->returned(202701));
        $this->assertSame(1500.0,$this->returned());
    }

    public function test_current_water_month_collected_after_main_stays_current_on_mini(): void {
        $this->invoice('collected',1500);
        $this->runReturn('202612');
        $this->allocate(200,'2026-12-20');
        $this->runReturn('202612',2);
        $this->assertSame(200.0,$this->returned());
        $this->assertSame('Water Bill',DB::table('cb_returns_clients')->where('invoice_id',4)->sole()->entry_type);
    }

    public function test_normal_and_arrears_classification_uses_consumption_month_not_invoice_month(): void {
        $this->invoice('collected',700,'2026-10-01');
        // October billed early, September billed late: their invoice months must not determine arrears.
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['returns_period'=>'2026-11-01']);
        $older=(array)DB::table('sys_pm_debtors_invoices')->where('id',4)->sole();
        DB::table('sys_pm_debtors_invoices')->insert(array_replace($older,[
            'id'=>5,'water_bill_period'=>'2026-09-01','returns_period'=>'2026-12-01',
            'reference_number'=>'WATER-5','narration'=>'Water Bill FOR September 2026','current_balance'=>1200,
        ]));
        $this->allocate(800,'2026-12-01');
        DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id'=>5,'amount_allocated'=>300,'trans_date_time'=>'2026-12-01']);
        $this->runReturn('202612');
        $current=DB::table('cb_returns_clients')->where('invoice_id',4)->sole();
        $arrears=DB::table('cb_returns_clients')->where('invoice_id',5)->sole();
        $this->assertSame('Water Bill',$current->entry_type);
        $this->assertStringContainsString('Water Bill for October 2026',$current->narration);
        $this->assertSame(800.0,(float)$current->net_amount);
        $this->assertSame('WATER BILL ARREARS',$arrears->entry_type);
        $this->assertStringContainsString('Water Bill Arrears for September 2026',$arrears->narration);
        $this->assertSame(300.0,(float)$arrears->net_amount);
    }

    public function test_unpaid_managed_water_does_not_prevent_other_tenant_water_collections(): void {
        $this->invoice('collected',1500);
        DB::table('sys_pm_units')->insert(['id'=>3,'unit_code'=>'P2-2','vat_able'=>'No']);
        DB::table('cb_tenant_records')->insert(['id'=>11,'names'=>'Another tenant']);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id'=>5,'property_id'=>2,'unit_id'=>3,'tenant_id'=>11,'lease_id'=>3,'client_id'=>1,
            'item_type_id'=>2,'return_type_id'=>'Water Bill','created_by'=>1,'debtor_type_id'=>'2','current_status_id'=>8,
            'returns_period'=>'2026-12-01','total_amount'=>800,'current_balance'=>300,'reference_number'=>'WATER-5',
            'water_policy_id'=>1,'water_payment_rule'=>'collected','water_bill_period'=>'2026-10-01',
        ]);
        DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id'=>5,'amount_allocated'=>500,'trans_date_time'=>'2026-12-15']);
        $this->runReturn('202612');
        $this->assertSame(0.0,$this->returned());
        $this->assertSame(500.0,(float)DB::table('cb_returns_clients')->where('invoice_id',5)->sum('net_amount'));
    }

    public function test_main_return_precheck_accepts_an_older_water_invoice_with_new_collections(): void {
        $this->invoice('collected',1500,'2026-09-01');
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['returns_period'=>'2026-11-01']);
        DB::table('sys_pm_debtors_invoices')->where('id',3)->delete();
        $this->allocate(125,'2026-12-01');
        $generator=new class {
            use ReturnsRentLinesTrait;
            public function countForMonth(): int { return $this->countApprovedInvoices('2026-12-01',2); }
        };
        $this->assertSame(1,$generator->countForMonth());
    }

    public function test_old_fixed_full_collection_snapshot_uses_advance_without_rewriting_invoice(): void {
        DB::statement('CREATE TEMP TABLE property_water_billing_policies (id bigint, mode text) ON COMMIT DROP');
        DB::table('property_water_billing_policies')->insert(['id'=>1,'mode'=>'fixed']);
        $this->invoice('fully_collected',1500,'2026-12-01');
        $this->runReturn('202612');
        $this->assertSame(1500.0,$this->returned());
        $this->assertSame('fully_collected',DB::table('sys_pm_debtors_invoices')->where('id',4)->value('water_payment_rule'));
    }

    public function test_separate_utility_return_and_snapshot_override_catalogue_name(): void {
        $this->invoice('advance',1500,'2026-12-01');
        DB::table('sys_pm_clients')->where('id',1)->update(['utility_returns'=>'separate_return']);
        DB::table('sys_set_invoiceable_items')->where('id',2)->update(['item_name'=>'RENT']);
        $this->runReturn('202612');
        $line=DB::table('cb_returns_clients')->where('invoice_id',4)->sole();
        $this->assertSame('RU1202612LAN-OLDP2',$line->return_code);
        $this->assertSame('Water Bill',$line->entry_type);
        $this->assertSame(1500.0,(float)$line->net_amount);
        $this->assertSame(0.0,(float)$line->commission_amount);
    }
}
