<?php

namespace App\Services;

use App\Exceptions\PaymentReversalException;
use App\Models\UnitChange;
use App\Services\BankStatement\BankStatementBanks;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recall a payment from one invoice it paid: the invoice opens again and the amount is free on the payment. The same
 * payment's other invoices are not touched. Only payments made in CHIPS can be recalled, and only from an invoice with
 * no migrated payment records, because those do not agree with the balances. A landlord return stops a recall only when
 * it passed this money on to the landlord.
 */
class PaymentRecallService
{
    public const PERMISSION = 'recall_tenant_payments';

    public const CHIPS_PAYMENT_STATUSES = [11, 12, 13];

    private const INVOICE_STATUS = [1 => 'Unpaid', 8 => 'Part paid', 9 => 'Paid'];

    private PaymentReversalService $reversal;

    /**
     * Inject the reversal shared with the wrong code correction.
     *
     * @param PaymentReversalService $reversal
     */
    public function __construct(PaymentReversalService $reversal) {
        $this->reversal = $reversal;
    }

    /**
     * The reference a recall's reversing entries carry, for example RCL-000001.
     *
     * @param int $id
     */
    public static function reference(int $id): string {
        return 'RCL-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * The recall already made of this allocation, with who made it and the invoice number, or null.
     *
     * @param int $allocationId
     */
    public function find(int $allocationId): ?object {
        $record = DB::table('cb_payment_recalls')->where('allocation_id', $allocationId)->first();

        if ($record) {
            $record->reference = self::reference($record->id);
            $record->recalled_by_name = DB::table('josya_users')->where('id', $record->recalled_by)->value('name');
            $record->invoice_reference = DB::table('sys_pm_debtors_invoices')->where('id', $record->invoice_id)->value('reference_number');
        }

        return $record;
    }

    /**
     * Everything a recall of this allocation would change, and why it cannot be done if it cannot. Writes nothing.
     * Null when there is no such allocation.
     *
     * @param int $allocationId
     */
    public function preview(int $allocationId): ?array {
        if (!$parts = $this->parts($allocationId)) {
            return null;
        }

        [$allocation, $payment, $invoice] = $parts;
        $amount = round((float) $allocation->amount_allocated, 2);
        $allocations = DB::table('sys_pm_tenants_payments_invoices as a')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'a.invoice_id')
            ->where('a.payment_id', $payment->id)
            ->get(['a.id', 'a.amount_allocated', 'i.reference_number']);
        $unallocated = round((float) $payment->amount - (float) $allocations->sum('amount_allocated'), 2);
        $balanceAfter = round((float) $invoice->current_balance + $amount, 2);
        $blockers = $this->blockers($payment, $allocation, $invoice);
        [$journal, $receiptStatus] = [$this->journalPreview($payment, $allocation), $this->receiptStatus($payment)];

        return [
            'allocation_id' => $allocationId,
            'amount' => $amount,
            'payment' => [
                'receipt_number' => $payment->receipt_number,
                'reference' => $payment->reference,
                'date' => $payment->payment_date ? Carbon::parse($payment->payment_date)->format('d M Y') : '-',
                'amount' => (float) $payment->amount,
                'tenant' => DB::table('sys_pm_clients')->where('id', $payment->tenant_id)->value('names'),
                'unit' => DB::table('sys_pm_units')->where('id', $payment->unit_id)->value('unit_code'),
                'property' => DB::table('sys_pm_properties')->where('id', $payment->property_id)->value('property_name'),
                'unallocated_now' => $unallocated,
                'unallocated_after' => round($unallocated + $amount, 2),
            ],
            'invoice' => [
                'reference' => $invoice->reference_number,
                'narration' => $invoice->narration,
                'total' => (float) $invoice->total_amount,
                'balance_now' => (float) $invoice->current_balance,
                'balance_after' => $balanceAfter,
                'status_now' => self::INVOICE_STATUS[(int) $invoice->current_status_id] ?? 'Status ' . $invoice->current_status_id,
                'status_after' => abs($balanceAfter - (float) $invoice->total_amount) < 0.005 ? self::INVOICE_STATUS[1] : self::INVOICE_STATUS[8],
            ],
            'journal' => $journal,
            'receipt_status' => $receiptStatus,
            'other_invoices' => $allocations->where('id', '!=', $allocationId)->values(),
            'blockers' => $blockers,
            'landlord_note' => $blockers ? null : $this->landlordNote($invoice),
        ];
    }

    /**
     * Whether Recall can be offered for this allocation: it is there and nothing blocks it.
     *
     * @param int $allocationId
     */
    public function canRecall(int $allocationId): bool {
        if (!$parts = $this->parts($allocationId)) {
            return false;
        }

        [$allocation, $payment, $invoice] = $parts;

        return $this->blockers($payment, $allocation, $invoice) === [];
    }

    /**
     * The allocation with its payment and invoice, or null when any of them is missing.
     *
     * @param int $allocationId
     * @return array{object, object, object}|null
     */
    private function parts(int $allocationId): ?array {
        $allocation = DB::table('sys_pm_tenants_payments_invoices')->where('id', $allocationId)->first();
        $payment = $allocation ? DB::table('sys_pm_tenants_payments')->where('id', $allocation->payment_id)->first() : null;
        $invoice = $allocation ? DB::table('sys_pm_debtors_invoices')->where('id', $allocation->invoice_id)->first() : null;

        return $payment && $invoice ? [$allocation, $payment, $invoice] : null;
    }

    /**
     * Recall the payment from the invoice. Everything is reversed in one transaction, or nothing is.
     *
     * @param int $allocationId
     * @param string $reason
     * @param int $actor the user doing it
     * @return object the recall record
     * @throws PaymentReversalException when it is not allowed
     */
    public function recall(int $allocationId, string $reason, int $actor): object {
        DB::transaction(function () use ($allocationId, $reason, $actor) {
            $gone = 'This payment has already been recalled from that invoice.';
            $paymentId = DB::table('sys_pm_tenants_payments_invoices')->where('id', $allocationId)->value('payment_id')
                ?? throw new PaymentReversalException($gone);

            // Payment first, then invoice: the order the allocation locks them in
            $payment = DB::table('sys_pm_tenants_payments')->where('id', $paymentId)->lockForUpdate()->first();
            $allocation = DB::table('sys_pm_tenants_payments_invoices')->where('id', $allocationId)->lockForUpdate()->first()
                ?? throw new PaymentReversalException($gone);
            $invoice = DB::table('sys_pm_debtors_invoices')->where('id', $allocation->invoice_id)->lockForUpdate()->first();

            if (!$payment || !$invoice) {
                throw new PaymentReversalException('The payment or the invoice no longer exists.');
            }

            if ($blockers = $this->blockers($payment, $allocation, $invoice)) {
                throw new PaymentReversalException($blockers[0]);
            }

            $details = ['allocation' => (array) $allocation, 'invoice_before' => ['balance' => (float) $invoice->current_balance, 'status' => (int) $invoice->current_status_id]];
            $id = DB::table('cb_payment_recalls')->insertGetId([
                'allocation_id' => $allocationId,
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'amount' => $allocation->amount_allocated,
                'reason' => $reason,
                'recalled_by' => $actor,
                'details' => json_encode($details),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $result = $this->reversal->reverse($payment, $allocation, $invoice, self::reference($id), 'Payment recalled: ' . $payment->reference, $actor);

            DB::table('sys_pm_tenants_payments_invoices')->where('id', $allocationId)->delete();
            $this->freePayment($payment, (int) $invoice->id);
            $this->noteBankLine($payment, 'Recalled by ' . self::reference($id) . ' from invoice ' . $invoice->reference_number);

            DB::table('cb_payment_recalls')->where('id', $id)->update([
                'journal_id' => $result['journal_id'],
                'details' => json_encode($details + ['invoice_after' => ['balance' => $result['balance'], 'status' => $result['status']]]),
            ]);
        });

        return $this->find($allocationId);
    }

    /**
     * Every reason this allocation cannot be recalled, written for the person doing it.
     *
     * @param object $payment
     * @param object $allocation
     * @param object $invoice
     * @return array<int, string>
     */
    private function blockers(object $payment, object $allocation, object $invoice): array {
        if (!in_array((int) $payment->current_status_id, self::CHIPS_PAYMENT_STATUSES)) {
            return ['This is a record from the old system. Only payments made in CHIPS can be recalled.'];
        }

        $blockers = [];
        $amount = (float) $allocation->amount_allocated;

        if (!empty($payment->recovery_type_id)) {
            $blockers[] = 'This is a recovery, such as Paid Owner, not money the tenant paid in. It cannot be recalled.';
        }
        if ($this->hasOldRecords((int) $invoice->id)) {
            $blockers[] = 'This invoice has payment records carried over from the old system, so its balance cannot be put back correctly.';
        }
        if ($this->passedToLandlord($invoice, $amount)) {
            $blockers[] = 'A landlord return has passed this money on (arrears, or a bill paid as it is collected), so it cannot be recalled.';
        }
        if (UnitChange::installed() && UnitChange::where('payment_id', $payment->id)->whereNotIn('state', ['completed', 'rejected', 'cancelled'])->exists()) {
            $blockers[] = 'A wrong code claim is open on this payment. Finish or cancel the claim first.';
        }
        if ($this->exitSettled($invoice)) {
            $blockers[] = 'The tenant\'s exit account has been settled or is waiting for approval.';
        }
        if (!$this->reversal->canReopen($invoice, $amount)) {
            $blockers[] = 'The invoice status or balance does not agree with this payment. Ask Accounts to reconcile it first.';
        }
        if ($this->reversal->ledgerCredit((int) $payment->id, (int) $invoice->id, (int) $payment->tenant_id) != round($amount, 2)) {
            $blockers[] = 'The tenant ledger does not agree with this payment. Ask Accounts to reconcile it first.';
        }

        try {
            $this->reversal->allocationJournal($payment, $allocation);
        } catch (PaymentReversalException $e) {
            $blockers[] = $e->getMessage();
        }

        return $blockers;
    }

    /**
     * Whether a return has passed money of this payment on to the landlord. The month's rent and advance payable items go
     * to the landlord in full whether or not the tenant has paid, so recalling a payment on them takes nothing back.
     * Arrears and other bills are passed on only as collected: the invoice must still hold what returns have passed on.
     *
     * @param object $invoice
     * @param float $amount the amount being recalled
     */
    private function passedToLandlord(object $invoice, float $amount): bool {
        if ($this->isAdvancePayable($invoice)) {
            return false;
        }

        $passedOn = (float) DB::table('cb_returns_clients')->where('invoice_id', $invoice->id)->where('dr_cr', 'CR')
            ->whereRaw("UPPER(TRIM(COALESCE(entry_type, ''))) <> 'RENT CURRENT'")->lockForUpdate()->get(['net_amount'])->sum('net_amount');
        $stillCollected = max(0, (float) $invoice->total_amount - (float) $invoice->current_balance - $amount);

        return round($passedOn - $stillCollected, 2) > 0;
    }

    /**
     * Whether the landlord is given this bill in full before the tenant pays it, as return generation decides it.
     *
     * @param object $invoice
     */
    private function isAdvancePayable(object $invoice): bool {
        // A water bill carries its own payment rule, which returns follow instead of the item's advance payable flag
        if (!empty($invoice->water_payment_rule)) {
            return $invoice->water_payment_rule === 'advance';
        }

        if (empty($invoice->created_by) || empty($invoice->item_type_id)) {
            return false;
        }

        $item = DB::table('sys_set_invoiceable_items')->where('id', $invoice->item_type_id)->first(['item_name', 'advance_payable']);

        return $item && $item->advance_payable === 'Yes' && strtoupper($item->item_name) !== 'RENT';
    }

    /**
     * What to tell the person recalling from an invoice that is already on a landlord return, or null when it is not.
     *
     * @param object $invoice
     */
    private function landlordNote(object $invoice): ?string {
        $listed = strtolower($invoice->processed ?? '') === 'yes' || DB::table('cb_returns_clients')->where('invoice_id', $invoice->id)->exists();

        return $listed ? 'This invoice is already on a landlord return. Recalling does not change what the landlord gets, and the tenant will owe the amount again. If a later return is already made, its 85% check is not redone.' : null;
    }

    /**
     * Whether the invoice carries a payment record that CHIPS did not make. Migrated records can carry the id of a newer
     * invoice, and the allocation counts them, so the balance before the payment cannot be worked back.
     *
     * @param int $invoiceId
     */
    private function hasOldRecords(int $invoiceId): bool {
        $records = DB::table('sys_pm_tenants_payments_invoices as a')->where('a.invoice_id', $invoiceId);
        $madeHere = (clone $records)->join('sys_pm_tenants_payments as p', 'p.id', '=', 'a.payment_id')
            ->whereIn('p.current_status_id', self::CHIPS_PAYMENT_STATUSES)->whereColumn('p.tenant_id', 'a.tenant_id')->count();

        return $records->count() > $madeHere;
    }

    /**
     * Whether the tenant's exit from this unit, one that could have counted this invoice, is finalised or has a
     * settlement waiting for or given approval.
     *
     * @param object $invoice
     */
    private function exitSettled(object $invoice): bool {
        if (!Schema::hasTable('cb_tenant_exits')) {
            return false;
        }

        return DB::table('cb_tenant_exits as e')->where('e.tenant_id', $invoice->tenant_id)->where('e.unit_id', $invoice->unit_id)
            // An exit finalised before the invoice was raised belongs to an earlier stay in the same unit
            ->where(fn ($query) => $query->whereNull('e.finalised_at')->orWhere('e.finalised_at', '>=', $invoice->date_time ?? '1900-01-01'))
            ->where(function ($query) {
                $query->where('e.current_status_id', 2)->orWhereExists(fn ($settlement) => $settlement->selectRaw('1')
                    ->from('cb_tenant_exit_settlements as s')->whereColumn('s.exit_id', 'e.id')->whereIn('s.current_status_id', [1, 5]));
            })->exists();
    }

    /**
     * Set the payment to unallocated or partly allocated, and drop its aim at the recalled invoice.
     *
     * @param object $payment
     * @param int $invoiceId
     */
    private function freePayment(object $payment, int $invoiceId): void {
        $allocated = round((float) DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $payment->id)->sum('amount_allocated'), 2);
        $values = ['current_status_id' => $allocated == 0 ? 11 : ($allocated < round((float) $payment->amount, 2) ? 12 : 13)];

        if ((int) ($payment->invoice_id ?? 0) === $invoiceId) {
            $values['invoice_id'] = null;
        }

        DB::table('sys_pm_tenants_payments')->where('id', $payment->id)->update($values);
    }

    /**
     * The bank statement table this payment came in through, or null for any other payment.
     *
     * @param object $payment
     */
    private function bankTable(object $payment): ?string {
        $bank = empty($payment->extract_id) ? null : DB::table('cb_bank_statement_uploads')->where('id', $payment->extract_id)->value('bank');

        return $bank ? BankStatementBanks::get($bank)['table'] : null;
    }

    /**
     * Note the recall on the statement line. The line stays paid: the money did arrive.
     *
     * @param object $payment
     * @param string $note
     */
    private function noteBankLine(object $payment, string $note): void {
        if ($table = $this->bankTable($payment)) {
            DB::table($table)->where('payment_id', $payment->id)->update(['match_note' => $note, 'updated_at' => now()]);
        }
    }

    /**
     * Whether the receipt for this payment was emailed: Sent, Queued, Failed or NoEmail.
     *
     * @param object $payment
     */
    private function receiptStatus(object $payment): ?string {
        $table = $this->bankTable($payment);

        return $table ? DB::table($table)->where('payment_id', $payment->id)->value('receipt_status') : null;
    }

    /**
     * The GL lines a recall would post: the allocation journal with its sides swapped. Empty when there is none to
     * reverse, in which case the blockers say why.
     *
     * @param object $payment
     * @param object $allocation
     * @return array<int, array{account: string, type: string, amount: float}>
     */
    private function journalPreview(object $payment, object $allocation): array {
        try {
            $journal = $this->reversal->allocationJournal($payment, $allocation);
        } catch (PaymentReversalException) {
            return [];
        }

        if ($journal === null) {
            return [];
        }

        $names = Schema::hasTable('sys_gl_chart_accounts_master')
            ? DB::table('sys_gl_chart_accounts_master')->whereIn('id', $journal['lines']->pluck('account_id')->all())->pluck('account_name', 'id')
            : collect();

        return $journal['lines']->map(fn ($line) => [
            'account' => $names->get($line->account_id) ?? 'Account ' . $line->account_id,
            'type' => $line->entry_type === 'Debit' ? 'Credit' : 'Debit',
            'amount' => abs((float) $line->amount),
        ])->values()->all();
    }
}
