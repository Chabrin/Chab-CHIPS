<?php

namespace Tests\Integration;

use App\Models\ReturnSummary;
use App\Services\ReturnStatementService;
use App\Traits\ReturnsRentLinesTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/** Native PostgreSQL, using only the connection-local temporary tables in the existing return harness. */
class HistoricalRentReturnsPostgresTest extends TestCase
{
    use PostgresReturnFixtures;

    private function seedHistorical(float $balance, ?string $arrear = 'Yes', ?int $creator = 1): void
    {
        DB::table('sys_pm_properties')->where('id', 2)->update(['acquisition_date' => '2026-11-01']);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id' => 4, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'lease_id' => 2, 'client_id' => 1, 'sla_id' => 3,
            'item_type_id' => 1, 'debtor_type_id' => '2', 'current_status_id' => $balance == 0 ? 9 : ($balance == 10000 ? 1 : 8),
            'date_time' => '2026-11-05 10:00:00', 'created_at' => '2026-11-05 10:00:00', 'date_due' => '2026-10-01',
            'returns_period' => '2026-10-01', 'created_by' => $creator, 'is_arrear_id' => $arrear,
            'total_amount' => 10000, 'current_balance' => $balance, 'narration' => 'RENT FOR October 2026', 'reference_number' => 'OCT-ARREAR-4',
        ]);
    }

    private function allocate(float $amount, string $date): void
    {
        DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id' => 4, 'amount_allocated' => $amount, 'trans_date_time' => $date, 'date_time' => $date]);
    }

    private function generator(): object
    {
        return new class {
            use ReturnsRentLinesTrait;
            public function run(string $period, int $sequence = 1): void
            {
                $date = CarbonImmutable::createFromFormat('!Ym', $period);
                $this->insertRentLines($period, $date->toDateString(), $date->endOfMonth()->format('d-M-Y'), 100, 1, $date->format('F'), $date->year, 2, $sequence);
            }
            public function count(string $period): int { return $this->countApprovedInvoices(CarbonImmutable::createFromFormat('!Ym', $period)->toDateString(), 2); }
        };
    }

    private function lines() { return DB::table('cb_returns_clients')->where('invoice_id', 4); }

    public function test_october_rent_created_and_collected_in_november_is_returned_as_arrears_without_an_october_return(): void
    {
        $this->seedHistorical(5000);
        $this->allocate(5000, '2026-11-10');
        $generator = $this->generator();
        $this->assertSame(0, $generator->count('202610'));
        $this->assertSame(1, $generator->count('202611')); // No November current rent invoice required.
        $generator->run('202610');
        $this->assertSame(0, $this->lines()->count());
        $generator->run('202611');
        $line = $this->lines()->sole();
        $this->assertSame('RENT ARREARS', $line->entry_type);
        $this->assertSame('Rent for October 2026', $line->narration);
        $this->assertEquals(202611, $line->return_period);
        $this->assertSame(5000.0, (float) $line->net_amount);
        $this->assertSame(500.0, (float) $line->commission_amount);
        $this->assertSame('OCT-ARREAR-4', $line->transaction_ref);
        $arrears = (new ReturnStatementService)->arrearsDetails(new ReturnSummary(), collect([$line]));
        $this->assertSame('Rent for October 2026', $arrears[0]['details']);
        $this->assertNotEmpty($arrears[0]['room']);
        $this->assertSame(5000.0, $arrears[0]['amount']);

        $this->allocate(5000, '2026-12-10');
        DB::table('sys_pm_debtors_invoices')->where('id', 4)->update(['current_balance' => 0, 'current_status_id' => 9]);
        $generator->run('202612');
        $this->assertSame(5000.0, (float) $this->lines()->where('return_period', 202612)->sum('net_amount'));
        $generator->run('202701');
        $this->assertSame(10000.0, (float) $this->lines()->sum('net_amount'));
        $this->assertSame(0, $generator->count('202701'));
    }

    public function test_unpaid_and_future_collections_do_not_appear_in_the_november_return(): void
    {
        $this->seedHistorical(10000);
        $generator = $this->generator();
        $generator->run('202611');
        $this->assertSame(0, $this->lines()->count());
        $this->allocate(10000, '2026-12-03');
        DB::table('sys_pm_debtors_invoices')->where('id', 4)->update(['current_balance' => 0, 'current_status_id' => 9]);
        $generator->run('202611');
        $this->assertSame(0, $this->lines()->count());
        $generator->run('202612');
        $this->assertSame(10000.0, (float) $this->lines()->sole()->net_amount);
    }

    public function test_mini_and_main_return_do_not_pay_the_same_historical_rent_twice(): void
    {
        $this->seedHistorical(0);
        $this->allocate(10000, '2026-11-10');
        $generator = $this->generator();
        $generator->run('202611', 2);
        $this->assertSame(10000.0, (float) $this->lines()->sole()->net_amount);
        $generator->run('202611');
        $this->assertSame(10000.0, (float) $this->lines()->sum('net_amount'));
    }

    public function test_legacy_or_unmarked_invoices_without_prior_returns_are_not_swept(): void
    {
        $this->seedHistorical(0, null);
        $this->allocate(10000, '2026-11-10');
        $this->generator()->run('202611');
        $this->assertSame(0, $this->lines()->count());
        DB::table('sys_pm_debtors_invoices')->where('id', 4)->update(['is_arrear_id' => 'Yes', 'created_by' => null]);
        $this->generator()->run('202611');
        $this->assertSame(0, $this->lines()->count());
    }
}
