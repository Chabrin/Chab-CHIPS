<?php

namespace Tests\Feature;

use App\Models\LeaseAgreement;
use App\Models\TenantExit;
use App\Models\TenantExitReview;
use App\Models\TenantExitSettlement;
use App\Models\TenantAccountTransaction;
use App\Models\Unit;
use App\Models\User;
use App\Services\TenantExitReviewService;
use App\Http\Controllers\RentInvoicingController;
use App\Http\Middleware\EnsureStaffPasswordIsCurrent;
use App\Http\Middleware\OneLogin;
use App\Traits\TenantExitSettlementCalculatorTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class TenantExitReviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.sqlite.prefix' => '']);
        DB::purge('sqlite');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->withoutMiddleware([EnsureStaffPasswordIsCurrent::class, OneLogin::class]);
        Bus::fake([\App\Jobs\ErrorDispatchJob::class]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-08 12:00:00'));
        $tables = [
            'cb_modules' => 'id integer primary key, module_name text, module_order integer, module_url text, icon text',
            'cb_super_modules' => 'id integer primary key, "order" integer',
            'cb_sub_modules' => 'id integer primary key, sub_module_url text, sub_module_name text, module_id integer, "order" integer, added_by text, added_on text, created_at text, updated_at text',
            'cb_sub_module_permissions' => 'role_id integer, sub_module_id integer, added_by text, added_on text',
            'cb_permissions' => 'id integer primary key, name text, display_name text, description text, module_id integer, created_at text, updated_at text',
            'cb_permission_role' => 'permission_id integer, role_id integer',
            'cb_permission_user' => 'permission_id integer, user_id integer, user_type text',
            'cb_roles' => 'id integer primary key, name text, display_name text, is_global integer default 1',
            'cb_role_user' => 'role_id integer, user_id integer, user_type text',
            'josya_users' => 'id integer primary key, name text, block integer default 0',
            'sys_user_staff_links' => 'user_id integer, staff_id integer',
            'sys_staff' => 'id integer primary key',
            'sys_set_zones' => 'id integer primary key, zone_manager_id integer',
            'sys_pm_properties' => 'id integer primary key, field_officer_id integer, zone_id integer, client_id integer, active integer default 1, property_name text, reference_number text',
            'sys_pm_units' => 'id integer primary key, property_id integer, client_id integer, occupancy_status_id integer, rent_amount decimal, unit_code text, unit_name text, unit_number text',
            'sys_pm_lease_agreements' => 'id integer primary key, property_id integer, unit_id integer, tenant_id integer, date_start text, date_end text, lease_status text, current_status_id integer, open_ended boolean, ref_number text, service_charges_amount decimal',
            'cb_tenant_exits' => 'id integer primary key, tenant_id integer, property_id integer, unit_id integer, current_status_id integer, exit_reason text, exit_notes text, vacate_type text, vacate_notice_date text, intended_exit_date text, actual_exit_date text, process_1_completed_at text, created_by integer, updated_by integer, finalised_by integer, finalised_at text, final_notes text, updated_at text, created_at text',
            'cb_tenant_exit_settlements' => 'id integer primary key, exit_id integer, tenant_id integer, deposit_on_record decimal, arrears_amount decimal, inspection_damage decimal, cleaning_cost decimal, deposit_as_rent_applied decimal, other_deductions decimal, other_deductions_notes text, settlement_balance decimal, settlement_type text, notes text, settled_by integer, settled_at text, current_status_id integer, approved_by integer, approved_at text, rejection_reason text, created_at text, updated_at text',
            'cb_tenant_exit_inspections' => 'id integer primary key, exit_id integer, damage_amount decimal, cleaning_cost decimal',
            'cb_tenant_exit_date_changes' => 'id integer primary key, exit_id integer, created_at text',
            'cb_tenant_exit_field_visits' => 'id integer primary key, exit_id integer, visit_date text',
            'cb_tenant_exit_deposit_refunds' => 'id integer primary key, exit_id integer, tenant_id integer, refund_amount decimal, refund_notes text, refunded_by integer, refunded_at text, created_at text, updated_at text',
            'cb_payment_vouchers_headers_new' => 'id integer primary key, voucher_number text, voucher_status text, is_deleted integer default 0',
            'cb_deposit_applications' => 'id integer primary key, exit_id integer, tenant_id integer, type text, amount decimal, created_at text, updated_at text',
            'sys_pm_deposits' => 'id integer primary key, tenant_id integer, property_id integer, unit_id integer, lease_id integer, invoice_id text, amount decimal',
            'sys_pm_debtors_invoices' => 'id integer primary key, tenant_id integer, property_id integer, unit_id integer, lease_id integer, debtor_type_id integer, item_type_id integer, return_type_id text, date_time text, date_due text, reference_number text, narration text, total_amount decimal, current_balance decimal, current_status_id integer, created_by integer, created_date text, returns_period text',
            'sys_pm_tenants_accounts_trans' => 'id integer primary key, tenant_id integer, property_id integer, unit_id integer, lease_id integer, client_id integer, invoice_id integer, invoice_number text, date_time text, narration text, dr_cr text, entry_ref text, entry_by integer, current_status_id integer, pay_for text, credit_amount decimal, debit_amount decimal',
            'sys_pm_clients' => 'id integer primary key, property_id integer, unit_id integer, type_id integer, names text',
            'sys_pm_clients_66_repeat' => 'id integer primary key, parent_id integer',
            'cb_tenant_records' => 'id integer primary key, names text',
            'confirmation_logs' => 'id integer primary key, section text, model text, action text, ids text, confirmed_by integer, confirmed_at text, approval_stage text, metadata text, created_at text, updated_at text',
            'cb_tenant_history' => 'id integer primary key, exit_id integer, tenant_id integer, landlord_id integer, property_id integer, unit_id integer, lease_start_date text, exit_date text, duration_days integer, exit_reason text, recorded_by integer, created_at text, updated_at text',
            'sys_set_invoiceable_items' => 'id integer primary key, billing_code text, item_name text',
            'temp_generated_invoices' => 'id integer primary key, property_id integer, lease_id integer, unit_id integer, tenant_id integer, returns_period text, date_due text, prorated_amount decimal, pushed_to_main boolean default false, push_error text, created_at text, updated_at text',
        ];
        foreach ($tables as $name => $columns) {
            DB::statement("CREATE TABLE {$name} ({$columns})");
        }
        DB::table('cb_modules')->insert(['id' => 1, 'module_name' => 'Approval Control']);
        foreach ([1 => 'field_officer', 2 => 'zone_manager', 3 => 'internal_auditor', 4 => 'accountant',
            5 => 'zone_manager', 6 => 'directors', 7 => 'assistant_internal_auditor', 8 => 'property_manager'] as $id => $role) {
            DB::table('josya_users')->insert(['id' => $id, 'name' => "User {$id}"]);
            DB::table('cb_roles')->insert(['id' => $id, 'name' => $role, 'display_name' => $role]);
            DB::table('cb_role_user')->insert(['role_id' => $id, 'user_id' => $id]);
            DB::table('sys_user_staff_links')->insert(['user_id' => $id, 'staff_id' => $id + 100]);
        }
        (require database_path('migrations/2026_12_08_150000_create_tenant_exit_reviews.php'))->up();
        (require database_path('migrations/2026_12_09_150000_track_tenant_exit_refund_payments.php'))->up();
        // Every /tenant-exit address needs the Tenant Exit page grant (EnsureTenantExitAccess); the seeder gives it to all of these roles.
        // Added after the migration so the menu row it creates keeps the id these tests expect.
        DB::table('cb_sub_modules')->insert(['id' => 20, 'sub_module_url' => '/tenant-exit', 'sub_module_name' => 'Tenant Exit', 'module_id' => 1]);
        foreach (range(1, 8) as $roleId) {
            DB::table('cb_sub_module_permissions')->insert(['role_id' => $roleId, 'sub_module_id' => 20]);
        }
        DB::table('sys_set_zones')->insert(['id' => 1, 'zone_manager_id' => 102]);
        DB::table('sys_pm_properties')->insert(['id' => 1, 'field_officer_id' => 101, 'zone_id' => 1, 'client_id' => 20]);
        DB::table('sys_pm_clients')->insert(['id' => 10, 'property_id' => 1, 'unit_id' => 1, 'type_id' => 2, 'names' => 'Refund Demo Tenant']);
        DB::table('sys_pm_units')->insert(['id' => 1, 'property_id' => 1, 'occupancy_status_id' => 38, 'rent_amount' => 12000, 'unit_code' => '01']);
        DB::table('sys_pm_lease_agreements')->insert(['id' => 1, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1,
            'lease_status' => 'Active', 'date_start' => '2026-11-01', 'current_status_id' => 5, 'open_ended' => true]);
        DB::table('cb_tenant_exits')->insert(['id' => 1, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1,
            'current_status_id' => 1, 'exit_reason' => 'End of Lease']);
    }

    public function test_assistant_auditor_can_view_setup_while_the_original_approval_sequence_applies(): void
    {
        DB::table('cb_sub_modules')->insert(['id' => 10, 'sub_module_url' => '/approvals/setup']);
        DB::table('cb_sub_module_permissions')->insert([
            ['role_id' => 7, 'sub_module_id' => 10],
            ['role_id' => 7, 'sub_module_id' => 1],
        ]);

        $service = app(TenantExitReviewService::class);
        $this->assertTrue($service->canViewSetup(User::find(7)));
        $request = Request::create('/approvals/setup');
        $request->setUserResolver(fn () => User::find(7));
        $view = app(\App\Http\Controllers\TenantReviewController::class)->setup($request);
        $source = preg_replace('/^@extends.*\R/', '', file_get_contents(resource_path('views/property/tenant-reviews/setup.blade.php')), 1);
        $html = \Illuminate\Support\Facades\Blade::render($source."\n@yield('content')", $view->getData() + [
            'errors' => new \Illuminate\Support\ViewErrorBag(),
        ], true);
        $this->assertStringContainsString('Tenant Exit Approval', $html);
        $this->assertStringContainsString('Gives final vacancy approval and releases the unit', $html);
        $this->assertStringNotContainsString('Assistant Internal Auditor', $html);
        $this->assertStringNotContainsString('Publish New Version', $html);
        $this->assertStringNotContainsString('Client Returns Approval', $html);

        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_add_workflow_assignments_to_notifications.php'))->up();
        $review = $this->submit($service);
        $this->assertEquals(2, DB::table('notifications')->whereNull('resolved_at')->sole()->notifiable_id);
        $service->decide($review, User::find(2), ['revision' => 1, 'stage' => TenantExitReview::ZONE_MANAGER, 'action' => 'approve']);
        $review->refresh();
        $this->assertSame(TenantExitReview::AUDITOR, $review->stage);
        $this->assertEquals(3, DB::table('notifications')->whereNull('resolved_at')->sole()->notifiable_id);
        $this->assertFalse($service->canDecide($review, User::find(7)));
        $this->assertFalse($service->canReconcile(User::find(7)));
    }

    public function test_auditor_menu_access_does_not_grant_preparation_actions(): void
    {
        $service = app(TenantExitReviewService::class);
        $this->assertTrue($service->canEditPreparation(1, User::find(8)));
        $this->assertFalse($service->canPrepare(TenantExit::find(1), User::find(8)));
        $this->actingAs(User::find(7))->postJson(route('tenant.exit.date-change'), [
            'exit_id' => 1, 'previous_date' => '2026-12-05', 'new_date' => '2026-12-06',
        ])->assertForbidden();
        $this->postJson(route('tenant.exit.settlement'), ['exit_id' => 1])->assertForbidden();
    }

    public function test_accounts_receives_the_handover_before_the_unit_is_released(): void
    {
        $service = app(TenantExitReviewService::class);
        $review = $this->submit($service);
        $this->assertSame(TenantExitReview::ZONE_MANAGER, $review->stage);
        $this->assertSame($review->id, $this->submit($service)->id);
        $this->assertSame(0, $service->visibleTo(User::find(5))->count());
        $this->assertSame(1, $service->visibleTo(User::find(4))->whereNull('accounts_resolved_at')->count());
        $this->assertFalse($service->canDecide($review, User::find(5)));
        $this->assertFalse(Unit::find(1)->isVacant());
        $this->assertTrue(TenantExitReview::billingHoldQuery('2026-12-01')->where('lease_id', 1)->exists());
        $this->assertFalse(TenantExitReview::billingHoldQuery('2026-11-01')->where('lease_id', 1)->exists());
        $this->assertFalse(TenantExitReview::billingHoldQuery('2026-12-01')->where('lease_id', 2)->exists());

        $this->assertNotNull($service->settlementBlock(TenantExit::find(1)));

        $service->decide($review, User::find(2), ['revision' => 1, 'stage' => TenantExitReview::ZONE_MANAGER, 'action' => 'approve']);
        $this->assertFalse(Unit::find(1)->isVacant());
        Unit::withoutEvents(fn () => $service->decide($review, User::find(3),
            ['revision' => 1, 'stage' => TenantExitReview::AUDITOR, 'action' => 'approve']));
        $this->assertTrue(Unit::find(1)->isVacant());
        $this->assertSame(31, Unit::find(1)->occupancy_status_id);
        $this->assertSame('Vacating', LeaseAgreement::find(1)->lease_status);
        $this->assertDatabaseHas('cb_tenant_history', ['exit_id' => 1, 'recorded_by' => 3]);
        $this->assertNull($service->settlementBlock(TenantExit::find(1)));
        $this->assertNull($review->fresh()->accounts_resolved_at);
        $this->assertTrue(TenantExitReview::billingHoldQuery('2026-12-01')->where('lease_id', 1)->exists());

        $this->submitSettlement(1);
        $this->assertDatabaseHas('cb_tenant_exit_settlements', ['settled_by' => 1, 'current_status_id' => 1]);
        $this->closureRequest($review, 3)->assertForbidden();
        $this->closureRequest($review, 4, ['action' => 'return', 'outcome' => null, 'notes' => 'Check the proposal notes.'])->assertSessionHas('success');
        $this->assertTrue(Unit::find(1)->isVacant());
        $this->assertDatabaseHas('cb_tenant_exit_settlements', ['current_status_id' => 41, 'rejection_reason' => 'Check the proposal notes.']);
        $this->submitSettlement(1);
        $this->closureRequest($review, 4)->assertSessionHas('success');
        $this->assertDatabaseHas('cb_tenant_exits', ['current_status_id' => 2, 'finalised_by' => 4]);
        $this->assertDatabaseHas('tenant_exit_review_events', ['actor_id' => 4, 'action' => 'account_closed']);
    }

    public function test_a_return_keeps_the_billing_hold_and_requires_a_fresh_accounts_decision(): void
    {
        $service = app(TenantExitReviewService::class);
        $review = $this->submit($service);
        $review->update(['accounts_resolved_at' => now()]); // A charge review saved under the previous workflow.
        $service->decide($review, User::find(2), [
            'revision' => 1, 'stage' => TenantExitReview::ZONE_MANAGER, 'action' => 'return', 'notes' => 'Check the keys.',
        ]);
        $this->assertNull($review->fresh()->accounts_resolved_at);
        $this->assertTrue(TenantExitReview::billingHoldQuery('2026-12-01')->where('lease_id', 1)->exists());
        $corrected = $this->submit($service);
        $this->assertSame(2, $corrected->revision);
        $this->assertNull($corrected->accounts_resolved_at);
        $this->assertFalse(Unit::find(1)->isVacant());
    }

    public static function rentExitDates(): array
    {
        return [['2026-12-01', 3], ['2026-12-10', 3], ['2026-12-11', 1], ['2026-12-31', 1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('rentExitDates')]
    public function test_rent_cutoff_uses_actual_move_out_and_billing_month(string $date, int $expected): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-02'));
        foreach ([1 => 'RENT FOR December 2026', 2 => 'SERVICE CHARGE FOR December 2026', 3 => 'RENT FOR January 2027'] as $id => $label) {
            $this->seedArrearsInvoice(35000, $id);
            DB::table('sys_pm_debtors_invoices')->where('id', $id)->update([
                'returns_period' => $id === 3 ? null : '2026-12-01', 'date_time' => '2026-11-28', 'narration' => $label,
            ]);
        }
        DB::table('sys_pm_tenants_accounts_trans')->update(['dr_cr' => 'DR']);
        DB::table('temp_generated_invoices')->insert(['id' => 1, 'lease_id' => 1, 'returns_period' => '2026-12-01']);
        $this->actingAs(User::find(6));
        Unit::withoutEvents(fn () => $this->postJson(route('tenant.exit.complete-vacate'), [
            'exit_id' => 1, 'tenant_id' => 10, 'actual_exit_date' => $date, 'keys_returned' => 'Yes',
            'evidence' => 'Unit empty.', 'action' => 'direct_approve', 'director_reason' => 'Verified move-out.',
        ])->assertOk());
        $this->assertDatabaseCount('temp_generated_invoices', $expected === 3 ? 0 : 1);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 1, 'current_status_id' => $expected]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 2, 'current_status_id' => 1]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 3, 'current_status_id' => 3]);
    }

    public function test_november_vacancy_reverses_december_rent_and_releases_the_unit_before_settlement(): void
    {
        $this->seedArrearsInvoice(35000);
        $this->seedArrearsInvoice(35000, 2);
        $this->seedArrearsInvoice(12000, 3, 2);
        DB::table('sys_pm_debtors_invoices')->where('id', 1)->update(['returns_period' => '2026-11-01']);
        DB::table('sys_pm_debtors_invoices')->whereIn('id', [2, 3])->update([
            'returns_period' => '2026-12-01', 'date_time' => '2026-11-28', 'narration' => 'RENT FOR December 2026',
        ]);
        DB::table('sys_pm_tenants_accounts_trans')->update(['dr_cr' => 'DR']);
        DB::table('sys_pm_tenants_accounts_trans')->insert([
            'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'lease_id' => 1, 'invoice_id' => 1,
            'current_status_id' => 1, 'pay_for' => 'RENT', 'credit_amount' => 8500, 'dr_cr' => 'CR',
        ]);
        DB::table('temp_generated_invoices')->insert(['id' => 1, 'lease_id' => 1, 'returns_period' => '2027-01-01']);
        $this->actingAs(User::find(6));
        Unit::withoutEvents(fn () => $this->postJson(route('tenant.exit.complete-vacate'), [
            'exit_id' => 1, 'tenant_id' => 10, 'actual_exit_date' => '2026-11-30', 'keys_returned' => 'Yes',
            'evidence' => 'Unit empty.', 'action' => 'direct_approve', 'director_reason' => 'Verified move-out.',
        ])->assertOk());

        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 2, 'current_status_id' => 3, 'current_balance' => 0]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 3, 'current_status_id' => 1, 'current_balance' => 12000]);
        $this->assertDatabaseMissing('temp_generated_invoices', ['id' => 1]);
        $this->assertDatabaseHas('sys_pm_clients', ['id' => 10, 'property_id' => null, 'unit_id' => null]);
        $this->assertDatabaseHas('sys_pm_lease_agreements', ['id' => 1, 'lease_status' => 'Vacating', 'current_status_id' => 2]);
        $this->getJson(route('property.properties.tenants', Crypt::encrypt(1)))->assertOk()
            ->assertJsonPath('data.0.id', 10)->assertJsonPath('data.0.tenant_status', 'Moved out');
        $this->getJson(route('units.tenants.vacant-units', ['property_id' => 1]))->assertOk()->assertJsonPath('results.0.id', 1);
        // An already-approved case can have a legacy invoice from before advance-invoice reconciliation was installed.
        $this->seedArrearsInvoice(9000, 4);
        DB::table('sys_pm_debtors_invoices')->where('id', 4)->update(['narration' => 'SERVICE CHARGE FOR January 2027']);
        DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id', 4)->update(['dr_cr' => 'DR']);
        $this->actingAs(User::find(4))->postJson(route('tenant.exit.settlement-preview'), ['exit_id' => 1])->assertOk()
            ->assertJsonPath('arrears_amount', 26500)->assertJsonPath('advance_invoices_cancelled', 1);
        $this->postJson(route('tenant.exit.settlement-preview'), ['exit_id' => 1])->assertOk()
            ->assertJsonPath('arrears_amount', 26500)->assertJsonPath('advance_invoices_cancelled', 0);
        $this->assertSame(1, DB::table('sys_pm_tenants_accounts_trans')->where('invoice_id', 2)->where('dr_cr', 'CR')->count());
    }

    public function test_property_tenants_prioritise_current_occupancy_over_past_leases(): void
    {
        $this->actingAs(User::find(6));
        $url = route('property.properties.tenants', Crypt::encrypt(1));
        DB::table('sys_pm_lease_agreements')->where('id', 1)->update(['lease_status' => 'Terminated', 'current_status_id' => 2]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.tenant_status', 'Moved out');
        DB::table('sys_pm_lease_agreements')->insert(['id' => 2, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1,
            'lease_status' => 'Active', 'date_start' => '2026-12-01', 'current_status_id' => 5, 'open_ended' => true]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.tenant_status', 'Active');
    }

    public function test_advance_rent_with_a_payment_stays_for_accounts_to_reconcile(): void
    {
        $this->seedArrearsInvoice(35000);
        DB::table('sys_pm_debtors_invoices')->where('id', 1)->update([
            'returns_period' => '2027-01-01', 'narration' => 'RENT FOR January 2027',
            'current_balance' => 30000, 'current_status_id' => 8,
        ]);
        $this->actingAs(User::find(6));
        Unit::withoutEvents(fn () => $this->postJson(route('tenant.exit.complete-vacate'), [
            'exit_id' => 1, 'tenant_id' => 10, 'actual_exit_date' => '2026-12-05', 'keys_returned' => 'Yes',
            'evidence' => 'Unit empty.', 'action' => 'direct_approve', 'director_reason' => 'Verified move-out.',
        ])->assertOk());
        $this->assertTrue(Unit::find(1)->isVacant());
        $this->postJson(route('tenant.exit.settlement'), ['exit_id' => 1])->assertConflict()->assertJsonFragment([
            'message' => 'Accounts must reconcile advance invoices RENT-1 before settlement. Check payments, posted journals and approved landlord returns.',
        ]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 1, 'current_status_id' => 8, 'current_balance' => 30000]);
    }

    public function test_exit_details_autosave_updates_only_the_open_record(): void
    {
        $this->actingAs(User::find(1));
        $url = route('tenant.exit.initiate');
        $details = [
            'exit_id' => 1, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1,
            'vacate_type' => 'With Notice', 'vacate_notice_date' => '2026-12-01',
            'intended_exit_date' => '2026-12-08', 'exit_reason' => 'Voluntary Vacate',
            'exit_notes' => 'Move-out details confirmed.',
        ];

        $this->postJson($url, $details)->assertOk()->assertJsonPath('exit_id', 1);
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'exit_notes' => $details['exit_notes']]);
        $this->postJson($url, array_replace($details, ['exit_id' => 2]))->assertConflict();

        $review = $this->submit(app(TenantExitReviewService::class));
        $this->postJson($url, array_replace($details, ['exit_notes' => 'Stale change']))->assertConflict();
        $this->actingAs(User::find(6));
        Unit::withoutEvents(fn () => $this->postJson(route('tenant-exit-reviews.decide', $review), [
            '_inline' => 1, 'revision' => 1, 'stage' => $review->stage, 'action' => 'direct_approve',
            'notes' => 'Verified the move-out.',
        ])->assertOk()->assertJsonPath('message', 'Vacancy decision recorded.'));
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'exit_notes' => $details['exit_notes']]);
        $this->assertDatabaseCount('cb_tenant_exits', 1);
    }

    public function test_director_can_start_release_prepare_and_close_without_assigned_approvers(): void
    {
        DB::table('sys_pm_properties')->where('id', 1)->update(['field_officer_id' => null]);
        DB::table('sys_set_zones')->where('id', 1)->update(['zone_manager_id' => null]);
        $data = [
            'exit_id' => 1, 'tenant_id' => 10, 'actual_exit_date' => '2026-12-05', 'keys_returned' => 'Yes',
            'evidence' => 'Confirmed vacant.', 'action' => 'direct_approve', 'director_reason' => 'Verified handover.',
        ];
        $this->actingAs(User::find(1))->postJson(route('tenant.exit.complete-vacate'), $data)->assertForbidden();
        $this->actingAs(User::find(6))->postJson(route('tenant.exit.complete-vacate'), array_replace($data, ['director_reason' => '']))->assertUnprocessable();
        Unit::withoutEvents(fn () => $this->postJson(route('tenant.exit.complete-vacate'), $data)
            ->assertOk()->assertJsonPath('vacancy_review.stage', 'approved'));
        $this->assertTrue(Unit::find(1)->isVacant());
        $this->assertDatabaseHas('tenant_exit_review_events', ['actor_id' => 6, 'action' => 'direct_approved']);
        $review = TenantExitReview::sole();

        $this->submitSettlement(6);
        $this->closureRequest($review, 6, ['verification' => str_repeat('0', 64)])->assertSessionHasErrors('settlement');
        $this->assertDatabaseHas('cb_tenant_exits', ['current_status_id' => 1]);
        $this->closureRequest($review, 6)->assertSessionHas('success');
        $this->assertDatabaseHas('cb_tenant_exit_settlements', ['settled_by' => 6, 'approved_by' => 6, 'current_status_id' => 5]);
        $this->assertDatabaseHas('tenant_exit_review_events', ['actor_id' => 6, 'action' => 'director_closed']);
    }

    public function test_the_deposit_reduces_the_original_arrears_and_only_new_costs_are_invoiced(): void
    {
        $this->seedArrearsInvoice(16000);
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'lease_id' => 1, 'amount' => 15000]);
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'lease_id' => 2, 'amount' => 20000]);
        $this->seedArrearsInvoice(6000, 2, 2);
        DB::table('cb_tenant_exit_inspections')->insert(['exit_id' => 1, 'damage_amount' => 500]);

        $review = $this->releaseAndSubmitSettlement();
        $this->assertDatabaseHas('cb_tenant_exit_settlements', ['arrears_amount' => 16000, 'settlement_balance' => 1500]);
        $this->closureRequest($review, 4, ['outcome' => 'retained'])->assertSessionHas('success');

        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 1, 'current_balance' => 1000, 'current_status_id' => 8]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 2, 'current_balance' => 6000, 'current_status_id' => 1]);
        $this->assertDatabaseCount('sys_pm_debtors_invoices', 3);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['tenant_id' => 10, 'lease_id' => 1, 'total_amount' => 500, 'current_balance' => 500]);
        $this->assertDatabaseHas('sys_pm_tenants_accounts_trans', [
            'invoice_id' => 1, 'credit_amount' => 15000, 'pay_for' => TenantAccountTransaction::EXIT_DEPOSIT_CREDIT,
        ]);
        $this->assertDatabaseHas('cb_deposit_applications', ['exit_id' => 1, 'type' => 'ARREARS', 'amount' => 15000]);
        $this->assertDatabaseMissing('cb_deposit_applications', ['exit_id' => 1, 'type' => 'REPAIRS']);
        $this->closureRequest($review, 4)->assertSessionHasErrors('settlement');
        $this->assertDatabaseCount('sys_pm_debtors_invoices', 3);
        $this->assertSame(1, TenantAccountTransaction::exitDepositCredits()->count());
    }

    public function test_existing_arrears_alone_do_not_create_a_second_invoice(): void
    {
        $this->seedArrearsInvoice(16000);
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'lease_id' => 1, 'amount' => 15000]);

        $this->closureRequest($this->releaseAndSubmitSettlement(), 4, ['outcome' => 'retained'])->assertSessionHas('success');
        $this->assertDatabaseCount('sys_pm_debtors_invoices', 1);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 1, 'current_balance' => 1000]);
    }

    public function test_settlement_preview_includes_other_deductions_without_submitting_a_proposal(): void
    {
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'amount' => 15000]);
        $this->actingAs(User::find(6));

        $this->postJson(route('tenant.exit.settlement-preview'), ['exit_id' => 1, 'other_deductions' => 500])
            ->assertOk()->assertJson([
                'success' => true,
                'deposit_on_record' => 15000,
                'other_deductions' => 500,
                'settlement_balance' => 14500,
                'settlement_type' => 'Refund to Tenant',
            ]);
        $this->postJson(route('tenant.exit.settlement-preview'), ['exit_id' => 1, 'other_deductions' => -500])
            ->assertUnprocessable()->assertJsonValidationErrors('other_deductions');
        $this->assertDatabaseCount('cb_tenant_exit_settlements', 0);
    }

    public function test_legacy_deposits_and_unlinked_arrears_are_settled_in_the_statement(): void
    {
        DB::table('sys_pm_tenants_accounts_trans')->insert([
            ['tenant_id' => 10, 'current_status_id' => 1, 'pay_for' => 'House Deposit', 'debit_amount' => 15000, 'credit_amount' => 0],
            ['tenant_id' => 10, 'current_status_id' => 1, 'pay_for' => 'HOUSE DEPOSIT', 'debit_amount' => 0, 'credit_amount' => 15000],
            ['tenant_id' => 10, 'current_status_id' => 1, 'pay_for' => 'RENT', 'debit_amount' => 16000, 'credit_amount' => 0],
        ]);

        $this->closureRequest($this->releaseAndSubmitSettlement(), 4, ['outcome' => 'retained'])->assertSessionHas('success');
        $this->assertDatabaseCount('sys_pm_debtors_invoices', 0);
        $this->assertDatabaseHas('sys_pm_tenants_accounts_trans', [
            'tenant_id' => 10, 'lease_id' => 1, 'invoice_id' => null,
            'credit_amount' => 15000, 'pay_for' => TenantAccountTransaction::EXIT_DEPOSIT_CREDIT,
        ]);
        $this->assertDatabaseHas('cb_tenant_exit_settlements', ['arrears_amount' => 16000, 'settlement_balance' => 1000]);
    }

    public function test_accounts_can_record_a_refund_without_landlord_consent(): void
    {
        Notification::fake();
        $this->seedArrearsInvoice(12000);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id' => 2, 'tenant_id' => 10, 'lease_id' => 1, 'debtor_type_id' => 2,
            'date_due' => '2026-10-01', 'total_amount' => 15000, 'current_balance' => 15000, 'current_status_id' => 1,
        ]);
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'lease_id' => 1, 'invoice_id' => '2', 'amount' => 15000]);
        DB::table('cb_tenant_exit_inspections')->insert(['exit_id' => 1, 'damage_amount' => 500]);

        $this->closureRequest($this->releaseAndSubmitSettlement(), 4, ['outcome' => 'retained'])->assertSessionHas('success');
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 1, 'current_balance' => 0, 'current_status_id' => 9]);
        $this->assertDatabaseHas('sys_pm_debtors_invoices', ['id' => 2, 'current_balance' => 15000, 'current_status_id' => 1]);
        $this->assertDatabaseHas('cb_deposit_applications', ['exit_id' => 1, 'type' => 'REPAIRS', 'amount' => 500]);
        $this->assertDatabaseHas('cb_tenant_exit_deposit_refunds', [
            'exit_id' => 1, 'refund_amount' => 2500, 'approved_at' => now()->toDateTimeString(), 'paid_at' => null, 'refunded_at' => null,
        ]);
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'current_status_id' => 2]);
        Notification::assertNothingSent();

        $this->get(URL::temporarySignedRoute('property.exit-consents.show', now()->addHour(), ['encryptedId' => 'old']))
            ->assertGone();
    }

    public function test_one_exit_record_supports_vacancy_review_settlement_and_refund_payment(): void
    {
        $this->seedArrearsInvoice(12000);
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'lease_id' => 1, 'amount' => 15000]);
        DB::table('cb_tenant_exit_inspections')->insert(['exit_id' => 1, 'damage_amount' => 500]);
        $review = $this->submit(app(TenantExitReviewService::class));
        $recordUrl = route('tenant.exit.record', $review->exit_id);
        $actionsUrl = route('tenant.exit.actions', $review->exit_id);
        $decisionUrl = route('tenant-exit-reviews.decide', $review);

        $this->actingAs(User::find(5))->getJson($actionsUrl)->assertForbidden();
        $this->getJson($recordUrl)->assertForbidden();
        $this->actingAs(User::find(2))->get(route('tenant-exit-reviews.show', $review))->assertRedirect($recordUrl);
        $this->get($recordUrl)->assertOk()->assertSee('exitCaseActions', false);
        $this->getJson($actionsUrl)->assertOk()->assertJsonPath('can_review_vacancy', true);
        $this->actingAs(User::find(4))->get(route('tenant-exit-reviews.index', ['view' => 'settlements']))
            ->assertOk()->assertDontSee($recordUrl)->assertSee('No submitted settlements awaiting review.');
        $this->actingAs(User::find(2));
        $this->postJson($decisionUrl, ['_inline' => 1, 'revision' => 1, 'stage' => TenantExitReview::ZONE_MANAGER, 'action' => 'approve'])
            ->assertOk()->assertJsonPath('message', 'Vacancy decision recorded.');
        $this->actingAs(User::find(3));
        Unit::withoutEvents(fn () => $this->postJson($decisionUrl, [
            '_inline' => 1, 'revision' => 1, 'stage' => TenantExitReview::AUDITOR, 'action' => 'approve',
        ])->assertOk());

        $this->submitSettlement(1);
        $this->getJson($actionsUrl)->assertOk()->assertJsonPath('can_close_settlement', false);
        $actions = $this->actingAs(User::find(4))->getJson($actionsUrl)->assertOk()->assertJsonPath('can_close_settlement', true);
        $this->assertStringContainsString('2,500.00', $actions->json('html'));
        DB::table('cb_tenant_exits')->insert(['id' => 2, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 2, 'current_status_id' => 1]);
        $this->getJson(route('tenant.exit.profile', ['tenant_id' => Crypt::encrypt(10), 'exit_id' => $review->exit_id]))
            ->assertOk()->assertJsonPath('exit_record.id', 1)->assertJsonPath('exit_record.actual_exit_date', '2026-12-05')
            ->assertJsonPath('tenant.names', 'Refund Demo Tenant')->assertJsonPath('inspection.damage_amount', '500.00');
        $this->closureRequest($review, 4, ['_inline' => 1, 'outcome' => 'retained', 'notes' => 'Verified the deposit application.'])
            ->assertOk()->assertJsonPath('message', 'Settlement verified and tenant account closed.');
        $refund = DB::table('cb_tenant_exit_deposit_refunds')->sole();
        $this->getJson($actionsUrl)->assertOk()->assertJsonPath('can_close_settlement', false)
            ->assertJsonPath('can_record_refund', true)->assertJsonPath('refund_pending', true)
            ->assertJsonPath('refund_amount', '2,500.00');
        $this->postJson(route('reports.accounts.deposit-refunds.record-payment', $refund->id), [
            'paid_at' => now()->toDateString(), 'payment_reference' => 'DEMO-NET-REFUND',
        ])->assertOk();
        $this->getJson($actionsUrl)->assertOk()->assertJsonPath('can_record_refund', false)->assertJsonPath('refund_pending', false);
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'current_status_id' => 2, 'finalised_by' => 4]);
        $this->assertDatabaseHas('cb_tenant_exit_deposit_refunds', ['id' => $refund->id, 'payment_recorded_by' => 4]);
    }

    public function test_an_older_exit_requires_a_different_reviewer_in_production(): void
    {
        DB::table('cb_tenant_exits')->where('id', 1)->update(['actual_exit_date' => '2026-12-05', 'process_1_completed_at' => now()]);
        DB::table('sys_pm_lease_agreements')->where('id', 1)->update(['lease_status' => 'Vacating']);
        $this->submitSettlement(6);
        $this->app->instance('env', 'production');
        $proposal = TenantExitSettlement::sole();
        $actionsUrl = route('tenant.exit.actions', 1);
        $closeUrl = route('tenant.exit.legacy-settlement', 1);
        $calculator = new class {
            use TenantExitSettlementCalculatorTrait {
                computeTenantExitSettlement as public calculate;
            }
        };
        $decision = [
            '_inline' => 1, 'settlement_id' => $proposal->id, 'action' => 'close', 'outcome' => 'none_due',
            'notes' => 'Verified zero balance.',
            'verification' => $proposal->verificationToken($calculator->calculate(TenantExit::find(1))),
        ];

        $this->getJson($actionsUrl)->assertOk()->assertJsonPath('can_close_settlement', false);
        $decision['_token'] = csrf_token();
        $this->postJson($closeUrl, $decision)->assertUnprocessable()
            ->assertJsonPath('message', 'A different user must approve this settlement.');
        $this->actingAs(User::find(4))->getJson($actionsUrl)->assertOk()->assertJsonPath('can_close_settlement', true);
        $this->postJson($closeUrl, $decision)->assertOk();
        $this->assertDatabaseHas('confirmation_logs', ['section' => 'Tenant Exit Settlements', 'confirmed_by' => 4]);
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'current_status_id' => 2, 'finalised_by' => 4]);
    }

    public function test_director_can_find_and_close_their_older_settlement_on_the_local_app(): void
    {
        DB::table('cb_tenant_exits')->where('id', 1)->update(['actual_exit_date' => '2026-12-05', 'process_1_completed_at' => now()]);
        DB::table('sys_pm_lease_agreements')->where('id', 1)->update(['lease_status' => 'Vacating']);
        $this->submitSettlement(6);
        $this->app->instance('env', 'local');

        $recordUrl = route('tenant.exit.record', 1);
        $indexUrl = route('tenant-exit-reviews.index');
        $filteredUrl = route('tenant-exit-reviews.index', ['view' => 'settlements']);
        $this->get($indexUrl)->assertOk()->assertSee($recordUrl)->assertSee('Settlements to review');
        $this->get($filteredUrl)->assertOk()->assertSee($recordUrl)->assertSee('Settlement ready for review');
        $this->actingAs(User::find(2))->get($indexUrl)->assertOk()->assertDontSee($recordUrl);

        $actions = $this->actingAs(User::find(6))->getJson(route('tenant.exit.actions', 1))
            ->assertOk()->assertJsonPath('can_close_settlement', true);
        $this->assertStringContainsString('Verify Settlement and Close Account', $actions->json('html'));
        preg_match('/name="verification" value="([a-f0-9]{64})"/', $actions->json('html'), $verification);
        $this->postJson(route('tenant.exit.legacy-settlement', 1), [
            '_inline' => 1, '_token' => csrf_token(),
            'settlement_id' => TenantExitSettlement::sole()->id, 'verification' => $verification[1],
            'action' => 'close', 'outcome' => 'none_due', 'notes' => 'Verified zero balance on the test record.',
        ])->assertOk()->assertJsonPath('message', 'Settlement verified and tenant account closed.');
        $this->assertDatabaseHas('cb_tenant_exits', ['id' => 1, 'current_status_id' => 2, 'finalised_by' => 6]);
        $this->assertDatabaseHas('confirmation_logs', ['section' => 'Tenant Exit Settlements', 'confirmed_by' => 6]);
        $this->get($filteredUrl)->assertOk()->assertDontSee($recordUrl);
    }

    public function test_refund_report_records_a_real_payment_once_and_shows_the_linked_voucher(): void
    {
        DB::table('sys_pm_deposits')->insert(['tenant_id' => 10, 'property_id' => 1, 'lease_id' => 1, 'amount' => 2500]);
        $this->closureRequest($this->releaseAndSubmitSettlement(), 4)->assertSessionHas('success');
        $refund = DB::table('cb_tenant_exit_deposit_refunds')->sole();
        $paymentUrl = route('reports.accounts.deposit-refunds.record-payment', $refund->id);
        $reportUrl = route('ajax.reports.accounts.deposit-refunds');
        $payment = ['paid_at' => now()->toDateString(), 'payment_reference' => 'BANK-123', 'voucher_number' => 'PV-10'];
        DB::table('cb_payment_vouchers_headers_new')->insert(['id' => 10, 'voucher_number' => 'PV-10', 'voucher_status' => 'Approved']);

        $this->actingAs(User::find(1))->postJson($paymentUrl, $payment)->assertForbidden();
        $this->actingAs(User::find(4))->postJson($reportUrl, ['payment_status' => 'awaiting_payment'])->assertOk()
            ->assertJsonPath('data.0.payment_status', 'Awaiting Payment')
            ->assertJsonPath('data.0.approval_date', '08/12/2026')
            ->assertJsonPath('data.0.paid_date', '-')
            ->assertJsonPath('data.0.record_payment_url', $paymentUrl);
        $this->postJson($paymentUrl, ['paid_at' => '2026-12-09'])->assertUnprocessable()
            ->assertJsonValidationErrors(['paid_at', 'payment_reference']);
        $this->postJson($paymentUrl, array_replace($payment, ['voucher_number' => 'UNKNOWN']))->assertUnprocessable()
            ->assertJsonValidationErrors('voucher_number');
        $this->assertDatabaseHas('cb_tenant_exit_deposit_refunds', ['id' => $refund->id, 'paid_at' => null]);

        $this->travel(1)->days();
        $payment['paid_at'] = now()->toDateString();
        $this->postJson($paymentUrl, $payment)->assertOk()->assertJsonPath('success', true);
        $this->postJson($paymentUrl, array_replace($payment, ['payment_reference' => 'RETRY']))->assertConflict();
        $this->assertDatabaseHas('cb_tenant_exit_deposit_refunds', [
            'id' => $refund->id, 'payment_reference' => 'BANK-123', 'payment_recorded_by' => 4, 'payment_voucher_id' => 10,
            'payment_recorded_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseCount('sys_pm_tenants_accounts_trans', 1);
        $this->postJson($reportUrl, ['payment_status' => 'awaiting_payment'])->assertOk()->assertJsonPath('count', 0);
        $this->postJson($reportUrl, ['payment_status' => 'paid'])->assertOk()
            ->assertJsonPath('data.0.payment_status', 'Paid')
            ->assertJsonPath('data.0.approval_date', '08/12/2026')
            ->assertJsonPath('data.0.paid_date', '09/12/2026')
            ->assertJsonPath('data.0.payment_reference', 'BANK-123')
            ->assertJsonPath('data.0.voucher_number', 'PV-10')
            ->assertJsonPath('data.0.record_payment_url', null);

        Excel::fake();
        $this->post(route('reports.accounts.deposit-refunds.export'), ['payment_status' => 'paid'])->assertOk();
        Excel::assertDownloaded('deposit-refunds-20261209.xlsx', fn ($export) => array_slice($export->array()[5], 8) === [
            'Paid', '08/12/2026', '09/12/2026', 'BANK-123', 'PV-10',
        ]);
    }

    public function test_historical_refunds_stay_unverified_until_accounts_records_the_payment(): void
    {
        DB::table('cb_tenant_exits')->where('id', 1)->update(['current_status_id' => 2]);
        $refund = DB::table('cb_tenant_exit_deposit_refunds')->insertGetId([
            'exit_id' => 1, 'tenant_id' => 10, 'refund_amount' => 1900, 'refunded_at' => '2026-12-04 09:00:00',
        ]);

        $this->actingAs(User::find(6))->postJson(route('ajax.reports.accounts.deposit-refunds'), ['payment_status' => 'unverified'])
            ->assertOk()->assertJsonPath('data.0.payment_status', 'Payment Unverified')
            ->assertJsonPath('data.0.approval_date', '04/12/2026')->assertJsonPath('data.0.paid_date', '-');
        $this->postJson(route('reports.accounts.deposit-refunds.record-payment', $refund), [
            'paid_at' => '2026-12-05', 'payment_reference' => 'MPESA-124',
        ])->assertOk();
        $this->assertDatabaseHas('cb_tenant_exit_deposit_refunds', [
            'id' => $refund, 'refunded_at' => '2026-12-04 09:00:00', 'payment_reference' => 'MPESA-124',
            'payment_voucher_id' => null, 'payment_recorded_by' => 6,
        ]);
    }

    private function seedArrearsInvoice(float $amount, int $invoiceId = 1, int $leaseId = 1): void
    {
        DB::table('sys_pm_debtors_invoices')->insert([
            'id' => $invoiceId, 'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'lease_id' => $leaseId,
            'debtor_type_id' => 2, 'reference_number' => 'RENT-'.$invoiceId, 'date_due' => '2026-11-01',
            'total_amount' => $amount, 'current_balance' => $amount, 'current_status_id' => 1,
        ]);
        DB::table('sys_pm_tenants_accounts_trans')->insert([
            'tenant_id' => 10, 'property_id' => 1, 'unit_id' => 1, 'lease_id' => $leaseId, 'invoice_id' => $invoiceId,
            'current_status_id' => 1, 'pay_for' => 'RENT', 'debit_amount' => $amount, 'credit_amount' => 0,
        ]);
    }

    private function releaseAndSubmitSettlement(): TenantExitReview
    {
        $service = app(TenantExitReviewService::class);
        $review = $this->submit($service);
        $service->decide($review, User::find(2), ['revision' => 1, 'stage' => TenantExitReview::ZONE_MANAGER, 'action' => 'approve']);
        Unit::withoutEvents(fn () => $service->decide($review, User::find(3),
            ['revision' => 1, 'stage' => TenantExitReview::AUDITOR, 'action' => 'approve']));
        $this->submitSettlement(1);

        return $review;
    }

    private function submitSettlement(int $actor): void
    {
        $this->actingAs(User::find($actor));
        $this->postJson(route('tenant.exit.settlement'), ['exit_id' => 1])->assertOk()->assertJsonPath('success', true);
    }

    private function closureRequest(TenantExitReview $review, int $actor, array $overrides = [])
    {
        $proposal = TenantExitSettlement::sole();
        $calculator = new class {
            use TenantExitSettlementCalculatorTrait {
                computeTenantExitSettlement as public calculate;
            }
        };
        return $this->actingAs(User::find($actor))->post(route('tenant-exit-reviews.reconcile', $review), array_replace([
            'revision' => $review->revision,
            'settlement_id' => $proposal->id,
            'verification' => $proposal->verificationToken($calculator->calculate(TenantExit::find(1))),
            'action' => 'close',
            'outcome' => 'none_due',
            'notes' => 'Verified zero balance.',
        ], $overrides), ['Accept' => 'application/json']);
    }

    public function test_a_rent_run_skips_the_held_lease_and_cannot_post_earlier_staged_rent(): void
    {
        $this->submit(app(TenantExitReviewService::class));
        DB::table('sys_set_invoiceable_items')->insert(['id' => 1, 'billing_code' => '0024', 'item_name' => 'RENT']);

        $controller = app(RentInvoicingController::class);
        $response = $controller->generate(Request::create('/', 'POST', [
            'property_id' => 1, 'billing_month' => '2026-12', 'due_date' => '2026-12-01',
            'scope' => 'all', 'date_mode' => 'full_month',
        ]));
        $this->assertSame(1, $response->getData(true)['held_for_accounts']);
        $this->assertDatabaseCount('temp_generated_invoices', 0);

        DB::table('temp_generated_invoices')->insert([
            'id' => 1, 'property_id' => 1, 'lease_id' => 1, 'unit_id' => 1, 'tenant_id' => 10,
            'returns_period' => '2026-12-01', 'date_due' => '2026-12-01', 'prorated_amount' => 12000,
        ]);
        $response = $controller->pushToMain(Request::create('/', 'POST', ['property_id' => 1, 'billing_month' => '2026-12']));
        $this->assertSame(0, $response->getData(true)['pushed']);
        $this->assertDatabaseHas('temp_generated_invoices', [
            'id' => 1, 'pushed_to_main' => false, 'push_error' => 'Rent or service charges for this lease are with Accounts in Tenant Exit Approvals.',
        ]);
    }

    private function prepareExitWorkflow(): void
    {
        (require database_path('migrations/2026_12_18_103000_version_tenant_exit_approvals.php'))->up();
        DB::table('cb_sub_modules')->insert(['id'=>10, 'sub_module_url'=>'/approvals/setup']);
        DB::table('cb_sub_module_permissions')->insert([['role_id'=>6, 'sub_module_id'=>10],['role_id'=>7,'sub_module_id'=>1]]);
        DB::table('cb_permissions')->insert(['id'=>11,'name'=>'update_approval_workflows']);
        DB::table('cb_permission_role')->insert(['permission_id'=>11,'role_id'=>6]);
    }

    public function test_published_exit_route_controls_assignment_and_is_frozen_on_correction(): void
    {
        $this->prepareExitWorkflow();
        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_add_workflow_assignments_to_notifications.php'))->up();
        $payload=['version'=>1,'steps'=>[['role_id'=>2],['role_id'=>7,'user_id'=>7],['role_id'=>3]],'accountant_id'=>4];
        $this->actingAs(User::find(7))->postJson(route('tenant-exit-setup.publish'),$payload)->assertForbidden();
        $this->actingAs(User::find(6))->post(route('tenant-exit-setup.publish'),$payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson(route('tenant-exit-setup.publish'),$payload)->assertStatus(422);
        $service=app(TenantExitReviewService::class);
        $review=$this->submit($service);
        $this->assertSame(2,$review->workflow['version']);
        $this->assertFalse($service->canDecide($review,User::find(5)));
        $decision=function ($actor,$action='approve') use ($service,$review) {
            Unit::withoutEvents(fn () => $service->decide($review,User::find($actor),['stage'=>$review->stage,'action'=>$action,
                'revision'=>$review->revision,'notes'=>'Verified']));
            $review->refresh();
        };
        $decision(2,'return');
        $this->post(route('tenant-exit-setup.publish'),['version'=>2,'steps'=>[['role_id'=>3]]])->assertSessionHasNoErrors();
        $this->submit($service);
        $review->refresh();
        $this->assertSame(2,$review->workflow['version']);
        $decision(2);
        $this->assertSame('Waiting for Assistant Auditor',$review->stageLabel());
        $this->assertEquals(7,DB::table('notifications')->whereNull('resolved_at')->sole()->notifiable_id);
        $this->assertTrue($service->visibleTo(User::find(7))->whereKey($review->id)->exists());
        $decision(7);
        $this->assertFalse(Unit::find(1)->isVacant());
        $decision(3);
        $this->assertTrue(Unit::find(1)->isVacant());
        $this->assertTrue($service->canCloseReview($review,User::find(4)));
        $this->assertFalse($service->canCloseReview($review,User::find(7)));
        $this->assertTrue($service->canCloseReview($review,User::find(6)));
    }

    public function test_exit_setup_protects_existing_reviews_and_rejects_invalid_assignments(): void
    {
        $this->prepareExitWorkflow();
        $service=app(TenantExitReviewService::class);
        $review=$this->submit($service);
        $this->actingAs(User::find(6));
        foreach ([['steps'=>[]],['steps'=>[['role_id'=>8]]],['steps'=>[['role_id'=>7,'user_id'=>3]]],
            ['steps'=>[['role_id'=>3],['role_id'=>3]]],['steps'=>[['role_id'=>3]],'accountant_id'=>7]] as $invalid) {
            $this->postJson(route('tenant-exit-setup.publish'),['version'=>1]+$invalid)->assertStatus(422);
        }
        $this->post(route('tenant-exit-setup.publish'),['version'=>1,'steps'=>[['role_id'=>3]]])->assertSessionHasNoErrors();
        $service->decide($review,User::find(2),['revision'=>1,'stage'=>'zone_manager','action'=>'approve']);
        $this->assertSame('internal_auditor',$review->fresh()->stage);
        $this->assertFalse(Unit::find(1)->isVacant());
    }

    private function submit(TenantExitReviewService $service): TenantExitReview
    {
        return $service->submit([
            'exit_id' => 1, 'tenant_id' => 10, 'actual_exit_date' => '2026-12-05',
            'keys_returned' => 'Yes', 'evidence' => 'Unit checked at handover.',
        ], User::find(1));
    }
}
