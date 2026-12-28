<?php

namespace Tests\Feature;

use App\Http\Controllers\InvoicingController;
use App\Models\{AuditLogs, Client, DebtorInvoice, GlAccountSetup, InvoiceableItem, LeaseAgreement, Property, ServiceAgreement, TenantAccountTransaction, TenantPayment, Unit, User};
use App\Services\PaymentAllocationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Event, Schema};
use Tests\TestCase;

class HistoricalRentInvoiceTest extends TestCase
{
    private User $actor;
    private const CONTEXT = ['property_id' => 1, 'unit_id' => 1, 'lease_id' => 1, 'tenant_id' => 1, 'client_id' => 2, 'sla_id' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'recall_test', 'database.connections.recall_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'accounting.post_invoice_journals' => false]);
        DB::purge('recall_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Event::fake();
        $this->travelTo(now()->setDate(2026, 11, 20)->startOfDay());
        foreach ([new Client, new DebtorInvoice, new GlAccountSetup, new InvoiceableItem, new LeaseAgreement,
            new Property, new ServiceAgreement, new TenantAccountTransaction, new TenantPayment, new Unit, new AuditLogs] as $model) {
            Schema::create($model->getTable(), function (Blueprint $table) use ($model) {
                $table->id();
                if ($model instanceof Property) $table->boolean('active')->default(true);
                if ($model instanceof AuditLogs) $table->timestamps();
                foreach (array_diff($model->getFillable(), ['id']) as $field) $table->text($field)->nullable();
            });
        }
        foreach ([
            'josya_users' => 'name block', 'cb_roles' => 'name is_global', 'cb_role_user' => 'role_id user_id',
            'cb_sub_modules' => 'sub_module_url', 'cb_sub_module_permissions' => 'role_id sub_module_id',
            'sys_pm_tenants_payments_invoices' => 'date_time payment_id invoice_id amount_allocated prev_unallocated_balance new_unallocated_balance invoice_amount new_invoice_balance trans_date_time client_id tenant_id lease_id property_id unit_id sla_id zone_id field_officer_id zone_supervisor_id zone_manager_id',
            'sys_pm_recoveries' => 'offset_invoice_id type_id current_status_id amount', 'sys_set_transactions_types' => 'item_code',
            'cb_returns_clients' => 'invoice_id', 'sys_pm_clients_returns' => 'invoice_id',
            'sys_pm_landlord_accounts_transaction' => 'invoice_id transaction_type_id',
            'sys_gl_transactions' => 'date_time journal_date reference currency_id accounting_period_id trans_details current_status_id trans_type_id entered_by',
            'sys_gl_transactions_91_repeat' => 'parent_id account_id entry_type narration amount',
        ] as $name => $fields) {
            Schema::create($name, function (Blueprint $t) use ($fields) { $t->id(); foreach (explode(' ', $fields) as $field) $t->text($field)->nullable(); });
        }
        DB::table('josya_users')->insert(['id' => 7, 'name' => 'Accountant', 'block' => 0]);
        DB::table('cb_roles')->insert(['id' => 7, 'name' => 'accountant', 'is_global' => 1]);
        DB::table('cb_role_user')->insert(['role_id' => 7, 'user_id' => 7]);
        foreach ([1 => '/tenant/payments', 2 => '/tenants/invoiceitems'] as $id => $path) {
            DB::table('cb_sub_modules')->insert(['id' => $id, 'sub_module_url' => $path]);
            DB::table('cb_sub_module_permissions')->insert(['role_id' => 7, 'sub_module_id' => $id]);
        }
        DB::table('sys_pm_properties')->insert(['id' => 1, 'client_id' => 2, 'property_name' => 'Test Rentals', 'acquisition_date' => '2026-11-01']);
        DB::table('sys_pm_units')->insert(['id' => 1, 'property_id' => 1, 'unit_code' => 'A01', 'rent_amount' => 10000, 'vat_able' => 'No']);
        DB::table('sys_pm_clients')->insert(['id' => 1, 'type_id' => 2, 'names' => 'Tenant']);
        DB::table('sys_pm_lease_agreements')->insert(['id' => 1, 'lease_status' => 'Active', 'current_status_id' => 5, 'date_start' => '2026-11-01'] + array_diff_key(self::CONTEXT, ['lease_id' => true]));
        DB::table('sys_pm_service_agreements')->insert(['id' => 1, 'property_id' => 1, 'client_d' => 2, 'commission_percentage' => 6, 'date_start' => '2026-11-01']);
        DB::table('sys_set_invoiceable_items')->insert(['id' => 24, 'item_name' => 'RENT', 'billing_code' => '0024', 'applies_to' => 'TENANT', 'current_status_id' => 1]);
        DB::table('sys_gl_accounts_setup')->insert(['id' => 1, 'active_fiscal_year_id' => 1, 'clients_bank_account_id' => 101, 'earned_commission_acc_id' => 102, 'business_bank_account_id' => 103]);
        $this->actor = User::findOrFail(7);
        $this->actingAs($this->actor);
    }

    private function invoice(string $period = '2026-10-01', float $amount = 10000, array $overrides = []): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/', 'POST', $overrides + ['date_due' => $period, 'returns_period' => $period,
            'total_amount' => $amount, 'is_arrear' => 'Yes', 'arrear_reason' => 'Outstanding rent confirmed after onboarding', 'item_type_id' => 24] + self::CONTEXT);
        $request->setUserResolver(fn () => $this->actor);
        return app(InvoicingController::class)->storeInvoiceItem($request);
    }

    private function createInvoice(string $period, float $amount = 10000): int
    {
        $response = $this->invoice($period, $amount, $period === '2026-11-01' ? ['is_arrear' => 'No'] : []);
        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        return $response->getData(true)['invoice']['id'];
    }

    private function paidNovember(float $receiptAmount = 10000): array
    {
        $november = $this->createInvoice('2026-11-01');
        DB::table('sys_pm_tenants_payments')->insert(['id' => 9, 'reference' => 'RECEIPT-9', 'payment_date' => '2026-11-10',
            'amount' => $receiptAmount, 'current_status_id' => 11, 'created_by' => 7, 'invoice_id' => $november] + self::CONTEXT);
        $result = app(PaymentAllocationService::class)->manualAllocate(9, $november);
        $this->assertTrue($result['success']);
        $allocation = DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', 9)->first();
        return [$november, (int) $allocation->id];
    }

    public function test_arrears_can_be_raised_after_onboarding_without_reallocating_the_existing_receipt(): void
    {
        [$nov, $allocation] = $this->paidNovember();
        $oct = $this->createInvoice('2026-10-01');
        $invoice = DebtorInvoice::findOrFail($oct);
        $this->assertSame('Yes', $invoice->is_arrear_id);
        $this->assertSame('RENT FOR October 2026', $invoice->narration);
        $this->assertSame('2026-10-01', substr($invoice->returns_period, 0, 10));
        $this->assertSame('2026-11-20', $invoice->created_at->toDateString());
        $this->assertEquals(600, $invoice->comm_ammount);
        $this->assertEquals(10000, $invoice->current_balance);
        $this->assertEquals(0, DebtorInvoice::findOrFail($nov)->current_balance);
        $this->assertEquals($nov, DB::table('sys_pm_tenants_payments_invoices')->where('id', $allocation)->value('invoice_id'));
        $audit = AuditLogs::where('operation', 'historical_invoice')->firstOrFail();
        $this->assertSame('Outstanding rent confirmed after onboarding', $audit->new_data['reason']);
        $this->assertSame(422, $this->invoice()->getStatusCode());
    }

    public function test_historical_invoice_requires_reason_and_correct_tenancy_and_respects_exit_cutoff(): void
    {
        $this->assertSame(422, $this->invoice(overrides: ['arrear_reason' => ''])->getStatusCode());
        $this->assertSame(422, $this->invoice(overrides: ['is_arrear' => 'No'])->getStatusCode());
        $this->assertSame(422, $this->invoice(overrides: ['tenant_id' => 99])->getStatusCode());
        $this->assertSame(422, $this->invoice('2026-12-01')->getStatusCode());
        $response = $this->invoice('2026-11-01');
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('earlier billing month', $response->getData(true)['message']);
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        DB::table('sys_pm_lease_agreements')->where('id', 1)->update(['lease_status' => 'Terminated', 'date_end' => '2026-11-08']);
        $this->assertSame(422, $this->invoice('2026-11-01')->getStatusCode());
        $this->assertSame(200, $this->invoice()->getStatusCode());
    }
}
