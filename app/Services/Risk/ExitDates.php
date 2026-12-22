<?php

namespace App\Services\Risk;

use App\Models\Staff;
use App\Services\Exits\ExitTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * When each person marked Terminated left. Where no exit date is recorded the metrics estimate one (the end of the month of the last payslip,
 * else the end of the last contract). The backfill command records those estimates once (marked as estimates); HR replaces one with the real
 * date by recording a past exit in Employee Termination. Dates are never typed in here.
 */
class ExitDates
{
    /** The ways of leaving, shared with the staff exit process (Employee Termination). */
    public const TYPES = ExitTypes::BY_KEY;

    public function __construct(private Workforce $workforce)
    {
    }

    /**
     * Everyone marked Terminated: the recorded date, or the estimate and where it came from.
     *
     * @return Collection<int, array>
     */
    public function rows(?string $show = 'needs_confirming'): Collection
    {
        $rows = $this->workforce->all()->filter(fn ($p) => $p['left'])->map(function ($p) {
            return $p + ['recorded' => $p['end_source'] === Workforce::SOURCE_RECORDED, 'estimate_source' => $p['end_source'] === Workforce::SOURCE_RECORDED ? null : $p['end_source']];
        });

        $rows = match ($show) {
            'all' => $rows,
            'recorded' => $rows->filter(fn ($p) => $p['recorded']),
            'unknown' => $rows->filter(fn ($p) => $p['end'] === null),
            default => $rows->filter(fn ($p) => !$p['recorded']),
        };

        // Someone with no date at all first, then the most recent leavers
        return $rows->sortBy(fn ($p) => [$p['end'] === null ? 0 : 1, $p['end'] ? -$p['end']->timestamp : 0, $p['name']])->values();
    }

    /**
     * The start of an active contract that begins after this estimated exit date. The person was still under contract then, so the estimate
     * (usually from an old last payslip) cannot be right: HR has to record the real date as a past exit.
     */
    public function laterContractStart(int $staffId, CarbonImmutable $estimate): ?CarbonImmutable
    {
        $start = DB::table('sys_hr_employee_contracts')->where('staff_id', $staffId)->where('current_status_id', 5)
            ->whereDate('date_start', '>', $estimate->toDateString())->min('date_start');

        return $start ? CarbonImmutable::parse($start)->startOfDay() : null;
    }

    /**
     * Record the estimated dates of the people given, marked as estimates (only those still estimated from a payslip or contract, and not one
     * that a later contract shows to be wrong). Returns how many were written.
     */
    public function acceptEstimates(array $staffIds): int
    {
        $updates = [];
        foreach ($staffIds as $id) {
            $person = $this->workforce->all()->get((int) $id);
            if ($person && $person['left'] && in_array($person['end_source'], [Workforce::SOURCE_PAYSLIP, Workforce::SOURCE_CONTRACT], true)
                && $this->laterContractStart((int) $id, $person['end']) === null) {
                $updates[(int) $id] = ['exit_date' => $person['end']->toDateString(), 'exit_type' => $person['exit_type'], 'exit_reason' => null, 'exit_date_estimated' => true];
            }
        }

        return $this->write($updates);
    }

    /** @param array<int, array{exit_date: string, exit_type: ?string, exit_reason: ?string, exit_date_estimated: bool}> $updates */
    private function write(array $updates): int
    {
        $count = 0;
        foreach (Staff::whereIn('id', array_keys($updates))->get() as $staff) {
            // Saved through the model so the change is in the audit log like any other change to a staff record
            $staff->forceFill(array_filter($updates[$staff->id], fn ($value, $field) => $field !== 'exit_reason' || $value !== null, ARRAY_FILTER_USE_BOTH))->save();
            $count++;
        }
        $this->workforce->forget();

        return $count;
    }
}
