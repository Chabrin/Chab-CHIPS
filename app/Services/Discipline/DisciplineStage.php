<?php

namespace App\Services\Discipline;

use App\Models\DisciplineCase;
use App\Models\DisciplineInvestigationReport;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * What may happen when. The page greys out later steps, but the server has to hold the order too: HR's process does not allow a decision
 * without a show cause letter, the employee's chance to answer, a hearing and signed minutes.
 *
 * Steps: 1 report, 2 register, 3 investigator, 4 evidence, 5 witnesses, 6 notes, 7 show cause, 8 response, 9 hearing, 10 minutes,
 * 11 decision, 12 training, 13 history, 14 close. Only 3 to 6 and 12 may be skipped.
 */
class DisciplineStage
{
    public const SKIPPABLE = [3, 4, 5, 6, 12];

    public const CLOSED_STATUS = 42;

    public const STEP_NAMES = [
        1 => 'Create Incident Report', 2 => 'Register Case & Notify HR', 3 => 'Assign Investigator', 4 => 'Upload Evidence', 5 => 'Add Witness Statements',
        6 => 'Record Investigation Notes', 7 => 'Issue Show Cause Notice', 8 => 'Employee Submits Response', 9 => 'Schedule Hearing', 10 => 'Record Hearing Minutes',
        11 => 'Save Final Outcome', 12 => 'Assign Training (Optional)', 13 => 'Update Employee Disciplinary History', 14 => 'Close Case',
    ];

    public function isClosed(DisciplineCase $case): bool
    {
        return (int) $case->current_status_id === self::CLOSED_STATUS || $case->closure()->exists();
    }

    /** The deadline that counts: the latest approved extension, otherwise the one on the letter. */
    public function responseDeadline(DisciplineCase $case): ?CarbonInterface
    {
        $extended = $case->deadlineExtensions()->where('request_status', 'Approved')->whereNotNull('new_deadline')->orderByDesc('id')->value('new_deadline');
        $deadline = $extended ?: $case->showCauseNotice()->first()?->response_deadline;

        return $deadline ? Carbon::parse($deadline) : null;
    }

    /** Null when the action may be done now, otherwise the reason in words. */
    public function refusal(string $action, DisciplineCase $case, ?Request $request = null): ?string
    {
        // An appeal is lodged and decided after the decision, even if the case has been closed meanwhile
        if ($this->isClosed($case) && !in_array($action, ['appeal', 'decide_appeal', 'start_exit'], true)) {
            return 'This case is closed.';
        }
        $step = (int) $case->current_step;
        $outcome = $case->outcome()->first();
        $showCause = $case->showCauseNotice()->first();
        $response = $case->employeeResponse()->first();
        $hearing = $case->hearings()->first();
        $minutes = $hearing?->minutes()->first();
        $notDecided = $outcome ? 'The decision has already been recorded.' : null;

        return match ($action) {
            'register' => $case->registration()->exists() ? 'This case is already registered.' : ($step > 2 ? 'This case is past registration.' : null),
            'assign_investigator' => $step !== 3 ? 'An investigator is assigned at step 3.' : null,
            'suspend' => $notDecided ?? ($case->investigators()->exists() ? null : 'Assign an investigator first.'),
            'evidence' => $notDecided ?? ($step < 4 ? 'Evidence is added from step 4.' : null),
            'witness' => $notDecided ?? ($step < 5 ? 'Witness statements are added from step 5.' : null),
            'note' => $notDecided ?? ($step < 6 ? 'Investigation notes are added from step 6.' : null),
            'findings' => $step < 4 ? 'Record the findings once the case has been investigated.'
                : ($showCause && DisciplineInvestigationReport::where('case_id', $case->id)->exists() ? 'The findings cannot change after the show cause letter.' : null),
            'show_cause' => $this->showCauseRefusal($case, $step, (bool) $showCause),
            'extension', 'extend' => !$showCause ? 'No show cause letter has been issued.' : ($response ? 'The response is already in.' : null),
            'response' => !$showCause ? 'No show cause letter has been issued.' : ($response ? 'A response has already been recorded for this case.' : ($step > 8 ? 'The case has moved past the response.' : null)),
            'no_response' => !$showCause ? 'No show cause letter has been issued.' : ($response ? 'A response has already been recorded for this case.'
                : (now()->lt($this->responseDeadline($case)) ? 'The deadline for the response has not passed yet.' : null)),
            'schedule_hearing' => $hearing ? 'A hearing is already scheduled.' : (!$response ? 'Wait for the employee\'s response, or record that none came by the deadline.' : $notDecided),
            'minutes' => !$hearing ? 'Schedule the hearing first.' : ($minutes ? 'The minutes are already recorded.' : $notDecided),
            'approve_minutes' => !$minutes ? 'Record the minutes first.' : ($minutes->approved_at ? 'The minutes are already signed.' : $notDecided),
            'outcome' => $notDecided ?? (!$minutes ? 'Hold the hearing and record its minutes before the decision.' : (!$minutes->approved_at ? 'The hearing minutes must be signed before the decision.' : null)),
            'training' => $step !== 12 ? 'Training is assigned at step 12, after the decision.' : null,
            'history' => !$outcome ? 'There is no decision to put on the record yet.' : ($step !== 13 ? 'The record is updated at step 13.' : null),
            'escalate' => !app(DisciplineHandling::class)->atDepartment($case) ? 'This case is already with HR.' : ($outcome ? 'The decision is recorded. HR completes the case from here.' : null),
            'take_over' => !app(DisciplineHandling::class)->atDepartment($case) ? 'This case is already with HR.' : ($step >= 13 ? 'HR completes the case from step 13 as the checker; there is nothing to take over.' : null),
            'confirm' => $step !== 2 || $case->registration()->exists() || (int) $case->current_status_id !== 1 ? 'This case is not waiting to be confirmed.' : null,
            'skip' => $this->skipRefusal($step, (int) $request?->input('step_number')),
            'close' => $this->closeRefusal($case, $step, (string) $request?->input('closure_reason'), (string) $request?->input('closure_notes')),
            default => null,
        };
    }

    private function showCauseRefusal(DisciplineCase $case, int $step, bool $issued): ?string
    {
        if ($issued) {
            return 'The show cause letter has already been issued.';
        }
        if ($step !== 7) {
            return 'The show cause letter is issued at step 7.';
        }
        $report = DisciplineInvestigationReport::where('case_id', $case->id)->first();
        if (!$report) {
            return 'Record the investigation findings first.';
        }

        return $report->grounds ? null : 'The findings say there are no grounds. Close the case instead.';
    }

    private function skipRefusal(int $current, int $asked): ?string
    {
        if ($asked !== $current) {
            return 'Only the current step can be skipped.';
        }

        return in_array($asked, self::SKIPPABLE, true) ? null : 'This step is part of a fair process and cannot be skipped.';
    }

    /**
     * A case ends at step 14 with a complete file, or earlier for a stated reason: withdrawn or settled before a decision, no grounds after the
     * investigation, or the employee's answer accepted before a hearing.
     */
    private function closeRefusal(DisciplineCase $case, int $step, string $reason, string $notes): ?string
    {
        $outcome = $case->outcome()->first();
        if ($step >= 14 || $outcome) {
            if ($step < 14) {
                return 'Finish the steps after the decision before closing.';
            }
            $missing = app(DisciplineFile::class)->missing($case);

            return $missing ? 'The file is not complete: ' . implode(', ', $missing) . '.' : null;
        }
        if (trim($notes) === '') {
            return 'Write why the case is being closed early.';
        }
        if (in_array($reason, ['Withdrawn', 'Settled'], true)) {
            return null;
        }
        $noGrounds = DisciplineInvestigationReport::where('case_id', $case->id)->where('grounds', false)->exists();
        $answered = $case->employeeResponse()->exists() && !$case->hearings()->exists();

        return $noGrounds || $answered ? null : 'A case can only be closed early if it is withdrawn or settled, the findings show no grounds, or the employee\'s answer is accepted.';
    }
}
