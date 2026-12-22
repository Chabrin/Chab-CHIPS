<?php

namespace Tests\Feature;

use App\Services\Risk\RiskFinance;
use App\Services\Risk\RiskMetricDefinitions;
use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use App\Services\Risk\RiskTargets;
use App\Services\Risk\Workforce;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRiskTables;
use Tests\TestCase;

/**
 * The scorecard (HR METRICS document): each formula as HR wrote it, worked out on a small company whose answers can be checked by hand, the
 * judging of a figure against its numbers, and the rule that a figure that cannot be worked out is "Needs data" and never 0%.
 *
 * The company, on 25 November 2026, looking at the year to date (1 Jan to 25 Nov: 329 days, so a part-year rate is multiplied by 365/329):
 *   A Property Mgmt, HR manager, hired 2020          employed          B Property Mgmt, hired 2021          employed
 *   C Accounting,   hired 2019                       employed          D Accounting,   hired 1 Feb 2026     employed (a hire in the period)
 *   E Property Mgmt, hired 1 Mar 2026, left 15 May 2026 (recorded)     F Accounting, hired 2018, left 31 Jul 2026 (recorded)
 *   G Property Mgmt, hired 2017, Terminated, no exit date, last payslip Dec 2025 (estimated end 31 Dec 2025)     H Terminated, nothing to estimate from
 * Headcount: 4 at the start (A B C F), 4 at the end (A B C D), average 4. Departures in the period: E and F. Hires: D and E.
 */
class RiskMetricsTest extends TestCase
{
    use BuildsRiskTables;

    private const FACTOR = 365 / 329;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRiskTables();
        $this->clock('2026-11-25 09:00:00');
        config(['risk.team_minimum_headcount' => 1]);

        $this->addStaff(['id' => 1, 'full_names' => 'ALICE A', 'staff_number' => '001', 'hire_date' => '2020-01-01', 'department_id' => 1, 'position_id' => 5]);
        $this->addStaff(['id' => 2, 'full_names' => 'BOB B', 'staff_number' => '002', 'hire_date' => '2021-06-01', 'department_id' => 1]);
        $this->addStaff(['id' => 3, 'full_names' => 'CAROL C', 'staff_number' => '003', 'hire_date' => '2019-03-01', 'department_id' => 2]);
        $this->addStaff(['id' => 4, 'full_names' => 'DAN D', 'staff_number' => '004', 'hire_date' => '2026-02-01', 'department_id' => 2]);
        $this->addStaff(['id' => 5, 'full_names' => 'EVE E', 'staff_number' => '005', 'hire_date' => '2026-03-01', 'department_id' => 1, 'current_status_id' => 3]);
        $this->addStaff(['id' => 6, 'full_names' => 'FRED F', 'staff_number' => '006', 'hire_date' => '2018-01-01', 'department_id' => 2, 'current_status_id' => 3]);
        $this->addStaff(['id' => 7, 'full_names' => 'GINA G', 'staff_number' => '007', 'hire_date' => '2017-01-01', 'department_id' => 1, 'current_status_id' => 3]);
        $this->addStaff(['id' => 8, 'full_names' => 'HARRY H', 'staff_number' => '008', 'hire_date' => '2015-01-01', 'department_id' => 1, 'current_status_id' => 3]);
        DB::table('sys_staff')->where('id', 5)->update(['exit_date' => '2026-05-15']);
        DB::table('sys_staff')->where('id', 6)->update(['exit_date' => '2026-07-31']);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 7, 'period' => '2025-12-01', 'total_earnings' => 80000]);

        foreach ([1 => 100000, 2 => 60000, 3 => 90000, 4 => 50000] as $staff => $basic) {
            $this->addContract($staff, $basic);
            DB::table('sys_hr_payroll_summary')->insert(['staff_id' => $staff, 'period' => '2026-10-01', 'total_earnings' => $basic]);
        }

        $this->fakePerformanceFigures([
            1 => ['scheduled_days' => 250.0, 'normal_hours' => 2250.0, 'has_attendance' => true, 'absent_days' => 5.0, 'worked_hours' => 2400.0, 'leave_allocated' => 21.0, 'leave_taken' => 20.0],
            2 => ['scheduled_days' => 250.0, 'normal_hours' => 2250.0, 'has_attendance' => true, 'absent_days' => 20.0, 'worked_hours' => 2000.0, 'leave_allocated' => 21.0, 'leave_taken' => 10.0],
            3 => ['scheduled_days' => 250.0, 'normal_hours' => 2250.0, 'has_attendance' => false, 'absent_days' => 0.0, 'worked_hours' => 0.0, 'leave_allocated' => 21.0, 'leave_taken' => 21.0],
            4 => ['scheduled_days' => 250.0, 'normal_hours' => 2250.0, 'has_attendance' => false, 'absent_days' => 0.0, 'worked_hours' => 0.0, 'leave_allocated' => 21.0, 'leave_taken' => 0.0],
        ]);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        parent::tearDown();
    }

    private function card(?RiskPeriod $period = null): array
    {
        return app(RiskMetrics::class)->scorecard($period ?? RiskPeriod::yearToDate())['metrics'];
    }

    private function finance(string $month = '2026-10', array $over = []): void
    {
        app(RiskFinance::class)->save($month, $over + [
            'gross_revenue' => 3000000, 'total_operating_expenses' => 2000000, 'hr_operating_expenses' => 20000, 'health_insurance_premiums' => 10000, 'wiba_premiums' => 5000,
            'employees_covered' => 4, 'training_costs' => 15000, 'training_benefits' => 45000, 'recruitment_internal' => 40000, 'recruitment_external' => 20000,
        ], 101);
    }

    // ── the period ──────────────────────────────────────────────────────

    public function test_the_period_opens_on_the_calendar_year_to_date_and_never_goes_past_today(): void
    {
        $ytd = RiskPeriod::fromInput([]);

        $this->assertSame(['2026-01-01', '2026-11-25'], [$ytd->from->toDateString(), $ytd->to->toDateString()]);
        $this->assertSame(329, $ytd->days());
        $this->assertEqualsWithDelta(self::FACTOR, $ytd->annualFactor(), 0.00001);
        $this->assertSame('2025-12-31', RiskPeriod::fromInput(['period' => 'last_year'])->to->toDateString());
        $future = RiskPeriod::fromInput(['period' => 'custom', 'from' => '2026-10-01', 'to' => '2027-03-31']);
        $this->assertSame('2026-11-25', $future->to->toDateString(), 'cut at today');
    }

    #[DataProvider('presets')]
    public function test_the_presets(string $preset, string $from, string $to): void
    {
        $period = RiskPeriod::fromInput(['period' => $preset]);

        $this->assertSame([$from, $to], [$period->from->toDateString(), $period->to->toDateString()]);
    }

    public static function presets(): array
    {
        return [
            'year to date' => ['ytd', '2026-01-01', '2026-11-25'],
            'last month' => ['last_month', '2026-10-01', '2026-10-31'],
            'this quarter' => ['this_quarter', '2026-10-01', '2026-11-25'],
            'last quarter' => ['last_quarter', '2026-07-01', '2026-09-30'],
            'last year' => ['last_year', '2025-01-01', '2025-12-31'],
            'rubbish falls back to year to date' => ['whatever', '2026-01-01', '2026-11-25'],
        ];
    }

    public function test_custom_dates_are_read_and_a_backwards_range_falls_back(): void
    {
        $custom = RiskPeriod::fromInput(['period' => 'custom', 'from' => '2025-03-01', 'to' => '2025-03-31']);
        $this->assertSame('2025-03', $custom->monthKey());
        $this->assertSame(['period' => 'custom', 'from' => '2025-03-01', 'to' => '2025-03-31'], $custom->query());
        $this->assertSame(1.0, RiskPeriod::fromInput(['period' => 'custom', 'from' => '2025-01-01', 'to' => '2025-12-31'])->annualFactor(), 'a year or more is not scaled');
        $this->assertSame('2026-01-01', RiskPeriod::fromInput(['period' => 'custom', 'from' => '2025-05-01', 'to' => '2025-04-01'])->from->toDateString());
        $this->assertSame('2026-01-01', RiskPeriod::fromInput(['period' => 'custom', 'from' => 'nonsense', 'to' => 'nonsense'])->from->toDateString());
        $this->assertNull(RiskPeriod::yearToDate()->monthKey());
    }

    // ── judging a figure ────────────────────────────────────────────────

    #[DataProvider('judgments')]
    public function test_a_figure_is_judged_as_the_document_words_it(string $key, float $value, string $expected): void
    {
        $definition = RiskMetricDefinitions::get($key);

        $this->assertSame($expected, RiskTargets::status($definition['shape'], $value, app(RiskTargets::class)->defaults($key), CarbonImmutable::parse('2026-11-25')), "$key at $value");
    }

    public static function judgments(): array
    {
        return [
            'turnover 14.9 green' => ['turnover', 14.9, 'green'], 'turnover exactly 15 amber' => ['turnover', 15.0, 'amber'], 'turnover exactly 20 amber' => ['turnover', 20.0, 'amber'], 'turnover 20.1 red' => ['turnover', 20.1, 'red'],
            'retention 85.1 green' => ['retention', 85.1, 'green'], 'retention 85 amber' => ['retention', 85.0, 'amber'], 'retention 80 amber' => ['retention', 80.0, 'amber'], 'retention 79.9 red' => ['retention', 79.9, 'red'],
            'probation 9.9 green' => ['probation_failure', 9.9, 'green'], 'probation 15 amber' => ['probation_failure', 15.0, 'amber'], 'probation 15.1 red' => ['probation_failure', 15.1, 'red'],
            'early 11.9 green' => ['early_turnover', 11.9, 'green'], 'early 15.1 red' => ['early_turnover', 15.1, 'red'],
            'absence 2.9 green' => ['absenteeism', 2.9, 'green'], 'absence 5 amber' => ['absenteeism', 5.0, 'amber'], 'absence 5.1 red' => ['absenteeism', 5.1, 'red'],
            'overtime 4.9 green' => ['overtime_hours_pct', 4.9, 'green'], 'overtime 7 amber' => ['overtime_hours_pct', 7.0, 'amber'], 'overtime 10.1 red' => ['overtime_hours_pct', 10.1, 'red'],
            'overtime pay 7.9 green' => ['overtime_pay_pct', 7.9, 'green'], 'overtime pay 12.1 red' => ['overtime_pay_pct', 12.1, 'red'],
            'capacity 79.9 red' => ['capacity', 79.9, 'red'], 'capacity 80 green' => ['capacity', 80.0, 'green'], 'capacity 95 green' => ['capacity', 95.0, 'green'], 'capacity 95.1 red' => ['capacity', 95.1, 'red'],
            'hr ratio 1.0 green' => ['hr_ratio', 1.0, 'green'], 'hr ratio 1.5 green' => ['hr_ratio', 1.5, 'green'], 'hr ratio 0.9 amber' => ['hr_ratio', 0.9, 'amber'],
            'hr ratio 0.79 red' => ['hr_ratio', 0.79, 'red'], 'hr ratio 3 amber' => ['hr_ratio', 3.0, 'amber'],
            'tenure 3.1 green' => ['tenure', 3.1, 'green'], 'tenure 2.5 amber' => ['tenure', 2.5, 'amber'], 'tenure 1.9 red' => ['tenure', 1.9, 'red'],
            'hc-roi 1.5 green' => ['hc_roi', 1.5, 'green'], 'hc-roi 1.3 amber' => ['hc_roi', 1.3, 'amber'], 'hc-roi 1.19 red' => ['hc_roi', 1.19, 'red'],
            'training roi 21 green' => ['training_roi', 21.0, 'green'], 'training roi 10 amber' => ['training_roi', 10.0, 'amber'], 'training roi -5 red' => ['training_roi', -5.0, 'red'],
            'headcount change 9 green' => ['average_headcount', 9.0, 'green'], 'headcount change -11 red' => ['average_headcount', -11.0, 'red'], 'headcount change 10 green' => ['average_headcount', 10.0, 'green'],
            'liability 4.9 green' => ['leave_liability', 4.9, 'green'], 'liability 8 amber' => ['leave_liability', 8.0, 'amber'], 'liability 12.1 red' => ['leave_liability', 12.1, 'red'],
            'cost per hire 14 green' => ['cost_per_hire', 14.0, 'green'], 'cost per hire 17 amber' => ['cost_per_hire', 17.0, 'amber'], 'cost per hire 21 red' => ['cost_per_hire', 21.0, 'red'],
            'offer acceptance 86 green' => ['offer_acceptance', 86.0, 'green'], 'offer acceptance 74 red' => ['offer_acceptance', 74.0, 'red'],
            'satisfaction 81 green' => ['job_satisfaction', 81.0, 'green'], 'satisfaction 69 red' => ['job_satisfaction', 69.0, 'red'],
            'revenue per employee is not judged' => ['revenue_per_employee', 1000000.0, 'info'],
        ];
    }

    #[DataProvider('seasons')]
    public function test_annual_leave_is_judged_by_the_time_of_year(string $day, float $value, string $expected): void
    {
        $status = RiskTargets::status('season', $value, app(RiskTargets::class)->defaults('leave_utilisation'), CarbonImmutable::parse($day));

        $this->assertSame($expected, $status, "$value% on $day");
    }

    public static function seasons(): array
    {
        return [
            'over 100 is always red' => ['2026-03-01', 101.0, 'red'], 'early in the year there is no rule' => ['2026-06-15', 10.0, 'info'],
            'under 50 by the end of Sep is red' => ['2026-09-30', 49.0, 'red'], 'on target in October' => ['2026-10-15', 60.0, 'green'],
            'late November under 95 is amber' => ['2026-11-30', 90.0, 'amber'], 'late November at 95 is green' => ['2026-11-30', 95.0, 'green'],
            'December at 100 is green' => ['2026-12-10', 100.0, 'green'], 'before 30 Nov uses the Sep rule' => ['2026-11-29', 55.0, 'green'],
            // Missing the September floor must not turn milder once the November date arrives
            'nothing taken on 29 Nov is red' => ['2026-11-29', 0.0, 'red'], 'nothing taken on 30 Nov is still red' => ['2026-11-30', 0.0, 'red'],
            'nothing taken in December is still red' => ['2026-12-31', 0.0, 'red'], 'just under the floor after 30 Nov is red' => ['2026-12-01', 49.9, 'red'],
            'on the floor after 30 Nov is amber' => ['2026-11-30', 50.0, 'amber'], 'just under the target after 30 Nov is amber' => ['2026-12-15', 94.9, 'amber'],
            'under the floor before 30 Sep has no rule' => ['2026-09-29', 0.0, 'info'], 'over 100 in December is red' => ['2026-12-31', 100.5, 'red'],
        ];
    }

    // ── who was employed when ───────────────────────────────────────────

    public function test_each_leavers_end_date_is_the_recorded_one_else_the_last_payslip_else_the_contract_and_never_after_today(): void
    {
        $people = app(Workforce::class)->all();

        $this->assertSame(['2026-05-15', 'recorded'], [$people[5]['end']->toDateString(), $people[5]['end_source']]);
        $this->assertSame(['2025-12-31', 'last payslip'], [$people[7]['end']->toDateString(), $people[7]['end_source']], 'the end of the last payslip month');
        $this->assertNull($people[8]['end'], 'nothing to estimate from');
        $this->assertSame([8], app(Workforce::class)->unknownExits()->pluck('id')->all());

        // A contract that was meant to run on does not keep a Terminated person employed into the future
        $this->addStaff(['id' => 9, 'hire_date' => '2024-01-01', 'current_status_id' => 3]);
        $this->addContract(9, 50000, ['date_end' => '2027-06-30 00:00:00']);
        $capped = app(Workforce::class)->all()[9];
        $this->assertSame(['2026-11-25', 'contract end'], [$capped['end']->toDateString(), $capped['end_source']]);
    }

    public function test_the_hire_date_falls_back_to_the_first_contract_and_headcount_follows_the_dates(): void
    {
        $this->addStaff(['id' => 10, 'hire_date' => null, 'staff_number' => '010']);
        $this->addContract(10, 40000, ['date_start' => '2025-07-01 00:00:00']);
        $this->addStaff(['id' => 11, 'hire_date' => null, 'staff_number' => '011']);
        $work = app(Workforce::class);

        $this->assertSame(['2025-07-01', 'first contract'], [$work->all()[10]['start']->toDateString(), $work->all()[10]['start_source']]);
        $this->assertNull($work->all()[11]['start'], 'no hire date and no contract: not counted anywhere');
        $this->assertSame(5, $work->headcountOn(CarbonImmutable::parse('2026-11-25')), 'A B C D and the one hired from a contract');
        $this->assertSame(5, $work->headcountOn(CarbonImmutable::parse('2026-01-31')), 'A B C and F, and the one hired from a contract; D starts on 1 February');
    }

    // ── the formulas, checked by hand ───────────────────────────────────

    public function test_turnover_is_departures_over_average_headcount_annualised_and_a_team_over_its_limit_turns_it_red(): void
    {
        $turnover = $this->card()['turnover'];

        $this->assertEqualsWithDelta(50 * self::FACTOR, $turnover['value'], 0.0001, '2 departures / average headcount 4 = 50%, scaled to a year');
        $this->assertStringContainsString('annualised (50% in the period: 2 departures, average headcount 4)', $turnover['display']);
        $this->assertSame('red', $turnover['status']);
        $this->assertStringContainsString('Teams over the team limit', $turnover['note']);
        $this->assertStringContainsString('Property Management', $turnover['note']);
        $this->assertStringContainsString('Accounting & Finance', $turnover['note']);
        $this->assertStringContainsString('1 staff marked Terminated have no exit date at all', $turnover['note']);
    }

    public function test_a_period_of_a_year_or_more_is_not_scaled(): void
    {
        $turnover = $this->card(RiskPeriod::fromInput(['period' => 'custom', 'from' => '2025-01-01', 'to' => '2025-12-31']))['turnover'];

        $this->assertStringNotContainsString('annualised', $turnover['display']);
    }

    public function test_the_team_limit_can_ignore_very_small_teams_by_setting(): void
    {
        config(['risk.team_minimum_headcount' => 3]);

        $turnover = $this->card()['turnover'];

        $this->assertStringNotContainsString('Teams over', (string) $turnover['note']);
        $this->assertSame('red', $turnover['status'], 'the organisation figure (55%) is over 20% on its own');
    }

    public function test_retention_is_exactly_the_formula_as_written(): void
    {
        $retention = $this->card()['retention'];

        $this->assertEqualsWithDelta(50.0, $retention['value'], 0.0001, '(end headcount 4 − departures 2) ÷ start headcount 4 × 100');
        $this->assertSame('red', $retention['status']);
        $this->assertStringContainsString('can go over 100%', $retention['formula_note']);
    }

    public function test_retention_can_pass_100_because_the_formula_counts_new_hires_in_the_end_headcount(): void
    {
        // Two more hires in the period push the end headcount up: (6 − 2) / 4 = 100%; the document's formula, not changed
        $this->addStaff(['id' => 12, 'hire_date' => '2026-04-01']);
        $this->addStaff(['id' => 13, 'hire_date' => '2026-05-01']);

        $this->assertEqualsWithDelta(100.0, $this->card()['retention']['value'], 0.0001);
    }

    public function test_early_turnover_and_probation_failure_use_leavers_and_hires_in_the_period(): void
    {
        $card = $this->card();

        $this->assertEqualsWithDelta(50.0, $card['early_turnover']['value'], 0.0001, 'E left after 75 days: 1 of 2 hires');
        $this->assertEqualsWithDelta(50.0, $card['probation_failure']['value'], 0.0001, 'E left within 180 days of starting: 1 of 2 hires');
        $this->assertSame('red', $card['early_turnover']['status']);
        $this->assertSame('red', $card['probation_failure']['status']);
    }

    public function test_figures_that_need_hires_are_needs_data_when_nobody_was_hired(): void
    {
        $card = $this->card(RiskPeriod::fromInput(['period' => 'custom', 'from' => '2025-01-01', 'to' => '2025-06-30']));

        foreach (['early_turnover', 'probation_failure'] as $key) {
            $this->assertNull($card[$key]['value'], $key);
            $this->assertSame('grey', $card[$key]['status']);
            $this->assertSame('Needs data', $card[$key]['display']);
            $this->assertStringContainsString('No one was hired', $card[$key]['note']);
        }
    }

    public function test_tenure_averages_the_years_of_the_staff_employed_at_the_end(): void
    {
        $expected = collect(['2020-01-01', '2021-06-01', '2019-03-01', '2026-02-01'])->avg(fn ($start) => CarbonImmutable::parse($start)->diffInDays('2026-11-25') / 365);

        $tenure = $this->card()['tenure'];

        $this->assertEqualsWithDelta($expected, $tenure['value'], 0.0001);
        $this->assertSame('green', $tenure['status']);
        $this->assertStringContainsString('average of 4 staff', $tenure['display']);
    }

    public function test_average_headcount_is_the_mean_of_start_and_end_and_is_judged_on_the_monthly_change(): void
    {
        $headcount = $this->card()['average_headcount'];

        $this->assertSame(4.0, (float) $headcount['value']);
        $this->assertSame('green', $headcount['status'], 'no change between the end of September and the end of October');
        $this->assertStringContainsString('start 4, end 4', $headcount['display']);
        $this->assertStringContainsString('+0% (4 to 4)', $headcount['note']);

        // Two hires in October make 4 → 6 (+50%)
        $this->addStaff(['id' => 12, 'hire_date' => '2026-10-05']);
        $this->addStaff(['id' => 13, 'hire_date' => '2026-10-10']);
        $this->assertSame('red', $this->card()['average_headcount']['status']);
    }

    public function test_the_hr_ratio_is_hr_staff_per_hundred_employees(): void
    {
        $ratio = $this->card()['hr_ratio'];

        $this->assertEqualsWithDelta(25.0, $ratio['value'], 0.0001, '1 HR person of 4 employed');
        $this->assertStringContainsString('1 HR full-time equivalent per 100 of 4 employees', $ratio['display']);

        DB::table('sys_staff')->where('id', 1)->update(['position_id' => 6]);
        $none = $this->card()['hr_ratio'];
        $this->assertNull($none['value']);
        $this->assertStringContainsString('holds an HR position', $none['note']);
    }

    public function test_absenteeism_overtime_and_capacity_add_up_each_persons_raw_figures_for_staff_with_attendance(): void
    {
        $card = $this->card();

        $this->assertEqualsWithDelta(5.0, $card['absenteeism']['value'], 0.0001, '(5 + 20) absent of (250 + 250) scheduled days');
        $this->assertSame('amber', $card['absenteeism']['status'], 'exactly 5% is not over 5%');
        $this->assertEqualsWithDelta(150 / 4500 * 100, $card['overtime_hours_pct']['value'], 0.0001, 'only A worked over its normal hours, by 150');
        $this->assertSame('green', $card['overtime_hours_pct']['status']);
        $this->assertEqualsWithDelta(4400 / 4500 * 100, $card['capacity']['value'], 0.0001);
        $this->assertSame('red', $card['capacity']['status'], 'over 95%');
        $this->assertStringContainsString('Based on 2 of 4 staff', $card['absenteeism']['note'], 'C and D have no attendance records and are not counted');
        $this->assertSame(9000.0, (float) $card['normal_hours']['value']);
        $this->assertSame('info', $card['normal_hours']['status']);
    }

    public function test_without_any_attendance_the_attendance_figures_are_needs_data_not_zero(): void
    {
        $this->fakePerformanceFigures([]);

        $card = $this->card();

        foreach (['absenteeism', 'overtime_hours_pct', 'capacity'] as $key) {
            $this->assertNull($card[$key]['value'], $key);
            $this->assertSame('grey', $card[$key]['status']);
            $this->assertStringContainsString('No attendance records', $card[$key]['note']);
        }
    }

    public function test_leave_utilisation_is_days_taken_over_days_allocated(): void
    {
        $leave = $this->card()['leave_utilisation'];

        $this->assertEqualsWithDelta(51 / 84 * 100, $leave['value'], 0.0001, '(20 + 10 + 21 + 0) of 4 × 21 days');
        $this->assertSame('green', $leave['status'], 'late November: over the September floor of 50%');
    }

    public function test_leave_liability_is_unused_days_times_the_daily_rate_as_a_share_of_annual_payroll(): void
    {
        $liability = $this->card()['leave_liability'];

        $unused = (1 * 100000 + 11 * 60000 + 0 + 21 * 50000) / 30;
        $this->assertEqualsWithDelta($unused / (300000 * 12) * 100, $liability['value'], 0.0001);
        $this->assertStringContainsString('KES 60,333', $liability['display']);
        $this->assertSame('green', $liability['status']);
        $this->assertStringContainsString('30 days in the month', $liability['note']);
    }

    // ── money: payroll and the finance inputs ───────────────────────────

    public function test_the_money_figures_are_needs_data_until_the_finance_figures_are_entered(): void
    {
        $card = $this->card();

        foreach (['revenue_per_employee', 'hc_roi', 'training_spend', 'training_roi', 'health_cost', 'cost_per_hire'] as $key) {
            $this->assertNull($card[$key]['value'], $key);
            $this->assertSame('grey', $card[$key]['status'], $key);
            $this->assertStringContainsString('Finance Inputs', $card[$key]['note'], $key);
        }
    }

    public function test_with_finance_figures_the_money_formulas_work_as_written(): void
    {
        $this->finance();

        $card = $this->card();

        $this->assertEqualsWithDelta(750000, $card['revenue_per_employee']['value'], 0.01, 'revenue 3,000,000 ÷ average headcount 4');
        // Human capital expenses: payroll 300,000 + NITA (4 payslips × 50 = 200) + health 10,000 + WIBA 5,000 + training 15,000 = 330,200
        $this->assertEqualsWithDelta((3000000 - (2000000 - 330200)) / 330200, $card['hc_roi']['value'], 0.0001);
        $this->assertSame('green', $card['hc_roi']['status']);
        $this->assertEqualsWithDelta(15000 / 4 * self::FACTOR, $card['training_spend']['value'], 0.01);
        $this->assertEqualsWithDelta(200.0, $card['training_roi']['value'], 0.0001, '(45,000 − 15,000) ÷ 15,000 × 100');
        $this->assertSame('green', $card['training_roi']['status']);
        $this->assertEqualsWithDelta(15000 / 4 * self::FACTOR, $card['health_cost']['value'], 0.01, '(10,000 + 5,000) ÷ 4 employees covered, annualised');
        $this->assertEqualsWithDelta((100000 + 20000) / 4 * self::FACTOR, $card['hr_cost_per_employee']['value'], 0.01, 'HR payroll 100,000 + HR expenses 20,000 over the average headcount, annualised');
        $this->assertSame('info', $card['revenue_per_employee']['status']);
    }

    /** One return the Returns module recorded: commission in the month it covers. */
    private function returnOf(string $month, float $commission, array $over = []): void
    {
        [$year, $number] = array_map('intval', explode('-', $month));
        DB::table('cb_returns_summary')->insert($over + ['return_type' => 'MAINRETURN', 'year' => $year, 'month' => $number, 'commission_amount' => $commission, 'paid_status' => 1, 'approved_status' => 1]);
    }

    public function test_income_is_the_commission_the_returns_module_records_without_master_returns_or_unapproved_ones(): void
    {
        $this->returnOf('2026-10', 400000);                                                        // paid and approved
        $this->returnOf('2026-10', 100000, ['paid_status' => 0]);                                  // approved, not paid yet: counts
        $this->returnOf('2026-10', 900000, ['return_type' => 'MASTERRETURN']);                     // repeats the returns merged into it: left out
        $this->returnOf('2026-10', 50000, ['paid_status' => 0, 'approved_status' => 0]);           // still pending: left out
        $this->returnOf('2026-10', 10000, ['return_type' => 'MINIRETURN']);                        // counts
        $this->returnOf('2025-10', 777000);                                                        // outside the period

        $card = $this->card();

        $this->assertEqualsWithDelta(510000 / 4, $card['revenue_per_employee']['value'], 0.01, 'income 510,000 over an average headcount of 4: nothing was typed');
        $this->assertStringContainsString('commission on approved and paid returns from the Returns module (master returns left out).', $card['revenue_per_employee']['note']);
    }

    public function test_a_figure_typed_for_a_month_replaces_the_commission_of_that_month_only(): void
    {
        $this->returnOf('2026-09', 300000);
        $this->returnOf('2026-10', 500000);
        $this->finance('2026-10', ['gross_revenue' => 800000]);

        $card = $this->card();

        $this->assertEqualsWithDelta((800000 + 300000) / 4, $card['revenue_per_employee']['value'], 0.01, 'October as typed, September from returns');
        $this->assertStringContainsString('except for 1 month(s) where a figure was typed under Finance Inputs instead', $card['revenue_per_employee']['note']);
    }

    public function test_human_capital_expenses_add_the_employers_statutory_costs_from_payroll(): void
    {
        DB::table('sys_hr_payroll_summary')->where('period', '2026-10-01')->update(['nssf' => 2160, 'housing_levy' => 1500]); // each of the 4 payslips
        $this->returnOf('2026-10', 3000000);
        app(RiskFinance::class)->save('2026-10', ['total_operating_expenses' => 2000000], 101);

        $card = $this->card();

        // payroll 300,000 + employer NSSF 8,640 + employer Housing Levy 6,000 + NITA 200 = 314,840
        $this->assertEqualsWithDelta((3000000 - (2000000 - 314840)) / 314840, $card['hc_roi']['value'], 0.0001);
        $this->assertStringContainsString('gross pay KES 300,000 + employer NSSF KES 8,640 + employer Housing Levy KES 6,000 + NITA KES 200 (all from payroll)', $card['hc_roi']['note']);
    }

    public function test_the_nita_levy_is_a_setting(): void
    {
        config(['risk.nita_per_employee_month' => 0]);
        $this->returnOf('2026-10', 3000000);
        app(RiskFinance::class)->save('2026-10', ['total_operating_expenses' => 2000000], 101);

        $this->assertEqualsWithDelta((3000000 - (2000000 - 300000)) / 300000, $this->card()['hc_roi']['value'], 0.0001);
    }

    public function test_a_total_typed_for_human_capital_expenses_replaces_the_system_total(): void
    {
        $this->returnOf('2026-10', 3000000);
        app(RiskFinance::class)->save('2026-10', ['total_operating_expenses' => 2000000, 'human_capital_expenses' => 400000], 101);

        $card = $this->card();

        $this->assertEqualsWithDelta((3000000 - (2000000 - 400000)) / 400000, $card['hc_roi']['value'], 0.0001);
        $this->assertStringContainsString('Human capital expenses are the figure typed under Finance Inputs.', $card['hc_roi']['note']);
    }

    public function test_figures_the_system_cannot_supply_say_why_they_are_needed(): void
    {
        $this->returnOf('2026-10', 3000000); // income and payroll are there; everything typed is not

        $card = $this->card();

        $this->assertSame('Needs data', $card['hc_roi']['display']);
        $this->assertStringContainsString('does not record the company\'s expenses', $card['hc_roi']['note']);
        $this->assertStringContainsString('no insurance policy or premium is recorded anywhere in the system', $card['health_cost']['note']);
        $this->assertStringContainsString('training sessions are recorded, but what each one cost is not', $card['training_spend']['note']);
        $this->assertStringContainsString('The benefit is a judgement', $card['training_roi']['note']);
        $this->assertSame('Needs data', $card['training_roi']['display'], 'stays Needs data until the benefit is typed');
        $this->assertStringContainsString('the system has no recruitment record', $card['cost_per_hire']['note']);
        $this->assertNotSame('Needs data', $card['revenue_per_employee']['display'], 'but income needs nothing typed');
    }

    public function test_without_commission_or_a_typed_figure_income_needs_data_and_says_where_it_looked(): void
    {
        $revenue = $this->card()['revenue_per_employee'];

        $this->assertSame('Needs data', $revenue['display']);
        $this->assertStringContainsString('The Returns module has recorded no commission for these months, and no income is typed under Finance Inputs.', $revenue['note']);
    }

    public function test_cost_per_hire_is_judged_as_a_share_of_the_new_hires_annual_salary(): void
    {
        $this->finance();

        $cost = $this->card()['cost_per_hire'];

        // (40,000 + 20,000) ÷ 2 hires = 30,000 each; D's annual salary is 600,000 (E has no contract): 5%
        $this->assertEqualsWithDelta(5.0, $cost['value'], 0.0001);
        $this->assertSame('green', $cost['status']);
        $this->assertStringContainsString('KES 30,000 per hire, 2 hires', $cost['display']);
        $this->assertStringContainsString('1 of the 2 new hires have no contract salary', $cost['note']);
    }

    /** A payroll element: an earning paid to the people whose contract holds it, unless told otherwise. */
    private function element(array $over = []): int
    {
        return DB::table('sys_hr_payroll_elements')->insertGetId($over + ['element_type' => '2', 'current_status_id' => 5, 'formula_id' => 1, 'amount' => 0, 'recurrence' => 'recurring', 'applies_to' => 'specific']);
    }

    private function onContract(int $contractId, int $elementId, float $amount, array $over = []): void
    {
        DB::table('sys_hr_employee_contracts_279_repeat')->insert($over + ['parent_id' => $contractId, 'element_id' => $elementId, 'amount' => $amount, 'frequency' => 'monthly']);
    }

    public function test_cost_per_hire_compares_with_gross_salary_not_basic(): void
    {
        $this->finance();
        $contract = (int) DB::table('sys_hr_employee_contracts')->where('staff_id', 4)->value('id'); // D: basic 50,000

        $this->onContract($contract, $this->element(), 10000);                                          // monthly earning: counted
        $this->onContract($contract, $this->element(['element_type' => '1']), 5000);                     // deduction: not pay
        $this->onContract($contract, $this->element(), 99000, ['frequency' => 'once', 'once_month' => '2026-10-01']); // once only: left out
        $this->onContract($contract, $this->element(['recurrence' => 'one_time']), 88000);               // one-off item: left out
        $own = $this->element(['applies_to' => 'all', 'amount' => 7000]);
        $this->onContract($contract, $own, 2000);                                                       // own amount replaces the all-staff one
        $this->element(['applies_to' => 'all', 'amount' => 1000]);                                      // fixed, all staff
        $this->element(['applies_to' => 'all', 'formula_id' => 2, 'amount' => 10]);                     // 10% of basic = 5,000
        $this->element(['applies_to' => 'all', 'formula_id' => 3, 'amount' => 10]);                     // 10% of the 68,000 above = 6,800
        $leftOut = $this->element(['applies_to' => 'all', 'amount' => 44000]);
        DB::table('contract_element_exclusions')->insert(['contract_id' => $contract, 'element_id' => $leftOut, 'reason' => 'Not paid']);
        $this->element(['applies_to' => 'all', 'amount' => 33000, 'current_status_id' => 1]);           // not approved
        $this->element(['applies_to' => 'all', 'amount' => 22000, 'element_type' => '1']);              // all-staff deduction

        $cost = $this->card()['cost_per_hire'];

        // 50,000 + 10,000 + 2,000 + 1,000 + 5,000 + 6,800 = 74,800 a month = 897,600 a year; 30,000 per hire
        $this->assertEqualsWithDelta(30000 / 897600 * 100, $cost['value'], 0.0001);
        $this->assertStringContainsString('of gross annual salary', $cost['display']);
        $this->assertStringContainsString('average gross salary KES 897,600 a year', $cost['display']);
        $this->assertStringContainsString('Gross salary is', $cost['note']);
    }

    public function test_cost_per_hire_needs_data_when_no_new_hire_has_a_salary(): void
    {
        $this->finance();
        DB::table('sys_hr_employee_contracts')->where('staff_id', 4)->update(['basic_salary' => 0]);

        $cost = $this->card()['cost_per_hire'];

        $this->assertNull($cost['value']);
        $this->assertSame('grey', $cost['status']);
        $this->assertStringContainsString('no contract salary', $cost['note']);
    }

    public function test_the_human_capital_expenses_figure_entered_wins_over_the_payroll_one(): void
    {
        $this->finance('2026-10', ['human_capital_expenses' => 1000000]);

        $this->assertEqualsWithDelta((3000000 - (2000000 - 1000000)) / 1000000, $this->card()['hc_roi']['value'], 0.0001);
    }

    public function test_months_outside_the_period_are_not_counted(): void
    {
        $this->finance('2025-10');

        $card = $this->card();

        $this->assertNull($card['revenue_per_employee']['value'], 'the figures are for October 2025, not this year');
    }

    public function test_the_document_has_no_data_for_these_so_they_are_needs_data_with_the_reason(): void
    {
        $card = $this->card();

        foreach (['time_to_hire' => 'a recruitment log', 'offer_acceptance' => 'a recruitment log', 'job_satisfaction' => 'a survey tool', 'overtime_pay_pct' => 'overtime pay line'] as $key => $reason) {
            $this->assertNull($card[$key]['value'], $key);
            $this->assertSame('grey', $card[$key]['status']);
            $this->assertStringContainsString($reason, $card[$key]['note'], $key);
        }
    }

    // ── the scorecard as a whole ────────────────────────────────────────

    public function test_every_metric_of_the_document_is_on_the_scorecard_with_its_formula_and_targets(): void
    {
        $card = $this->card();

        $this->assertSame(array_keys(RiskMetricDefinitions::all()), array_keys($card));
        $this->assertCount(25, $card);
        foreach ($card as $key => $metric) {
            $this->assertNotSame('', $metric['formula'], $key);
            $this->assertNotSame('', $metric['target_text'], $key);
            $this->assertContains($metric['status'], ['green', 'amber', 'red', 'info', 'grey'], $key);
            $this->assertArrayHasKey($metric['group'], RiskMetricDefinitions::GROUPS);
        }
        $this->assertSame('Total number of departures during the period ÷ Average headcount during the period × 100', $card['turnover']['formula']);
        $this->assertSame('(Headcount at end of the period − Number of departures in the period) ÷ Headcount at start of period × 100', $card['retention']['formula']);
        $this->assertSame('green under 15%, red over 20%, red when any team is over 25%', $card['turnover']['target_now']);
    }

    public function test_employee_normal_work_hours_is_shown_exactly_as_the_document_sets_it_and_is_not_judged(): void
    {
        $card = $this->card();
        $metric = $card['employee_normal_hours'];

        $this->assertSame('Employee Normal Work Hours', $metric['name']);
        $this->assertSame('52 hours per week spread across 6 working days; 226 hours per month spread across 4 weeks; 2,711 hours per year spread across 52 weeks', $metric['formula']);
        $this->assertSame('52 h a week (226 h a month, 2,711 h a year)', $metric['display']);
        $this->assertSame('info', $metric['status']);
        $this->assertSame('not judged: no target number', $metric['target_now']);
        // The document lists it just before the organisation's total
        $keys = array_keys($card);
        $this->assertSame(array_search('normal_hours', $keys) - 1, array_search('employee_normal_hours', $keys));
    }

    public function test_every_metric_has_a_question_and_a_one_line_answer_in_everyday_words(): void
    {
        $card = $this->card();

        $this->assertSame(array_keys(RiskMetricDefinitions::all()), array_keys(RiskMetricDefinitions::PLAIN), 'no metric is without its plain words and none is left over');
        foreach ($card as $key => $metric) {
            $this->assertStringEndsWith('?', $metric['question'], $key);
            $this->assertNotSame($metric['name'], $metric['question'], "$key must not fall back to the technical name");
            $this->assertStringEndsWith('.', $metric['plain'], $key);
            $this->assertLessThanOrEqual(110, mb_strlen($metric['plain']), "$key: keep it to one short line");
        }
        $this->assertSame('Are people leaving too fast?', $card['turnover']['question']);
    }

    public function test_the_counts_add_up_to_the_metrics(): void
    {
        $counts = RiskMetrics::counts($this->card());

        $this->assertSame(25, array_sum($counts));
        $this->assertGreaterThan(0, $counts['red']);
        $this->assertGreaterThan(0, $counts['grey']);
    }

    public function test_changed_targets_are_used_and_marked(): void
    {
        app(RiskTargets::class)->save('tenure', ['green_low' => 6, 'red_low' => 5.5], 101);

        $tenure = $this->card()['tenure'];

        $this->assertSame('red', $tenure['status'], 'about 5.2 years is now under the red limit of 5.5');
        $this->assertTrue($tenure['custom_target']);
        $this->assertSame('green over 6 years, red under 5.5 years', $tenure['target_now']);
    }

    public function test_the_readiness_panel_says_what_is_missing(): void
    {
        $this->addStaff(['id' => 12, 'hire_date' => null, 'staff_number' => '012']);
        $card = app(RiskMetrics::class)->scorecard(RiskPeriod::yearToDate());
        $byLabel = collect($card['readiness'])->keyBy('label');

        $this->assertStringContainsString('1 staff who have not left have no hire date', $byLabel['Hire dates']['detail']);
        $this->assertStringContainsString('4 staff marked Terminated: 2 with a recorded exit date, 1 estimated', $byLabel['Exit dates']['detail']);
        $this->assertStringContainsString('1 with none', $byLabel['Exit dates']['detail']);
        $this->assertStringContainsString('2 of 4 staff have attendance records', $byLabel['Daily attendance']['detail']);
        $this->assertSame('ok', $byLabel['HR staff']['level']);
        $this->assertSame('warning', $byLabel['Finance inputs']['level']);
    }

    // ── the data behind a figure and the saved months ───────────────────

    public function test_the_drill_down_lists_the_people_behind_turnover_with_where_each_date_came_from(): void
    {
        $detail = app(RiskMetrics::class)->detail('turnover', RiskPeriod::yearToDate());

        $this->assertSame('Employee Turnover Rate', $detail['title']);
        $this->assertSame(['EVE E', 'FRED F'], array_map(fn ($row) => $row[0], $detail['rows']));
        $this->assertContains('recorded', array_column($detail['rows'], 4));
        $this->assertSame(['Staff member', 'Staff number', 'Department', 'Left on', 'Date from'], $detail['columns']);
    }

    public function test_the_drill_down_lists_everyone_for_the_attendance_and_leave_figures_and_none_for_the_others(): void
    {
        $metrics = app(RiskMetrics::class);

        $this->assertCount(4, $metrics->detail('absenteeism', RiskPeriod::yearToDate())['rows']);
        $this->assertCount(4, $metrics->detail('leave_utilisation', RiskPeriod::yearToDate())['rows']);
        $liability = $metrics->detail('leave_liability', RiskPeriod::yearToDate());
        $this->assertSame('35,000', collect($liability['rows'])->firstWhere(0, 'DAN D')[4]);
        $this->assertNull($metrics->detail('hc_roi', RiskPeriod::yearToDate()), 'no list behind it');
        $this->assertNull($metrics->detail('not-a-metric', RiskPeriod::yearToDate()));
    }

    public function test_a_month_is_saved_once_and_read_back_as_it_was(): void
    {
        $metrics = app(RiskMetrics::class);
        $this->assertFalse($metrics->hasSnapshot('2026-10'));

        $this->assertSame(25, $metrics->snapshot('2026-10'));

        $this->assertTrue($metrics->hasSnapshot('2026-10'));
        $saved = $metrics->snapshotOf('2026-10');
        $this->assertCount(25, $saved);
        $this->assertSame('grey', $saved['hc_roi']->status);
        $this->assertSame('Needs data', json_decode($saved['hc_roi']->detail, true)['display']);

        // Running it again for the same month does not add rows
        $metrics->snapshot('2026-10');
        $this->assertSame(25, DB::table('risk_metric_snapshots')->where('period', '2026-10')->count());
    }
}
