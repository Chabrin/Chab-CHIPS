<?php

namespace App\Services\SalaryAdvances;

use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Models\SalaryAdvanceEvent;
use App\Models\SalaryAdvanceOverride;
use App\Models\SalaryAdvanceSetting;
use App\Models\Staff;
use App\Models\User;
use App\Services\ProbationReviews;
use App\Services\ScheduledDeductions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Salary advances ("My Salary Advancements"): the rules, and every step a request goes through.
 *
 * Staff apply, then the supervisor (or a reliever) decides, then HR, then the accountant pays it, and payroll takes it back as a one-month
 * deduction. Only the legal limits are fixed: HR (or the Directors) can override the company rules in an emergency, each override with a
 * written reason that is kept. Nobody decides their own request, and no one person does two steps.
 */
class SalaryAdvances
{
    private const MIN_TEXT = 5;

    public function __construct(
        private AdvanceLimits $limits,
        private AdvanceRouter $router,
        private AdvanceNotifications $notifications,
        private ScheduledDeductions $deductions,
    ) {
    }

    /* ---------------------------------------------------------------- the rules */

    /** The payroll month a day falls in: the period on the calendar whose dates hold it. */
    public function periodFor(CarbonInterface $day): ?PayrollPeriod
    {
        return PayrollPeriod::query()->where('current_status_id', 5)
            ->whereDate('start_date', '<=', $day->toDateString())->whereDate('end_date', '>=', $day->toDateString())->orderBy('id')->first();
    }

    /** Whether payroll was already run for the period (a reversed run does not count: it can be run again). */
    public function payrollProcessed(PayrollPeriod $period): bool
    {
        return Schema::hasTable('payroll_runs') && PayrollRun::where('period_id', $period->id)->where('status', '!=', PayrollRun::STATUS_REVERSED)->exists();
    }

    /** Still on probation: the newest contract with a probation period has not been confirmed. */
    public function onProbation(int $staffId): bool
    {
        $probation = app(ProbationReviews::class)->forStaff($staffId);

        return $probation !== null && ($probation['state']['stage'] ?? null) !== ProbationReviews::STAGE_CONFIRMED;
    }

    /**
     * What applies to this staff member for a payroll month, and what an amount would break.
     *
     * Hard blocks stop a request outright. "Needs" are the company rules an emergency can override, each with HR's reason:
     * date (before the opening day), company_limit, second_advance and after_payroll. The date only counts when a request is made
     * ($existing is null); later stages use what was recorded then.
     *
     * @return array{period: ?PayrollPeriod, month: ?CarbonImmutable, limits: ?array, max: float, max_override: float, needs: string[], blocked: string[], open_day: int}
     */
    public function evaluate(Staff $staff, ?float $amount, ?PayrollPeriod $period = null, ?CarbonInterface $now = null, ?SalaryAdvance $existing = null): array
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $period ??= $this->periodFor($now);
        $openDay = SalaryAdvanceSetting::openDay();
        $blocked = [];
        $needs = [];
        $limits = null;
        $month = null;

        if ((int) $staff->current_status_id !== 1) {
            $blocked[] = 'Only current staff can ask for a salary advance.';
        }

        if (!$period) {
            $blocked[] = 'The payroll for ' . $now->format('F Y') . ' is not open yet, so an advance cannot be taken from it. Ask HR to open the month.';
        } else {
            $month = CarbonImmutable::parse($period->start_date)->startOfMonth();
            if (!SalaryAdvanceSetting::probationEligible() && $this->onProbation((int) $staff->id)) {
                $blocked[] = 'Staff who are still on probation cannot ask for a salary advance.';
            }

            // Their other advances for the month. At a later stage only the earlier ones count, so two requests do not block each other.
            $others = SalaryAdvance::query()->where('staff_id', $staff->id)->whereDate('payroll_month', $month->toDateString())
                ->when($existing, fn ($query) => $query->where('id', '<', $existing->id));
            $pending = (float) (clone $others)->whereIn('status', SalaryAdvance::OPEN)->get()->sum(fn (SalaryAdvance $other) => $other->final_amount);

            $limits = $this->limits->forStaff((int) $staff->id, $period, $pending);
            if ($limits === null) {
                $blocked[] = 'No contract covers ' . $month->format('F Y') . ', so there is no pay to take an advance from.';
            }
            if ((clone $others)->whereIn('status', SalaryAdvance::COUNTING)->exists()) {
                $needs[] = 'second_advance';
            }
            if ($this->payrollProcessed($period)) {
                $needs[] = 'after_payroll';
            }
        }

        if ($existing === null && $now->day < $openDay) {
            $needs[] = 'date';
        }

        if ($limits !== null && $amount !== null) {
            if ($amount <= 0) {
                $blocked[] = 'Enter an amount of more than zero.';
            } elseif ($amount > $limits['override_max'] + 0.004) {
                $blocked[] = $limits['override_max'] > 0
                    ? 'The most that can be given for this month is KES ' . number_format($limits['override_max'], 2) . '. ' . AdvanceLimits::bindingMessage($limits, true)
                    : 'No advance can be given for this month: the deductions are already at the legal limit.';
            } elseif ($amount > $limits['normal_max'] + 0.004) {
                $needs[] = 'company_limit';
            }
        }

        return [
            'period' => $period,
            'month' => $month,
            'limits' => $limits,
            'max' => $limits['normal_max'] ?? 0.0,
            'max_override' => $limits['override_max'] ?? 0.0,
            'needs' => array_values(array_unique($needs)),
            'blocked' => $blocked,
            'open_day' => $openDay,
        ];
    }

    /* ------------------------------------------------------------ who may do what */

    /** Why this person cannot decide at the supervisor step, or null when they can. */
    public function supervisorDenial(User $user, SalaryAdvance $advance): ?string
    {
        if ($advance->status !== SalaryAdvance::WITH_SUPERVISOR) {
            return 'This request is not waiting for a supervisor.';
        }
        $staff = $user->linkedStaff();
        if ($staff && (int) $staff->id === (int) $advance->staff_id) {
            return 'You cannot decide your own request.';
        }
        if (!$staff || !$advance->staff || !$this->router->supervisorStageIds($advance->staff)->contains((int) $staff->id)) {
            return 'This request is waiting for the staff member\'s supervisor, or their reliever while the supervisor is on leave.';
        }

        return null;
    }

    /** Why this person cannot give HR's decision, or null when they can. HR may also decide before the supervisor, with the override. */
    public function hrDenial(User $user, SalaryAdvance $advance, bool $skippingSupervisor = false): ?string
    {
        if (!$user->isAbleTo('approve_salary_advances')) {
            return 'You do not have permission to decide salary advances for HR.';
        }
        if (!in_array($advance->status, [SalaryAdvance::WITH_HR, SalaryAdvance::WITH_SUPERVISOR], true)) {
            return 'This request is not waiting for HR.';
        }
        if ($this->isOwn($user, $advance)) {
            return 'You cannot decide your own request.';
        }
        if ($advance->applied_by && (int) $advance->applied_by === (int) $user->id) {
            return 'The person who entered the request cannot also approve it.';
        }
        if ($advance->supervisor_by && (int) $advance->supervisor_by === (int) $user->id) {
            return 'The supervisor step and the HR step must be done by different people.';
        }
        if ($skippingSupervisor && !$user->isAbleTo('override_salary_advances')) {
            return 'Only a person who may override can approve before the supervisor has.';
        }

        return null;
    }

    /** Why this person cannot pay or reject at the accountant step, or null when they can. */
    public function payDenial(User $user, SalaryAdvance $advance): ?string
    {
        if (!$user->isAbleTo('pay_salary_advances')) {
            return 'You do not have permission to pay salary advances.';
        }
        if ($advance->status !== SalaryAdvance::WITH_ACCOUNTANT) {
            return 'This request is not waiting to be paid.';
        }
        if ($this->isOwn($user, $advance)) {
            return 'You cannot pay your own request.';
        }
        if ($advance->hr_by && (int) $advance->hr_by === (int) $user->id) {
            return 'HR\'s approval and the payment must be done by different people.';
        }

        return null;
    }

    private function isOwn(User $user, SalaryAdvance $advance): bool
    {
        $staff = $user->linkedStaff();

        return $staff && (int) $staff->id === (int) $advance->staff_id;
    }

    /* ----------------------------------------------------------------- the steps */

    /**
     * Ask for an advance. $data: amount, reason, emergency (bool), emergency_reason, declaration (bool).
     * Anything that breaks a company rule needs the emergency box ticked and a reason; HR then decides whether to override it.
     */
    public function apply(Staff $staff, array $data, ?User $by, ?CarbonInterface $now = null): SalaryAdvance
    {
        $now = $now ? CarbonImmutable::instance($now) : CarbonImmutable::now();
        $amount = round((float) ($data['amount'] ?? 0), 2);
        $reason = trim((string) ($data['reason'] ?? ''));
        $emergency = (bool) ($data['emergency'] ?? false);
        $emergencyReason = trim((string) ($data['emergency_reason'] ?? ''));

        $errors = [];
        if (mb_strlen($reason) < self::MIN_TEXT) {
            $errors['reason'] = ['Say what the advance is for (at least ' . self::MIN_TEXT . ' characters).'];
        }
        if (empty($data['declaration'])) {
            $errors['declaration'] = ['Tick the declaration: the amount will be taken from your pay.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($staff, $amount, $reason, $emergency, $emergencyReason, $by, $now) {
            // Lock the staff row so two requests made at the same moment cannot both pass the one-a-month rule
            Staff::whereKey($staff->id)->lockForUpdate()->first();

            $evaluation = $this->evaluate($staff, $amount, null, $now);
            if ($evaluation['blocked']) {
                throw ValidationException::withMessages(['amount' => $evaluation['blocked']]);
            }
            if ($evaluation['needs']) {
                $list = implode('; ', array_map(fn (string $rule) => SalaryAdvance::OVERRIDE_LABELS[$rule], $evaluation['needs']));
                if (!SalaryAdvanceSetting::emergenciesEnabled()) {
                    throw ValidationException::withMessages(['amount' => ['This request breaks a rule (' . $list . ') and emergency advances are switched off.']]);
                }
                if (!$emergency) {
                    throw ValidationException::withMessages(['emergency' => ['This request breaks a rule (' . $list . '). Tick "This is an emergency" and say why to ask for an exception.']]);
                }
                if (mb_strlen($emergencyReason) < self::MIN_TEXT) {
                    throw ValidationException::withMessages(['emergency_reason' => ['Say why this is an emergency (at least ' . self::MIN_TEXT . ' characters).']]);
                }
            }

            $startsWithSupervisor = $this->router->startsWithSupervisor($staff);
            $advance = SalaryAdvance::create([
                'staff_id' => $staff->id,
                'payroll_month' => $evaluation['month']->toDateString(),
                'period_id' => $evaluation['period']->id,
                'amount' => $amount,
                'reason' => $reason,
                'is_emergency' => $emergency,
                'emergency_reason' => $emergency ? $emergencyReason : null,
                'needs_overrides' => $evaluation['needs'],
                'status' => $startsWithSupervisor ? SalaryAdvance::WITH_SUPERVISOR : SalaryAdvance::WITH_HR,
                'applied_by' => $by?->id,
                'declaration_at' => $now,
                'limit_snapshot' => $this->snapshot($evaluation),
            ]);
            $this->log($advance, 'requested', $emergency ? $emergencyReason : null, $by?->id,
                'KES ' . number_format($amount, 2) . ' from the ' . $evaluation['month']->format('F Y') . ' pay' . ($emergency ? ' (emergency)' : ''));
            $this->notifications->notify('requested', $advance, ['supervisor_staff_ids' => $startsWithSupervisor ? $this->router->supervisorStageIds($staff, $now)->all() : []]);

            return $advance;
        });
    }

    /** The supervisor (or the reliever) approves: the request goes to HR. */
    public function supervisorApprove(SalaryAdvance $advance, User $user, ?string $note = null): SalaryAdvance
    {
        $this->deny($this->supervisorDenial($user, $advance));

        return DB::transaction(function () use ($advance, $user, $note) {
            $advance = $this->fresh($advance, SalaryAdvance::WITH_SUPERVISOR);
            $reliever = $this->router->isReliever($advance->staff, (int) $user->linkedStaff()->id);
            $advance->update(['status' => SalaryAdvance::WITH_HR, 'supervisor_by' => $user->id, 'supervisor_at' => now(), 'supervisor_note' => $this->clean($note)]);
            $this->log($advance, $reliever ? 'reliever_approved' : 'supervisor_approved', $this->clean($note), $user->id, $reliever ? 'Decided as the reliever while the supervisor is on leave' : null);
            $this->notifications->notify('with_hr', $advance);

            return $advance;
        });
    }

    /** The supervisor (or the reliever) rejects it. */
    public function supervisorReject(SalaryAdvance $advance, User $user, string $reason): SalaryAdvance
    {
        $this->deny($this->supervisorDenial($user, $advance));

        return $this->reject($advance, $user, $reason, 'supervisor', SalaryAdvance::WITH_SUPERVISOR);
    }

    /**
     * HR approves, possibly for less than was asked. Every rule the request breaks needs an override with a written reason from a person who
     * may override: $overrideReasons maps the rule (date, company_limit, second_advance, after_payroll, and supervisor when HR approves
     * before the supervisor has) to that reason.
     */
    public function hrApprove(SalaryAdvance $advance, User $user, ?float $approvedAmount = null, ?string $note = null, array $overrideReasons = []): SalaryAdvance
    {
        $skipping = $advance->status === SalaryAdvance::WITH_SUPERVISOR;
        $this->deny($this->hrDenial($user, $advance, $skipping));

        return DB::transaction(function () use ($advance, $user, $approvedAmount, $note, $overrideReasons) {
            $advance = $this->fresh($advance, [SalaryAdvance::WITH_HR, SalaryAdvance::WITH_SUPERVISOR]);
            // Judged again now: the supervisor may have decided in the moment since HR opened the page
            $skipping = $advance->status === SalaryAdvance::WITH_SUPERVISOR;
            $final = round($approvedAmount ?? (float) $advance->amount, 2);
            if ($final <= 0 || $final > (float) $advance->amount + 0.004) {
                throw ValidationException::withMessages(['approved_amount' => ['HR can approve the amount asked for or less, and more than zero.']]);
            }
            $lowered = $final < (float) $advance->amount - 0.004;
            if ($lowered && mb_strlen((string) $this->clean($note)) < self::MIN_TEXT) {
                throw ValidationException::withMessages(['note' => ['Say why the amount is lowered (at least ' . self::MIN_TEXT . ' characters).']]);
            }

            $needs = $this->currentNeeds($advance, $final);
            if ($skipping) {
                $needs[] = 'supervisor';
            }
            $this->grantNeeded($advance, $user, $needs, $overrideReasons);

            $advance->update([
                'status' => SalaryAdvance::WITH_ACCOUNTANT, 'hr_by' => $user->id, 'hr_at' => now(), 'hr_note' => $this->clean($note),
                'approved_amount' => $lowered ? $final : null,
            ]);
            if ($lowered) {
                $this->log($advance, 'amount_lowered', $this->clean($note), $user->id, 'From KES ' . number_format((float) $advance->amount, 2) . ' to KES ' . number_format($final, 2));
            }
            $this->log($advance, $skipping ? 'hr_approved_directly' : 'hr_approved', $lowered ? null : $this->clean($note), $user->id);
            $this->notifications->notify('with_accountant', $advance);

            return $advance;
        });
    }

    /** HR rejects it, before or after the supervisor has decided. */
    public function hrReject(SalaryAdvance $advance, User $user, string $reason): SalaryAdvance
    {
        $this->deny($this->hrDenial($user, $advance));

        return $this->reject($advance, $user, $reason, 'hr', [SalaryAdvance::WITH_HR, SalaryAdvance::WITH_SUPERVISOR]);
    }

    /** The accountant declines to pay it. */
    public function payReject(SalaryAdvance $advance, User $user, string $reason): SalaryAdvance
    {
        $this->deny($this->payDenial($user, $advance));

        return $this->reject($advance, $user, $reason, 'accountant', SalaryAdvance::WITH_ACCOUNTANT);
    }

    /**
     * An override HR gives on its own, without approving: for example after payroll was run while the request waited to be paid.
     * Needs the override permission and a written reason.
     */
    public function grantOverride(SalaryAdvance $advance, User $user, string $rule, string $reason): SalaryAdvance
    {
        if (!$user->isAbleTo('override_salary_advances')) {
            $this->deny('You do not have permission to override a salary advance rule.');
        }
        if (!isset(SalaryAdvance::OVERRIDE_LABELS[$rule]) || $rule === 'supervisor') {
            $this->deny('That rule cannot be overridden here.');
        }
        if (!$advance->isOpen()) {
            $this->deny('This request is closed.');
        }
        if ($this->isOwn($user, $advance)) {
            $this->deny('You cannot override a rule on your own request.');
        }

        return DB::transaction(function () use ($advance, $user, $rule, $reason) {
            $advance = SalaryAdvance::lockForUpdate()->findOrFail($advance->id);
            $this->grantNeeded($advance, $user, [$rule], [$rule => $reason]);

            return $advance;
        });
    }

    /** The accountant paid it: payroll will take it back, in the payroll month, or the month after if payroll had already been run. */
    public function pay(SalaryAdvance $advance, User $user, string $paymentDate, string $reference): SalaryAdvance
    {
        $this->deny($this->payDenial($user, $advance));
        $reference = trim($reference);
        $errors = [];
        if (mb_strlen($reference) < 3) {
            $errors['payment_reference'] = ['Enter the payment reference (for example the M-Pesa or bank reference).'];
        }
        try {
            $date = CarbonImmutable::parse($paymentDate)->startOfDay();
            if ($date->isFuture()) {
                $errors['payment_date'] = ['The payment date cannot be in the future.'];
            }
        } catch (\Throwable) {
            $date = null;
            $errors['payment_date'] = ['Enter the date it was paid.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($advance, $user, $date, $reference) {
            $advance = $this->fresh($advance, SalaryAdvance::WITH_ACCOUNTANT)->load('staff');
            $period = $advance->period_id ? PayrollPeriod::find($advance->period_id) : null;
            $evaluation = $this->evaluate($advance->staff, $advance->final_amount, $period, null, $advance);
            if ($evaluation['blocked']) {
                throw ValidationException::withMessages(['advance' => $evaluation['blocked']]);
            }
            $unmet = array_values(array_diff($this->currentNeeds($advance, $advance->final_amount, $evaluation), $advance->overrides->pluck('rule')->all()));
            if ($unmet) {
                $what = implode('; ', array_map(fn (string $rule) => SalaryAdvance::OVERRIDE_LABELS[$rule], $unmet));
                throw ValidationException::withMessages(['advance' => ['It cannot be paid yet: ' . $what . '. HR has to override it first.']]);
            }

            $recover = $evaluation['period'] && $this->payrollProcessed($evaluation['period'])
                ? $advance->payroll_month->copy()->addMonthNoOverflow()->startOfMonth()
                : $advance->payroll_month->copy()->startOfMonth();
            $advance->payment_date = $date;
            $deduction = $this->deductions->createForAdvance($advance, $recover->toDateString(), $user->id);
            $advance->update([
                'status' => SalaryAdvance::PAID, 'paid_by' => $user->id, 'paid_at' => now(), 'payment_date' => $date, 'payment_reference' => $reference,
                'recover_month' => $recover->toDateString(), 'scheduled_deduction_id' => $deduction->id,
            ]);
            $this->log($advance, 'paid', null, $user->id, 'KES ' . number_format($advance->final_amount, 2) . ', reference ' . $reference . '; taken in the ' . $recover->format('F Y') . ' payroll');
            $this->notifications->notify('paid', $advance);

            return $advance;
        });
    }

    /** The staff member (or HR for them) withdraws a request before HR has approved it. */
    public function cancel(SalaryAdvance $advance, User $user): SalaryAdvance
    {
        $own = $this->isOwn($user, $advance) || ((int) $advance->applied_by === (int) $user->id);
        if (!$own && !$user->isAbleTo('approve_salary_advances')) {
            $this->deny('You cannot cancel this request.');
        }
        if (!in_array($advance->status, [SalaryAdvance::WITH_SUPERVISOR, SalaryAdvance::WITH_HR], true)) {
            $this->deny('It can only be cancelled before HR has approved it.');
        }

        return DB::transaction(function () use ($advance, $user) {
            $advance = $this->fresh($advance, [SalaryAdvance::WITH_SUPERVISOR, SalaryAdvance::WITH_HR]);
            $advance->update(['status' => SalaryAdvance::CANCELLED, 'cancelled_at' => now()]);
            $this->log($advance, 'cancelled', null, $user->id);
            $this->notifications->notify('cancelled', $advance);

            return $advance;
        });
    }

    /**
     * Cancel a request still waiting (at any step before it is paid) because the staff member has left. Used when their exit is completed;
     * the person is not told, their login is already off.
     */
    public function cancelBecauseLeft(SalaryAdvance $advance, ?int $userId, string $reason): SalaryAdvance
    {
        return DB::transaction(function () use ($advance, $userId, $reason) {
            $advance = $this->fresh($advance, SalaryAdvance::OPEN);
            $advance->update(['status' => SalaryAdvance::CANCELLED, 'cancelled_at' => now()]);
            $this->log($advance, 'cancelled', $reason, $userId);

            return $advance;
        });
    }

    /* ------------------------------------------------------------------- reading */

    /** A staff member's own requests, newest first. */
    public function forStaff(int $staffId): Collection
    {
        return SalaryAdvance::with(['overrides', 'events.user'])->where('staff_id', $staffId)->orderByDesc('id')->get();
    }

    /**
     * The requests waiting for this person to decide: those at the supervisor step they can decide, those with HR if they may decide for HR,
     * and those waiting to be paid if they may pay. A person who requested one themselves does not get it.
     */
    public function waitingFor(User $user): Collection
    {
        $own = $user->linkedStaff()?->id;
        $open = SalaryAdvance::with(['staff', 'overrides'])->whereIn('status', SalaryAdvance::OPEN)->orderBy('id')->get();

        return $open->filter(function (SalaryAdvance $advance) use ($user, $own) {
            if ($own && (int) $own === (int) $advance->staff_id) {
                return false;
            }

            return match ($advance->status) {
                SalaryAdvance::WITH_SUPERVISOR => $this->supervisorDenial($user, $advance) === null,
                SalaryAdvance::WITH_HR => $this->hrDenial($user, $advance) === null,
                SalaryAdvance::WITH_ACCOUNTANT => $this->payDenial($user, $advance) === null,
                default => false,
            };
        })->values();
    }

    /* ----------------------------------------------------------------- internals */

    /**
     * The rules this request breaks as things stand: the ones recorded when it was made (the date) and those that hold now.
     *
     * @param  array|null  $evaluation  an evaluation already made for this request, to save making another
     */
    public function currentNeeds(SalaryAdvance $advance, float $amount, ?array $evaluation = null): array
    {
        $period = $advance->period_id ? PayrollPeriod::find($advance->period_id) : null;
        $evaluation ??= $this->evaluate($advance->staff, $amount, $period, null, $advance);
        if ($evaluation['blocked']) {
            throw ValidationException::withMessages(['advance' => $evaluation['blocked']]);
        }
        $recorded = array_intersect((array) $advance->needs_overrides, ['date']);

        return array_values(array_unique(array_merge($recorded, $evaluation['needs'])));
    }

    /** Record an override for each rule in $rules not yet granted, each with its reason; a missing reason or permission stops it. */
    private function grantNeeded(SalaryAdvance $advance, User $user, array $rules, array $reasons): void
    {
        $granted = SalaryAdvanceOverride::where('advance_id', $advance->id)->pluck('rule')->all();
        $missing = array_values(array_diff(array_unique($rules), $granted));
        if (!$missing) {
            return;
        }
        if (!$user->isAbleTo('override_salary_advances')) {
            $what = implode('; ', array_map(fn (string $rule) => SalaryAdvance::OVERRIDE_LABELS[$rule], $missing));
            throw ValidationException::withMessages(['advance' => ['This request needs an emergency override (' . $what . '), which only a person allowed to override can give.']]);
        }
        $errors = [];
        foreach ($missing as $rule) {
            if (mb_strlen(trim((string) ($reasons[$rule] ?? ''))) < self::MIN_TEXT) {
                $errors["overrides.$rule"] = ['Write the reason for this override: ' . SalaryAdvance::OVERRIDE_LABELS[$rule] . ' (at least ' . self::MIN_TEXT . ' characters).'];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($missing as $rule) {
            $reason = trim((string) $reasons[$rule]);
            SalaryAdvanceOverride::create(['advance_id' => $advance->id, 'rule' => $rule, 'reason' => $reason, 'granted_by' => $user->id, 'created_at' => now()]);
            $this->log($advance, 'override_granted', $reason, $user->id, SalaryAdvance::OVERRIDE_LABELS[$rule]);
        }
        $advance->needs_overrides = array_values(array_unique(array_merge((array) $advance->needs_overrides, $missing)));
        $advance->save();
        $advance->unsetRelation('overrides');
    }

    private function reject(SalaryAdvance $advance, User $user, string $reason, string $stage, array|string $fromStatus): SalaryAdvance
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reason' => ['Write the reason (at least ' . self::MIN_TEXT . ' characters).']]);
        }

        return DB::transaction(function () use ($advance, $user, $reason, $stage, $fromStatus) {
            $advance = $this->fresh($advance, $fromStatus);
            $advance->update(['status' => SalaryAdvance::REJECTED, 'rejected_by' => $user->id, 'rejected_at' => now(), 'rejected_stage' => $stage, 'rejected_reason' => $reason]);
            $this->log($advance, 'rejected', $reason, $user->id, 'Rejected at the ' . $stage . ' step');
            $this->notifications->notify('rejected', $advance);

            return $advance;
        });
    }

    /** The request, locked and re-read, and still at the status the step needs (another person may have acted in the meantime). */
    private function fresh(SalaryAdvance $advance, array|string $statuses): SalaryAdvance
    {
        $locked = SalaryAdvance::with('staff')->lockForUpdate()->findOrFail($advance->id);
        if (!in_array($locked->status, (array) $statuses, true)) {
            throw ValidationException::withMessages(['advance' => ['Someone else has already dealt with this request. It is now: ' . $locked->status_label . '.']]);
        }

        return $locked;
    }

    private function deny(?string $message): void
    {
        if ($message !== null) {
            throw ValidationException::withMessages(['advance' => [$message]]);
        }
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    private function snapshot(array $evaluation): array
    {
        $limits = $evaluation['limits'] ?? [];

        return [
            'gross' => $limits['gross'] ?? null, 'basic' => $limits['basic'] ?? null, 'deductions' => $limits['deductions'] ?? null,
            'normal_max' => $limits['normal_max'] ?? null, 'override_max' => $limits['override_max'] ?? null, 'binding' => $limits['binding'] ?? null,
            'open_day' => $evaluation['open_day'], 'needs' => $evaluation['needs'],
        ];
    }

    private function log(SalaryAdvance $advance, string $event, ?string $reason, ?int $userId, ?string $details = null): void
    {
        SalaryAdvanceEvent::create(['advance_id' => $advance->id, 'event' => $event, 'reason' => $reason, 'details' => $details, 'user_id' => $userId, 'created_at' => now()]);
    }
}
