<?php

namespace App\Services;

use App\Http\Controllers\PayrollController;
use App\Models\PayrollPeriod;

/**
 * What one staff member's pay for a month looks like before any Akiba amount, so the upload preview can say whether the Akiba amount
 * would take them over the legal limit on deductions. It uses the same calculation payroll uses, so the preview and the payroll agree.
 */
class AkibaLimitEstimate
{
    /**
     * @return array{gross: float, other_total: float}|null  other_total is every deduction except Akiba (tax, statutory items, contract items,
     *         HELB, scheduled deductions); null when the staff member has no contract to pay in that month
     */
    public function forStaff(int $staffId, PayrollPeriod $period): ?array
    {
        return app(PayrollController::class)->estimateForLimits($staffId, $period);
    }
}
