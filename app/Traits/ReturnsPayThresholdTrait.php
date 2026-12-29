<?php

namespace App\Traits;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles updating pay percentage and payable status for rent lines.
 * 
 * The 85% threshold logic:
 * - Each unit is judged on its own rent: a tenant with two units can be payable on one and withheld on the other
 * - "Earlier" is by the month billed (not the due date), and an invoice that charged nothing is passed over
 * - If tenant paid >= 85% of their latest earlier rent invoice (open, partly paid or cleared), they are payable (status 1);
 *   the figure is not rounded up, so 84.995% is below
 * - If the tenant has no previous invoice on the unit (new there), they are payable (status 2)
 * - If previous invoice paid < 85%, they are NOT payable (status 0) and net_amount = 0
 */
trait ReturnsPayThresholdTrait
{
    /**
     * Update pay_percentage, payable_status, and net_amount for rent lines.
     * Non-payable tenants get net_amount = 0 (their rent is withheld). A payable line keeps the amount it was built with
     * (the invoice, less what a later return already passed on), so run this once, right after the lines are inserted.
     *
     * @param string $returnPeriod YYYYMM format
     * @param string $monthStart First day of return month (YYYY-MM-DD)
     * @param string $prevMonthStart First day of previous month (YYYY-MM-DD)
     * @param int|null $propertyId Optional: Update for single property only
     * @return void
     */
    protected function updatePayThresholds(
        string $returnPeriod,
        string $monthStart,
        string $prevMonthStart,
        ?int $propertyId = null,
        ?array $onlyCodes = null
    ): void {
        $propertyFilter = $propertyId ? "AND rc2.property_id = ?" : "";

        // The rule looks at the tenant's earlier RENT invoices for the unit only: an unpaid deposit or service charge must not hold
        // back the rent. Legacy invoices have no item_type_id, so the item is matched by its stored name as well.
        // Open, partly paid and cleared invoices all count, so a tenant who paid 10% last month does not drop out of the
        // check (a partly paid invoice is status 8) and a fully paid one reads as 100%.
        $liveStatuses = \App\Services\InvoiceBillingService::RETURNABLE_STATUSES;
        $rentItemId = "(SELECT id FROM sys_set_invoiceable_items WHERE billing_code = '0024')";
        $rentOlder = \App\Services\InvoiceBillingService::sameItemCondition('older', $rentItemId, "'RENT'");
        $rentPrev = \App\Services\InvoiceBillingService::sameItemCondition('pi2', $rentItemId, "'RENT'");
        // Each unit is judged on its own rent. An old invoice that names no unit still counts for its tenant.
        $unitOlder = "(older.unit_id = rc2.unit_id OR older.unit_id IS NULL OR rc2.unit_id IS NULL)";
        $unitPrev = "(pi2.unit_id = rc2.unit_id OR pi2.unit_id IS NULL OR rc2.unit_id IS NULL)";
        $paid = "(pi.total_amount - pi.current_balance)";
        $enough = "{$paid} >= pi.total_amount * 0.85";
        // Shown as 84.99 at most when short of 85%, so the figure on a withheld line never reads 85
        $percent = "CASE WHEN {$enough} THEN ROUND({$paid} / pi.total_amount * 100, 2) WHEN NOT ({$enough}) THEN LEAST(ROUND({$paid} / pi.total_amount * 100, 2), 84.99) END";

        $bindings = [
            $monthStart,
            $monthStart,
            $monthStart,
            $monthStart,
            $returnPeriod,
        ];

        if ($propertyId) {
            $bindings[] = $propertyId;
        }
        $codeFilter = '';
        if ($onlyCodes !== null) {
            if (!$onlyCodes) return;
            $codeFilter = 'AND rc2.invoice_id IS NOT NULL AND rc2.return_code IN (' . implode(',', array_fill(0, count($onlyCodes), '?')) . ')';
            array_push($bindings, ...$onlyCodes);
        }

        // An approved override (Approval Setup > Threshold Override) replaces the 85% decision of its rent line, in either
        // direction. The line keeps the real percentage; the reason on the line says it was overridden.
        $hasOverrides = \Illuminate\Support\Facades\Schema::hasTable('cb_returns_threshold_overrides');
        // Read the open overrides before the UPDATE, so only the ones it can have used are marked as applied afterwards.
        $usedOverrideIds = $hasOverrides
            ? DB::table('cb_returns_threshold_overrides')->whereNull('reversed_at')->whereNull('applied_at')
                ->where('return_period', (int) $returnPeriod)->when($propertyId, fn ($query) => $query->where('property_id', $propertyId))
                ->pluck('id')->all()
            : [];
        $overrideJoin = $hasOverrides
            ? "LEFT JOIN cb_returns_threshold_overrides ov ON ov.invoice_id = rc2.invoice_id AND ov.return_period = rc2.return_period AND ov.reversed_at IS NULL"
            : "";
        $overrideDirection = $hasOverrides ? "ov.direction" : "NULL";
        $overrideReason = $hasOverrides
            ? "LEFT('Override - ' || CASE WHEN ov.direction = 'release' THEN 'paid below 85%' ELSE 'held back' END || ': ' || ov.reason, 255)"
            : "NULL";
        $overridePay = $hasOverrides
            ? "WHEN ov.direction = 'release' THEN 1 WHEN ov.direction = 'withhold' THEN 0"
            : "";

        DB::statement("
            UPDATE cb_returns_clients rc
            SET pay_percentage = sub.pct,
                current_balance = sub.prev_balance,
                total_amount = sub.prev_total,
                threshold_percentage = sub.pct_num,
                payable_status_reason = CASE WHEN sub.override_direction IS NOT NULL THEN sub.override_reason ELSE rc.payable_status_reason END,
                payable_status = sub.pay_status,
                net_amount = CASE WHEN sub.pay_status IN (1, 2, 3) THEN rc.net_amount ELSE 0 END,
                commission_amount = CASE WHEN sub.pay_status IN (1, 2, 3) THEN rc.commission_amount ELSE 0 END,
                vat_amount = CASE WHEN sub.pay_status IN (1, 2, 3) THEN rc.vat_amount ELSE 0 END
            FROM (
                SELECT
                    rc2.id AS rc_id,
                    COALESCE(pi.current_balance, 0) AS prev_balance,
                    COALESCE(pi.total_amount, 0) AS prev_total,
                    CASE
                        WHEN pi.id IS NOT NULL THEN
                            CASE
                                WHEN pi.total_amount > 0 AND pi.current_balance <= 0 THEN 100.00
                                WHEN pi.total_amount > 0 AND pi.current_balance >= pi.total_amount THEN 0.00
                                WHEN pi.total_amount > 0 THEN {$percent}
                                ELSE 0.00
                            END
                        WHEN NOT EXISTS (
                            SELECT 1 FROM sys_pm_debtors_invoices older
                            WHERE older.tenant_id = rc2.tenant_id AND {$unitOlder}
                              AND older.returns_period::date < ?::date
                              AND older.total_amount > 0
                              AND older.current_status_id IN ({$liveStatuses})
                              AND older.debtor_type_id = '2'
                              AND {$rentOlder}
                        ) THEN 100.00
                        ELSE 0.00
                    END AS pct_num,
                    CASE
                        WHEN pi.id IS NOT NULL THEN
                            CASE
                                WHEN pi.total_amount > 0 AND pi.current_balance <= 0 THEN '100'
                                WHEN pi.total_amount > 0 AND pi.current_balance >= pi.total_amount THEN '0'
                                WHEN pi.total_amount > 0 THEN ({$percent})::text
                                ELSE '0'
                            END
                        WHEN NOT EXISTS (
                            SELECT 1 FROM sys_pm_debtors_invoices older
                            WHERE older.tenant_id = rc2.tenant_id AND {$unitOlder}
                              AND older.returns_period::date < ?::date
                              AND older.total_amount > 0
                              AND older.current_status_id IN ({$liveStatuses})
                              AND older.debtor_type_id = '2'
                              AND {$rentOlder}
                        ) THEN '100'
                        ELSE '0'
                    END AS pct,
                    {$overrideDirection} AS override_direction,
                    {$overrideReason} AS override_reason,
                    CASE
                        {$overridePay}
                        WHEN pi.id IS NOT NULL AND (
                            (pi.total_amount > 0 AND pi.current_balance <= 0)
                            OR (pi.total_amount > 0 AND {$enough})
                        ) THEN 1
                        WHEN pi.id IS NULL AND NOT EXISTS (
                            SELECT 1 FROM sys_pm_debtors_invoices older
                            WHERE older.tenant_id = rc2.tenant_id AND {$unitOlder}
                              AND older.returns_period::date < ?::date
                              AND older.total_amount > 0
                              AND older.current_status_id IN ({$liveStatuses})
                              AND older.debtor_type_id = '2'
                              AND {$rentOlder}
                        ) THEN 1
                        ELSE 0
                    END AS pay_status
                FROM cb_returns_clients rc2
                LEFT JOIN LATERAL (
                    SELECT pi2.id, pi2.current_balance, pi2.total_amount
                    FROM sys_pm_debtors_invoices pi2
                    WHERE pi2.tenant_id = rc2.tenant_id AND {$unitPrev}
                      AND pi2.returns_period::date < ?::date
                      AND pi2.total_amount > 0
                      AND pi2.current_status_id IN ({$liveStatuses})
                      AND pi2.debtor_type_id = '2'
                      AND {$rentPrev}
                    ORDER BY pi2.returns_period::date DESC, pi2.date_due DESC, pi2.id DESC LIMIT 1
                ) pi ON true
                {$overrideJoin}
                WHERE rc2.return_period = ?
                  AND rc2.entry_type = 'RENT CURRENT'
                  {$propertyFilter}
                  {$codeFilter}
            ) sub
            WHERE rc.id = sub.rc_id
        ", $bindings);

        // Generation has now read the approved overrides of this property and period: the draft carries them.
        if ($usedOverrideIds) {
            DB::table('cb_returns_threshold_overrides')->whereIn('id', $usedOverrideIds)->whereNull('reversed_at')->whereNull('applied_at')
                ->update(['applied_at' => now()]);
        }

        Log::info("ReturnsPayThresholdTrait: Updated pay percentages", [
            'period' => $returnPeriod,
            'property_id' => $propertyId
        ]);
    }

    /**
     * Get threshold statistics for a return period.
     *
     * @param string $returnPeriod YYYYMM format
     * @return object Contains payable_count, non_payable_count, payable_amount, non_payable_amount
     */
    protected function getThresholdStats(string $returnPeriod): object
    {
        return DB::selectOne("
            SELECT
                COUNT(CASE WHEN payable_status IN (1, 2, 3) THEN 1 END) as payable_count,
                COUNT(CASE WHEN payable_status = 0 OR payable_status IS NULL THEN 1 END) as non_payable_count,
                SUM(CASE WHEN payable_status IN (1, 2, 3) THEN net_amount ELSE 0 END) as payable_amount,
                SUM(CASE WHEN payable_status = 0 OR payable_status IS NULL THEN amount_payable_landlord ELSE 0 END) as non_payable_amount
            FROM cb_returns_clients
            WHERE return_period = ?
              AND entry_type = 'RENT CURRENT'
        ", [$returnPeriod]);
    }
}
