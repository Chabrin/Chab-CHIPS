<?php

namespace App\Services\Exits;

use App\Models\Contract;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\ExitDues;
use App\Models\ExitDuesLine;
use App\Models\Notification;
use App\Models\ScheduledDeduction;
use App\Models\User;
use App\Services\Gratuity\Gratuity;
use App\Services\SalaryAdvances\AdvanceNotifications;
use App\Services\ScheduledDeductions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The final dues of a staff exit (part 2 of the exit process).
 *
 * What is owed to the person and what they owe, line by line. Salary for the days worked in the last month is not here: payroll pays it. The system
 * works each line out from what it already knows (leave, notice, years served, loans, payslips paid after leaving); HR can change any figure, and a
 * changed figure needs a reason, with the system's own figure kept beside it. HR sends the dues to the accountant, who approves them or sends
 * them back with a reason; the person who prepared them cannot approve them. The exit cannot be completed until they are approved. The accountant
 * then records the payment (date and reference). Figures are before tax.
 *
 * Daily rate = the monthly basic of the contract the exit is about ÷ 30 (config exits.dues_days_divisor). Redundancy severance is 15 days' pay for
 * each full year served. Short notice is paid by the company when it ended employment (termination, redundancy, probation not confirmed) and owed
 * by the person when they resigned; HR can set either to nothing, with a reason, to waive it. Gratuity is filled in from the gratuity terms on the
 * contract (what is earned to the last working day, less what was already asked for or paid through a bonus request); when no contract has gratuity
 * terms the line is left for HR to fill in by hand, with a description.
 */
class FinalDues
{
    private const MIN_TEXT = 5;

    private const MAX_AMOUNT = 100000000;

    /** key => [direction, label, whether the system works the figure out], in the order the lines are shown */
    public const LINES = [
        'leave_pay' => [ExitDuesLine::EARNING, 'Leave not taken', true],
        'notice_pay' => [ExitDuesLine::EARNING, 'Pay in lieu of notice', true],
        'severance' => [ExitDuesLine::EARNING, 'Severance pay', true],
        'gratuity' => [ExitDuesLine::EARNING, 'Gratuity/service pay', false],
        'other_earnings' => [ExitDuesLine::EARNING, 'Other amounts owed to them', false],
        'leave_advance' => [ExitDuesLine::DEDUCTION, 'Leave taken in advance', true],
        'notice_owed' => [ExitDuesLine::DEDUCTION, 'Notice not served', true],
        'loans' => [ExitDuesLine::DEDUCTION, 'Loans and salary advances still owed', true],
        'paid_after' => [ExitDuesLine::DEDUCTION, 'Pay for months after they left', true],
        'assets' => [ExitDuesLine::DEDUCTION, 'Company assets not returned', false],
        'other_deductions' => [ExitDuesLine::DEDUCTION, 'Other amounts they owe', false],
    ];

    /** The ways of leaving where the company ends employment, so short notice is paid to the person. */
    private const COMPANY_ENDS = [ExitTypes::TERMINATION, ExitTypes::REDUNDANCY, ExitTypes::PROBATION];

    public function __construct(private StaffExits $exits, private ExitClearance $clearance, private AdvanceNotifications $bells, private Gratuity $gratuity)
    {
    }

    public function tablesReady(): bool
    {
        return Schema::hasTable('hr_exit_dues') && Schema::hasTable('hr_exit_dues_lines');
    }

    /* ----------------------------------------------------------------- reading */

    /** The exit's final dues, the latest one that was not cancelled. */
    public function forExit(EmployeeTermination $exit): ?ExitDues
    {
        if (!$this->tablesReady()) {
            return null;
        }

        return ExitDues::with('lines')->where('termination_id', $exit->id)->where('status', '!=', ExitDues::CANCELLED)->orderByDesc('id')->first();
    }

    /** Whether the accountant has agreed the figures (approved or paid). Past exits have no final dues step. */
    public function isCleared(EmployeeTermination $exit): bool
    {
        return $exit->past_record || ($this->forExit($exit)?->isCleared() ?? false);
    }

    /** What stands in the way of completing the exit, for the checklist. @return array{ok: bool, detail: string} */
    public function checkFor(EmployeeTermination $exit): array
    {
        if ($exit->past_record) {
            return ['ok' => true, 'detail' => 'A past exit has no final dues step.'];
        }
        $dues = $this->forExit($exit);
        if ($dues === null) {
            return ['ok' => false, 'detail' => 'Prepare the final dues, then the accountant approves them.'];
        }

        return match ($dues->status) {
            ExitDues::DRAFT => ['ok' => false, 'detail' => ($dues->returned_reason ? 'Sent back by the accountant: ' . $dues->returned_reason . ' ' : '') . 'The final dues are with HR: finish them and send them to the accountant.'],
            ExitDues::WITH_ACCOUNTANT => ['ok' => false, 'detail' => 'Waiting for the accountant to approve the final dues.'],
            default => ['ok' => true, 'detail' => 'Approved' . ($dues->approver ? ' by ' . $dues->approver->name : '') . ($dues->approved_at ? ' on ' . $dues->approved_at->format('d M Y') : '') . ($dues->status === ExitDues::PAID ? ', and paid.' : '.')],
        };
    }

    /** The exit's last working day, way of leaving or notice changed after these figures were worked out. */
    public function isStale(ExitDues $dues, EmployeeTermination $exit): bool
    {
        return ($dues->for_last_day?->toDateString()) !== ($exit->last_working_day?->toDateString())
            || (int) $dues->for_way !== (int) $exit->termination_reason_id
            || ($dues->for_notice?->toDateString()) !== ($exit->notice_date?->toDateString());
    }

    /**
     * The final dues for the list, newest first.
     *
     * @param  string  $show  open (not paid, not cancelled), draft, with_accountant, approved, paid or all
     */
    public function rows(string $show = 'open'): Collection
    {
        if (!$this->tablesReady()) {
            return collect();
        }
        $query = ExitDues::with(['staff', 'termination'])->where('status', '!=', ExitDues::CANCELLED)->orderByDesc('id');
        if (in_array($show, [ExitDues::DRAFT, ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED, ExitDues::PAID], true)) {
            $query->where('status', $show);
        } elseif ($show === 'open') {
            $query->whereIn('status', [ExitDues::DRAFT, ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED]);
        }

        return $query->get();
    }

    /** @return array<string, int> how many there are with each status */
    public function counts(): array
    {
        $counts = $this->tablesReady() ? ExitDues::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status') : collect();

        return array_map(fn ($status) => (int) ($counts[$status] ?? 0), [
            ExitDues::DRAFT => ExitDues::DRAFT, ExitDues::WITH_ACCOUNTANT => ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED => ExitDues::APPROVED, ExitDues::PAID => ExitDues::PAID,
        ]);
    }

    /* ------------------------------------------------------------ the figures */

    /**
     * What the system works out for each line of this exit's final dues.
     *
     * @return array{lines: array<string, array{amount: float, basis: ?string, system?: bool}>, basic: ?float, divisor: int, daily: ?float, notes: string[]}
     */
    public function propose(EmployeeTermination $exit): array
    {
        $last = $exit->last_working_day ? CarbonImmutable::parse($exit->last_working_day->toDateString()) : null;
        $staff = $exit->staff;
        $contract = $exit->contract ?: Contract::where('staff_id', $exit->staff_id)->orderByDesc('date_start')->first();
        $basic = $contract && $contract->basic_salary !== null && (float) $contract->basic_salary > 0 ? (float) $contract->basic_salary : null;
        $divisor = max(1, (int) config('exits.dues_days_divisor', 30));
        $perDay = $basic !== null ? $basic / $divisor : null;
        $kes = fn (float $amount) => 'KES ' . (fmod($amount, 1.0) == 0.0 ? number_format($amount) : number_format($amount, 2));
        $days = fn (float $n) => rtrim(rtrim(number_format($n, 2), '0'), '.');
        $rate = $perDay !== null ? $kes(round($perDay, 2)) . ' a day (basic ' . $kes($basic) . ' ÷ ' . $divisor . ')' : null;
        $noPay = 'There is no contract salary on record to work out a daily rate from, so enter the amount by hand.';

        $lines = array_map(fn () => ['amount' => 0.0, 'basis' => null], self::LINES);
        $notes = [];

        // Leave: days left on the last working day, or taken beyond what was earned
        $leave = $last && $staff ? $this->clearance->annualLeave($staff, $last) : null;
        if ($leave === null) {
            $lines['leave_pay']['basis'] = 'Leave is not set up, or there is no last working day yet.';
        } elseif ($perDay === null) {
            $lines['leave_pay']['basis'] = $noPay;
        } elseif ($leave['left'] > 0) {
            $lines['leave_pay'] = ['amount' => round($leave['left'] * $perDay, 2), 'basis' => $days($leave['left']) . ' days left (' . $days($leave['earned']) . ' earned, ' . $days($leave['taken']) . ' taken in ' . $leave['year'] . ') × ' . $rate];
        } elseif ($leave['left'] < 0) {
            $lines['leave_advance'] = ['amount' => round(abs($leave['left']) * $perDay, 2), 'basis' => $days(abs($leave['left'])) . ' days taken more than earned in ' . $leave['year'] . ' × ' . $rate];
            $lines['leave_pay']['basis'] = 'No leave days left.';
        } else {
            $lines['leave_pay']['basis'] = 'No leave days left.';
        }

        // Notice: paid by the company when it ended employment, owed by the person when they resigned
        $way = (int) $exit->termination_reason_id;
        $short = $this->exits->noticeShortfall($exit);
        if ($short === null) {
            $lines['notice_pay']['basis'] = ExitTypes::expectsNotice($way) ? 'Enough notice was given, or no notice date is recorded.' : 'Notice does not apply to ' . strtolower(ExitTypes::label($way)) . '.';
        } elseif ($perDay === null) {
            $lines['notice_pay']['basis'] = $noPay;
        } else {
            $text = $short['days'] . ($short['days'] === 1 ? ' day' : ' days') . ' short of ' . $short['words'] . ' (until ' . $short['required_until']->format('d M Y') . ') × ' . $rate;
            $amount = round($short['days'] * $perDay, 2);
            if (in_array($way, self::COMPANY_ENDS, true)) {
                $lines['notice_pay'] = ['amount' => $amount, 'basis' => $text . '. The company ended employment, so it pays this.'];
            } elseif ($way === ExitTypes::RESIGNATION) {
                $lines['notice_owed'] = ['amount' => $amount, 'basis' => $text . '. They resigned with short notice. Set it to nothing, with a reason, to waive it.'];
                $lines['notice_pay']['basis'] = 'The company did not end employment.';
            } else {
                $lines['notice_pay']['basis'] = 'Short notice is not charged for ' . strtolower(ExitTypes::label($way)) . '. Enter an amount if one applies.';
            }
        }

        // Severance: by law only for redundancy, 15 days' pay for each full year served
        if ($way === ExitTypes::REDUNDANCY) {
            $years = (int) $exit->years_served;
            $lines['severance'] = $perDay === null ? ['amount' => 0.0, 'basis' => $noPay]
                : ['amount' => round(15 * $years * $perDay, 2), 'basis' => "15 days' pay × {$years} full " . ($years === 1 ? 'year' : 'years') . ' served × ' . $rate];
        } else {
            $lines['severance']['basis'] = 'Severance is due by law only on redundancy. Enter an amount if the contract or the company agrees to one.';
        }

        // Loans and salary advances still owed
        $owed = $this->clearance->openDeductions((int) $exit->staff_id);
        if ($owed) {
            $lines['loans'] = ['amount' => round(array_sum(array_column($owed, 'balance')), 2),
                'basis' => implode('; ', array_map(fn ($d) => $d['what'] . ' ' . $kes($d['balance']), $owed)) . '. Payroll stops taking these once they leave.'];
        } else {
            $lines['loans']['basis'] = 'No loan or advance is still being recovered.';
        }

        // Pay for months after the month of the last working day
        $after = $last ? $this->paidAfter((int) $exit->staff_id, $last) : [];
        if ($after) {
            $lines['paid_after'] = ['amount' => round(array_sum($after), 2), 'basis' => 'Net pay paid for ' . implode(', ', array_map(fn ($month, $amount) => $month . ' ' . $kes($amount), array_keys($after), $after)) . ', after they left.'];
        } else {
            $lines['paid_after']['basis'] = 'Nothing was paid for the months after they left.';
        }

        $lines['leave_advance']['basis'] ??= 'No more leave was taken than was earned.';
        $lines['notice_owed']['basis'] ??= 'Nothing is owed for short notice.';
        // Gratuity: from the contract's own terms. Without any, HR can still fill it in by hand.
        $gratuity = $this->gratuity->forStaff((int) $exit->staff_id, $last ?? CarbonImmutable::today());
        if ($gratuity->isEmpty()) {
            $lines['gratuity']['basis'] = 'The system has no figure: no contract has gratuity/service pay terms. Enter one if gratuity/service pay is owed, with a description.';
        } else {
            $lines['gratuity'] = ['amount' => round((float) $gratuity->sum('owed'), 2), 'system' => true, 'basis' => $gratuity->pluck('text')->implode(' ') . ' It is paid with these dues; change the figure, with a reason, if it should be different.'];
        }
        $lines['other_earnings']['basis'] = 'The system has no figure. Enter an amount with a description, for example arrears or a bonus.';
        $lines['assets']['basis'] = 'The system has no figure. Enter the value of anything not returned, with a description.';
        $lines['other_deductions']['basis'] = 'The system has no figure. Enter an amount with a description.';

        if ($basic === null) {
            $notes[] = 'There is no contract salary on record, so the daily rate cannot be worked out.';
        }

        return ['lines' => $lines, 'basic' => $basic, 'divisor' => $divisor, 'daily' => $perDay !== null ? round($perDay, 2) : null, 'notes' => $notes];
    }

    /** @return array<string, float> "November 2026" => net pay paid after the month of the last working day */
    private function paidAfter(int $staffId, CarbonImmutable $last): array
    {
        if (!Schema::hasTable('sys_hr_payroll_summary')) {
            return [];
        }
        $column = Schema::hasColumn('sys_hr_payroll_summary', 'net_pay') ? 'net_pay' : 'total_earnings';
        $rows = DB::table('sys_hr_payroll_summary')->where('staff_id', $staffId)->whereDate('period', '>', $last->endOfMonth()->toDateString())->orderBy('period')->get(['period', $column]);
        $byMonth = [];
        foreach ($rows as $row) {
            $key = CarbonImmutable::parse($row->period)->format('F Y');
            $byMonth[$key] = ($byMonth[$key] ?? 0.0) + (float) $row->{$column};
        }

        return array_filter($byMonth, fn ($amount) => $amount > 0);
    }

    /* --------------------------------------------------------------- changing */

    /** Open the final dues of an exit: the lines are filled in from what the system knows, for HR to check. */
    public function prepare(EmployeeTermination $exit, ?int $userId): ExitDues
    {
        $this->assertWorkable($exit);
        if ($this->forExit($exit) !== null) {
            throw ValidationException::withMessages(['dues' => ['The final dues of this exit are already prepared.']]);
        }

        return DB::transaction(function () use ($exit, $userId) {
            $exit->loadMissing('staff');
            $proposal = $this->propose($exit);
            $dues = ExitDues::create([
                'termination_id' => $exit->id, 'staff_id' => $exit->staff_id, 'status' => ExitDues::DRAFT, 'basic_salary' => $proposal['basic'], 'days_divisor' => $proposal['divisor'],
                'daily_rate' => $proposal['daily'], 'for_last_day' => $exit->last_working_day?->toDateString(), 'for_way' => (int) $exit->termination_reason_id,
                'for_notice' => $exit->notice_date?->toDateString(), 'payee_note' => $this->defaultPayee($exit), 'prepared_by' => $userId, 'prepared_at' => now(),
            ]);
            $sort = 0;
            foreach (self::LINES as $key => [$direction, $label, $system]) {
                $row = $proposal['lines'][$key];
                $system = $row['system'] ?? $system;
                ExitDuesLine::create(['dues_id' => $dues->id, 'line_key' => $key, 'direction' => $direction, 'label' => $label, 'system_amount' => $system ? $row['amount'] : null,
                    'amount' => $row['amount'], 'basis' => $row['basis'], 'sort' => $sort++]);
            }
            $this->totals($dues);
            $this->record($exit, EmployeeTerminationEvent::DUES_PREPARED, 'Final dues opened: ' . $this->describe($dues->fresh('lines')) . '.', ['dues_id' => $dues->id], $userId);

            return $dues->fresh('lines');
        });
    }

    /**
     * Work the system's figures out again (after the last working day, way of leaving or notice changed, or leave and loans moved on). Every line the
     * system works out goes back to its new figure, so changes HR made to those lines are lost; the lines only HR can fill in are left alone (gratuity is one
     * of them until a contract has gratuity terms).
     */
    public function recalculate(ExitDues $dues, ?int $userId): ExitDues
    {
        $this->assertDraft($dues);
        $exit = $this->exitOf($dues);
        $this->assertWorkable($exit);

        return DB::transaction(function () use ($dues, $exit, $userId) {
            $proposal = $this->propose($exit);
            foreach ($dues->lines as $line) {
                $row = $proposal['lines'][$line->line_key] ?? ['amount' => 0.0, 'basis' => null];
                // Whether the system has a figure can change for gratuity, when a contract gets (or loses) gratuity terms
                $system = $row['system'] ?? (self::LINES[$line->line_key][2] ?? false);
                if ($line->isManual() && !$system) {
                    continue;
                }
                $line->update(['system_amount' => $system ? $row['amount'] : null, 'amount' => $row['amount'], 'basis' => $row['basis'], 'reason' => null]);
            }
            $dues->update(['basic_salary' => $proposal['basic'], 'days_divisor' => $proposal['divisor'], 'daily_rate' => $proposal['daily'], 'for_last_day' => $exit->last_working_day?->toDateString(),
                'for_way' => (int) $exit->termination_reason_id, 'for_notice' => $exit->notice_date?->toDateString()]);
            $this->totals($dues);
            $this->record($exit, EmployeeTerminationEvent::DUES_CHANGED, 'Final dues worked out again from the system: ' . $this->describe($dues->fresh('lines')) . '.', ['dues_id' => $dues->id], $userId);

            return $dues->fresh('lines');
        });
    }

    /**
     * HR's changes: the amount of each line, why a system figure was changed, what a line HR filled in is, and who receives the money.
     *
     * @param  array{lines?: array<int|string, array{amount?: mixed, reason?: mixed, note?: mixed}>, payee_note?: mixed}  $input
     */
    public function saveLines(ExitDues $dues, array $input, ?int $userId): ExitDues
    {
        $this->assertDraft($dues);
        $errors = [];
        $updates = [];
        foreach ($dues->lines as $line) {
            $row = $input['lines'][$line->id] ?? [];
            $raw = str_replace(',', '', trim((string) ($row['amount'] ?? $line->amount)));
            if ($raw === '' || !is_numeric($raw) || (float) $raw < 0 || (float) $raw > self::MAX_AMOUNT) {
                $errors["lines.{$line->id}.amount"] = 'Enter an amount, zero or more.';

                continue;
            }
            $amount = round((float) $raw, 2);
            $reason = $this->text($row['reason'] ?? null);
            $note = $this->text($row['note'] ?? null);
            if ($line->isManual()) {
                if ($amount > 0 && mb_strlen((string) $note) < 3) {
                    $errors["lines.{$line->id}.note"] = 'Describe what this is.';

                    continue;
                }
                $updates[$line->id] = ['amount' => $amount, 'note' => $note, 'reason' => null];
            } else {
                $changed = $amount !== round((float) $line->system_amount, 2);
                if ($changed && mb_strlen((string) $reason) < self::MIN_TEXT) {
                    $errors["lines.{$line->id}.reason"] = 'Say why you changed the figure the system worked out.';

                    continue;
                }
                $updates[$line->id] = ['amount' => $amount, 'reason' => $changed ? $reason : null, 'note' => $note];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($message) => [$message], $errors));
        }

        return DB::transaction(function () use ($dues, $input, $updates, $userId) {
            $before = $dues->lines->keyBy('id');
            $changed = [];
            foreach ($updates as $id => $values) {
                if (round((float) $before[$id]->amount, 2) !== $values['amount']) {
                    $changed[] = $before[$id]->label . ' ' . $this->money((float) $before[$id]->amount) . ' to ' . $this->money($values['amount']);
                }
                $before[$id]->update($values);
            }
            $dues->update(['payee_note' => $this->text($input['payee_note'] ?? $dues->payee_note)]);
            $this->totals($dues);
            $this->record($this->exitOf($dues), EmployeeTerminationEvent::DUES_CHANGED,
                'Final dues changed by HR' . ($changed ? ': ' . implode('; ', $changed) : ' (no amounts changed)') . '.', ['dues_id' => $dues->id], $userId);

            return $dues->fresh('lines');
        });
    }

    /** HR sends the final dues to the accountant. */
    public function submit(ExitDues $dues, ?int $userId): ExitDues
    {
        $this->assertDraft($dues);
        $exit = $this->exitOf($dues);
        $this->assertWorkable($exit);
        if ($this->isStale($dues, $exit)) {
            throw ValidationException::withMessages(['dues' => ['The last working day, the way of leaving or the notice date changed after these figures were worked out. Work them out again first.']]);
        }

        $dues = DB::transaction(function () use ($dues, $exit, $userId) {
            $dues->update(['status' => ExitDues::WITH_ACCOUNTANT, 'submitted_by' => $userId, 'submitted_at' => now(), 'returned_by' => null, 'returned_at' => null, 'returned_reason' => null]);
            $this->totals($dues);
            $this->record($exit, EmployeeTerminationEvent::DUES_SUBMITTED, 'Final dues sent to the accountant: ' . $this->describe($dues->fresh('lines')) . '.', ['dues_id' => $dues->id], $userId);

            return $dues->fresh('lines');
        });
        $this->tell($this->bells->usersWith('approve_final_dues'), $dues, 'FinalDuesSubmitted', 'Final dues to approve', ($dues->staff?->full_names ?? 'A staff member') . "'s final dues are waiting for you: " . $this->describe($dues) . '.', $userId);

        return $dues;
    }

    /** The accountant agrees the figures. Not the person who prepared or sent them. */
    public function approve(ExitDues $dues, User $user, ?string $note): ExitDues
    {
        $this->assertStatus($dues, [ExitDues::WITH_ACCOUNTANT], 'It is not waiting for approval.');
        $this->assertNotMine($dues, $user, 'You prepared or sent these final dues, so someone else must approve them.');
        $exit = $this->exitOf($dues);
        $this->assertWorkable($exit);

        $dues = DB::transaction(function () use ($dues, $exit, $user, $note) {
            $dues->update(['status' => ExitDues::APPROVED, 'approved_by' => $user->id, 'approved_at' => now(), 'approval_note' => $this->text($note)]);
            $this->record($exit, EmployeeTerminationEvent::DUES_APPROVED, 'Final dues approved by ' . $user->name . ': ' . $this->describe($dues->fresh('lines')) . '.' . ($this->text($note) ? ' ' . $this->text($note) : ''), ['dues_id' => $dues->id], $user->id);

            return $dues->fresh('lines');
        });
        $this->tell($this->hrWho($dues), $dues, 'FinalDuesApproved', 'Final dues approved', ($dues->staff?->full_names ?? 'A staff member') . "'s final dues were approved. The exit can be completed once everything else is done.", $user->id);

        return $dues;
    }

    /** The accountant sends the final dues back to HR with the reason. */
    public function sendBack(ExitDues $dues, User $user, ?string $reason): ExitDues
    {
        $this->assertStatus($dues, [ExitDues::WITH_ACCOUNTANT], 'It is not waiting for approval.');
        $reason = $this->text($reason);
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reason' => ['Say what HR must change.']]);
        }

        $dues = DB::transaction(function () use ($dues, $user, $reason) {
            $dues->update(['status' => ExitDues::DRAFT, 'returned_by' => $user->id, 'returned_at' => now(), 'returned_reason' => $reason]);
            $this->record($this->exitOf($dues), EmployeeTerminationEvent::DUES_RETURNED, 'Final dues sent back to HR by ' . $user->name . ': ' . $reason, ['dues_id' => $dues->id], $user->id);

            return $dues->fresh('lines');
        });
        $this->tell($this->hrWho($dues), $dues, 'FinalDuesReturned', 'Final dues sent back', ($dues->staff?->full_names ?? 'A staff member') . "'s final dues were sent back: " . $reason, $user->id);

        return $dues;
    }

    /** HR takes approved final dues back to change them (before they are paid). The accountant approves them again afterwards. */
    public function reopen(ExitDues $dues, User $user, ?string $reason): ExitDues
    {
        $this->assertStatus($dues, [ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED], 'Only final dues that are with the accountant or approved can be taken back.');
        $reason = $this->text($reason);
        if (mb_strlen((string) $reason) < self::MIN_TEXT) {
            throw ValidationException::withMessages(['reason' => ['Give the reason for taking them back.']]);
        }
        $exit = $this->exitOf($dues);
        $this->assertWorkable($exit);

        $dues = DB::transaction(function () use ($dues, $exit, $user, $reason) {
            $wasApproved = $dues->status === ExitDues::APPROVED;
            $dues->update(['status' => ExitDues::DRAFT, 'approved_by' => null, 'approved_at' => null, 'approval_note' => null]);
            $this->record($exit, EmployeeTerminationEvent::DUES_REOPENED, 'Final dues taken back to HR by ' . $user->name . ': ' . $reason . ($wasApproved ? ' The approval was withdrawn.' : ''), ['dues_id' => $dues->id], $user->id);

            return $dues->fresh('lines');
        });
        $this->tell($this->bells->usersWith('approve_final_dues'), $dues, 'FinalDuesReopened', 'Final dues taken back', ($dues->staff?->full_names ?? 'A staff member') . "'s final dues were taken back by HR to change them: " . $reason, $user->id);

        return $dues;
    }

    /** The accountant records that the money was paid (or, when the person owes, recovered). Not by the person who prepared the final dues. */
    public function settle(ExitDues $dues, User $user, ?string $date, ?string $reference, ?CarbonInterface $today = null): ExitDues
    {
        $this->assertStatus($dues, [ExitDues::APPROVED], 'Only approved final dues can be recorded as paid.');
        if ((int) $dues->prepared_by === (int) $user->id) {
            throw ValidationException::withMessages(['dues' => ['You prepared these final dues, so someone else must record the payment.']]);
        }
        $today = CarbonImmutable::instance($today ?? CarbonImmutable::today())->startOfDay();
        $errors = [];
        $day = null;
        try {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', trim((string) $date));
        } catch (\Throwable) {
        }
        if (!$day || $day->format('Y-m-d') !== trim((string) $date)) {
            $errors['payment_date'] = 'Enter the date it was settled, like 2026-12-20.';
        } elseif ($day->gt($today)) {
            $errors['payment_date'] = 'The date cannot be in the future.';
        }
        $reference = $this->text($reference);
        if (mb_strlen((string) $reference) < 3) {
            $errors['payment_reference'] = 'Enter the reference of the payment (the bank or M-Pesa reference).';
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($message) => [$message], $errors));
        }

        $dues = DB::transaction(function () use ($dues, $user, $day, $reference) {
            $dues->update(['status' => ExitDues::PAID, 'paid_by' => $user->id, 'paid_at' => now(), 'payment_date' => $day->toDateString(), 'payment_reference' => $reference]);
            $this->record($this->exitOf($dues), EmployeeTerminationEvent::DUES_PAID, 'Final dues recorded as ' . ((float) $dues->net_amount < 0 ? 'recovered' : 'paid') . ' by ' . $user->name . ' on ' . $day->format('d M Y') . ', reference ' . $reference . '.', ['dues_id' => $dues->id], $user->id);

            return $dues->fresh('lines');
        });
        $this->tell($this->hrWho($dues), $dues, 'FinalDuesPaid', 'Final dues settled', ($dues->staff?->full_names ?? 'A staff member') . "'s final dues were recorded as settled (reference {$reference}).", $user->id);

        return $dues;
    }

    /** The exit details changed: figures worked out from the old ones are out of date, so anything sent or approved goes back to HR. */
    public function exitChanged(EmployeeTermination $exit, ?int $userId): void
    {
        $dues = $this->forExit($exit);
        if ($dues === null || !$this->isStale($dues, $exit)) {
            return;
        }
        if (in_array($dues->status, [ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED], true)) {
            $dues->update(['status' => ExitDues::DRAFT, 'approved_by' => null, 'approved_at' => null, 'approval_note' => null]);
            $this->record($exit, EmployeeTerminationEvent::DUES_REOPENED, 'Final dues sent back to HR because the exit details changed after they were worked out. Work them out again.', ['dues_id' => $dues->id], $userId);
        }
    }

    /** An exit with paid final dues cannot be cancelled or have its last working day, way of leaving or notice changed. */
    public function assertNotPaid(EmployeeTermination $exit, string $field, string $what): void
    {
        if ($this->forExit($exit)?->status === ExitDues::PAID) {
            throw ValidationException::withMessages([$field => ["The final dues were already paid, so {$what}."]]);
        }
    }

    /** The exit was cancelled: its final dues are cancelled with it. */
    public function cancelFor(EmployeeTermination $exit, ?int $userId): void
    {
        $dues = $this->forExit($exit);
        if ($dues === null) {
            return;
        }
        $dues->update(['status' => ExitDues::CANCELLED]);
        $this->record($exit, EmployeeTerminationEvent::DUES_CANCELLED, 'The final dues were cancelled with the exit.', ['dues_id' => $dues->id], $userId);
    }

    /**
     * The exit is completed: loans and advances still running are closed when the final dues recover all of them. Returns how many were closed.
     * Anything the final dues do not cover stays open, still owed.
     */
    public function closeRecoveredLoans(EmployeeTermination $exit, ?int $userId): int
    {
        $dues = $this->forExit($exit);
        if ($dues === null || !Schema::hasTable('sys_hr_scheduled_deductions')) {
            return 0;
        }
        $open = ScheduledDeduction::open()->where('staff_id', $exit->staff_id)->get();
        $owed = round((float) $open->sum('balance'), 2);
        $recovered = round((float) ($dues->lines->firstWhere('line_key', 'loans')?->amount ?? 0), 2);
        if ($open->isEmpty() || $owed <= 0 || $recovered < $owed) {
            return 0;
        }
        $service = app(ScheduledDeductions::class);
        foreach ($open as $deduction) {
            $service->close($deduction, 'Recovered through the final dues when the staff member left.', $userId);
        }

        return $open->count();
    }

    /* ------------------------------------------------------------- the rules */

    private function totals(ExitDues $dues): void
    {
        $lines = ExitDuesLine::where('dues_id', $dues->id)->get();
        $earnings = round((float) $lines->where('direction', ExitDuesLine::EARNING)->sum('amount'), 2);
        $deductions = round((float) $lines->where('direction', ExitDuesLine::DEDUCTION)->sum('amount'), 2);
        $dues->update(['total_earnings' => $earnings, 'total_deductions' => $deductions, 'net_amount' => round($earnings - $deductions, 2)]);
    }

    private function describe(ExitDues $dues): string
    {
        $net = (float) $dues->net_amount;

        return 'owed to them ' . $this->money((float) $dues->total_earnings) . ', owed by them ' . $this->money((float) $dues->total_deductions) . ', '
            . ($net < 0 ? 'they owe ' . $this->money(abs($net)) : 'payable ' . $this->money($net));
    }

    private function money(float $amount): string
    {
        return 'KES ' . number_format($amount, 2);
    }

    /** The exit must be open, have a last working day and not be a past record. */
    private function assertWorkable(EmployeeTermination $exit): void
    {
        if (!$exit->isOpen() || $exit->past_record) {
            throw ValidationException::withMessages(['dues' => [$exit->past_record ? 'A past exit has no final dues.' : 'The exit is closed, so its final dues cannot change.']]);
        }
        if ($exit->last_working_day === null) {
            throw ValidationException::withMessages(['dues' => ['Enter the last working day of the exit first: the final dues depend on it.']]);
        }
    }

    private function assertDraft(ExitDues $dues): void
    {
        $this->assertStatus($dues, [ExitDues::DRAFT], $dues->status === ExitDues::WITH_ACCOUNTANT ? 'The final dues are with the accountant. Take them back to change them.' : 'The final dues are ' . strtolower($dues->status_label) . ' and cannot be changed.');
    }

    private function assertStatus(ExitDues $dues, array $statuses, string $message): void
    {
        $fresh = ExitDues::find($dues->id);
        if (!$fresh || !in_array($fresh->status, $statuses, true)) {
            throw ValidationException::withMessages(['dues' => [$message]]);
        }
    }

    private function assertNotMine(ExitDues $dues, User $user, string $message): void
    {
        if ((int) $dues->prepared_by === (int) $user->id || (int) $dues->submitted_by === (int) $user->id) {
            throw ValidationException::withMessages(['dues' => [$message]]);
        }
    }

    private function exitOf(ExitDues $dues): EmployeeTermination
    {
        return EmployeeTermination::with(['staff', 'contract'])->findOrFail($dues->termination_id);
    }

    /** Whoever should hear about a decision on the final dues: HR and the Directors, and the person who prepared them. */
    private function hrWho(ExitDues $dues): Collection
    {
        $preparer = $dues->prepared_by ? User::whereKey($dues->prepared_by)->get() : collect();

        return $this->exits->usersWithRoles(config('exits.hr_roles', []))->merge($preparer)->unique('id')->values();
    }

    private function defaultPayee(EmployeeTermination $exit): ?string
    {
        if ((int) $exit->termination_reason_id !== ExitTypes::DEATH || !$exit->staff) {
            return null;
        }
        $kin = array_filter([$exit->staff->kins_names, $exit->staff->kins_relationship ? '(' . $exit->staff->kins_relationship . ')' : null, $exit->staff->kins_mobile_number]);

        return $kin ? 'Paid to the next of kin: ' . implode(' ', $kin) : 'Paid to the next of kin (none is on the staff record).';
    }

    private function tell(Collection $users, ExitDues $dues, string $type, string $title, string $message, ?int $byUserId): void
    {
        $url = route('final-dues.show', $dues->token, false);
        foreach ($users->unique('id') as $user) {
            if ($byUserId !== null && (int) $user->id === (int) $byUserId) {
                continue; // whoever did it knows
            }
            Notification::create([
                'type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'data' => ['dues_id' => $dues->id, 'termination_id' => $dues->termination_id, 'staff_id' => $dues->staff_id], 'title' => $title, 'message' => $message, 'action_url' => $url,
            ]);
        }
    }

    private function record(EmployeeTermination $exit, string $type, string $summary, array $data, ?int $userId): void
    {
        EmployeeTerminationEvent::create([
            'termination_id' => $exit->id, 'staff_id' => $exit->staff_id, 'type' => $type, 'summary' => $summary, 'data' => $data ?: null, 'user_id' => $userId, 'created_at' => now(),
        ]);
    }

    private function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
