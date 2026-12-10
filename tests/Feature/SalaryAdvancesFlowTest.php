<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\SalaryAdvance;
use App\Models\SalaryAdvanceSetting;
use App\Models\ScheduledDeduction;
use App\Models\Staff;
use App\Services\ProbationReviews;
use App\Services\ScheduledDeductions;
use App\Services\SalaryAdvances\SalaryAdvances;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\BuildsSalaryAdvanceTables;
use Tests\TestCase;

/**
 * Salary advances, slice 2 and 3: a request goes from the staff member to their supervisor (or reliever), HR and the accountant, the rules an
 * emergency can override, who may do what, and the one-month deduction payroll takes once it is paid.
 */
class SalaryAdvancesFlowTest extends TestCase
{
    use BuildsSalaryAdvanceTables;

    private SalaryAdvances $service;

    private object $limits;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
        $this->buildSalaryAdvanceTables();
        $this->limits = $this->fakeLimits();
        $this->service = app(SalaryAdvances::class);
    }

    private function apply(int $staffId = 10, float $amount = 5000, array $extra = []): SalaryAdvance
    {
        return $this->service->apply(Staff::findOrFail($staffId), array_merge(['amount' => $amount, 'reason' => 'School fees', 'declaration' => true], $extra), $this->login($staffId));
    }

    /** A request that has been through the supervisor and HR and now waits for the accountant. */
    private function approved(int $staffId = 10, float $amount = 5000): SalaryAdvance
    {
        $advance = $this->apply($staffId, $amount);
        $this->service->supervisorApprove($advance, $this->login(20));

        return $this->service->hrApprove($advance->fresh(), $this->login(60));
    }

    private function assertInvalid(callable $do, string $key, string $contains = ''): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors(), json_encode($e->errors()));
            if ($contains !== '') {
                $this->assertStringContainsString($contains, implode(' ', $e->errors()[$key]));
            }

            return;
        }
        $this->fail("Expected a validation error on {$key}");
    }

    private function events(SalaryAdvance $advance): array
    {
        return $advance->events()->pluck('event')->all();
    }

    private function bells(int $userId, ?string $type = null): int
    {
        return Notification::where('notifiable_id', $userId)->when($type, fn ($q) => $q->where('type', $type))->count();
    }

    /* ------------------------------------------------------------------ applying */

    public function test_a_request_within_the_limit_goes_to_the_supervisor_and_rings_their_bell(): void
    {
        $advance = $this->apply();

        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $advance->status);
        $this->assertSame('2026-12-01', $advance->payroll_month->toDateString());
        $this->assertSame(self::PERIOD, (int) $advance->period_id);
        $this->assertSame([], $advance->needs_overrides);
        $this->assertSame(['requested'], $this->events($advance));
        $this->assertNotNull($advance->declaration_at);
        $this->assertSame(1, $this->bells(1020, 'SalaryAdvanceRequested'), 'the supervisor');
        $this->assertSame(1, $this->bells(1010, 'SalaryAdvanceRequested'), 'the staff member');
        $this->assertSame(0, $this->bells(1060), 'HR is not told yet');
    }

    public function test_a_request_from_someone_with_no_supervisor_starts_with_hr(): void
    {
        $advance = $this->apply(30); // the zone manager has nobody above

        $this->assertSame(SalaryAdvance::WITH_HR, $advance->status);
        $this->assertSame(1, $this->bells(1060, 'SalaryAdvanceRequested'));
        $this->assertSame(1, $this->bells(1080, 'SalaryAdvanceRequested'));
        $this->assertSame(0, $this->bells(1070), 'the accountant waits');
    }

    public function test_a_reason_and_the_declaration_are_needed(): void
    {
        $this->assertInvalid(fn () => $this->apply(10, 5000, ['reason' => 'no']), 'reason');
        $this->assertInvalid(fn () => $this->apply(10, 5000, ['declaration' => false]), 'declaration');
        $this->assertSame(0, SalaryAdvance::count());
    }

    public function test_the_amount_cannot_pass_the_largest_the_limits_allow(): void
    {
        // 30,000 basic, 4,000 of other deductions: the half rule makes 13,000 the most, for everyone, emergency or not
        $this->assertInvalid(fn () => $this->apply(10, 13000.01, ['emergency' => true, 'emergency_reason' => 'Hospital bill']), 'amount', 'The most that can be given for this month is KES 13,000.00');
        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $this->apply(10, 13000)->status);
    }

    public function test_before_the_opening_day_it_takes_an_emergency_and_a_reason_and_alerts_the_people_who_can_override(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));

        $this->assertInvalid(fn () => $this->apply(), 'emergency', 'Applied before the opening day of the month');
        $this->assertInvalid(fn () => $this->apply(10, 5000, ['emergency' => true]), 'emergency_reason');

        $advance = $this->apply(10, 5000, ['emergency' => true, 'emergency_reason' => 'Burial costs']);
        $this->assertTrue($advance->is_emergency);
        $this->assertSame(['date'], $advance->needs_overrides);
        foreach ([1060, 1080, 1090] as $hr) {
            $this->assertSame(1, $this->bells($hr, 'SalaryAdvanceEmergency'), "login $hr");
        }
        $this->assertSame(0, $this->bells(1070), 'the accountant is not told');
    }

    public function test_emergencies_can_be_switched_off_and_the_opening_day_changed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        (require database_path('migrations/2026_12_09_100000_create_salary_advance_tables.php'))->up(); // tables exist already: a no-op
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::EMERGENCIES, false);
        $this->assertInvalid(fn () => $this->apply(10, 5000, ['emergency' => true, 'emergency_reason' => 'Burial costs']), 'amount', 'emergency advances are switched off');

        SalaryAdvanceSetting::put(SalaryAdvanceSetting::EMERGENCIES, true);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::OPEN_DAY, 8);
        $this->assertSame([], $this->apply()->needs_overrides, 'the 10th is after the 8th, so nothing needs overriding');
    }

    public function test_above_the_company_limit_but_inside_the_legal_limit_needs_an_emergency(): void
    {
        $this->limits->gross = 40000;
        $this->limits->basic = 20000;
        $this->limits->deductions = 6000; // company rule 13,333.33 - 6,000 = 7,333.33; legal half rule 17,000

        $this->assertInvalid(fn () => $this->apply(10, 10000), 'emergency', 'Above the company limit');
        $advance = $this->apply(10, 10000, ['emergency' => true, 'emergency_reason' => 'Hospital bill']);
        $this->assertSame(['company_limit'], $advance->needs_overrides);

        $this->assertInvalid(fn () => $this->apply(11, 17000.01, ['emergency' => true, 'emergency_reason' => 'Hospital bill']), 'amount', 'The most that can be given');
    }

    public function test_a_second_advance_in_the_month_needs_an_emergency_and_the_first_counts_against_the_limit(): void
    {
        $first = $this->apply(10, 5000);

        $this->assertInvalid(fn () => $this->apply(10, 3000), 'emergency', 'A second advance in the same payroll month');
        $second = $this->apply(10, 3000, ['emergency' => true, 'emergency_reason' => 'Rent is due']);
        $this->assertSame(['second_advance'], $second->needs_overrides);
        $this->assertSame(5000.0, end($this->limits->pending), 'the first advance, still moving, was counted as a deduction');

        // A rejected or cancelled request does not count as the month's advance
        $this->service->supervisorReject($first, $this->login(20), 'Not now');
        $this->service->supervisorReject($second, $this->login(20), 'Not now');
        $this->assertSame([], $this->apply(10, 3000)->needs_overrides);
    }

    public function test_after_payroll_was_run_it_takes_an_emergency_but_a_reversed_run_does_not_count(): void
    {
        DB::table('payroll_runs')->insert(['period_id' => self::PERIOD, 'status' => 'draft']);

        $this->assertInvalid(fn () => $this->apply(), 'emergency', 'After payroll was processed');
        $this->assertSame(['after_payroll'], $this->apply(10, 5000, ['emergency' => true, 'emergency_reason' => 'Rent due today'])->needs_overrides);

        DB::table('payroll_runs')->update(['status' => 'reversed']);
        $this->assertSame([], $this->apply(11, 5000)->needs_overrides);
    }

    public function test_it_is_blocked_when_the_month_is_not_open_or_the_person_cannot_be_paid(): void
    {
        $this->limits->noContract = true;
        $this->assertInvalid(fn () => $this->apply(), 'amount', 'No contract covers December 2026');
        $this->limits->noContract = false;

        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 2]);
        $this->assertInvalid(fn () => $this->apply(11), 'amount', 'Only current staff');

        DB::table('sys_hr_payroll_periods')->delete();
        $this->assertInvalid(fn () => $this->apply(10), 'amount', 'is not open yet');
    }

    public function test_staff_on_probation_cannot_ask_unless_hr_allows_it(): void
    {
        $probation = Mockery::mock(ProbationReviews::class);
        $probation->shouldReceive('forStaff')->with(10)->andReturn(['state' => ['stage' => 'upcoming']]);
        $probation->shouldReceive('forStaff')->with(11)->andReturn(['state' => ['stage' => ProbationReviews::STAGE_CONFIRMED]]);
        $probation->shouldReceive('forStaff')->with(20)->andReturn(null);
        $this->app->instance(ProbationReviews::class, $probation);

        $this->assertInvalid(fn () => $this->apply(10), 'amount', 'still on probation');
        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $this->apply(11)->status, 'confirmed');
        $this->assertSame(SalaryAdvance::WITH_HR, $this->apply(20)->status, 'no probation recorded');

        SalaryAdvanceSetting::put(SalaryAdvanceSetting::PROBATION, true);
        $this->assertSame(SalaryAdvance::WITH_SUPERVISOR, $this->apply(10)->status);
    }

    /* ---------------------------------------------------- supervisor and reliever */

    public function test_only_the_supervisor_decides_the_first_step_and_never_on_their_own_request(): void
    {
        $advance = $this->apply();

        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(30)), 'advance', 'waiting for the staff member');
        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(10)), 'advance', 'your own request');
        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(60)), 'advance', 'waiting for the staff member');

        $approved = $this->service->supervisorApprove($advance, $this->login(20), 'Fine');
        $this->assertSame(SalaryAdvance::WITH_HR, $approved->status);
        $this->assertSame(1020, (int) $approved->supervisor_by);
        $this->assertSame(['requested', 'supervisor_approved'], $this->events($approved));
        $this->assertSame(1, $this->bells(1060, 'SalaryAdvanceWith_hr'), 'HR is told now');
        $this->assertSame(0, $this->bells(1070), 'the accountant still waits');
    }

    public function test_the_reliever_decides_while_the_supervisor_is_on_approved_leave(): void
    {
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 20, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'current_status_id' => 5, 'handover_staff_id' => 11]);
        $advance = $this->apply(10);

        $this->assertSame(1, $this->bells(1011, 'SalaryAdvanceRequested'), 'the reliever is told');
        $this->assertSame(0, $this->bells(1020, 'SalaryAdvanceRequested'), 'the supervisor is away');
        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(20)), 'advance', 'reliever');

        $approved = $this->service->supervisorApprove($advance, $this->login(11), 'Covering for the supervisor');
        $this->assertSame(['requested', 'reliever_approved'], $this->events($approved));
        $this->assertSame(SalaryAdvance::WITH_HR, $approved->status);
    }

    public function test_leave_that_is_not_approved_or_has_ended_does_not_make_a_reliever(): void
    {
        DB::table('sys_hr_leave_requests')->insert([
            ['staff_id' => 20, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'current_status_id' => 1, 'handover_staff_id' => 11], // not approved
            ['staff_id' => 20, 'start_date' => '2026-12-01', 'end_date' => '2026-12-05', 'current_status_id' => 5, 'handover_staff_id' => 11], // over
        ]);
        $advance = $this->apply(10);

        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(11)), 'advance');
        $this->assertSame(SalaryAdvance::WITH_HR, $this->service->supervisorApprove($advance, $this->login(20))->status);
    }

    public function test_when_the_reliever_is_the_requester_nobody_can_decide_the_first_step_so_hr_approves_directly_with_an_override(): void
    {
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 20, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'current_status_id' => 5, 'handover_staff_id' => 11]);
        $advance = $this->apply(11); // the reliever asks for an advance themselves

        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(20)), 'advance');
        $this->assertInvalid(fn () => $this->service->supervisorApprove($advance, $this->login(11)), 'advance', 'your own request');

        $this->assertInvalid(fn () => $this->service->hrApprove($advance, $this->login(60)), 'overrides.supervisor', 'Supervisor step skipped');
        $approved = $this->service->hrApprove($advance, $this->login(60), null, null, ['supervisor' => 'Supervisor on leave and no reliever is free']);

        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $approved->status);
        $this->assertSame(['supervisor'], $approved->overrides()->pluck('rule')->all());
        $this->assertContains('hr_approved_directly', $this->events($approved));
    }

    /* ---------------------------------------------------------------------- HR */

    public function test_hr_approves_the_amount_asked_and_the_accountant_is_told(): void
    {
        $advance = $this->apply();
        $this->service->supervisorApprove($advance, $this->login(20));

        $approved = $this->service->hrApprove($advance->fresh(), $this->login(60), null, 'Looks fine');

        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $approved->status);
        $this->assertSame(1060, (int) $approved->hr_by);
        $this->assertNull($approved->approved_amount);
        $this->assertSame(5000.0, $approved->final_amount);
        $this->assertSame(1, $this->bells(1070, 'SalaryAdvanceWith_accountant'));
        $this->assertSame(1, $this->bells(1010, 'SalaryAdvanceWith_accountant'), 'the staff member hears it was approved');
    }

    public function test_hr_can_lower_the_amount_but_not_raise_it_and_must_say_why(): void
    {
        $advance = $this->apply(10, 5000);
        $this->service->supervisorApprove($advance, $this->login(20));
        $advance = $advance->fresh();

        $this->assertInvalid(fn () => $this->service->hrApprove($advance, $this->login(60), 6000), 'approved_amount');
        $this->assertInvalid(fn () => $this->service->hrApprove($advance, $this->login(60), 3000), 'note', 'Say why the amount is lowered');

        $approved = $this->service->hrApprove($advance, $this->login(60), 3000, 'Only part is urgent');
        $this->assertSame(3000.0, $approved->final_amount);
        $this->assertSame(5000.0, (float) $approved->amount, 'what was asked is kept');
        $this->assertContains('amount_lowered', $this->events($approved));
    }

    public function test_every_rule_the_request_breaks_needs_an_override_with_a_reason_from_someone_who_may(): void
    {
        $this->limits->gross = 40000;
        $this->limits->basic = 20000;
        $this->limits->deductions = 6000;
        $advance = $this->apply(10, 10000, ['emergency' => true, 'emergency_reason' => 'Hospital bill']);
        $this->service->supervisorApprove($advance, $this->login(20));
        $advance = $advance->fresh();

        $this->assertInvalid(fn () => $this->service->hrApprove($advance, $this->login(60)), 'overrides.company_limit', 'Above the company limit');

        // HR without the override permission cannot approve it at all
        DB::table('cb_roles')->insert(['id' => 9, 'name' => 'hr_junior']);
        DB::table('cb_permission_role')->insert(['permission_id' => 3, 'role_id' => 9]);
        DB::table('josya_users')->insert(['id' => 1099, 'name' => 'Junior HR']);
        DB::table('cb_role_user')->insert(['role_id' => 9, 'user_id' => 1099, 'user_type' => \App\Models\User::class]);
        $this->assertInvalid(fn () => $this->service->hrApprove($advance, \App\Models\User::find(1099), null, null, ['company_limit' => 'Hospital bill']), 'advance', 'only a person allowed to override');

        $approved = $this->service->hrApprove($advance, $this->login(60), null, null, ['company_limit' => 'Hospital bill, within the legal limit']);
        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $approved->status);
        $override = $approved->overrides()->first();
        $this->assertSame('company_limit', $override->rule);
        $this->assertSame('Hospital bill, within the legal limit', $override->reason);
        $this->assertSame(1060, (int) $override->granted_by);
        $this->assertContains('override_granted', $this->events($approved));
    }

    public function test_lowering_the_amount_inside_the_company_limit_needs_no_override(): void
    {
        $this->limits->gross = 40000;
        $this->limits->basic = 20000;
        $this->limits->deductions = 6000;
        $advance = $this->apply(10, 10000, ['emergency' => true, 'emergency_reason' => 'Hospital bill']);
        $this->service->supervisorApprove($advance, $this->login(20));

        $approved = $this->service->hrApprove($advance->fresh(), $this->login(60), 7000, 'Within the usual limit');

        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $approved->status);
        $this->assertSame(0, $approved->overrides()->count());
    }

    public function test_the_date_override_recorded_at_the_start_still_needs_hr_to_grant_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
        $advance = $this->apply(10, 5000, ['emergency' => true, 'emergency_reason' => 'Burial costs']);
        $this->service->supervisorApprove($advance, $this->login(20));
        $this->travelTo(CarbonImmutable::parse('2026-12-17 09:00:00')); // it is past the 15th by the time HR looks

        $this->assertInvalid(fn () => $this->service->hrApprove($advance->fresh(), $this->login(60)), 'overrides.date');
        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $this->service->hrApprove($advance->fresh(), $this->login(60), null, null, ['date' => 'Burial costs, family emergency'])->status);
    }

    public function test_nobody_decides_their_own_request_or_two_steps_of_it(): void
    {
        $own = $this->apply(60); // an HR manager asks; no supervisor, so HR is first
        $this->assertSame(SalaryAdvance::WITH_HR, $own->status);
        $this->assertInvalid(fn () => $this->service->hrApprove($own, $this->login(60)), 'advance', 'your own request');
        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $this->service->hrApprove($own, $this->login(80))->status, 'a Director can');

        $advance = $this->apply(10);
        $advance->update(['supervisor_by' => 1060]); // the same person already did the supervisor step
        $this->assertInvalid(fn () => $this->service->hrApprove($advance->fresh(), $this->login(60)), 'advance', 'different people');

        $entered = $this->service->apply(Staff::find(11), ['amount' => 4000, 'reason' => 'Rent money', 'declaration' => true], $this->login(60)); // HR entered it
        $entered->update(['status' => SalaryAdvance::WITH_HR]);
        $this->assertInvalid(fn () => $this->service->hrApprove($entered->fresh(), $this->login(60)), 'advance', 'cannot also approve');
    }

    public function test_hr_can_approve_before_the_supervisor_only_with_the_override_permission(): void
    {
        $advance = $this->apply(10);

        DB::table('cb_roles')->insert(['id' => 9, 'name' => 'hr_junior']);
        DB::table('cb_permission_role')->insert(['permission_id' => 3, 'role_id' => 9]);
        DB::table('josya_users')->insert(['id' => 1099, 'name' => 'Junior HR']);
        DB::table('cb_role_user')->insert(['role_id' => 9, 'user_id' => 1099, 'user_type' => \App\Models\User::class]);
        $this->assertInvalid(fn () => $this->service->hrApprove($advance, \App\Models\User::find(1099)), 'advance', 'a person who may override');

        $this->assertInvalid(fn () => $this->service->hrApprove($advance, $this->login(60)), 'overrides.supervisor');
        $this->assertSame(SalaryAdvance::WITH_ACCOUNTANT, $this->service->hrApprove($advance, $this->login(60), null, null, ['supervisor' => 'Supervisor unreachable today'])->status);
    }

    public function test_an_override_can_also_be_given_on_its_own(): void
    {
        $advance = $this->approved();

        $this->assertInvalid(fn () => $this->service->grantOverride($advance, $this->login(70), 'after_payroll', 'Payroll was run'), 'advance', 'permission');
        $this->assertInvalid(fn () => $this->service->grantOverride($advance, $this->login(60), 'supervisor', 'Skipped'), 'advance', 'cannot be overridden here');
        $this->assertInvalid(fn () => $this->service->grantOverride($advance, $this->login(60), 'after_payroll', 'no'), 'overrides.after_payroll');

        $this->service->grantOverride($advance, $this->login(60), 'after_payroll', 'Payroll was run, recover next month');
        $this->assertSame(['after_payroll'], $advance->overrides()->pluck('rule')->all());
    }

    /* --------------------------------------------------------- payment and payroll */

    public function test_paying_makes_the_one_month_deduction_payroll_takes(): void
    {
        $advance = $this->approved(10, 5000);

        $paid = $this->service->pay($advance->fresh(), $this->login(70), '2026-12-16', 'MPESA-QX12345');

        $this->assertSame(SalaryAdvance::PAID, $paid->status);
        $this->assertSame('2026-12-01', $paid->recover_month->toDateString());
        $this->assertSame(1070, (int) $paid->paid_by);
        $this->assertSame('MPESA-QX12345', $paid->payment_reference);
        $this->assertSame(1, $this->bells(1010, 'SalaryAdvancePaid'));

        $deduction = ScheduledDeduction::findOrFail($paid->scheduled_deduction_id);
        $this->assertSame(ScheduledDeduction::ACTIVE, $deduction->status, 'active at once: the declaration stands as consent');
        $this->assertSame(10, (int) $deduction->staff_id);
        $this->assertEquals(5000.0, (float) $deduction->monthly_amount);
        $this->assertSame(1, (int) $deduction->months);
        $this->assertSame('2026-12-01', $deduction->start_month->toDateString());
        $this->assertNotNull($deduction->consent_at);
        $this->assertTrue((bool) DB::table('sys_hr_deduction_types')->where('id', $deduction->type_id)->value('is_company_loan'), 'a company loan, so the half rule applies in payroll');

        // Payroll takes it in December, as a company loan, and clears it when the run is approved
        $due = app(ScheduledDeductions::class)->dueFor(10, '2026-12-31');
        $this->assertCount(1, $due);
        $this->assertSame(5000.0, $due[0]['amount']);
        $this->assertSame('salary_advance', $due[0]['kind']);
        $this->assertSame([], app(ScheduledDeductions::class)->dueFor(10, '2026-11-30'), 'not before its month');

        app(ScheduledDeductions::class)->recordTaken($deduction->id, 5000.0, self::PERIOD, '2026-12-01');
        $this->assertSame(ScheduledDeduction::COMPLETED, $deduction->fresh()->status);
    }

    public function test_hr_and_the_accountant_must_be_different_people_and_the_details_are_needed(): void
    {
        DB::table('cb_permission_role')->insert(['permission_id' => 4, 'role_id' => self::ROLE_DIRECTORS]); // a Director may also pay
        $advance = $this->apply(10);
        $this->service->supervisorApprove($advance, $this->login(20));
        $this->service->hrApprove($advance->fresh(), $this->login(80));

        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(80), '2026-12-16', 'REF-1'), 'advance', 'different people');
        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(60), '2026-12-16', 'REF-1'), 'advance', 'permission');
        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(70), '2026-12-16', 'x'), 'payment_reference');
        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(70), '2026-12-30', 'REF-1'), 'payment_date', 'future');
        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(70), 'not a date', 'REF-1'), 'payment_date');
        $this->assertSame(0, ScheduledDeduction::count(), 'nothing was made');
    }

    public function test_paying_after_payroll_was_run_needs_the_override_and_recovers_from_the_next_month(): void
    {
        $advance = $this->approved(10, 5000);
        DB::table('payroll_runs')->insert(['period_id' => self::PERIOD, 'status' => 'approved']); // payroll ran while it waited

        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(70), '2026-12-16', 'REF-1'), 'advance', 'After payroll was processed');

        $this->service->grantOverride($advance->fresh(), $this->login(60), 'after_payroll', 'Payroll was run before it was paid');
        $paid = $this->service->pay($advance->fresh(), $this->login(70), '2026-12-16', 'REF-1');

        $this->assertSame('2027-01-01', $paid->recover_month->toDateString());
        $this->assertSame('2027-01-01', ScheduledDeduction::findOrFail($paid->scheduled_deduction_id)->start_month->toDateString());
        $this->assertSame([], app(ScheduledDeductions::class)->dueFor(10, '2026-12-31'), 'not in the run that already happened');
        $this->assertCount(1, app(ScheduledDeductions::class)->dueFor(10, '2027-01-31'));
    }

    public function test_the_limit_is_checked_again_when_it_is_paid(): void
    {
        $advance = $this->approved(10, 12000);
        $this->limits->deductions = 12000; // other deductions grew in the meantime: now only 9,000 fits under the half rule

        $this->assertInvalid(fn () => $this->service->pay($advance->fresh(), $this->login(70), '2026-12-16', 'REF-1'), 'advance', 'The most that can be given');
    }

    public function test_two_requests_in_one_month_do_not_block_each_other_at_payment(): void
    {
        $first = $this->apply(10, 5000);
        $second = $this->apply(10, 3000, ['emergency' => true, 'emergency_reason' => 'Rent is due']);
        foreach ([$first, $second] as $advance) {
            $this->service->supervisorApprove($advance, $this->login(20));
        }
        $this->service->hrApprove($first->fresh(), $this->login(60));
        $this->service->hrApprove($second->fresh(), $this->login(60), null, null, ['second_advance' => 'Rent is due']);

        // The first, paid first, does not need an override just because a later request exists
        $this->assertSame(SalaryAdvance::PAID, $this->service->pay($first->fresh(), $this->login(70), '2026-12-16', 'REF-1')->status);
        $this->assertSame(SalaryAdvance::PAID, $this->service->pay($second->fresh(), $this->login(70), '2026-12-16', 'REF-2')->status);
        $this->assertSame(2, ScheduledDeduction::count());
    }

    /* ------------------------------------------------------------ cancel and reject */

    public function test_a_request_can_be_cancelled_until_hr_approves_it(): void
    {
        $advance = $this->apply();
        $this->assertInvalid(fn () => $this->service->cancel($advance, $this->login(11)), 'advance', 'cannot cancel');

        $cancelled = $this->service->cancel($advance, $this->login(10));
        $this->assertSame(SalaryAdvance::CANCELLED, $cancelled->status);
        $this->assertNotNull($cancelled->cancelled_at);

        $approved = $this->approved(11, 4000);
        $this->assertInvalid(fn () => $this->service->cancel($approved, $this->login(11)), 'advance', 'before HR has approved');
    }

    public function test_each_step_can_reject_with_a_reason_and_the_staff_member_is_told(): void
    {
        $atSupervisor = $this->apply(10);
        $this->assertInvalid(fn () => $this->service->supervisorReject($atSupervisor, $this->login(20), 'no'), 'reason');
        $this->assertSame(SalaryAdvance::REJECTED, $this->service->supervisorReject($atSupervisor, $this->login(20), 'Not this month')->status);
        $this->assertSame('supervisor', $atSupervisor->fresh()->rejected_stage);

        $atHr = $this->apply(11);
        $this->service->supervisorApprove($atHr, $this->login(20));
        $this->assertSame('hr', $this->service->hrReject($atHr->fresh(), $this->login(60), 'Over what policy allows')->rejected_stage);

        $atAccountant = $this->approved(10, 3000); // the first request was rejected, so it no longer counts for the month
        $this->assertSame('accountant', $this->service->payReject($atAccountant->fresh(), $this->login(70), 'Cash not available')->rejected_stage);

        $this->assertSame(2, $this->bells(1010, 'SalaryAdvanceRejected'), 'rejected by the supervisor, then by the accountant');
        $this->assertSame(1, $this->bells(1011, 'SalaryAdvanceRejected'));
    }

    public function test_someone_else_having_acted_first_is_reported_and_nothing_is_done_twice(): void
    {
        $advance = $this->apply();
        $stale = SalaryAdvance::find($advance->id);
        $this->service->supervisorApprove($advance, $this->login(20));

        $this->assertInvalid(fn () => $this->service->supervisorApprove($stale, $this->login(20)), 'advance');
        $this->assertSame(['requested', 'supervisor_approved'], $this->events($advance));
    }

    /* ------------------------------------------------------------------ inboxes */

    public function test_each_person_is_shown_only_the_requests_waiting_for_them(): void
    {
        $advance = $this->apply(10);

        $this->assertSame([$advance->id], $this->service->waitingFor($this->login(20))->pluck('id')->all());
        $this->assertSame([], $this->service->waitingFor($this->login(11))->pluck('id')->all());
        $this->assertSame([], $this->service->waitingFor($this->login(10))->pluck('id')->all());
        $this->assertSame([], $this->service->waitingFor($this->login(60))->pluck('id')->all(), 'HR waits for the supervisor');

        $this->service->supervisorApprove($advance, $this->login(20));
        $this->assertSame([], $this->service->waitingFor($this->login(20))->pluck('id')->all());
        $this->assertSame([$advance->id], $this->service->waitingFor($this->login(60))->pluck('id')->all());
        $this->assertSame([], $this->service->waitingFor($this->login(70))->pluck('id')->all());

        $this->service->hrApprove($advance->fresh(), $this->login(60));
        $this->assertSame([], $this->service->waitingFor($this->login(60))->pluck('id')->all());
        $this->assertSame([$advance->id], $this->service->waitingFor($this->login(70))->pluck('id')->all());
    }
}
