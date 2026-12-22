<?php

namespace App\Services;

use App\Models\ReturnSummary;
use App\Models\UnitChange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Occupancy labels for the main return. These rows never create transactions. */
class ReturnUnitStatusService
{
    public function capture(ReturnSummary $return): array
    {
        if ($return->return_type !== 'MAINRETURN' || ! trim((string) $return->property_code)
            || ! checkdate((int) $return->month, 1, (int) $return->year) || ! UnitChange::installed()) {
            return [];
        }

        $end = CarbonImmutable::create($return->year, $return->month, 1)->endOfMonth()->toDateString();
        $changes = DB::table('unit_changes as c')
            ->join('sys_pm_properties as p', 'p.id', '=', 'c.property_id')
            ->join('sys_pm_units as u', 'u.id', '=', 'c.unit_id')
            ->where('p.reference_number', $return->property_code)
            ->where('c.kind', 'status')->where('c.state', 'completed')->where('c.effective_on', '<=', $end)
            ->orderByDesc('c.effective_on')->orderByDesc('c.id')
            ->get(['c.unit_id', 'c.details', 'c.effective_on', 'u.unit_number', 'u.unit_code'])->unique('unit_id');

        $rooms = [];
        foreach ($changes as $change) {
            $details = json_decode($change->details, true);
            // Pick the latest change first. A return to normal rental supersedes any older reservation.
            $label = match ((int) ($details['type'] ?? 0)) {
                2 => "OWNER'S ACCOUNT",
                3 => 'CARETAKER',
                default => null,
            };
            if (! $label) {
                continue;
            }
            $prefix = $return->property_code.'-';
            $code = (string) ($details['unit'] ?? $change->unit_code);
            $room = trim((string) $change->unit_number) ?: (str_starts_with($code, $prefix) ? substr($code, strlen($prefix)) : $code);
            if ($room !== '') {
                $rooms[$change->unit_id] = ['room' => $room, 'occupant' => $label, 'effective_on' => $change->effective_on];
            }
        }

        return $rooms;
    }
}
