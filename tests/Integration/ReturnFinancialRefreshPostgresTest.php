<?php

namespace Tests\Integration;

use App\Services\ReturnFinancialRefreshService;
use App\Services\ReturnApprovalWorkflowService;
use App\Services\ReturnApprovalInbox;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/** Real PostgreSQL calculation on temporary tables; no application data is changed. */
class ReturnFinancialRefreshPostgresTest extends TestCase
{
    use PostgresReturnFixtures { setUp as fixtureSetUp; }

    protected function setUp(): void
    {
        $this->fixtureSetUp();
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ALTER COLUMN date_due TYPE date USING date_due::date');
        DB::statement('ALTER TABLE cb_returns_clients ADD COLUMN current_balance numeric, ADD COLUMN total_amount numeric, ADD COLUMN threshold_percentage numeric');
        DB::statement('CREATE TEMP TABLE cb_landlord_account (id bigserial PRIMARY KEY, client_id bigint, property_id bigint, year integer, month integer, advance_id bigint, return_code text, is_recovered int, recovery_year int, recovery_month int, recovery_server_time timestamp, entry_type_code text, debit_amount numeric, transaction_number text, entry_description text, entry_particulars text, entry_date timestamp, payment_ref text, payment_ref_type text, landlord_code text, property_code text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batches (id bigint, landlord_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batch_items (batch_id bigint, property_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_pm_clients_advances_requisitions (id bigint, voucher_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_payment_vouchers_headers_new (id bigint, voucher_status text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_gl_transactions (trans_details text) ON COMMIT DROP');
        DB::statement("CREATE TEMP TABLE cb_approval_items (id bigserial PRIMARY KEY, item_type text, item_id bigint, item_reference text, status text, current_level int, total_levels int, initiated_by int, updated_at timestamp) ON COMMIT DROP");
        DB::statement("CREATE TEMP TABLE cb_item_approvers (id bigserial PRIMARY KEY, approval_item_id bigint, approver_level int, approver_id int, approval_status text, actioned_at timestamp, is_optional int, assigned_at timestamp, created_at timestamp, updated_at timestamp) ON COMMIT DROP");
        DB::statement("CREATE TEMP TABLE cb_approval_actions (id bigserial PRIMARY KEY, approval_item_id bigint, item_approver_id bigint, actor_id int, from_level int, to_level int, returned_to_level int, action text, comments text, metadata json, action_timestamp timestamp, sequence_number int, is_current int, created_at timestamp, updated_at timestamp) ON COMMIT DROP");
        DB::table('sys_set_invoiceable_items')->where('id', 1)->update(['billing_code' => '0024']);
        DB::table('sys_pm_debtors_invoices')->where('id', 3)->update(['date_due' => '2026-12-01']);
    }

    private function draft(string $code = 'R1202612LAN-OLDP2', int $approved = 0, int $paid = 0, string $type = 'MAINRETURN'): int
    {
        return DB::table('cb_returns_summary')->insertGetId([
            'return_code' => $code, 'return_period' => 202612, 'year' => 2026, 'month' => 12,
            'property_code' => 'P2', 'landlord_code' => 'LAN-OLD', 'return_type' => $type, 'return_id' => 100,
            'approved_status' => $approved, 'paid_status' => $paid, 'prepared_by' => 'Field Officer', 'net_amount' => 0, 'net_balance' => 0,
        ]);
    }

    private function refresh(string $reason = 'Financial transaction'): void
    {
        app(ReturnFinancialRefreshService::class)->propertyChanged(2, '202612', $reason, 41);
    }

    private function amount(int $id): float
    {
        return (float) DB::table('cb_returns_summary')->where('id', $id)->value('net_amount');
    }

    private function recovery(float $amount): int
    {
        return DB::table('cb_money_recoveries')->insertGetId([
            'transaction_number' => 'REC-2026-00001', 'transaction_class' => 'DR', 'year' => 2026, 'month' => 12,
            'property_id' => 2, 'client_id' => 1, 'unit_id' => 2, 'tenant_id' => 10, 'transaction_description' => 'Recovery',
            'debit_amount' => $amount, 'amount_returned' => $amount, 'balance_amount' => $amount,
        ]);
    }

    public function test_recovery_refresh_preserves_return_and_manual_remarks_and_does_not_duplicate(): void
    {
        $id = $this->draft();
        $this->refresh('Invoice posted');
        $this->assertSame(88.4, $this->amount($id));
        $rent = DB::table('cb_returns_clients')->where('invoice_id', 3)->first();
        DB::table('cb_returns_clients')->where('id', $rent->id)->update(['remarks' => 'Keep this remark']);
        $recoveryId = $this->recovery(25);
        $this->refresh('Recovery posted');
        $this->assertSame(63.4, $this->amount($id));
        $this->assertSame($id, (int) DB::table('cb_money_recoveries')->where('id', $recoveryId)->value('return_id'));
        $this->assertSame('Keep this remark', DB::table('cb_returns_clients')->where('id', $rent->id)->value('remarks'));
        $this->assertSame('Field Officer', DB::table('cb_returns_summary')->where('id', $id)->value('prepared_by'));
        $this->refresh('Repeated event');
        $this->assertSame(63.4, $this->amount($id));
        $this->assertSame(1, DB::table('cb_returns_clients')->where('return_code', 'R1202612LAN-OLDP2')->where('entry_type', 'Recoveries')->count());
        $this->assertSame(1, DB::table('cb_returns_summary')->count());
    }

    public function test_subsequent_approver_returns_to_saved_checker_but_not_on_a_noop(): void
    {
        $id = $this->draft();
        $this->refresh();
        DB::table('cb_returns_summary')->where('id', $id)->update(['approved_status' => 2, 'checked_by' => 'Old checker']);
        $item = DB::table('cb_approval_items')->insertGetId(['item_type' => 'return_summary', 'item_id' => $id, 'item_reference' => 'R1202612LAN-OLDP2',
            'status' => 'InProgress', 'current_level' => 3, 'total_levels' => 3, 'initiated_by' => 11]);
        DB::table('cb_item_approvers')->insert([
            ['approval_item_id' => $item, 'approver_level' => 1, 'approver_id' => 11, 'approval_status' => 'Approved'],
            ['approval_item_id' => $item, 'approver_level' => 2, 'approver_id' => 22, 'approval_status' => 'Approved'],
        ]);
        $workflow = Mockery::mock(ReturnApprovalWorkflowService::class)->makePartial();
        $workflow->shouldReceive('levels')->andReturn([1 => ['field_officer'], 2 => ['role:20'], 3 => ['role:30']]);
        $this->app->instance(ReturnApprovalWorkflowService::class, $workflow);
        $inbox = Mockery::mock(ReturnApprovalInbox::class);
        $inbox->shouldReceive('transition')->once()->withArgs(fn ($approval, $action, $level, $actor, $returned, $reason) =>
            (int) $approval->id === $item && $level === 2 && $actor === 41 && $returned && $reason === 'Recovery posted');
        $this->app->instance(ReturnApprovalInbox::class, $inbox);
        $this->refresh('No change');
        $this->assertSame(3, (int) DB::table('cb_approval_items')->where('id', $item)->value('current_level'));
        $this->recovery(10);
        $this->refresh('Recovery posted');
        $this->assertSame(78.4, $this->amount($id));
        $this->assertSame(2, (int) DB::table('cb_approval_items')->where('id', $item)->value('current_level'));
        $this->assertSame('Approved', DB::table('cb_item_approvers')->where('approval_item_id', $item)->where('approver_level', 1)->value('approval_status'));
        $this->assertSame('Pending', DB::table('cb_item_approvers')->where('approval_item_id', $item)->where('approver_level', 2)->value('approval_status'));
        $this->assertSame(1, DB::table('cb_approval_actions')->where('approval_item_id', $item)->count());
        $this->assertNull(DB::table('cb_returns_summary')->where('id', $id)->value('checked_by'));
        $this->refresh('No change again');
        $this->assertSame(1, DB::table('cb_approval_actions')->count());
    }

    public function test_approved_paid_or_absent_returns_are_not_generated_or_rewritten(): void
    {
        $this->refresh();
        $this->assertSame(0, DB::table('cb_returns_summary')->count());
        $approved = $this->draft(approved: 1);
        $paid = $this->draft('RU1202612LAN-OLDP2', 1, 1, 'UTILITYRETURN');
        $this->recovery(25);
        $this->refresh();
        $this->assertSame(0.0, $this->amount($approved));
        $this->assertSame(0.0, $this->amount($paid));
        $this->assertSame(0, DB::table('cb_returns_clients')->where('property_id', 2)->count());
        $this->assertNull(DB::table('cb_money_recoveries')->value('return_id'));
    }

    public function test_payment_to_previous_rent_changes_current_rent_threshold_and_cancellation_removes_the_line(): void
    {
        DB::table('sys_pm_debtors_invoices')->insert(['id' => 9, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10,
            'lease_id' => 2, 'client_id' => 1, 'item_type_id' => 1, 'debtor_type_id' => '2', 'created_by' => 1,
            'returns_period' => '2026-11-01', 'date_due' => '2026-11-01', 'total_amount' => 100, 'current_balance' => 30, 'current_status_id' => 8]);
        $id = $this->draft();
        $this->refresh();
        $this->assertSame(0.0, $this->amount($id));
        DB::table('sys_pm_debtors_invoices')->where('id', 9)->update(['current_balance' => 10]);
        app(ReturnFinancialRefreshService::class)->invoiceChanged(DB::table('sys_pm_debtors_invoices')->find(9), 'Tenant payment allocated', 41);
        $this->assertSame(88.4, $this->amount($id));
        DB::table('sys_pm_debtors_invoices')->where('id', 3)->update(['current_status_id' => 3]);
        app(ReturnFinancialRefreshService::class)->invoiceChanged(DB::table('sys_pm_debtors_invoices')->find(3), 'Invoice cancelled', 41);
        $this->assertSame(0.0, $this->amount($id));
        $this->assertFalse(DB::table('cb_returns_clients')->where('invoice_id', 3)->exists());
    }

    /**
     * A return as the old system made it: no creation time on its lines, and the commission as a line of its own.
     */
    private function oldSystemDraft(): int
    {
        $id = $this->draft();
        $line = ['return_code' => 'R1202612LAN-OLDP2', 'return_period' => 202612, 'property_id' => 2, 'client_id' => 1, 'return_id' => 100, 'commission_amount' => 0];
        DB::table('cb_returns_clients')->insert($line + ['entry_type' => 'RENT CURRENT', 'entry_description' => 'RENT', 'dr_cr' => 'CR', 'net_amount' => 100, 'amount_payable_landlord' => 100, 'invoice_id' => 3, 'unit_id' => 2, 'tenant_id' => 10]);
        DB::table('cb_returns_clients')->insert($line + ['entry_type' => 'Commission', 'dr_cr' => 'DR', 'net_amount' => 10]);
        DB::table('cb_returns_summary')->where('id', $id)->update(['net_amount' => 90, 'net_balance' => 90]);

        return $id;
    }

    /**
     * The lines of the return, without the ones of other returns.
     */
    private function lines(): array
    {
        return DB::table('cb_returns_clients')->where('return_code', 'R1202612LAN-OLDP2')->orderBy('id')->get()->map(fn ($line) => (array) $line)->all();
    }

    /**
     * It lost all its rent when the agreement has no client, and was charged commission twice when it has one.
     */
    public function test_old_system_draft_is_left_as_it_is_with_or_without_a_client_on_the_agreement(): void
    {
        $id = $this->oldSystemDraft();
        $lines = $this->lines();
        $payment = fn () => app(ReturnFinancialRefreshService::class)->invoiceChanged(DB::table('sys_pm_debtors_invoices')->find(3), 'Tenant payment allocated', 41);

        $payment();
        $this->assertSame($lines, $this->lines());
        $this->assertSame(90.0, $this->amount($id));

        DB::table('sys_pm_service_agreements')->where('property_id', 2)->update(['client_d' => null]);
        $payment();
        $this->assertSame($lines, $this->lines());
        $this->assertSame(90.0, $this->amount($id));
    }

    /**
     * Only the old system's return is skipped: the same property's return made here still refreshes.
     */
    public function test_return_made_here_still_refreshes_next_to_an_old_system_draft(): void
    {
        $old = $this->oldSystemDraft();
        DB::table('cb_returns_clients')->where('return_code', 'R1202612LAN-OLDP2')->update(['return_code' => 'R1202611LAN-OLDP2', 'return_period' => 202611, 'invoice_id' => null]);
        DB::table('cb_returns_summary')->where('id', $old)->update(['return_code' => 'R1202611LAN-OLDP2', 'return_period' => 202611, 'month' => 11]);
        $here = $this->draft();

        app(ReturnFinancialRefreshService::class)->propertyChanged(2, '202611', 'Invoice posted', 41);

        $this->assertSame(90.0, $this->amount($old));
        $this->assertSame(88.4, $this->amount($here));
    }

    /**
     * A return made here gets another code when the client on its agreement changes. The rent must not vanish from it.
     */
    public function test_rent_is_kept_when_the_agreement_now_gives_the_return_another_code(): void
    {
        $id = $this->draft();
        $this->refresh('Invoice posted');
        $lines = $this->lines();
        $this->assertSame(88.4, $this->amount($id));

        foreach ([2, null] as $client) {
            DB::table('sys_pm_service_agreements')->where('property_id', 2)->update(['client_d' => $client]);
            $this->refresh('Tenant payment allocated');
            $this->assertSame($lines, $this->lines());
            $this->assertSame(88.4, $this->amount($id));
        }
        $this->assertSame(1, DB::table('cb_returns_clients')->where('invoice_id', 3)->count());

        // A cancelled invoice still leaves the return, whatever the agreement says.
        DB::table('sys_pm_debtors_invoices')->where('id', 3)->update(['current_status_id' => 3]);
        $this->refresh('Invoice cancelled');
        $this->assertSame(0.0, $this->amount($id));
        $this->assertFalse(DB::table('cb_returns_clients')->where('invoice_id', 3)->exists());
    }
}
