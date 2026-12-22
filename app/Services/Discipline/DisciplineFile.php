<?php

namespace App\Services\Discipline;

use App\Models\DisciplineCase;
use App\Models\DisciplineInvestigationReport;
use App\Models\EmployeeTermination;

/** Step 10 of HR's process: the complete file of a case, and what is still missing from it. */
class DisciplineFile
{
    public const DISMISSALS = ['Dismissal', 'Summary Dismissal'];

    /**
     * @return array<int, array{label: string, needed: bool, done: bool, note: string}> in the order HR's document lists them
     */
    public function items(DisciplineCase $case): array
    {
        $outcome = $case->outcome()->first();
        $hearing = $case->hearings()->first();
        $minutes = $hearing?->minutes()->first();
        $response = $case->employeeResponse()->first();
        $dismissal = $outcome && in_array($outcome->final_decision ?: $outcome->decision, self::DISMISSALS, true);
        $exit = $dismissal ? $this->exitOf($case) : null;
        $dues = $exit?->dues;

        $item = fn (string $label, bool $done, bool $needed = true, string $note = '') => ['label' => $label, 'needed' => $needed, 'done' => $done, 'note' => $note];

        return [
            $item('the complaint', $case->incidentReports()->exists()),
            $item('witness statements', $case->witnessStatements()->exists(), false, 'if there were witnesses'),
            $item('the investigation report', DisciplineInvestigationReport::where('case_id', $case->id)->exists()),
            $item('evidence', $case->evidence()->exists(), false, 'if there was any'),
            $item('the show cause letter', $case->showCauseNotice()->exists()),
            $item('the employee\'s response', $response !== null, true, $response?->no_response ? 'none was received by the deadline' : ''),
            $item('the hearing notice', $hearing !== null),
            $item('the signed hearing minutes', (bool) $minutes?->approved_at),
            $item('the decision letter', $outcome !== null),
            $item('the separation record', (bool) $exit?->isCompleted(), $dismissal),
            $item('the final dues payment', $dues !== null && $dues->status === 'paid', $dismissal),
            $item('the certificate of service', (bool) $exit?->isCompleted(), $dismissal),
        ];
    }

    /** @return string[] what still has to be done before the case can be closed */
    public function missing(DisciplineCase $case): array
    {
        return array_values(array_map(fn (array $item) => $item['label'], array_filter($this->items($case), fn (array $item) => $item['needed'] && !$item['done'])));
    }

    /** The exit started for this case, if any (a cancelled one does not count). */
    public function exitOf(DisciplineCase $case): ?EmployeeTermination
    {
        return EmployeeTermination::where('discipline_case_id', $case->id)->where(fn ($q) => $q->whereNull('exit_status')->orWhere('exit_status', '!=', EmployeeTermination::CANCELLED))->orderByDesc('id')->first();
    }
}
