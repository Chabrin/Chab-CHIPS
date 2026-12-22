<?php

namespace App\Http\Controllers;

use App\Exports\GenericReportExport;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Services\Performance\PerformanceAccess;
use App\Services\Performance\PerformanceAnalysis;
use App\Services\Performance\PerformanceException;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/**
 * HR > Performance Review > Analysis: one page for an employee's finalised review and one for the whole company (HR and the Directors).
 * What each person may see and change is decided in PerformanceAnalysis.
 */
class PerformanceAnalysisController extends Controller
{
    public function __construct(private PerformanceAnalysis $analysis, private PerformanceAccess $access)
    {
    }

    // ── one employee ────────────────────────────────────────────────────

    public function show(int $id)
    {
        $review = PerformanceReview::findOrFail($id);
        try {
            $data = $this->analysis->employee(Auth::user(), $review);
        } catch (PerformanceException $e) {
            abort_if($e->status() === 403, 403, $e->getMessage());

            return redirect()->route('performance.review', $id)->with('error', $e->getMessage());
        }

        return view('hr.performance.analysis.employee', $data);
    }

    /** The same analysis as a file. It is built from the same data as the page, so each person gets only what they may see. */
    public function employeePdf(int $id)
    {
        $review = PerformanceReview::findOrFail($id);
        try {
            $data = $this->analysis->employee(Auth::user(), $review);
        } catch (PerformanceException $e) {
            abort_if($e->status() === 403, 403, $e->getMessage());

            return redirect()->route('performance.review', $id)->with('error', $e->getMessage());
        }
        $name = Str::slug((string) $data['review']->staff?->full_names);

        return Pdf::loadView('hr.performance.analysis.employee-pdf', $data + ['printedBy' => Auth::user()->name, 'printedAt' => now()])
            ->setPaper('a4')->download('performance-analysis-' . $name . '-' . $data['review']->cycle?->period_end?->format('Y-m-d') . '.pdf');
    }

    public function skills(Request $request, int $id)
    {
        return $this->save($id, 'skills', fn (PerformanceReview $review) => $this->analysis->setSkills(Auth::user(), $review, (array) $request->input('skills', [])), 'The skill areas were saved.');
    }

    public function followUp(Request $request, int $id)
    {
        return $this->save($id, 'follow-ups', fn (PerformanceReview $review) => $this->analysis->setFollowUp(
            Auth::user(), $review, (int) $request->input('owner_id'), (string) $request->input('kind'), (string) $request->input('hash'), (string) $request->input('status')
        ), 'Saved.');
    }

    public function hrAnalysis(Request $request, int $id)
    {
        return $this->save($id, 'hr-analysis', fn (PerformanceReview $review) => $this->analysis->setHrAnalysis(
            Auth::user(), $review, $request->input('hr_analysis'), $request->input('recommendation')
        ), 'The analysis was saved.');
    }

    private function save(int $id, string $anchor, callable $action, string $done)
    {
        $review = PerformanceReview::findOrFail($id);
        $back = redirect()->to(route('performance.analysis.review', $id) . '#' . $anchor);
        try {
            $action($review);
        } catch (PerformanceException $e) {
            abort_if($e->status() === 403, 403, $e->getMessage());

            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', $done);
    }

    // ── the whole company ───────────────────────────────────────────────

    private function allowCompany(): void
    {
        abort_unless(Auth::check() && $this->access->isHr(Auth::user()), 403, 'Only HR and the Directors can see the company analysis.');
    }

    /** The cycle and department asked for; the newest cycle with reviews when none is. */
    private function company(Request $request): ?array
    {
        $cycles = $this->analysis->cycles();
        $cycle = $cycles->firstWhere('id', (int) $request->input('cycle')) ?? $cycles->first();
        if (!$cycle) {
            return null;
        }
        $department = $request->filled('department') ? (int) $request->input('department') : null;

        return $this->analysis->company($cycle, $department) + ['cycles' => $cycles, 'departments' => $this->analysis->departments()];
    }

    public function index(Request $request)
    {
        $this->allowCompany();

        return view('hr.performance.analysis.company', [
            'data' => $this->company($request), 'levels' => $this->analysis->levels(), 'skillAreas' => $this->analysis->skillAreas(),
        ]);
    }

    public function note(Request $request)
    {
        $this->allowCompany();
        $cycle = PerformanceCycle::findOrFail((int) $request->input('cycle'));
        try {
            $this->analysis->setManagementAnalysis(Auth::user(), $cycle, $request->input('management_analysis'));
        } catch (PerformanceException $e) {
            return redirect()->route('performance.analysis.company', ['cycle' => $cycle->id])->with('error', $e->getMessage());
        }

        return redirect()->route('performance.analysis.company', ['cycle' => $cycle->id])->with('success', 'The analysis was saved.');
    }

    public function settings(Request $request)
    {
        $this->allowCompany();
        try {
            $this->analysis->saveLevels((array) $request->input('levels', []));
            $this->analysis->saveSkillAreas(preg_split('/\r\n|\r|\n/', (string) $request->input('skill_areas')));
        } catch (PerformanceException $e) {
            return redirect()->route('performance.analysis.company')->with('error', $e->getMessage());
        }

        return redirect()->route('performance.analysis.company')->with('success', 'The performance levels and skill areas were saved.');
    }

    public function pdf(Request $request)
    {
        $this->allowCompany();
        $data = $this->company($request);
        abort_unless($data, 404, 'There is no review cycle to report on.');

        return Pdf::loadView('hr.performance.analysis.company-pdf', ['data' => $data, 'printedBy' => Auth::user()->name, 'printedAt' => now()])
            ->setPaper('a4', 'landscape')->download('performance-analysis-' . $data['cycle']->period_end->format('Y-m-d') . '.pdf');
    }

    public function excel(Request $request)
    {
        $this->allowCompany();
        $data = $this->company($request);
        abort_unless($data, 404, 'There is no review cycle to report on.');

        $blank = ['', '', '', '', '', ''];
        $line = fn (string $first, mixed $second = '') => [$first, $second, '', '', '', ''];
        $rows = [
            $line('Performance analysis: ' . $data['cycle']->name),
            $line('Printed by ' . Auth::user()->name . ' on ' . now()->format('d M Y H:i')),
            $line('Confidential staff information'),
            $blank,
            ['Department', 'Reviewed', 'Of', 'Average score', 'Change', 'Most common skill gap'],
        ];
        foreach ($data['byDepartment'] as $row) {
            $rows[] = [$row['name'], $row['reviewed'], $row['total'], $row['average'], $row['change'], $row['topSkill']];
        }
        array_push($rows, $blank, $line('Summary'), $line('Reviews finalised', $data['finalised'] . ' of ' . $data['total']), $line('Average score', $data['average']), $line('Appeals', $data['appeals']),
            $blank, $line('Level', 'Staff'));
        foreach ($data['distribution'] as $level) {
            $rows[] = $line($level['label'], $level['count']);
        }
        array_push($rows, $blank, $line('Weakest criteria', 'Average rating'));
        foreach ($data['weakestCriteria'] as $criterion) {
            $rows[] = $line($criterion['name'], $criterion['average']);
        }
        array_push($rows, $blank, $line('Skill gap', 'Staff'));
        foreach ($data['skills'] as $skill => $count) {
            $rows[] = $line($skill, $count);
        }
        array_push($rows, $blank, $line('Training needs raised', $data['training']['total']), $line('Training needs approved', $data['training']['approved']), $line('Training done', $data['training']['done']),
            $line('Goals of the previous cycle assessed', $data['goals']['assessed'] . ' of ' . $data['goals']['set']), $blank, $line("HR's analysis", (string) $data['cycle']->management_analysis));
        // Text typed by people must never run as a formula
        $rows = array_map(fn (array $row) => array_map(fn ($cell) => is_string($cell) && str_starts_with($cell, '=') ? ' ' . $cell : $cell, $row), $rows);

        return Excel::download(new GenericReportExport($rows, 5, 6, ['A' => 40, 'B' => 22, 'C' => 8, 'D' => 16, 'E' => 10, 'F' => 30]), 'performance-analysis-' . $data['cycle']->period_end->format('Y-m-d') . '.xlsx');
    }
}
