<?php

namespace App\Services\Exits;

use App\Models\Contract;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationDocumentTracker;
use App\Models\EmployeeTerminationEvent;
use App\Models\DisciplineCase;
use App\Models\ExitInterview;
use App\Services\Discipline\DisciplineFile;
use App\Models\Notification;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\ProbationReview;
use App\Models\SalaryAdvance;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserStaffLink;
use App\Services\SalaryAdvances\SalaryAdvances;
use App\Support\HireDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The staff exit process (Human Resource > Employee Termination), agreed with HR on 11 Dec 2026.
 *
 *   1. Start the exit: the way of leaving, the date notice was given, the last working day and the reason. The person's contract is made to
 *      end on the last working day straight away, so the final month's pay stops on that day (payroll pays a contract up to its end date).
 *   2. Clearance: assets returned and the handover, beside what the system already knows (money owed, leave, payslips paid after leaving).
 *   3. The exit interview, or the reason it was skipped.
 *   4. Complete: once the last working day has passed and the payroll of that month has been approved. Payroll pays only staff who are Active
 *      or On Leave, so marking someone Terminated before then would leave the days they worked that month unpaid. Completing marks them
 *      Terminated, records the exit date, type and reason on the staff record (Risk and Compliance reads them), switches off their login and
 *      cancels any salary advance request still waiting.
 *
 * The login is also switched off by the daily check the day after the last working day, even if the exit is not completed yet. An open exit
 * can be cancelled (a withdrawn resignation: the contract end and the login are put back); a completed one can be reopened to correct it.
 * Everything that happens is kept in a history. Bell alerts only; the one email is the notice to clear sent to the person leaving when the
 * way of leaving is one that sends it (Absconded): see ExitClearanceNotice.
 */
class StaffExits
{
    public const STAGE_DETAILS = 'details';
    public const STAGE_NOTICE = 'notice';
    public const STAGE_CLEARANCE = 'clearance';
    public const STAGE_INTERVIEW = 'interview';
    public const STAGE_DUES = 'dues';
    public const STAGE_PAYROLL = 'payroll';
    public const STAGE_READY = 'ready';
    public const STAGE_COMPLETED = 'completed';
    public const STAGE_CANCELLED = 'cancelled';

    public const STAGES = [
        self::STAGE_DETAILS => ['Details needed', 'warning'],
        self::STAGE_NOTICE => ['Working notice', 'primary'],
        self::STAGE_CLEARANCE => ['Clearance', 'warning'],
        self::STAGE_INTERVIEW => ['Exit interview', 'warning'],
        self::STAGE_DUES => ['Final dues', 'warning'],
        self::STAGE_PAYROLL => ['Waiting for the final payroll', 'info'],
        self::STAGE_READY => ['Ready to complete', 'success'],
        self::STAGE_COMPLETED => ['Completed', 'dark'],
        self::STAGE_CANCELLED => ['Cancelled', 'secondary'],
    ];

    /** Staff statuses of people still employed (Active, Suspended, On Leave). */
    public const EMPLOYED = [1, 2, 4];

    public const TERMINATED = 3;

    private const MIN_TEXT = 5;

    public function __construct(private ExitClearance $clearance)
    {
    }

    /* ----------------------------------------------------------------- reading */

    /** People who can be given a new exit: still employed and without an open one. */
    public function staffWhoCanLeave(): Collection
    {
        $open = EmployeeTermination::where('exit_status', EmployeeTermination::OPEN)->whereNotNull('staff_id')->pluck('staff_id')->all();

        return Staff::whereIn('current_status_id', self::EMPLOYED)->whereNotIn('id', $open)->orderBy('full_names')->get(['id', 'full_names', 'staff_number']);
    }

    public function openExitFor(int $staffId): ?EmployeeTermination
    {
        return EmployeeTermination::where('staff_id', $staffId)->where('exit_status', EmployeeTermination::OPEN)->orderByDesc('id')->first();
    }

    /**
     * What the start form is filled with when HR comes from another page: a probation review that recorded a termination (the notice date and
     * reasons are carried over) or an expired contract (the last working day is the contract's end).
     *
     * @return array{staff_id: ?int, way: ?int, notice_date: ?string, last_working_day: ?string, reason: ?string, from: ?string}
     */
    public function prefill(?int $staffId, ?int $contractId, ?int $way): array
    {
        $values = ['staff_id' => $staffId, 'way' => ExitTypes::exists($way) ? (int) $way : null, 'notice_date' => null, 'last_working_day' => null, 'reason' => null, 'from' => null];
        if (!$staffId) {
            return $values;
        }

        if ($contractId && Schema::hasTable('hr_probation_reviews')) {
            $review = ProbationReview::where('contract_id', $contractId)->where('staff_id', $staffId)->where('outcome', ProbationReview::TERMINATED)->first();
            if ($review) {
                $notice = $review->termination_notice_date ? CarbonImmutable::parse($review->termination_notice_date->toDateString()) : null;
                $values = array_merge($values, [
                    'way' => ExitTypes::PROBATION, 'from' => 'probation', 'reason' => $review->termination_reasons,
                    'notice_date' => $notice?->toDateString(),
                    'last_working_day' => $notice?->addDays((int) config('exits.probation_notice_days', 7))->toDateString(),
                ]);
            }
        }

        if ($values['way'] === ExitTypes::CONTRACT_ENDED && $values['last_working_day'] === null) {
            $end = Contract::where('staff_id', $staffId)->where('current_status_id', 5)->whereNotNull('date_end')->max('date_end');
            $values['last_working_day'] = $end ? substr((string) $end, 0, 10) : null;
            $values['from'] = 'contract';
        }

        return $values;
    }

    /**
     * Where an exit stands: the stage, what is still needed before it can be completed, and whether it can be completed now.
     *
     * @return array{stage: string, label: string, colour: string, last: ?CarbonImmutable, checks: array<string, array{label: string, ok: bool, detail: string}>, can_complete: bool, next: ?string}
     */
    public function state(EmployeeTermination $exit, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $last = $this->lastDay($exit);
        $result = fn (string $stage, array $checks = [], ?string $next = null) => [
            'stage' => $stage, 'label' => self::STAGES[$stage][0], 'colour' => self::STAGES[$stage][1], 'last' => $last,
            'checks' => $checks, 'can_complete' => $checks !== [] && collect($checks)->every(fn ($check) => $check['ok']), 'next' => $next,
        ];

        if ($exit->isCompleted()) {
            return $result(self::STAGE_COMPLETED);
        }
        if ($exit->isCancelled()) {
            return $result(self::STAGE_CANCELLED);
        }

        $interview = $exit->relationLoaded('exitInterview') ? $exit->exitInterview : $exit->exitInterview()->first();
        $payroll = $last ? $this->finalPayroll((int) $exit->staff_id, $last) : ['done' => false, 'detail' => 'Enter the last working day first.'];
        $dues = app(FinalDues::class)->checkFor($exit);
        $needsDocuments = ExitTypes::requiresDocuments((int) $exit->termination_reason_id);
        $hasDocuments = !$needsDocuments || ($exit->relationLoaded('documentTrackers') ? $exit->documentTrackers->isNotEmpty() : $exit->documentTrackers()->exists());
        $checks = ($needsDocuments ? ['documents' => ['label' => 'Supporting documents are attached', 'ok' => $hasDocuments,
            'detail' => $hasDocuments ? 'The documents for ' . strtolower(ExitTypes::label($exit->termination_reason_id)) . ' are attached.'
                : ExitTypes::label($exit->termination_reason_id) . ' needs at least one supporting document. Add it under Change the details.']] : []) + [
            'last_day' => ['label' => 'The last working day has passed', 'ok' => $last !== null && $last->lt($today),
                'detail' => $last === null ? 'Enter the last working day.' : ($last->lt($today) ? 'Their last working day was ' . $last->format('d M Y') . '.'
                    : ($last->isSameDay($today) ? 'Their last working day is today. The exit can be completed from tomorrow.'
                        : 'Their last working day is ' . $last->format('d M Y') . ' (in ' . $today->diffInDays($last) . ($today->diffInDays($last) === 1 ? ' day).' : ' days).')))],
            'clearance' => ['label' => 'Clearance is done', 'ok' => $exit->clearanceDone(),
                'detail' => $exit->clearanceDone() ? 'Assets: ' . strtolower(EmployeeTermination::ASSETS[$exit->assets_status]) . '. Handover: ' . strtolower(EmployeeTermination::HANDOVER[$exit->handover_status]) . '.'
                    : (app(ExitClearanceNotice::class)->nextStep($exit, $today) ?? 'Record the company assets and the handover.')],
            'interview' => ['label' => 'The exit interview is recorded or skipped', 'ok' => $interview !== null || $exit->interview_skipped_at !== null,
                'detail' => $interview !== null ? 'Recorded on ' . ($interview->conducted_at?->format('d M Y') ?? 'an unknown date') . '.'
                    : ($exit->interview_skipped_at !== null ? 'Skipped: ' . $exit->interview_skipped_reason : 'Record the exit interview, or skip it with the reason.')],
            'final_dues' => ['label' => 'The final dues are approved', 'ok' => $dues['ok'], 'detail' => $dues['detail']],
            'payroll' => ['label' => 'The final payroll is approved', 'ok' => $payroll['done'], 'detail' => $payroll['detail']],
        ];
        $next = collect($checks)->first(fn ($check) => !$check['ok'])['detail'] ?? null;

        $stage = match (true) {
            $last === null, !$hasDocuments => self::STAGE_DETAILS,
            $last->gte($today) => self::STAGE_NOTICE,
            !$checks['clearance']['ok'] => self::STAGE_CLEARANCE,
            !$checks['interview']['ok'] => self::STAGE_INTERVIEW,
            !$checks['final_dues']['ok'] => self::STAGE_DUES,
            !$checks['payroll']['ok'] => self::STAGE_PAYROLL,
            default => self::STAGE_READY,
        };

        return $result($stage, $checks, $next);
    }

    /**
     * Whether the payroll of the month of the last working day is approved, so the days worked that month have been paid. There is nothing to
     * wait for when no contract of theirs runs in that month, or when the month was before payroll was run in this system.
     *
     * @return array{done: bool, detail: string, approved: bool} approved: that month's payroll is approved (not just nothing to wait for)
     */
    public function finalPayroll(int $staffId, CarbonImmutable $last): array
    {
        $month = $last->format('F Y');
        if (!Schema::hasTable('sys_hr_payroll_periods')) {
            return ['done' => true, 'detail' => 'Payroll is not set up, so there is nothing to wait for.', 'approved' => false];
        }
        $paidIn = Contract::where('staff_id', $staffId)->where('current_status_id', 5)
            ->where(fn ($q) => $q->whereNull('date_start')->orWhereDate('date_start', '<=', $last->endOfMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('date_end')->orWhereDate('date_end', '>=', $last->startOfMonth()->toDateString()))->exists();
        if (!$paidIn) {
            return ['done' => true, 'detail' => "No contract of theirs runs in {$month}, so there is no final pay to wait for.", 'approved' => false];
        }

        $periods = PayrollPeriod::whereDate('start_date', '<=', $last->toDateString())->whereDate('end_date', '>=', $last->toDateString())->pluck('id');
        if ($periods->isEmpty()) {
            return PayrollPeriod::whereDate('start_date', '>', $last->toDateString())->exists()
                ? ['done' => true, 'detail' => "There is no {$month} payroll in the system, so there is nothing to wait for.", 'approved' => false]
                : ['done' => false, 'detail' => "Waiting for the {$month} payroll: it has not been opened yet. Their days worked in {$month} must be paid first.", 'approved' => false];
        }

        $approved = Schema::hasTable('payroll_runs')
            ? PayrollRun::whereIn('period_id', $periods)->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])->exists()
            : DB::table('sys_hr_payroll_summary')->whereIn('period_id', $periods)->exists();

        return $approved
            ? ['done' => true, 'detail' => "The {$month} payroll has been approved.", 'approved' => true]
            : ['done' => false, 'detail' => "Waiting for the {$month} payroll to be approved, so their days worked in {$month} are paid first.", 'approved' => false];
    }

    /** @return string[] things HR should know about this exit, in plain words */
    public function warnings(EmployeeTermination $exit): array
    {
        $warnings = [];
        $last = $this->lastDay($exit);
        $notice = $exit->notice_date ? CarbonImmutable::parse($exit->notice_date->toDateString()) : null;
        $way = (int) $exit->termination_reason_id;
        $name = $exit->staff?->full_names ?? 'The staff member';

        if ($exit->isOpen() && $last && ExitTypes::expectsNotice($way)) {
            if ($notice === null) {
                $warnings[] = 'No notice date is recorded. ' . ExitTypes::label($way) . ' normally comes with notice.';
            } else {
                [$required, $words] = $this->noticeRequired($way, $notice);
                if ($last->lt($required)) {
                    $given = $notice->diffInDays($last);
                    $warnings[] = "Notice was given on {$notice->format('d M Y')}, {$given} " . ($given === 1 ? 'day' : 'days') . " before the last working day, but {$words} is expected (until {$required->format('d M Y')}). "
                        . 'It is ' . $last->diffInDays($required) . ' days short: pay in lieu of notice can be agreed in the final dues.';
                }
            }
        }

        if ($exit->isOpen() && $last) {
            $reaching = Contract::where('staff_id', $exit->staff_id)->where('current_status_id', 5)
                ->where(fn ($q) => $q->whereNull('date_end')->orWhereDate('date_end', '>=', $last->toDateString()))->exists();
            $latest = Contract::where('staff_id', $exit->staff_id)->where('current_status_id', 5)->max('date_end');
            if (!$reaching && $latest) {
                $warnings[] = 'Their contract ended on ' . CarbonImmutable::parse($latest)->format('d M Y') . ', before the last working day, so payroll stopped paying them on that date.';
            } elseif (!$reaching) {
                $warnings[] = "{$name} has no active contract, so payroll is not paying them.";
            }
        }

        $paidAfter = $last ? $this->clearance->paidAfter((int) $exit->staff_id, $last) : [];
        if ($paidAfter) {
            $warnings[] = 'Payroll paid them for ' . implode(', ', $paidAfter) . ', after the month of the last working day. Recover it in the final dues.';
        }

        $flag = $exit->events()->whereIn('type', [EmployeeTerminationEvent::STARTED, EmployeeTerminationEvent::CHANGED])->first();
        if ($last && ($flag?->data['month_already_paid'] ?? false) && ($flag->data['last_working_day'] ?? null) === $last->toDateString()) {
            $warnings[] = "The {$last->format('F Y')} payroll was already approved when the last working day was recorded, so it may have paid the whole month. "
                . "Check their {$last->format('F Y')} payslip and recover the days after {$last->format('d M Y')} in the final dues.";
        }

        return $warnings;
    }

    /** @return array{deductions: array, helb: array, advances: array, leave: ?array, paid_after: string[]} */
    public function facts(EmployeeTermination $exit): array
    {
        return $this->clearance->facts($exit);
    }

    /**
     * The exits for the list, newest first.
     *
     * @param  string  $show  open, completed, cancelled or all
     */
    public function rows(string $show = 'open', ?CarbonInterface $today = null): Collection
    {
        $query = EmployeeTermination::with(['staff', 'createdBy', 'exitInterview'])->orderByDesc('id');
        if (in_array($show, [EmployeeTermination::OPEN, EmployeeTermination::COMPLETED, EmployeeTermination::CANCELLED], true)) {
            $query->where('exit_status', $show);
        }

        return $query->get()->map(fn (EmployeeTermination $exit) => ['exit' => $exit, 'state' => $this->state($exit, $today)]);
    }

    /** @return array<string, int> how many exits are open, completed and cancelled */
    public function counts(): array
    {
        $counts = EmployeeTermination::select('exit_status', DB::raw('count(*) as n'))->groupBy('exit_status')->pluck('n', 'exit_status');

        return [
            EmployeeTermination::OPEN => (int) ($counts[EmployeeTermination::OPEN] ?? 0),
            EmployeeTermination::COMPLETED => (int) ($counts[EmployeeTermination::COMPLETED] ?? 0),
            EmployeeTermination::CANCELLED => (int) ($counts[EmployeeTermination::CANCELLED] ?? 0),
        ];
    }

    /** When the person started: their hire date, or the start of their first contract. */
    public function employmentStart(Staff $staff): ?CarbonImmutable
    {
        $hired = HireDate::parse($staff->getRawOriginal('hire_date'));
        if ($hired) {
            return CarbonImmutable::instance($hired)->startOfDay();
        }
        $first = Contract::where('staff_id', $staff->id)->whereNotNull('date_start')->min('date_start');

        return $first ? CarbonImmutable::parse($first)->startOfDay() : null;
    }

    /** What the Certificate of Service says. Only for a completed exit. */
    public function certificate(EmployeeTermination $exit): ?array
    {
        if (!$exit->isCompleted() || !$exit->staff) {
            return null;
        }
        $staff = $exit->staff;
        $start = $this->employmentStart($staff);
        $last = $this->lastDay($exit);
        $positions = Contract::with('position')->where('staff_id', $staff->id)->orderBy('date_start')->get()
            ->map(fn ($contract) => $contract->position?->position_name)->filter()->unique()->values()->all();
        $service = null;
        if ($start && $last && $last->gte($start)) {
            $diff = $start->diff($last->addDay());
            $service = trim(($diff->y ? $diff->y . ($diff->y === 1 ? ' year ' : ' years ') : '') . ($diff->m ? $diff->m . ($diff->m === 1 ? ' month' : ' months') : ($diff->y ? '' : $diff->d . ' days')));
        }

        return ['name' => $staff->full_names, 'number' => $staff->staff_number, 'positions' => $positions ?: array_filter([$staff->position?->position_name]),
            'start' => $start, 'last' => $last, 'service' => $service];
    }

    /* --------------------------------------------------------------- changing */

    /** The disciplinary case behind a dismissal, when the exit was started from one that really ended in dismissal. */
    private function disciplineLink(int $caseId, Staff $staff): array
    {
        $case = $caseId ? DisciplineCase::where('id', $caseId)->where('staff_id', $staff->id)->first() : null;
        $outcome = $case?->outcome;
        if (!$outcome || !in_array($outcome->final_decision ?: $outcome->decision, DisciplineFile::DISMISSALS, true)) {
            return [];
        }

        return ['discipline_case_id' => $case->id, 'discipline_outcome_id' => $outcome->id];
    }

    /**
     * Start an exit.
     *
     * @param  array{staff_id?: mixed, way?: mixed, notice_date?: ?string, last_working_day?: ?string, reason?: ?string}  $input
     * @param  UploadedFile[]  $files  supporting documents (the resignation letter, the dismissal letter...)
     */
    public function start(array $input, array $files, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $staff = Staff::find((int) ($input['staff_id'] ?? 0));
        if (!$staff) {
            throw ValidationException::withMessages(['staff_id' => ['Choose the staff member who is leaving.']]);
        }
        if (!in_array((int) $staff->current_status_id, self::EMPLOYED, true)) {
            throw ValidationException::withMessages(['staff_id' => ["{$staff->full_names} is already marked as Terminated."]]);
        }
        if ($this->openExitFor($staff->id)) {
            throw ValidationException::withMessages(['staff_id' => ["{$staff->full_names} already has an open exit. Open it from the list to change it."]]);
        }
        $details = $this->details($input, $staff, $today);
        $this->assertDocuments($details['way'], $files);
        $link = $this->disciplineLink((int) ($input['discipline_case'] ?? 0), $staff);

        $exit = $this->withStoredFiles($files, function (array $stored) use ($staff, $details, $userId, $link) {
            return DB::transaction(function () use ($staff, $details, $userId, $stored, $link) {
                $exit = new EmployeeTermination([
                    'date_time' => now(), 'staff_id' => $staff->id, 'created_by_id' => $userId, 'current_status_id' => 1, 'exit_status' => EmployeeTermination::OPEN,
                    'termination_reason_id' => (string) $details['way'], 'notice_date' => $details['notice']?->toDateString(),
                    'last_working_day' => $details['last']->toDateString(), 'reason_details' => $details['reason'], 'severerance_payment' => 0,
                    'documents' => $stored ? 'YES' : 'NO',
                ] + $link);
                $changed = $this->applyContractEnds($exit, $details['last']);
                $this->fillFromContract($exit, $staff, $details['last']);
                $exit->save();
                $this->keepDocuments($exit, $stored);

                $alreadyPaid = $this->monthAlreadyPaid($staff->id, $details['last']);
                $this->record($exit, EmployeeTerminationEvent::STARTED,
                    'Exit started: ' . ExitTypes::label($details['way']) . '. Last working day ' . $details['last']->format('d M Y') . '.' . $this->contractNote($changed),
                    ['way' => $details['way'], 'notice_date' => $details['notice']?->toDateString(), 'last_working_day' => $details['last']->toDateString(),
                        'contracts' => $changed, 'documents' => array_column($stored, 'name'), 'month_already_paid' => $alreadyPaid], $userId);

                return $exit->fresh();
            });
        });

        // A way of leaving that sends a notice to clear (Absconded): the person is emailed now that the exit is saved
        return app(ExitClearanceNotice::class)->sendOnStart($exit, $userId);
    }

    /** Change the details of an open exit (the person stays the same). Moving the last working day moves the contract end with it. */
    public function updateDetails(EmployeeTermination $exit, array $input, array $files, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $this->assertOpen($exit, 'way');
        $staff = $exit->staff ?? throw ValidationException::withMessages(['way' => ['This exit has no staff member.']]);
        $details = $this->details($input, $staff, $today, false, (int) $exit->termination_reason_id);
        $this->assertDocuments($details['way'], $files, $exit);
        $todayDay = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        if ($details['way'] !== (int) $exit->termination_reason_id || $details['last']->toDateString() !== $exit->last_working_day?->toDateString()
            || $details['notice']?->toDateString() !== $exit->notice_date?->toDateString()) {
            app(FinalDues::class)->assertNotPaid($exit, 'last_working_day', 'the last working day, the way of leaving and the notice date can no longer change');
        }

        $saved = $this->withStoredFiles($files, function (array $stored) use ($exit, $staff, $details, $userId, $todayDay) {
            return DB::transaction(function () use ($exit, $staff, $details, $userId, $stored, $todayDay) {
                $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
                $this->assertOpen($exit, 'way');
                $before = ['way' => (int) $exit->termination_reason_id, 'notice' => $exit->notice_date?->toDateString(), 'last' => $exit->last_working_day?->toDateString(), 'reason' => $exit->reason_details];

                $exit->fill([
                    'termination_reason_id' => (string) $details['way'], 'notice_date' => $details['notice']?->toDateString(),
                    'last_working_day' => $details['last']->toDateString(), 'reason_details' => $details['reason'], 'ready_notified_at' => null,
                ]);
                if ($stored) {
                    $exit->documents = 'YES';
                }
                $changed = $this->applyContractEnds($exit, $details['last']);
                $this->fillFromContract($exit, $staff, $details['last']);
                $exit->save();
                $this->keepDocuments($exit, $stored);
                app(FinalDues::class)->exitChanged($exit, $userId);

                $what = [];
                if ($before['way'] !== $details['way']) {
                    $what[] = 'way of leaving ' . ExitTypes::label($before['way']) . ' to ' . ExitTypes::label($details['way']);
                }
                if ($before['notice'] !== $details['notice']?->toDateString()) {
                    $what[] = 'notice date ' . $this->day($before['notice']) . ' to ' . $this->day($details['notice']?->toDateString());
                }
                if ($before['last'] !== $details['last']->toDateString()) {
                    $what[] = 'last working day ' . $this->day($before['last']) . ' to ' . $details['last']->format('d M Y');
                }
                if ($before['reason'] !== $details['reason']) {
                    $what[] = 'the reason';
                }
                if ($stored) {
                    $what[] = count($stored) . ' document(s) added';
                }
                $this->record($exit, EmployeeTerminationEvent::CHANGED, 'Details changed: ' . ($what ? implode('; ', $what) : 'nothing') . '.' . $this->contractNote($changed),
                    ['before' => $before, 'contracts' => $changed, 'last_working_day' => $details['last']->toDateString(),
                        'month_already_paid' => $before['last'] !== $details['last']->toDateString() ? $this->monthAlreadyPaid($staff->id, $details['last']) : $this->latestPaidFlag($exit)], $userId);

                // The login was switched off because the last working day had passed; it has moved to today or later, so it goes back on
                if ($exit->login_blocked_at !== null && $details['last']->gte($todayDay)) {
                    $this->unblockLogins($exit, $userId, 'The last working day moved to ' . $details['last']->format('d M Y') . ', so the login was switched back on.');
                }

                return $exit->fresh();
            });
        });

        // Changed to a way of leaving that sends a notice to clear, and none was sent yet: the person is emailed now
        return app(ExitClearanceNotice::class)->sendOnStart($saved, $userId);
    }

    /** Clearance: whether company assets were returned and the work handed over. Either can be answered on its own. */
    public function saveClearance(EmployeeTermination $exit, array $input, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $this->assertOpen($exit, 'assets_status');
        $assets = ($input['assets_status'] ?? '') === '' ? null : (string) $input['assets_status'];
        $handover = ($input['handover_status'] ?? '') === '' ? null : (string) $input['handover_status'];
        $to = ($input['handover_staff_id'] ?? '') === '' ? null : (int) $input['handover_staff_id'];
        $errors = [];
        if ($assets !== null && !isset(EmployeeTermination::ASSETS[$assets])) {
            $errors['assets_status'] = 'Choose one of the answers.';
        }
        if ($handover !== null && !isset(EmployeeTermination::HANDOVER[$handover])) {
            $errors['handover_status'] = 'Choose one of the answers.';
        }
        if ($handover === 'done' && $to !== null && ($to === (int) $exit->staff_id || !Staff::whereKey($to)->exists())) {
            $errors['handover_staff_id'] = 'Choose who the work was handed over to (not the person leaving).';
        }
        if ($assets === null && $handover === null) {
            $errors['assets_status'] = 'Answer at least one of the questions.';
        }
        // "Not returned" and "Not done" are for someone who was given the notice to clear and did not clear in time
        $errors += app(ExitClearanceNotice::class)->outcomeErrors($exit, $assets, $handover, $today);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($exit, $input, $userId, $assets, $handover, $to) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            $this->assertOpen($exit, 'assets_status');
            $exit->fill([
                'assets_status' => $assets, 'assets_notes' => $this->text($input['assets_notes'] ?? null),
                'handover_status' => $handover, 'handover_staff_id' => $handover === 'done' ? $to : null, 'handover_notes' => $this->text($input['handover_notes'] ?? null),
            ]);
            $done = $exit->clearanceDone();
            $exit->clearance_done_at = $done ? ($exit->clearance_done_at ?? now()) : null;
            $exit->clearance_done_by = $done ? ($exit->clearance_done_by ?? $userId) : null;
            $exit->save();

            $toName = $to ? Staff::whereKey($to)->value('full_names') : null;
            $this->record($exit, EmployeeTerminationEvent::CLEARANCE,
                'Clearance saved. Assets: ' . ($assets ? strtolower(EmployeeTermination::ASSETS[$assets]) : 'not answered yet') . '. Handover: '
                    . ($handover ? strtolower(EmployeeTermination::HANDOVER[$handover]) . ($toName ? ' to ' . $toName : '') : 'not answered yet') . '.',
                ['assets' => $assets, 'handover' => $handover, 'handover_staff_id' => $to], $userId);

            return $exit->fresh();
        });
    }

    public function recordInterview(EmployeeTermination $exit, array $input, ?int $userId): EmployeeTermination
    {
        $this->assertOpen($exit, 'feedback');
        $reason = $this->text($input['reason_confirmation'] ?? null);
        $feedback = $this->text($input['feedback'] ?? null);
        $rating = ($input['would_recommend_rating'] ?? '') === '' ? null : (int) $input['would_recommend_rating'];
        if (mb_strlen((string) $reason) < self::MIN_TEXT && mb_strlen((string) $feedback) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['feedback' => ['Write what was said in the interview, or skip it with the reason.']]);
        }
        if ($rating !== null && ($rating < 1 || $rating > 5)) {
            throw ValidationException::withMessages(['would_recommend_rating' => ['Choose a rating from 1 to 5.']]);
        }

        return DB::transaction(function () use ($exit, $reason, $feedback, $rating, $userId) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            $this->assertOpen($exit, 'feedback');
            $existing = ExitInterview::where('termination_id', $exit->id)->first();
            ExitInterview::updateOrCreate(['termination_id' => $exit->id], [
                'reason_confirmation' => $reason, 'feedback' => $feedback, 'would_recommend_rating' => $rating,
                'conducted_by' => $existing?->conducted_by ?? $userId, 'conducted_at' => $existing?->conducted_at ?? now(),
            ]);
            $exit->fill(['interview_skipped_reason' => null, 'interview_skipped_at' => null, 'interview_skipped_by' => null])->save();
            $this->record($exit, EmployeeTerminationEvent::INTERVIEW, $existing ? 'Exit interview changed.' : 'Exit interview recorded.', ['rating' => $rating], $userId);

            return $exit->fresh();
        });
    }

    /** The exit interview will not happen (declined, death, absconded...): the reason is kept instead. */
    public function skipInterview(EmployeeTermination $exit, ?string $reason, ?int $userId): EmployeeTermination
    {
        $this->assertOpen($exit, 'skip_reason');
        $reason = $this->text($reason);
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['skip_reason' => ['Give the reason the interview is skipped.']]);
        }
        if (ExitInterview::where('termination_id', $exit->id)->exists()) {
            throw ValidationException::withMessages(['skip_reason' => ['The exit interview is already recorded.']]);
        }

        return DB::transaction(function () use ($exit, $reason, $userId) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            $this->assertOpen($exit, 'skip_reason');
            $exit->fill(['interview_skipped_reason' => $reason, 'interview_skipped_at' => now(), 'interview_skipped_by' => $userId])->save();
            $this->record($exit, EmployeeTerminationEvent::INTERVIEW_SKIPPED, 'Exit interview skipped: ' . $reason, [], $userId);

            return $exit->fresh();
        });
    }

    /**
     * Complete the exit: the person is marked Terminated, the exit date, type and reason go on their staff record, the contract ends on the
     * last working day, the login is switched off and salary advance requests still waiting are cancelled.
     */
    public function complete(EmployeeTermination $exit, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $this->assertOpen($exit, 'complete');
        $state = $this->state($exit, $today);
        if (!$state['can_complete']) {
            throw ValidationException::withMessages(['complete' => ['It cannot be completed yet. ' . $state['next']]]);
        }

        $exit = DB::transaction(function () use ($exit, $userId, $today) {
            $exit = EmployeeTermination::with('staff')->lockForUpdate()->findOrFail($exit->id);
            $this->assertOpen($exit, 'complete');
            $staff = Staff::lockForUpdate()->findOrFail($exit->staff_id);
            $last = $this->lastDay($exit);

            $changed = $this->applyContractEnds($exit, $last);
            $statusBefore = (int) $staff->current_status_id;
            $staff->forceFill(['current_status_id' => self::TERMINATED] + $this->staffExitFields($exit, $last))->save();

            $blocked = $exit->login_blocked_at === null ? $this->blockLogins($exit, $userId, 'The exit was completed, so the login was switched off.') : [];
            $cancelled = $this->cancelAdvances($exit, $userId);
            $closedLoans = app(FinalDues::class)->closeRecoveredLoans($exit, $userId);

            $exit->fill([
                'exit_status' => EmployeeTermination::COMPLETED, 'current_status_id' => 5, 'completed_at' => now(), 'completed_by' => $userId,
                'staff_status_before' => $statusBefore,
            ])->save();

            $this->record($exit, EmployeeTerminationEvent::COMPLETED,
                'Exit completed. ' . $staff->full_names . ' is now marked Terminated, with ' . $last->format('d M Y') . ' as the exit date.'
                    . ($cancelled ? ' ' . $cancelled . ' salary advance request(s) still waiting were cancelled.' : '')
                    . ($closedLoans ? ' ' . $closedLoans . ' loan(s) or advance(s) were closed: the final dues recovered them.' : '') . $this->contractNote($changed),
                ['staff_status_before' => $statusBefore, 'contracts' => $changed, 'blocked_user_ids' => $blocked, 'advances_cancelled' => $cancelled], $userId);

            return $exit->fresh(['staff']);
        });

        $this->tell($this->usersWithRoles(array_merge(config('exits.hr_roles', []), config('exits.accounts_roles', []))), $exit, 'StaffExitCompleted',
            'Exit completed: ' . ($exit->staff?->full_names ?? 'a staff member'),
            ($exit->staff?->full_names ?? 'A staff member') . ' (' . $exit->way_label . ') left on ' . $this->lastDay($exit)->format('d M Y') . ' and is now marked Terminated.');

        return $exit;
    }

    /** Reopen a completed exit to correct it: the staff record goes back to how it was. The login stays off (cancel the exit to switch it on). */
    public function reopen(EmployeeTermination $exit, ?string $reason, ?int $userId): EmployeeTermination
    {
        $reason = $this->text($reason);
        if (!$exit->isCompleted()) {
            throw ValidationException::withMessages(['reopen_reason' => ['Only a completed exit can be reopened.']]);
        }
        if ($exit->past_record) {
            throw ValidationException::withMessages(['reopen_reason' => ['A past exit cannot be reopened. Remove the record and record it again.']]);
        }
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reopen_reason' => ['Give the reason for reopening it.']]);
        }

        return DB::transaction(function () use ($exit, $reason, $userId) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            if (!$exit->isCompleted()) {
                throw ValidationException::withMessages(['reopen_reason' => ['Only a completed exit can be reopened.']]);
            }
            $staff = Staff::lockForUpdate()->find($exit->staff_id);
            $restored = null;
            if ($staff && (int) $staff->current_status_id === self::TERMINATED) {
                $restored = in_array((int) $exit->staff_status_before, self::EMPLOYED, true) ? (int) $exit->staff_status_before : 1;
                $staff->forceFill(['current_status_id' => $restored] + $this->staffExitFields(null, null))->save();
            }
            $exit->fill(['exit_status' => EmployeeTermination::OPEN, 'current_status_id' => 1, 'completed_at' => null, 'completed_by' => null, 'ready_notified_at' => null])->save();
            $this->record($exit, EmployeeTerminationEvent::REOPENED,
                'Reopened: ' . $reason . ($restored ? ' The staff record is ' . (Staff::STATUSES[$restored] ?? 'Active') . ' again and its exit date was cleared.' : '')
                    . ' The login stays switched off; cancel the exit to switch it back on.', ['staff_status' => $restored], $userId);

            return $exit->fresh();
        });
    }

    /**
     * Staff marked Terminated with no exit recorded (they left before the exit process): who can be given a past exit, with the date the
     * system estimates for them, if any (the end of the last payslip month, else the end of the last contract).
     *
     * clash is the start of a later contract when the estimate comes before it (the estimate cannot be right then).
     *
     * @return Collection<int, array{id: int, name: string, number: ?string, estimate: ?string, source: ?string, clash: ?string}>
     */
    public function staffWhoLeftWithoutExit(): Collection
    {
        $recorded = EmployeeTermination::whereIn('exit_status', [EmployeeTermination::OPEN, EmployeeTermination::COMPLETED])->whereNotNull('staff_id')->pluck('staff_id')->all();
        $workforce = app(\App\Services\Risk\Workforce::class)->all();
        $dates = app(\App\Services\Risk\ExitDates::class);

        return Staff::where('current_status_id', self::TERMINATED)->whereNotIn('id', $recorded)->orderBy('full_names')->get(['id', 'full_names', 'staff_number'])
            ->map(function (Staff $staff) use ($workforce, $dates) {
                $person = $workforce->get($staff->id);

                return [
                    'id' => (int) $staff->id, 'name' => (string) $staff->full_names, 'number' => $staff->staff_number,
                    'estimate' => ($person['end'] ?? null) ? $person['end']->toDateString() : null,
                    'source' => $person['end_source'] ?? null,
                    'clash' => ($person['end'] ?? null) ? $dates->laterContractStart((int) $staff->id, $person['end'])?->toDateString() : null,
                ];
            })->values();
    }

    /**
     * Record the exit of someone who left before the exit process existed (already marked Terminated). It is saved as completed straight away:
     * the exit date, way of leaving and reason go on their staff record (an estimated date is replaced), their contract ends on the last working
     * day, their login is switched off and any salary advance request still waiting is cancelled. Notice is not required; nobody is told.
     *
     * @param  UploadedFile[]  $files
     */
    public function recordPast(array $input, array $files, ?int $userId, ?CarbonInterface $today = null): EmployeeTermination
    {
        $staff = Staff::find((int) ($input['staff_id'] ?? 0));
        if (!$staff) {
            throw ValidationException::withMessages(['staff_id' => ['Choose the staff member who left.']]);
        }
        if ((int) $staff->current_status_id !== self::TERMINATED) {
            throw ValidationException::withMessages(['staff_id' => ["{$staff->full_names} is not marked Terminated. Use Start an exit for someone still employed."]]);
        }
        if (EmployeeTermination::where('staff_id', $staff->id)->whereIn('exit_status', [EmployeeTermination::OPEN, EmployeeTermination::COMPLETED])->exists()) {
            throw ValidationException::withMessages(['staff_id' => ["{$staff->full_names} already has an exit recorded. Open it from the list."]]);
        }
        $details = $this->details($input, $staff, $today, true);
        $this->assertDocuments($details['way'], $files);

        return $this->withStoredFiles($files, function (array $stored) use ($staff, $details, $userId) {
            return DB::transaction(function () use ($staff, $details, $userId, $stored) {
                $before = $staff->exit_date ? substr((string) $staff->getRawOriginal('exit_date'), 0, 10) : null;
                $exit = new EmployeeTermination([
                    'date_time' => now(), 'staff_id' => $staff->id, 'created_by_id' => $userId, 'current_status_id' => 5, 'exit_status' => EmployeeTermination::COMPLETED,
                    'past_record' => true, 'termination_reason_id' => (string) $details['way'], 'notice_date' => $details['notice']?->toDateString(),
                    'last_working_day' => $details['last']->toDateString(), 'reason_details' => $details['reason'], 'severerance_payment' => 0,
                    'documents' => $stored ? 'YES' : 'NO', 'completed_at' => now(), 'completed_by' => $userId, 'staff_status_before' => self::TERMINATED,
                ]);
                $changed = $this->applyContractEnds($exit, $details['last']);
                $this->fillFromContract($exit, $staff, $details['last']);
                $exit->save();
                $this->keepDocuments($exit, $stored);

                $staff->forceFill($this->staffExitFields($exit, $details['last']))->save();
                $blocked = $this->blockLogins($exit, $userId, 'They had already left, so the login was switched off.');
                $cancelled = $this->cancelAdvances($exit, $userId);

                $this->record($exit, EmployeeTerminationEvent::RECORDED_PAST,
                    'Past exit recorded: ' . ExitTypes::label($details['way']) . '. Last working day ' . $details['last']->format('d M Y') . '.'
                        . ($before && $before !== $details['last']->toDateString() ? ' It replaces the date the system had (' . CarbonImmutable::parse($before)->format('d M Y') . ').' : '')
                        . ($cancelled ? ' ' . $cancelled . ' salary advance request(s) still waiting were cancelled.' : '') . $this->contractNote($changed),
                    ['way' => $details['way'], 'last_working_day' => $details['last']->toDateString(), 'replaced_date' => $before, 'contracts' => $changed,
                        'blocked_user_ids' => $blocked, 'advances_cancelled' => $cancelled, 'documents' => array_column($stored, 'name')], $userId);

                return $exit->fresh();
            });
        });
    }

    /**
     * Remove a past exit that was recorded wrongly, so it can be recorded again: the exit date comes off the staff record (they stay Terminated)
     * and a contract end date it set is put back. The login stays off: they had left.
     */
    public function removePast(EmployeeTermination $exit, ?string $reason, ?int $userId): EmployeeTermination
    {
        $reason = $this->text($reason);
        if (!$exit->past_record || !$exit->isCompleted()) {
            throw ValidationException::withMessages(['remove_reason' => ['Only a past exit can be removed this way.']]);
        }
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['remove_reason' => ['Give the reason for removing it.']]);
        }

        return DB::transaction(function () use ($exit, $reason, $userId) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            $restored = $this->restoreContractEnds($exit);
            $staff = Staff::lockForUpdate()->find($exit->staff_id);
            if ($staff && $exit->last_working_day && substr((string) $staff->getRawOriginal('exit_date'), 0, 10) === $exit->last_working_day->toDateString()) {
                $staff->forceFill($this->staffExitFields(null, null))->save();
            }
            $exit->fill(['exit_status' => EmployeeTermination::CANCELLED, 'current_status_id' => 1, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => $reason])->save();
            $this->record($exit, EmployeeTerminationEvent::CANCELLED,
                'Past exit removed: ' . $reason . ' The exit date was taken off the staff record.' . ($restored['restored'] ? ' The contract end date was put back.' : '') . ' The login stays off.',
                ['contracts_restored' => $restored['restored'], 'contracts_left' => $restored['left']], $userId);

            return $exit->fresh();
        });
    }

    /** Cancel an open exit (a withdrawn resignation, an exit started by mistake): the contract end dates and the logins are put back. */
    public function cancel(EmployeeTermination $exit, ?string $reason, ?int $userId): EmployeeTermination
    {
        $this->assertOpen($exit, 'cancel_reason');
        $reason = $this->text($reason);
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['cancel_reason' => ['Give the reason for cancelling the exit.']]);
        }
        app(FinalDues::class)->assertNotPaid($exit, 'cancel_reason', 'the exit cannot be cancelled here');

        return DB::transaction(function () use ($exit, $reason, $userId) {
            $exit = EmployeeTermination::lockForUpdate()->findOrFail($exit->id);
            $this->assertOpen($exit, 'cancel_reason');
            ['restored' => $restored, 'left' => $skipped] = $this->restoreContractEnds($exit);
            app(FinalDues::class)->cancelFor($exit, $userId);
            if ($exit->login_blocked_at !== null) {
                $this->unblockLogins($exit, $userId, 'The exit was cancelled, so the login was switched back on.');
            }
            $exit->fill(['exit_status' => EmployeeTermination::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => $reason])->save();
            $this->record($exit, EmployeeTerminationEvent::CANCELLED,
                'Exit cancelled: ' . $reason . ($restored ? ' The contract end date was put back.' : '') . ($skipped ? ' A contract end date changed since the exit started was left as it is.' : ''),
                ['contracts_restored' => $restored, 'contracts_left' => $skipped], $userId);

            return $exit->fresh();
        });
    }

    /**
     * Put back the contract end dates this exit changed. Only an end date that is still the one the exit set is put back; one changed since then
     * by someone else is left alone.
     *
     * @return array{restored: array<int, array{contract_id: int, to: ?string}>, left: int[]}
     */
    private function restoreContractEnds(EmployeeTermination $exit): array
    {
        $restored = [];
        $left = [];
        $last = $exit->last_working_day?->toDateString();
        foreach (($exit->contract_ends_before ?? []) as $contractId => $original) {
            $contract = Contract::find((int) $contractId);
            if (!$contract) {
                continue;
            }
            $current = $contract->date_end?->toDateString();
            if ($current === $original) {
                continue;
            }
            if ($current === $last) {
                $contract->forceFill(['date_end' => $original])->save();
                $restored[] = ['contract_id' => (int) $contract->id, 'to' => $original];
            } else {
                $left[] = (int) $contract->id;
            }
        }

        return ['restored' => $restored, 'left' => $left];
    }

    /* ------------------------------------------------------------ daily check */

    /**
     * Run each morning: switch off the login of anyone whose last working day has passed, and tell HR once when an exit is ready to complete.
     *
     * @return array{blocked: int, ready: int}
     */
    public function runDaily(?CarbonInterface $today = null, bool $dryRun = false): array
    {
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $result = ['blocked' => 0, 'ready' => 0];
        $hr = null;

        $exits = EmployeeTermination::with(['staff', 'exitInterview'])->where('exit_status', EmployeeTermination::OPEN)->whereNotNull('last_working_day')
            ->whereDate('last_working_day', '<', $today->toDateString())->orderBy('id')->get();
        foreach ($exits as $exit) {
            $name = $exit->staff?->full_names ?? 'A staff member';
            if ($exit->login_blocked_at === null) {
                $result['blocked']++;
                if (!$dryRun) {
                    DB::transaction(fn () => $this->blockLogins($exit, null, 'The last working day (' . $exit->last_working_day->format('d M Y') . ') has passed, so the login was switched off.'));
                    $exit->refresh();
                    $state = $this->state($exit, $today);
                    $this->tell($hr ??= $this->usersWithRoles(config('exits.hr_roles', [])), $exit, 'StaffExitLoginOff', "{$name}'s login was switched off",
                        "{$name}'s last working day was " . $exit->last_working_day->format('d M Y') . ', so their login has been switched off.'
                            . ($state['can_complete'] ? ' The exit can now be completed.' : ' Still to do: ' . $state['next']));
                    if ($state['can_complete']) {
                        $exit->forceFill(['ready_notified_at' => now()])->save();
                        $result['ready']++;
                    }
                }

                continue;
            }

            if ($exit->ready_notified_at === null && $this->state($exit, $today)['can_complete']) {
                $result['ready']++;
                if (!$dryRun) {
                    $this->tell($hr ??= $this->usersWithRoles(config('exits.hr_roles', [])), $exit, 'StaffExitReady', "{$name}'s exit is ready to complete",
                        "Everything is done for {$name}'s exit, and the final payroll is approved. Complete it to mark them Terminated.");
                    $exit->forceFill(['ready_notified_at' => now()])->save();
                }
            }
        }

        return $result;
    }

    /* ---------------------------------------------------------------- logins */

    /** Switch off the logins of the person leaving and end any session they have open. @return int[] the logins switched off */
    public function blockLogins(EmployeeTermination $exit, ?int $userId, string $why): array
    {
        $ids = $this->loginIdsOf((int) $exit->staff_id);
        $blocked = [];
        foreach (User::whereIn('id', $ids)->get() as $user) {
            if ((int) $user->block !== 1) {
                $user->forceFill(['block' => 1])->save();
                $blocked[] = (int) $user->id;
            }
            // The single-login check signs out a session that is not the one remembered for the user, so this ends any open session
            Cache::forever('onelogin_user_' . $user->id, 'ended-by-staff-exit-' . $exit->id);
        }
        $exit->forceFill([
            'login_blocked_at' => now(),
            'blocked_user_ids' => array_values(array_unique(array_merge($exit->blocked_user_ids ?? [], $blocked))) ?: null,
        ])->save();
        $this->record($exit, EmployeeTerminationEvent::LOGIN_BLOCKED,
            $ids ? $why . ($blocked ? '' : ' (It was already switched off.)') : 'There is no login to switch off: ' . ($exit->staff?->full_names ?? 'the staff member') . ' has none.',
            ['user_ids' => $blocked], $userId);

        return $blocked;
    }

    /** Switch back on only the logins this exit switched off. */
    public function unblockLogins(EmployeeTermination $exit, ?int $userId, string $why): void
    {
        $ids = $exit->blocked_user_ids ?? [];
        foreach (User::whereIn('id', $ids)->get() as $user) {
            $user->forceFill(['block' => 0])->save();
            Cache::forget('onelogin_user_' . $user->id);
        }
        $exit->forceFill(['login_blocked_at' => null, 'blocked_user_ids' => null])->save();
        $this->record($exit, EmployeeTerminationEvent::LOGIN_RESTORED, $ids ? $why : str_replace('the login was switched back on', 'there was no login to switch back on', $why), ['user_ids' => $ids], $userId);
    }

    /* --------------------------------------------------------------- helpers */

    private function lastDay(EmployeeTermination $exit): ?CarbonImmutable
    {
        return $exit->last_working_day ? CarbonImmutable::parse($exit->last_working_day->toDateString()) : null;
    }

    /**
     * Check what HR entered for the way of leaving, the dates and the reason.
     *
     * @return array{way: int, notice: ?CarbonImmutable, last: CarbonImmutable, reason: string}
     */
    private function details(array $input, Staff $staff, ?CarbonInterface $today, bool $past = false, ?int $keepWay = null): array
    {
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $errors = [];
        $way = $input['way'] ?? null;
        if (!ExitTypes::exists($way)) {
            $errors['way'] = 'Choose how they are leaving.';
        } elseif (!ExitTypes::isSelectable($way) && (int) $way !== $keepWay) {
            // HR switched this way off under Ways of leaving: it cannot be chosen for another exit, but an exit that already has it keeps it
            $errors['way'] = ExitTypes::label($way) . ' is switched off. Choose another way of leaving.';
        }
        $last = $this->date($input['last_working_day'] ?? null);
        $notice = $this->date($input['notice_date'] ?? null);
        $start = $this->employmentStart($staff);

        if (($input['last_working_day'] ?? '') === '' || $input['last_working_day'] === null) {
            $errors['last_working_day'] = 'Enter the last working day.';
        } elseif ($last === null) {
            $errors['last_working_day'] = 'Enter the date like 2026-12-31.';
        } elseif ($past && $last->gte($today)) {
            $errors['last_working_day'] = 'For a past exit the last working day must be before today. Use Start an exit for someone still working.';
        } elseif ($last->gt($today->addDays((int) config('exits.max_days_ahead', 366)))) {
            $errors['last_working_day'] = 'The last working day can be at most a year ahead.';
        } elseif ($start && $last->lt($start)) {
            $errors['last_working_day'] = "The last working day is before {$staff->full_names} started ({$start->format('d M Y')}).";
        }

        if (($input['notice_date'] ?? '') !== '' && $input['notice_date'] !== null && $notice === null) {
            $errors['notice_date'] = 'Enter the date like 2026-12-01.';
        } elseif ($notice === null && ExitTypes::expectsNotice($way) && !$past) {
            // Someone who left before the exit process may have no notice date on file
            $errors['notice_date'] = 'Enter the date notice was given.';
        } elseif ($notice !== null && $notice->gt($today)) {
            $errors['notice_date'] = 'The notice date cannot be in the future.';
        } elseif ($notice !== null && $last !== null && $notice->gt($last)) {
            $errors['notice_date'] = 'Notice cannot be given after the last working day.';
        }

        $reason = $this->text($input['reason'] ?? null);
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            $errors['reason'] = 'Give the reason in a few words.';
        } elseif (mb_strlen($reason) > 2000) {
            $errors['reason'] = 'Keep the reason under 2,000 characters.';
        }

        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($message) => [$message], $errors));
        }

        return ['way' => (int) $way, 'notice' => $notice, 'last' => $last, 'reason' => $reason];
    }

    /**
     * Some ways of leaving need supporting documents (a resignation needs its letter). There must be at least one: uploaded now, or already on the
     * exit being changed.
     *
     * @param  UploadedFile[]  $files
     */
    private function assertDocuments(int $way, array $files, ?EmployeeTermination $exit = null): void
    {
        if (!ExitTypes::requiresDocuments($way)) {
            return;
        }
        $uploaded = collect($files)->contains(fn ($file) => $file instanceof UploadedFile);
        if ($uploaded || ($exit && $exit->documentTrackers()->exists())) {
            return;
        }
        $label = ExitTypes::label($way);
        throw ValidationException::withMessages(['documents' => ["{$label} needs at least one supporting document. Attach the letter or form that supports it, for example the resignation letter."]]);
    }

    /**
     * How many days short the notice was: the notice date plus the notice expected for the way of leaving, against the last working day. Null when
     * no notice is expected, no notice date is recorded, or enough notice was given.
     *
     * @return array{days: int, required_until: CarbonImmutable, words: string}|null
     */
    public function noticeShortfall(EmployeeTermination $exit): ?array
    {
        $last = $this->lastDay($exit);
        $way = (int) $exit->termination_reason_id;
        if ($last === null || !$exit->notice_date || !ExitTypes::expectsNotice($way)) {
            return null;
        }
        [$until, $words] = $this->noticeRequired($way, CarbonImmutable::parse($exit->notice_date->toDateString()));

        return $last->lt($until) ? ['days' => (int) $last->diffInDays($until), 'required_until' => $until, 'words' => $words] : null;
    }

    /** @return array{0: CarbonImmutable, 1: string} the day notice runs to, and how it is said */
    private function noticeRequired(int $way, CarbonImmutable $notice): array
    {
        if ($way === ExitTypes::PROBATION) {
            $days = (int) config('exits.probation_notice_days', 7);

            return [$notice->addDays($days), $days . ($days === 1 ? ' day' : ' days') . "' notice"];
        }
        $months = (int) config('exits.notice_months', 1);

        return [$notice->addMonthsNoOverflow($months), $months . ($months === 1 ? ' month' : ' months') . "' notice"];
    }

    /**
     * Make the person's contracts end on the last working day, remembering each contract's end date before the exit changed it. Moving the
     * last working day later puts back an end date this exit shortened, up to its original date. A contract that starts after the last working
     * day stops the exit: payroll would pay it.
     *
     * @return array<int, array{contract_id: int, from: ?string, to: ?string}> what changed
     */
    private function applyContractEnds(EmployeeTermination $exit, CarbonImmutable $last): array
    {
        $contracts = Contract::where('staff_id', $exit->staff_id)->where('current_status_id', 5)->get();
        foreach ($contracts as $contract) {
            if ($contract->date_start && $contract->date_start->copy()->startOfDay()->gt($last)) {
                throw ValidationException::withMessages(['last_working_day' => [$exit->past_record
                    ? 'They have a contract that starts on ' . $contract->date_start->format('d M Y') . ', after this last working day, so they were still under contract then. Check the date, or correct the contract in Contracts.'
                    : 'They have a contract that starts on ' . $contract->date_start->format('d M Y') . ', after the last working day. Remove or change it in Contracts first, so payroll does not pay it.',
                ]]);
            }
        }

        $before = $exit->contract_ends_before ?? [];
        $changed = [];
        $lastText = $last->toDateString();
        foreach ($contracts as $contract) {
            $key = (string) $contract->id;
            $current = $contract->date_end?->toDateString();
            $original = array_key_exists($key, $before) ? $before[$key] : $current;
            $target = ($original === null || $original > $lastText) ? $lastText : $original;
            if ($target !== $current) {
                if (!array_key_exists($key, $before)) {
                    $before[$key] = $current;
                }
                $contract->forceFill(['date_end' => $target])->save();
                $changed[] = ['contract_id' => (int) $contract->id, 'from' => $current, 'to' => $target];
            }
        }
        $exit->contract_ends_before = $before ?: null;

        return $changed;
    }

    /** The contract the exit is about (the one running on the last working day, else the latest), the years served and the yearly basic pay. */
    private function fillFromContract(EmployeeTermination $exit, Staff $staff, CarbonImmutable $last): void
    {
        $contracts = Contract::where('staff_id', $staff->id)->orderByDesc('date_start')->orderByDesc('id')->get();
        $before = $exit->contract_ends_before ?? [];
        $running = $contracts->first(function ($contract) use ($last, $before) {
            $end = array_key_exists((string) $contract->id, $before) ? $before[(string) $contract->id] : $contract->date_end?->toDateString();

            return (int) $contract->current_status_id === 5 && (!$contract->date_start || $contract->date_start->copy()->startOfDay()->lte($last))
                && ($end === null || $end >= $last->toDateString());
        });
        $contract = $running ?? $contracts->first();
        $start = $this->employmentStart($staff);

        $exit->contract_id = $contract?->id;
        $exit->years_served = $start && $last->gte($start) ? (int) $start->diffInYears($last) : 0;
        $exit->pay_per_year = $contract ? round((float) $contract->basic_salary * 12, 2) : null;
    }

    /** The exit fields on the staff record, written when the exit is completed (null values clear them when it is reopened). */
    private function staffExitFields(?EmployeeTermination $exit, ?CarbonImmutable $last): array
    {
        if (!Schema::hasColumn('sys_staff', 'exit_date')) {
            return [];
        }
        $fields = [
            'exit_date' => $last?->toDateString(),
            'exit_type' => $exit ? ExitTypes::key($exit->termination_reason_id) : null,
            'exit_reason' => $exit?->reason_details !== null ? mb_substr($exit->reason_details, 0, 255) : null,
        ];
        if (Schema::hasColumn('sys_staff', 'exit_date_estimated')) {
            $fields['exit_date_estimated'] = false;
        }

        return $fields;
    }

    /** Whether the payroll of the month of the last working day was already approved, so the whole month may have been paid. */
    private function monthAlreadyPaid(int $staffId, CarbonImmutable $last): bool
    {
        if ($last->isSameDay($last->endOfMonth())) {
            return false;
        }
        return $this->finalPayroll($staffId, $last)['approved'];
    }

    private function latestPaidFlag(EmployeeTermination $exit): bool
    {
        return (bool) ($exit->events()->whereIn('type', [EmployeeTerminationEvent::STARTED, EmployeeTerminationEvent::CHANGED])->first()?->data['month_already_paid'] ?? false);
    }

    private function cancelAdvances(EmployeeTermination $exit, ?int $userId): int
    {
        if (!Schema::hasTable('sys_hr_salary_advances')) {
            return 0;
        }
        $count = 0;
        $service = app(SalaryAdvances::class);
        foreach (SalaryAdvance::where('staff_id', $exit->staff_id)->whereIn('status', SalaryAdvance::OPEN)->get() as $advance) {
            $service->cancelBecauseLeft($advance, $userId, 'Cancelled because the staff member left (exit completed).');
            $count++;
        }

        return $count;
    }

    /** @return int[] every login linked to the staff member */
    private function loginIdsOf(int $staffId): array
    {
        if ($staffId <= 0) {
            return [];
        }
        $linked = Schema::hasTable('sys_user_staff_links') ? UserStaffLink::where('staff_id', $staffId)->pluck('user_id') : collect();

        return $linked->merge(User::where('staff_id', $staffId)->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Logins with these roles that can be told (not blocked, activated). */
    public function usersWithRoles(array $roles): Collection
    {
        if (!$roles) {
            return collect();
        }

        return User::where(fn ($q) => $q->whereNull('block')->orWhere('block', 0))
            ->whereHas('roles', fn ($q) => $q->whereIn('name', $roles))->get()
            ->filter(fn (User $user) => $user->activation === null || (int) $user->activation !== 0)->values();
    }

    /** Put a bell alert for these people (not for the person leaving). Also used by ExitClearanceNotice. */
    public function tell(Collection $users, EmployeeTermination $exit, string $type, string $title, string $message): void
    {
        $leaving = $this->loginIdsOf((int) $exit->staff_id);
        $url = route('employee.termination.show', Crypt::encrypt($exit->id), false);
        foreach ($users->unique('id') as $user) {
            if (in_array((int) $user->id, $leaving, true)) {
                continue; // the person leaving is not told about their own exit
            }
            Notification::create([
                'type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'data' => ['termination_id' => $exit->id, 'staff_id' => $exit->staff_id], 'title' => $title, 'message' => $message, 'action_url' => $url,
            ]);
        }
    }

    /** Add a line to the exit's history. Also used by ExitClearanceNotice. */
    public function record(EmployeeTermination $exit, string $type, string $summary, array $data, ?int $userId): void
    {
        EmployeeTerminationEvent::create([
            'termination_id' => $exit->id, 'staff_id' => $exit->staff_id, 'type' => $type, 'summary' => $summary,
            'data' => $data ?: null, 'user_id' => $userId, 'created_at' => now(),
        ]);
    }

    private function assertOpen(EmployeeTermination $exit, string $field): void
    {
        if (!$exit->isOpen()) {
            throw ValidationException::withMessages([$field => [$exit->isCompleted() ? 'This exit is completed. Reopen it first to change it.' : 'This exit was cancelled.']]);
        }
    }

    private function contractNote(array $changed): string
    {
        if (!$changed) {
            return '';
        }
        $to = collect($changed)->pluck('to')->filter()->unique()->map(fn ($day) => CarbonImmutable::parse($day)->format('d M Y'))->implode(', ');

        return ' The contract end date was set to ' . $to . '.';
    }

    /**
     * Store the uploaded documents first; if saving the exit then fails, they are removed again.
     *
     * @param  UploadedFile[]  $files
     */
    private function withStoredFiles(array $files, callable $work): EmployeeTermination
    {
        $stored = [];
        try {
            foreach ($files as $file) {
                if ($file instanceof UploadedFile) {
                    $stored[] = ['name' => $file->getClientOriginalName(), 'path' => $file->store('termination_documents', 'public')];
                }
            }

            return $work($stored);
        } catch (\Throwable $e) {
            foreach ($stored as $file) {
                Storage::disk('public')->delete($file['path']);
            }
            throw $e;
        }
    }

    private function keepDocuments(EmployeeTermination $exit, array $stored): void
    {
        foreach ($stored as $file) {
            EmployeeTerminationDocumentTracker::create(['parent_id' => $exit->id, 'documents' => $file['name'], 'params' => $file['path']]);
        }
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', trim((string) $value));
        } catch (\Throwable) {
            return null;
        }

        return $day && $day->format('Y-m-d') === trim((string) $value) ? $day : null;
    }

    private function day(?string $date): string
    {
        return $date ? CarbonImmutable::parse($date)->format('d M Y') : 'none';
    }

    private function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
