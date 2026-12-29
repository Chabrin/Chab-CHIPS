<?php

namespace App\Services;

use App\Exceptions\PaymentReversalException;
use App\Models\GlAccountSetup;
use App\Traits\GlPostingTrait;
use App\Traits\ReturnThresholdTrait;
use Illuminate\Support\Facades\DB;

/**
 * Undo what allocating a payment to an invoice wrote: the invoice balance, the tenant ledger credit, the GL journal and
 * the return threshold. Used by the payment recall and by the wrong code correction.
 *
 * Nothing already posted is edited or removed: the ledger gets a debit and the GL gets the opposite journal. The
 * allocation row itself is deleted by the caller, after it has kept its own copy.
 */
class PaymentReversalService
{
    use GlPostingTrait;
    use ReturnThresholdTrait;

    private const ALLOCATION_TRANS_TYPE = 10;

    private const REVERSAL_PREFIX = 'Reverse allocation journal ';

    /**
     * Whether the money on this invoice has gone, or is going, to the landlord: it is on a return or already paid out.
     *
     * @param object $invoice the invoice row
     */
    public function isOnReturn(object $invoice): bool {
        return strtolower($invoice->processed ?? '') === 'yes' || (float) ($invoice->paid_to_client ?? 0) > 0 ||
            DB::table('cb_returns_clients')->where('invoice_id', $invoice->id)->lockForUpdate()->first() !== null ||
            DB::table('sys_pm_clients_returns')->where('invoice_id', $invoice->id)->where(function ($query) {
                $query->where('current_status_id', '!=', 1)->orWhereNotNull('date_paid_out');
            })->lockForUpdate()->first() !== null;
    }

    /**
     * Whether the invoice is paid or part paid and can take the amount back without going over its total.
     *
     * @param object $invoice the invoice row
     * @param float $amount the amount to put back on the balance
     */
    public function canReopen(object $invoice, float $amount): bool {
        return in_array((int) $invoice->current_status_id, [8, 9]) && (float) $invoice->current_balance + $amount <= (float) $invoice->total_amount + 0.001;
    }

    /**
     * What the tenant ledger still holds as credit from this payment, after any earlier reversal. With no invoice it is
     * the figure for the whole payment.
     *
     * @param int $paymentId
     * @param int|null $invoiceId
     * @param int|null $tenantId
     */
    public function ledgerCredit(int $paymentId, ?int $invoiceId = null, ?int $tenantId = null): float {
        $net = DB::table('sys_pm_tenants_accounts_trans')->where('payment_id', $paymentId)->where('current_status_id', 1)
            ->when($invoiceId !== null, fn ($query) => $query->where('invoice_id', $invoiceId))
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->selectRaw('COALESCE(SUM(credit_amount), 0) - COALESCE(SUM(debit_amount), 0) as net')->value('net');

        return round((float) $net, 2);
    }

    /**
     * The journal that booked this allocation and has not been reversed yet, with its lines. Null when no GL accounts
     * are set up, so nothing was ever booked.
     *
     * @param object $payment the payment row
     * @param object $allocation the allocation row
     * @return array{header: object, lines: \Illuminate\Support\Collection}|null
     */
    public function allocationJournal(object $payment, object $allocation): ?array {
        $headers = DB::table('sys_gl_transactions')->where('trans_type_id', self::ALLOCATION_TRANS_TYPE)
            ->where('trans_details', $allocation->invoice_id . ':' . $payment->id . ':' . $payment->reference)->lockForUpdate()->get();

        if ($headers->isEmpty() && !GlAccountSetup::query()->exists()) {
            return null;
        }

        // A payment put back on the same invoice after a recall leaves the reversed journal behind, under the same tag
        $reversed = DB::table('sys_gl_transactions')->where('trans_type_id', self::ALLOCATION_TRANS_TYPE)
            ->whereIn('trans_details', $headers->map(fn ($header) => self::REVERSAL_PREFIX . $header->id)->all())->pluck('trans_details')->all();
        $open = $headers->reject(fn ($header) => in_array(self::REVERSAL_PREFIX . $header->id, $reversed))->values();

        if ($open->count() !== 1) {
            throw new PaymentReversalException('The original allocation journal is missing or ambiguous. Ask Accounts to verify the journal.');
        }

        $lines = DB::table('sys_gl_transactions_91_repeat')->where('parent_id', $open->first()->id)->lockForUpdate()->get();

        if ($lines->isEmpty() || round($lines->where('entry_type', 'Debit')->sum('amount'), 2) != round($allocation->amount_allocated, 2)) {
            throw new PaymentReversalException('Journal amount differs from the original allocation. Ask Accounts to reconcile it first.');
        }

        return ['header' => $open->first(), 'lines' => $lines];
    }

    /**
     * Post the reversal of one allocation: the opposite GL journal, the amount back on the invoice, a debit on the
     * tenant ledger and the return threshold worked out again. The caller has checked it is allowed, holds the locks
     * and deletes the allocation row.
     *
     * @param object $payment the payment row
     * @param object $allocation the allocation row
     * @param object $invoice the invoice row
     * @param string $reference the reference the reversing entries carry
     * @param string $narration the narration of the tenant ledger debit
     * @param int $actor the user doing it
     * @return array{journal_id: int|null, balance: float, status: int}
     */
    public function reverse(object $payment, object $allocation, object $invoice, string $reference, string $narration, int $actor): array {
        $journalId = $this->reverseJournal($this->allocationJournal($payment, $allocation), $reference, $actor);

        $balance = round((float) $invoice->current_balance + (float) $allocation->amount_allocated, 2);
        $status = abs($balance - (float) $invoice->total_amount) < 0.005 ? 1 : 8;
        DB::table('sys_pm_debtors_invoices')->where('id', $invoice->id)->update(['current_balance' => $balance, 'current_status_id' => $status]);

        $this->debitTenantLedger($payment, $allocation, $reference, $narration, $actor);
        $this->executeThresholdUpdate($invoice->id, $payment->id);

        return ['journal_id' => $journalId, 'balance' => $balance, 'status' => $status];
    }

    /**
     * The opposite of the allocation journal, dated today.
     *
     * @param array{header: object, lines: \Illuminate\Support\Collection}|null $journal
     * @param string $reference
     * @param int $actor
     */
    private function reverseJournal(?array $journal, string $reference, int $actor): ?int {
        if ($journal === null) {
            return null;
        }

        return $this->postGlEntry([
            'reference' => $reference,
            'trans_type_id' => self::ALLOCATION_TRANS_TYPE,
            'entered_by' => $actor,
            'trans_details' => self::REVERSAL_PREFIX . $journal['header']->id,
            'lines' => $journal['lines']->map(fn ($line) => [
                'account_id' => $line->account_id,
                'amount' => abs($line->amount),
                'type' => $line->entry_type === 'Debit' ? 'Credit' : 'Debit',
                'narration' => 'Reversal ' . $reference,
            ])->all(),
        ]) ?? throw new PaymentReversalException('The reversal could not be posted. Check the GL setup.');
    }

    /**
     * Debit the tenant's ledger for what the payment had credited against the invoice, copying the credit row so it
     * sits against the same tenant, unit and invoice.
     *
     * @param object $payment
     * @param object $allocation
     * @param string $reference
     * @param string $narration
     * @param int $actor
     */
    private function debitTenantLedger(object $payment, object $allocation, string $reference, string $narration, int $actor): void {
        $credit = DB::table('sys_pm_tenants_accounts_trans')->where('payment_id', $payment->id)->where('invoice_id', $allocation->invoice_id)
            ->where('tenant_id', $payment->tenant_id)->where('current_status_id', 1)->where('credit_amount', '>', 0)->orderByDesc('id')->first();

        if (!$credit) {
            throw new PaymentReversalException('The tenant ledger has no credit for this payment. Ask Accounts to reconcile it first.');
        }

        $debit = (array) $credit;
        unset($debit['id']);

        DB::table('sys_pm_tenants_accounts_trans')->insert(array_replace($debit, [
            'date_time' => now(),
            'entry_by' => $actor,
            'dr_cr' => 'DR',
            'credit_amount' => 0,
            'debit_amount' => $allocation->amount_allocated,
            'entry_ref' => $reference,
            'narration' => $narration,
            'receipt_number' => null,
        ]));
    }
}
