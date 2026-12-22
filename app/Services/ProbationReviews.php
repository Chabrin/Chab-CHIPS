<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\DocumentType;
use App\Models\EmployeeDocument;
use App\Models\Notification;
use App\Models\PerformanceSupervisorAssignment;
use App\Models\ProbationEvent;
use App\Models\ProbationReview;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserStaffLink;
use App\Services\Performance\PerformanceAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Probation review and outcome (UAT A4).
 *
 * The probation period is on the contract (probation_months, probation_end). A month before it ends HR, the Directors and the line
 * manager get a bell reminder, repeated weekly and again at 14 and 7 days, until a review meeting date is entered. After the meeting HR
 * first records that it really took place (when, who attended, and the minutes or an attendance sheet), or that it did not and a new date
 * is needed. Only then can HR record one outcome: Confirm, Extend (only with the employee's signed agreement, never beyond 12 months in total) or Terminate (reasons,
 * notice date and the letter; HR then completes the termination in the Employee Termination module). If the end date passes with no
 * decision the record turns red and HR is alerted. Everything that happens is kept in a history.
 */
class ProbationReviews
{
    public const STAGE_UPCOMING = 'upcoming';

    public const STAGE_NEEDS_MEETING = 'needs_meeting';

    public const STAGE_MEETING_SET = 'meeting_set';

    /** The day of the meeting has come and HR has not yet recorded that it took place. */
    public const STAGE_MEETING_DUE = 'meeting_due';

    /** HR has recorded that the meeting took place (who attended, with the minutes): the decision can now be recorded. */
    public const STAGE_MEETING_HELD = 'meeting_held';

    public const STAGE_OVERDUE = 'overdue';

    public const STAGE_CONFIRMED = 'confirmed';

    public const STAGE_TERMINATED = 'terminated';

    public const NOTIFY_DUE = 'ProbationReviewDue';

    public const NOTIFY_OVERDUE = 'ProbationDecisionOverdue';

    public const NOTIFY_MEETING = 'ProbationMeetingScheduled';

    public const DOC_EVALUATION = 'Probation Evaluation Form';

    public const DOC_AGREEMENT = 'Probation Extension Agreement';

    public const DOC_LETTER = 'Probation Termination Letter';

    public const DOC_MINUTES = 'Probation Meeting Minutes';

    private const LABELS = [
        self::STAGE_UPCOMING => ['In progress', 'secondary'],
        self::STAGE_NEEDS_MEETING => ['Schedule the review meeting', 'warning'],
        self::STAGE_MEETING_SET => ['Meeting scheduled', 'primary'],
        self::STAGE_MEETING_DUE => ['Meeting due: record that it was held', 'warning'],
        self::STAGE_MEETING_HELD => ['Meeting held: record the decision', 'info'],
        self::STAGE_OVERDUE => ['Overdue: no decision', 'danger'],
        self::STAGE_CONFIRMED => ['Confirmed', 'success'],
        self::STAGE_TERMINATED => ['Termination recorded', 'dark'],
    ];

    /** The order open reviews are listed in: what needs attention first. */
    private const ORDER = [
        self::STAGE_OVERDUE => 0, self::STAGE_NEEDS_MEETING => 1, self::STAGE_MEETING_DUE => 2, self::STAGE_MEETING_HELD => 3, self::STAGE_MEETING_SET => 4, self::STAGE_UPCOMING => 5,
    ];

    public function __construct(private PerformanceAccess $access)
    {
    }

    // ── where a probation stands ────────────────────────────────────────

    /** The contracts whose probation is still open: a probation end date, an active contract, someone still employed, and no decision yet. */
    public function openContracts()
    {
        return Contract::query()
            ->whereNotNull('probation_end')
            ->where('current_status_id', 5)
            ->whereHas('employee', fn ($staff) => $staff->whereIn('current_status_id', [1, 2, 4]))
            ->whereDoesntHave('probationReview', fn ($review) => $review->whereNotNull('outcome'));
    }

    /**
     * Where one contract's probation stands today.
     *
     * @return array{stage: string, label: string, colour: string, end: ?CarbonImmutable, starts_on: ?CarbonImmutable, days_left: ?int, held_at: ?\Illuminate\Support\Carbon,
     *               overdue: bool, meeting_at: ?\Illuminate\Support\Carbon, review: ?ProbationReview}
     */
    public function state(Contract $contract, ?CarbonInterface $today = null): array
    {
        // The moment counts as well as the day: a meeting at 15:40 is not due at 15:39. A date with no time (as the tests and reports pass) means midnight.
        $moment = $today ? CarbonImmutable::instance($today) : CarbonImmutable::now();
        $today = $moment->startOfDay();
        $review = $contract->relationLoaded('probationReview') ? $contract->probationReview : $contract->probationReview()->first();
        $end = $contract->probation_end ? CarbonImmutable::parse($contract->probation_end)->startOfDay() : null;
        $startsOn = $end ? $end->subMonthsNoOverflow((int) config('probation.reminder_lead_months', 1)) : null;
        $meeting = $review?->meeting_at;

        $stage = match (true) {
            $review?->outcome === ProbationReview::CONFIRMED => self::STAGE_CONFIRMED,
            $review?->outcome === ProbationReview::TERMINATED => self::STAGE_TERMINATED,
            $end !== null && $end->lt($today) => self::STAGE_OVERDUE,
            $meeting !== null && $review?->meeting_held_at !== null => self::STAGE_MEETING_HELD,
            $meeting !== null && $meeting->lte($moment) => self::STAGE_MEETING_DUE,
            $meeting !== null => self::STAGE_MEETING_SET,
            $startsOn !== null && $startsOn->lte($today) => self::STAGE_NEEDS_MEETING,
            default => self::STAGE_UPCOMING,
        };

        return [
            'stage' => $stage,
            'label' => self::LABELS[$stage][0],
            'colour' => self::LABELS[$stage][1],
            'end' => $end,
            'starts_on' => $startsOn,
            'days_left' => $end ? (int) $today->diffInDays($end, false) : null,
            'overdue' => $stage === self::STAGE_OVERDUE,
            'meeting_at' => $meeting,
            'held_at' => $review?->meeting_held_at,
            'review' => $review,
        ];
    }

    /**
     * The open probations with where each stands, what needs attention first.
     *
     * @return Collection<int, array{contract: Contract, staff: Staff, state: array}>
     */
    public function openRows(?string $stage = null, ?CarbonInterface $today = null): Collection
    {
        $rows = $this->openContracts()->with(['employee', 'position', 'probationReview'])->get()
            ->map(fn (Contract $contract) => ['contract' => $contract, 'staff' => $contract->employee, 'state' => $this->state($contract, $today)])
            ->when($stage, fn (Collection $all) => $all->filter(fn ($row) => $row['state']['stage'] === $stage));

        return $rows->sortBy(fn ($row) => [self::ORDER[$row['state']['stage']] ?? 9, $row['state']['end']?->timestamp ?? PHP_INT_MAX])->values();
    }

    /** Decisions recorded in the last year, newest first. */
    public function decidedRows(int $days = 365): Collection
    {
        return ProbationReview::query()->whereNotNull('outcome')->where('outcome_at', '>=', now()->subDays($days))
            ->with(['contract.position', 'staff', 'decider'])->orderByDesc('outcome_at')->get()
            ->filter(fn (ProbationReview $review) => $review->contract && $review->staff)
            ->map(fn (ProbationReview $review) => ['contract' => $review->contract, 'staff' => $review->staff, 'state' => $this->state($review->contract)])->values();
    }

    /** Recent contracts of staff still employed with no probation period recorded, so HR can check whether one applies. */
    public function noProbationRecorded(?CarbonInterface $today = null): Collection
    {
        $since = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->subMonthsNoOverflow((int) config('probation.look_back_months', 12));

        return Contract::query()->where('current_status_id', 5)->whereNull('probation_months')->whereNull('probation_end')
            ->whereDate('date_start', '>=', $since->toDateString())
            ->whereHas('employee', fn ($staff) => $staff->whereIn('current_status_id', [1, 2, 4]))
            ->with(['employee', 'position'])->orderByDesc('date_start')->get();
    }

    /** The newest contract of a staff member that has a probation period, for their profile. */
    public function forStaff(int $staffId): ?array
    {
        if (!Schema::hasTable('hr_probation_reviews')) {
            return null;
        }
        $contract = Contract::where('staff_id', $staffId)->whereNotNull('probation_end')->orderByDesc('date_start')->orderByDesc('id')->first();

        return $contract ? ['contract' => $contract, 'state' => $this->state($contract)] : null;
    }

    /** The open tasks for the dashboard: overdue, waiting for a meeting, or meeting held and waiting for the decision. */
    public function dashboardTasks(int $limit = 6): array
    {
        $none = ['count' => 0, 'overdue' => 0, 'rows' => collect()];
        if (!Schema::hasTable('hr_probation_reviews')) {
            return $none;
        }
        try {
            $rows = $this->openRows()->filter(fn ($row) => in_array($row['state']['stage'], [self::STAGE_OVERDUE, self::STAGE_NEEDS_MEETING, self::STAGE_MEETING_DUE, self::STAGE_MEETING_HELD], true))->values();
        } catch (\Throwable $exception) {
            report($exception);

            return $none;
        }

        return [
            'count' => $rows->count(),
            'overdue' => $rows->filter(fn ($row) => $row['state']['stage'] === self::STAGE_OVERDUE)->count(),
            'rows' => $rows->take($limit),
        ];
    }

    /** The staff member's line manager: the named supervisor or the only holder of the reports-to position who has a login. Null when there is none. */
    public function lineManager(Staff $staff): ?Staff
    {
        try {
            $assigned = Schema::hasTable('performance_supervisor_assignments')
                ? PerformanceSupervisorAssignment::where('staff_id', $staff->id)->value('supervisor_staff_id') : null;
            $route = $this->access->route($staff, $assigned ? (int) $assigned : null);

            return $route['supervisor_staff_id'] ? Staff::find($route['supervisor_staff_id']) : null;
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    // ── the meeting ─────────────────────────────────────────────────────

    /**
     * Enter or move the review meeting. This is what ends the reminders.
     *
     * @param  int[]  $attendeeStaffIds  staff invited besides whoever HR adds later; each one with a login is told in the bell
     */
    public function scheduleMeeting(Contract $contract, CarbonInterface $at, ?string $venue, array $attendeeStaffIds, ?int $userId): ProbationReview
    {
        $this->assertOpen($contract, 'meeting_at');
        $state = $this->state($contract);
        if ($state['held_at'] !== null) {
            throw ValidationException::withMessages(['meeting_at' => ['The meeting has already been recorded as held, so it cannot be moved. Record the decision.']]);
        }
        if ($state['end'] && $state['end']->gte(CarbonImmutable::today()) && CarbonImmutable::instance($at)->startOfDay()->gt($state['end'])) {
            throw ValidationException::withMessages(['meeting_at' => ['The meeting must be on or before the day probation ends (' . $state['end']->format('d M Y') . ').']]);
        }

        // A meeting before the contract starts could never be recorded as held (it cannot be before the start), so it is refused here
        $contractStart = $contract->date_start ? CarbonImmutable::parse($contract->date_start)->startOfDay() : null;
        if ($contractStart && CarbonImmutable::instance($at)->lt($contractStart)) {
            throw ValidationException::withMessages(['meeting_at' => ['The meeting cannot be before the contract starts on ' . $contractStart->format('d M Y') . '.']]);
        }

        $attendees = Staff::whereIn('id', array_unique(array_map('intval', $attendeeStaffIds)))->orderBy('full_names')->get(['id', 'full_names'])
            ->map(fn (Staff $staff) => ['staff_id' => (int) $staff->id, 'name' => $staff->full_names])->values()->all();
        $venue = $venue !== null && trim($venue) !== '' ? mb_substr(trim($venue), 0, 255) : null;

        $review = DB::transaction(function () use ($contract, $at, $venue, $attendees, $userId) {
            $review = $this->review($contract);
            $moved = $review->meeting_at !== null;
            $previous = $review->meeting_at?->format('d M Y H:i');
            $review->update([
                'meeting_at' => $at, 'meeting_venue' => $venue, 'meeting_attendees' => $attendees,
                'meeting_scheduled_by' => $userId, 'meeting_scheduled_at' => now(),
            ]);
            $this->record($contract, $moved ? ProbationEvent::MEETING_RESCHEDULED : ProbationEvent::MEETING_SCHEDULED,
                ($moved ? 'Review meeting moved from ' . $previous . ' to ' : 'Review meeting scheduled for ') . CarbonImmutable::instance($at)->format('d M Y \a\t H:i') . ($venue ? ", {$venue}" : '') . '.',
                ['attendees' => array_column($attendees, 'name')], $userId);

            return $review;
        });

        $this->resolveReminders($contract);
        $this->tellAttendees($contract, $review, $attendees);

        return $review->fresh();
    }

    /**
     * Record that the review meeting really took place. This is what unlocks the decision: HR says when it was held and who was there, and
     * attaches the minutes or a signed attendance sheet. The meeting day must have come, the time cannot be in the future, and (unless the
     * setting says otherwise) the employee must have been there.
     *
     * @param  int[]  $attendeeStaffIds  the staff who attended
     */
    public function recordMeetingHeld(Contract $contract, CarbonInterface $heldAt, array $attendeeStaffIds, UploadedFile $minutes, ?string $notes, ?int $userId): ProbationReview
    {
        $this->assertOpen($contract, 'held_at');
        $state = $this->state($contract);
        if ($state['meeting_at'] === null) {
            throw ValidationException::withMessages(['held_at' => ['Enter the review meeting date first. There is no meeting to record.']]);
        }
        if ($state['held_at'] !== null) {
            throw ValidationException::withMessages(['held_at' => ['This meeting has already been recorded as held.']]);
        }
        if ($state['meeting_at']->gt(CarbonImmutable::now())) {
            throw ValidationException::withMessages(['held_at' => ['The review meeting is on ' . $state['meeting_at']->format('d M Y \a\t H:i') . '. Record it as held once it has started. If it began earlier, move the meeting to the time it really started first.']]);
        }
        $held = CarbonImmutable::instance($heldAt);
        if ($held->isFuture()) {
            throw ValidationException::withMessages(['held_at' => ['The meeting cannot be recorded as held at a time that has not come yet.']]);
        }
        $start = $contract->date_start ? CarbonImmutable::parse($contract->date_start)->startOfDay() : null;
        if ($start && $held->lt($start)) {
            throw ValidationException::withMessages(['held_at' => ['The meeting cannot be before the contract started on ' . $start->format('d M Y') . '.']]);
        }

        $attendees = Staff::whereIn('id', array_unique(array_map('intval', $attendeeStaffIds)))->orderBy('full_names')->get(['id', 'full_names'])
            ->map(fn (Staff $staff) => ['staff_id' => (int) $staff->id, 'name' => $staff->full_names])->values()->all();
        if (!$attendees) {
            throw ValidationException::withMessages(['attendees' => ['Choose who attended the meeting.']]);
        }
        if (config('probation.employee_must_attend', true) && !in_array((int) $contract->staff_id, array_column($attendees, 'staff_id'), true)) {
            throw ValidationException::withMessages(['attendees' => [($contract->employee?->full_names ?? 'The employee') . ' has to be among those who attended for the meeting to count as held. If they did not come, record that the meeting did not take place and set a new date.']]);
        }
        $this->guardFiles($contract, ['minutes' => $minutes]);
        $notes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        return $this->withStoredFiles(function (callable $keep) use ($contract, $held, $attendees, $minutes, $notes, $userId) {
            $document = $keep($this->storeDocument($contract, self::DOC_MINUTES, $minutes, $userId, 'minutes'));
            $review = $this->review($contract);
            $review->update([
                'meeting_held_at' => $held, 'meeting_held_attendees' => $attendees, 'meeting_held_by' => $userId, 'meeting_held_recorded_at' => now(),
                'meeting_minutes_document_id' => $document->id, 'meeting_held_notes' => $notes,
            ]);
            $this->record($contract, ProbationEvent::MEETING_HELD,
                'Review meeting recorded as held on ' . $held->format('d M Y \a\t H:i') . ' with ' . implode(', ', array_column($attendees, 'name')) . '. The minutes are attached.',
                ['attendees' => array_column($attendees, 'name'), 'notes' => $notes, 'document_ids' => [$document->id]], $userId);
            $this->resolveReminders($contract);

            return $review->fresh();
        });
    }

    /**
     * Record that the meeting did not take place on the planned day. The meeting is cleared, so a new date has to be set, and the reminders
     * carry on as before. Nothing is lost: the history keeps what was planned and why it did not happen.
     */
    public function recordMeetingNotHeld(Contract $contract, string $reason, ?int $userId): ProbationReview
    {
        $this->assertOpen($contract, 'reason');
        $state = $this->state($contract);
        if ($state['meeting_at'] === null) {
            throw ValidationException::withMessages(['reason' => ['There is no review meeting to record.']]);
        }
        if ($state['held_at'] !== null) {
            throw ValidationException::withMessages(['reason' => ['This meeting has already been recorded as held.']]);
        }
        if ($state['meeting_at']->gt(CarbonImmutable::now())) {
            throw ValidationException::withMessages(['reason' => ['The meeting is still to come, on ' . $state['meeting_at']->format('d M Y \a\t H:i') . '. To change the date or time, move the meeting instead.']]);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => ['Say why the meeting did not take place (at least 5 characters).']]);
        }

        return DB::transaction(function () use ($contract, $reason, $userId) {
            $review = $this->review($contract);
            $planned = $review->meeting_at;
            $invited = array_column((array) $review->meeting_attendees, 'name');
            $review->update(['meeting_at' => null, 'meeting_venue' => null, 'meeting_attendees' => null, 'meeting_scheduled_by' => null, 'meeting_scheduled_at' => null, 'last_reminder_on' => null]);
            $this->record($contract, ProbationEvent::MEETING_NOT_HELD,
                'The review meeting planned for ' . $planned->format('d M Y \a\t H:i') . ' did not take place. A new date has to be set.',
                ['reason' => $reason, 'planned_attendees' => $invited], $userId);

            return $review->fresh();
        });
    }

    // ── the outcome ─────────────────────────────────────────────────────

    public function confirm(Contract $contract, string $comments, UploadedFile $evaluation, ?int $userId): ProbationReview
    {
        $this->assertCanDecide($contract);
        $this->guardFiles($contract, ['evaluation' => $evaluation]);

        return $this->withStoredFiles(function (callable $keep) use ($contract, $comments, $evaluation, $userId) {
            $document = $keep($this->storeDocument($contract, self::DOC_EVALUATION, $evaluation, $userId, 'evaluation'));
            $review = $this->review($contract);
            $review->update(['outcome' => ProbationReview::CONFIRMED, 'outcome_at' => now(), 'outcome_by' => $userId, 'outcome_comments' => trim($comments), 'evaluation_document_id' => $document->id]);
            $this->record($contract, ProbationEvent::CONFIRMED, 'Probation confirmed. Employment continues as a confirmed employee.', ['comments' => trim($comments), 'document_ids' => [$document->id]], $userId);
            $this->resolveReminders($contract);

            return $review->fresh();
        });
    }

    /**
     * Extend probation: only with the employee's signed agreement, by 1 to 6 months at a time, never past 12 months in total. The contract's
     * probation period and end date change, the meeting is cleared and the reminders start again for the new end date.
     */
    public function extend(Contract $contract, int $months, string $comments, UploadedFile $evaluation, UploadedFile $agreement, ?int $userId): ProbationReview
    {
        $this->assertCanDecide($contract);
        $maxStep = (int) config('probation.max_extension_months', 6);
        $maxTotal = (int) config('probation.max_total_months', 12);
        $current = (int) $contract->probation_months;
        if ($months < 1 || $months > $maxStep) {
            throw ValidationException::withMessages(['months' => ["Probation can be extended by 1 to {$maxStep} months."]]);
        }
        if ($current + $months > $maxTotal) {
            $room = max(0, $maxTotal - $current);
            throw ValidationException::withMessages(['months' => ["Probation can never be longer than {$maxTotal} months in total. It is {$current} months now, so " . ($room > 0 ? "it can be extended by at most {$room} more." : 'it cannot be extended.')]]);
        }
        $this->guardFiles($contract, ['evaluation' => $evaluation, 'agreement' => $agreement]);

        return $this->withStoredFiles(function (callable $keep) use ($contract, $months, $comments, $evaluation, $agreement, $userId, $current) {
            $evaluationDoc = $keep($this->storeDocument($contract, self::DOC_EVALUATION, $evaluation, $userId, 'evaluation'));
            $agreementDoc = $keep($this->storeDocument($contract, self::DOC_AGREEMENT, $agreement, $userId, 'agreement'));

            $previousEnd = CarbonImmutable::parse($contract->probation_end)->startOfDay();
            $total = $current + $months;
            $newEnd = ContractPeriod::probationEnd(CarbonImmutable::parse($contract->date_start)->toDateString(), $total);
            $contract->probation_months = $total;
            $contract->probation_end = $newEnd->toDateString();
            $contract->save();

            $review = $this->review($contract);
            // A new end date starts the cycle again: a new meeting, which has to be held and recorded before the next decision. The old minutes stay on file.
            $review->update([
                'meeting_at' => null, 'meeting_venue' => null, 'meeting_attendees' => null, 'meeting_scheduled_by' => null, 'meeting_scheduled_at' => null, 'last_reminder_on' => null,
                'meeting_held_at' => null, 'meeting_held_attendees' => null, 'meeting_held_by' => null, 'meeting_held_recorded_at' => null, 'meeting_minutes_document_id' => null, 'meeting_held_notes' => null,
            ]);
            $this->record($contract, ProbationEvent::EXTENDED,
                "Probation extended by {$months} " . ($months === 1 ? 'month' : 'months') . ' with the employee\'s signed agreement: now ' . $total . ' months, ending ' . $newEnd->format('d M Y') . ' (it was ' . $previousEnd->format('d M Y') . ').',
                ['comments' => trim($comments), 'months' => $months, 'total_months' => $total, 'previous_end' => $previousEnd->toDateString(), 'new_end' => $newEnd->toDateString(), 'document_ids' => [$evaluationDoc->id, $agreementDoc->id]], $userId);
            $this->resolveReminders($contract);

            return $review->fresh();
        });
    }

    /**
     * Record that employment is ending during probation: the reasons, the date notice was given, the employee's response and the letter. This
     * does not end employment: HR completes it in the Employee Termination module, which this record is passed to.
     */
    public function terminate(Contract $contract, string $reasons, CarbonInterface $noticeDate, ?string $response, UploadedFile $evaluation, UploadedFile $letter, ?int $userId): ProbationReview
    {
        $this->assertCanDecide($contract);
        $this->guardFiles($contract, ['evaluation' => $evaluation, 'letter' => $letter]);

        return $this->withStoredFiles(function (callable $keep) use ($contract, $reasons, $noticeDate, $response, $evaluation, $letter, $userId) {
            $evaluationDoc = $keep($this->storeDocument($contract, self::DOC_EVALUATION, $evaluation, $userId, 'evaluation'));
            $letterDoc = $keep($this->storeDocument($contract, self::DOC_LETTER, $letter, $userId, 'letter'));
            $response = $response !== null && trim($response) !== '' ? trim($response) : null;

            $review = $this->review($contract);
            $review->update([
                'outcome' => ProbationReview::TERMINATED, 'outcome_at' => now(), 'outcome_by' => $userId, 'outcome_comments' => trim($reasons),
                'evaluation_document_id' => $evaluationDoc->id, 'termination_reasons' => trim($reasons), 'termination_notice_date' => $noticeDate->format('Y-m-d'),
                'termination_response' => $response, 'termination_letter_document_id' => $letterDoc->id,
            ]);
            $this->record($contract, ProbationEvent::TERMINATED,
                'Termination during probation recorded. Notice given on ' . CarbonImmutable::instance($noticeDate)->format('d M Y') . '. Next: complete it in Employee Termination.',
                ['reasons' => trim($reasons), 'employee_response' => $response, 'document_ids' => [$evaluationDoc->id, $letterDoc->id]], $userId);
            $this->resolveReminders($contract);

            return $review->fresh();
        });
    }

    /** What the confirmation letter says, once probation has been confirmed. Null before that. */
    public function letterData(Contract $contract): ?array
    {
        $review = $contract->probationReview()->first();
        if (!$review || $review->outcome !== ProbationReview::CONFIRMED) {
            return null;
        }

        return [
            'company' => (string) config('probation.company_name', 'Chabrin Agencies Ltd'),
            'name' => $contract->employee?->full_names,
            'staff_number' => $contract->employee?->staff_number,
            'position' => $contract->position?->position_name,
            'started' => $contract->date_start ? CarbonImmutable::parse($contract->date_start) : null,
            'ended' => $contract->probation_end ? CarbonImmutable::parse($contract->probation_end) : null,
            'months' => $contract->probation_months,
            'confirmed_on' => $review->outcome_at,
            'date' => now(),
        ];
    }

    /** The history of a contract's probation, oldest first. */
    public function events(Contract $contract): Collection
    {
        return ProbationEvent::where('contract_id', $contract->id)->with('user')->orderBy('id')->get();
    }

    /** The probation start and end of a contract that a decision has been recorded for must not be changed by editing the contract. */
    public function lockedProbation(Contract $contract): ?array
    {
        if (!Schema::hasTable('hr_probation_reviews')) {
            return null;
        }
        $decided = ProbationReview::where('contract_id', $contract->id)->whereNotNull('outcome')->exists()
            || ProbationEvent::where('contract_id', $contract->id)->where('type', ProbationEvent::EXTENDED)->exists();

        return $decided ? ['probation_months' => $contract->probation_months, 'probation_end' => $contract->probation_end?->toDateString()] : null;
    }

    // ── reminders ───────────────────────────────────────────────────────

    /**
     * Which reminder, if any, is due today for an open probation: "due" from a month before the end until a meeting date is entered (weekly,
     * and on the days named in the settings), "overdue" once the end has passed with no decision (weekly).
     */
    public function reminderKind(Contract $contract, ?CarbonInterface $today = null): ?string
    {
        $today = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
        $state = $this->state($contract, $today);
        $last = $state['review']?->last_reminder_on ? CarbonImmutable::parse($state['review']->last_reminder_on)->startOfDay() : null;
        $repeat = (int) config('probation.repeat_days', 7);
        $weekPassed = $last === null || $last->diffInDays($today) >= $repeat;

        if ($state['stage'] === self::STAGE_OVERDUE) {
            // The first alert goes out the day after the end date (whatever reminder came before it), then weekly
            $notAlertedYet = $last === null || $last->lte($state['end']);

            return $notAlertedYet || $weekPassed ? 'overdue' : null;
        }
        if ($state['stage'] !== self::STAGE_NEEDS_MEETING) {
            return null;
        }
        $finalDay = in_array($state['days_left'], (array) config('probation.final_days_left', [14, 7]), true) && ($last === null || $last->lt($today));

        return $weekPassed || $finalDay ? 'due' : null;
    }

    /**
     * Send today's reminders to the bell. A reminder that is still unread is updated, not repeated.
     *
     * @return array{due: int, overdue: int, alerts: int}
     */
    public function sendReminders(?CarbonInterface $today = null, bool $dryRun = false): array
    {
        $today = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
        $result = ['due' => 0, 'overdue' => 0, 'alerts' => 0];
        $hr = $this->hrUsers();

        foreach ($this->openContracts()->with(['employee', 'probationReview'])->get() as $contract) {
            $kind = $this->reminderKind($contract, $today);
            if ($kind === null) {
                continue;
            }
            $result[$kind]++;
            if ($dryRun) {
                continue;
            }

            $state = $this->state($contract, $today);
            $staff = $contract->employee;
            $recipients = $hr->keyBy('id');
            if ($kind === 'due' && ($manager = $this->lineManager($staff))) {
                foreach ($this->usersForStaff((int) $manager->id) as $user) {
                    $recipients[$user->id] = $user;
                }
            }
            $subjectUsers = $this->usersForStaff((int) $staff->id)->pluck('id')->all();
            foreach ($recipients->reject(fn (User $user) => in_array($user->id, $subjectUsers, true)) as $user) {
                $this->alert($user, $contract, $staff, $state, $kind);
                $result['alerts']++;
            }
            DB::transaction(fn () => $this->review($contract)->update(['last_reminder_on' => $today->toDateString()]));
        }

        return $result;
    }

    private function alert(User $user, Contract $contract, Staff $staff, array $state, string $kind): void
    {
        $type = $kind === 'overdue' ? self::NOTIFY_OVERDUE : self::NOTIFY_DUE;
        $end = $state['end']->format('d M Y');
        $attributes = [
            'data' => ['contract_id' => $contract->id, 'staff_id' => $staff->id, 'kind' => $kind, 'end' => $state['end']->toDateString(), 'days_left' => $state['days_left']],
            'title' => $kind === 'overdue' ? 'Probation decision overdue' : 'Probation review due',
            'message' => $kind === 'overdue'
                ? "Probation for {$staff->full_names} ended on {$end} and no decision has been recorded. Record the outcome."
                : "Probation review due for {$staff->full_names}. Probation ends on {$end}. Schedule the review meeting.",
            'action_url' => route('probation.show', \Illuminate\Support\Facades\Crypt::encrypt($contract->id), false),
        ];
        $unread = Notification::where('type', $type)->where('notifiable_type', User::class)->where('notifiable_id', $user->id)->unread()->get()
            ->first(fn (Notification $note) => (int) ($note->data['contract_id'] ?? 0) === (int) $contract->id);
        if ($unread) {
            $unread->update($attributes);

            return;
        }
        Notification::create($attributes + ['type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $user->id]);
    }

    /** A meeting date was entered or a decision was recorded: the reminders for this contract have done their job. */
    private function resolveReminders(Contract $contract): void
    {
        Notification::whereIn('type', [self::NOTIFY_DUE, self::NOTIFY_OVERDUE])->unread()->get()
            ->filter(fn (Notification $note) => (int) ($note->data['contract_id'] ?? 0) === (int) $contract->id)
            ->each(fn (Notification $note) => $note->update(['read_at' => now()]));
    }

    private function tellAttendees(Contract $contract, ProbationReview $review, array $attendees): void
    {
        try {
            $name = $contract->employee?->full_names ?? 'a staff member';
            $when = $review->meeting_at->format('d M Y \a\t H:i');
            $where = $review->meeting_venue ? ", {$review->meeting_venue}" : '';
            $told = [];
            foreach ($attendees as $attendee) {
                foreach ($this->usersForStaff((int) $attendee['staff_id']) as $user) {
                    if (isset($told[$user->id])) {
                        continue;
                    }
                    $told[$user->id] = true;
                    $own = (int) $attendee['staff_id'] === (int) $contract->staff_id;
                    Notification::create([
                        'type' => self::NOTIFY_MEETING, 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                        'data' => ['contract_id' => $contract->id, 'staff_id' => $contract->staff_id],
                        'title' => 'Probation review meeting',
                        'message' => ($own ? 'Your' : "{$name}'s") . " probation review meeting is on {$when}{$where}.",
                        'action_url' => $own ? null : route('probation.show', \Illuminate\Support\Facades\Crypt::encrypt($contract->id), false),
                    ]);
                }
            }
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /** Everyone with the HR Manager or Directors role who can be told: not blocked, activated. */
    public function hrUsers(): Collection
    {
        return User::where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))
            ->whereHas('roles', fn ($roles) => $roles->whereIn('name', ['hr_manager', 'directors']))->get()
            ->filter(fn (User $user) => $user->activation != 0)->values();
    }

    /** The logins linked to a staff member that can be used: not blocked, activated. Someone who has left is not told. */
    private function usersForStaff(int $staffId): Collection
    {
        if ($staffId <= 0 || !Staff::whereKey($staffId)->whereIn('current_status_id', [1, 2, 4])->exists()) {
            return collect();
        }
        $ids = UserStaffLink::where('staff_id', $staffId)->pluck('user_id')->merge(User::where('staff_id', $staffId)->pluck('id'))->unique()->all();

        return User::whereIn('id', $ids)->where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))->get()->filter(fn (User $user) => $user->activation != 0)->values();
    }

    // ── small helpers ───────────────────────────────────────────────────

    private function review(Contract $contract): ProbationReview
    {
        return ProbationReview::firstOrCreate(['contract_id' => $contract->id], ['staff_id' => $contract->staff_id]);
    }

    private function record(Contract $contract, string $type, string $summary, array $data, ?int $userId): void
    {
        ProbationEvent::create([
            'contract_id' => $contract->id, 'staff_id' => $contract->staff_id, 'type' => $type, 'summary' => $summary,
            'data' => $data ?: null, 'user_id' => $userId, 'created_at' => now(),
        ]);
    }

    /** A decision or a meeting can only be recorded while probation is open. */
    private function assertOpen(Contract $contract, string $field): void
    {
        if (!$contract->probation_end) {
            throw ValidationException::withMessages([$field => ['This contract has no probation period.']]);
        }
        $review = $contract->probationReview()->first();
        if ($review?->outcome) {
            throw ValidationException::withMessages([$field => ['A decision has already been recorded for this probation (' . strtolower($review->outcome === ProbationReview::CONFIRMED ? 'confirmed' : 'termination recorded') . ').']]);
        }
    }

    /** The outcome is recorded after the review meeting, and only once HR has recorded that the meeting really took place. */
    private function assertCanDecide(Contract $contract): void
    {
        $this->assertOpen($contract, 'comments');
        $state = $this->state($contract);
        if ($state['meeting_at'] === null) {
            throw ValidationException::withMessages(['comments' => ['Enter the review meeting date first. The decision is recorded after the meeting.']]);
        }
        if ($state['held_at'] === null) {
            throw ValidationException::withMessages(['comments' => [$state['meeting_at']->gt(CarbonImmutable::now())
                ? 'The review meeting is on ' . $state['meeting_at']->format('d M Y \a\t H:i') . '. Record that it was held, once it has taken place, before the decision.'
                : 'Record that the review meeting was held first: who attended, and the minutes or an attendance sheet.']]);
        }
    }

    /** The same file checks as the staff Documents tab: not a copy of a file already saved for someone else, nor of another file in this request. */
    private function guardFiles(Contract $contract, array $files): void
    {
        app(EmployeeUploadGuard::class)->validate($files, (int) $contract->staff_id);
    }

    /** Store one file as a staff document (HR roles only, like the others). It is not tied to the contract: that link is for the signed contract. */
    private function storeDocument(Contract $contract, string $typeName, UploadedFile $file, ?int $userId, string $field): EmployeeDocument
    {
        $typeId = DocumentType::where('name', $typeName)->value('id');
        if (!$typeId) {
            throw ValidationException::withMessages([$field => ["The \"{$typeName}\" document type is missing. Run the latest migrations first."]]);
        }
        $path = $file->store("employee_documents/{$contract->staff_id}", 'local');

        $document = EmployeeDocument::create([
            'employee_id' => $contract->staff_id, 'document_type_id' => $typeId, 'title' => $typeName, 'file_path' => $path,
            'file_name' => $file->getClientOriginalName(), 'file_size' => (int) round($file->getSize() / 1024), 'mime_type' => $file->getMimeType(), 'uploaded_by' => $userId,
        ]);

        return $document;
    }

    /**
     * Run a change that stores files and rolls everything back, files included, if any step fails.
     *
     * @param  callable(callable): mixed  $work  receives a function to register each stored document
     */
    private function withStoredFiles(callable $work)
    {
        $stored = [];
        $keep = function (EmployeeDocument $document) use (&$stored) {
            $stored[] = $document->file_path;

            return $document;
        };

        try {
            return DB::transaction(fn () => $work($keep));
        } catch (\Throwable $exception) {
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }
    }
}
