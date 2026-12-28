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

    private function invoice(string $rule, float $balance, string $waterPeriod='2026-11-01'): void {
        DB::table('sys_set_invoiceable_items')->insert(['id'=>2,'item_name'=>'Water Bill','advance_payable'=>'Yes']);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id'=>4,'property_id'=>2,'unit_id'=>2,'tenant_id'=>10,'lease_id'=>2,'client_id'=>1,
            'item_type_id'=>2,'return_type_id'=>'Water Bill','narration'=>'Water Bill FOR November 2026',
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

    public function test_partial_payment_not_remitted_and_late_full_payment_is_remitted_once(): void {
        $this->invoice('fully_collected',500);
        $this->allocate(1000,'2026-12-05');
        $this->runReturn('202612');
        $this->assertSame(0.0,$this->returned());
        $this->allocate(500,'2027-01-05');
        DB::table('sys_pm_debtors_invoices')->where('id',4)->update(['current_balance'=>0,'current_status_id'=>9]);
        $this->runReturn('202701');
        $this->assertSame(1500.0,$this->returned(202701));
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
        $this->assertSame(0.0,$this->returned());
    }

    public function test_advance_is_paid_in_full_when_unpaid_then_not_paid_again(): void {
        $this->invoice('advance',1500,'2026-12-01');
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
