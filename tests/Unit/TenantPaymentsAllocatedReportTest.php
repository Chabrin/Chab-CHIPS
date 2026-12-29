<?php

namespace Tests\Unit;

use App\Exports\TenantPaymentsAllocatedExport;
use App\Http\Controllers\TenantPaymentsController;
use App\Models\User;
use App\Services\PaymentMoveService;
use App\Services\PaymentRecallService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Mockery;
use Tests\TestCase;

class TenantPaymentsAllocatedReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $prefix = DB::getTablePrefix();
        DB::statement("CREATE TABLE {$prefix}sys_pm_properties (id integer PRIMARY KEY, property_name text, active integer)");
        DB::statement("CREATE TABLE {$prefix}sys_pm_clients (id integer PRIMARY KEY, names text)");
        DB::statement("CREATE TABLE {$prefix}cb_tenant_records (id integer PRIMARY KEY, names text)");
        DB::statement("CREATE TABLE {$prefix}sys_pm_tenants_payments_allocated (id integer PRIMARY KEY, property_id integer, tenant_id integer,
            date_time timestamp, payment_date timestamp, current_status_id integer, amount numeric, trans_amount numeric, narration text)");
        DB::statement("CREATE TABLE {$prefix}sys_pm_tenants_payments (id integer PRIMARY KEY, extract_id integer, tenant_id integer,
            payment_date date, amount numeric, reference text, receipt_number text, narration text, property_id integer)");
        DB::statement("CREATE TABLE {$prefix}sys_pm_tenants_payments_invoices (id integer PRIMARY KEY, property_id integer,
            payment_id integer, invoice_id integer, date_time timestamp, amount_allocated numeric)");
        DB::statement("CREATE TABLE {$prefix}sys_pm_debtors_invoices (id integer PRIMARY KEY, property_id integer, reference_number text, narration text, return_type_id text)");
        (require database_path('migrations/2026_11_13_120000_create_bank_statement_tables.php'))->up();

        DB::table('sys_pm_properties')->insert(['id' => 1, 'property_name' => 'Test Property', 'active' => 1]);
        DB::table('sys_pm_clients')->insert(['id' => 5, 'names' => 'Tenant One']);
        DB::table('cb_tenant_records')->insert(['id' => 5, 'names' => 'Tenant One Updated']);
        DB::table('sys_pm_tenants_payments_allocated')->insert([
            ['id' => 1, 'property_id' => 1, 'tenant_id' => 5, 'date_time' => '2026-12-01 00:00:00', 'payment_date' => '2026-11-01 09:00:00', 'current_status_id' => 1,
                'amount' => 500, 'trans_amount' => 500, 'narration' => 'Historical allocation'],
            ['id' => 2, 'property_id' => 1, 'tenant_id' => 5, 'date_time' => '2026-11-01 00:00:00', 'payment_date' => '2026-11-01 09:00:00', 'current_status_id' => 2,
                'amount' => 999, 'trans_amount' => 999, 'narration' => 'Cancelled receipt'],
            ['id' => 3, 'property_id' => 1, 'tenant_id' => 5, 'date_time' => '2026-11-01 00:00:00', 'payment_date' => null, 'current_status_id' => 1,
                'amount' => 999, 'trans_amount' => 999, 'narration' => 'Missing payment date'],
        ]);

        foreach ([1 => 'coop', 2 => 'equity'] as $uploadId => $bank) {
            DB::table('cb_bank_statement_uploads')->insert([
                'id' => $uploadId, 'bank' => $bank, 'file_name' => "$bank.xlsx", 'file_path' => "$bank.xlsx", 'file_hash' => $bank,
            ]);
            DB::table($bank === 'coop' ? 'cb_coop_statement_lines' : 'cb_equity_statement_lines')->insert([
                ['upload_id' => $uploadId, 'row_no' => 2, 'payment_id' => $uploadId, 'match_status' => 'Paid'],
                ['upload_id' => $uploadId, 'row_no' => 3, 'payment_id' => $uploadId, 'match_status' => 'Duplicate'],
            ]);
        }
        DB::table('cb_coop_statement_lines')->insert(['upload_id' => 1, 'row_no' => 4, 'payment_id' => 4, 'match_status' => 'Paid']);

        DB::table('sys_pm_debtors_invoices')->insert([
            ['id' => 1, 'property_id' => 1, 'reference_number' => 'INV-1', 'narration' => 'November rent', 'return_type_id' => 'RENT'],
            ['id' => 2, 'property_id' => 1, 'reference_number' => 'INV-2', 'narration' => 'October rent arrears', 'return_type_id' => 'RENT'],
            ['id' => 3, 'property_id' => 2, 'reference_number' => 'INV-3', 'narration' => 'Arrears at another property', 'return_type_id' => 'RENT'],
        ]);

        foreach ([1 => [15000, '2026-11-18'], 2 => [4000, '2026-11-30'], 3 => [999, '2026-11-18'], 4 => [800, '2026-10-31']] as $paymentId => [$amount, $paymentDate]) {
            DB::table('sys_pm_tenants_payments')->insert([
                'id' => $paymentId, 'extract_id' => $paymentId === 2 ? 2 : 1, 'tenant_id' => 5,
                'payment_date' => $paymentDate, 'amount' => $amount, 'reference' => "BANK-$paymentId",
                'receipt_number' => "RCT-2026-0000$paymentId", 'narration' => 'Statement payment',
            ]);
        }

        DB::table('sys_pm_tenants_payments_invoices')->insert([
            ['id' => 1, 'property_id' => 1, 'payment_id' => 1, 'invoice_id' => 1, 'date_time' => '2026-11-27 12:06:00', 'amount_allocated' => 10000],
            ['id' => 2, 'property_id' => 1, 'payment_id' => 1, 'invoice_id' => 2, 'date_time' => '2026-11-27 12:06:00', 'amount_allocated' => 3000],
            ['id' => 3, 'property_id' => 1, 'payment_id' => 1, 'invoice_id' => 3, 'date_time' => '2026-11-27 12:06:00', 'amount_allocated' => 1000],
            ['id' => 4, 'property_id' => 1, 'payment_id' => 2, 'invoice_id' => 1, 'date_time' => '2026-11-30 23:59:59', 'amount_allocated' => 3000],
            ['id' => 5, 'property_id' => 1, 'payment_id' => 2, 'invoice_id' => 1, 'date_time' => '2026-12-01 00:00:00', 'amount_allocated' => 1000],
            ['id' => 6, 'property_id' => 1, 'payment_id' => 3, 'invoice_id' => 1, 'date_time' => '2026-11-27 12:06:00', 'amount_allocated' => 999],
            ['id' => 7, 'property_id' => 1, 'payment_id' => 4, 'invoice_id' => 1, 'date_time' => '2026-11-27 12:06:00', 'amount_allocated' => 800],
        ]);
    }

    public function test_report_and_export_use_payment_dates_for_bank_and_historical_allocations(): void
    {
        $controller = app(TenantPaymentsController::class);
        $filters = ['property_id' => 1, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
        $response = $controller->searchAllocatedPayments(Request::create('/ajax/payments/allocated/search', 'POST', $filters));
        $this->assertSame(200, $response->getStatusCode());

        // One row for each bank statement payment, with what was paid in, what is on invoices and what is free
        $payments = $response->getData(true)['payments'];
        $this->assertSame(['500.00', '14,000.00', '4,000.00'], array_column($payments, 'amount'));
        $this->assertSame(['500.00', '15,000.00', '4,000.00'], array_column($payments, 'trans_amount'));
        $this->assertSame(['-', '1,000.00', '0.00'], array_column($payments, 'free'));
        $this->assertSame([500, 13000, 4000], array_map(fn ($amount) => (int) $amount, array_column($payments, 'property_amount_raw')));
        $this->assertSame(['-', 'Co-operative Bank', 'Equity Bank'], array_column($payments, 'payment_channel'));
        $this->assertSame(['01-11-2026', '18-11-2026', '30-11-2026'], array_column($payments, 'payment_date'));
        $this->assertSame(['-', 'INV-1, INV-2, INV-3', 'INV-1'], array_column($payments, 'invoice_ref'));
        $this->assertSame([], array_filter(array_column($payments, 'recall_url')));
        $this->assertSame('Tenant One Updated', $payments[1]['tenant_name']);
        $this->assertSame('RCT-2026-00001 · BANK-1', $payments[1]['trans_remarks']);
        $this->assertSame('27-11-2026 12:06', $payments[1]['date_time']);

        // A payment taken off every invoice stays on the page, with all of it free
        DB::table('sys_pm_tenants_payments')->where('id', 2)->update(['property_id' => 1]);
        DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', 2)->delete();
        $after = $controller->searchAllocatedPayments(Request::create('/ajax/payments/allocated/search', 'POST', $filters))->getData(true)['payments'];
        $this->assertSame(['500.00', '14,000.00', '0.00'], array_column($after, 'amount'));
        $this->assertSame(['-', '1,000.00', '4,000.00'], array_column($after, 'free'));
        $this->assertSame('RCT-2026-00002 · BANK-2', $after[2]['trans_remarks']);

        Excel::fake();
        $controller->exportAllocatedPayments(Request::create('/ajax/payments/allocated/export', 'GET', $filters));
        // The export is unchanged: one line for each invoice paid (payment 2's were removed above)
        Excel::assertDownloaded('Allocated_Payments_Test_Property_2026-11-01_to_2026-11-30.xlsx', function (TenantPaymentsAllocatedExport $export) {
            $rows = $export->collection();
            $this->assertSame(['01-11-2026', '18-11-2026', '18-11-2026'], $rows->pluck('payment_date')->all());
            $this->assertSame([500.0, 10000.0, 3000.0], $rows->pluck('amount')->map(fn ($amount) => (float) $amount)->all());

            return true;
        });
    }

    /** Which button each row carries to the payment page. */
    public function test_a_free_payment_opens_the_payment_page_and_a_recallable_one_offers_recall(): void {
        DB::table('sys_pm_tenants_payments')->where('id', 2)->update(['property_id' => 1]);
        DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', 2)->delete();
        // A global role, so the signed in user sees every property
        $prefix = DB::getTablePrefix();
        DB::statement("CREATE TABLE {$prefix}cb_roles (id integer PRIMARY KEY, is_global integer)");
        DB::statement("CREATE TABLE {$prefix}cb_role_user (role_id integer, user_id integer)");
        DB::table('cb_roles')->insert(['id' => 1, 'is_global' => 1]);
        DB::table('cb_role_user')->insert(['role_id' => 1, 'user_id' => 1]);
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->id = 1;
        $this->actingAs($user);
        $recalls = Mockery::mock(PaymentRecallService::class);
        $recalls->shouldReceive('refusals')->andReturn([]);
        $recalls->shouldReceive('recalledPayments')->andReturn(collect([2]));
        $moves = Mockery::mock(PaymentMoveService::class);
        $moves->shouldReceive('installed')->andReturn(true);
        $moves->shouldReceive('movedPayments')->andReturn(collect());
        // Only the payment with nothing on an invoice is asked about
        $moves->shouldReceive('refusals')->once()->with(2)->andReturn([]);
        $this->app->instance(PaymentRecallService::class, $recalls);
        $this->app->instance(PaymentMoveService::class, $moves);

        $filters = ['property_id' => 1, 'date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
        $payments = app(TenantPaymentsController::class)->searchAllocatedPayments(Request::create('/ajax/payments/allocated/search', 'POST', $filters))->getData(true)['payments'];

        // Every button leads to the one payment page; a row offered a recall needs no second one
        $this->assertSame([null, route('tenant.payments.recall', 1), null], array_column($payments, 'recall_url'));
        $this->assertSame([null, null, route('tenant.payments.recall', 2)], array_column($payments, 'open_url'));
        $this->assertSame([null, null, 'Allocate or move'], array_column($payments, 'open_label'));
    }

    /** A row that cannot be recalled still opens the page when there is free money or a past recall or move to see. */
    public function test_the_button_on_a_row_that_cannot_be_recalled(): void {
        $label = new \ReflectionMethod(TenantPaymentsController::class, 'openLabel');
        $controller = app(TenantPaymentsController::class);

        $this->assertSame('Allocate or move', $label->invoke($controller, 500.0, [], false));
        $this->assertSame('Allocate', $label->invoke($controller, 500.0, ['A wrong code claim is open.'], false));
        $this->assertSame('Allocate', $label->invoke($controller, 500.0, null, false));
        $this->assertSame('History', $label->invoke($controller, 0.0, null, true));
        $this->assertNull($label->invoke($controller, 0.0, null, false));
    }

    /** With no property chosen the page lists the latest payments of the properties the user may see, and names each. */
    public function test_without_a_property_the_latest_payments_of_every_property_are_listed(): void {
        DB::table('sys_pm_properties')->insert([['id' => 2, 'property_name' => 'Other Court', 'active' => 1], ['id' => 3, 'property_name' => 'Closed Court', 'active' => 0]]);
        DB::table('sys_pm_tenants_payments_allocated')->insert(['id' => 50, 'property_id' => 3, 'tenant_id' => 5, 'payment_date' => '2026-11-20 09:00:00', 'current_status_id' => 1, 'amount' => 70, 'trans_amount' => 70]);
        $controller = app(TenantPaymentsController::class);
        $filters = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
        $search = fn () => $controller->searchAllocatedPayments(Request::create('/ajax/payments/allocated/search', 'POST', $filters))->getData(true)['payments'];

        $payments = $search();
        $this->assertSame(['01-11-2026', '18-11-2026', '30-11-2026'], array_column($payments, 'payment_date'));
        $this->assertSame(['500.00', '14,000.00', '4,000.00'], array_column($payments, 'amount'));
        $this->assertSame(['Test Property', 'Test Property', 'Test Property'], array_column($payments, 'property_name'));
        $this->assertSame([5, 5, 5], array_column($payments, 'tenant_id'));
        // The part paid on the other property counts too, as no one property was asked for
        $this->assertSame(14000.0, (float) $payments[1]['property_amount_raw']);

        // Only the newest hundred are shown
        foreach (range(100, 204) as $id) {
            DB::table('sys_pm_tenants_payments_allocated')->insert(['id' => $id, 'property_id' => 2, 'tenant_id' => 5, 'payment_date' => '2026-11-29 09:00:00', 'current_status_id' => 1, 'amount' => 1, 'trans_amount' => 1]);
        }
        $latest = $search();
        $this->assertCount(100, $latest);
        $this->assertSame('30-11-2026', end($latest)['payment_date']);
        $this->assertSame(['29-11-2026', '30-11-2026'], array_values(array_unique(array_column($latest, 'payment_date'))));

        // The export is still of one property
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $controller->exportAllocatedPayments(Request::create('/ajax/payments/allocated/export', 'GET', $filters));
    }
}
