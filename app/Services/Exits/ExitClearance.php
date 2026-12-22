<?php

namespace App\Services\Exits;

use App\Models\EmployeeTermination;
use App\Models\HelbDeduction;
use App\Models\LeaveRequest;
use App\Models\SalaryAdvance;
use App\Models\ScheduledDeduction;
use App\Models\Staff;
use App\Services\Leave\LeaveCalendarService;
use App\Support\HireDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What the system already knows that matters before someone leaves, shown on the clearance step so HR does not have to look it up: money still
 * owed (scheduled deductions such as loans and salary advances, and HELB), salary advance requests still waiting, this year's annual leave,
 * and payslips paid for months after the last working day. It only reads; the final dues (part 2) will use it.
 */
class ExitClearance
{
    public function __construct(private LeaveCalendarService $calendar)
    {
    }

    /**
     * @return array{deductions: array, helb: array, advances: array, leave: ?array, paid_after: string[]}
     */
    public function facts(EmployeeTermination $exit): array
    {
        $staffId = (int) $exit->staff_id;
        $last = $exit->last_working_day ? CarbonImmutable::parse($exit->last_working_day->toDateString()) : null;
        $staff = $exit->staff;

        return [
            'deductions' => $this->openDeductions($staffId),
            'helb' => $this->helb($staffId),
            'advances' => $this->openAdvances($staffId),
            'leave' => $last && $staff ? $this->annualLeave($staff, $last) : null,
            'paid_after' => $last ? $this->paidAfter($staffId, $last) : [],
        ];
    }

    /** Loans, salary advances being recovered and other money taken from pay each month, still running. */
    public function openDeductions(int $staffId): array
    {
        if (!Schema::hasTable('sys_hr_scheduled_deductions')) {
            return [];
        }

        return ScheduledDeduction::with('type')->open()->where('staff_id', $staffId)->orderBy('id')->get()->map(fn (ScheduledDeduction $d) => [
            'what' => trim((string) ($d->description ?: $d->type?->name ?: 'Deduction')),
            'balance' => (float) $d->balance,
            'monthly' => (float) $d->monthly_amount,
            'status' => $d->status_label,
        ])->all();
    }

    /** HELB loans not cleared: the balance stays owed to HELB, which must be told the person has left. */
    public function helb(int $staffId): array
    {
        if (!Schema::hasTable('sys_helb_deductions')) {
            return [];
        }

        return HelbDeduction::where('staff_id', $staffId)->where(fn ($q) => $q->whereNull('cleared')->orWhere('cleared', 0))->orderBy('id')->get()->map(fn (HelbDeduction $h) => [
            'balance' => (float) $h->loan_balance,
            'monthly' => (float) $h->monthly_deduction,
            'status' => $h->status_label,
        ])->all();
    }

    /** Salary advance requests still waiting for a decision or for payment: they are cancelled when the exit is completed. */
    public function openAdvances(int $staffId): array
    {
        if (!Schema::hasTable('sys_hr_salary_advances')) {
            return [];
        }

        return SalaryAdvance::where('staff_id', $staffId)->whereIn('status', SalaryAdvance::OPEN)->orderBy('id')->get()->map(fn (SalaryAdvance $a) => [
            'amount' => (float) $a->final_amount,
            'status' => $a->status_label,
            'month' => $a->payroll_month?->format('F Y'),
        ])->all();
    }

    /**
     * This year's annual leave up to the last working day: the year's allowance (the leave calendar's rule), the part earned by the last working
     * day (the allowance spread evenly over the days it covers), the days taken, and what is left (below zero when more was taken than earned).
     *
     * @return array{year: int, allowed: float, earned: float, taken: float, left: float}|null null when leave is not set up
     */
    public function annualLeave(Staff $staff, CarbonImmutable $last): ?array
    {
        try {
            if (!Schema::hasTable('sys_hr_leave_types') || !Schema::hasTable('sys_hr_leave_requests')) {
                return null;
            }
            $types = DB::table('sys_hr_leave_types')->get(['id', 'type_name'])->filter(fn ($type) => $this->calendar->isAnnualLeaveType($type->type_name))->pluck('id')->all();
            if (!$types) {
                return null;
            }

            $year = $last->year;
            $hired = HireDate::parse($staff->getRawOriginal('hire_date'));
            $allowed = (float) $this->calendar->calculateAnnualEntitlement($hired, $year);

            // The allowance covers the year, or from the first of the hire month for someone hired this year (the calendar's rule)
            $from = ($hired && $hired->year === $year) ? CarbonImmutable::create($year, $hired->month, 1) : CarbonImmutable::create($year, 1, 1);
            $to = CarbonImmutable::create($year, 12, 31);
            $covered = $from->diffInDays($to) + 1;
            $worked = $last->lt($from) ? 0 : $from->diffInDays($last) + 1;
            $earned = $covered > 0 ? round($allowed * min($worked, $covered) / $covered, 2) : 0.0;

            $taken = (float) DB::table('sys_hr_leave_requests')->where('staff_id', $staff->id)->where('current_status_id', LeaveRequest::STATUS_APPROVED)
                ->whereIn('leave_type_id', $types)->whereDate('start_date', '>=', $year . '-01-01')->whereDate('start_date', '<=', $last->toDateString())
                ->selectRaw('coalesce(sum(days - coalesce(recalled_days, 0)), 0) as taken')->value('taken');

            return ['year' => $year, 'allowed' => $allowed, 'earned' => $earned, 'taken' => round($taken, 2), 'left' => round($earned - $taken, 2)];
        } catch (\Throwable $e) {
            Log::warning('Exit clearance: annual leave could not be worked out for staff ' . $staff->id . ': ' . $e->getMessage());

            return null;
        }
    }

    /** @return string[] the months payroll paid after the month of the last working day ("January 2027") */
    public function paidAfter(int $staffId, CarbonImmutable $last): array
    {
        if (!Schema::hasTable('sys_hr_payroll_summary')) {
            return [];
        }

        return DB::table('sys_hr_payroll_summary')->where('staff_id', $staffId)->whereDate('period', '>', $last->endOfMonth()->toDateString())
            ->orderBy('period')->pluck('period')->map(fn ($period) => CarbonImmutable::parse($period)->format('F Y'))->unique()->values()->all();
    }
}
