<?php

namespace App\Services;

use App\Exceptions\PaymentReversalException;
use App\Traits\PaymentAllocationTrait;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Payments made in CHIPS that still have money on them, and putting that money on an invoice chosen by hand.
 */
class UnappliedPaymentService
{
    use PaymentAllocationTrait;

    // Summed per payment through its index: only a few payments have money left, the allocation table has over a million rows
    private const UNALLOCATED = 'p.amount - COALESCE((SELECT SUM(a.amount_allocated) FROM sys_pm_tenants_payments_invoices a WHERE a.payment_id = p.id), 0)';

    private PaymentAllocationService $allocation;

    /**
     * Inject the allocation a chosen invoice is paid through.
     *
     * @param PaymentAllocationService $allocation
     */
    public function __construct(PaymentAllocationService $allocation) {
        $this->allocation = $allocation;
    }

    /**
     * Every CHIPS payment with money not yet on an invoice, newest first. Recoveries are not money paid in, so they are
     * left out.
     */
    public function payments(): Collection {
        return $this->withMoneyLeftQuery()
            ->leftJoin('sys_pm_clients as c', 'c.id', '=', 'p.tenant_id')
            ->leftJoin('sys_pm_units as u', 'u.id', '=', 'p.unit_id')
            ->orderByDesc('p.payment_date')->orderByDesc('p.id')
            ->get(['p.id', 'p.payment_date', 'p.receipt_number', 'p.reference', 'p.amount', 'c.names as tenant', 'u.unit_code as unit', DB::raw(self::UNALLOCATED . ' as unallocated')]);
    }

    /**
     * Whether the payment is one of those, so there is something to do with it on the Payment Allocations page.
     *
     * @param int $paymentId
     */
    public function awaits(int $paymentId): bool {
        return $this->withMoneyLeftQuery()->where('p.id', $paymentId)->exists();
    }

    /**
     * The open invoices this payment can be put on: the same tenant's and the same landlord's. An invoice is listed with
     * agrees = false when the allocation rows under its id do not add up to its recorded balance (migrated invoices, and
     * newer ones whose ids old allocation rows also carry), because the allocation would then not do what is on screen.
     *
     * @param int $paymentId
     * @throws PaymentReversalException when the payment has no money to put anywhere
     */
    public function invoices(int $paymentId): Collection {
        $payment = $this->unappliedQuery()->where('p.id', $paymentId)->first(['p.tenant_id', 'p.client_id'])
            ?? throw new PaymentReversalException('That payment has no money left to allocate.');

        $invoices = DB::table('sys_pm_debtors_invoices as i')
            ->leftJoin('sys_pm_units as u', 'u.id', '=', 'i.unit_id')
            ->where('i.tenant_id', $payment->tenant_id)->where('i.debtor_type_id', 2)->where('i.current_balance', '>', 0)
            ->where(fn ($query) => $query->whereNull('i.current_status_id')->orWhere('i.current_status_id', '!=', 3))
            ->where(fn ($query) => $query->whereNull('i.client_id')->orWhere('i.client_id', $payment->client_id))
            ->orderBy('i.date_due')->orderBy('i.id')
            ->get(['i.id', 'i.reference_number', 'i.narration', 'i.date_due', 'i.total_amount', 'i.current_balance', 'u.unit_code as unit']);

        return $invoices->each(function (object $invoice) {
            $invoice->agrees = abs($this->calculateInvoiceBalance($invoice->id, (float) $invoice->total_amount) - (float) $invoice->current_balance) < 0.005;
        });
    }

    /**
     * Put the payment on the chosen invoice: the lesser of what is left on the payment and owed on the invoice.
     *
     * @param int $paymentId
     * @param int $invoiceId
     * @return float the amount allocated
     * @throws PaymentReversalException when that invoice cannot take it
     */
    public function apply(int $paymentId, int $invoiceId): float {
        $invoice = $this->invoices($paymentId)->firstWhere('id', $invoiceId)
            ?? throw new PaymentReversalException('That invoice cannot take this payment. Choose an open invoice of the same tenant and landlord.');

        if (!$invoice->agrees) {
            throw new PaymentReversalException('The allocation records for that invoice do not agree with its balance, so it cannot be allocated to yet.');
        }

        $result = $this->allocation->manualAllocate($paymentId, $invoiceId);

        if (!$result['success']) {
            throw new PaymentReversalException('Nothing was allocated: the payment is used up or the invoice cannot take it.');
        }

        return (float) $result['result']['amount'];
    }

    /**
     * The unallocated or partly allocated payments that really have money left.
     */
    private function withMoneyLeftQuery(): \Illuminate\Database\Query\Builder {
        return $this->unappliedQuery()->whereRaw(self::UNALLOCATED . ' > 0');
    }

    /**
     * CHIPS payments that are unallocated or partly allocated and are not recoveries.
     */
    private function unappliedQuery(): \Illuminate\Database\Query\Builder {
        return DB::table('sys_pm_tenants_payments as p')->whereIn('p.current_status_id', [11, 12])
            ->where(fn ($query) => $query->whereNull('p.recovery_type_id')->orWhere('p.recovery_type_id', ''));
    }
}
