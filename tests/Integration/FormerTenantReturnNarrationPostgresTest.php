<?php

namespace Tests\Integration;

use App\Exports\ReturnStatementExport;
use App\Models\ReturnClient;
use App\Models\ReturnSummary;
use App\Services\ReturnStatementService;
use App\Traits\ReturnsRentLinesTrait;
use App\Traits\ReturnsSummaryTrait;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

class FormerTenantReturnNarrationPostgresTest extends TestCase
{
    use PostgresReturnFixtures;

    public function test_december_return_excludes_rent_after_november_exit_even_if_invoice_remains_open(): void
    {
        DB::statement('CREATE TEMP TABLE cb_tenant_history (property_id bigint, unit_id bigint, tenant_id bigint, exit_date date) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_pm_lease_agreements (id bigint, date_start date) ON COMMIT DROP');
        DB::table('cb_tenant_history')->insert(['property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'exit_date' => '2026-11-30']);
        DB::table('sys_pm_lease_agreements')->insert([['id' => 2, 'date_start' => '2026-01-01'], ['id' => 3, 'date_start' => '2026-12-01']]);
        $invoices = DB::table('sys_pm_debtors_invoices');
        $invoices->where('id', 3)->update(['total_amount' => 35000, 'current_balance' => 35000]);
        $generator = new class {
            use ReturnsRentLinesTrait;
            public function run(): int
            {
                $this->insertRentLines('202612', '2026-12-01', '05-Dec-2026', 100, 1, 'December', 2026, 2);
                return $this->countApprovedInvoices('2026-12-01', 2);
            }
        };
        $this->assertSame(0, $generator->run());
        $this->assertSame(0, DB::table('cb_returns_clients')->where('property_id', 2)->count());
        DB::table('cb_tenant_history')->update(['exit_date' => '2026-12-10']);
        $this->assertSame(0, $generator->run());
        $this->assertSame(0, DB::table('cb_returns_clients')->where('property_id', 2)->count());
        DB::table('cb_tenant_history')->update(['exit_date' => '2026-12-11']);
        $this->assertSame(1, $generator->run());
        $this->assertSame('RENT CURRENT', DB::table('cb_returns_clients')->where('invoice_id', 3)->value('entry_type'));
        DB::table('cb_returns_clients')->where('invoice_id', 3)->delete();
        DB::table('cb_tenant_history')->update(['exit_date' => '2026-11-30']);
        $invoice = (array) $invoices->first();
        $invoices->insert(array_replace($invoice, ['id' => 4, 'lease_id' => 3, 'reference_number' => 'NEW']));
        $invoices->insert(array_replace($invoice, ['id' => 5, 'returns_period' => '2026-11-01', 'current_balance' => 0, 'reference_number' => 'OLD']));
        DB::table('cb_returns_clients')->insert(['invoice_id' => 5, 'property_id' => 2, 'return_period' => 202611,
            'return_code' => 'R1202611LAN-OLDP2', 'dr_cr' => 'CR', 'net_amount' => 8500]);
        $this->assertSame(1, $generator->run());
        $this->assertSame([4 => 'RENT CURRENT', 5 => 'RENT ARREARS'], DB::table('cb_returns_clients')
            ->where('property_id', 2)->where('return_period', 202612)->orderBy('invoice_id')->pluck('entry_type', 'invoice_id')->all());
    }

    public static function occupancy(): array
    {
        return ['relet' => [true, 'Incoming tenant'], 'vacant' => [false, '[VACANT]'],
            'owner' => [false, "OWNER'S ACCOUNT", 2], 'caretaker' => [false, 'CARETAKER', 3]];
    }

    #[DataProvider('occupancy')]
    public function test_exit_narration_is_saved_with_the_return_and_rendered_after_the_totals(bool $relet, string $occupant, ?int $classification = null): void
    {
        DB::statement('ALTER TABLE sys_pm_clients ADD COLUMN names text');
        DB::statement('CREATE TEMP TABLE cb_tenant_history (id bigint, property_id bigint, unit_id bigint, tenant_id bigint,
            landlord_id bigint, exit_date date) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_pm_lease_agreements (id bigint, unit_id bigint, tenant_id bigint, current_status_id int,
            lease_status text, date_start date, date_end date) ON COMMIT DROP');
        DB::table('sys_pm_units')->where('id', 2)->update(['property_id' => 2, 'rent_amount' => 26500]);
        DB::table('cb_tenant_history')->insert(['id' => 1, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10,
            'landlord_id' => 1, 'exit_date' => '2026-12-04']);
        DB::table('sys_pm_clients')->insert([['id' => 10, 'names' => 'Alex'], ['id' => 11, 'names' => 'Incoming tenant']]);
        DB::table('cb_tenant_records')->where('id', 10)->update(['names' => 'Alex']);
        DB::table('cb_tenant_records')->insert(['id' => 11, 'names' => 'Incoming tenant']);
        DB::table('sys_pm_lease_agreements')->insert(['id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'current_status_id' => 1,
            'lease_status' => 'Vacating', 'date_start' => '2026-01-01', 'date_end' => '2026-12-04']);
        DB::table('sys_pm_debtors_invoices')->where('id', 3)->update(['returns_period' => '2026-11-01',
            'total_amount' => 8000, 'current_balance' => 8000]);
        DB::table('sys_set_invoiceable_items')->insert([
            ['id' => 2, 'item_name' => 'Water Bill', 'advance_payable' => 'No'],
            ['id' => 3, 'item_name' => 'Service Charge', 'advance_payable' => 'No'],
        ]);
        $water = ['id' => 4, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'lease_id' => 2, 'item_type_id' => 2,
            'debtor_type_id' => '2', 'current_status_id' => 9, 'returns_period' => '2026-12-01', 'total_amount' => 2000,
            'current_balance' => 0, 'created_by' => 1, 'reference_number' => 'WATER-4'];
        DB::table('sys_pm_debtors_invoices')->insert($water);
        if ($relet) {
            DB::table('sys_pm_lease_agreements')->insert(['id' => 3, 'unit_id' => 2, 'tenant_id' => 11, 'current_status_id' => 5,
                'lease_status' => 'Active', 'date_start' => '2026-12-04']);
            DB::table('sys_pm_debtors_invoices')->insert(array_replace($water, ['id' => 5, 'tenant_id' => 11, 'lease_id' => 3,
                'item_type_id' => 3, 'total_amount' => 3000, 'reference_number' => 'SERVICE-5']));
        }

        if ($classification) {
            DB::statement('CREATE TEMP TABLE unit_changes (id bigint, property_id bigint, unit_id bigint, kind text,
                state text, effective_on date, details json) ON COMMIT DROP');
            DB::table('unit_changes')->insert(['id'=>1,'property_id'=>2,'unit_id'=>2,'kind'=>'status','state'=>'completed',
                'effective_on'=>'2026-12-05','details'=>json_encode(['type'=>$classification])]);
        }

        $generator = new class
        {
            use ReturnsRentLinesTrait, ReturnsSummaryTrait;

            public function run(): void
            {
                $this->insertRentLines('202612', '2026-12-01', '05-Dec-2026', 100, 1, 'December', 2026, 2);
                $this->insertMainReturnSummariesLegacy('202612', 2026, 12, 'December', 'Test', 2);
            }
        };
        $generator->run();
        $return = ReturnSummary::where('property_code', 'P2')->sole();
        $this->assertEquals(26500, $return->tenant_exit_snapshot['room_roster'][2]['rent']);
        if ($classification) {
            $this->assertSame($occupant,$return->tenant_exit_snapshot['unit_status'][2]['occupant']);
            DB::table('unit_changes')->delete();
        }
        $return->update(['approved_status' => 1]);
        DB::table('sys_pm_units')->where('id', 2)->update(['rent_amount' => 30000]);
        DB::table('sys_pm_debtors_invoices')->where('id', 3)->update(['current_balance' => 0]);
        $lines = ReturnClient::forReturn($return->return_code);
        $service = app(ReturnStatementService::class);
        $data = $service->statement($return->fresh(), $lines, collect());

        $this->assertCount(1, $data['tenantRows']);
        $this->assertSame($occupant, $data['tenantRows'][0]['tenant_name']);
        $this->assertSame($occupant === '[VACANT]' ? 26500.0 : 0.0, $data['tenantRows'][0]['payable']);
        $this->assertSame(0.0, $data['tenantRows'][0]['monthly_rent']);
        $this->assertSame(2000.0, $data['tenantRows'][0]['water_bill']);
        $this->assertSame($relet ? 3000.0 : 0.0, $data['tenantRows'][0]['service_charge']);
        $this->assertSame($relet ? 5000.0 : 2000.0, (float) $return->net_amount);
        $note = 'Unit 1 – Former tenant Alex. Water bill KES 2,000.00 included in this return. Rent KES 8,000.00 outstanding.';
        $this->assertSame([$note], $data['narrations']);
        $rent = $service->statement($return, $lines, collect(), ReturnStatementService::PART_RENT);
        $utility = $service->statement($return, $lines, collect(), ReturnStatementService::PART_UTILITY);
        $this->assertStringNotContainsString('Water bill', $rent['narrations'][0]);
        $this->assertStringNotContainsString('Rent KES', $utility['narrations'][0]);

        $html = view('property.processed-returns.partials.statement', $data + ['return' => $return])->render();
        $this->assertGreaterThan(strpos($html, 'Deductions, opening balance'), strpos($html, $note));
        $pdf = view('property.processed-returns.pdf', $data + ['return' => $return, 'exportInfo' => [
            'title' => 'December 2026', 'type' => 'MAINRETURN'], 'signoff' => []])->render();
        $this->assertStringContainsString($note, $pdf);
        $this->assertGreaterThan(strpos($pdf, 'DEDUCTIONS, OPENING BALANCE'), strpos($pdf, $note));
        $book = app(ReturnStatementExport::class)->build($return, $data, [
            'title' => 'December 2026', 'property_label' => 'P2', 'landlord_label' => 'Landlord', 'period' => '12/2026'], []);
        $this->assertContains($note, array_column($book->getActiveSheet()->toArray(), 0));
    }
}
