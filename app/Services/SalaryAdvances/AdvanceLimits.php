<?php

namespace App\Services\SalaryAdvances;

use App\Http\Controllers\PayrollController;
use App\Models\PayrollPeriod;
use App\Models\SalaryAdvanceSetting;
use App\Services\DeductionLimits;

/**
 * How much salary advance one staff member can be given for a payroll month.
 *
 * Three limits apply, and the advance may not pass the lowest:
 *  - the company rule: all the month's deductions together stay within two-thirds of basic pay (HR can change the share), and optionally
 *    one advance is no more than a share of basic pay;
 *  - the legal limit on all deductions together: at most two-thirds of gross pay (Employment Act, section 19);
 *  - the legal limit on a company loan: at most half of what is left after the other deductions. A salary advance is a company loan, and
 *    payroll stops for the person if a run breaks it (see DeductionLimits), so the advance has to respect it too.
 *
 * An emergency can override the company rule only. The legal limits are never overridden on the advance screen.
 */
class AdvanceLimits
{
    /**
     * The working, from figures already known. Nothing here reads the database, so it is easy to test.
     *
     * @param  float  $gross       gross pay for the month
     * @param  float  $basic       basic pay for the month
     * @param  float  $deductions  every deduction already planned for the month: tax, statutory items, contract items, HELB, scheduled
     *                             deductions, Akiba, and advances still waiting to be paid
     * @param  float  $loans       the part of $deductions that are company loans (scheduled loans and advances waiting to be paid)
     * @return array{gross: float, basic: float, deductions: float, loans: float, normal_max: float, override_max: float, binding: string, rooms: array<string, float>}
     */
    public static function calculate(float $gross, float $basic, float $deductions, float $loans, ?float $deductionPercent = null, ?float $maxPercentOfBasic = null): array
    {
        $g = (int) round($gross * 100);
        $b = (int) round($basic * 100);
        $d = (int) round($deductions * 100);
        $l = (int) round($loans * 100);

        // Room left under each limit, in cents. It can be negative when the month is already over that limit.
        $legalTotal = intdiv($g * 2, 3) - $d;
        // What a company loan may be is worked out from what is left after every deduction that is not a loan (as DeductionLimits does)
        $loanHalf = intdiv(max(0, $g - ($d - $l)), 2) - $l;
        $companyShare = ($deductionPercent === null ? intdiv($b * 2, 3) : (int) floor($b * $deductionPercent / 100)) - $d;

        $legal = ['legal_total' => $legalTotal, 'loan_half' => $loanHalf];
        $company = ['deduction_share' => $companyShare];
        if ($maxPercentOfBasic !== null) {
            $company['max_percent'] = (int) floor($b * $maxPercentOfBasic / 100);
        }

        $normalRooms = $company + $legal;
        $binding = array_search(min($normalRooms), $normalRooms, true);

        return [
            'gross' => $g / 100.0,
            'basic' => $b / 100.0,
            'deductions' => $d / 100.0,
            'loans' => $l / 100.0,
            'normal_max' => max(0, min($normalRooms)) / 100.0,
            'override_max' => max(0, min($legal)) / 100.0,
            'binding' => (string) $binding,
            'rooms' => array_map(fn (int $cents) => $cents / 100.0, $normalRooms),
        ];
    }

    /**
     * What this staff member can be given for the month, worked out from the pay payroll itself would work out (so the two agree).
     *
     * @param  float  $pending  advances of theirs in the same month still moving towards being paid; they are not deductions yet but will be
     * @return array{gross: float, basic: float, deductions: float, loans: float, normal_max: float, override_max: float, binding: string, rooms: array<string, float>}|null
     *         null when they have no contract to pay in that month
     */
    public function forStaff(int $staffId, PayrollPeriod $period, float $pending = 0.0): ?array
    {
        $estimate = app(PayrollController::class)->estimateForLimits($staffId, $period, true);
        if ($estimate === null) {
            return null;
        }

        $loans = $pending;
        foreach ($estimate['scheduled'] as $item) {
            if (in_array($item['kind'], DeductionLimits::COMPANY_LOAN_KINDS, true)) {
                $loans += $item['amount'];
            }
        }

        return self::calculate(
            $estimate['gross'], $estimate['basic'], $estimate['other_total'] + $pending, $loans,
            SalaryAdvanceSetting::deductionPercent(), SalaryAdvanceSetting::maxPercentOfBasic()
        );
    }

    /** Which limit stopped the amount, in words HR and staff understand. */
    public static function bindingMessage(array $limits, bool $override = false): string
    {
        $binding = $override ? ($limits['rooms']['loan_half'] <= $limits['rooms']['legal_total'] ? 'loan_half' : 'legal_total') : $limits['binding'];

        return match ($binding) {
            'deduction_share' => 'The company rule: the month\'s deductions, with the advance, may not be more than ' . self::shareText() . ' of basic pay.',
            'max_percent' => 'The company rule: one advance may not be more than ' . rtrim(rtrim(number_format((float) SalaryAdvanceSetting::maxPercentOfBasic(), 2, '.', ''), '0'), '.') . '% of basic pay.',
            'legal_total' => 'The legal limit: all deductions together may not be more than two-thirds of gross pay.',
            default => 'The legal limit: a company loan may not be more than half of the pay left after the other deductions.',
        };
    }

    /** The share of basic pay the company rule allows, as text ("two-thirds" or the percent HR set). */
    public static function shareText(): string
    {
        $percent = SalaryAdvanceSetting::deductionPercent();

        return $percent === null ? 'two-thirds' : rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.') . '%';
    }
}
