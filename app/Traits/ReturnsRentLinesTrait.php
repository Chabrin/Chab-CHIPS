<?php

namespace App\Traits;

use App\Services\InvoiceBillingService;
use App\Services\ReturnTenantExitSnapshotService;
use App\Services\UtilityReturnsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles inserting rent lines into cb_returns_clients from approved invoices.
 * 
 * This trait extracts CR lines from sys_pm_debtors_invoices. A rent invoice becomes a RENT CURRENT line with
 * commission_amount and vat_amount worked out from the SLA. Every other invoice (deposit, service charge, water,
 * electricity ...) becomes its own line, named after the item, with no commission or VAT, as in the legacy returns;
 * it is only passed on for what the tenant has actually paid, and a deposit the company holds is left out. The exception
 * is an item set to Advance Payable in the invoiceable items: it is passed on at its full amount, paid or not.
 * Migrated service charges follow that setting in their original month's main return, less matching historical
 * service-charge lines, including older lines without an invoice link. They are never swept into later months.
 *
 * Rent is read from open, partly paid and cleared invoices (statuses 1, 8, 9) of the return month. Money that comes in
 * after the month's return is passed on in a later run: the line is what is collected now less what earlier return
 * lines already passed on for that invoice, so nothing goes out twice. For a bill that is a line named after the bill;
 * for rent of an earlier month it is a RENT ARREARS line, paid as collected with commission and VAT at the SLA rate on
 * the amount, except that once the tenant has paid 85% or more of that month's rent the whole month is paid (the rest
 * is not paid again when it comes in). This applies only to invoices raised in this app (created_by is
 * set) that already appeared in an earlier return, rent that is on no return although its month's main return is
 * already approved (it was raised or restored too late for it), or explicitly marked historical rent created after its
 * billing month (including a property newly acquired after that month). The migrated legacy invoices have no created_by: the old system
 * returned their late money in lines that do not point back at the invoice (79% of the legacy invoices that look
 * unreturned have such a RENT ARREARS line for the same tenant, unit and month), so paying them again would double pay.
 *
 * The month's own rent (RENT CURRENT) is the whole invoice, less what a later month's return already passed on for it:
 * a return made again after a later one had carried its rent as arrears must not pay that rent a second time. Only later
 * months count: an earlier return cannot hold this month's invoice, and old return lines can share its invoice number.
 *
 * A mini return (sequence 2 or more) uses the same rules but takes only that late money, for invoices of the return
 * month or earlier, counting every line already passed on, the month's main return included.
 *
 * For a client set to "separate return" the utility lines (anything that is not rent, rent arrears or a deposit) go on a
 * utility return: the code is RU instead of R (RU1 the main utility return, RU2 to RU9 utility minis). One pass numbers
 * both returns, so an invoice is on exactly one of them.
 */
trait ReturnsRentLinesTrait
{
    /** Only an explicitly raised prior-month rent invoice is eligible without a preceding return line. */
    private function historicalRentSql(string $isRent): string
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('sys_pm_debtors_invoices', 'is_arrear_id')) return 'FALSE';
        return "({$isRent} AND i.created_by IS NOT NULL AND COALESCE(i.is_arrear_id::text, '') = 'Yes'
            AND COALESCE(i.returns_period::date < date_trunc('month', i.date_time::timestamp)::date, FALSE))";
    }

    /**
     * Rent on no return although its month's main return is approved or paid, so no run of that month can take it. Not
     * when the landlord was already sent rent for that unit and month: a second invoice for the same rent must not pay twice.
     */
    private function missedApprovedReturnSql(string $isRent): string
    {
        $invoiceMonth = "TO_CHAR(i.returns_period::date, 'YYYYMM')";

        return "({$isRent} AND prev.lines = 0
            AND EXISTS (SELECT 1 FROM cb_returns_summary ms WHERE ms.property_code = p.reference_number
                AND ms.return_period::text = {$invoiceMonth} AND ms.return_code LIKE 'R1%' AND (ms.approved_status = 1 OR ms.paid_status = 1))
            AND NOT EXISTS (SELECT 1 FROM cb_returns_clients ml WHERE ml.unit_id = i.unit_id AND ml.tenant_id = i.tenant_id
                AND ml.return_period::text = {$invoiceMonth} AND ml.dr_cr = 'CR' AND UPPER(TRIM(COALESCE(ml.entry_description, ''))) = 'RENT'))";
    }

    /** A later receipt must not leak into an earlier return when processing a historical invoice. */
    private function historicalRentCollectedSql(string $month, string $collected): string
    {
        return "GREATEST({$collected} - COALESCE((SELECT SUM(a.amount_allocated) FROM sys_pm_tenants_payments_invoices a
            WHERE a.invoice_id = i.id AND COALESCE(a.trans_date_time, a.date_time)::date >= ({$month} + INTERVAL '1 month')::date), 0), 0)";
    }

    /** Dated water allocations, capped to the invoice; fixed and advance policies are due in full. */
    private function managedWaterOwedSql(string $month): string
    {
        $waterCollected = "LEAST(i.total_amount, GREATEST(COALESCE((SELECT SUM(a.amount_allocated)
            FROM sys_pm_tenants_payments_invoices a WHERE a.invoice_id = i.id
            AND COALESCE(a.trans_date_time, a.date_time)::date < ({$month} + INTERVAL '1 month')::date), 0), 0))";
        $waterAdvance = $this->managedWaterAdvanceSql();
        // Collection-based water is released only from two consumption months back or older.
        // Keep earlier payments on newer bills until their eligible return, using the recorded water period.
        return "CASE WHEN {$waterAdvance} THEN i.total_amount
            WHEN i.water_bill_period::date < ({$month} - INTERVAL '1 month')::date THEN {$waterCollected}
            ELSE 0 END";
    }

    private function managedWaterAdvanceSql(): string
    {
        // Old fixed invoices may have a full-collection snapshot. Apply the corrected advance rule without rewriting history.
        $waterAdvance = "(i.water_payment_rule = 'advance')";
        if (\Illuminate\Support\Facades\Schema::hasTable('property_water_billing_policies')) {
            $waterAdvance = "({$waterAdvance} OR EXISTS (SELECT 1 FROM property_water_billing_policies wp
                WHERE wp.id = i.water_policy_id AND wp.mode = 'fixed'))";
        }
        return $waterAdvance;
    }

    /**
     * Insert rent lines from approved invoices into cb_returns_clients.
     *
     * @param string $returnPeriod YYYYMM format
     * @param string $monthStart First day of return month (YYYY-MM-01)
     * @param string $transactionDate Display date for transaction (DD-Mon-YYYY)
     * @param int $baseReturnId Starting return_id for DENSE_RANK
     * @param int $generatedBy User ID who generated the returns
     * @param string $monthName Month name for narration
     * @param int $returnYear Year for narration
     * @param int|null $propertyId Optional: Generate for single property only
     * @param int $sequence 1 for the main return, 2 to 9 for a mini return (the digit after the R of the return code)
     * @return int Number of lines inserted
     */
    protected function insertRentLines(string $returnPeriod, string $monthStart, string $transactionDate, int $baseReturnId, int $generatedBy, string $monthName, int $returnYear, ?int $propertyId = null, int $sequence = 1, ?array $onlyCodes = null): int {
        if (!preg_match('/^\d{4}-\d{2}-01$/', $monthStart)) {
            throw new \InvalidArgumentException("The return month must be the first day of a month (YYYY-MM-01), got {$monthStart}.");
        }
        if ($sequence < 1 || $sequence > 9) {
            throw new \InvalidArgumentException("A return code has one digit for its sequence, got {$sequence}.");
        }

        $isMini = $sequence > 1;
        $month = "DATE '{$monthStart}'";
        $propertyFilter = $propertyId ? "AND i.property_id = ?" : "";

        // The item of an invoice: its catalog name, or for legacy invoices (no item_type_id) the name stored on the
        // invoice, or the narration prefix when that is blank ("Service Charge FOR August 2026").
        $hasWaterPolicy = \Illuminate\Support\Facades\Schema::hasColumn('sys_pm_debtors_invoices', 'water_payment_rule');
        $itemName = "LEFT(COALESCE(it.item_name, NULLIF(i.return_type_id, ''), split_part(i.narration, ' FOR ', 1)), 80)";
        if ($hasWaterPolicy) $itemName = "(CASE WHEN i.water_payment_rule IS NOT NULL THEN 'Water Bill' ELSE {$itemName} END)";
        $isRent = "(UPPER({$itemName}) = 'RENT')";
        $historicalRent = $this->historicalRentSql($isRent);
        $createdByMonthEnd = $historicalRent !== 'FALSE' ? "(i.date_time::date < ({$month} + INTERVAL '1 month')::date)" : 'TRUE';
        // Rent of the return month is a RENT CURRENT line; rent of an earlier month that comes in late is RENT ARREARS.
        // A mini return has no current-month rent line, everything it carries is late money.
        $isCurrent = $isMini ? "FALSE" : "(i.returns_period::date = {$month})";
        $rentCurrent = "({$isRent} AND {$isCurrent})";
        $rentArrears = "({$isRent} AND NOT {$isCurrent})";
        // What the tenant has paid of an invoice (never more than the invoice), less what earlier returns already passed
        // on for it: only the difference is passed to the landlord now, so money that comes in late goes out once.
        $collected = "LEAST(i.total_amount, GREATEST(i.total_amount - COALESCE(i.current_balance, i.total_amount), 0))";
        if ($historicalRent !== 'FALSE') {
            $historicalCollected = $this->historicalRentCollectedSql($month, $collected);
            $collected = "CASE WHEN {$historicalRent} THEN {$historicalCollected} ELSE {$collected} END";
        }
        // Migrated service-charge invoices name the item in the narration instead of item_type_id.
        // Use the catalogue setting only when it identifies one unambiguous service-charge item.
        $serviceNames = ['SERVICE CHARGE', 'SERVICE CHARGES'];
        $serviceItems = DB::table('sys_set_invoiceable_items')
            ->whereRaw('UPPER(TRIM(item_name)) IN (?, ?)', $serviceNames)->get(['advance_payable']);
        $legacyDefaultAdvance = $serviceItems->count() === 1 && $serviceItems->first()->advance_payable === 'Yes' ? 'TRUE' : 'FALSE';
        $isService = "UPPER(TRIM({$itemName})) IN ('SERVICE CHARGE', 'SERVICE CHARGES')";
        $legacyService = "(i.created_by IS NULL AND {$isService})";
        // Legacy bills are eligible in their own main return only. Never sweep old migrated bills into later runs.
        $legacyAdvance = $isMini ? 'FALSE' : "({$legacyService} AND i.returns_period::date = {$month}
            AND CASE WHEN i.item_type_id IS NULL THEN {$legacyDefaultAdvance} ELSE COALESCE(it.advance_payable, 'No') = 'Yes' END)";
        if (! $isMini) {
            $duplicate = DB::table('sys_pm_debtors_invoices as i')
                ->leftJoin('sys_set_invoiceable_items as it', 'it.id', '=', 'i.item_type_id')
                ->whereRaw($legacyAdvance)->where('i.total_amount', '>', 0)
                ->where('i.debtor_type_id', '2')->whereIn('i.current_status_id', [1, 8, 9])
                ->whereNotNull('i.property_id')->whereNotNull('i.unit_id')->whereNotNull('i.tenant_id')->whereNotNull('i.lease_id')
                ->when($propertyId, fn ($query) => $query->where('i.property_id', $propertyId))
                ->select('i.property_id', 'i.unit_id', 'i.tenant_id')
                ->groupBy('i.property_id', 'i.unit_id', 'i.tenant_id')->havingRaw('COUNT(*) > 1')->first();
            if ($duplicate) {
                throw new \RuntimeException("Duplicate legacy service-charge invoices for property {$duplicate->property_id}, unit {$duplicate->unit_id}, tenant {$duplicate->tenant_id}. Reconcile them before generating this month's return.");
            }
        }
        // Advance payable means the full invoice is due to the landlord before collection.
        $managedWater = $hasWaterPolicy ? "(i.water_payment_rule IS NOT NULL AND {$isRent} = FALSE)" : "FALSE";
        $waterOwed = $hasWaterPolicy ? $this->managedWaterOwedSql($month) : '0';
        $advance = "((NOT {$isRent} AND i.created_by IS NOT NULL AND COALESCE(it.advance_payable, 'No') = 'Yes') OR {$legacyAdvance})";
        // Late rent is paid as collected, but once 85% or more of the month is paid the whole month is due to the landlord
        $arrearsInFull = "({$rentArrears} AND i.total_amount > 0 AND {$collected} >= i.total_amount * 0.85)";
        $owed = $hasWaterPolicy
            ? "CASE WHEN {$managedWater} THEN {$waterOwed} WHEN {$advance} OR {$arrearsInFull} THEN i.total_amount ELSE {$collected} END"
            : "CASE WHEN {$advance} OR {$arrearsInFull} THEN i.total_amount ELSE {$collected} END";
        $payable = "GREATEST({$owed} - CASE WHEN {$legacyAdvance} THEN legacy_prev.returned ELSE prev.returned END, 0)";

        // A main return takes this month's invoices (rent and bills), plus invoices of earlier months that were raised
        // in this app, already appeared in an earlier return and have been paid further since. A mini return takes only
        // that late money, from the return month and before. An unlinked old invoice is left alone unless staff
        // explicitly created it as historical rent; an imported legacy invoice must never be swept twice.
        $missedRent = $this->missedApprovedReturnSql($isRent);
        $sweep = ($isMini ? "i.returns_period::date <= {$month}" : "i.returns_period::date < {$month}") . " AND i.created_by IS NOT NULL AND (prev.lines > 0 OR {$historicalRent} OR {$missedRent}) AND (NOT {$historicalRent} OR {$createdByMonthEnd}) AND {$payable} > 0";
        // Managed water collections may be passed on in any later return, including partial payments and minis.
        $waterSweep = "({$managedWater} AND " . ($isMini ? "i.returns_period::date <= {$month}" : "i.returns_period::date < {$month}") . " AND {$payable} > 0)";
        $sweep = "(({$sweep}) OR {$waterSweep})";
        $wanted = $isMini ? "({$sweep})" : "((i.returns_period::date = {$month} AND NOT {$historicalRent}) OR ({$sweep}))";
        // The same limit on the invoice alone, so the look-up of earlier returns runs only for invoices with money paid
        $paidSome = "i.created_by IS NOT NULL AND i.total_amount > COALESCE(i.current_balance, i.total_amount)";
        $paidSome = "({$paidSome} OR {$managedWater})";
        $prefilter = $isMini
            ? "i.returns_period::date <= {$month} AND {$paidSome}"
            : "(i.returns_period::date = {$month} OR (i.returns_period::date < {$month} AND {$paidSome}))";

        $eligiblePeriod = ReturnTenantExitSnapshotService::eligiblePeriodSql($itemName);
        $invoiceWhere = "
            i.debtor_type_id = '2'
            AND i.current_status_id IN (" . InvoiceBillingService::RETURNABLE_STATUSES . ")
            AND i.property_id IS NOT NULL
            AND i.unit_id IS NOT NULL
            AND i.lease_id IS NOT NULL
            AND i.tenant_id IS NOT NULL
            AND NOT EXISTS (SELECT 1 FROM sys_pm_deposits dep WHERE dep.invoice_id = i.id::text AND dep.held_by = 'Company')
            AND {$prefilter}
            AND {$wanted}
            AND (NOT {$managedWater} OR {$payable} > 0)
            AND {$eligiblePeriod}
            {$propertyFilter}
        ";
        // Commission is worked out on the rent after its inclusive VAT, as on the invoice (rent of a VAT-able unit), and only
        // on the part passed on now: for RENT CURRENT the whole invoice unless a later return already passed some on.
        $currentDue = "GREATEST(i.total_amount - prev.later, 0)";
        $commissionOn = function (string $amount): string {
            $rate = InvoiceBillingService::VAT_RATE;

            return "ROUND(({$amount} - CASE WHEN u.vat_able = 'Yes' THEN ROUND({$amount} * {$rate} / (100 + {$rate}), 2) ELSE 0 END) * COALESCE(s.commission_percentage, 0) / 100, 2)";
        };
        $commissionCurrent = $commissionOn($currentDue);
        $commissionLate = $commissionOn($payable);
        $commission = "CASE WHEN {$rentCurrent} THEN {$commissionCurrent} ELSE {$commissionLate} END";

        // The look-up of earlier lines: a main return leaves out its own period (regeneration replaces those lines); a
        // mini return counts them all, the main return of the month included.
        $previousPeriod = $isMini ? "" : "AND (pl.return_period <> ?::integer OR (({$managedWater} OR {$historicalRent}) AND pl.return_code NOT LIKE 'R1%' AND pl.return_code NOT LIKE 'RU1%'))";
        $agreementJoin = "LEFT JOIN (
                SELECT DISTINCT ON (property_id) * FROM sys_pm_service_agreements
                ORDER BY property_id, date_start DESC NULLS LAST, id DESC
            ) s ON s.property_id = i.property_id";
        $owner = 's.client_d';
        if (\Illuminate\Support\Facades\Schema::hasTable('property_ownership_transfers')) {
            $agreementJoin = 'LEFT JOIN sys_pm_service_agreements s ON s.id = ' . \App\Services\PropertyOwnershipResolver::returnAgreementSql($month);
            // Only a completed handover supplies a missing SLA owner. Otherwise keep main's UNKNOWN-owner behaviour.
            $owner = "COALESCE(s.client_d, (SELECT ot.from_client_id FROM property_ownership_transfers ot WHERE ot.status = 'completed' AND ot.old_sla_id = s.id ORDER BY ot.effective_date LIMIT 1))";
        }
        $invoiceJoins = "
            FROM sys_pm_debtors_invoices i
            LEFT JOIN sys_set_invoiceable_items it ON it.id = i.item_type_id
            JOIN sys_pm_properties p ON p.id = i.property_id
            JOIN sys_pm_units u ON u.id = i.unit_id
            JOIN cb_tenant_records t ON t.id = i.tenant_id
            LEFT JOIN LATERAL (
                SELECT COALESCE(SUM(pl.net_amount), 0) AS returned, COUNT(*) AS lines,
                    COALESCE(SUM(pl.net_amount) FILTER (WHERE pl.return_period > TO_CHAR({$month}, 'YYYYMM')::integer), 0) AS later
                FROM cb_returns_clients pl
                WHERE pl.invoice_id = i.id AND pl.dr_cr = 'CR' {$previousPeriod}
            ) prev ON true
            LEFT JOIN LATERAL (
                SELECT COALESCE(SUM(pl.net_amount), 0) AS returned
                FROM cb_returns_clients pl
                WHERE {$legacyAdvance}
                  AND pl.property_id = i.property_id AND pl.unit_id = i.unit_id AND pl.tenant_id = i.tenant_id
                  AND pl.dr_cr = 'CR'
                  AND (UPPER(TRIM(COALESCE(pl.entry_type, ''))) IN ('SERVICE CHARGE', 'SERVICE CHARGES')
                    OR UPPER(TRIM(COALESCE(pl.entry_description, ''))) IN ('SERVICE CHARGE', 'SERVICE CHARGES'))
                  AND (pl.invoice_id = i.id
                    OR NULLIF(pl.transaction_ref, '') = NULLIF(i.reference_number, '')
                    OR pl.return_period = TO_CHAR(i.returns_period::date, 'YYYYMM')::integer)
            ) legacy_prev ON true
            {$agreementJoin}
            LEFT JOIN sys_pm_clients c ON c.id = {$owner}
            LEFT JOIN sys_pm_clients pcl ON pcl.id = p.client_id
        ";

        // A client who wants a separate utility return (sys_pm_clients.utility_returns) has the utilities of their properties
        // on a return of their own: the code is RU instead of R, so the two returns of a property and month never share
        // a code. Everyone else is on the R return, as always.
        // A property whose agreement has no client (landlord UNKNOWN) cannot be approved anyway, so it is not split.
        $utilityLine = "(c.id IS NOT NULL AND COALESCE(pcl.utility_returns, 'with_rent') = '" . UtilityReturnsService::SEPARATE_RETURN . "' AND " . UtilityReturnsService::utilityItemSql($itemName) . ")";
        $returnCode = "CASE WHEN {$utilityLine} THEN 'RU{$sequence}' ELSE 'R{$sequence}' END || ? || COALESCE(c.reference_number, 'UNKNOWN') || p.reference_number";

        // Frozen on the line, so a statement printed later does not change when the unit's VAT flag does: whether the
        // rent of the line has VAT inside it, and the unit's place on the statement (its last position in an earlier return).
        $vatable = "CASE WHEN {$isRent} AND u.vat_able = 'Yes' THEN 'Yes' ELSE 'No' END";
        // One pass over the earlier lines (limited to the property when generating for one) takes the last position of each
        // unit; a look-up per invoice line was several times slower on a busy month.
        $positionScope = $propertyId ? 'AND property_id = ' . (int) $propertyId : '';
        $roomPositions = "LEFT JOIN (SELECT DISTINCT ON (unit_id) unit_id, unit_seq_id FROM cb_returns_clients WHERE unit_seq_id IS NOT NULL {$positionScope} ORDER BY unit_id, return_period DESC, id DESC) seq ON seq.unit_id = i.unit_id";
        $roomPosition = "seq.unit_seq_id";
        $notApproved = "
            AND NOT EXISTS (
                SELECT 1 FROM cb_returns_summary rs
                WHERE rs.return_code = {$returnCode}
                  AND (rs.approved_status = 1 OR rs.paid_status = 1)
            )
        ";

        // Placeholders in the order they appear: return code, period, transaction date, return id, user, the period the
        // look-up leaves out (main only), property, return code of the approved check
        $bindings = [$returnPeriod, $returnPeriod, $transactionDate, $baseReturnId, $generatedBy];
        if (!$isMini) {
            $bindings[] = $returnPeriod;
        }
        if ($propertyId) {
            $bindings[] = $propertyId;
        }
        $bindings[] = $returnPeriod;
        // Automatic refresh has existing summaries only; never create another owner's return or a missing utility twin.
        if ($onlyCodes !== null) {
            if (!$onlyCodes) return 0;
            $notApproved .= ' AND (' . $returnCode . ') IN (' . implode(',', array_fill(0, count($onlyCodes), '?')) . ')';
            $bindings[] = $returnPeriod;
            array_push($bindings, ...$onlyCodes);
        }

        // Scenario 1: the normal water month is exactly two months before the return.
        // Classify by consumption month, not the invoice date or whether this is a main or mini return.
        // Preserve existing advance/fixed classifications.
        $waterArrears = 'FALSE';
        if ($hasWaterPolicy) {
            $waterAdvance = $this->managedWaterAdvanceSql();
            $advanceArrears = $isMini ? 'TRUE' : "i.returns_period::date < {$month}";
            $waterArrears = "({$managedWater} AND CASE WHEN {$waterAdvance} THEN {$advanceArrears}
                ELSE i.water_bill_period::date < ({$month} - INTERVAL '2 months')::date END)";
        }
        $waterNarration = $hasWaterPolicy
            ? "WHEN {$managedWater} THEN 'Water Bill' || CASE WHEN {$waterArrears} THEN ' Arrears' ELSE '' END || ' for ' || TRIM(TO_CHAR(COALESCE(i.water_bill_period, i.returns_period)::date, 'FMMonth YYYY')) || ' (invoiced ' || TRIM(TO_CHAR(i.returns_period::date, 'FMMonth YYYY')) || ')'"
            : '';
        $rentInserted = DB::affectingStatement("
            INSERT INTO cb_returns_clients (
                return_code, return_period, transaction_number, transaction_date,
                entry_description, entry_type, dr_cr,
                property_code, unit_code, tenant_name,
                net_amount, amount_payable_landlord,
                vat_amount, commission_amount,
                property_id, client_id, zone_id, field_officer_id,
                zone_supervisor_id, zone_manager_id, unit_id, tenant_id,
                return_id, invoice_id, narration, transaction_ref,
                is_commissionable, payable_status, transaction_source, server_time, user_id,
                is_vatable, unit_seq_id
            )
            SELECT
                {$returnCode},
                ?::integer,
                '',
                ?,
                CASE WHEN {$isRent} THEN 'RENT' ELSE {$itemName} END,
                CASE WHEN {$rentCurrent} THEN 'RENT CURRENT' WHEN {$rentArrears} THEN 'RENT ARREARS' WHEN {$waterArrears} THEN 'WATER BILL ARREARS' ELSE {$itemName} END,
                'CR',
                p.reference_number,
                u.unit_code,
                t.names,
                CASE WHEN {$rentCurrent} THEN {$currentDue} ELSE {$payable} END,
                CASE WHEN {$managedWater} THEN {$payable} ELSE i.total_amount END,
                CASE WHEN {$isRent} THEN ROUND(({$commission}) * COALESCE(s.vat_per, 16) / 100, 2) ELSE 0 END,
                CASE WHEN {$isRent} THEN {$commission} ELSE 0 END,
                i.property_id,
                COALESCE({$owner}, 0),
                i.zone_id,
                i.field_officer_id,
                i.zone_supervisor_id,
                i.zone_manager_id,
                i.unit_id,
                i.tenant_id,
                ? + DENSE_RANK() OVER (ORDER BY i.property_id, c.id, CASE WHEN {$utilityLine} THEN 1 ELSE 0 END) - 1,
                i.id,
                CASE
                    {$waterNarration}
                    WHEN {$rentCurrent} THEN 'Rent for {$monthName} {$returnYear}'
                    WHEN {$rentArrears} THEN 'Rent for ' || TRIM(TO_CHAR(i.returns_period::date, 'FMMonth YYYY'))
                    ELSE {$itemName} || ' for ' || TRIM(TO_CHAR(i.returns_period::date, 'FMMonth YYYY'))
                END,
                i.reference_number,
                CASE WHEN {$isRent} THEN 'Yes' ELSE 'No' END,
                CASE WHEN {$rentCurrent} THEN NULL WHEN {$payable} > 0 THEN 1 ELSE 0 END,
                CASE WHEN {$rentArrears} THEN 'TENANT ACCOUNT' END,
                NOW(),
                ?,
                {$vatable},
                {$roomPosition}
            {$invoiceJoins}
            {$roomPositions}
            WHERE {$invoiceWhere}
            {$notApproved}
        ", $bindings);

        Log::info("ReturnsRentLinesTrait: Rent lines inserted", [
            'count' => $rentInserted,
            'property_id' => $propertyId,
            'sequence' => $sequence,
        ]);

        return $rentInserted;
    }

    /**
     * Count approved invoices available for return generation.
     *
     * @param string $monthStart First day of return month (YYYY-MM-DD)
     * @param int|null $propertyId Optional: Count for single property only
     * @return int
     */
    protected function countApprovedInvoices(string $monthStart, ?int $propertyId = null): int
    {
        if (!preg_match('/^\d{4}-\d{2}-01$/', $monthStart)) throw new \InvalidArgumentException('Invalid return month.');
        $month = "DATE '{$monthStart}'";
        $propertyFilter = $propertyId ? "AND i.property_id = ?" : "";

        $bindings = [$monthStart];
        if ($propertyId) {
            $bindings[] = $propertyId;
        }

        $itemName = "COALESCE(it.item_name, NULLIF(i.return_type_id, ''), split_part(i.narration, ' FOR ', 1))";
        $hasWaterPolicy = \Illuminate\Support\Facades\Schema::hasColumn('sys_pm_debtors_invoices', 'water_payment_rule');
        if ($hasWaterPolicy) $itemName = "(CASE WHEN i.water_payment_rule IS NOT NULL THEN 'Water Bill' ELSE {$itemName} END)";
        // Managed water is counted only when there is money eligible to pass on.
        $unmanagedOnly = $hasWaterPolicy ? ' AND i.water_payment_rule IS NULL' : '';
        $waterEligible = $hasWaterPolicy ? " OR (i.water_payment_rule IS NOT NULL AND i.returns_period::date <= {$month}
            AND ({$this->managedWaterOwedSql($month)}) > COALESCE((SELECT SUM(pl.net_amount) FROM cb_returns_clients pl
                WHERE pl.invoice_id = i.id AND pl.dr_cr = 'CR'
                AND (pl.return_period <> TO_CHAR({$month}, 'YYYYMM')::integer
                    OR (pl.return_code NOT LIKE 'R1%' AND pl.return_code NOT LIKE 'RU1%'))), 0))" : '';
        $eligiblePeriod = ReturnTenantExitSnapshotService::eligiblePeriodSql($itemName);
        $historicalRent = $this->historicalRentSql("UPPER({$itemName}) = 'RENT'");
        $historicalCollected = $historicalRent !== 'FALSE'
            ? $this->historicalRentCollectedSql($month, "LEAST(i.total_amount, GREATEST(i.total_amount - COALESCE(i.current_balance, i.total_amount), 0))") : '0';
        $historicalEligible = $historicalRent !== 'FALSE'
            ? " OR ({$historicalRent} AND i.returns_period::date < {$month}
                AND i.date_time::date < ({$month} + INTERVAL '1 month')::date
                AND {$historicalCollected} > COALESCE((SELECT SUM(pl.net_amount) FROM cb_returns_clients pl
                    WHERE pl.invoice_id = i.id AND pl.dr_cr = 'CR'
                    AND (pl.return_period <> TO_CHAR({$month}, 'YYYYMM')::integer
                        OR (pl.return_code NOT LIKE 'R1%' AND pl.return_code NOT LIKE 'RU1%'))), 0))" : '';
        return DB::selectOne("
            SELECT COUNT(*) as cnt FROM sys_pm_debtors_invoices i
            LEFT JOIN sys_set_invoiceable_items it ON it.id = i.item_type_id
            WHERE ((i.returns_period::date = ?::date AND NOT {$historicalRent}{$unmanagedOnly}){$historicalEligible}{$waterEligible})
              AND {$eligiblePeriod}
              AND i.current_status_id IN (" . InvoiceBillingService::RETURNABLE_STATUSES . ")
              AND i.debtor_type_id = '2'
              AND i.property_id IS NOT NULL
              AND i.unit_id IS NOT NULL
              AND i.lease_id IS NOT NULL
              AND i.tenant_id IS NOT NULL
              {$propertyFilter}
        ", $bindings)->cnt ?? 0;
    }

    /**
     * Check if returns already exist for this period.
     *
     * @param int $returnYear
     * @param int $returnMonth
     * @return int
     */
    protected function countExistingReturns(int $returnYear, int $returnMonth): int
    {
        return DB::selectOne("
            SELECT COUNT(*) as cnt FROM cb_returns_summary
            WHERE year = ? AND month = ?
        ", [$returnYear, $returnMonth])->cnt ?? 0;
    }

    /**
     * Get the next available return_id base.
     *
     * @return int
     */
    protected function getNextReturnIdBase(): int
    {
        return DB::selectOne("SELECT COALESCE(MAX(return_id), 35217) + 1 as next_id FROM cb_returns_summary")->next_id;
    }
}
