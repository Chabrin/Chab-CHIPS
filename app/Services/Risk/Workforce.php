<?php

namespace App\Services\Risk;

use App\Support\HireDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who was employed when: the base for headcount, hires, leavers and tenure.
 *
 * A person's start is their hire date (stored in mixed formats, read by HireDate), or the start of their earliest contract when there is no
 * hire date. Someone who is employed has no end. Someone marked Terminated has an end date only when one can be found, in this order:
 *   1. the exit date recorded for them (or a proposed one HR has not confirmed yet),
 *   2. the end of the month of their last payslip (an estimate),
 *   3. the end date of their last contract (an estimate).
 * A leaver with none of these has an unknown end: they are left out of every count and listed so HR can date them.
 */
class Workforce
{
    public const SOURCE_RECORDED = 'recorded';

    /** A date proposed from the last payslip or contract and recorded, but not yet confirmed by HR. */
    public const SOURCE_PROPOSED = 'proposed date';

    public const SOURCE_PAYSLIP = 'last payslip';

    public const SOURCE_CONTRACT = 'contract end';

    private ?Collection $people = null;

    /**
     * @return Collection<int, array{id: int, name: string, number: ?string, status: int, position_id: ?int, department_id: ?int, start: ?CarbonImmutable,
     *                               start_source: ?string, end: ?CarbonImmutable, end_source: ?string, left: bool, exit_type: ?string}>
     */
    public function all(): Collection
    {
        if ($this->people !== null) {
            return $this->people;
        }

        $hasExit = Schema::hasColumn('sys_staff', 'exit_date');
        $columns = ['id', 'full_names', 'staff_number', 'hire_date', 'current_status_id', 'position_id', 'department_id'];
        if ($hasExit) {
            $columns = array_merge($columns, ['exit_date', 'exit_type'], Schema::hasColumn('sys_staff', 'exit_date_estimated') ? ['exit_date_estimated'] : []);
        }
        $staff = DB::table('sys_staff')->get($columns);

        $contracts = DB::table('sys_hr_employee_contracts')->selectRaw('staff_id, min(date_start) as first_start, max(date_end) as last_end')->groupBy('staff_id')->get()->keyBy('staff_id');
        $payslips = DB::table('sys_hr_payroll_summary')->selectRaw('staff_id, max(period) as last_period')->groupBy('staff_id')->get()->keyBy('staff_id');

        return $this->people = $staff->map(function ($row) use ($contracts, $payslips, $hasExit) {
            $contract = $contracts->get($row->id);
            $start = HireDate::parse($row->hire_date);
            $startSource = $start ? 'hire date' : null;
            if (!$start && $contract?->first_start) {
                $start = CarbonImmutable::parse($contract->first_start);
                $startSource = 'first contract';
            }

            $left = (int) $row->current_status_id === 3;
            $end = null;
            $endSource = null;
            $today = CarbonImmutable::today();
            if ($left) {
                if ($hasExit && $row->exit_date) {
                    [$end, $endSource] = [CarbonImmutable::parse($row->exit_date), !empty($row->exit_date_estimated) ? self::SOURCE_PROPOSED : self::SOURCE_RECORDED];
                } elseif (($payslips->get($row->id)->last_period ?? null)) {
                    [$end, $endSource] = [CarbonImmutable::parse($payslips->get($row->id)->last_period)->endOfMonth()->startOfDay(), self::SOURCE_PAYSLIP];
                } elseif ($contract?->last_end) {
                    [$end, $endSource] = [CarbonImmutable::parse($contract->last_end)->startOfDay(), self::SOURCE_CONTRACT];
                }
                // Someone marked Terminated has left already: an estimate (a contract that was meant to run on, a payslip month still to end) cannot be after today
                if ($end !== null && $endSource !== self::SOURCE_RECORDED && $endSource !== self::SOURCE_PROPOSED && $end->gt($today)) {
                    $end = $today;
                }
            }

            return [
                'id' => (int) $row->id, 'name' => (string) $row->full_names, 'number' => $row->staff_number, 'status' => (int) $row->current_status_id,
                'position_id' => $row->position_id ? (int) $row->position_id : null, 'department_id' => $row->department_id ? (int) $row->department_id : null,
                'start' => $start ? CarbonImmutable::instance($start)->startOfDay() : null, 'start_source' => $startSource,
                'end' => $end, 'end_source' => $endSource, 'left' => $left, 'exit_type' => $hasExit ? ($row->exit_type ?: null) : null,
            ];
        })->keyBy('id');
    }

    /** Forget what was read, so the next question sees records changed since (after exit dates are saved). */
    public function forget(): void
    {
        $this->people = null;
    }

    /** Whether a person was employed on a day: started by then and, if they left, not before the end of that day. */
    public function employedOn(array $person, CarbonInterface $day): bool
    {
        if ($person['start'] === null || $person['start']->gt($day)) {
            return false;
        }
        if ($person['left']) {
            return $person['end'] !== null && $person['end']->gt($day);
        }

        return true;
    }

    public function headcountOn(CarbonInterface $day, ?int $departmentId = null): int
    {
        return $this->all()->filter(fn ($person) => ($departmentId === null || $person['department_id'] === $departmentId) && $this->employedOn($person, $day))->count();
    }

    /** People whose start falls in the period. */
    public function hires(CarbonInterface $from, CarbonInterface $to, ?int $departmentId = null): Collection
    {
        return $this->all()->filter(fn ($person) => $person['start'] !== null && $person['start']->betweenIncluded($from, $to)
            && ($departmentId === null || $person['department_id'] === $departmentId))->values();
    }

    /** People who left in the period (end date inside it). */
    public function departures(CarbonInterface $from, CarbonInterface $to, ?int $departmentId = null): Collection
    {
        return $this->all()->filter(fn ($person) => $person['left'] && $person['end'] !== null && $person['end']->betweenIncluded($from, $to)
            && ($departmentId === null || $person['department_id'] === $departmentId))->values();
    }

    /** Leavers with no end date at all: they cannot be placed in any period. */
    public function unknownExits(): Collection
    {
        return $this->all()->filter(fn ($person) => $person['left'] && $person['end'] === null)->values();
    }

    /** People employed on the day, for the figures that look at who is on the books. */
    public function employedStaff(CarbonInterface $day): Collection
    {
        return $this->all()->filter(fn ($person) => $this->employedOn($person, $day))->values();
    }

    public function departmentNames(): array
    {
        return Schema::hasTable('sys_set_departments') ? DB::table('sys_set_departments')->pluck('department_name', 'id')->map(fn ($name) => (string) $name)->all() : [];
    }
}
