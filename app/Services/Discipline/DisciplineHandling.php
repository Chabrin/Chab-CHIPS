<?php

namespace App\Services\Discipline;

use App\Jobs\SendDisciplineNotification;
use App\Models\Department;
use App\Models\DisciplineActivityLog;
use App\Models\DisciplineCase;
use App\Models\DisciplineIncidentReport;
use App\Models\DisciplineWitnessStatement;
use App\Models\Staff;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Who handles a disciplinary case: the head of the accused's department, or HR.
 *
 * A new case goes to the head of the department of the employee it is about. It goes straight to HR when that cannot work: no head is
 * selected, the head is the employee or took part in the complaint (the alternate then takes it, if the alternate is clear of it too), the
 * employee has no department, the incident is serious, or the police are involved. Cases opened before this existed stay with HR.
 *
 * The head runs steps 2 to 12 and may decide up to a Final Warning. HR sees every case, and runs steps 13 and 14 as the checker. A case moves
 * to HR when the head escalates it, when HR takes it over, or by itself on a conflict of interest, a heavier sanction, or a stall. It never
 * goes back: HR finishes it, and the head can only read it.
 */
class DisciplineHandling
{
    public const HR = 'hr';

    public const DEPARTMENT = 'department';

    /** Incidents that skip the department. */
    public const HR_SEVERITIES = ['Serious', 'Gross Misconduct'];

    /** What the head may decide. A heavier sanction is recommended by the head and decided by HR. */
    public const HEAD_MAY_DECIDE = ['No Action', 'Caution', 'Verbal Warning', 'Written Warning', 'Final Warning'];

    public const KINDS = [
        'head' => 'Escalated by the head of department',
        'hr_takeover' => 'Taken over by HR',
        'conflict' => 'Conflict of interest',
        'sanction' => 'Sanction above what the head may decide',
        'stalled' => 'No movement',
    ];

    public function __construct(private DepartmentHeads $heads, private DisciplineCalendar $calendar)
    {
    }

    public function atDepartment(DisciplineCase $case): bool
    {
        return $case->handling_level === self::DEPARTMENT;
    }

    /** Is this person the head (or alternate) who handles the case? Whether the case is still with them is atDepartment's question. */
    public function isHandler(int $staffId, DisciplineCase $case): bool
    {
        return $staffId > 0 && (int) $case->head_staff_id === $staffId;
    }

    /**
     * Where a new case goes. Returns the columns to store, and the words for the timeline.
     *
     * @return array{handling_level: string, department_id: ?int, head_staff_id: ?int, routed_reason: ?string, summary: string}
     */
    public function route(?Staff $accused, ?string $severity, bool $policeInvolved, ?int $reporterStaffId): array
    {
        $department = $accused?->department_id ? Department::find($accused->department_id) : null;
        $toHr = fn (string $reason) => [
            'handling_level' => self::HR, 'department_id' => $department?->id, 'head_staff_id' => null, 'routed_reason' => $reason, 'summary' => "Sent to HR: {$reason}",
        ];

        if (!$department) {
            return $toHr('The employee has no department on record.');
        }
        if (in_array($severity, self::HR_SEVERITIES, true)) {
            return $toHr("The incident is {$severity}; these are handled by HR.");
        }
        if ($policeInvolved) {
            return $toHr('The police are involved.');
        }
        if (!($head = $this->heads->headOf($department))) {
            return $toHr($this->heads->problem($department) . " for {$department->department_name}.");
        }
        if ((int) $head->id === (int) $accused->id) {
            return $toHr("The head of {$department->department_name} is the employee the case is about.");
        }

        $handler = $head;
        if ($reporterStaffId && (int) $head->id === $reporterStaffId) {
            $alternate = $this->heads->alternateOf($department);
            if (!$alternate || (int) $alternate->id === (int) $accused->id || (int) $alternate->id === $reporterStaffId) {
                return $toHr("The head of {$department->department_name} reported the incident and there is no one to take their place.");
            }
            $handler = $alternate;
        }

        return [
            'handling_level' => self::DEPARTMENT, 'department_id' => (int) $department->id, 'head_staff_id' => (int) $handler->id, 'routed_reason' => null,
            'summary' => "Sent to {$handler->full_names}, " . ($handler->is($head) ? 'head' : 'alternate head') . " of {$department->department_name}.",
        ];
    }

    /** Why the handling head cannot keep the case: the employee, the person who reported it, or a witness. Null when there is no conflict. */
    public function conflictOf(DisciplineCase $case): ?string
    {
        $head = (int) $case->head_staff_id;
        if ($head <= 0) {
            return null;
        }
        if ($head === (int) $case->staff_id) {
            return 'The head of department is the employee the case is about.';
        }
        if (DisciplineIncidentReport::where('case_id', $case->id)->where('reported_by', $head)->exists()) {
            return 'The head of department reported the incident.';
        }
        if (DisciplineWitnessStatement::where('case_id', $case->id)->where('witness_staff_id', $head)->exists()) {
            return 'The head of department is a witness.';
        }

        return null;
    }

    /** Moves the case to HR by itself when the head has a conflict. Returns whether it did. */
    public function escalateOnConflict(DisciplineCase $case): bool
    {
        if (!$this->atDepartment($case) || !($reason = $this->conflictOf($case))) {
            return false;
        }
        $this->escalate($case, 'conflict', $reason, null);

        return true;
    }

    /**
     * Moves the case to HR for good and writes it on the timeline. $userId is the person who did it, or null when the system did.
     * A recommendation (the head's advice on a sanction they may not decide) is kept on the case for HR.
     */
    public function escalate(DisciplineCase $case, string $kind, string $reason, ?int $userId, ?array $recommendation = null): void
    {
        $case->update([
            'handling_level' => self::HR,
            'escalated_at' => now(),
            'escalated_by' => $userId,
            'escalation_kind' => $kind,
            'escalation_reason' => $reason,
            'recommended_decision' => $recommendation['decision'] ?? $case->recommended_decision,
            'recommendation_notes' => $recommendation['notes'] ?? $case->recommendation_notes,
        ]);
        $this->log($case, 'Case Escalated', (self::KINDS[$kind] ?? $kind) . ': ' . $reason, $userId, ['kind' => $kind, 'head_staff_id' => $case->head_staff_id]);
        SendDisciplineNotification::dispatch($case, (int) $case->current_step, $kind === 'hr_takeover' ? 'case_taken_over' : 'case_escalated')->afterCommit();
    }

    /** The day the case last moved: its latest entry on the timeline, pushed forward over any time it is waiting for the employee or a date. */
    public function idleSince(DisciplineCase $case): CarbonInterface
    {
        $last = DisciplineActivityLog::where('case_id', $case->id)->max('performed_at');
        $since = Carbon::parse($last ?: $case->date_time);
        $later = function (?CarbonInterface $day) use (&$since) {
            if ($day && $day->gt($since)) {
                $since = $day->copy();
            }
        };

        // The employee has until the deadline to answer the show cause letter
        if ($case->showCauseNotice()->exists() && !$case->employeeResponse()->exists()) {
            $later(app(DisciplineStage::class)->responseDeadline($case));
        }
        // The hearing has a date; the case waits for it
        $hearing = $case->hearings()->first();
        if ($hearing && $hearing->hearing_date && !$hearing->minutes()->exists()) {
            $later(Carbon::parse($hearing->hearing_date));
        }
        // After the decision the employee can appeal until the window closes
        $outcome = $case->outcome()->first();
        if ($outcome && $outcome->appeal_deadline && !$this->calendar->appealWindowClosed($outcome)) {
            $later(Carbon::parse($outcome->appeal_deadline)->endOfDay());
        }

        return $since;
    }

    public function isStalled(DisciplineCase $case, ?CarbonInterface $today = null): bool
    {
        $days = (int) config('discipline.head_idle_working_days', 7);

        return $this->calendar->addWorkingDays($this->idleSince($case), $days)->lte(($today ?? now())->copy()->startOfDay());
    }

    /** Every case open at a department that has not moved for the working days allowed goes to HR. Returns the case numbers. */
    public function escalateStalled(bool $dryRun = false): array
    {
        $moved = [];
        // Pending (1) or open (5); a closed or rejected case is finished
        $cases = DisciplineCase::where('handling_level', self::DEPARTMENT)->whereIn('current_status_id', [1, 5])->whereNull('closed_at')->get();
        foreach ($cases as $case) {
            // From step 13 the case is HR's to finish as the checker
            if ((int) $case->current_step >= 13 || !$this->isStalled($case)) {
                continue;
            }
            $days = (int) config('discipline.head_idle_working_days', 7);
            if (!$dryRun) {
                $this->escalate($case, 'stalled', "The case did not move for {$days} working days.", null);
            }
            $moved[] = $case->case_number;
        }

        return $moved;
    }

    /** One line for the timeline. A failing entry must never break the step, so it is logged and swallowed. */
    public function log(DisciplineCase $case, string $type, string $description, ?int $userId, ?array $metadata = null): void
    {
        try {
            DisciplineActivityLog::create([
                'case_id' => $case->id, 'step_number' => (int) $case->current_step, 'step_name' => DisciplineStage::STEP_NAMES[(int) $case->current_step] ?? 'Unknown Step',
                'activity_type' => $type, 'activity_description' => $description, 'performed_by' => $userId ?? 0, 'metadata' => $metadata ? json_encode($metadata) : null,
            ]);
        } catch (\Throwable $e) {
            Log::error("Could not write the timeline of case {$case->case_number}: " . $e->getMessage());
        }
    }
}
