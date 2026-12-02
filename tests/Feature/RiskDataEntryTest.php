<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Services\Risk\ExitDates;
use App\Services\Risk\RiskFinance;
use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use App\Services\Risk\RiskTargets;
use App\Services\Risk\Workforce;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRiskTables;
use Tests\TestCase;

/**
 * What HR and the Directors enter on Risk and Compliance: the targets (with their history), the monthly finance figures and the exit dates, and
 * the two commands that use them: the exit date backfill and the daily alert.
 */
class RiskDataEntryTest extends TestCase
{
    use BuildsRiskTables;

    private const HR = 101;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRiskTables();
        $this->clock('2026-11-25 09:00:00');
        $this->fakePerformanceFigures([]);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        parent::tearDown();
    }

    private function error(callable $work, string $field): string
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), json_encode($exception->errors()));

            return $exception->errors()[$field][0];
        }
        $this->fail('Expected a validation error on ' . $field);
    }

    // ── the targets ─────────────────────────────────────────────────────

    public function test_a_metric_uses_the_documents_numbers_until_they_are_changed(): void
    {
        $targets = app(RiskTargets::class);

        $this->assertSame(['green_low' => null, 'green_high' => 15.0, 'red_low' => null, 'red_high' => 20.0, 'team_red_high' => 25.0], $targets->effective('turnover'));
        $this->assertFalse($targets->isCustom('turnover'));
        $this->assertSame('green under 15%, red over 20%, red when any team is over 25%', $targets->describe('turnover'));
    }

    public function test_changing_the_numbers_is_saved_judged_and_kept_in_the_history_with_who_made_it(): void
    {
        $targets = app(RiskTargets::class);

        $changed = $targets->save('turnover', ['green_high' => '12', 'red_high' => '18', 'team_red_high' => '30'], self::HR);

        $this->assertSame(3, $changed);
        $this->assertTrue($targets->isCustom('turnover'));
        $this->assertSame(['green_low' => null, 'green_high' => 12.0, 'red_low' => null, 'red_high' => 18.0, 'team_red_high' => 30.0], $targets->effective('turnover'));
        $history = $targets->history();
        $this->assertCount(3, $history);
        $this->assertSame('Hannah HR', $history[0]->user_name);
        $greenHigh = $history->firstWhere('field', 'green_high');
        $this->assertSame(['15', '12'], [$greenHigh->old_value, $greenHigh->new_value]);
        $this->assertEqualsCanonicalizing(['green_high', 'red_high', 'team_red_high'], $history->pluck('field')->all());
    }

    public function test_saving_the_same_numbers_changes_nothing_and_going_back_to_the_documents_numbers_removes_the_change(): void
    {
        $targets = app(RiskTargets::class);
        $this->assertSame(0, $targets->save('turnover', ['green_high' => '15', 'red_high' => '20', 'team_red_high' => '25'], self::HR));
        $this->assertFalse($targets->isCustom('turnover'));

        $targets->save('absenteeism', ['green_high' => '2', 'red_high' => '4'], self::HR);
        $this->assertTrue($targets->isCustom('absenteeism'));
        $this->assertSame(2, $targets->reset('absenteeism', self::HR));

        $this->assertFalse($targets->isCustom('absenteeism'));
        $this->assertSame(0, DB::table('risk_metric_targets')->count());
        $this->assertSame(4, DB::table('risk_target_changes')->count(), 'the change and the going back are both kept');
    }

    public function test_numbers_that_make_no_sense_are_refused(): void
    {
        $targets = app(RiskTargets::class);

        $this->assertStringContainsString('Enter a number', $this->error(fn () => $targets->save('turnover', ['green_high' => 'lots', 'red_high' => '20'], self::HR), 'green_high'));
        $this->assertStringContainsString('Enter a number', $this->error(fn () => $targets->save('turnover', ['green_high' => '-1', 'red_high' => '20'], self::HR), 'green_high'));
        $this->assertStringContainsString('cannot be lower than the green one', $this->error(fn () => $targets->save('turnover', ['green_high' => '30', 'red_high' => '20'], self::HR), 'red_high'));
        $this->assertStringContainsString('cannot be higher than the green one', $this->error(fn () => $targets->save('retention', ['green_low' => '80', 'red_low' => '85'], self::HR), 'red_low'));
        $this->assertStringContainsString('lower number to the higher', $this->error(fn () => $targets->save('hr_ratio', ['green_low' => '2', 'green_high' => '1', 'red_low' => '0.5'], self::HR), 'green_high'));
        $this->assertStringContainsString('September floor', $this->error(fn () => $targets->save('leave_utilisation', ['green_low' => '90', 'red_low' => '95', 'red_high' => '100'], self::HR), 'red_low'));
        $this->assertStringContainsString('no numbers to change', $this->error(fn () => $targets->save('revenue_per_employee', [], self::HR), 'metric'));
        $this->assertFalse($targets->isCustom('turnover'));
    }

    public function test_a_blank_number_means_no_limit(): void
    {
        $targets = app(RiskTargets::class);

        $targets->save('turnover', ['green_high' => '15', 'red_high' => '', 'team_red_high' => ''], self::HR);

        $this->assertNull($targets->effective('turnover')['red_high']);
        $this->assertSame('amber', RiskTargets::status('lower', 99.0, $targets->effective('turnover')), 'with no red limit nothing is red');
    }

    // ── the finance figures ─────────────────────────────────────────────

    public function test_a_month_of_finance_figures_is_saved_with_commas_blanks_and_a_count(): void
    {
        $finance = app(RiskFinance::class);

        $finance->save('2026-10', ['gross_revenue' => '12,500,000.50', 'training_costs' => '', 'employees_covered' => '80', 'notes' => ' from the accountant '], self::HR);

        $row = $finance->find('2026-10');
        $this->assertSame(12500000.5, (float) $row->gross_revenue);
        $this->assertNull($row->training_costs);
        $this->assertSame(80, (int) $row->employees_covered);
        $this->assertSame('from the accountant', $row->notes);
        $this->assertSame(self::HR, (int) $row->entered_by);
        $this->assertNull($finance->find('2026-09'));
    }

    public function test_saving_a_month_again_replaces_it_and_a_month_with_nothing_left_is_removed(): void
    {
        $finance = app(RiskFinance::class);
        $finance->save('2026-10', ['gross_revenue' => '100'], self::HR);
        $finance->save('2026-10', ['gross_revenue' => '250'], self::HR);

        $this->assertSame(1, DB::table('risk_finance_inputs')->count());
        $this->assertSame(250.0, (float) $finance->find('2026-10')->gross_revenue);

        $finance->save('2026-10', ['gross_revenue' => ''], self::HR);
        $this->assertSame(0, DB::table('risk_finance_inputs')->count());
    }

    public function test_finance_figures_that_are_not_amounts_or_a_future_month_are_refused(): void
    {
        $finance = app(RiskFinance::class);

        $this->assertStringContainsString('Enter an amount', $this->error(fn () => $finance->save('2026-10', ['gross_revenue' => 'lots'], self::HR), 'gross_revenue'));
        $this->assertStringContainsString('Enter an amount', $this->error(fn () => $finance->save('2026-10', ['training_costs' => '-5'], self::HR), 'training_costs'));
        $this->assertStringContainsString('whole number', $this->error(fn () => $finance->save('2026-10', ['gross_revenue' => '1', 'employees_covered' => '3.5'], self::HR), 'employees_covered'));
        $this->assertStringContainsString('cannot be in the future', $this->error(fn () => $finance->save('2027-01', ['gross_revenue' => '1'], self::HR), 'month'));
        $this->assertStringContainsString('Choose the month', $this->error(fn () => $finance->save('October', ['gross_revenue' => '1'], self::HR), 'month'));
        $this->assertSame(0, DB::table('risk_finance_inputs')->count());
    }

    public function test_the_months_of_a_period_are_found_and_summed(): void
    {
        $finance = app(RiskFinance::class);
        $finance->save('2026-09', ['gross_revenue' => '100', 'training_costs' => '10'], self::HR);
        $finance->save('2026-10', ['gross_revenue' => '200'], self::HR);
        $finance->save('2025-10', ['gross_revenue' => '999'], self::HR);

        $rows = $finance->forPeriod(RiskPeriod::yearToDate());

        $this->assertSame(['2026-09', '2026-10'], $rows->keys()->all());
        $this->assertSame(300.0, RiskFinance::sum($rows, 'gross_revenue'));
        $this->assertSame(10.0, RiskFinance::sum($rows, 'training_costs'));
        $this->assertNull(RiskFinance::sum($rows, 'wiba_premiums'), 'no month has it: null, not 0');
    }

    // ── exit dates ──────────────────────────────────────────────────────

    /** Four leavers: one with a recorded date, one estimated from a payslip, one from a contract, one with nothing. */
    private function leavers(): array
    {
        $recorded = $this->addStaff(['full_names' => 'RECORDED', 'hire_date' => '2019-01-01', 'current_status_id' => 3]);
        DB::table('sys_staff')->where('id', $recorded)->update(['exit_date' => '2026-02-28']);
        $payslip = $this->addStaff(['full_names' => 'PAYSLIP', 'hire_date' => '2018-01-01', 'current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => $payslip, 'period' => '2026-04-01', 'total_earnings' => 1]);
        $contract = $this->addStaff(['full_names' => 'CONTRACT', 'hire_date' => '2017-01-01', 'current_status_id' => 3]);
        $this->addContract($contract, 1, ['date_end' => '2026-06-30 00:00:00']);
        $nothing = $this->addStaff(['full_names' => 'NOTHING', 'hire_date' => '2016-01-01', 'current_status_id' => 3]);
        $this->addStaff(['full_names' => 'STILL HERE']);

        return compact('recorded', 'payslip', 'contract', 'nothing');
    }

    public function test_the_exit_dates_page_lists_by_what_is_known(): void
    {
        $this->leavers();
        $exits = app(ExitDates::class);

        $this->assertSame(['NOTHING', 'CONTRACT', 'PAYSLIP'], $exits->rows('needs_confirming')->pluck('name')->all(), 'no date first, then the most recent');
        $this->assertSame(['NOTHING'], $exits->rows('unknown')->pluck('name')->all());
        $this->assertSame(['RECORDED'], $exits->rows('recorded')->pluck('name')->all());
        $this->assertCount(4, $exits->rows('all'));
        $this->assertSame('last payslip', $exits->rows('needs_confirming')->firstWhere('name', 'PAYSLIP')['estimate_source']);
        $this->assertSame('2026-04-30', $exits->rows('needs_confirming')->firstWhere('name', 'PAYSLIP')['end']->toDateString());
    }

    public function test_typing_an_exit_date_records_it_as_confirmed_with_how_they_left(): void
    {
        $ids = $this->leavers();
        $exits = app(ExitDates::class);

        $count = $exits->save([
            $ids['nothing'] => ['exit_date' => '2025-12-31', 'exit_type' => 'resigned', 'exit_reason' => 'Moved abroad'],
            $ids['payslip'] => ['exit_date' => '', 'exit_type' => '', 'exit_reason' => ''],
        ], self::HR);

        $this->assertSame(1, $count, 'a row with nothing typed is skipped');
        $saved = DB::table('sys_staff')->find($ids['nothing']);
        $this->assertSame(['2025-12-31', 'resigned', 'Moved abroad', 0], [substr($saved->exit_date, 0, 10), $saved->exit_type, $saved->exit_reason, (int) $saved->exit_date_estimated]);
        $this->assertSame('recorded', app(Workforce::class)->all()[$ids['nothing']]['end_source']);
        $this->assertSame([], $exits->rows('unknown')->pluck('name')->all());
    }

    public function test_exit_dates_that_make_no_sense_are_refused_and_nothing_is_saved(): void
    {
        $ids = $this->leavers();
        $still = DB::table('sys_staff')->where('full_names', 'STILL HERE')->value('id');
        $exits = app(ExitDates::class);
        $try = fn (array $row, int $id) => $this->error(fn () => $exits->save([$id => $row], self::HR), "rows.{$id}." . (isset($row['exit_type']) && $row['exit_type'] === 'flew' ? 'exit_type' : 'exit_date'));

        $this->assertStringContainsString('cannot be in the future', $try(['exit_date' => '2027-01-01'], $ids['nothing']));
        $this->assertStringContainsString('before the start date', $try(['exit_date' => '2015-01-01'], $ids['nothing']));
        $this->assertStringContainsString('like 2026-03-31', $try(['exit_date' => '31/03/2026'], $ids['nothing']));
        $this->assertStringContainsString('Enter the exit date', $try(['exit_date' => '', 'exit_type' => 'resigned'], $ids['nothing']));
        $this->assertStringContainsString('Only staff marked Terminated', $try(['exit_date' => '2026-03-01'], $still));
        $this->assertStringContainsString('listed ways of leaving', $try(['exit_date' => '2026-03-01', 'exit_type' => 'flew'], $ids['nothing']));
        $this->assertNull(DB::table('sys_staff')->find($ids['nothing'])->exit_date);
    }

    public function test_recording_the_estimates_marks_them_as_proposals_and_only_for_those_with_an_estimate(): void
    {
        $ids = $this->leavers();
        $exits = app(ExitDates::class);

        $written = $exits->acceptEstimates([$ids['payslip'], $ids['contract'], $ids['nothing'], $ids['recorded']]);

        $this->assertSame(2, $written, 'not the one with nothing to estimate from, nor the one already recorded');
        $payslip = DB::table('sys_staff')->find($ids['payslip']);
        $this->assertSame(['2026-04-30', 1], [substr($payslip->exit_date, 0, 10), (int) $payslip->exit_date_estimated]);
        $this->assertSame('proposed date', app(Workforce::class)->all()[$ids['payslip']]['end_source']);
        $this->assertSame('recorded', app(Workforce::class)->all()[$ids['recorded']]['end_source']);
        $this->assertSame(0, $exits->acceptEstimates([$ids['payslip']]), 'a proposal is not rewritten');
    }

    public function test_confirming_a_proposed_date_makes_it_recorded_and_leaves_recorded_ones_alone(): void
    {
        $ids = $this->leavers();
        $exits = app(ExitDates::class);
        $exits->acceptEstimates([$ids['payslip']]);

        $this->assertSame(1, $exits->confirm([$ids['payslip'], $ids['recorded'], $ids['nothing']]));

        $this->assertSame('recorded', app(Workforce::class)->all()[$ids['payslip']]['end_source']);
        $this->assertSame(0, (int) DB::table('sys_staff')->find($ids['payslip'])->exit_date_estimated);
        $this->assertSame(0, $exits->confirm([$ids['payslip']]), 'already confirmed');
    }

    public function test_the_backfill_command_previews_then_records_proposals(): void
    {
        $ids = $this->leavers();

        $this->artisan('risk:backfill-exit-dates')->expectsOutputToContain('with an estimated exit date: 2 (1 from the contract end, 1 from the last payslip)')
            ->expectsOutputToContain('with nothing to estimate from: 1')->expectsOutputToContain('Preview only')->assertSuccessful();
        $this->assertNull(DB::table('sys_staff')->find($ids['payslip'])->exit_date, 'a preview writes nothing');

        $this->artisan('risk:backfill-exit-dates --apply')->expectsOutputToContain('Recorded 2 proposed exit dates')->assertSuccessful();

        $this->assertSame('2026-06-30', substr(DB::table('sys_staff')->find($ids['contract'])->exit_date, 0, 10));
        $this->assertNull(DB::table('sys_staff')->find($ids['nothing'])->exit_date, 'a date found nowhere is never invented');
        $this->artisan('risk:backfill-exit-dates --apply')->expectsOutputToContain('Recorded 0 proposed exit dates')->assertSuccessful();
    }

    public function test_the_recorded_exit_date_beats_an_estimate_in_the_figures(): void
    {
        $id = $this->addStaff(['hire_date' => '2020-01-01', 'current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => $id, 'period' => '2026-03-01', 'total_earnings' => 1]);
        $this->assertSame('2026-03-31', app(Workforce::class)->all()[$id]['end']->toDateString());

        DB::table('sys_staff')->where('id', $id)->update(['exit_date' => '2026-01-15']);

        $this->assertSame(['2026-01-15', 'recorded'], [app(Workforce::class)->all()[$id]['end']->toDateString(), app(Workforce::class)->all()[$id]['end_source']]);
    }

    // ── the daily alert and the saved month ─────────────────────────────

    /** Two staff with long service, and a tenure target that makes the metric red. */
    private function redTenure(): void
    {
        $this->addStaff(['hire_date' => '2020-01-01']);
        $this->addStaff(['hire_date' => '2021-01-01']);
        app(RiskTargets::class)->save('tenure', ['green_low' => '30', 'red_low' => '20'], self::HR);
    }

    public function test_the_daily_check_tells_hr_and_the_directors_which_metrics_are_red(): void
    {
        $this->redTenure();

        $this->artisan('risk:check-metrics')->expectsOutputToContain('red')->assertSuccessful();

        $notes = Notification::where('type', 'RiskComplianceSummary')->get();
        $this->assertSame([self::HR, 102], $notes->pluck('notifiable_id')->sort()->values()->all(), 'the HR Manager and the Directors, not the Accountant');
        $this->assertSame('Risk and Compliance', $notes[0]->title);
        $this->assertStringContainsString('Length of Service (Tenure)', $notes[0]->message);
        $this->assertStringContainsString('red on the Risk and Compliance scorecard', $notes[0]->message);
        $this->assertSame('/hr/risk-compliance', $notes[0]->action_url);
    }

    public function test_the_alert_is_updated_while_unread_and_cleared_when_nothing_is_red(): void
    {
        $this->redTenure();
        $this->artisan('risk:check-metrics')->assertSuccessful();
        $this->artisan('risk:check-metrics')->assertSuccessful();
        $this->assertSame(2, Notification::where('type', 'RiskComplianceSummary')->count(), 'one each, not two each');

        app(RiskTargets::class)->reset('tenure', self::HR);
        $this->artisan('risk:check-metrics')->assertSuccessful();

        $this->assertSame(0, Notification::where('type', 'RiskComplianceSummary')->unread()->count());
        $this->assertSame('No Risk and Compliance metric is red now.', Notification::where('type', 'RiskComplianceSummary')->first()->message);
    }

    public function test_the_daily_check_saves_last_months_figures_once(): void
    {
        $this->redTenure();
        $this->assertFalse(app(RiskMetrics::class)->hasSnapshot('2026-10'));

        $this->artisan('risk:check-metrics')->expectsOutputToContain('Saved the figures of 2026-10 (25 metrics)')->assertSuccessful();
        $this->artisan('risk:check-metrics')->doesntExpectOutputToContain('Saved the figures')->assertSuccessful();

        $this->assertTrue(app(RiskMetrics::class)->hasSnapshot('2026-10'));
        $this->assertSame(25, DB::table('risk_metric_snapshots')->where('period', '2026-10')->count());
    }

    public function test_a_dry_run_saves_nothing_and_the_command_waits_for_the_tables_and_is_scheduled(): void
    {
        $this->redTenure();

        $this->artisan('risk:check-metrics --dry-run')->assertSuccessful();

        $this->assertSame(0, Notification::count());
        $this->assertSame(0, DB::table('risk_metric_snapshots')->count());

        Schema::drop('risk_metric_snapshots');
        $this->artisan('risk:check-metrics')->expectsOutputToContain('Run the migrations first')->assertSuccessful();
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($event) => str_contains($event->command, 'risk:check-metrics'));
        $this->assertTrue($scheduled);
    }
}
