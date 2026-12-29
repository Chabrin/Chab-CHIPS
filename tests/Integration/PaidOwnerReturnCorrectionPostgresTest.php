<?php

namespace Tests\Integration;

use App\Exceptions\ClientAccountException;
use App\Exceptions\ReturnApprovalException;
use App\Models\ReturnSummary;
use App\Services\PaidOwnerReturnCorrectionService;
use App\Services\ReturnPostingService;
use App\Traits\ReturnsDeductionsTrait;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

class PaidOwnerReturnCorrectionPostgresTest extends TestCase
{
    use PostgresReturnFixtures { setUp as setUpFixtures; }

    protected function setUp(): void
    {
        $this->setUpFixtures();
        DB::statement('CREATE TEMP TABLE cb_roles (id bigint, name text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_role_user (user_id bigint, role_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE josya_users (id bigint, name text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE approval_requests (id bigint, request_type text, request_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_payment_vouchers_headers_new (id bigint PRIMARY KEY, voucher_status text, is_deleted int,
            voucher_number text, cancelled_by text, cancelled_at timestamp, cancel_reason text, updated_at timestamp) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_payment_vouchers_lines_new (id bigint PRIMARY KEY, voucher_number text, entry_id text, voucher_type text, entry_number int,
            cheque_leaf_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_pm_clients_advances_requisitions (id bigint, voucher_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_gl_transactions (trans_details text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batches (id bigint, landlord_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batch_items (id bigint, batch_id bigint, property_id bigint, landlord_ref text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_landlord_account (id bigserial PRIMARY KEY, return_code text, entry_type_code text,
            debit_amount numeric(18,2), credit_amount numeric(18,2), total_amount numeric(18,2), is_recovered int, landlord_code text, property_code text,
            property_id bigint, client_id bigint, transaction_number text, entry_date date, entry_particulars text,
            recovery_year int, recovery_month int, recovery_server_time timestamp,
            year int, month int, advance_id bigint, entry_description text, payment_ref text, payment_ref_type text, pv_number text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_approval_items (id bigserial PRIMARY KEY, item_type text, item_id bigint, item_reference text, status text,
            current_level int, total_levels int, approved_by bigint, approved_at timestamp, updated_at timestamp) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_item_approvers (id bigserial PRIMARY KEY, approval_item_id bigint, approver_id bigint, approver_level int,
            is_optional int, approval_status text, assigned_at timestamp, actioned_at timestamp, created_at timestamp, updated_at timestamp) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_approval_actions (id bigserial PRIMARY KEY, approval_item_id bigint, item_approver_id bigint, actor_id bigint,
            action text, from_level int, to_level int, comments text, action_timestamp timestamp, sequence_number int, is_current int, ip_address text,
            returned_to_level int, created_at timestamp, updated_at timestamp) ON COMMIT DROP');

        DB::table('cb_roles')->insert(['id' => 1, 'name' => 'accountant']);
        DB::table('cb_role_user')->insert(['user_id' => 5, 'role_id' => 1]);
        DB::table('josya_users')->insert(['id' => 5, 'name' => 'Chief Accountant']);
        DB::table('cb_returns_clients')->where('return_code', 'R1202611LAN-OLDP1')->update([
            'entry_type' => 'RENT CURRENT', 'tenant_id' => 10, 'unit_id' => 1, 'net_amount' => 100,
            'commission_amount' => 10, 'vat_amount' => 2,
        ]);
        DB::table('cb_returns_summary')->insert([
            'id' => 1, 'return_id' => 1, 'return_code' => 'R1202611LAN-OLDP1', 'return_period' => 202611, 'year' => 2026, 'month' => 11,
            'return_type' => 'MAINRETURN', 'property_code' => 'P1', 'landlord_code' => 'LAN-OLD', 'approved_status' => 1, 'paid_status' => 0,
            'voucher_generated' => '0', 'net_amount' => 88, 'net_balance' => 88, 'total_credit' => 100, 'total_debit' => 12,
        ]);
        DB::table('cb_landlord_account')->insert([
            'return_code' => 'R1202611LAN-OLDP1', 'entry_type_code' => '0005',
            'credit_amount' => 88, 'total_amount' => 88, 'debit_amount' => 0, 'is_recovered' => 0,
        ]);
        DB::table('cb_approval_items')->insert([
            'id' => 1, 'item_type' => 'return_summary', 'item_id' => 1, 'item_reference' => 'R1202611LAN-OLDP1',
            'status' => 'Approved', 'current_level' => 3, 'total_levels' => 3,
        ]);
        DB::table('cb_approval_actions')->insert([
            'approval_item_id' => 1, 'action' => 'Approved', 'from_level' => 3, 'to_level' => 3, 'sequence_number' => 1, 'is_current' => 1,
        ]);
    }

    private function recovery(int $amount, string $reference = 'REC-2026-00001', int $invoice = 1): void
    {
        DB::table('sys_pm_recoveries')->insert([
            'ref_number' => $reference, 'current_status_id' => 5, 'offset_invoice_id' => $invoice,
            'property_id' => 1, 'tenant_id' => 10, 'unit_id' => 1,
        ]);
        DB::table('cb_landlord_account')->insert([
            'entry_type_code' => '0007', 'transaction_number' => $reference, 'debit_amount' => $amount, 'credit_amount' => 0,
            'is_recovered' => 0, 'landlord_code' => 'LAN-OLD', 'property_code' => 'P1', 'property_id' => 1, 'client_id' => 1,
            'entry_date' => '2026-12-01', 'entry_particulars' => 'Paid Owner for November rent', 'year' => 2026, 'month' => 12,
        ]);
    }

    /** A recovery confirmed since recoveries left the client account: a deduction row for the returns, nothing on the ledger. */
    private function moneyRecovery(float $amount, string $reference = 'REC-2026-00010', int $invoice = 1): int
    {
        DB::table('sys_pm_recoveries')->insert([
            'ref_number' => $reference, 'current_status_id' => 5, 'offset_invoice_id' => $invoice,
            'property_id' => 1, 'tenant_id' => 10, 'unit_id' => 1,
        ]);

        return DB::table('cb_money_recoveries')->insertGetId([
            'transaction_number' => $reference, 'property_id' => 1, 'client_id' => 1, 'unit_id' => 1, 'tenant_id' => 10, 'unit_code' => 'P1-1', 'tenant_name' => 'Tenant',
            'year' => 2026, 'month' => 12, 'transaction_class' => 'DR', 'transaction_description' => 'PAID OWNER',
            'debit_amount' => $amount, 'amount_returned' => $amount, 'balance_amount' => $amount, 'is_locked' => true,
        ]);
    }

    public function test_a_confirmed_recovery_on_an_approved_unpaid_return_is_held_sent_back_and_lowers_the_credit_when_reapproved(): void
    {
        $row = $this->moneyRecovery(40);
        $return = ReturnSummary::findOrFail(1);
        $service = app(PaidOwnerReturnCorrectionService::class);
        $this->assertSame('48.00', $service->preview($return, false)[0]['revised_payout']);
        try {
            $service->assertPayoutReady($return);
            $this->fail('A voucher for the original amount must be blocked.');
        } catch (ClientAccountException $e) {
            $this->assertStringContainsString('send it back for correction', $e->getMessage());
        }

        $service->sendBack(1, 5, 'Tenant had already paid the owner.', null);
        $return->refresh();
        $this->assertSame(0, (int) $return->approved_status);
        $this->assertTrue($return->paid_owner_correction_pending);
        $this->assertSame('48.00', $return->net_balance);
        $this->assertSame('52.00', $return->total_debit);

        $line = DB::table('cb_returns_clients')->where('transaction_number', 'REC-2026-00010')->first();
        $this->assertSame('Recoveries', $line->entry_type);
        $this->assertSame('40.00', $line->net_amount);
        $this->assertNull($line->transaction_source);
        $this->assertSame(1, (int) DB::table('cb_money_recoveries')->where('id', $row)->value('return_id'));
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0007')->count());

        // The normal final approval accounting step: the original RETURNS credit comes down by the recovery, and there is still one credit
        $return->update(['approved_status' => 1]);
        app(ReturnPostingService::class)->postApproval($return, 5);
        $this->assertFalse($return->fresh()->paid_owner_correction_pending);
        $this->assertSame(1, DB::table('cb_landlord_account')->where('entry_type_code', '0005')->count());
        $this->assertSame('48.00', DB::table('cb_landlord_account')->where('entry_type_code', '0005')->value('total_amount'));
        $service->assertPayoutReady($return->fresh());
        $this->assertSame([], $service->preview($return->fresh(), false));
    }

    public function test_a_return_approved_with_a_net_of_nil_is_closed_as_paid_for_nothing(): void
    {
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ADD COLUMN IF NOT EXISTS processed text');
        $this->moneyRecovery(88);
        $service = app(PaidOwnerReturnCorrectionService::class);
        $service->sendBack(1, 5, 'Tenant had already paid the owner.', null);

        $return = ReturnSummary::findOrFail(1);
        $this->assertSame('0.00', $return->net_balance);
        $return->update(['approved_status' => 1]);
        app(ReturnPostingService::class)->postApproval($return, 5);

        $return->refresh();
        $this->assertSame(1, (int) $return->paid_status);
        $this->assertSame('0.00', $return->amount_paid);
        $this->assertSame('0.00', DB::table('cb_landlord_account')->where('entry_type_code', '0005')->value('total_amount'));
        $this->assertSame('Yes', DB::table('sys_pm_debtors_invoices')->where('id', 1)->value('processed'));
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0006')->count());
    }

    public function test_a_return_with_something_to_pay_or_inside_a_merged_return_is_not_closed(): void
    {
        $posting = app(ReturnPostingService::class);
        $this->assertFalse($posting->closeIfNothingToPay(ReturnSummary::findOrFail(1)));

        DB::table('cb_returns_summary')->where('id', 1)->update(['net_balance' => 0, 'parent_return_code' => 'MERGED-1']);
        $this->assertFalse($posting->closeIfNothingToPay(ReturnSummary::findOrFail(1)));
        $this->assertSame(0, (int) ReturnSummary::findOrFail(1)->paid_status);
    }

    public function test_a_member_of_a_merge_batch_is_not_closed_before_the_merged_return_exists(): void
    {
        DB::table('cb_returns_merge_batches')->insert(['id' => 1, 'landlord_id' => 1]);
        DB::table('cb_returns_merge_batch_items')->insert(['id' => 1, 'batch_id' => 1, 'property_id' => 1, 'landlord_ref' => 'LAN-OLD']);
        DB::table('cb_returns_summary')->where('id', 1)->update(['net_balance' => 0]);

        $this->assertFalse(app(ReturnPostingService::class)->closeIfNothingToPay(ReturnSummary::findOrFail(1)));
        $this->assertSame(0, (int) ReturnSummary::findOrFail(1)->paid_status);
    }

    public function test_a_merged_return_with_a_net_of_nil_is_closed_with_its_property_returns(): void
    {
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ADD COLUMN IF NOT EXISTS processed text');
        DB::table('cb_returns_summary')->where('id', 1)->update(['parent_return_code' => 'MERGED-1', 'is_merged' => true, 'net_balance' => 40]);
        DB::table('cb_returns_summary')->insert([
            'id' => 2, 'return_code' => 'MERGED-1', 'return_period' => 202611, 'return_type' => 'MASTERRETURN',
            'landlord_code' => 'LAN-OLD', 'approved_status' => 1, 'paid_status' => 0, 'voucher_generated' => '0',
            'net_amount' => 0, 'net_balance' => 0, 'total_credit' => 40, 'total_debit' => 40,
        ]);

        $this->assertTrue(app(ReturnPostingService::class)->closeIfNothingToPay(ReturnSummary::findOrFail(2)));

        $this->assertSame(1, (int) ReturnSummary::findOrFail(2)->paid_status);
        $this->assertSame(1, (int) ReturnSummary::findOrFail(1)->paid_status);
        $this->assertSame('40.00', ReturnSummary::findOrFail(1)->amount_paid);
    }

    public function test_closing_a_return_stamps_the_paid_date_once_the_column_exists_and_still_works_before_it_does(): void
    {
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ADD COLUMN IF NOT EXISTS processed text');
        DB::table('cb_returns_summary')->where('id', 1)->update(['parent_return_code' => 'MERGED-1', 'is_merged' => true, 'net_balance' => 40]);
        DB::table('cb_returns_summary')->insert([
            'id' => 2, 'return_code' => 'MERGED-1', 'return_period' => 202611, 'return_type' => 'MASTERRETURN',
            'landlord_code' => 'LAN-OLD', 'approved_status' => 1, 'paid_status' => 0, 'voucher_generated' => '0',
            'net_amount' => 0, 'net_balance' => 0, 'total_credit' => 40, 'total_debit' => 40,
        ]);
        // The column is added by a migration that may run after the code goes live: until then nothing is stamped and nothing breaks
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('cb_returns_summary', 'paid_at'));
        $this->assertTrue(app(ReturnPostingService::class)->closeIfNothingToPay(ReturnSummary::findOrFail(2)));
        $this->assertSame(1, (int) ReturnSummary::findOrFail(1)->paid_status);

        DB::table('cb_returns_summary')->whereIn('id', [1, 2])->update(['paid_status' => 0, 'amount_paid' => 0]);
        DB::statement('ALTER TABLE cb_returns_summary ADD COLUMN paid_at timestamp');
        \Carbon\Carbon::setTestNow('2026-11-30 14:20:00');
        try {
            $this->assertTrue(app(ReturnPostingService::class)->closeIfNothingToPay(ReturnSummary::findOrFail(2)));
        } finally {
            \Carbon\Carbon::setTestNow();
        }

        $this->assertSame('2026-11-30 14:20:00', DB::table('cb_returns_summary')->where('id', 2)->value('paid_at'), 'the merged return is stamped');
        $this->assertSame('2026-11-30 14:20:00', DB::table('cb_returns_summary')->where('id', 1)->value('paid_at'), 'and so is the property return paid with it');
    }

    public function test_a_recovery_bigger_than_the_payout_is_taken_in_part_and_the_rest_stays_free(): void
    {
        $this->moneyRecovery(100);
        $service = app(PaidOwnerReturnCorrectionService::class);

        $preview = $service->preview(ReturnSummary::findOrFail(1), false)[0];
        $this->assertSame('88.00', $preview['amount']);
        $this->assertSame('0.00', $preview['revised_payout']);

        $service->sendBack(1, 5, 'Tenant had already paid the owner.', null);

        $this->assertSame('88.00', DB::table('cb_returns_clients')->where('transaction_number', 'REC-2026-00010')->value('net_amount'));
        $rows = DB::table('cb_money_recoveries')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('88.00', $rows[0]->debit_amount);
        $this->assertSame(1, (int) $rows[0]->return_id);
        $this->assertSame('12.00', $rows[1]->debit_amount);
        $this->assertNull($rows[1]->return_id);
        $this->assertSame('0.00', ReturnSummary::findOrFail(1)->net_balance);
    }

    public function test_a_recovery_already_on_a_return_or_for_another_invoice_is_left_alone(): void
    {
        $taken = $this->moneyRecovery(10, 'REC-2026-00011');
        DB::table('cb_money_recoveries')->where('id', $taken)->update(['return_id' => 5]);
        $this->moneyRecovery(10, 'REC-2026-00012', 2);

        $this->assertSame([], app(PaidOwnerReturnCorrectionService::class)->preview(ReturnSummary::findOrFail(1), false));
    }

    public function test_the_recovery_page_finds_the_return_that_includes_the_invoice_and_then_the_one_that_took_it(): void
    {
        DB::statement('ALTER TABLE sys_pm_recoveries ADD COLUMN id bigserial');
        $row = $this->moneyRecovery(40);
        $recoveryId = (int) DB::table('sys_pm_recoveries')->where('ref_number', 'REC-2026-00010')->value('id');
        $service = app(PaidOwnerReturnCorrectionService::class);

        $this->assertSame('R1202611LAN-OLDP1', $service->returnForRecovery($recoveryId)?->return_code);

        DB::table('cb_money_recoveries')->where('id', $row)->update(['return_id' => 1]);
        $this->assertSame(1, $service->returnForRecovery($recoveryId)?->id);
    }

    public function test_an_approved_unpaid_return_is_held_reopened_and_reapproved_without_a_second_ledger_credit(): void
    {
        $this->recovery(40);
        $return = ReturnSummary::findOrFail(1);
        $service = app(PaidOwnerReturnCorrectionService::class);
        $this->assertSame('48.00', $service->preview($return, false)[0]['revised_payout']);
        try {
            $service->assertPayoutReady($return);
            $this->fail('A voucher for the original amount must be blocked.');
        } catch (ClientAccountException $e) {
            $this->assertStringContainsString('send it back for correction', $e->getMessage());
        }

        DB::table('cb_payment_vouchers_headers_new')->insert(['id' => 99, 'voucher_status' => 'Pending', 'is_deleted' => 0, 'voucher_number' => 'PV99']);
        DB::table('cb_payment_vouchers_lines_new')->insert(['id' => 1, 'voucher_number' => 'PV99', 'entry_id' => '99', 'voucher_type' => 'client_returns', 'entry_number' => 1]);
        DB::table('cb_returns_summary')->where('id', 1)->update(['voucher_generated' => '1', 'voucher_number' => 'PV99']);

        $service->sendBack(1, 5, 'Tenant had already paid the owner.', null);
        $return->refresh();
        $this->assertSame(0, (int) $return->approved_status);
        $this->assertTrue($return->paid_owner_correction_pending);
        $this->assertSame('48.00', $return->net_amount);
        $this->assertSame('52.00', $return->total_debit);
        $this->assertSame('Cancelled', DB::table('cb_payment_vouchers_headers_new')->value('voucher_status'));
        $this->assertSame(1, (int) DB::table('cb_approval_items')->value('current_level'));
        $this->assertSame('Pending', DB::table('cb_approval_items')->value('status'));
        $this->assertSame(['Approved', 'Returned'], DB::table('cb_approval_actions')->orderBy('sequence_number')->pluck('action')->all());
        $debit = DB::table('cb_landlord_account')->where('transaction_number', 'REC-2026-00001');
        $this->assertSame($return->return_code, $debit->value('return_code'));
        $this->assertSame(0, (int) $debit->value('is_recovered'));

        // Run the normal final approval accounting step.
        $return->update(['approved_status' => 1]);
        app(ReturnPostingService::class)->postApproval($return, 5);
        $this->assertFalse($return->fresh()->paid_owner_correction_pending);
        $this->assertSame(1, (int) $debit->value('is_recovered'));
        $this->assertSame(11, (int) $debit->value('recovery_month'));
        $this->assertSame(1, DB::table('cb_landlord_account')->where('entry_type_code', '0005')->count());
        $this->assertSame(1, DB::table('cb_returns_clients')->where('transaction_number', 'REC-2026-00001')->count());
        $service->assertPayoutReady($return->fresh());
    }

    public function test_an_unrelated_invoice_an_oversized_debit_and_a_paid_return_are_left_alone(): void
    {
        $service = app(PaidOwnerReturnCorrectionService::class);
        $this->recovery(1, 'REC-2026-00002', 2);
        $this->recovery(90, 'REC-2026-00003');
        $this->assertSame([], $service->preview(ReturnSummary::findOrFail(1), false));

        DB::table('cb_returns_summary')->where('id', 1)->update(['paid_status' => 1]);
        $this->recovery(1, 'REC-2026-00004');
        $this->assertSame([], $service->preview(ReturnSummary::findOrFail(1), false));

        $this->expectException(ReturnApprovalException::class);
        $service->sendBack(1, 5, 'The return is already paid.', null);
    }

    public function test_a_later_generation_leaves_the_debit_available_for_the_original_unpaid_payout(): void
    {
        $this->recovery(40);
        $laterReturn = 'R1202612LAN-OLDP1';
        DB::table('cb_returns_clients')->insert([
            'return_code' => $laterReturn, 'return_period' => 202612, 'return_id' => 2, 'property_id' => 1,
            'client_id' => 1, 'property_code' => 'P1', 'dr_cr' => 'CR', 'net_amount' => 200,
        ]);
        $generator = new class
        {
            use ReturnsDeductionsTrait;

            public function addDeductions(): int
            {
                return $this->insertAdvancePaymentLines('202612', '05-Dec-2026', 5, 2026, 12, 1);
            }
        };

        $this->assertSame(0, $generator->addDeductions());
        $this->assertNull(DB::table('cb_landlord_account')->where('transaction_number', 'REC-2026-00001')->value('return_code'));

        DB::table('cb_returns_summary')->where('id', 1)->update(['paid_status' => 1]);
        $this->assertSame(1, $generator->addDeductions());
        $this->assertSame($laterReturn, DB::table('cb_landlord_account')->where('transaction_number', 'REC-2026-00001')->value('return_code'));
    }

    public function test_a_merged_payout_is_held_until_the_corrected_property_is_reapproved(): void
    {
        DB::table('cb_returns_summary')->where('id', 1)->update(['parent_return_code' => 'MERGED-1', 'is_merged' => true]);
        DB::table('cb_returns_summary')->insert([
            'id' => 2, 'return_code' => 'MERGED-1', 'return_period' => 202611, 'return_type' => 'MASTERRETURN',
            'landlord_code' => 'LAN-OLD', 'approved_status' => 1, 'paid_status' => 0, 'voucher_generated' => '0',
            'net_amount' => 88, 'net_balance' => 88, 'total_credit' => 88, 'total_debit' => 12,
        ]);
        DB::table('cb_returns_clients')->insert([
            'return_code' => 'MERGED-1', 'entry_type' => 'RETURN NET SUM', 'transaction_ref' => 'R1202611LAN-OLDP1',
            'dr_cr' => 'CR', 'net_amount' => 88,
        ]);
        $this->recovery(40);
        $service = app(PaidOwnerReturnCorrectionService::class);
        $master = ReturnSummary::findOrFail(2);
        $this->assertSame('P1', $service->preview($master, false)[0]['property_code']);
        $service->sendBack(1, 5, 'Correct this property before paying the merged return.', null);

        $master->refresh();
        $this->assertSame(0, (int) $master->approved_status);
        $this->assertSame('48.00', $master->net_amount);
        $this->assertTrue($master->paid_owner_correction_pending);
        $child = ReturnSummary::findOrFail(1);
        $child->update(['approved_status' => 1]);
        $posting = app(ReturnPostingService::class);
        $posting->postApproval($child, 5);
        $this->assertTrue($posting->finaliseMasterIfReady($child, 5));
        $this->assertSame(1, (int) $master->fresh()->approved_status);
        $this->assertFalse($master->fresh()->paid_owner_correction_pending);
    }
}
