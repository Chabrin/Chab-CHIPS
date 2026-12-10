<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\SalaryAdvance;
use App\Models\SalaryAdvanceSetting;
use App\Models\ScheduledDeduction;
use App\Models\Staff;
use App\Services\SalaryAdvances\SalaryAdvances;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Tests\Concerns\BuildsSalaryAdvanceTables;
use Tests\TestCase;

/**
 * Salary advances: the two pages and their buttons. Staff ask and follow their requests, a supervisor sees only what they need to decide, and
 * HR and the accountant work from the Payroll page, each able to do only their own part.
 */
class SalaryAdvancesPagesTest extends TestCase
{
    use BuildsSalaryAdvanceTables;

    private string $layoutFolder;

    private object $limits;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
        $this->buildSalaryAdvanceTables();

        // The page layout is replaced by a plain one that also prints the modals; its menu tables are left empty
        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->integer('module_order')->nullable(); });
        Schema::create('cb_super_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); });
        Schema::create('cb_sub_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); $t->integer('module_id')->nullable(); });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) { $t->unsignedBigInteger('sub_module_id'); $t->unsignedBigInteger('role_id'); });
        $this->layoutFolder = sys_get_temp_dir() . '/salary-advance-layout-' . uniqid();
        File::ensureDirectoryExists($this->layoutFolder . '/layouts');
        File::put($this->layoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('modals')@yield('scripts')");
        View::getFinder()->prependLocation($this->layoutFolder);

        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
        // Distinctive pay figures, so a page that leaks them is easy to catch
        $this->limits = $this->fakeLimits(31234.56, 31234.56, 4321.00);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->layoutFolder);
        parent::tearDown();
    }

    private function service(): SalaryAdvances
    {
        return app(SalaryAdvances::class);
    }

    private function ask(int $staffId = 10, float $amount = 5000): SalaryAdvance
    {
        return $this->service()->apply(Staff::findOrFail($staffId), ['amount' => $amount, 'reason' => 'School fees', 'declaration' => true], $this->login($staffId));
    }

    /* ------------------------------------------------------- My Salary Advancements */

    public function test_a_staff_member_sees_the_form_and_the_most_they_can_ask_for(): void
    {
        $response = $this->actingAs($this->login(10))->get(route('self-service.salary-advancements'));

        $response->assertOk()->assertSee('Ask for a salary advance')->assertSee('id="advanceForm"', false)->assertSee('December 2026');
        // 31,234.56 gross and basic, 4,321.00 of deductions: the half rule gives (31,234.56 - 4,321.00) / 2 = 13,456.78
        $response->assertSee('13,456.78');
        $response->assertSee('You have not asked for a salary advance yet.');
    }

    public function test_asking_creates_the_request_and_it_shows_in_my_requests(): void
    {
        $this->actingAs($this->login(10))->from('/x')->post(route('self-service.salary-advancements.apply'), [
            'amount' => '5000', 'reason' => 'School fees', 'declaration' => '1',
        ])->assertRedirect('/x')->assertSessionHas('success');

        $advance = SalaryAdvance::firstOrFail();
        $this->assertSame(10, (int) $advance->staff_id);
        $this->assertSame(1010, (int) $advance->applied_by);

        $this->actingAs($this->login(10))->get(route('self-service.salary-advancements'))
            ->assertOk()->assertSee('With supervisor')->assertSee('5,000.00')->assertSee('School fees', false);
    }

    public function test_a_form_that_breaks_a_rule_comes_back_with_the_reason(): void
    {
        $this->actingAs($this->login(10))->from('/x')->post(route('self-service.salary-advancements.apply'), ['amount' => '99999', 'reason' => 'Holiday', 'declaration' => '1'])
            ->assertRedirect('/x')->assertSessionHasErrors('amount');
        $this->actingAs($this->login(10))->from('/x')->post(route('self-service.salary-advancements.apply'), ['amount' => '5000', 'reason' => 'Holiday'])
            ->assertSessionHasErrors('declaration');
        $this->assertSame(0, SalaryAdvance::count());
    }

    public function test_the_check_says_what_an_amount_would_need_and_staff_can_only_ask_about_themselves(): void
    {
        $this->actingAs($this->login(10))->getJson(route('self-service.salary-advancements.check', ['amount' => 5000]))
            ->assertOk()->assertJson(['blocked' => [], 'needs' => [], 'max' => 13456.78, 'month' => 'December 2026']);

        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        $this->actingAs($this->login(10))->getJson(route('self-service.salary-advancements.check', ['amount' => 5000]))
            ->assertOk()->assertJsonPath('needs.0', 'Applied before the opening day of the month');

        $this->actingAs($this->login(10))->getJson(route('self-service.salary-advancements.check', ['staff' => 11]))->assertForbidden();
        $this->actingAs($this->login(60))->getJson(route('self-service.salary-advancements.check', ['staff' => 11]))->assertOk()->assertJson(['max' => 13456.78]);
    }

    public function test_a_supervisor_sees_the_request_and_the_reason_but_none_of_the_pay(): void
    {
        $this->ask(10);

        $response = $this->actingAs($this->login(20))->get(route('self-service.salary-advancements'));

        $response->assertOk()->assertSee('Waiting for my decision')->assertSee('Person 10')->assertSee('5,000.00')->assertSee('School fees', false);
        foreach (['Basic pay', 'Gross pay', '31,234.56', 'Other deductions'] as $pay) {
            $response->assertDontSee($pay, false);
        }
        // Someone who is not their supervisor sees no such table
        $this->actingAs($this->login(30))->get(route('self-service.salary-advancements'))->assertOk()->assertDontSee('Waiting for my decision');
    }

    public function test_the_supervisor_approves_or_rejects_from_the_page_and_only_their_own_people(): void
    {
        $first = $this->ask(10);
        $this->actingAs($this->login(20))->from('/x')->post(route('self-service.salary-advancements.approve', $first->token), ['note' => 'Fine'])->assertRedirect('/x')->assertSessionHas('success');
        $this->assertSame(SalaryAdvance::WITH_HR, $first->fresh()->status);

        $second = $this->ask(11);
        $this->actingAs($this->login(20))->from('/x')->post(route('self-service.salary-advancements.reject', $second->token), ['reason' => 'Not this month'])->assertSessionHas('success');
        $this->assertSame(SalaryAdvance::REJECTED, $second->fresh()->status);

        $third = $this->ask(11, 3000);
        $this->actingAs($this->login(30))->from('/x')->post(route('self-service.salary-advancements.approve', $third->token))->assertSessionHasErrors('advance');
        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $third->fresh()->status);
    }

    public function test_a_staff_member_can_cancel_their_own_request_and_nobody_elses(): void
    {
        $advance = $this->ask(10);

        $this->actingAs($this->login(11))->from('/x')->post(route('self-service.salary-advancements.cancel', $advance->token))->assertSessionHasErrors('advance');
        $this->actingAs($this->login(10))->from('/x')->post(route('self-service.salary-advancements.cancel', $advance->token))->assertSessionHas('success');
        $this->assertSame(SalaryAdvance::CANCELLED, $advance->fresh()->status);
    }

    public function test_a_link_that_is_not_ours_is_not_found(): void
    {
        $this->actingAs($this->login(20))->post(route('self-service.salary-advancements.approve', 'garbage'))->assertNotFound();
    }

    /* ------------------------------------------------------------ Salary Advances */

    public function test_the_payroll_page_is_for_hr_and_the_accountant_not_for_other_staff(): void
    {
        $advance = $this->ask(10);

        $this->actingAs($this->login(10))->get(route('salary-advances.index'))->assertForbidden();
        $this->actingAs($this->login(10))->get(route('salary-advances.show', $advance->token))->assertForbidden();
        $this->actingAs($this->login(20))->get(route('salary-advances.index'))->assertForbidden();

        foreach ([60, 70, 80] as $staffId) {
            $this->actingAs($this->login($staffId))->get(route('salary-advances.index'))->assertOk()->assertSee('Person 10')->assertSee('5,000.00');
        }
    }

    public function test_hr_sees_the_pay_figures_the_limit_was_worked_from_and_the_accountant_gets_the_payment_form_only_when_it_is_theirs(): void
    {
        $advance = $this->ask(10);

        // Still with the supervisor: HR can see it, and can approve before the supervisor only with an override
        $page = $this->actingAs($this->login(60))->get(route('salary-advances.show', $advance->token));
        $page->assertOk()->assertSee('Basic pay')->assertSee('31,234.56')->assertSee('id="hrApproveForm"', false)->assertSee('Supervisor step skipped');
        $this->actingAs($this->login(70))->get(route('salary-advances.show', $advance->token))->assertOk()->assertDontSee('id="payForm"', false)->assertDontSee('id="hrApproveForm"', false);

        $this->service()->supervisorApprove($advance, $this->login(20));
        $this->service()->hrApprove($advance->fresh(), $this->login(60));

        $this->actingAs($this->login(70))->get(route('salary-advances.show', $advance->token))->assertOk()->assertSee('id="payForm"', false)->assertDontSee('id="hrApproveForm"', false);
        $this->actingAs($this->login(60))->get(route('salary-advances.show', $advance->token))->assertOk()->assertDontSee('id="payForm"', false);
    }

    public function test_hr_approves_and_the_accountant_pays_through_the_buttons(): void
    {
        $advance = $this->ask(10, 5000);
        $this->service()->supervisorApprove($advance, $this->login(20));
        $token = $advance->token; // a new link is made each time one is asked for, so keep this one

        $this->actingAs($this->login(60))->post(route('salary-advances.hr-approve', $token), ['approved_amount' => '4000', 'note' => 'Only part is urgent'])
            ->assertRedirect(route('salary-advances.show', $token))->assertSessionHas('success');
        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $advance->fresh()->status);
        $this->assertSame(4000.0, $advance->fresh()->final_amount);

        $this->actingAs($this->login(60))->from('/x')->post(route('salary-advances.pay', $token), ['payment_date' => '2026-12-16', 'payment_reference' => 'REF-1'])->assertSessionHasErrors('advance');
        $this->actingAs($this->login(70))->post(route('salary-advances.pay', $token), ['payment_date' => '2026-12-16', 'payment_reference' => 'MPESA-1'])->assertSessionHas('success');

        $paid = $advance->fresh();
        $this->assertSame(SalaryAdvance::PAID, $paid->status);
        $deduction = ScheduledDeduction::findOrFail($paid->scheduled_deduction_id);
        $this->assertEquals(4000.0, (float) $deduction->monthly_amount);
        $this->actingAs($this->login(60))->get(route('salary-advances.show', $advance->token))->assertOk()->assertSee('MPESA-1')->assertSee('See the deduction');
    }

    public function test_the_overrides_tab_lists_them_with_who_and_why(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        $advance = $this->service()->apply(Staff::find(10), ['amount' => 5000, 'reason' => 'Burial', 'emergency' => true, 'emergency_reason' => 'Family burial', 'declaration' => true], $this->login(10));
        $this->service()->supervisorApprove($advance, $this->login(20));
        $this->service()->hrApprove($advance->fresh(), $this->login(60), null, null, ['date' => 'Family burial, allowed early']);

        $this->actingAs($this->login(80))->get(route('salary-advances.index', ['tab' => 'overrides']))
            ->assertOk()->assertSee('Applied before the opening day of the month')->assertSee('Family burial, allowed early')->assertSee('User 60');
    }

    public function test_hr_enters_a_request_for_a_staff_member_and_it_is_their_own_step_to_approve_it_not_the_enterers(): void
    {
        $this->actingAs($this->login(60))->post(route('salary-advances.store'), ['staff_id' => 11, 'amount' => '4000', 'reason' => 'Rent', 'declaration' => '1'])->assertSessionHasErrors('reason');
        $this->actingAs($this->login(10))->post(route('salary-advances.store'), ['staff_id' => 11, 'amount' => '4000', 'reason' => 'Rent money', 'declaration' => '1'])->assertForbidden();

        $this->actingAs($this->login(60))->post(route('salary-advances.store'), ['staff_id' => 11, 'amount' => '4000', 'reason' => 'Rent money', 'declaration' => '1'])->assertSessionHas('success');
        $advance = SalaryAdvance::firstOrFail();
        $this->assertSame(11, (int) $advance->staff_id);
        $this->assertSame(1060, (int) $advance->applied_by);
        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $advance->status);
    }

    public function test_the_settings_can_be_changed_by_hr_and_seen_but_not_changed_by_the_accountant(): void
    {
        $this->actingAs($this->login(60))->post(route('salary-advances.settings'), [
            'open_day' => '20', 'deduction_percent' => '60', 'max_percent' => '', 'emergencies_enabled' => '1',
        ])->assertRedirect(route('salary-advances.index', ['tab' => 'settings']))->assertSessionHas('success');

        $this->assertSame(20, SalaryAdvanceSetting::openDay());
        $this->assertSame(60.0, SalaryAdvanceSetting::deductionPercent());
        $this->assertNull(SalaryAdvanceSetting::maxPercentOfBasic());
        $this->assertTrue(SalaryAdvanceSetting::emergenciesEnabled());
        $this->assertFalse(SalaryAdvanceSetting::probationEligible(), 'an unticked box is off');

        $this->actingAs($this->login(60))->from('/x')->post(route('salary-advances.settings'), ['open_day' => '31'])->assertSessionHasErrors('open_day');
        $this->actingAs($this->login(70))->post(route('salary-advances.settings'), ['open_day' => '10'])->assertForbidden();
        $this->actingAs($this->login(70))->get(route('salary-advances.index', ['tab' => 'settings']))->assertOk()->assertSee('You can see these settings but not change them');
        $this->assertSame(20, SalaryAdvanceSetting::openDay());
    }

    public function test_the_staff_dropdown_for_entering_a_request_is_searchable_by_name_or_staff_number(): void
    {
        $page = $this->actingAs($this->login(60))->get(route('salary-advances.index'))->assertOk();

        // Each choice carries the name and the staff number, which is what the search matches on
        $page->assertSee('Person 10 (E-10)', false)->assertSee('Search by name or staff number', false);
        $page->assertSee('jQuery("#staff_id").select2(', false)->assertSee('dropdownParent: $modal', false);
        // Someone who cannot enter requests is not given the dialog or its script
        $this->actingAs($this->login(70))->get(route('salary-advances.index'))->assertOk()->assertDontSee('select2(', false)->assertDontSee('id="applyForModal"', false);
    }

    public function test_a_refused_request_from_the_dialog_comes_back_with_the_reason_and_what_was_typed(): void
    {
        $page = $this->actingAs($this->login(60))->from(route('salary-advances.index'))->followingRedirects()->post(route('salary-advances.store'), [
            'staff_id' => 10, 'amount' => '99999', 'reason' => 'Holiday trip', 'declaration' => '1',
        ]);

        $page->assertOk()->assertSee('id="applyForErrors"', false)->assertSee('The most that can be given for this month', false);
        $page->assertSee('value="99999"', false)->assertSee('Holiday trip', false)->assertSee('$modal.modal("show");', false);
        $this->assertSame(0, SalaryAdvance::count());

        // A normal visit does not reopen it
        $this->actingAs($this->login(60))->get(route('salary-advances.index'))->assertOk()->assertDontSee('$modal.modal("show");', false)->assertDontSee('id="applyForErrors"', false);
    }

    public function test_the_open_requests_list_can_be_filtered(): void
    {
        $open = $this->ask(10, 5000);
        $rejected = $this->ask(11, 3000);
        $this->service()->supervisorReject($rejected, $this->login(20), 'Not this month');

        // The staff number in the table (the dropdown for entering a request lists everyone, so the name alone proves nothing)
        $row = fn (int $staffId) => 'text-muted">E-' . $staffId . '</div>';

        $this->actingAs($this->login(60))->get(route('salary-advances.index'))->assertOk()->assertSee($row(10), false)->assertDontSee($row(11), false);
        $this->actingAs($this->login(60))->get(route('salary-advances.index', ['status' => 'rejected']))->assertOk()->assertSee($row(11), false)->assertDontSee($row(10), false);
        $this->actingAs($this->login(60))->get(route('salary-advances.index', ['status' => 'all', 'month' => '2026-12']))->assertOk()->assertSee($row(10), false)->assertSee($row(11), false);
        $this->actingAs($this->login(60))->get(route('salary-advances.index', ['status' => 'all', 'month' => '2026-11']))->assertOk()->assertDontSee($row(10), false);
    }
}
