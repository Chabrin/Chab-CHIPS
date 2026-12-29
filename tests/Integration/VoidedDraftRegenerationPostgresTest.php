<?php

namespace Tests\Integration;

use App\Http\Controllers\ClientReturnsController;
use App\Services\ReturnAccessService;
use App\Services\ReturnApprovalWorkflowService;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/**
 * Generating one property's return for a month with no live invoice: an old draft is cleared, late money still goes out,
 * and with neither the request is refused as before. Runs the real generation on temporary tables only.
 */
class VoidedDraftRegenerationPostgresTest extends TestCase
{
    use PostgresReturnFixtures { setUp as fixtureSetUp; }

    protected function setUp(): void
    {
        $this->fixtureSetUp();
        config(['logging.default' => 'null']);
        foreach (['date_due', 'date_time', 'returns_period'] as $column) {
            DB::statement("ALTER TABLE sys_pm_debtors_invoices ALTER COLUMN {$column} TYPE timestamp USING {$column}::timestamp");
        }
        DB::statement('ALTER TABLE cb_returns_clients ALTER COLUMN pay_percentage TYPE varchar(20)');
        DB::statement('ALTER TABLE cb_returns_clients ALTER COLUMN commission_amount SET DEFAULT 0, ALTER COLUMN vat_amount SET DEFAULT 0');
        DB::statement('ALTER TABLE cb_returns_clients ADD COLUMN IF NOT EXISTS current_balance numeric, ADD COLUMN IF NOT EXISTS total_amount numeric,
            ADD COLUMN IF NOT EXISTS threshold_percentage numeric, ADD COLUMN IF NOT EXISTS payable_status_reason varchar(255)');
        DB::statement('ALTER TABLE cb_returns_summary ALTER COLUMN return_period TYPE varchar(20)');
        DB::statement('ALTER TABLE cb_returns_summary DROP COLUMN IF EXISTS tenant_exit_snapshot');
        foreach ([
            'cb_landlord_account (id bigserial PRIMARY KEY, client_id bigint, property_id bigint, debit_amount numeric, is_recovered int, return_code text,
                entry_type_code text, advance_id bigint, schedule_id bigint, year int, month int, transaction_number text, landlord_code text, property_code text,
                entry_description text, entry_particulars text, entry_date date, payment_ref text, payment_ref_type text, recovery_year int, recovery_month int, recovery_server_time timestamp)',
            'cb_returns_merge_batches (id bigint, landlord_id bigint, batch_reference text, landlord_name text)',
            'cb_returns_merge_batch_items (batch_id bigint, property_id bigint)',
            'cb_approval_items (id bigint, item_id bigint, item_type text, item_reference text)',
            'cb_approval_actions (approval_item_id bigint)',
            'cb_item_approvers (approval_item_id bigint)',
            'sys_pm_clients_advances_requisitions (id bigint, voucher_id bigint)',
            'cb_payment_vouchers_headers_new (id bigint, voucher_status text)',
            'sys_gl_transactions (trans_details text)',
            'josya_users (id bigint, name text)',
        ] as $table) {
            DB::statement("CREATE TEMP TABLE {$table} ON COMMIT DROP");
        }
        DB::table('sys_set_invoiceable_items')->where('id', 1)->update(['billing_code' => '0024']);
        DB::table('sys_pm_debtors_invoices')->delete();
        DB::table('cb_returns_clients')->delete();
        $this->mock(ReturnAccessService::class)->shouldReceive('generationRefusal')->andReturn(null);
        $this->mock(ReturnApprovalWorkflowService::class)->shouldReceive('assertConfigured')->andReturnNull();
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    /**
     * Bill 10,000 rent for a month to the tenant of property 2.
     */
    private function bill(int $id, string $month): void
    {
        DB::table('sys_pm_debtors_invoices')->insert(['id' => $id, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'lease_id' => 2, 'client_id' => 1, 'sla_id' => 3,
            'item_type_id' => 1, 'debtor_type_id' => '2', 'current_status_id' => 1, 'returns_period' => $month . '-01', 'date_time' => $month . '-01 08:00:00',
            'date_due' => $month . '-05', 'created_by' => 1, 'total_amount' => 10000, 'current_balance' => 10000, 'narration' => 'RENT FOR ' . $month, 'reference_number' => 'RENT-' . $id]);
    }

    private function generate(string $month): JsonResponse
    {
        $request = Request::create('/', 'POST', ['returns_month' => $month, 'property_id' => 2, 'return_type' => 'main']);
        $request->setLaravelSession($this->app['session']->driver('array'));
        $this->app->instance('request', $request);

        return app(ClientReturnsController::class)->processGenerate($request);
    }

    public function test_a_draft_whose_only_invoice_was_voided_is_cleared(): void
    {
        $this->bill(21, '2027-01');
        $this->assertTrue($this->generate('2027-01')->getData()->success);
        $this->assertSame(1, DB::table('cb_returns_summary')->count());

        DB::table('sys_pm_debtors_invoices')->where('id', 21)->update(['current_status_id' => 3, 'current_balance' => 0]);
        $response = $this->generate('2027-01');
        $this->assertTrue($response->getData()->success, $response->getContent());
        $this->assertStringContainsString('the old draft was cleared', $response->getData()->message);
        $this->assertSame(route('returns.batches.index', ['year' => 2027, 'month' => 1]), $response->getData()->redirect_url);
        $this->assertSame(0, DB::table('cb_returns_summary')->count());
        $this->assertSame(0, DB::table('cb_returns_clients')->count());

        $again = $this->generate('2027-01');
        $this->assertSame(422, $again->getStatusCode(), 'nothing to clear and nothing to return');
        $this->assertStringContainsString('invoices found for this property', $again->getData()->message);
    }

    public function test_an_approved_return_is_not_cleared(): void
    {
        $this->bill(21, '2027-01');
        $this->generate('2027-01');
        DB::table('cb_returns_summary')->update(['approved_status' => 1]);
        DB::table('sys_pm_debtors_invoices')->where('id', 21)->update(['current_status_id' => 3, 'current_balance' => 0]);
        $this->assertSame(422, $this->generate('2027-01')->getStatusCode());
        $this->assertSame(1, DB::table('cb_returns_clients')->where('invoice_id', 21)->count());
    }

    public function test_late_money_of_a_vacated_property_goes_out_without_an_invoice_that_month(): void
    {
        $this->bill(21, '2027-01');
        $this->bill(22, '2027-02');
        $this->generate('2027-01');
        $this->generate('2027-02');
        $this->assertSame(0.0, (float) DB::table('cb_returns_clients')->where('invoice_id', 22)->sum('net_amount'), 'February is withheld while January is unpaid');
        DB::table('sys_pm_debtors_invoices')->update(['current_balance' => 0, 'current_status_id' => 9]);
        foreach ([21, 22] as $id) {
            DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id' => $id, 'amount_allocated' => 10000, 'trans_date_time' => '2027-04-03', 'date_time' => '2027-04-03']);
        }

        $response = $this->generate('2027-04');
        $this->assertTrue($response->getData()->success, $response->getContent());
        $line = DB::table('cb_returns_clients')->where('return_period', 202704)->where('dr_cr', 'CR')->sole();
        $this->assertSame([22, 'RENT ARREARS', 10000.0], [(int) $line->invoice_id, $line->entry_type, (float) $line->net_amount]);
    }
}
