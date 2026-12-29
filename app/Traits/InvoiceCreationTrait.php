<?php

namespace App\Traits;

use App\Models\DebtorInvoice;
use App\Models\InvoiceableItem;
use App\Models\LeaseAgreement;
use App\Models\Property;
use App\Models\TenantAccountTransaction;
use App\Models\TenantExitReview;
use App\Models\Unit;
use App\Services\InvoiceBillingService;
use App\Services\InvoiceJournalService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Shared between InvoicingController::storeInvoiceItem() (the interactive
 * single-invoice form) and the client-page invoicing flows
 * (RentInvoicingController, UtilityInvoicingController), so every invoice —
 * however it's created — gets the exact same commission/VAT/payable_amount
 * math and sys_pm_tenants_accounts_trans DR mirror. Don't duplicate this
 * formula a third way; add a caller instead.
 */
trait InvoiceCreationTrait
{
    /**
     * Posts the invoice to the GL; the using class sets it in its constructor.
     */
    protected InvoiceJournalService $invoiceJournals;

    /**
     * $data keys: tenant_id, property_id, unit_id, lease_id, item_type_id,
     * date_due, returns_period, total_amount, and optionally cycle_id (a
     * sys_set_invoiceable_items_cycles id — defaults to the invoiceable
     * item's own default_cycle_id when omitted, so every invoice records
     * which billing cycle it belongs to, e.g. to tell one-off from recurring).
     *
     * Throws \RuntimeException on any business failure (duplicate invoice
     * for this tenant/item/month — same rule storeInvoiceItem() already
     * enforced). Callers doing a batch run should catch \Throwable per row
     * (see RentInvoicingController::pushToMain()/createOneOff()/createRecurringItem())
     * rather than letting one bad row abort the whole run.
     */
    protected function createSingleDebtorInvoice(array $data): DebtorInvoice
    {
        return DB::transaction(function () use ($data) {
            // Derive the payee only after a concurrent ownership handover has finished.
            Property::whereKey($data['property_id'])->lockForUpdate()->firstOrFail();
            return $this->createSingleDebtorInvoiceForLockedProperty($data);
        });
    }

    private function createSingleDebtorInvoiceForLockedProperty(array $data): DebtorInvoice
    {
        // Returns are keyed by the first of the month, so a one-off raised mid-month still belongs to that month's return.
        $data['returns_period'] = InvoiceBillingService::firstOfMonth($data['returns_period']);

        $property = Property::find($data['property_id']);
        $unit = Unit::find($data['unit_id']);
        $invoiceableItem = InvoiceableItem::find($data['item_type_id']);
        $itemName = strtoupper(trim((string) $invoiceableItem?->item_name));
        $water = \App\Services\WaterBillingService::isWater($invoiceableItem);
        $waterSnapshot = $water && isset($data['water_policy_id'], $data['water_bill_period'], $data['water_payment_rule']);
        if ($water && !$waterSnapshot && \App\Services\WaterBillingService::installed()) {
            throw new \RuntimeException('Use Water Billing and configure the property water billing policy before creating water invoices.');
        }
        $rent = $invoiceableItem?->billing_code === InvoiceBillingService::RENT_CODE || $itemName === 'RENT';
        $routineCharge = $rent || $invoiceableItem?->billing_code === '2001' || in_array($itemName, ['SERVICE CHARGE', 'SERVICE CHARGES'], true);
        $scheduledCharge = !empty($data['scheduled_billing']) && $routineCharge;
        $lease = LeaseAgreement::query()->when($routineCharge, fn ($query) => $query->lockForUpdate())->find($data['lease_id']);
        if (isset($data['is_arrear']) && (!$property || !$unit || !$lease
            || (int) $lease->tenant_id !== (int) $data['tenant_id'] || (int) $lease->property_id !== (int) $data['property_id']
            || (int) $lease->unit_id !== (int) $data['unit_id'] || (int) $unit->property_id !== (int) $property->id)) {
            throw new \RuntimeException('The tenant or tenancy has changed. Refresh the invoice form and select the correct lease.');
        }
        if ($routineCharge && $lease?->date_end && in_array($lease->lease_status, ['Vacating', 'Terminated'], true)
            && $data['returns_period'] >= InvoiceBillingService::firstExcludedPeriod($lease->date_end, $rent)) {
            throw new \RuntimeException('This billing month is excluded by the lease move-out date. Check the billing period.');
        }
        if ($scheduledCharge
            && TenantExitReview::billingHoldQuery($data['returns_period'])?->where('lease_id', $data['lease_id'])->exists()) {
            throw new \RuntimeException('Rent or service charges for this lease are with Accounts in Tenant Exit Approvals.');
        }
        // The SLA on the lease, otherwise the property's current one (almost no lease carries sla_id).
        $serviceAgreement = $lease ? $lease->resolvedServiceAgreement($data['returns_period']) : null;

        $landlordId = $property ? $property->client_id : null;
        if ($property && ($ownership = app(\App\Services\PropertyOwnershipResolver::class)->agreement($property->id, $data['returns_period']))) {
            $landlordId = $ownership->client_d;
        }

        // Use exactly the same recurring-item check as the read-only form preview, under the existing lock.
        if (!$waterSnapshot && $invoiceableItem && \App\Services\ManualInvoiceDuplicateLookup::find(
            $invoiceableItem, (int) $data['tenant_id'], (int) $data['unit_id'], $data['returns_period']
        )) {
            $periodDate = new \DateTime($data['returns_period']);
            throw new \RuntimeException("This tenant already has a {$invoiceableItem->item_name} invoice for {$periodDate->format('F Y')}.");
        }

        $totalAmount = $data['total_amount'];
        $isRentItem = $invoiceableItem && $invoiceableItem->billing_code === InvoiceBillingService::RENT_CODE;
        // Rent is always commissionable (legacy: commission on rent only); any other item follows its own flag.
        $isCommissionable = $isRentItem || (!$waterSnapshot && $invoiceableItem && $invoiceableItem->commissionable === 'Yes');
        $isVatable = $unit && $unit->vat_able === 'Yes';
        $commissionPercentage = $serviceAgreement ? $serviceAgreement->commission_percentage : 0;

        // VAT, commission and payable amounts come from one formula (rent only carries VAT).
        $amounts = InvoiceBillingService::computeAmounts(
            (float) $totalAmount,
            (bool) $isRentItem,
            (bool) $isCommissionable,
            (bool) $isVatable,
            (float) $commissionPercentage
        );
        $vatAmount = $amounts['vat_amount'];
        $commAmount = $amounts['commission_amount'];
        $commissionableAmount = $amounts['commissionable_amount'];
        $payableAmount = $amounts['payable_amount'];
        $vatOnCommission = $amounts['vat_on_commission'];

        // Reference number format matches the bulk generator (InvoicingController::processGenerateInvoices).
        $unitCode = $unit ? $unit->unit_code : 'UNKNOWN';
        $itemName = $invoiceableItem ? $invoiceableItem->item_name : 'Unknown Item';
        $displayPeriod = $data['water_bill_period'] ?? $data['returns_period'];
        $period = date('M Y', strtotime($displayPeriod));
        $referenceNumber = 'INV' . date('Y', strtotime($data['returns_period'])) .
            date('m', strtotime($data['returns_period'])) .
            $unitCode . '-' . $itemName . ' for ' . $period . '-' . $data['lease_id'];

        // The S prefix keeps a single invoice out of any bulk run's batch (those are digits only), even in the same minute.
        $batchNumber = $waterSnapshot && !empty($data['batch_number']) ? $data['batch_number'] : 'S' . date('YmdHis');

        return DB::transaction(function () use (
            $data, $property, $lease, $unit, $itemName, $landlordId, $totalAmount,
            $commAmount, $commissionPercentage, $isCommissionable, $vatAmount,
            $commissionableAmount, $payableAmount, $vatOnCommission, $referenceNumber, $batchNumber,
            $invoiceableItem, $serviceAgreement, $displayPeriod, $waterSnapshot
        ) {
            $invoice = DebtorInvoice::create(array_merge([
                'date_time' => now(),
                'date_due' => $data['date_due'],
                'returns_period' => $data['returns_period'],
                'zone_id' => $lease ? $lease->zone_id : null,
                'property_id' => $data['property_id'],
                'unit_id' => $data['unit_id'],
                'lease_id' => $data['lease_id'],
                'tenant_id' => $data['tenant_id'],
                'client_id' => $landlordId,
                'sla_id' => $serviceAgreement?->id,
                'created_by' => Auth::id(),
                'reference_number' => $referenceNumber,
                'narration' => $itemName . ' FOR ' . date('F Y', strtotime($displayPeriod)),
                'debtor_type_id' => 2, // Tenant
                'total_amount' => $totalAmount,
                'trans_details' => '18:' . ($lease ? $lease->id : 0) . ':' . intval(microtime(true) * 1000),
                'current_status_id' => 1, // Pending
                'processed' => 'No',
                'comm_ammount' => $commAmount,
                'comm_per' => $isCommissionable ? $commissionPercentage : 0,
                'vat_ammount' => $vatAmount,
                'vat_per' => 16.00,
                'commisionable_amount' => $commissionableAmount,
                'payable_amount' => $payableAmount,
                'item_type_id' => $data['item_type_id'],
                'return_type_id' => $itemName,
                'cycle_id' => $data['cycle_id'] ?? ($invoiceableItem->default_cycle_id ?? null),
                'current_balance' => $totalAmount,
                'occupancy_status_id' => $unit ? $unit->occupancy_status_id : null,
                'field_officer_id' => $property ? $property->field_officer_id : null,
                'zone_supervisor_id' => $property ? $property->zone_supervisor_id : null,
                'zone_manager_id' => $property ? $property->zone_manager_id : null,
                'vat_on_commission' => $vatOnCommission,
                'override_period_check' => 1,
                ...(isset($data['is_arrear']) ? ['is_arrear_id' => $data['is_arrear']] : []),
                'created_at' => now(),
                'batch_number' => $batchNumber,
            ], $waterSnapshot ? array_intersect_key($data, array_flip(['water_policy_id', 'water_bill_period', 'water_payment_rule'])) : []));

            // Mirrors PropertyConfirmationController::applyTenantExitSettlementApproval()'s
            // DR posting field mapping.
            TenantAccountTransaction::create([
                'date_time' => now(),
                'narration' => $itemName . ' FOR ' . date('F Y', strtotime($displayPeriod)),
                'pay_for' => $itemName,
                'dr_cr' => 'DR',
                'debit_amount' => $totalAmount,
                'credit_amount' => 0,
                'invoice_number' => $referenceNumber,
                'invoice_id' => $invoice->id,
                'zone_id' => $lease ? $lease->zone_id : null,
                'property_id' => $data['property_id'],
                'unit_id' => $data['unit_id'],
                'lease_id' => $data['lease_id'],
                'client_id' => $landlordId,
                'tenant_id' => $data['tenant_id'],
                'sla_id' => $serviceAgreement?->id,
                'field_officer_id' => $property ? $property->field_officer_id : null,
                'zone_supervisor_id' => $property ? $property->zone_supervisor_id : null,
                'zone_manager_id' => $property ? $property->zone_manager_id : null,
                'current_status_id' => 1,
                'entry_by' => Auth::id(),
            ]);

            // The GL journal, in the same transaction; a missing GL account refuses the invoice. Off until agreed.
            $this->invoiceJournals->postInvoice($invoice, $data['deposit_held_by'] ?? null);

            if (($data['is_arrear'] ?? null) === 'Yes') {
                \App\Models\AuditLogs::create([
                    'table_name' => $invoice->getTable(), 'record_id' => $invoice->id,
                    'operation' => 'historical_invoice', 'user_id' => Auth::id(),
                    'new_data' => ['reason' => $data['arrear_reason'], 'billing_period' => $data['returns_period'],
                        'due_date' => $data['date_due'], 'amount' => $totalAmount, 'lease_id' => $data['lease_id']],
                ]);
            }

            // Monthly generation refreshes once per affected property after the whole batch is posted.
            if (empty($data['batch_number']) && empty($data['skip_return_refresh'])) {
                app(\App\Services\ReturnFinancialRefreshService::class)->invoiceChanged($invoice, 'Tenant invoice posted', (int) Auth::id());
            }
            return $invoice;
        });
    }
}
