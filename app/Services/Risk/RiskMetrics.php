<?php

namespace App\Services\Risk;

use App\Models\Staff;
use App\Services\Performance\PerformanceMetrics;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The scorecard: every metric of HR's document worked out for a period, judged against its numbers, with what is behind each figure.
 *
 * The formulas are HR's, exactly as written. A figure that cannot be worked out from the data held is never shown as 0%: it is "Needs data" and
 * says what is missing. Staff who left are placed in a period by their exit date, which is the recorded one or, failing that, an estimate from the
 * last payslip (see Workforce); the page says how many are estimated.
 *
 * Organisation figures over attendance and leave add up each person's raw figures (PerformanceMetrics::figures), so they agree with the figures
 * shown in the individual performance reviews.
 */
class RiskMetrics
{
    public const GREEN = 'green';

    public const AMBER = 'amber';

    public const RED = 'red';

    public const INFO = 'info';

    public const GREY = 'grey';

    private array $memo = [];

    private RiskPeriod $period;

    private CarbonImmutable $today;

    public function __construct(
        private Workforce $workforce,
        private RiskTargets $targets,
        private PerformanceMetrics $performance,
        private RiskFinance $finance,
        private RiskFinanceSources $sources,
        private ContractGross $contractGross,
    ) {
    }

    /**
     * @return array{period: RiskPeriod, as_of: CarbonImmutable, metrics: array<string, array>, readiness: array<int, array>}
     */
    public function scorecard(RiskPeriod $period, ?CarbonInterface $today = null): array
    {
        $this->period = $period;
        $this->today = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
        $this->memo = [];

        $metrics = [];
        foreach (RiskMetricDefinitions::all() as $key => $definition) {
            $metrics[$key] = $this->metric($key, $definition);
        }

        return ['period' => $period, 'as_of' => $this->today, 'metrics' => $metrics, 'readiness' => $this->readiness()];
    }

    /**
     * How many measures are at each rank, for the counts at the top of the page. The ones with no rank are counted as for information (no target) or
     * needing data.
     *
     * @return array{critical: int, high: int, medium: int, low: int, info: int, grey: int}
     */
    public static function rankCounts(array $metrics): array
    {
        $counts = [RiskRank::CRITICAL => 0, RiskRank::HIGH => 0, RiskRank::MEDIUM => 0, RiskRank::LOW => 0, self::INFO => 0, self::GREY => 0];
        foreach ($metrics as $metric) {
            $counts[$metric['rank'] ?? $metric['status']]++;
        }

        return $counts;
    }

    /** How many metrics are in each state, for the tiles and the bell. @return array{red: int, amber: int, green: int, info: int, grey: int} */
    public static function counts(array $metrics): array
    {
        $counts = [self::RED => 0, self::AMBER => 0, self::GREEN => 0, self::INFO => 0, self::GREY => 0];
        foreach ($metrics as $metric) {
            $counts[$metric['status']]++;
        }

        return $counts;
    }

    // ── one metric ──────────────────────────────────────────────────────

    private function metric(string $key, array $definition): array
    {
        $result = match ($key) {
            'turnover' => $this->turnover(),
            'retention' => $this->retention(),
            'early_turnover' => $this->earlyTurnover(),
            'probation_failure' => $this->probationFailure(),
            'average_headcount' => $this->averageHeadcount(),
            'tenure' => $this->tenure(),
            'hr_ratio' => $this->hrRatio(),
            'employee_normal_hours' => $this->employeeNormalHours(),
            'normal_hours' => $this->normalHours(),
            'absenteeism' => $this->absenteeism(),
            'overtime_hours_pct' => $this->overtimeHours(),
            'capacity' => $this->capacity(),
            'leave_utilisation' => $this->leaveUtilisation(),
            'leave_liability' => $this->leaveLiability(),
            'cost_per_hire' => $this->costPerHire(),
            'revenue_per_employee' => $this->revenuePerEmployee(),
            'hc_roi' => $this->hcRoi(),
            'hr_cost_per_employee' => $this->hrCost(),
            'health_cost' => $this->healthCost(),
            'training_spend' => $this->trainingSpend(),
            'training_roi' => $this->trainingRoi(),
            default => $this->needs($definition['needs'] ?? 'Data that is not held yet.'),
        };

        $value = $result['value'];
        $target = $this->targets->effective($key);
        $status = $value === null ? self::GREY : RiskTargets::status($definition['shape'], (float) ($result['judged'] ?? $value), $target, $this->period->to);
        if ($value !== null && ($result['force_red'] ?? false)) {
            $status = self::RED;
        }
        // The rank HR's note speaks of: Low, Medium, High or Critical (none for a figure with no target, or without data)
        $rank = $value === null ? null : RiskRank::of($definition['shape'], $status, (float) ($result['judged'] ?? $value), $target);

        return [
            'key' => $key,
            'group' => $definition['group'],
            'name' => $definition['name'],
            'question' => RiskMetricDefinitions::PLAIN[$key][0] ?? $definition['name'],
            'plain' => RiskMetricDefinitions::PLAIN[$key][1] ?? '',
            'formula' => $definition['formula'],
            'formula_note' => $definition['formula_note'] ?? null,
            'unit' => $definition['unit'],
            'shape' => $definition['shape'],
            'value' => $value,
            'display' => $value === null ? 'Needs data' : $result['display'],
            'status' => $status,
            'rank' => $rank,
            'working' => $value === null ? null : ($result['working'] ?? null),
            'target_line' => $this->targets->line($key),
            'red_line' => $this->targets->redLine($key),
            'note' => $value === null ? ($result['note'] ?? $definition['needs'] ?? null) : ($result['note'] ?? null),
            'judged_on' => $definition['judged_on'],
            'target_text' => $definition['target_text'],
            'target_now' => $this->targets->describe($key),
            'custom_target' => $this->targets->isCustom($key),
            'action' => $definition['action'],
            'needs' => $definition['needs'] ?? null,
            'drill' => in_array($key, self::DRILLABLE, true),
        ];
    }

    private const DRILLABLE = [
        'turnover', 'retention', 'early_turnover', 'probation_failure', 'average_headcount', 'tenure', 'hr_ratio', 'normal_hours', 'absenteeism',
        'overtime_hours_pct', 'capacity', 'leave_utilisation', 'leave_liability',
    ];

    private function value(?float $value, string $display, array $extra = []): array
    {
        return ['value' => $value, 'display' => $display] + $extra;
    }

    private function needs(string $why): array
    {
        return ['value' => null, 'display' => 'Needs data', 'note' => $why];
    }

    // ── headcount, hires, leavers ───────────────────────────────────────

    private function headcount(): array
    {
        return $this->memo['headcount'] ??= (function () {
            $start = $this->workforce->headcountOn($this->period->from->subDay());
            $end = $this->workforce->headcountOn($this->period->to);

            return ['start' => $start, 'end' => $end, 'avg' => ($start + $end) / 2];
        })();
    }

    private function leavers(): Collection
    {
        return $this->memo['leavers'] ??= $this->workforce->departures($this->period->from, $this->period->to);
    }

    private function hired(): Collection
    {
        return $this->memo['hired'] ??= $this->workforce->hires($this->period->from, $this->period->to);
    }

    private function estimatedNote(Collection $people): ?string
    {
        $estimated = $people->filter(fn ($p) => $p['end_source'] !== null && $p['end_source'] !== Workforce::SOURCE_RECORDED)->count();
        $unknown = $this->workforce->unknownExits()->count();
        $parts = [];
        if ($estimated > 0) {
            $parts[] = "{$estimated} of {$people->count()} exit dates are estimates (from the last payslip or contract end): record a past exit in Employee Termination to replace one";
        }
        if ($unknown > 0) {
            $parts[] = "{$unknown} staff marked Terminated have no exit date at all and are left out";
        }

        return $parts ? implode('. ', $parts) . '.' : null;
    }

    private function turnover(): array
    {
        $hc = $this->headcount();
        if ($hc['avg'] <= 0) {
            return $this->needs('There is no headcount in the period: no one has a hire date or contract that puts them on the books.');
        }
        $leavers = $this->leavers();
        $rate = $leavers->count() / $hc['avg'] * 100;
        $annual = $rate * $this->period->annualFactor();

        // A team over its own limit turns the metric red, whatever the organisation figure is
        $limit = $this->targets->effective('turnover')['team_red_high'];
        $over = [];
        if ($limit !== null) {
            $names = $this->workforce->departmentNames();
            foreach ($this->departmentIds() as $id) {
                $avg = ($this->workforce->headcountOn($this->period->from->subDay(), $id) + $this->workforce->headcountOn($this->period->to, $id)) / 2;
                if ($avg > 0 && $avg >= (float) config('risk.team_minimum_headcount', 1)) {
                    $teamRate = $this->workforce->departures($this->period->from, $this->period->to, $id)->count() / $avg * 100 * $this->period->annualFactor();
                    if ($teamRate > $limit) {
                        $over[] = ($names[$id] ?? 'Department ' . $id) . ' ' . $this->pct($teamRate);
                    }
                }
            }
        }

        $departures = $leavers->count() . ' ' . ($leavers->count() === 1 ? 'departure' : 'departures') . ', average headcount ' . $this->num($hc['avg']);
        $display = $this->period->annualFactor() > 1
            ? $this->pct($annual) . ' annualised (' . $this->pct($rate) . ' in the period: ' . $departures . ')'
            : $this->pct($annual) . ' (' . $departures . ')';
        $notes = array_filter([$over ? 'Teams over the team limit: ' . implode(', ', $over) . '.' : null, $this->estimatedNote($leavers)]);

        $working = $leavers->count() . ' ÷ ' . $this->num($hc['avg']) . ' × 100 = ' . $this->pct($rate)
            . ($this->period->annualFactor() > 1 ? ', × ' . $this->num($this->period->annualFactor(), 2) . ' for a whole year = ' . $this->pct($annual) : '');

        return $this->value($annual, $display, ['note' => $notes ? implode(' ', $notes) : null, 'force_red' => (bool) $over, 'working' => $working]);
    }

    private function departmentIds(): array
    {
        return $this->workforce->all()->pluck('department_id')->filter()->unique()->values()->all();
    }

    private function retention(): array
    {
        $hc = $this->headcount();
        if ($hc['start'] <= 0) {
            return $this->needs('Nobody was on the books at the start of the period.');
        }
        $rate = ($hc['end'] - $this->leavers()->count()) / $hc['start'] * 100;

        return $this->value($rate, $this->pct($rate) . ' (end headcount ' . $hc['end'] . ', departures ' . $this->leavers()->count() . ', start headcount ' . $hc['start'] . ')',
            ['note' => $this->estimatedNote($this->leavers()), 'working' => '(' . $hc['end'] . ' − ' . $this->leavers()->count() . ') ÷ ' . $hc['start'] . ' × 100 = ' . $this->pct($rate)]);
    }

    private function earlyTurnover(): array
    {
        $hires = $this->hired();
        if ($hires->isEmpty()) {
            return $this->needs('No one was hired in the period, so there is nothing to measure against.');
        }
        $early = $this->leavers()->filter(fn ($p) => $p['start'] !== null && $p['start']->addYear()->gt($p['end']))->count();
        $rate = $early / $hires->count() * 100;

        return $this->value($rate, $this->pct($rate) . " ({$early} leavers with under a year of service, {$hires->count()} hires)",
            ['note' => $this->estimatedNote($this->leavers()), 'working' => "{$early} ÷ {$hires->count()} × 100 = " . $this->pct($rate)]);
    }

    private function probationFailure(): array
    {
        $hires = $this->hired();
        if ($hires->isEmpty()) {
            return $this->needs('No one was hired in the period, so there is nothing to measure against.');
        }
        $failed = $hires->filter(fn ($p) => $p['left'] && $p['end'] !== null && $p['end']->lte($this->period->to) && $p['end']->lte($p['start']->addDays(180)))->count();
        $rate = $failed / $hires->count() * 100;

        return $this->value($rate, $this->pct($rate) . " ({$failed} of {$hires->count()} hires left within 180 days)",
            ['note' => $this->estimatedNote($hires->filter(fn ($p) => $p['left'])), 'working' => "{$failed} ÷ {$hires->count()} × 100 = " . $this->pct($rate)]);
    }

    private function averageHeadcount(): array
    {
        $hc = $this->headcount();
        if ($hc['start'] === 0 && $hc['end'] === 0) {
            return $this->needs('There is no headcount in the period.');
        }
        // The month-over-month change is what the document judges: the last whole month before the end of the period against the one before it
        $monthEnd = $this->period->to->startOfMonth()->subDay();
        $now = $this->workforce->headcountOn($monthEnd);
        $before = $this->workforce->headcountOn($monthEnd->startOfMonth()->subDay());
        $change = $before > 0 ? ($now - $before) / $before * 100 : null;

        return $this->value($hc['avg'], $this->num($hc['avg']) . ' (start ' . $hc['start'] . ', end ' . $hc['end'] . ')',
            ['working' => '(' . $hc['start'] . ' + ' . $hc['end'] . ') ÷ 2 = ' . $this->num($hc['avg']), 'judged' => $change ?? 0.0, 'note' => $change === null ? 'Month-over-month change cannot be worked out: nobody was on the books two months back.'
                : 'Month-over-month change at the end of ' . $monthEnd->format('F Y') . ': ' . ($change >= 0 ? '+' : '') . $this->num($change, 1) . '% (' . $before . ' to ' . $now . ').']);
    }

    private function tenure(): array
    {
        $staff = $this->workforce->employedStaff($this->period->to)->filter(fn ($p) => $p['start'] !== null);
        if ($staff->isEmpty()) {
            return $this->needs('No staff member employed at the end of the period has a hire date.');
        }
        $years = $staff->avg(fn ($p) => $p['start']->diffInDays($this->period->to) / 365);
        $missing = $this->workforce->employedStaff($this->period->to)->count() - $staff->count();

        return $this->value($years, $this->num($years, 1) . ' years (average of ' . $staff->count() . ' staff)',
            ['note' => $missing > 0 ? "{$missing} staff have no hire date and are left out." : null, 'working' => 'Average of ' . $staff->count() . ' staff, each (assessment date − hire date) ÷ 365 = ' . $this->num($years, 1) . ' years']);
    }

    // ── HR ratio, hours, attendance ─────────────────────────────────────

    /** @return Collection<int, array> */
    private function hrStaff(): Collection
    {
        return $this->memo['hrStaff'] ??= (function () {
            $positions = Schema::hasTable('sys_set_staff_positions')
                ? DB::table('sys_set_staff_positions')->whereIn('position_name', (array) config('risk.hr_positions', []))->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

            return $this->workforce->employedStaff($this->period->to)->filter(fn ($p) => $p['position_id'] !== null && in_array($p['position_id'], $positions, true))->values();
        })();
    }

    private function hrRatio(): array
    {
        $all = $this->workforce->employedStaff($this->period->to)->count();
        if ($all === 0) {
            return $this->needs('There is no headcount at the end of the period.');
        }
        $hr = $this->hrStaff()->count();
        if ($hr === 0) {
            return $this->needs('No staff member holds an HR position (' . implode(', ', (array) config('risk.hr_positions')) . ').');
        }
        $ratio = $hr / $all * 100;

        return $this->value($ratio, $this->num($ratio, 2) . " ({$hr} HR full-time equivalent" . ($hr === 1 ? '' : 's') . " per 100 of {$all} employees)",
            ['note' => 'Each person counts as one full-time equivalent: no part-time data is held.', 'working' => "{$hr} ÷ {$all} × 100 = " . $this->num($ratio, 2)]);
    }

    /** The raw attendance and leave figures of everyone employed at the end of the period. @return Collection<int, array> */
    private function figures(): Collection
    {
        return $this->memo['figures'] ??= (function () {
            $ids = $this->workforce->employedStaff($this->period->to)->pluck('id')->all();
            $from = Carbon::instance($this->period->from);
            $to = Carbon::instance($this->period->to);
            $today = Carbon::instance($this->today);

            return Staff::whereIn('id', $ids)->get()->mapWithKeys(fn (Staff $staff) => [$staff->id => ['staff' => $staff] + $this->performance->figures($staff, $from, $to, $today)]);
        })();
    }

    /** Not worked out from records: the hours the document sets for one employee, shown as written. */
    private function employeeNormalHours(): array
    {
        return $this->value(52.0, '52 h a week (226 h a month, 2,711 h a year)');
    }

    private function normalHours(): array
    {
        $rows = $this->figures()->filter(fn ($f) => $f['normal_hours'] > 0);
        if ($rows->isEmpty()) {
            return $this->needs('No staff member was scheduled to work in the period.');
        }
        $hours = $rows->sum('normal_hours');

        return $this->value($hours, number_format($hours, 0) . ' h across ' . $rows->count() . ' staff', ['working' => 'Normal hours of ' . $rows->count() . ' staff added up = ' . number_format($hours, 0) . ' h']);
    }

    private function absenteeism(): array
    {
        $rows = $this->figures()->filter(fn ($f) => $f['has_attendance']);
        $scheduled = $rows->sum('scheduled_days');
        if ($rows->isEmpty() || $scheduled <= 0) {
            return $this->needs('No attendance records in the period, so absence cannot be told from days not recorded.');
        }
        $rate = $rows->sum('absent_days') / $scheduled * 100;

        return $this->value($rate, $this->pct($rate) . ' (' . $this->num($rows->sum('absent_days')) . ' of ' . $this->num($scheduled) . ' scheduled days)',
            ['note' => $this->attendanceCoverage($rows), 'working' => $this->num($rows->sum('absent_days')) . ' ÷ ' . $this->num($scheduled) . ' × 100 = ' . $this->pct($rate)]);
    }

    private function overtimeHours(): array
    {
        $rows = $this->figures()->filter(fn ($f) => $f['has_attendance'] && $f['normal_hours'] > 0);
        if ($rows->isEmpty()) {
            return $this->needs('No attendance records in the period.');
        }
        $overtime = $rows->sum(fn ($f) => max(0.0, $f['worked_hours'] - $f['normal_hours']));
        $normal = $rows->sum('normal_hours');
        $rate = $overtime / $normal * 100;

        return $this->value($rate, $this->pct($rate) . ' (' . $this->num($overtime) . ' overtime h of ' . number_format($normal, 0) . ' normal h)',
            ['note' => $this->attendanceCoverage($rows), 'working' => $this->num($overtime) . ' ÷ ' . number_format($normal, 0) . ' × 100 = ' . $this->pct($rate)]);
    }

    private function capacity(): array
    {
        $rows = $this->figures()->filter(fn ($f) => $f['has_attendance'] && $f['normal_hours'] > 0);
        if ($rows->isEmpty()) {
            return $this->needs('No attendance records in the period.');
        }
        $rate = $rows->sum('worked_hours') / $rows->sum('normal_hours') * 100;

        return $this->value($rate, $this->pct($rate) . ' (' . number_format($rows->sum('worked_hours'), 0) . ' h worked of ' . number_format($rows->sum('normal_hours'), 0) . ' h)',
            ['note' => $this->attendanceCoverage($rows), 'working' => number_format($rows->sum('worked_hours'), 0) . ' ÷ ' . number_format($rows->sum('normal_hours'), 0) . ' × 100 = ' . $this->pct($rate)]);
    }

    private function attendanceCoverage(Collection $rows): string
    {
        return 'Based on ' . $rows->count() . ' of ' . $this->figures()->count() . ' staff who have attendance records in the period.';
    }

    // ── leave ───────────────────────────────────────────────────────────

    private function leaveUtilisation(): array
    {
        $rows = $this->figures()->filter(fn ($f) => $f['leave_allocated'] !== null && $f['leave_allocated'] > 0);
        if ($rows->isEmpty()) {
            return $this->needs('No annual leave is allocated to the staff employed.');
        }
        $rate = $rows->sum('leave_taken') / $rows->sum('leave_allocated') * 100;

        return $this->value($rate, $this->pct($rate) . ' (' . $this->num($rows->sum('leave_taken'), 2) . ' of ' . $this->num($rows->sum('leave_allocated'), 2) . ' days, ' . $this->period->to->year . ')',
            ['working' => $this->num($rows->sum('leave_taken'), 2) . ' ÷ ' . $this->num($rows->sum('leave_allocated'), 2) . ' × 100 = ' . $this->pct($rate)]);
    }

    /** The newest active contract's basic salary of each person employed at the end of the period. @return array<int, float> */
    private function basicSalaries(): array
    {
        return $this->memo['salaries'] ??= (function () {
            $ids = $this->workforce->employedStaff($this->period->to)->pluck('id')->all();
            if (!$ids) {
                return [];
            }
            $salaries = [];
            foreach (DB::table('sys_hr_employee_contracts')->whereIn('staff_id', $ids)->where('current_status_id', 5)->orderByDesc('date_start')->orderByDesc('id')->get(['staff_id', 'basic_salary']) as $row) {
                $salaries[(int) $row->staff_id] ??= (float) $row->basic_salary;
            }

            return $salaries;
        })();
    }

    private function leaveLiability(): array
    {
        $salaries = $this->basicSalaries();
        $rows = $this->figures()->filter(fn ($f) => $f['leave_allocated'] !== null && isset($salaries[$f['staff']->id]) && $salaries[$f['staff']->id] > 0);
        if ($rows->isEmpty()) {
            return $this->needs('Leave allocations and contract salaries are needed for the staff employed.');
        }
        $daysInMonth = $this->period->to->daysInMonth;
        $liability = $rows->sum(fn ($f) => max(0.0, $f['leave_allocated'] - $f['leave_taken']) * ($salaries[$f['staff']->id] / $daysInMonth));
        $annualPayroll = $rows->sum(fn ($f) => $salaries[$f['staff']->id]) * 12;
        if ($annualPayroll <= 0) {
            return $this->needs('No contract salary is on record.');
        }
        $percent = $liability / $annualPayroll * 100;
        $missing = $this->figures()->count() - $rows->count();

        return $this->value($percent, 'KES ' . number_format($liability, 0) . ' (' . $this->pct($percent) . ' of annual payroll of KES ' . number_format($annualPayroll, 0) . ')',
            ['note' => 'Unused days × (monthly basic ÷ ' . $daysInMonth . ' days in the month). ' . ($missing > 0 ? "{$missing} staff with no contract salary or no leave allocation are left out." : ''),
                'working' => 'Unused leave days × daily rate = KES ' . number_format($liability, 0) . ', ÷ annual payroll KES ' . number_format($annualPayroll, 0) . ' × 100 = ' . $this->pct($percent)]);
    }

    // ── money: payroll and the finance inputs ───────────────────────────

    /** Gross pay from payroll for the months of the period. */
    private function grossPayroll(?Collection $staffIds = null): ?float
    {
        $query = DB::table('sys_hr_payroll_summary')->whereDate('period', '>=', $this->period->from->startOfMonth()->toDateString())->whereDate('period', '<=', $this->period->to->toDateString());
        if ($staffIds !== null) {
            $query->whereIn('staff_id', $staffIds->all());
        }
        $sum = $query->sum('total_earnings');

        return $sum > 0 ? (float) $sum : null;
    }

    private function finance(): Collection
    {
        return $this->memo['finance'] ??= $this->finance->forPeriod($this->period);
    }

    /**
     * Income for the months of the period: the commission the Returns module records, and for a month where a figure is typed under Finance
     * Inputs, that figure instead.
     *
     * @return array{total: float, from_returns: float, typed_months: int}|null null when neither the system nor Finance Inputs has income for any month
     */
    private function revenue(): ?array
    {
        return $this->memo['revenue'] ??= (function () {
            $typed = $this->finance()->map(fn ($row) => $row->gross_revenue)->filter(fn ($value) => $value !== null);
            $pulled = $this->sources->commissionByMonth($this->period->from->startOfMonth(), $this->period->to);
            $total = 0.0;
            $fromReturns = 0.0;
            foreach (array_unique(array_merge($typed->keys()->all(), array_keys($pulled))) as $month) {
                if ($typed->has($month)) {
                    $total += (float) $typed[$month];
                } else {
                    $total += $pulled[$month];
                    $fromReturns += $pulled[$month];
                }
            }

            return $total > 0 || $typed->isNotEmpty() ? ['total' => $total, 'from_returns' => $fromReturns, 'typed_months' => $typed->count()] : null;
        })();
    }

    private function revenueNote(array $revenue): string
    {
        $note = 'Income is the commission on approved and paid returns from the Returns module (master returns left out)';

        return $note . ($revenue['typed_months'] > 0 ? ', except for ' . $revenue['typed_months'] . ' month(s) where a figure was typed under Finance Inputs instead.' : '.');
    }

    private function revenuePerEmployee(): array
    {
        $revenue = $this->revenue();
        $hc = $this->headcount();
        if ($revenue === null || $hc['avg'] <= 0) {
            return $this->needs('The Returns module has recorded no commission for these months, and no income is typed under Finance Inputs.');
        }

        return $this->value($revenue['total'] / $hc['avg'], 'KES ' . number_format($revenue['total'] / $hc['avg'], 0) . ' (income KES ' . number_format($revenue['total'], 0) . ' over an average headcount of ' . $this->num($hc['avg']) . ')',
            ['note' => $this->revenueNote($revenue), 'working' => 'KES ' . number_format($revenue['total'], 0) . ' ÷ ' . $this->num($hc['avg']) . ' = KES ' . number_format($revenue['total'] / $hc['avg'], 0)]);
    }

    /**
     * Total human capital expenses for the months of the period. The figure typed under Finance Inputs when there is one; otherwise payroll's gross pay
     * plus the employer's NSSF, Housing Levy and NITA (worked out from payroll), plus the premiums and training costs typed under Finance Inputs.
     *
     * @return array{total: float, entered: bool, note: string}|null
     */
    private function humanCapital(): ?array
    {
        return $this->memo['humanCapital'] ??= (function () {
            $entered = RiskFinance::sum($this->finance(), 'human_capital_expenses');
            if ($entered !== null) {
                return ['total' => $entered, 'entered' => true, 'note' => 'Human capital expenses are the figure typed under Finance Inputs.'];
            }
            $costs = $this->sources->staffCosts($this->period->from->startOfMonth(), $this->period->to);
            if ($costs === null) {
                return null;
            }
            $premiums = (RiskFinance::sum($this->finance(), 'health_insurance_premiums') ?? 0) + (RiskFinance::sum($this->finance(), 'wiba_premiums') ?? 0);
            $training = RiskFinance::sum($this->finance(), 'training_costs') ?? 0;
            $kes = fn (float $amount) => 'KES ' . number_format($amount, 0);

            return ['total' => $costs['total'] + $premiums + $training, 'entered' => false,
                'note' => 'Human capital expenses: gross pay ' . $kes($costs['gross']) . ' + employer NSSF ' . $kes($costs['employer_nssf']) . ' + employer Housing Levy ' . $kes($costs['employer_housing_levy'])
                    . ' + NITA ' . $kes($costs['nita']) . ' (all from payroll)' . ($premiums > 0 ? ' + premiums ' . $kes($premiums) : '') . ($training > 0 ? ' + training ' . $kes($training) : '')
                    . ' (typed under Finance Inputs).'];
        })();
    }

    private function hcRoi(): array
    {
        $revenue = $this->revenue();
        $opex = RiskFinance::sum($this->finance(), 'total_operating_expenses');
        $hce = $this->humanCapital();
        if ($opex === null) {
            return $this->needs('Total operating expenses are typed under Finance Inputs, because the system does not record the company\'s expenses (the accounts ledger has expense accounts, but nothing is posted to them).');
        }
        if ($revenue === null || $hce === null || $hce['total'] <= 0) {
            return $this->needs('Needs income (from the Returns module, or typed under Finance Inputs) and payroll for the period, for the human capital expenses.');
        }
        $roi = ($revenue['total'] - ($opex - $hce['total'])) / $hce['total'];

        return $this->value($roi, $this->num($roi, 2) . ' (income KES ' . number_format($revenue['total'], 0) . ', operating expenses KES ' . number_format($opex, 0) . ', human capital expenses KES ' . number_format($hce['total'], 0) . ')',
            ['note' => $this->revenueNote($revenue) . ' ' . $hce['note'],
                'working' => '(' . number_format($revenue['total'], 0) . ' − (' . number_format($opex, 0) . ' − ' . number_format($hce['total'], 0) . ')) ÷ ' . number_format($hce['total'], 0) . ' = ' . $this->num($roi, 2)]);
    }

    private function hrCost(): array
    {
        $hr = $this->hrStaff();
        $hc = $this->headcount();
        $salaries = $hr->isEmpty() ? null : $this->grossPayroll($hr->pluck('id'));
        if ($salaries === null || $hc['avg'] <= 0) {
            return $this->needs('Payroll for the HR staff and a headcount are needed.');
        }
        $operating = RiskFinance::sum($this->finance(), 'hr_operating_expenses');
        $perHead = ($salaries + ($operating ?? 0)) / $hc['avg'] * $this->period->annualFactor();

        return $this->value($perHead, 'KES ' . number_format($perHead, 0) . ' per employee, annualised',
            ['working' => '(HR salaries KES ' . number_format($salaries, 0) . ' + HR expenses KES ' . number_format($operating ?? 0, 0) . ') ÷ ' . $this->num($hc['avg']) . ' staff'
                . ($this->period->annualFactor() > 1 ? ' × ' . $this->num($this->period->annualFactor(), 2) . ' for a year' : '') . ' = KES ' . number_format($perHead, 0),
                'note' => $operating === null ? 'HR operating expenses are typed under Finance Inputs (the system does not record the company\'s expenses) and none are typed: only HR salaries, from payroll, are counted.' : null]);
    }

    private function healthCost(): array
    {
        $premiums = (RiskFinance::sum($this->finance(), 'health_insurance_premiums') ?? 0) + (RiskFinance::sum($this->finance(), 'wiba_premiums') ?? 0);
        $covered = $this->finance()->pluck('employees_covered')->filter()->last();
        if ($premiums <= 0 || !$covered) {
            return $this->needs('Premiums and the number of employees covered are typed under Finance Inputs: no insurance policy or premium is recorded anywhere in the system.');
        }
        $perHead = $premiums / $covered * $this->period->annualFactor();

        return $this->value($perHead, 'KES ' . number_format($perHead, 0) . ' per covered employee, annualised (' . $covered . ' covered)',
            ['working' => 'KES ' . number_format($premiums, 0) . ' ÷ ' . $covered . ' covered' . ($this->period->annualFactor() > 1 ? ' × ' . $this->num($this->period->annualFactor(), 2) . ' for a year' : '') . ' = KES ' . number_format($perHead, 0)]);
    }

    private function trainingSpend(): array
    {
        $cost = RiskFinance::sum($this->finance(), 'training_costs');
        $hc = $this->headcount();
        if ($cost === null || $hc['avg'] <= 0) {
            return $this->needs('Training costs are typed under Finance Inputs: training sessions are recorded, but what each one cost is not.');
        }
        $perHead = $cost / $hc['avg'] * $this->period->annualFactor();

        return $this->value($perHead, 'KES ' . number_format($perHead, 0) . ' per employee, annualised (training costs KES ' . number_format($cost, 0) . ')',
            ['working' => 'KES ' . number_format($cost, 0) . ' ÷ ' . $this->num($hc['avg']) . ' staff' . ($this->period->annualFactor() > 1 ? ' × ' . $this->num($this->period->annualFactor(), 2) . ' for a year' : '') . ' = KES ' . number_format($perHead, 0)]);
    }

    private function trainingRoi(): array
    {
        $cost = RiskFinance::sum($this->finance(), 'training_costs');
        $benefit = RiskFinance::sum($this->finance(), 'training_benefits');
        if ($cost === null || $cost <= 0 || $benefit === null) {
            return $this->needs('Training costs and the financial benefits of training are typed under Finance Inputs. The benefit is a judgement, not something the system records, so this stays "Needs data" until it is typed.');
        }
        $roi = ($benefit - $cost) / $cost * 100;

        return $this->value($roi, $this->pct($roi) . ' (benefits KES ' . number_format($benefit, 0) . ', cost KES ' . number_format($cost, 0) . ')',
            ['working' => '(' . number_format($benefit, 0) . ' − ' . number_format($cost, 0) . ') ÷ ' . number_format($cost, 0) . ' × 100 = ' . $this->pct($roi)]);
    }

    private function costPerHire(): array
    {
        $hires = $this->hired();
        $cost = (RiskFinance::sum($this->finance(), 'recruitment_internal') ?? 0) + (RiskFinance::sum($this->finance(), 'recruitment_external') ?? 0);
        if ($hires->isEmpty() || $cost <= 0) {
            return $this->needs('Recruitment costs are typed under Finance Inputs, because the system has no recruitment record to read them from, and someone must have been hired in the period.');
        }
        $contracts = [];
        foreach (DB::table('sys_hr_employee_contracts')->whereIn('staff_id', $hires->pluck('id')->all())->where('current_status_id', 5)->orderByDesc('date_start')->get(['id', 'staff_id', 'basic_salary']) as $row) {
            $contracts[(int) $row->staff_id] ??= $row;
        }
        $basics = [];
        foreach ($contracts as $row) {
            $basics[(int) $row->id] = (float) $row->basic_salary;
        }
        $salaries = array_filter($this->contractGross->monthly($basics), fn (float $gross) => $gross > 0);
        if (!$salaries) {
            return $this->needs('The new hires have no contract salary on record to compare the cost with.');
        }
        $perHire = $cost / $hires->count();
        $annual = array_sum($salaries) / count($salaries) * 12;
        $share = $perHire / $annual * 100;
        $without = $hires->count() - count($salaries);

        return $this->value($share, $this->pct($share) . ' of gross annual salary (KES ' . number_format($perHire, 0) . ' per hire, ' . $hires->count() . ' hires; average gross salary KES ' . number_format($annual, 0) . ' a year)',
            ['working' => 'KES ' . number_format($cost, 0) . ' ÷ ' . $hires->count() . ' hires = KES ' . number_format($perHire, 0) . ' each, ÷ yearly gross salary KES ' . number_format($annual, 0) . ' × 100 = ' . $this->pct($share),
                'note' => 'Gross salary is each new hire\'s basic salary plus the earnings paid every month, from the contract and those paid to all staff, × 12. One-off items are left out.'
                . ($without > 0 ? " {$without} of the {$hires->count()} new hires have no contract salary and are left out of the average." : '')]);
    }

    // ── the data behind each figure ─────────────────────────────────────

    /**
     * The people and figures behind a metric, for the drill-down.
     *
     * @return array{title: string, intro: string, columns: string[], rows: array<int, array>}|null
     */
    public function detail(string $key, RiskPeriod $period, ?CarbonInterface $today = null): ?array
    {
        $this->period = $period;
        $this->today = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
        $this->memo = [];
        $definition = RiskMetricDefinitions::get($key);
        if (!$definition || !in_array($key, self::DRILLABLE, true)) {
            return null;
        }

        $people = fn (Collection $set, callable $cells) => $set->map(fn ($p) => array_merge([$p['name'], (string) $p['number'], $this->departmentName($p)], $cells($p)))->values()->all();
        $date = fn (?CarbonInterface $d) => $d ? $d->format('d M Y') : '-';
        $base = ['Staff member', 'Staff number', 'Department'];

        $out = match ($key) {
            'turnover', 'retention' => [
                'intro' => 'The people who left between ' . $period->label() . '. Dates marked "estimate" are worked out from the last payslip or contract end; recording a past exit in Employee Termination replaces one.',
                'columns' => array_merge($base, ['Left on', 'Date from']),
                'rows' => $people($this->leavers(), fn ($p) => [$date($p['end']), $p['end_source'] === Workforce::SOURCE_RECORDED ? 'recorded' : 'estimate: ' . $p['end_source']]),
            ],
            'early_turnover' => [
                'intro' => 'Leavers in the period with under a year of service, and the hires they are measured against.',
                'columns' => array_merge($base, ['Started', 'Left on', 'Service (days)']),
                'rows' => $people($this->leavers()->filter(fn ($p) => $p['start'] !== null), fn ($p) => [$date($p['start']), $date($p['end']), (int) $p['start']->diffInDays($p['end'])]),
            ],
            'probation_failure' => [
                'intro' => 'Hires in the period, and whether they left within 180 days of starting.',
                'columns' => array_merge($base, ['Started', 'Left on', 'Left within 180 days']),
                'rows' => $people($this->hired(), fn ($p) => [$date($p['start']), $date($p['end']), $p['left'] && $p['end'] !== null && $p['end']->lte($p['start']->addDays(180)) ? 'Yes' : 'No']),
            ],
            'average_headcount' => [
                'intro' => 'Headcount at the start (' . $this->headcount()['start'] . ') and the end (' . $this->headcount()['end'] . ') of the period. Hires and leavers in it:',
                'columns' => array_merge($base, ['What', 'Date']),
                'rows' => array_merge(
                    $people($this->hired(), fn ($p) => ['Hired', $date($p['start'])]),
                    $people($this->leavers(), fn ($p) => ['Left', $date($p['end'])])
                ),
            ],
            'tenure' => [
                'intro' => 'The staff employed at the end of the period, longest serving first.',
                'columns' => array_merge($base, ['Started', 'Years of service']),
                'rows' => $people($this->workforce->employedStaff($period->to)->filter(fn ($p) => $p['start'] !== null)->sortBy('start'), fn ($p) => [$date($p['start']), $this->num($p['start']->diffInDays($period->to) / 365, 1)]),
            ],
            'hr_ratio' => [
                'intro' => 'The staff counted as HR (positions: ' . implode(', ', (array) config('risk.hr_positions')) . ') out of ' . $this->workforce->employedStaff($period->to)->count() . ' employed at the end of the period.',
                'columns' => $base,
                'rows' => $people($this->hrStaff(), fn () => []),
            ],
            'normal_hours', 'absenteeism', 'overtime_hours_pct', 'capacity' => [
                'intro' => 'Each person\'s figures for ' . $period->label() . ', which add up to the organisation figure. Staff with no attendance records are shown but not counted in absence, overtime and capacity.',
                'columns' => ['Staff member', 'Staff number', 'Scheduled days', 'Normal hours', 'Attendance records', 'Absent days', 'Hours worked'],
                'rows' => $this->figures()->map(fn ($f) => [$f['staff']->full_names, (string) $f['staff']->staff_number, $this->num($f['scheduled_days']), $this->num($f['normal_hours']),
                    $f['has_attendance'] ? 'Yes' : 'None', $f['has_attendance'] ? $this->num($f['absent_days']) : '-', $f['has_attendance'] ? $this->num($f['worked_hours']) : '-'])->values()->all(),
            ],
            'leave_utilisation' => [
                'intro' => 'Annual leave taken since 1 January against the year\'s allocation.',
                'columns' => ['Staff member', 'Staff number', 'Allocated (days)', 'Taken (days)', 'Used'],
                'rows' => $this->figures()->filter(fn ($f) => $f['leave_allocated'] !== null)->map(fn ($f) => [$f['staff']->full_names, (string) $f['staff']->staff_number, $this->num($f['leave_allocated'], 2),
                    $this->num($f['leave_taken'], 2), $this->pct($f['leave_taken'] / $f['leave_allocated'] * 100)])->values()->all(),
            ],
            'leave_liability' => [
                'intro' => 'Unused annual leave days × the daily rate (monthly basic ÷ ' . $period->to->daysInMonth . ' days in the month).',
                'columns' => ['Staff member', 'Staff number', 'Unused days', 'Monthly basic (KES)', 'Liability (KES)'],
                'rows' => $this->figures()->filter(fn ($f) => $f['leave_allocated'] !== null && isset($this->basicSalaries()[$f['staff']->id]))->map(function ($f) use ($period) {
                    $unused = max(0.0, $f['leave_allocated'] - $f['leave_taken']);
                    $basic = $this->basicSalaries()[$f['staff']->id];

                    return [$f['staff']->full_names, (string) $f['staff']->staff_number, $this->num($unused, 2), number_format($basic, 0), number_format($unused * $basic / $period->to->daysInMonth, 0)];
                })->values()->all(),
            ],
        };

        return ['title' => $definition['name'], 'intro' => $out['intro'], 'columns' => $out['columns'], 'rows' => $out['rows']];
    }

    private function departmentName(array $person): string
    {
        return $this->workforce->departmentNames()[$person['department_id']] ?? '-';
    }

    // ── how ready the data is ───────────────────────────────────────────

    /** What is missing from the data, as it affects the figures. @return array<int, array{label: string, detail: string, level: string, where: ?string}> */
    private function readiness(): array
    {
        $items = [];
        $employed = $this->workforce->employedStaff($this->period->to);
        $noStart = $this->workforce->all()->filter(fn ($p) => !$p['left'] && $p['start'] === null)->count();
        $items[] = ['label' => 'Hire dates', 'level' => $noStart ? 'warning' : 'ok', 'where' => null,
            'detail' => $noStart ? "{$noStart} staff who have not left have no hire date or contract start, so they are left out of headcount and tenure." : 'Every current staff member has a hire date or a contract start.'];

        $leavers = $this->workforce->all()->filter(fn ($p) => $p['left']);
        $estimated = $leavers->filter(fn ($p) => $p['end'] !== null && $p['end_source'] !== Workforce::SOURCE_RECORDED)->count();
        $unknown = $leavers->filter(fn ($p) => $p['end'] === null)->count();
        $items[] = ['label' => 'Exit dates', 'level' => ($estimated || $unknown) ? 'warning' : 'ok', 'where' => null,
            'url' => ($estimated || $unknown) && \Illuminate\Support\Facades\Route::has('employee.termination.create') ? route('employee.termination.create', ['past' => 1]) : null,
            'detail' => $leavers->isEmpty() ? 'No one is marked as having left.' : "{$leavers->count()} staff marked Terminated: " . ($leavers->count() - $estimated - $unknown) . " with a recorded exit date, {$estimated} estimated from the last payslip or contract end, {$unknown} with none."];

        $withAttendance = $this->figures()->filter(fn ($f) => $f['has_attendance'])->count();
        $items[] = ['label' => 'Daily attendance', 'level' => $withAttendance === 0 ? 'warning' : ($withAttendance < $this->figures()->count() ? 'info' : 'ok'), 'where' => null,
            'detail' => "{$withAttendance} of {$this->figures()->count()} staff have attendance records in the period. Absenteeism, overtime and capacity use only those."];

        $hr = $this->hrStaff()->count();
        $items[] = ['label' => 'HR staff', 'level' => $hr ? 'ok' : 'warning', 'where' => null,
            'detail' => $hr ? "{$hr} staff member(s) hold an HR position." : 'No one holds the HR position named in config/risk.php.'];

        $salaries = count($this->basicSalaries());
        $items[] = ['label' => 'Contract salaries', 'level' => $salaries < $employed->count() ? 'info' : 'ok', 'where' => null,
            'detail' => "{$salaries} of {$employed->count()} staff employed have an active contract with a salary (used for leave liability)."];

        $commission = count($this->sources->commissionByMonth($this->period->from->startOfMonth(), $this->period->to));
        $items[] = ['label' => 'Income and staff costs', 'level' => $commission === 0 && $this->revenue() === null ? 'warning' : 'ok', 'where' => null,
            'detail' => $commission === 0 && $this->revenue() === null
                ? 'The Returns module has recorded no commission for these months, so income-based figures stay "Needs data". Staff costs come from payroll.'
                : 'Income is read from the Returns module (' . $commission . ' month(s) with commission) and staff costs from payroll: nothing to type.'];

        $months = $this->finance()->count();
        $items[] = ['label' => 'Finance inputs', 'level' => $months === 0 ? 'warning' : 'ok', 'where' => 'risk.finance',
            'detail' => $months === 0 ? 'Nothing is typed under Finance Inputs for these months. The system holds no company expenses, premiums, training or recruitment costs, so HC-ROI, health care cost, training spend and ROI and cost per hire stay "Needs data" until they are typed.' : "{$months} month(s) of figures are typed under Finance Inputs (the ones the system cannot supply)."];

        return $items;
    }

    // ── saved months ────────────────────────────────────────────────────

    /** Work out and save a whole month, so its figures stay as they were. Returns how many metrics were saved. */
    public function snapshot(string $yearMonth, ?CarbonInterface $today = null): int
    {
        $card = $this->scorecard(RiskPeriod::month($yearMonth), $today);
        foreach ($card['metrics'] as $key => $metric) {
            DB::table('risk_metric_snapshots')->updateOrInsert(['period' => $yearMonth, 'metric_key' => $key], [
                'value' => $metric['value'], 'status' => $metric['status'], 'detail' => json_encode(['display' => $metric['display'], 'note' => $metric['note']]), 'taken_at' => now(),
            ]);
        }

        return count($card['metrics']);
    }

    public function hasSnapshot(string $yearMonth): bool
    {
        return Schema::hasTable('risk_metric_snapshots') && DB::table('risk_metric_snapshots')->where('period', $yearMonth)->exists();
    }

    /** @return Collection<string, object> the saved figures of a month, by metric */
    public function snapshotOf(string $yearMonth): Collection
    {
        return Schema::hasTable('risk_metric_snapshots') ? DB::table('risk_metric_snapshots')->where('period', $yearMonth)->get()->keyBy('metric_key') : collect();
    }

    // ── small formatters ────────────────────────────────────────────────

    private function pct(float $value): string
    {
        return $this->num($value, 1) . '%';
    }

    private function num(float $value, int $decimals = 1): string
    {
        $text = number_format($value, $decimals, '.', ',');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
