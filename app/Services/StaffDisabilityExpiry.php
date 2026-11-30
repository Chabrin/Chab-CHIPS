<?php

namespace App\Services;

use App\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * Tax exemption certificates (for staff whose Disability is YES) that are about to run out or already have, and the staff marked YES
 * whose certificate expiry date is not recorded. Staff who left are not listed.
 */
class StaffDisabilityExpiry
{
    /** How many days ahead a certificate is counted as due. */
    public const WINDOW_DAYS = 60;

    /**
     * Counts for the reminder, and the people behind them.
     *
     * @return array{as_of: string, through: string, expired: int, due_14: int, due_30: int, due_60: int, missing: int, staff: array<int, array>}
     */
    public function summary(): array
    {
        $today = CarbonImmutable::today('Africa/Nairobi');
        $through = $today->addDays(self::WINDOW_DAYS);

        $disabled = Staff::whereRaw('upper(trim(disability)) = ?', ['YES'])->where('current_status_id', '!=', 3);

        $rows = (clone $disabled)
            ->whereNotNull('disability_exemption_expiry')
            ->whereDate('disability_exemption_expiry', '<=', $through->toDateString())
            ->orderBy('disability_exemption_expiry')
            ->get(['id', 'full_names', 'staff_number', 'disability_exemption_expiry'])
            ->map(function (Staff $member) use ($today) {
                $expires = CarbonImmutable::parse($member->disability_exemption_expiry)->startOfDay();

                return [
                    'id' => $member->id,
                    'name' => $member->full_names,
                    'staff_number' => $member->staff_number,
                    'expires' => $expires->toDateString(),
                    'days' => (int) $today->diffInDays($expires, false),
                ];
            });

        return [
            'as_of' => $today->toDateString(),
            'through' => $through->toDateString(),
            'expired' => $rows->where('days', '<', 0)->count(),
            'due_14' => $rows->filter(fn ($r) => $r['days'] >= 0 && $r['days'] <= 14)->count(),
            'due_30' => $rows->filter(fn ($r) => $r['days'] >= 0 && $r['days'] <= 30)->count(),
            'due_60' => $rows->filter(fn ($r) => $r['days'] >= 0)->count(),
            // Marked YES but no expiry date on file: made before the date was asked for, or the date was never filled in
            'missing' => (clone $disabled)->whereNull('disability_exemption_expiry')->count(),
            'staff' => $rows->values()->all(),
        ];
    }

    /** The one line the bell shows, or null when nothing needs attention. */
    public function message(array $summary): ?string
    {
        $due = $summary['due_60'];
        $expired = $summary['expired'];
        $missing = $summary['missing'];
        if ($due === 0 && $expired === 0 && $missing === 0) {
            return null;
        }

        $parts = [];
        if ($expired > 0) {
            $parts[] = $expired . ($expired === 1 ? ' tax exemption certificate has' : ' tax exemption certificates have') . ' already expired';
        }
        if ($due > 0) {
            $parts[] = $due . ($due === 1 ? ' expires' : ' expire') . ' within ' . self::WINDOW_DAYS . ' days'
                . ($summary['due_14'] > 0 ? ' (' . $summary['due_14'] . ' within 14 days)' : '');
        }
        if ($missing > 0) {
            $parts[] = $missing . ($missing === 1 ? ' staff member is' : ' staff members are') . ' marked as having a disability with no certificate expiry date recorded';
        }

        return ucfirst(implode('; ', $parts)) . '. Check Employees for the staff concerned.';
    }
}
