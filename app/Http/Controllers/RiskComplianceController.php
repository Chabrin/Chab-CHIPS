<?php

namespace App\Http\Controllers;

use App\Exports\GenericReportExport;
use App\Services\Risk\ComplianceChecklist;
use App\Services\Risk\RiskCommittee;
use App\Services\Risk\RiskEscalations;
use App\Services\Risk\RiskFinance;
use App\Services\Risk\RiskFinanceSources;
use App\Services\Risk\RiskMetricDefinitions;
use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use App\Services\Risk\RiskRank;
use App\Services\Risk\RiskTargets;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Risk and Compliance (HR METRICS document): the scorecard of metrics against their targets, the compliance checklist of staff records that need
 * attention, the targets themselves, the monthly finance figures and the exit dates the turnover figures depend on.
 *
 * Permissions: read_risk_compliance (see everything) and update_risk_compliance (change targets, enter finance figures, confirm exit dates).
 * The HR Manager and Directors hold both.
 */
class RiskComplianceController extends Controller
{
    public function __construct(
        private RiskMetrics $metrics,
        private RiskTargets $targets,
        private RiskFinance $finance,
        private RiskFinanceSources $sources,
        private RiskCommittee $committee,
        private RiskEscalations $escalations,
        private ComplianceChecklist $checklist,
    ) {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to use Risk and Compliance.');
    }

    private function tablesReady(): bool
    {
        return Schema::hasTable('risk_metric_targets') && Schema::hasTable('risk_finance_inputs') && Schema::hasTable('risk_metric_snapshots') && Schema::hasColumn('sys_staff', 'exit_date');
    }

    /** Until the migration has run, the pages say so instead of failing. */
    private function notReady()
    {
        return response()->view('risk.not-ready', [], 503);
    }

    // ── the scorecard ───────────────────────────────────────────────────

    public function scorecard(Request $request)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }

        $period = RiskPeriod::fromInput($request->query());
        $card = $this->metrics->scorecard($period);
        $lastMonth = $period->to->startOfMonth()->subDay()->format('Y-m');

        return view('risk.scorecard', [
            'period' => $period,
            'presets' => RiskPeriod::PRESETS,
            'card' => $card,
            'counts' => RiskMetrics::counts($card['metrics']),
            'rankCounts' => RiskMetrics::rankCounts($card['metrics']),
            'committeeNames' => $this->committee->names(),
            'escalations' => $this->escalations->latestByMetric(),
            'isSecretary' => $this->committee->isSecretary(Auth::user()),
            'secretaryName' => $this->committee->secretary()?->staff?->full_names,
            'groups' => RiskMetricDefinitions::GROUPS,
            'saved' => $this->metrics->snapshotOf($lastMonth),
            'savedMonth' => CarbonImmutable::createFromFormat('!Y-m', $lastMonth)->format('F Y'),
            'canChange' => Auth::user()->isAbleTo('update_risk_compliance'),
        ]);
    }

    public function metric(Request $request, string $key)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }

        $period = RiskPeriod::fromInput($request->query());
        $detail = $this->metrics->detail($key, $period);
        abort_unless($detail, 404);

        return view('risk.metric', ['period' => $period, 'detail' => $detail, 'key' => $key, 'definition' => RiskMetricDefinitions::get($key)]);
    }

    // ── the checklist ───────────────────────────────────────────────────

    public function checklist()
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }
        $checks = $this->checklist->run();

        return view('risk.checklist', ['checks' => $checks, 'counts' => ComplianceChecklist::counts($checks), 'canChange' => Auth::user()->isAbleTo('update_risk_compliance')]);
    }

    // ── the targets ─────────────────────────────────────────────────────

    public function targets()
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }

        $rows = [];
        foreach (RiskMetricDefinitions::all() as $key => $definition) {
            $rows[$key] = $definition + ['key' => $key, 'effective' => $this->targets->effective($key), 'defaults' => $this->targets->defaults($key), 'custom' => $this->targets->isCustom($key),
                'fields' => $this->targets->editableFields($key), 'describe' => $this->targets->describe($key)];
        }

        return view('risk.targets', ['rows' => $rows, 'groups' => RiskMetricDefinitions::GROUPS, 'history' => $this->targets->history(), 'canChange' => Auth::user()->isAbleTo('update_risk_compliance')]);
    }

    public function saveTarget(Request $request)
    {
        $this->allow('update_risk_compliance');
        $key = (string) $request->input('metric');
        abort_unless(RiskMetricDefinitions::get($key), 404);

        $changed = $this->targets->save($key, $request->all(), Auth::id());
        $name = RiskMetricDefinitions::get($key)['name'];

        return redirect()->to(route('risk.targets') . '#metric-' . $key)->with('success', $changed > 0 ? "The numbers for {$name} were saved." : "Nothing changed for {$name}.");
    }

    public function resetTarget(string $key)
    {
        $this->allow('update_risk_compliance');
        abort_unless(RiskMetricDefinitions::get($key), 404);

        $changed = $this->targets->reset($key, Auth::id());

        return redirect()->to(route('risk.targets') . '#metric-' . $key)->with('success', $changed > 0 ? RiskMetricDefinitions::get($key)['name'] . ' is back to the default numbers.' : 'It already uses the default numbers.');
    }

    // ── the Risk Committee ──────────────────────────────────────────────

    public function committee()
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady() || !$this->committee->tableExists()) {
            return $this->notReady();
        }

        return view('risk.committee', [
            'members' => $this->committee->members(), 'candidates' => $this->committee->candidates(), 'performanceCount' => $this->committee->performanceReviewCount(),
            'escalations' => $this->escalations->all(),
            'isSecretary' => $this->committee->isSecretary(Auth::user()),
            'canChange' => Auth::user()->isAbleTo('update_risk_compliance'),
        ]);
    }

    public function addCommitteeMember(Request $request)
    {
        $this->allow('update_risk_compliance');
        $this->committee->add((int) $request->input('staff_id'), Auth::id());

        return redirect()->route('risk.committee')->with('success', 'The staff member was added to the Risk Committee.');
    }

    public function removeCommitteeMember(int $id)
    {
        $this->allow('update_risk_compliance');
        $name = $this->committee->remove($id);

        return redirect()->route('risk.committee')->with($name ? 'success' : 'error', $name ? "{$name} was taken off the Risk Committee." : 'That member is not on the Risk Committee any more.');
    }

    public function makeSecretary(int $id)
    {
        $this->allow('update_risk_compliance');
        try {
            $member = $this->committee->setSecretary($id);
        } catch (ValidationException $e) {
            return redirect()->route('risk.committee')->with('error', $e->errors()['member'][0]);
        }

        return redirect()->route('risk.committee')->with('success', $member->staff?->full_names . ' is now the committee secretary and the only one who writes down decisions.');
    }

    public function copyCommittee()
    {
        $this->allow('update_risk_compliance');
        $added = $this->committee->copyFromPerformanceReview(Auth::id());

        return redirect()->route('risk.committee')->with('success', $added > 0
            ? $added . ($added === 1 ? ' person was' : ' people were') . ' copied from the Performance Review committee.'
            : 'Nobody to copy: everyone on the Performance Review committee is already here, or it has no one who is still employed.');
    }

    // ── escalating a critical risk, and the decision ────────────────────

    /** Send a Critical measure to the Risk Committee: the bell goes out now and the card remembers it. */
    public function escalate(Request $request)
    {
        $this->allow('update_risk_compliance');
        if (!$this->tablesReady() || !$this->escalations->tableExists()) {
            return $this->notReady();
        }
        $period = RiskPeriod::fromInput($request->input());
        $key = (string) $request->input('metric');
        $metric = $this->metrics->scorecard($period)['metrics'][$key] ?? null;
        abort_unless($metric, 404);
        $back = route('risk.scorecard', $period->query()) . '#metric-' . $key;

        try {
            $escalation = $this->escalations->escalate($metric, $period, Auth::user());
        } catch (ValidationException $e) {
            return redirect($back)->with('error', $e->errors()['metric'][0]);
        }
        $told = $escalation->notified_count;

        return redirect($back)->with('success', $metric['name'] . ' was escalated to the Risk Committee. ' . ($told > 0
            ? $told . ($told === 1 ? ' person was' : ' people were') . ' told on the bell. Write down the committee\'s decision on the card once it is taken.'
            : 'Nobody else has a working login to tell, so tell the committee yourself. Write down the decision on the card once it is taken.'));
    }

    /**
     * Write down what the committee decided, from the card or from the committee page. Only the committee secretary may, so there is one
     * conclusion; once it is written it can only be amended, with a reason.
     */
    public function decideEscalation(Request $request, int $id)
    {
        $this->allow('read_risk_compliance');
        abort_unless($this->committee->isSecretary(Auth::user()), 403, 'Only the Risk Committee secretary writes down the decision.');
        if (!$this->tablesReady() || !$this->escalations->tableExists()) {
            return $this->notReady();
        }
        try {
            $escalation = $this->escalations->decide($id, (string) $request->input('decision_note'), Auth::user(), $request->input('reason'));
        } catch (ValidationException $e) {
            return back()->with('error', $e->errors()['decision_note'][0]);
        }

        return redirect(url()->previous() . '#escalation-' . $escalation->id)->with('success', 'The decision on ' . $escalation->metric_name . ' was written down.');
    }

    // ── the finance figures ─────────────────────────────────────────────

    public function finance(Request $request)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }

        $month = (string) $request->query('month', CarbonImmutable::today()->subMonthNoOverflow()->format('Y-m'));
        try {
            CarbonImmutable::createFromFormat('!Y-m', $month);
        } catch (\Throwable) {
            $month = CarbonImmutable::today()->subMonthNoOverflow()->format('Y-m');
        }

        return view('risk.finance', [
            'month' => $month, 'row' => $this->finance->find($month), 'fields' => RiskFinance::FIELDS, 'groups' => RiskFinance::GROUPS, 'guide' => RiskFinance::GUIDE,
            'pulled' => $this->sources->forMonth($month), 'entered' => $this->finance->all(),
            'canChange' => Auth::user()->isAbleTo('update_risk_compliance'),
        ]);
    }

    public function saveFinance(Request $request)
    {
        $this->allow('update_risk_compliance');
        $month = (string) $request->input('month');
        $this->finance->save($month, $request->all(), Auth::id());

        return redirect()->route('risk.finance', ['month' => $month])->with('success', 'The figures for ' . CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y') . ' were saved.');
    }

    // ── one metric's "See who" list, to take away ───────────────────────

    /** The word for a metric that has no rank. */
    private static function rankWord(array $metric): string
    {
        return $metric['rank'] ? RiskRank::LABELS[$metric['rank']] : RiskRank::NO_RANK[$metric['status']];
    }

    public function exportMetricPdf(Request $request, string $key)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }
        $report = $this->metricReport($request, $key);

        return Pdf::loadView('risk.metric-pdf', $report)->setPaper('a4', 'landscape')->download($report['filename'] . '.pdf');
    }

    public function exportMetricExcel(Request $request, string $key)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }
        $report = $this->metricReport($request, $key);
        $columns = $report['detail']['columns'];
        $blank = array_fill(0, count($columns), '');
        $line = fn (string $text) => array_replace($blank, [0 => $text]);

        // The column headings are the 7th row
        $rows = [
            $line($report['detail']['title'] . ': who is behind the figure'),
            $line('Period: ' . $report['period']->label() . ' (as at ' . $report['as_of']->format('d M Y') . ')'),
            $line('Figure: ' . $report['metric']['display'] . ' - ' . $report['statusWord']),
            $line($report['detail']['intro']),
            $line('Confidential staff information. Printed by ' . $report['printedBy'] . ' on ' . $report['printedAt']->format('d M Y H:i')),
            $blank,
            $columns,
        ];
        foreach ($report['detail']['rows'] as $row) {
            $rows[] = array_map(fn ($cell) => self::excelCell($cell), $row);
        }
        if (!$report['detail']['rows']) {
            $rows[] = $line('There is nobody to list for this period.');
        }
        $widths = [];
        foreach (array_keys($columns) as $index) {
            $widths[chr(ord('A') + $index)] = $index === 0 ? 38 : 22;
        }

        return Excel::download(new GenericReportExport($rows, 7, count($columns), $widths), $report['filename'] . '.xlsx');
    }

    /** What a "See who" page shows, with the figure it stands behind, for the two downloads. */
    private function metricReport(Request $request, string $key): array
    {
        $period = RiskPeriod::fromInput($request->query());
        $detail = $this->metrics->detail($key, $period);
        abort_unless($detail, 404);
        $card = $this->metrics->scorecard($period);
        $metric = $card['metrics'][$key];

        return [
            'period' => $period, 'detail' => $detail, 'metric' => $metric, 'statusWord' => self::rankWord($metric), 'as_of' => $card['as_of'],
            'printedBy' => Auth::user()?->name ?? 'unknown', 'printedAt' => now(),
            'filename' => Str::slug($detail['title']) . '-' . $period->to->format('Y-m-d'),
        ];
    }

    /** A cell for Excel: amounts written with commas become numbers that can be added up, and text from a record can never run as a formula. */
    private static function excelCell($cell)
    {
        if (!is_string($cell)) {
            return $cell;
        }
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $cell)) {
            return (float) str_replace(',', '', $cell);
        }

        return str_starts_with($cell, '=') ? ' ' . $cell : $cell;
    }

    // ── the report ──────────────────────────────────────────────────────

    public function exportPdf(Request $request)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }
        $period = RiskPeriod::fromInput($request->query());
        $card = $this->metrics->scorecard($period);
        $checks = $this->checklist->run();

        $pdf = Pdf::loadView('risk.pdf', [
            'card' => $card, 'counts' => RiskMetrics::counts($card['metrics']), 'rankCounts' => RiskMetrics::rankCounts($card['metrics']), 'committeeNames' => $this->committee->names(),
            'groups' => RiskMetricDefinitions::GROUPS, 'checks' => $checks, 'checkCounts' => ComplianceChecklist::counts($checks),
            'generatedBy' => Auth::user()?->name, 'generatedAt' => now(),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('risk-and-compliance-' . $period->to->format('Y-m-d') . '.pdf');
    }

    public function exportExcel(Request $request)
    {
        $this->allow('read_risk_compliance');
        if (!$this->tablesReady()) {
            return $this->notReady();
        }
        $period = RiskPeriod::fromInput($request->query());
        $card = $this->metrics->scorecard($period);
        $checks = $this->checklist->run();

        $rows = [
            ['Risk and Compliance scorecard', '', '', '', '', '', ''],
            ['Period: ' . $period->label() . ' (as at ' . $card['as_of']->format('d M Y') . ')', '', '', '', '', '', ''],
            ['Printed by ' . (Auth::user()?->name ?? 'unknown') . ' on ' . now()->format('d M Y H:i'), '', '', '', '', '', ''],
            ['', '', '', '', '', '', ''],
            ['Group', 'Metric', 'Figure', 'Rank', 'Working', 'Target and red line', 'Formula'],
        ];
        foreach ($card['metrics'] as $metric) {
            $rows[] = [RiskMetricDefinitions::GROUPS[$metric['group']], $metric['name'], $metric['display'], strtoupper(self::rankWord($metric)), (string) $metric['working'], (string) ($metric['target_line'] ?: $metric['target_now']), $metric['formula']];
        }
        $rows[] = ['', '', '', '', '', '', ''];
        $rows[] = ['Compliance checklist', 'Staff member', 'Staff number', 'Detail', 'Severity', '', ''];
        foreach ($checks as $check) {
            if ($check['state'] === 'needs_data') {
                $rows[] = [$check['title'], 'Needs data', '', (string) $check['note'], $check['severity'], '', ''];
            }
            foreach ($check['rows'] as $row) {
                $rows[] = [$check['title'], $row['name'], (string) $row['number'], $row['detail'], $check['severity'], '', ''];
            }
        }

        return Excel::download(new GenericReportExport($rows, 5, 7, ['A' => 34, 'B' => 38, 'C' => 44, 'D' => 14, 'E' => 46, 'F' => 40, 'G' => 70]), 'risk-and-compliance-' . $period->to->format('Y-m-d') . '.xlsx');
    }
}

