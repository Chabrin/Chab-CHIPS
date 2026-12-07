<?php

namespace Tests\Integration;

use App\Exceptions\ClientAccountException;
use App\Http\Controllers\PaymentVouchersController;
use App\Models\PaymentVoucherHeader;
use App\Models\ReturnSummary;
use App\Models\User;
use App\Services\ReturnBankChargeService;
use App\Services\ReturnPostingService;
use App\Services\ReturnReconciliationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/**
 * Returns to Reconcile: finding the expenses posted after a return was generated, adding them to the return, the banking
 * services charge on the voucher, and undoing the charge when the voucher is cancelled. All SQL runs in connection-local
 * temporary tables, rolled back after each test.
 */
class ReturnsToReconcilePostgresTest extends TestCase
{
    use PostgresReturnFixtures { setUp as fixtureSetUp; }

    protected function setUp(): void
    {
        $this->fixtureSetUp();
        DB::statement('ALTER TABLE cb_returns_summary ADD COLUMN transaction_ref text, ADD COLUMN landlord_name text, ADD COLUMN client_id bigint,
            ADD COLUMN zone_id bigint, ADD COLUMN field_officer_id bigint, ADD COLUMN zone_supervisor_id bigint,
            ADD COLUMN zone_manager_id bigint, ADD COLUMN server_time timestamp, ADD COLUMN user_id bigint');
        DB::statement('ALTER TABLE cb_returns_summary ALTER COLUMN voucher_generated TYPE int USING voucher_generated::int,
            ALTER COLUMN voucher_generated SET DEFAULT 0, ALTER COLUMN voucher_generated SET NOT NULL');
        DB::statement('ALTER TABLE cb_returns_summary ALTER COLUMN reconciled_at TYPE timestamp USING NULL');
        DB::statement('ALTER TABLE cb_returns_clients ALTER COLUMN amount_text TYPE text USING amount_text::text');
        DB::statement('ALTER TABLE sys_pm_clients ADD COLUMN names text');
        DB::statement('ALTER TABLE sys_set_invoiceable_items ADD COLUMN IF NOT EXISTS billing_code text');
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ADD COLUMN IF NOT EXISTS processed text');
        DB::table('sys_pm_clients')->where('id', 1)->update(['names' => 'Test Landlord']);
        DB::table('cb_returns_summary')->delete();
        DB::table('cb_returns_clients')->delete();
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batches (id bigint PRIMARY KEY, batch_reference text, landlord_id bigint, landlord_name text, bank_detail_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_returns_merge_batch_items (id bigint, batch_id bigint, property_id bigint, landlord_ref text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE josya_users (id bigint, name text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_landlord_account (id bigserial PRIMARY KEY, client_id bigint, property_id bigint, landlord_code text, landlord_name text,
            property_code text, debit_amount numeric(18,2) DEFAULT 0, credit_amount numeric(18,2) DEFAULT 0, total_amount numeric(18,2), entry_type_code text,
            entry_particulars text, entry_description text, entry_sequence text, payment_ref text, payment_ref_type text, entry_date timestamp, account_status int,
            interest_rate numeric(18,2), audit_user text, vendor_id text, is_recovered int DEFAULT 0, return_code text, year int, month int, advance_id bigint,
            schedule_id bigint, recovery_year int, recovery_month int, recovery_server_time timestamp, return_transaction text, transaction_number text,
            gl_account text, pv_number text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_pm_clients_advances_requisitions (id bigint, voucher_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_gl_transactions (id bigint, trans_details text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE sys_set_bank_accounts (id bigint, account_name text, account_number text, bank_id bigint, current_status_id int) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_payment_vouchers_headers_new (id bigserial PRIMARY KEY, voucher_sequence bigint, voucher_number varchar, year int, month int,
            voucher_date timestamp, description text, vendor_id text, vendor_name text, vendor_type text, debit_amount numeric(18,2), credit_amount numeric(18,2),
            entry_count int, voucher_status varchar, is_deleted smallint DEFAULT 0, prepared_by text, checked_status int, checked_by text, authorized_status int,
            authorized_by text, is_printed smallint, checked_date timestamp, authorized_date timestamp, cancelled_by text, cancelled_at timestamp, cancel_reason text,
            created_at timestamp, updated_at timestamp) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_payment_vouchers_lines_new (id bigserial PRIMARY KEY, voucher_number varchar, entry_number int, entry_year int, entry_month int,
            account_number text, account_bank text, cheque_number text, cheque_leaf_id bigint, cheque_type text, voucher_type varchar, property_code text, dr_cr text,
            entry_id varchar, entry_description text, is_approved text, amount numeric(18,2), interest_rate numeric(18,2), gl_account text, transaction_number text,
            payee_name text, credit_account text, credit_month int, credit_year int, source_transaction text, cheque_posted text, cheque_open text, cheque_date timestamp,
            end_date timestamp, property_description text, unlocked_by text, unlocked_date timestamp, unlock_reason text, source_account_id bigint,
            created_at timestamp, updated_at timestamp) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_role_user (user_id bigint, role_id bigint) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_sub_modules (id bigint, sub_module_url text) ON COMMIT DROP');
        DB::statement('CREATE TEMP TABLE cb_sub_module_permissions (role_id bigint, sub_module_id bigint) ON COMMIT DROP');
        DB::table('cb_sub_modules')->insert(['id' => 1, 'sub_module_url' => '/create/payment/voucher']);
        DB::table('cb_role_user')->insert(['user_id' => 99, 'role_id' => 5]);
        DB::table('cb_sub_module_permissions')->insert(['role_id' => 5, 'sub_module_id' => 1]);
        DB::table('josya_users')->insert(['id' => 99, 'name' => 'Generator']);
        $user = new User();
        $user->forceFill(['id' => 99, 'name' => 'Generator']);
        Auth::setUser($user);
    }

    private function service(): ReturnReconciliationService
    {
        return app(ReturnReconciliationService::class);
    }

    /** An approved property return of client 1 with one rent line, as the return generation leaves it. */
    private function individual(string $code = 'R1202611LAN-OLD', int $propertyId = 2, float $net = 1000, string $type = 'MAINRETURN'): ReturnSummary
    {
        $id = DB::table('cb_returns_summary')->insertGetId(['return_code' => $code, 'property_code' => 'P' . $propertyId, 'landlord_code' => 'LAN-OLD',
            'client_id' => 1, 'year' => 2026, 'month' => 11, 'return_period' => 202611, 'return_type' => $type, 'approved_status' => 1, 'paid_status' => 0,
            'voucher_generated' => 0, 'net_amount' => $net, 'net_balance' => $net, 'total_credit' => $net, 'total_debit' => 0, 'commission_amount' => 0,
            'return_id' => 500 + $propertyId]);
        DB::table('cb_returns_clients')->insert(['return_code' => $code, 'return_period' => 202611, 'dr_cr' => 'CR', 'net_amount' => $net, 'property_code' => 'P' . $propertyId,
            'property_id' => $propertyId, 'client_id' => 1, 'zone_id' => 7, 'field_officer_id' => 8, 'return_id' => 500 + $propertyId]);
        $this->credit($code, $net);

        return ReturnSummary::findOrFail($id);
    }

    /** The RETURNS credit that final approval posts to the client account (a merged return has none, its property returns do). */
    private function credit(string $code, float $net): void
    {
        DB::table('cb_landlord_account')->insert(['client_id' => 1, 'landlord_code' => 'LAN-OLD', 'year' => 2026, 'month' => 11, 'entry_type_code' => '0005', 'return_code' => $code,
            'credit_amount' => $net, 'debit_amount' => 0, 'is_recovered' => 0, 'transaction_number' => 'C' . $code]);
    }

    private function ledger(array $row): int
    {
        return DB::table('cb_landlord_account')->insertGetId($row + ['client_id' => 1, 'landlord_code' => 'LAN-OLD', 'year' => 2026, 'month' => 11, 'is_recovered' => 0,
            'return_code' => null, 'entry_type_code' => '0015', 'entry_description' => 'CARETAKER', 'entry_particulars' => 'Caretaker salary', 'entry_date' => '2026-11-20 10:00:00',
            'transaction_number' => 'X' . random_int(100, 999999)]);
    }

    private function lateIds(ReturnSummary $return): array
    {
        return $this->service()->lateExpenses($return)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function batch(): void
    {
        DB::table('cb_returns_merge_batches')->insert(['id' => 1, 'batch_reference' => 'BATCH-1', 'landlord_id' => 1]);
        DB::table('cb_returns_merge_batch_items')->insert([
            ['id' => 1, 'batch_id' => 1, 'property_id' => 1, 'landlord_ref' => 'LAN-OLD'],
            ['id' => 2, 'batch_id' => 1, 'property_id' => 2, 'landlord_ref' => 'LAN-OLD'],
        ]);
    }

    public function test_a_return_with_nothing_posted_since_generation_has_no_late_expenses(): void
    {
        $return = $this->individual();
        $reserved = $this->ledger(['debit_amount' => 40, 'return_code' => 'R1202611LAN-OLD', 'is_recovered' => 1]);

        $this->assertSame([], $this->lateIds($return));
        $this->assertSame([$reserved], $this->service()->lockedExpenses($return)->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([], $this->service()->lateTotals(collect([$return])));
    }

    public function test_only_expenses_due_by_the_returns_month_and_not_reserved_elsewhere_are_late(): void
    {
        $return = $this->individual();
        $due = $this->ledger(['debit_amount' => 100]);
        $registration = $this->ledger(['debit_amount' => 25, 'entry_type_code' => '0023', 'month' => 9]);
        $this->ledger(['debit_amount' => 10, 'month' => 9]);                                              // an old expense that is not an advance or registration fee: next time
        $this->ledger(['debit_amount' => 10, 'month' => 12]);                                             // posted for a later month: not due yet
        $this->ledger(['debit_amount' => 10, 'return_code' => 'OTHER']);                                   // reserved by another return
        $this->ledger(['debit_amount' => 10, 'is_recovered' => 1]);                                        // already recovered
        $this->ledger(['debit_amount' => 10, 'client_id' => 2, 'landlord_code' => 'LAN-NEW']);             // another client
        $this->ledger(['debit_amount' => 10, 'entry_type_code' => '0005', 'credit_amount' => 10]);         // not an expense type

        $this->assertSame([$due, $registration], $this->lateIds($return));
        $this->assertSame([$return->id => ['count' => 2, 'total' => 125.0]], $this->service()->lateTotals(collect([$return])));
    }

    public function test_reconcile_adds_the_ticked_expenses_to_the_return_and_lowers_its_net(): void
    {
        $return = $this->individual();
        $a = $this->ledger(['debit_amount' => 100, 'transaction_number' => 'A1', 'entry_particulars' => 'Caretaker salary Nov']);
        $b = $this->ledger(['debit_amount' => 50, 'transaction_number' => 'A2', 'entry_type_code' => '0010', 'entry_description' => 'OTHER']);
        $untouched = $this->ledger(['debit_amount' => 30]);

        $result = $this->service()->reconcile($return, [$a, $b], 99, 'Generator');

        $this->assertSame(['count' => 2, 'total' => 150.0, 'net_balance' => 850.0, 'settled' => false], $result);
        $return->refresh();
        $this->assertSame(850.0, (float) $return->net_balance);
        $this->assertSame(850.0, (float) $return->net_amount);
        $this->assertSame(150.0, (float) $return->total_debit);
        $this->assertSame('Generator', $return->reconciled_by);
        $this->assertNotNull($return->reconciled_at);
        $this->assertSame(150.0, (float) $return->reconciled_total);
        $this->assertSame(0, (int) $return->paid_status);

        $lines = DB::table('cb_returns_clients')->where('return_code', $return->return_code)->where('dr_cr', 'DR')->orderBy('id')->get();
        $this->assertCount(2, $lines);
        $this->assertSame(['A1', 'A2'], $lines->pluck('transaction_number')->all());
        $this->assertSame([100.0, 50.0], $lines->map(fn ($l) => (float) $l->net_amount)->all());
        $this->assertSame(ReturnPostingService::SOURCE_LEDGER, $lines[0]->transaction_source);
        $this->assertSame(7, (int) $lines[0]->zone_id, 'The zone fields are copied from the return.');
        $this->assertSame('Caretaker salary Nov', $lines[0]->narration);

        foreach ([$a, $b] as $id) {
            $row = DB::table('cb_landlord_account')->find($id);
            $this->assertSame($return->return_code, $row->return_code);
            $this->assertSame(1, (int) $row->is_recovered);
            $this->assertSame(2026, (int) $row->recovery_year);
            $this->assertSame(11, (int) $row->recovery_month);
        }
        $this->assertNull(DB::table('cb_landlord_account')->find($untouched)->return_code);
        $this->assertSame([$untouched], $this->lateIds($return), 'What was not ticked is still on offer on the reconcile page.');
        $this->assertSame([], $this->service()->lateExpenses($return, false, true)->pluck('id')->all(), 'But it no longer holds the voucher back: it was seen at the reconcile.');
        $this->assertSame([$a, $b], $this->service()->lockedExpenses($return)->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_reconcile_refuses_more_than_the_return_a_row_it_could_not_take_and_nothing_ticked(): void
    {
        $return = $this->individual('R1202611LAN-OLD', 2, 100);
        $big = $this->ledger(['debit_amount' => 90]);
        $second = $this->ledger(['debit_amount' => 20]);
        $other = $this->ledger(['debit_amount' => 5, 'client_id' => 2, 'landlord_code' => 'LAN-NEW']);

        foreach ([[[$big, $second], 'more than the return'], [[$other], 'can no longer be added']] as [$ids, $message]) {
            try {
                $this->service()->reconcile($return, $ids, 99, 'Generator');
                $this->fail('Expected a refusal: ' . $message);
            } catch (ClientAccountException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertSame(100.0, (float) ReturnSummary::findOrFail($return->id)->net_balance);
        $this->assertSame(0, DB::table('cb_returns_clients')->where('dr_cr', 'DR')->count());
        $this->assertSame(0, DB::table('cb_landlord_account')->whereNotNull('return_code')->where('debit_amount', '>', 0)->count());
    }

    public function test_expenses_that_use_up_the_whole_return_settle_it_without_a_voucher(): void
    {
        $return = $this->individual('R1202611LAN-OLD', 2, 150);
        $id = $this->ledger(['debit_amount' => 150]);

        $result = $this->service()->reconcile($return, [$id], 99, 'Generator');

        $this->assertTrue($result['settled']);
        $return->refresh();
        $this->assertSame(0.0, (float) $return->net_balance);
        $this->assertSame(1, (int) $return->paid_status);
        $this->assertSame(0.0, (float) $return->amount_paid);
    }

    public function test_a_return_that_is_paid_has_a_voucher_or_is_waiting_for_a_merged_return_cannot_be_reconciled(): void
    {
        $return = $this->individual();
        $id = $this->ledger(['debit_amount' => 10]);

        foreach (['paid_status' => 1, 'voucher_generated' => 1, 'approved_status' => 0] as $column => $value) {
            DB::table('cb_returns_summary')->where('id', $return->id)->update([$column => $value]);
            $this->assertNotNull($this->service()->refusal(ReturnSummary::findOrFail($return->id)), $column);
            DB::table('cb_returns_summary')->where('id', $return->id)->update([$column => $column === 'approved_status' ? 1 : 0]);
        }

        DB::table('cb_returns_summary')->where('id', $return->id)->update(['parent_return_code' => 'R1202611LAN-OLD-1', 'is_merged' => true]);
        $this->assertStringContainsString('merged return', $this->service()->refusal(ReturnSummary::findOrFail($return->id)));
        $this->assertSame(0, DB::table('cb_landlord_account')->whereNotNull('return_code')->where('debit_amount', '>', 0)->count());
        $this->assertNotNull($id);
    }

    public function test_a_client_with_a_merge_batch_has_property_expenses_on_the_property_return_and_the_rest_on_the_merged_return(): void
    {
        $this->batch();
        DB::table('sys_pm_properties')->insert(['id' => 3, 'reference_number' => 'P3', 'property_name' => 'Standalone']);
        $standalone = $this->individual('R1202611LAN-OLDP3', 3, 500);
        $mine = $this->ledger(['debit_amount' => 10, 'property_id' => 3, 'property_code' => 'P3']);
        $this->ledger(['debit_amount' => 20, 'property_id' => 1, 'property_code' => 'P1']);    // a batch property: the merged return's
        $this->ledger(['debit_amount' => 30]);                                                  // no property: the merged return's

        $this->assertSame([$mine], $this->lateIds($standalone));
    }

    public function test_a_merged_return_takes_the_client_expenses_of_its_batch_as_less_lines(): void
    {
        $this->batch();
        $master = $this->individual('R1202611LAN-OLD-1', 2, 300, 'MASTERRETURN');
        DB::table('cb_returns_summary')->where('id', $master->id)->update(['property_code' => null]);
        foreach ([1, 2] as $property) {
            DB::table('cb_returns_summary')->insert(['return_code' => 'R1202611LAN-OLDP' . $property, 'property_code' => 'P' . $property, 'landlord_code' => 'LAN-OLD',
                'year' => 2026, 'month' => 11, 'return_period' => 202611, 'return_type' => 'MAINRETURN', 'approved_status' => 1, 'paid_status' => 0,
                'voucher_generated' => 0, 'net_balance' => 150, 'parent_return_code' => 'R1202611LAN-OLD-1', 'is_merged' => true]);
            $this->credit('R1202611LAN-OLDP' . $property, 150);
        }
        $noProperty = $this->ledger(['debit_amount' => 10, 'entry_type_code' => '0010']);
        $batchProperty = $this->ledger(['debit_amount' => 5, 'property_id' => 1, 'property_code' => 'P1', 'transaction_number' => 'B1']);
        $this->ledger(['debit_amount' => 3, 'property_id' => 1, 'property_code' => 'P1', 'entry_type_code' => '0024']);     // a recovery stays with its property
        $this->ledger(['debit_amount' => 7, 'property_id' => 99, 'property_code' => 'P99']);                                 // not in the batch

        $this->assertSame([$noProperty, $batchProperty], $this->lateIds($master));

        $result = $this->service()->reconcile($master, [$noProperty, $batchProperty], 99, 'Generator');

        $this->assertSame(285.0, $result['net_balance']);
        $lines = DB::table('cb_returns_clients')->where('return_code', 'R1202611LAN-OLD-1')->where('dr_cr', 'DR')->orderBy('id')->get();
        $this->assertSame(['DEDUCTION', 'DEDUCTION'], $lines->pluck('entry_description')->all());
        $this->assertSame('Advance Payments-From Landlord Acc', $lines[0]->entry_type);
        $this->assertSame([10.0, 5.0], $lines->map(fn ($l) => (float) $l->net_amount)->all());
        $this->assertSame(15.0, (float) ReturnSummary::findOrFail($master->id)->total_debit);
        $this->assertSame(0, (int) ReturnSummary::where('return_code', 'R1202611LAN-OLDP1')->value('paid_status'), 'The property returns of a merged return are not touched.');
    }

    public function test_the_banking_services_charge_is_taken_off_the_return_and_put_back(): void
    {
        $return = $this->individual();
        $service = app(ReturnBankChargeService::class);

        $ledgerId = $service->post($return, 100, 99);
        $return->refresh();
        $service->attachVoucher($ledgerId, 'PV202611001');

        $row = DB::table('cb_landlord_account')->find($ledgerId);
        $this->assertSame('0019', $row->entry_type_code);
        $this->assertSame(100.0, (float) $row->debit_amount);
        $this->assertSame(1, (int) $row->is_recovered);
        $this->assertSame($return->return_code, $row->return_code);
        $this->assertSame('PV202611001', $row->pv_number);
        $this->assertSame('BANKING SERVICES', $row->entry_description);
        $this->assertSame(900.0, (float) $return->net_balance);
        $this->assertSame(100.0, (float) $return->total_debit);
        $line = DB::table('cb_returns_clients')->where('return_code', $return->return_code)->where('dr_cr', 'DR')->first();
        $this->assertSame($row->transaction_number, $line->transaction_number);
        $this->assertSame(100.0, (float) $line->net_amount);
        $this->assertSame('BANKING SERVICES', $line->entry_description);

        try {
            $service->post($return, 100, 99);
            $this->fail('A return takes the charge once.');
        } catch (ClientAccountException $e) {
            $this->assertStringContainsString('already has a banking services charge', $e->getMessage());
        }

        $voucher = new PaymentVoucherHeader(['voucher_number' => 'PV202611001']);
        ReturnBankChargeService::undoForVoucher($voucher);

        $this->assertNull(DB::table('cb_landlord_account')->find($ledgerId));
        $this->assertSame(0, DB::table('cb_returns_clients')->where('return_code', $return->return_code)->where('dr_cr', 'DR')->count());
        $return->refresh();
        $this->assertSame(1000.0, (float) $return->net_balance);
        $this->assertSame(1000.0, (float) $return->net_amount);
        $this->assertSame(0.0, (float) $return->total_debit);
    }

    public function test_the_charge_is_refused_when_the_return_is_too_small_and_a_banking_services_row_of_another_kind_is_left_alone(): void
    {
        $return = $this->individual('R1202611LAN-OLD', 2, 100);
        $legacy = $this->ledger(['debit_amount' => 100, 'entry_type_code' => '0019', 'return_code' => 'R1202611LAN-OLD', 'is_recovered' => 1, 'pv_number' => 'PV202611002']);

        $this->assertFalse(ReturnBankChargeService::fits($return, 100));
        $this->expectException(ClientAccountException::class);

        try {
            app(ReturnBankChargeService::class)->post($return, 100, 99);
        } finally {
            ReturnBankChargeService::undoForVoucher(new PaymentVoucherHeader(['voucher_number' => 'PV202611002']));
            $this->assertNotNull(DB::table('cb_landlord_account')->find($legacy), 'Only the charges this feature posts are undone.');
        }
    }

    public function test_the_charge_on_a_merged_return_is_a_less_line(): void
    {
        $this->batch();
        $master = $this->individual('R1202611LAN-OLD-1', 2, 300, 'MASTERRETURN');
        DB::table('cb_returns_summary')->where('id', $master->id)->update(['property_code' => null]);
        foreach ([1, 2] as $property) {
            DB::table('cb_returns_summary')->insert(['return_code' => 'R1202611LAN-OLDP' . $property, 'property_code' => 'P' . $property, 'landlord_code' => 'LAN-OLD',
                'return_type' => 'MAINRETURN', 'parent_return_code' => 'R1202611LAN-OLD-1', 'is_merged' => true]);
            $this->credit('R1202611LAN-OLDP' . $property, 150);
        }

        $ledgerId = app(ReturnBankChargeService::class)->post(ReturnSummary::findOrFail($master->id), 100, 99);

        $line = DB::table('cb_returns_clients')->where('return_code', 'R1202611LAN-OLD-1')->where('dr_cr', 'DR')->first();
        $this->assertSame('DEDUCTION', $line->entry_description);
        $this->assertSame(100.0, (float) $line->net_amount);
        $this->assertStringContainsString('MERGED RETURN', DB::table('cb_landlord_account')->find($ledgerId)->entry_particulars);
        $this->assertSame(200.0, (float) ReturnSummary::findOrFail($master->id)->net_balance);
    }

    public function test_an_expense_older_than_the_return_is_not_late_and_a_review_releases_what_was_seen(): void
    {
        $return = $this->individual();
        DB::table('cb_returns_summary')->where('id', $return->id)->update(['prepared_date' => '2026-11-10 09:00:00']);
        $return = ReturnSummary::findOrFail($return->id);
        $older = $this->ledger(['debit_amount' => 10, 'entry_date' => '2026-11-05 10:00:00']);   // seen by the generation and left for the next return
        $after = $this->ledger(['debit_amount' => 20, 'entry_date' => '2026-11-15 10:00:00']);

        $this->assertSame([$after], $this->lateIds($return));

        // The accountant looks and adds nothing: the return is as it was, and that expense is not offered again
        $result = $this->service()->reconcile($return, [], 99, 'Generator');

        $this->assertSame(['count' => 0, 'total' => 0.0, 'net_balance' => 1000.0, 'settled' => false], $result);
        $return->refresh();
        $this->assertSame('Generator', $return->reconciled_by);
        $this->assertNotNull($return->reconciled_at);
        $this->assertSame(0, DB::table('cb_returns_clients')->where('dr_cr', 'DR')->count());
        $unreviewed = fn () => $this->service()->lateExpenses($return, false, true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([], $unreviewed(), 'What was seen at the review no longer holds the voucher back.');
        $this->assertSame([$after], $this->lateIds($return), 'It is still on offer on the reconcile page.');

        $newer = $this->ledger(['debit_amount' => 5, 'entry_date' => now()->addMinute()->format('Y-m-d H:i:s')]);
        $this->assertSame([$newer], $unreviewed(), 'Something posted after the review does.');
        $this->assertSame([$after, $newer], $this->lateIds($return));
        $this->assertNotNull($older);
    }

    public function test_a_return_with_no_returns_credit_cannot_take_expenses_or_the_charge(): void
    {
        $return = $this->individual();
        DB::table('cb_landlord_account')->where('entry_type_code', '0005')->delete();
        $id = $this->ledger(['debit_amount' => 10]);

        foreach ([fn () => $this->service()->reconcile($return, [$id], 99, 'Generator'), fn () => app(ReturnBankChargeService::class)->post($return, 100, 99)] as $attempt) {
            try {
                $attempt();
                $this->fail('A return with no RETURNS credit cannot be changed.');
            } catch (ClientAccountException $e) {
                $this->assertStringContainsString('no RETURNS credit', $e->getMessage());
            }
        }

        $this->assertSame(1000.0, (float) ReturnSummary::findOrFail($return->id)->net_balance);
        $this->assertSame(0, DB::table('cb_landlord_account')->whereNotNull('return_code')->where('debit_amount', '>', 0)->count());

        $response = $this->createVoucher($return, ['charge_bank' => '1', 'via_reconcile' => '1'], 900);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, PaymentVoucherHeader::count());
    }

    public function test_a_mini_return_of_a_batch_property_takes_only_the_paid_owner_and_recovery_debits(): void
    {
        $this->batch();
        $mini = $this->individual('R2202611LAN-OLDP1', 1, 200, 'MINIRETURN');
        $this->ledger(['debit_amount' => 10, 'property_id' => 1, 'property_code' => 'P1']);                                 // caretaker salary: the merged return's
        $recovery = $this->ledger(['debit_amount' => 3, 'property_id' => 1, 'property_code' => 'P1', 'entry_type_code' => '0024']);

        $this->assertSame([$recovery], $this->lateIds($mini));
    }

    public function test_a_utility_return_never_takes_client_expenses(): void
    {
        $utility = $this->individual('RU1202611LAN-OLD', 2, 100, 'UTILITYRETURN');
        $this->ledger(['debit_amount' => 10]);

        $this->assertSame([], $this->lateIds($utility));
        $this->assertSame([], $this->service()->lateTotals(collect([$utility])));
    }

    public function test_the_charge_and_reconcile_options_of_the_shared_save_need_the_voucher_menu(): void
    {
        $return = $this->individual();
        DB::table('cb_sub_module_permissions')->delete();

        $refused = $this->createVoucher($return, ['charge_bank' => '1', 'via_reconcile' => '1'], 900);
        $this->assertSame(403, $refused->getStatusCode());
        $this->assertSame(0, PaymentVoucherHeader::count());
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0019')->count());

        // The old tab sends neither option and is not affected
        $this->assertSame(200, $this->createVoucher($return)->getStatusCode());
    }

    public function test_an_expense_posted_before_the_return_was_generated_but_left_off_it_can_be_added_from_the_older_list(): void
    {
        $return = $this->individual();
        DB::table('cb_returns_summary')->where('id', $return->id)->update(['prepared_date' => '2026-11-10 09:00:00']);
        $return = ReturnSummary::findOrFail($return->id);
        $older = $this->ledger(['debit_amount' => 25, 'entry_type_code' => '0023', 'entry_date' => '2026-11-05 10:00:00', 'transaction_number' => 'REG-1']);
        $this->ledger(['debit_amount' => 10, 'month' => 9, 'entry_date' => '2026-09-05 10:00:00']);                 // not due: an old expense that is not an advance or a fee
        $this->ledger(['debit_amount' => 10, 'client_id' => 2, 'landlord_code' => 'LAN-NEW', 'entry_date' => '2026-11-05 10:00:00']);   // another client
        $late = $this->ledger(['debit_amount' => 20, 'entry_date' => '2026-11-15 10:00:00']);

        $ids = fn ($rows) => $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$older], $ids($this->service()->olderExpenses($return)));
        $this->assertSame([$late], $this->lateIds($return), 'The two lists do not overlap.');
        $this->assertSame([$return->id => ['count' => 1, 'total' => 25.0]], $this->service()->olderTotals(collect([$return])));
        $this->assertSame([$return->id => ['count' => 1, 'total' => 20.0]], $this->service()->lateTotals(collect([$return])), 'An older expense is not late, so it does not hold the voucher back.');

        $result = $this->service()->reconcile($return, [$older], 99, 'Generator');

        $this->assertSame(975.0, $result['net_balance']);
        $row = DB::table('cb_landlord_account')->find($older);
        $this->assertSame($return->return_code, $row->return_code);
        $this->assertSame(1, (int) $row->is_recovered);
        $this->assertSame(1, DB::table('cb_returns_clients')->where('return_code', $return->return_code)->where('dr_cr', 'DR')->where('transaction_number', 'REG-1')->count());
        $this->assertSame([], $ids($this->service()->olderExpenses($return)), 'Once added it is no longer on offer.');
    }

    public function test_the_registration_fee_of_a_batch_property_can_be_added_to_the_merged_return_generated_without_it(): void
    {
        $this->batch();
        $master = $this->individual('R1202611LAN-OLD-1', 2, 3000, 'MASTERRETURN');
        DB::table('cb_returns_summary')->where('id', $master->id)->update(['property_code' => null, 'prepared_date' => '2026-12-01 09:00:00']);
        foreach ([1, 2] as $property) {
            DB::table('cb_returns_summary')->insert(['return_code' => 'R1202611LAN-OLDP' . $property, 'property_code' => 'P' . $property, 'landlord_code' => 'LAN-OLD',
                'return_type' => 'MAINRETURN', 'parent_return_code' => 'R1202611LAN-OLD-1', 'is_merged' => true]);
            $this->credit('R1202611LAN-OLDP' . $property, 150);
        }
        $master = ReturnSummary::findOrFail($master->id);
        $fee = $this->ledger(['debit_amount' => 1500, 'entry_type_code' => '0023', 'property_id' => 1, 'property_code' => 'P1', 'entry_date' => '2026-11-19 10:00:00', 'transaction_number' => 'REG-14913']);
        $recovery = $this->ledger(['debit_amount' => 3, 'entry_type_code' => '0024', 'property_id' => 1, 'property_code' => 'P1', 'entry_date' => '2026-11-19 10:00:00']);   // stays with its property

        $this->assertSame([], $this->lateIds($master), 'Nothing was posted after the merged return was generated.');
        $this->assertSame([$fee], $this->service()->olderExpenses($master)->pluck('id')->map(fn ($id) => (int) $id)->all(), 'The recovery debit is not offered on the merged return.');

        $result = $this->service()->reconcile($master, [$fee], 99, 'Generator');

        $this->assertSame(1500.0, $result['net_balance']);
        $this->assertSame(1500.0, (float) ReturnSummary::findOrFail($master->id)->total_debit);
        $line = DB::table('cb_returns_clients')->where('return_code', 'R1202611LAN-OLD-1')->where('dr_cr', 'DR')->first();
        $this->assertSame('DEDUCTION', $line->entry_description, 'A line on the merged return\'s Less list.');
        $this->assertSame(1500.0, (float) $line->net_amount);
        $this->assertSame('R1202611LAN-OLD-1', DB::table('cb_landlord_account')->find($fee)->return_code);
        $this->assertNull(DB::table('cb_landlord_account')->find($recovery)->return_code, 'The recovery stays with its property return.');
    }

    public function test_an_older_expense_of_another_return_or_a_return_without_a_generation_time_is_not_offered(): void
    {
        $return = $this->individual();                                   // no prepared_date
        $this->ledger(['debit_amount' => 25, 'entry_type_code' => '0023', 'entry_date' => '2026-11-05 10:00:00']);
        $this->assertSame(0, $this->service()->olderExpenses($return)->count());

        DB::table('cb_returns_summary')->where('id', $return->id)->update(['prepared_date' => '2026-11-10 09:00:00']);
        $return = ReturnSummary::findOrFail($return->id);
        $foreign = $this->ledger(['debit_amount' => 5, 'client_id' => 2, 'landlord_code' => 'LAN-NEW', 'entry_date' => '2026-11-05 10:00:00']);

        $this->expectException(ClientAccountException::class);
        $this->service()->reconcile($return, [$foreign], 99, 'Generator');
    }

    private function createVoucher(ReturnSummary $return, array $extra = [], float $net = 1000): \Illuminate\Http\JsonResponse
    {
        return app(PaymentVouchersController::class)->createReturnVoucher(Request::create('/test', 'POST', $extra + [
            'return_summary_id' => $return->id, 'landlord_id' => 1, 'vendor_name' => 'Test Landlord', 'vendor_type' => 'Landlord',
            'voucher_date' => '2026-11-26', 'post_year' => 2026, 'post_month' => 11, 'net_balance' => $net,
        ]));
    }

    public function test_a_voucher_from_returns_to_reconcile_pays_the_net_of_the_charge_and_cancelling_it_puts_the_charge_back(): void
    {
        $return = $this->individual();

        $response = $this->createVoucher($return, ['charge_bank' => '1', 'via_reconcile' => '1'], 900);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $header = PaymentVoucherHeader::firstOrFail();
        $this->assertSame(900.0, (float) $header->debit_amount);
        $this->assertSame(900.0, (float) DB::table('cb_payment_vouchers_lines_new')->sum('amount'));
        $return->refresh();
        $this->assertSame(900.0, (float) $return->net_balance);
        $this->assertSame(1, (int) $return->voucher_generated);
        $charge = DB::table('cb_landlord_account')->where('entry_type_code', '0019')->first();
        $this->assertSame($header->voucher_number, $charge->pv_number);

        app(ReturnPostingService::class)->releaseVoucher($header);

        $return->refresh();
        $this->assertSame(1000.0, (float) $return->net_balance);
        $this->assertSame(0, (int) $return->voucher_generated);
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0019')->count());
        $this->assertSame(0, DB::table('cb_returns_clients')->where('dr_cr', 'DR')->count());
    }

    public function test_a_voucher_without_the_charge_or_from_the_old_tab_is_unchanged(): void
    {
        $return = $this->individual();
        $this->ledger(['debit_amount' => 10]);   // late, but the old tab does not check

        $response = $this->createVoucher($return);

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertSame(1000.0, (float) PaymentVoucherHeader::firstOrFail()->debit_amount);
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0019')->count());
    }

    public function test_a_voucher_from_returns_to_reconcile_is_refused_while_expenses_are_still_to_reconcile(): void
    {
        $return = $this->individual();
        $this->ledger(['debit_amount' => 10]);

        $response = $this->createVoucher($return, ['charge_bank' => '1', 'via_reconcile' => '1'], 900);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Reconcile it first', $response->getData(true)['message']);
        $this->assertSame(0, PaymentVoucherHeader::count());
        $this->assertSame(0, DB::table('cb_landlord_account')->where('entry_type_code', '0019')->count());
    }

    public function test_a_voucher_with_a_charge_the_return_cannot_bear_is_refused_and_leaves_nothing_behind(): void
    {
        $return = $this->individual('R1202611LAN-OLD', 2, 100);

        $response = $this->createVoucher($return, ['charge_bank' => '1', 'via_reconcile' => '1'], 0.01);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, PaymentVoucherHeader::count());
        $this->assertSame(0, DB::table('cb_landlord_account')->where('debit_amount', '>', 0)->count());
        $this->assertSame(100.0, (float) ReturnSummary::findOrFail($return->id)->net_balance);
    }
}
