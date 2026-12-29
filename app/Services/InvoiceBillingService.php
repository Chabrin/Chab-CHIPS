<?php

namespace App\Services;

/**
 * The amounts on a tenant invoice: the VAT carve-out, the commissionable base, the commission and what is
 * payable to the landlord. One place for the formula, so the single-invoice trait and the bulk generator
 * cannot drift apart.
 *
 * Only rent carries VAT. Deposits, service charges and utility bills never do, and commission follows the
 * item's own commissionable flag, so a deposit is never commissionable. Rent VAT is inclusive, as in the legacy
 * data: the VAT is 16/116 of the rent, and commission is worked out on the rent less that VAT.
 */
class InvoiceBillingService
{
    const RENT_CODE = '0024';
    public const RENT_EXIT_CUTOFF_DAY = 10;

    public static function firstExcludedPeriod(\DateTimeInterface $moveOut, bool $rent): string
    {
        $date = \Carbon\CarbonImmutable::instance($moveOut);
        return $rent && $date->day <= self::RENT_EXIT_CUTOFF_DAY
            ? $date->format('Y-m-01')
            : $date->startOfMonth()->addMonth()->toDateString();
    }
    const VAT_RATE = 16;

    /**
     * Invoice statuses a return may see: 1 open, 8 partly paid, 9 cleared. Allocation moves an invoice from 1 to 8 or
     * 9, so a list of only 1 drops every invoice the tenant has paid. Cancelled and recovery-closed invoices stay out.
     */
    const RETURNABLE_STATUSES = '1, 8, 9';

    /**
     * SQL condition that says an existing invoice is for a given invoiceable item. Invoices raised by this app
     * carry item_type_id. Migrated legacy invoices (96% of all invoices) have it empty and name the item in
     * return_type_id, or in the narration ("Service Charge FOR August 2026") when that is blank. The duplicate
     * guards use this so they see the legacy invoices too; matching on item_type_id alone blocks nothing.
     *
     * @param string $inv the alias (or table name) of the existing invoice
     * @param string $itemId SQL for the item id: a column or an integer
     * @param string $itemName SQL for the item name: a column or a quoted string
     */
    public static function sameItemCondition(string $inv, string $itemId, string $itemName): string {
        return "({$inv}.item_type_id = {$itemId} OR ({$inv}.item_type_id IS NULL AND ({$inv}.return_type_id = {$itemName} OR (COALESCE({$inv}.return_type_id, '') = '' AND {$inv}.narration ILIKE ({$itemName} || ' FOR %')))))";
    }

    /**
     * SQL that keeps a lease out of the months before it starts. A tenant already billed rent for an earlier month is
     * kept whatever the start date says: the date is moved when a continuing tenancy is renewed or corrected. A deposit
     * billed ahead of the move-in, or a cancelled rent invoice, is not such a sign.
     *
     * @param string $lease the lease table alias
     * @param string $month any date in the month being billed
     */
    public static function leaseStartedSql(string $lease, string $month): string {
        $first = self::firstOfMonth($month);
        $next = date('Y-m-d', strtotime($first . ' +1 month'));

        return "({$lease}.date_start IS NULL OR {$lease}.date_start < '{$next}' OR EXISTS (SELECT 1 FROM sys_pm_debtors_invoices billed
            WHERE billed.lease_id = {$lease}.id AND billed.tenant_id = {$lease}.tenant_id AND billed.debtor_type_id = '2'
              AND billed.returns_period < '{$first}' AND billed.current_status_id IN (" . self::RETURNABLE_STATUSES . ")
              AND (billed.item_type_id IN (SELECT id FROM sys_set_invoiceable_items WHERE billing_code = '" . self::RENT_CODE . "')
                OR (billed.item_type_id IS NULL AND (billed.return_type_id = 'RENT' OR UPPER(billed.narration) LIKE 'RENT FOR %')))))";
    }

    /**
     * SQL that leaves out a unit whose completed status change made it rent free (caretaker and the like) by that month.
     * Only call it when unit changes are installed.
     *
     * @param string $unit the unit id column
     * @param string $month any date in the month being billed
     */
    public static function unitPaysRentSql(string $unit, string $month): string {
        $date = self::firstOfMonth($month);

        return "NOT EXISTS (SELECT 1 FROM unit_changes uc WHERE uc.unit_id = {$unit}
            AND uc.kind = 'status' AND uc.state = 'completed' AND uc.effective_on <= '{$date}'
            AND CAST(uc.details->>'type' AS integer) IN (2,3)
            AND NOT EXISTS (SELECT 1 FROM unit_changes newer WHERE newer.kind = 'status' AND newer.state = 'completed'
                AND newer.unit_id = uc.unit_id AND newer.id > uc.id AND newer.effective_on <= '{$date}'))";
    }

    /**
     * SQL for the name of an invoice's item. Invoices raised by this app point at the item through item_type_id;
     * migrated legacy invoices name it in return_type_id or, when that is blank, before " FOR " in the narration.
     *
     * @param string $inv the invoice table alias
     * @param string $itemName SQL for the joined item name, or NULL when there is no join
     */
    public static function itemNameSql(string $inv, string $itemName = 'NULL'): string {
        return "UPPER(COALESCE({$itemName}, NULLIF({$inv}.return_type_id, ''), split_part({$inv}.narration, ' FOR ', 1)))";
    }

    /**
     * The name of an invoice's item, upper-cased, the same way itemNameSql() works it out.
     *
     * @param object $invoice an invoice row; item_name is used when it was joined in
     */
    public static function itemName(object $invoice): string {
        if (!empty($invoice->water_payment_rule)) return 'WATER BILL';
        foreach ([$invoice->item_name ?? null, $invoice->return_type_id ?? null] as $name) {
            if (trim((string) $name) !== '') {
                return strtoupper(trim((string) $name));
            }
        }

        return strtoupper(trim(explode(' FOR ', (string) ($invoice->narration ?? ''))[0]));
    }

    /**
     * Whether an invoice is for rent. Everything else (water, electricity, service charge, deposit) is a bill.
     *
     * @param object $invoice an invoice row
     */
    public static function isRentInvoice(object $invoice): bool {
        return self::itemName($invoice) === 'RENT';
    }

    /**
     * The first day of the month of a date, as Y-m-d. Returns are keyed by the first of the month, so every
     * invoice's returns_period is normalised to it, whatever day the invoice was raised.
     *
     * @param string $date any date string
     */
    public static function firstOfMonth(string $date): string {
        return date('Y-m-01', strtotime($date));
    }

    /**
     * The GL lines for a tenant invoice, in the shape of the existing invoice journals: the tenant owes the full
     * amount (debit Tenants Account), the landlord is credited what is left after commission (credit Clients Account,
     * or Tenants Deposits Payable for a deposit the company holds) and the commission is credited to Rent Commission.
     * The commission line is left out when there is none, so a deposit is a two-line journal.
     *
     * @param float $total the invoice total
     * @param float $commission the commission on the invoice
     * @param int $receivableId the Tenants Account id
     * @param int $clientsId the Clients Account id
     * @param int $commissionId the Rent Commission account id
     * @param int|null $depositPayableId the account credited instead of Clients Account for a company-held deposit
     * @return array lines of account_id, type, amount
     */
    public static function invoiceJournalLines(float $total, float $commission, int $receivableId, int $clientsId, int $commissionId, ?int $depositPayableId = null): array {
        $total = round($total, 2);
        $commission = round($commission, 2);

        $lines = [
            ['account_id' => $receivableId, 'type' => 'Debit', 'amount' => $total],
            ['account_id' => $depositPayableId ?? $clientsId, 'type' => 'Credit', 'amount' => round($total - $commission, 2)],
        ];

        if ($commission > 0) {
            $lines[] = ['account_id' => $commissionId, 'type' => 'Credit', 'amount' => $commission];
        }

        return $lines;
    }

    /**
     * Work out the VAT, commission and payable amounts of one invoice line.
     *
     * @param float $total the invoice total
     * @param bool $isRent whether the invoice item is RENT
     * @param bool $commissionable whether the invoice item is commissionable
     * @param bool $vatableUnit whether the unit is VAT-able
     * @param float $commissionPercentage the SLA commission percentage
     * @return array vat_amount, commissionable_amount, commission_amount, payable_amount, vat_on_commission
     */
    public static function computeAmounts(float $total, bool $isRent, bool $commissionable, bool $vatableUnit, float $commissionPercentage): array {
        $vatAmount = ($isRent && $vatableUnit) ? round($total * self::VAT_RATE / (100 + self::VAT_RATE), 2) : 0.0;
        $base = $total - $vatAmount;
        $commission = $commissionable ? round($base * ($commissionPercentage / 100), 2) : 0.0;

        return [
            'vat_amount' => $vatAmount,
            'commissionable_amount' => $commissionable ? round($base, 2) : 0.0,
            'commission_amount' => $commission,
            'payable_amount' => round($total - $commission, 2),
            'vat_on_commission' => $commissionable ? round($commission * (self::VAT_RATE / 100), 2) : 0.0,
        ];
    }
}
