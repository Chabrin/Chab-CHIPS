<?php

namespace App\Services\Risk;

use App\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * When and how each person marked Terminated left. Where no exit date is recorded the metrics estimate one (the end of the month of the last
 * payslip, else the end of the last contract), and this is where HR confirms or corrects those estimates.
 */
class ExitDates
{
    public const TYPES = [
        'resigned' => 'Resigned',
        'terminated' => 'Terminated by the company',
        'contract_end' => 'Contract ended',
        'retired' => 'Retired',
        'died' => 'Died',
        'other' => 'Other',
    ];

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
     * Save what HR entered. Blank rows are skipped. Returns how many people were updated.
     *
     * @param  array<int|string, array{exit_date?: ?string, exit_type?: ?string, exit_reason?: ?string}>  $input  by staff id
     */
    public function save(array $input, ?int $userId): int
    {
        $errors = [];
        $updates = [];
        $leavers = $this->workforce->all();

        foreach ($input as $id => $values) {
            $date = trim((string) ($values['exit_date'] ?? ''));
            $type = trim((string) ($values['exit_type'] ?? ''));
            $reason = trim((string) ($values['exit_reason'] ?? ''));
            if ($date === '' && $type === '' && $reason === '') {
                continue;
            }
            $person = $leavers->get((int) $id);
            if (!$person || !$person['left']) {
                $errors["rows.{$id}.exit_date"] = 'Only staff marked Terminated can be given an exit date.';

                continue;
            }
            if ($date === '') {
                $errors["rows.{$id}.exit_date"] = 'Enter the exit date.';

                continue;
            }
            try {
                $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
            } catch (\Throwable) {
                $errors["rows.{$id}.exit_date"] = 'Enter the date like 2026-03-31.';

                continue;
            }
            if ($day->gt(CarbonImmutable::today())) {
                $errors["rows.{$id}.exit_date"] = 'The exit date cannot be in the future.';

                continue;
            }
            if ($person['start'] !== null && $day->lt($person['start'])) {
                $errors["rows.{$id}.exit_date"] = 'The exit date is before the start date (' . $person['start']->format('d M Y') . ').';

                continue;
            }
            if ($type !== '' && !isset(self::TYPES[$type])) {
                $errors["rows.{$id}.exit_type"] = 'Choose one of the listed ways of leaving.';

                continue;
            }
            $updates[(int) $id] = ['exit_date' => $day->toDateString(), 'exit_type' => $type !== '' ? $type : null, 'exit_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null, 'exit_date_estimated' => false];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $this->write($updates);
    }

    /** Record the estimated dates of the people given as proposals for HR to confirm (only those still estimated from a payslip or contract). Returns how many were written. */
    public function acceptEstimates(array $staffIds): int
    {
        $updates = [];
        foreach ($staffIds as $id) {
            $person = $this->workforce->all()->get((int) $id);
            if ($person && $person['left'] && in_array($person['end_source'], [Workforce::SOURCE_PAYSLIP, Workforce::SOURCE_CONTRACT], true)) {
                $updates[(int) $id] = ['exit_date' => $person['end']->toDateString(), 'exit_type' => $person['exit_type'], 'exit_reason' => null, 'exit_date_estimated' => true];
            }
        }

        return $this->write($updates);
    }

    /** Confirm the proposed dates of these people as they stand. Returns how many were confirmed. */
    public function confirm(array $staffIds): int
    {
        $count = 0;
        foreach (Staff::whereIn('id', array_map('intval', $staffIds))->where('current_status_id', 3)->where('exit_date_estimated', true)->whereNotNull('exit_date')->get() as $staff) {
            $staff->forceFill(['exit_date_estimated' => false])->save();
            $count++;
        }
        $this->workforce->forget();

        return $count;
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
