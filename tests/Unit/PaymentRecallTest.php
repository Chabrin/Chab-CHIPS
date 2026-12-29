<?php

namespace Tests\Unit;

use App\Exceptions\PaymentReversalException;
use App\Http\Controllers\PaymentRecallController;
use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\User;
use App\Services\BankStatement\BankStatementPaymentService;
use App\Services\PaymentAllocationService;
use App\Services\PaymentMoveService;
use App\Services\PaymentRecallService;
use App\Services\UnappliedPaymentService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * Recalling a payment from an invoice, then putting the freed money somewhere else, on another unit included. The paid
 * state is built with the real allocation, so what is recalled is what production writes. Only the automatic run's
 * invoice list is Postgres SQL, so that one query is replaced.
 */
class PaymentRecallTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    const PAYMENT = 100;
    const ACTOR = 1;

    private PaymentRecallService $recalls;

    private PaymentAllocationService $allocation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        $this->createTables();

        (include database_path('migrations/2026_12_28_120000_create_payment_recalls.php'))->up();
        (include database_path('migrations/2026_12_29_120000_create_payment_moves.php'))->up();

        $this->recalls = app(PaymentRecallService::class);
        $this->allocation = app(PaymentAllocationService::class);

        DB::table('josya_users')->insert(['id' => self::ACTOR, 'name' => 'Recaller']);
        DB::table('sys_pm_clients')->insert(['id' => 5, 'names' => 'Test Tenant']);
        DB::table('sys_pm_units')->insert(['id' => 3, 'unit_code' => 'TEST-A1']);
        DB::table('sys_pm_properties')->insert(['id' => 2, 'property_name' => 'Test Court']);
        DB::table('sys_gl_accounts_setup')->insert(['id' => 1, 'clients_bank_account_id' => 12, 'business_bank_account_id' => 13, 'earned_commission_acc_id' => 14]);
        DB::table('sys_pm_service_agreements')->insert(['id' => 1, 'commission_percentage' => 10]);
        DB::table('cb_bank_statement_uploads')->insert(['id' => 9, 'bank' => 'equity']);
        DB::table('cb_equity_statement_lines')->insert(['id' => 1, 'upload_id' => 9, 'payment_id' => self::PAYMENT, 'match_status' => 'Paid', 'receipt_status' => 'Sent']);

        $this->invoice(1, 10000);
        $this->invoice(2, 5000);
        $this->payment(self::PAYMENT, 12000);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    public function test_a_recall_reopens_the_invoice_frees_the_money_and_reverses_the_books(): void
    {
        $allocation = $this->pay(1);

        $record = $this->recalls->recall($allocation, 'Paid the wrong month', self::ACTOR);

        $invoice = DB::table('sys_pm_debtors_invoices')->find(1);
        $this->assertEquals(10000, $invoice->current_balance);
        $this->assertEquals(1, $invoice->current_status_id);
        $this->assertEquals(11, DB::table('sys_pm_tenants_payments')->find(self::PAYMENT)->current_status_id);
        $this->assertNull(DB::table('sys_pm_tenants_payments_invoices')->find($allocation));

        // The credit stays and a debit cancels it
        $this->assertEquals(10000, DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id', 1)->sum('credit_amount'));
        $this->assertEquals(10000, DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id', 1)->sum('debit_amount'));

        // Two journals that cancel account by account, the commission split included
        $this->assertSame(2, DB::table('sys_gl_transactions')->count());
        $this->assertEquals(0, DB::table('sys_gl_transactions_91_repeat')->where('account_id', 14)->sum('amount'));
        $this->assertEquals(0, DB::table('sys_gl_transactions_91_repeat')->where('account_id', 12)->sum('amount'));
        $this->assertEquals(0, DB::table('sys_gl_transactions_91_repeat')->sum('amount'));

        $this->assertSame('RCL-000001', $record->reference);
        $this->assertSame('Paid the wrong month', $record->reason);
        $this->assertSame('Recaller', $record->recalled_by_name);
        $this->assertStringContainsString('RCL-000001', DB::table('cb_equity_statement_lines')->find(1)->match_note);
        $this->assertSame('Paid', DB::table('cb_equity_statement_lines')->find(1)->match_status);
    }

    public function test_only_the_chosen_invoice_is_recalled(): void
    {
        $first = $this->pay(1);
        $this->pay(2);

        $this->recalls->recall($first, 'Wrong invoice', self::ACTOR);

        $this->assertEquals(10000, DB::table('sys_pm_debtors_invoices')->find(1)->current_balance);
        $this->assertEquals(3000, DB::table('sys_pm_debtors_invoices')->find(2)->current_balance);
        $this->assertEquals(12, DB::table('sys_pm_tenants_payments')->find(self::PAYMENT)->current_status_id);
        $this->assertEquals(2000, DB::table('sys_pm_tenants_payments_invoices')->sum('amount_allocated'));
    }

    public function test_the_same_money_can_go_back_and_be_recalled_again(): void
    {
        $this->recalls->recall($this->pay(1), 'First time', self::ACTOR);
        $again = $this->pay(1);

        $record = $this->recalls->recall($again, 'Second time', self::ACTOR);

        $this->assertSame('RCL-000002', $record->reference);
        $this->assertEquals(10000, DB::table('sys_pm_debtors_invoices')->find(1)->current_balance);
        $this->assertSame(4, DB::table('sys_gl_transactions')->count());
        $this->assertEquals(0, DB::table('sys_gl_transactions_91_repeat')->sum('amount'));
    }

    public function test_the_same_allocation_cannot_be_recalled_twice(): void
    {
        $allocation = $this->pay(1);
        $this->recalls->recall($allocation, 'Once', self::ACTOR);

        $this->expectException(PaymentReversalException::class);
        $this->expectExceptionMessage('already been recalled');
        $this->recalls->recall($allocation, 'Twice', self::ACTOR);
    }

    public function test_the_months_rent_on_a_return_can_be_recalled_and_the_return_is_left_alone(): void
    {
        $allocation = $this->pay(1);
        $this->returnLine(1, 'RENT CURRENT', 10000);
        DB::table('sys_pm_debtors_invoices')->where('id', 1)->update(['processed' => 'Yes']);
        $lines = DB::table('cb_returns_clients')->get()->toArray();

        $preview = $this->recalls->preview($allocation);
        $this->assertSame([], $preview['blockers']);
        $this->assertStringContainsString('already on a landlord return', $preview['landlord_note']);
        $this->recalls->recall($allocation, 'Wrong invoice', self::ACTOR);

        $invoice = DB::table('sys_pm_debtors_invoices')->find(1);
        $this->assertEquals([10000, 1, 'Yes'], [$invoice->current_balance, $invoice->current_status_id, $invoice->processed]);
        $this->assertEquals($lines, DB::table('cb_returns_clients')->get()->toArray());
    }

    public function test_arrears_a_return_passed_on_from_this_payment_cannot_be_recalled(): void
    {
        $allocation = $this->pay(1);
        $this->returnLine(1, 'RENT ARREARS', 10000);

        $this->assertRefused($allocation, 'landlord return');
        $this->assertNull($this->recalls->preview($allocation)['landlord_note']);
    }

    public function test_a_recall_is_allowed_only_while_the_invoice_still_holds_what_was_passed_on(): void
    {
        $this->payment(101, 4000);
        $this->assertTrue($this->allocation->manualAllocate(101, 1)['success']);
        $first = (int) DB::table('sys_pm_tenants_payments_invoices')->max('id');
        $second = $this->pay(1);
        $this->returnLine(1, 'RENT ARREARS', 4000);

        $this->assertTrue($this->recalls->canRecall($first));
        $this->recalls->recall($second, 'Wrong invoice', self::ACTOR);
        $this->assertRefused($first, 'landlord return');
    }

    public function test_a_bill_passed_on_as_collected_is_refused_unless_the_landlord_gets_it_in_advance(): void
    {
        DB::table('sys_set_invoiceable_items')->insert(['id' => 7, 'item_name' => 'Water Bill', 'advance_payable' => 'No']);
        DB::table('sys_pm_debtors_invoices')->where('id', 2)->update(['item_type_id' => 7, 'created_by' => self::ACTOR]);
        $allocation = $this->pay(2);
        $this->returnLine(2, 'Water Bill', 5000);
        $this->assertRefused($allocation, 'landlord return');

        DB::table('sys_set_invoiceable_items')->where('id', 7)->update(['advance_payable' => 'Yes']);
        $this->assertTrue($this->recalls->canRecall($allocation));
    }

    public function test_a_line_the_landlord_was_given_nothing_on_does_not_refuse(): void
    {
        $allocation = $this->pay(1);
        $this->returnLine(1, 'Water Bill', 0);

        $this->assertTrue($this->recalls->canRecall($allocation));
    }

    public function test_a_recovery_is_refused(): void
    {
        $allocation = $this->pay(1);
        DB::table('sys_pm_tenants_payments')->where('id', self::PAYMENT)->update(['recovery_type_id' => '37']);

        $this->assertRefused($allocation, 'recovery');
    }

    public function test_a_record_from_the_old_system_is_refused(): void
    {
        $allocation = $this->pay(1);
        DB::table('sys_pm_tenants_payments')->where('id', self::PAYMENT)->update(['current_status_id' => 1]);

        $this->assertRefused($allocation, 'old system');
    }

    public function test_an_invoice_that_also_carries_an_old_system_payment_record_is_refused(): void
    {
        // Another tenant's migrated record under this invoice's id: the payment only takes what is left after it
        DB::table('sys_pm_tenants_payments_invoices')->insert(['payment_id' => 999, 'invoice_id' => 1, 'tenant_id' => 95, 'amount_allocated' => 4000]);
        $allocation = $this->pay(1);
        $this->assertEquals(6000, DB::table('sys_pm_tenants_payments_invoices')->find($allocation)->amount_allocated);

        $this->assertRefused($allocation, 'old system');
        $this->assertFalse($this->recalls->canRecall($allocation));
    }

    public function test_an_old_system_record_of_the_same_tenant_refuses_it_too(): void
    {
        DB::table('sys_pm_tenants_payments')->insert(['id' => 50, 'tenant_id' => 5, 'amount' => 1000, 'current_status_id' => 1]);
        DB::table('sys_pm_tenants_payments_invoices')->insert(['payment_id' => 50, 'invoice_id' => 1, 'tenant_id' => 5, 'amount_allocated' => 1000]);

        $this->assertRefused($this->pay(1), 'old system');
    }

    public function test_recall_is_offered_only_when_nothing_blocks_it(): void
    {
        $allocation = $this->pay(1);
        $this->assertTrue($this->recalls->canRecall($allocation));
        $this->assertFalse($this->recalls->canRecall($allocation + 1));

        $this->returnLine(1, 'RENT ARREARS', 10000);
        $this->assertFalse($this->recalls->canRecall($allocation));
    }

    public function test_an_open_wrong_code_claim_blocks_and_a_finished_one_does_not(): void
    {
        $allocation = $this->pay(1);
        DB::table('unit_changes')->insert(['id' => 1, 'payment_id' => self::PAYMENT, 'state' => 'pending']);
        $this->assertRefused($allocation, 'wrong code claim');

        DB::table('unit_changes')->where('id', 1)->update(['state' => 'completed']);
        $this->assertSame([], $this->recalls->preview($allocation)['blockers']);
    }

    public function test_a_settled_exit_blocks_but_one_from_an_earlier_stay_does_not(): void
    {
        $allocation = $this->pay(1);
        DB::table('cb_tenant_exits')->insert(['id' => 1, 'tenant_id' => 5, 'unit_id' => 3, 'current_status_id' => 2, 'finalised_at' => '2025-06-30 00:00:00']);
        $this->assertSame([], $this->recalls->preview($allocation)['blockers']);

        DB::table('cb_tenant_exits')->where('id', 1)->update(['finalised_at' => '2026-12-01 00:00:00']);
        $this->assertRefused($allocation, 'exit account');
    }

    public function test_a_settlement_awaiting_approval_blocks(): void
    {
        $allocation = $this->pay(1);
        DB::table('cb_tenant_exits')->insert(['id' => 1, 'tenant_id' => 5, 'unit_id' => 3, 'current_status_id' => 1]);
        DB::table('cb_tenant_exit_settlements')->insert(['exit_id' => 1, 'current_status_id' => 1]);

        $this->assertRefused($allocation, 'exit account');
    }

    public function test_a_ledger_that_does_not_agree_is_refused(): void
    {
        $allocation = $this->pay(1);
        DB::table('sys_pm_tenants_accounts_trans')->delete();

        $this->assertRefused($allocation, 'tenant ledger');
    }

    public function test_a_missing_journal_is_refused(): void
    {
        $allocation = $this->pay(1);
        DB::table('sys_gl_transactions')->delete();

        $this->assertRefused($allocation, 'journal');
    }

    public function test_the_preview_says_what_will_change_and_writes_nothing(): void
    {
        $allocation = $this->pay(1);
        $this->pay(2);

        $preview = $this->recalls->preview($allocation);

        $this->assertSame([], $preview['blockers']);
        $this->assertEquals(0, $preview['invoice']['balance_now']);
        $this->assertEquals(10000, $preview['invoice']['balance_after']);
        $this->assertSame(['Paid', 'Unpaid'], [$preview['invoice']['status_now'], $preview['invoice']['status_after']]);
        $this->assertEquals([0, 10000], [$preview['payment']['unallocated_now'], $preview['payment']['unallocated_after']]);
        $this->assertSame(['Credit', 'Credit', 'Debit'], array_column($preview['journal'], 'type'));
        $this->assertSame('Sent', $preview['receipt_status']);
        $this->assertSame(['INV-2'], $preview['other_invoices']->pluck('reference_number')->all());
        $this->assertSame(2, DB::table('sys_gl_transactions')->count());
        $this->assertSame(0, DB::table('cb_payment_recalls')->count());
    }

    public function test_the_automatic_run_does_not_put_the_money_back_on_the_recalled_invoice(): void
    {
        $this->recalls->recall($this->pay(1), 'Wrong invoice', self::ACTOR);
        DB::table('sys_pm_tenants_payments')->where('id', self::PAYMENT)->update(['invoice_id' => 1]);

        $automatic = new class extends PaymentAllocationService {
            protected function getUnsettledInvoices(int $leaseId, int $debtorTypeId = 2): Collection {
                return DB::table('sys_pm_debtors_invoices')->where('lease_id', $leaseId)->where('current_balance', '>', 0)->orderBy('id')->get();
            }
        };
        Schema::create('sys_pm_movement_requests', function (Blueprint $table) {
            $table->integer('new_lease_id');
            $table->string('reference_number')->nullable();
        });

        $automatic->allocatePaymentById(self::PAYMENT);

        $this->assertEquals(10000, DB::table('sys_pm_debtors_invoices')->find(1)->current_balance);
        $this->assertEquals(0, DB::table('sys_pm_debtors_invoices')->find(2)->current_balance);
    }

    public function test_the_freed_money_is_offered_only_the_same_tenant_and_landlords_open_invoices(): void
    {
        $this->invoice(3, 700, ['tenant_id' => 6]);
        $this->invoice(4, 700, ['client_id' => 8]);
        $this->invoice(5, 700, ['current_status_id' => 3]);
        $this->recalls->recall($this->pay(1), 'Wrong invoice', self::ACTOR);
        $unapplied = app(UnappliedPaymentService::class);

        $this->assertEquals([12000], $unapplied->payments()->pluck('unallocated')->all());
        $this->assertSame([1, 2], $unapplied->invoices(self::PAYMENT)->pluck('id')->all());

        $this->assertEquals(5000, $unapplied->apply(self::PAYMENT, 2));
        $this->assertEquals(7000, $unapplied->payments()->first()->unallocated);

        foreach ([3, 4, 5] as $invoice) {
            try {
                $unapplied->apply(self::PAYMENT, $invoice);
                $this->fail('Invoice ' . $invoice . ' must not take the payment');
            } catch (PaymentReversalException $e) {
                $this->assertStringContainsString('cannot take this payment', $e->getMessage());
            }
        }
    }

    public function test_an_invoice_whose_balance_disagrees_with_its_payments_is_shown_but_not_allocated_to(): void
    {
        // A migrated invoice: still shows the full amount owing although more than that has been allocated to it
        $this->invoice(3, 7000);
        DB::table('sys_pm_tenants_payments_invoices')->insert(['payment_id' => 999, 'invoice_id' => 3, 'amount_allocated' => 12800]);
        $unapplied = app(UnappliedPaymentService::class);

        $this->assertSame([true, true, false], $unapplied->invoices(self::PAYMENT)->pluck('agrees')->all());

        $this->expectException(PaymentReversalException::class);
        $this->expectExceptionMessage('do not agree');
        $unapplied->apply(self::PAYMENT, 3);
    }

    public function test_a_fully_allocated_payment_is_not_offered(): void
    {
        $this->pay(1);
        $this->pay(2);
        DB::table('sys_pm_tenants_payments')->where('id', self::PAYMENT)->update(['current_status_id' => 13]);

        $unapplied = app(UnappliedPaymentService::class);

        $this->assertCount(0, $unapplied->payments());
        $this->expectException(PaymentReversalException::class);
        $unapplied->invoices(self::PAYMENT);
    }

    public function test_the_directors_role_is_given_the_recall_permission_once(): void
    {
        Schema::table('cb_sub_modules', function (Blueprint $table) {
            $table->string('sub_module_url')->nullable();
        });
        Schema::create('cb_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('cb_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name');
            $table->integer('module_id');
            $table->timestamps();
        });
        Schema::create('cb_permission_role', function (Blueprint $table) {
            $table->integer('permission_id');
            $table->integer('role_id');
            $table->timestamps();
        });
        DB::table('cb_sub_modules')->insert(['module_id' => 12, 'sub_module_url' => '/tenant/payments']);
        DB::table('cb_roles')->insert(['id' => 4, 'name' => 'directors']);
        $migration = include database_path('migrations/2026_12_28_120000_create_payment_recalls.php');

        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('cb_permissions')->where('name', PaymentRecallService::PERMISSION)->count());
        $this->assertSame([4], DB::table('cb_permission_role')->pluck('role_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_review_page_renders_with_blockers_and_after_a_recall(): void
    {
        $allocation = $this->pay(1);
        $render = fn () => app(PaymentRecallController::class)->show(self::PAYMENT)->render();

        $page = $render();
        $this->assertStringContainsString('Confirm recall', $page);
        $this->assertStringContainsString('A receipt was already emailed', $page);
        $this->assertStringNotContainsString('cannot be recalled', $page);

        $this->returnLine(1, 'RENT CURRENT', 10000);
        $page = $render();
        $this->assertStringContainsString('already on a landlord return', $page);
        $this->assertStringNotContainsString('cannot be recalled', $page);

        $this->returnLine(1, 'RENT ARREARS', 10000);
        $this->assertStringContainsString('cannot be recalled', $render());

        DB::table('cb_returns_clients')->delete();
        $this->recalls->recall($allocation, 'Wrong invoice', self::ACTOR);
        // Off every invoice: the record of the recall, and the way to Payment Allocations with this payment chosen
        $page = $render();
        $this->assertStringContainsString('RCL-000001', $page);
        $this->assertStringContainsString('KES 12,000.00 is not on any invoice', $page);
        $this->assertStringContainsString(route('payment.allocations.page', ['payment' => self::PAYMENT]), $page);
        $this->assertStringNotContainsString('Confirm move', $page);
        $this->assertStringNotContainsString('Confirm recall', $page);
    }

    public function test_one_recall_takes_the_payment_off_every_invoice_it_paid(): void
    {
        $this->pay(1);
        $this->pay(2);
        $before = DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', self::PAYMENT)->count();

        $preview = $this->recalls->previewPayment(self::PAYMENT);
        $this->assertSame(2, $before);
        $this->assertCount(2, $preview['invoices']);
        $this->assertSame([], $preview['blockers']);
        $this->assertEquals($preview['payment']['amount'], $preview['payment']['unallocated_after']);

        $records = $this->recalls->recallPayment(self::PAYMENT, 'Wrong unit', self::ACTOR);

        $this->assertCount(2, $records);
        $this->assertSame(0, DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', self::PAYMENT)->count());
        foreach ([1, 2] as $invoice) {
            $row = DB::table('sys_pm_debtors_invoices')->where('id', $invoice)->first();
            $this->assertEquals($row->total_amount, $row->current_balance);
        }
        $this->assertSame(11, (int) DB::table('sys_pm_tenants_payments')->where('id', self::PAYMENT)->value('current_status_id'));
        $this->assertCount(2, $this->recalls->history(self::PAYMENT));
        $this->assertNull($this->recalls->previewPayment(self::PAYMENT));
    }

    public function test_nothing_is_recalled_when_one_of_the_invoices_cannot_be(): void
    {
        $this->pay(1);
        $this->pay(2);
        // The second invoice's money has been passed on as arrears, so it cannot come back
        $this->returnLine(2, 'RENT ARREARS', (float) DB::table('sys_pm_debtors_invoices')->where('id', 2)->value('total_amount'));
        $balances = DB::table('sys_pm_debtors_invoices')->orderBy('id')->pluck('current_balance', 'id')->all();

        $refusals = $this->recalls->refusals(self::PAYMENT);
        $this->assertCount(1, $refusals);
        $this->assertStringContainsString('INV-2: ', $refusals[0]);

        try {
            $this->recalls->recallPayment(self::PAYMENT, 'Wrong unit', self::ACTOR);
            $this->fail('The recall went through.');
        } catch (PaymentReversalException $e) {
            $this->assertStringContainsString('landlord return', $e->getMessage());
        }

        $this->assertSame($balances, DB::table('sys_pm_debtors_invoices')->orderBy('id')->pluck('current_balance', 'id')->all());
        $this->assertSame(2, DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', self::PAYMENT)->count());
        $this->assertSame(0, DB::table('cb_payment_recalls')->count());
    }

    public function test_the_recall_column_and_hand_allocation_show_only_with_permission(): void
    {
        foreach ([true, false] as $allowed) {
            $this->app->instance('laratrust', Mockery::mock()->shouldReceive('hasPermission')->andReturn($allowed)->getMock());

            $payments = view('property.payments.tenant-payments', ['properties' => collect()])->render();
            $allocations = view('property.payments.payment-allocations')->render();

            $this->assertSame($allowed, str_contains($payments, "data: 'recall_url'"));
            $this->assertStringContainsString("data: 'invoice_ref'", $payments);
            $this->assertSame($allowed, str_contains($allocations, 'id="unapplied-table"'));
            $this->assertSame($allowed, str_contains($allocations, 'ajax/payment/allocations/payments'));
            $this->assertSame($allowed, str_contains($allocations, 'id="move-form"'));
        }
    }

    public function test_without_the_permission_no_recall_page_or_action_is_reachable(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturn(false);
        $user->id = self::ACTOR;
        $this->withoutMiddleware([OneLogin::class, AccessChecker::class]);
        $this->actingAs($user);
        $this->pay(1);

        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertRedirect('/dashboard');
        $this->post(route('tenant.payments.recall.store', self::PAYMENT), ['reason' => 'No'])->assertRedirect('/dashboard');
        $this->getJson(route('ajax.payment.allocations.payments'))->assertForbidden();
        $this->getJson(route('ajax.payment.allocations.invoices', self::PAYMENT))->assertForbidden();
        $this->postJson(route('ajax.payment.allocations.apply', self::PAYMENT), ['invoice_id' => 2])->assertForbidden();

        $this->post(route('tenant.payments.move.store', self::PAYMENT), ['unit_id' => 30, 'lease_id' => 20, 'reason' => 'No'])->assertRedirect('/dashboard');
        foreach (['clients', 'properties', 'leases'] as $lookup) {
            $this->getJson(route('ajax.tenant.payments.move.' . $lookup))->assertForbidden();
        }

        $this->assertSame(0, DB::table('cb_payment_moves')->count());
        $this->assertSame(0, DB::table('cb_payment_recalls')->count());
        $this->assertSame(1, DB::table('sys_pm_tenants_payments_invoices')->count());
    }

    public function test_the_screens_recall_and_allocate_end_to_end(): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->id = self::ACTOR;
        $this->app->instance('laratrust', Mockery::mock()->shouldReceive('hasPermission')->andReturn(true)->getMock());
        $this->withoutMiddleware([OneLogin::class, AccessChecker::class]);
        $this->actingAs($user);
        $this->pay(1);

        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertOk()->assertSee('Confirm recall');
        $this->post(route('tenant.payments.recall.store', self::PAYMENT), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('tenant.payments.recall.store', self::PAYMENT), ['reason' => 'Wrong invoice'])
            ->assertRedirect(route('tenant.payments.recall', self::PAYMENT))->assertSessionHas('success');
        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertOk()->assertSee('Allocate or move this payment');

        $this->getJson(route('ajax.payment.allocations.payments'))->assertOk()->assertJsonPath('payments.0.id', self::PAYMENT);
        $this->getJson(route('ajax.payment.allocations.invoices', self::PAYMENT))->assertOk()->assertJsonCount(2, 'invoices')->assertJsonPath('move.refusals', []);
        $this->postJson(route('ajax.payment.allocations.apply', self::PAYMENT), ['invoice_id' => 2])->assertOk()->assertJsonPath('message', 'KES 5,000.00 allocated to the invoice.');
        $this->assertEquals(0, DB::table('sys_pm_debtors_invoices')->find(2)->current_balance);

        // Part on an invoice and part free: the payment page offers both the recall and the rest, and no move
        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertOk()->assertSee('Confirm recall')->assertSee('KES 7,000.00 is not on any invoice')->assertSee('Allocate the rest');
        $this->getJson(route('ajax.payment.allocations.invoices', self::PAYMENT))->assertJsonPath('move.refusals', ['This payment is on invoices. Recall it first, from Tenant Payments.']);
    }

    /** Those who may match payments but not recall them allocate by hand and are offered no move. */
    public function test_the_move_is_offered_only_to_those_who_may_recall(): void {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => $permission === 'create_invoices');
        $user->id = self::ACTOR;
        $this->app->instance('laratrust', Mockery::mock()->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => $permission !== 'recall_tenant_payments')->getMock());
        $this->withoutMiddleware([OneLogin::class, AccessChecker::class]);
        $this->actingAs($user);

        $this->getJson(route('ajax.payment.allocations.invoices', self::PAYMENT))->assertOk()->assertJsonPath('move', null);
        $page = view('property.payments.payment-allocations')->render();
        $this->assertStringContainsString('id="unapplied-table"', $page);
        $this->assertStringNotContainsString('id="move-form"', $page);
        $this->assertStringNotContainsString('window.moveCard = {', $page);
    }

    /** The money leaves the old tenant and pays the new one, with the ledger, GL and bank line following. */
    public function test_a_recalled_payment_moves_to_another_unit_and_is_spread_over_its_unpaid_invoices(): void {
        $this->recalls->recall($this->pay(1), 'Wrong unit', self::ACTOR);

        $move = $this->mover()->move(self::PAYMENT, 30, 20, 'Posted to the wrong unit', self::ACTOR);

        $payment = DB::table('sys_pm_tenants_payments')->find(self::PAYMENT);
        $this->assertEquals([50, 30, 20, 70, 12], [$payment->tenant_id, $payment->unit_id, $payment->lease_id, $payment->client_id, $payment->current_status_id]);
        $this->assertEquals([11 => 3000, 12 => 4000], DB::table('sys_pm_tenants_payments_invoices')->pluck('amount_allocated', 'invoice_id')->all());
        $this->assertEquals(10000, DB::table('sys_pm_debtors_invoices')->find(1)->current_balance);
        $this->assertEquals(0, DB::table('sys_pm_debtors_invoices')->whereIn('id', [11, 12])->sum('current_balance'));

        // The old tenant nets to nothing and the new one holds what went on their invoices
        $ledger = fn (int $tenant) => (float) DB::table('sys_pm_tenants_accounts_trans')->where('tenant_id', $tenant)->selectRaw('SUM(credit_amount) - SUM(debit_amount) as net')->value('net');
        $this->assertEquals([0, 7000], [$ledger(5), $ledger(50)]);
        $this->assertSame(4, DB::table('sys_gl_transactions')->count());
        $this->assertEquals(0, DB::table('sys_gl_transactions_91_repeat')->sum('amount'));

        $line = DB::table('cb_equity_statement_lines')->find(1);
        $this->assertEquals([50, 30, 'TEST-B2', 'Paid', 'Sent'], [$line->tenant_id, $line->unit_id, $line->unit_code, $line->match_status, $line->receipt_status]);
        $this->assertStringContainsString('PMV-000001', $line->match_note);

        $this->assertSame(['PMV-000001', 'TEST-A1', 'TEST-B2', 'Right Tenant', 'Recaller', 'INV-11, INV-12'], [$move->reference, $move->from_unit, $move->to_unit, $move->to_tenant, $move->moved_by_name, $move->invoices]);
        $this->assertEquals([12000, 7000], [$move->amount, $move->allocated]);
    }

    /** It has to be recalled first. */
    public function test_a_payment_still_on_an_invoice_is_not_moved(): void {
        $this->pay(1);
        $mover = $this->mover();

        $this->assertMoveRefused($mover, 30, 20, 'Recall it first');
    }

    /** The unit and tenant must match each other and differ from where the payment is. */
    public function test_the_tenant_must_be_on_the_chosen_unit_and_not_the_one_already_paid(): void {
        $mover = $this->mover();

        $this->assertMoveRefused($mover, 3, 20, 'not on the unit');
        $this->assertMoveRefused($mover, 3, 4, 'already with that unit');
    }

    /** Each of these keeps a payment where it is. */
    public function test_old_system_money_recoveries_open_claims_and_ledger_leftovers_are_not_moved(): void {
        $mover = $this->mover();
        $this->assertSame([], $mover->refusals(self::PAYMENT));

        DB::table('sys_pm_tenants_payments')->update(['recovery_type_id' => '37']);
        $this->assertStringContainsString('recovery', $mover->refusals(self::PAYMENT)[0]);
        DB::table('sys_pm_tenants_payments')->update(['recovery_type_id' => null]);

        DB::table('unit_changes')->insert(['id' => 1, 'payment_id' => self::PAYMENT, 'state' => 'pending']);
        $this->assertStringContainsString('wrong code claim', $mover->refusals(self::PAYMENT)[0]);
        DB::table('unit_changes')->delete();

        DB::table('sys_pm_tenants_accounts_trans')->insert(['payment_id' => self::PAYMENT, 'tenant_id' => 5, 'current_status_id' => 1, 'credit_amount' => 500, 'debit_amount' => 0]);
        $this->assertStringContainsString('tenant ledger', $mover->refusals(self::PAYMENT)[0]);

        DB::table('sys_pm_tenants_payments')->update(['current_status_id' => 1]);
        $this->assertStringContainsString('old system', $mover->refusals(self::PAYMENT)[0]);
    }

    /** A move is saved whole or not at all. */
    public function test_a_move_whose_allocation_fails_changes_nothing(): void {
        $failing = Mockery::mock(PaymentAllocationService::class);
        $failing->shouldReceive('allocatePaymentById')->andThrow(new \RuntimeException('GL journal failed'));
        $mover = $this->mover($failing);
        $before = [$this->books(), DB::table('cb_equity_statement_lines')->get()->toArray()];

        try {
            $mover->move(self::PAYMENT, 30, 20, 'Wrong unit', self::ACTOR);
            $this->fail('The move went through.');
        } catch (\RuntimeException $e) {
            $this->assertSame('GL journal failed', $e->getMessage());
        }

        $this->assertEquals($before, [$this->books(), DB::table('cb_equity_statement_lines')->get()->toArray()]);
        $this->assertSame(0, DB::table('cb_payment_moves')->count());
    }

    /** A recalled payment is moved from the Payment Allocations page, and the payment page keeps the record. */
    public function test_the_screens_move_a_recalled_payment_end_to_end(): void {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->id = self::ACTOR;
        $this->app->instance('laratrust', Mockery::mock()->shouldReceive('hasPermission')->andReturn(true)->getMock());
        $this->withoutMiddleware([OneLogin::class, AccessChecker::class]);
        $this->actingAs($user);
        $this->mover();
        $this->recalls->recall($this->pay(1), 'Wrong unit', self::ACTOR);
        $choice = ['unit_id' => 30, 'lease_id' => 20, 'reason' => 'Posted to the wrong unit'];

        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertOk()->assertSee('Allocate or move this payment')->assertDontSee('Confirm move')->assertSee('A receipt was already emailed');
        $this->get(route('payment.allocations.page', ['payment' => self::PAYMENT]))->assertOk()->assertSee('Confirm move');
        $this->post(route('tenant.payments.move.store', self::PAYMENT), ['reason' => 'No unit'])->assertSessionHasErrors(['unit_id', 'lease_id']);
        $this->post(route('tenant.payments.move.store', self::PAYMENT), $choice)
            ->assertRedirect(route('payment.allocations.page', ['payment' => self::PAYMENT]))
            ->assertSessionHas('success', 'Payment moved to TEST-B2. Reference PMV-000001. KES 7,000.00 put on invoices, KES 5,000.00 free.');
        $this->get(route('tenant.payments.recall', self::PAYMENT))->assertOk()->assertSee('PMV-000001')->assertSee('RCL-000001')->assertSee('Confirm recall');
        $this->post(route('tenant.payments.move.store', self::PAYMENT), $choice)
            ->assertRedirect(route('payment.allocations.page', ['payment' => self::PAYMENT]))
            ->assertSessionHas('error', 'This payment is on invoices. Recall it first, from Tenant Payments.');
    }

    /** A move is refused with this reason and leaves everything as it was. */
    private function assertMoveRefused(PaymentMoveService $mover, int $unitId, int $leaseId, string $reason): void {
        $before = $this->books();

        try {
            $mover->move(self::PAYMENT, $unitId, $leaseId, 'Should not happen', self::ACTOR);
            $this->fail('The move was allowed');
        } catch (PaymentReversalException $e) {
            $this->assertStringContainsStringIgnoringCase($reason, $e->getMessage());
        }

        $this->assertEquals($before, $this->books());
        $this->assertSame(0, DB::table('cb_payment_moves')->count());
    }

    /**
     * A second unit with its own tenant, landlord and unpaid invoices, and the move that pays them through the real
     * allocation. Only the Postgres invoice list and the lease lookup are replaced.
     */
    private function mover(?PaymentAllocationService $allocation = null): PaymentMoveService {
        Schema::create('sys_pm_movement_requests', function (Blueprint $table) {
            $table->integer('new_lease_id');
            $table->string('reference_number')->nullable();
        });
        DB::table('sys_pm_units')->insert(['id' => 30, 'unit_code' => 'TEST-B2']);
        DB::table('sys_pm_clients')->insert(['id' => 50, 'names' => 'Right Tenant']);
        DB::table('sys_pm_lease_agreements')->insert([['id' => 4, 'unit_id' => 3], ['id' => 20, 'unit_id' => 30]]);
        $right = ['tenant_id' => 50, 'client_id' => 70, 'property_id' => 22, 'unit_id' => 30, 'lease_id' => 20];
        $this->invoice(11, 3000, $right);
        $this->invoice(12, 4000, $right);

        $allocation ??= new class extends PaymentAllocationService {
            /** The invoice list without the Postgres ordering. */
            protected function getUnsettledInvoices(int $leaseId, int $debtorTypeId = 2): Collection {
                return DB::table('sys_pm_debtors_invoices')->where('lease_id', $leaseId)->where('current_balance', '>', 0)->orderBy('id')->get();
            }
        };
        $payments = Mockery::mock(BankStatementPaymentService::class, [$allocation])->makePartial();
        $payments->shouldReceive('context')->with(20)->andReturn($right + ['sla_id' => 1]);
        $this->app->instance(PaymentAllocationService::class, $allocation);
        $this->app->instance(BankStatementPaymentService::class, $payments);

        return app(PaymentMoveService::class);
    }

    /** The recall is refused with this reason and leaves the invoice, payment, ledger and GL as they were. */
    private function assertRefused(int $allocation, string $reason): void
    {
        $before = $this->books();

        try {
            $this->recalls->recall($allocation, 'Should not happen', self::ACTOR);
            $this->fail('The recall was allowed');
        } catch (PaymentReversalException $e) {
            $this->assertStringContainsStringIgnoringCase($reason, $e->getMessage());
        }

        $this->assertEquals($before, $this->books());
    }

    private function books(): array
    {
        return array_map(fn (string $table) => DB::table($table)->get()->toArray(), [
            'sys_pm_debtors_invoices', 'sys_pm_tenants_payments', 'sys_pm_tenants_payments_invoices', 'sys_pm_tenants_accounts_trans',
            'sys_gl_transactions', 'sys_gl_transactions_91_repeat', 'cb_payment_recalls',
        ]);
    }

    /** A credit line a landlord return carries for an invoice: what it is and what it passes on. */
    private function returnLine(int $invoiceId, string $entryType, float $net): void
    {
        DB::table('cb_returns_clients')->insert(['invoice_id' => $invoiceId, 'dr_cr' => 'CR', 'entry_type' => $entryType, 'net_amount' => $net]);
    }

    public function test_a_water_bill_follows_its_own_payment_rule_not_the_item_flag(): void {
        DB::table('sys_set_invoiceable_items')->insert(['id' => 7, 'item_name' => 'Water Bill', 'advance_payable' => 'Yes']);
        DB::table('sys_pm_debtors_invoices')->where('id', 2)->update(['item_type_id' => 7, 'created_by' => self::ACTOR, 'water_payment_rule' => 'fully_collected']);
        $allocationId = $this->pay(2);
        $this->returnLine(2, 'Water Bill', (float) DB::table('sys_pm_debtors_invoices')->where('id', 2)->value('total_amount'));

        $this->assertFalse($this->recalls->canRecall($allocationId));

        DB::table('sys_set_invoiceable_items')->where('id', 7)->update(['advance_payable' => 'No']);
        DB::table('sys_pm_debtors_invoices')->where('id', 2)->update(['water_payment_rule' => 'advance']);

        $this->assertTrue($this->recalls->canRecall($allocationId));
    }

    /** Pay an invoice from the test payment the way production does, and give back the allocation id. */
    private function pay(int $invoiceId): int
    {
        $this->assertTrue($this->allocation->manualAllocate(self::PAYMENT, $invoiceId)['success']);

        return (int) DB::table('sys_pm_tenants_payments_invoices')->max('id');
    }

    private function invoice(int $id, float $total, array $values = []): void
    {
        DB::table('sys_pm_debtors_invoices')->insert($values + [
            'id' => $id, 'tenant_id' => 5, 'client_id' => 7, 'property_id' => 2, 'unit_id' => 3, 'lease_id' => 4, 'debtor_type_id' => 2,
            'total_amount' => $total, 'current_balance' => $total, 'current_status_id' => 1, 'processed' => 'No', 'reference_number' => 'INV-' . $id,
            'narration' => 'RENT FOR September 2026', 'return_type_id' => 'RENT', 'date_time' => '2026-09-01 00:00:00', 'date_due' => '2026-09-05',
        ]);
    }

    private function payment(int $id, float $amount): void
    {
        DB::table('sys_pm_tenants_payments')->insert([
            'id' => $id, 'tenant_id' => 5, 'client_id' => 7, 'property_id' => 2, 'unit_id' => 3, 'lease_id' => 4, 'sla_id' => 1,
            'amount' => $amount, 'current_status_id' => 11, 'reference' => 'BANK-REF-1', 'receipt_number' => 'RCT-2026-00001',
            'payment_date' => '2026-09-10 00:00:00', 'extract_id' => 9, 'created_by' => self::ACTOR,
        ]);
    }

    private function createTables(): void
    {
        $context = ['zone_id', 'property_id', 'unit_id', 'lease_id', 'client_id', 'tenant_id', 'sla_id', 'field_officer_id', 'zone_supervisor_id', 'zone_manager_id'];
        $columns = function (string $name, array $integers = [], array $strings = [], array $decimals = [], array $dates = []) {
            Schema::create($name, function (Blueprint $table) use ($integers, $strings, $decimals, $dates) {
                $table->increments('id');
                foreach ($integers as $column) {
                    $table->integer($column)->nullable();
                }
                foreach ($strings as $column) {
                    $table->string($column)->nullable();
                }
                foreach ($decimals as $column) {
                    $table->decimal($column, 19, 4)->nullable();
                }
                foreach ($dates as $column) {
                    $table->dateTime($column)->nullable();
                }
            });
        };

        $columns('sys_pm_tenants_payments', [...$context, 'created_by', 'current_status_id', 'invoice_id', 'extract_id'], ['reference', 'receipt_number', 'recovery_type_id'], ['amount'], ['payment_date']);
        $columns('sys_pm_tenants_payments_invoices', [...$context, 'invoice_id', 'payment_id'], [], ['prev_unallocated_balance', 'invoice_amount', 'amount_allocated', 'new_unallocated_balance', 'new_invoice_balance'], ['date_time', 'trans_date_time']);
        $columns('sys_pm_debtors_invoices', ['tenant_id', 'client_id', 'property_id', 'unit_id', 'lease_id', 'debtor_type_id', 'current_status_id', 'item_type_id', 'created_by'], ['processed', 'reference_number', 'narration', 'return_type_id', 'water_payment_rule'], ['total_amount', 'current_balance', 'paid_to_client', 'commisionable_amount'], ['date_time', 'date_due', 'returns_period']);
        $columns('sys_pm_tenants_accounts_trans', [...$context, 'entry_by', 'invoice_id', 'payment_id', 'current_status_id'], ['narration', 'pay_for', 'dr_cr', 'receipt_number', 'entry_ref', 'invoice_number'], ['debit_amount', 'credit_amount'], ['date_time']);
        $columns('sys_gl_transactions', ['currency_id', 'accounting_period_id', 'current_status_id', 'trans_type_id', 'entered_by'], ['reference', 'trans_details'], [], ['date_time', 'journal_date']);
        $columns('sys_gl_transactions_91_repeat', ['parent_id', 'account_id'], ['entry_type', 'narration'], ['amount']);
        $columns('sys_gl_accounts_setup', ['clients_bank_account_id', 'business_bank_account_id', 'earned_commission_acc_id', 'active_fiscal_year_id']);
        $columns('sys_pm_service_agreements', [], [], ['commission_percentage']);
        $columns('sys_pm_clients_returns', ['invoice_id', 'current_status_id'], [], [], ['date_paid_out']);
        $columns('cb_returns_clients', ['invoice_id'], ['dr_cr', 'entry_type'], ['net_amount']);
        $columns('sys_set_invoiceable_items', [], ['item_name', 'advance_payable']);
        $columns('sys_pm_clients', [], ['names']);
        $columns('sys_pm_units', [], ['unit_code']);
        $columns('sys_pm_properties', [], ['property_name']);
        $columns('josya_users', [], ['name']);
        $columns('sys_pm_recoveries', ['type_id', 'offset_invoice_id', 'current_status_id'], [], ['amount']);
        $columns('sys_set_transactions_types', [], ['item_code']);
        $columns('cb_tenant_exits', ['tenant_id', 'unit_id', 'current_status_id'], [], [], ['finalised_at']);
        $columns('cb_tenant_exit_settlements', ['exit_id', 'current_status_id']);
        $columns('unit_changes', ['payment_id'], ['state']);
        $columns('cb_bank_statement_uploads', [], ['bank']);
        $columns('cb_equity_statement_lines', ['upload_id', 'payment_id', 'unit_id', 'lease_id', 'tenant_id', 'property_id'], ['unit_code', 'match_status', 'match_note', 'receipt_status'], [], ['updated_at']);
        $columns('sys_pm_lease_agreements', ['unit_id']);
    }
}
