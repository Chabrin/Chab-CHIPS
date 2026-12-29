<?php

namespace App\Services;

use App\Models\TenantAccountTransaction;
use App\Services\BankStatement\BankStatementBanks;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TenantStatementService
{
    /**
     * The reference a statement line shows. An invoice shows its invoice number. A payment shows its own reference (the
     * receipt, or the bank or M-Pesa reference) and only falls back to the invoice number it paid when it has none, so a
     * payment never reads like the invoice it settled.
     *
     * @param bool $isDebit
     * @param string|null $invoiceNumber
     * @param mixed $receiptNumber
     * @param string|null $entryRef
     */
    public static function referenceOf(bool $isDebit, ?string $invoiceNumber, $receiptNumber, ?string $entryRef): string {
        if ($isDebit) {
            return $invoiceNumber ?: ($receiptNumber ?: ($entryRef ?: '-'));
        }

        return ($entryRef ?: ($receiptNumber ?: ($invoiceNumber ?: '-')));
    }

    /**
     * The narration a statement line shows, starting with what the line is: an invoice line starts INVOICE, a payment line
     * PAYMENT (PAID TO OWNER or RECOVERY when the tenant did not pay us, see the payment mode), followed by what it was for.
     * A payment taken back off an invoice says PAYMENT REVERSED and names that payment. A debit that is not an invoice (a
     * refund or an adjustment) keeps its own wording.
     *
     * @param bool $isDebit
     * @param string|null $narration the ledger narration
     * @param string|null $invoiceNumber
     * @param string|null $paymentMode CA, PO, REC and so on
     * @param bool $isReversal a debit that takes a payment back
     */
    public static function narrationOf(bool $isDebit, ?string $narration, ?string $invoiceNumber, ?string $paymentMode, bool $isReversal = false): string {
        $text = trim((string) $narration);

        if ($isReversal) {
            $reference = trim((string) preg_replace('/^(payment recalled:|wrong code reversal of)/i', '', $text));

            return $reference === '' ? 'PAYMENT REVERSED' : 'PAYMENT REVERSED - ' . $reference;
        }

        if ($isDebit) {
            if (!$invoiceNumber) {
                return $text !== '' ? $text : 'Invoice';
            }
            $label = 'INVOICE';
        } else {
            $label = match (strtoupper((string) $paymentMode)) {
                'PO' => 'PAID TO OWNER',
                'REC' => 'RECOVERY',
                default => 'PAYMENT',
            };
        }

        if ($text === '') {
            return $label;
        }

        return str_starts_with(strtoupper($text), $label) ? $text : $label . ' - ' . $text;
    }

    public function build(int $tenantId, ?int $propertyId, ?string $dateFrom, ?string $dateTo): array
    {
        $ledger = TenantAccountTransaction::where('tenant_id', $tenantId)
            ->where('current_status_id', 1);

        if ($propertyId !== null) {
            $ledger->where('property_id', $propertyId);
        }

        $openingBalance = null;
        if ($dateFrom !== null) {
            $openingBalance = (float) (clone $ledger)->whereDate('date_time', '<', $dateFrom)
                ->selectRaw('COALESCE(SUM(ABS(credit_amount)), 0) - COALESCE(SUM(ABS(debit_amount)), 0) AS balance')
                ->value('balance');

            $ledger->whereDate('date_time', '>=', $dateFrom);
        }

        if ($dateTo !== null) {
            $ledger->whereDate('date_time', '<=', $dateTo);
        }

        $entries = [];
        $balance = $openingBalance ?? 0.0;
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $transactions = $ledger->orderBy('date_time')->orderBy('id')->get();
        $payments = $this->paymentDetails($transactions, $tenantId);

        foreach ($transactions as $txn) {
            $isDebit = strtoupper($txn->dr_cr ?? '') === 'DR';
            $debit = abs((float) $txn->debit_amount);
            $credit = abs((float) $txn->credit_amount);
            $totalDebit += $debit;
            $totalCredit += $credit;
            $balance += $credit - $debit;
            $legacyReceipt = trim((string) $txn->receipt_number);
            $payment = !$isDebit && $legacyReceipt === '' ? $payments->get($txn->payment_id) : null;
            // Invoices are billed without a payment, so a debit that names one is that payment taken back
            $isReversal = $isDebit && (int) $txn->payment_id > 0;

            $entries[] = [
                'date' => $txn->date_time,
                'reference' => self::referenceOf($isDebit, $txn->invoice_number, $txn->receipt_number, $txn->entry_ref),
                'narration' => self::narrationOf($isDebit, $txn->narration, $txn->invoice_number, $txn->payment_mode, $isReversal),
                'payment_mode' => $isDebit ? null : (trim((string) $txn->payment_mode) ?: ($payment->payment_mode ?? null)),
                'receipt_number' => $isDebit ? null : ($legacyReceipt !== '' ? $legacyReceipt : ($payment->receipt_number ?? null)),
                'debit' => $debit,
                'credit' => $credit,
                'type' => $isReversal ? 'reversal' : ($isDebit ? 'invoice' : 'payment'),
                'balance' => round($balance, 2),
                'date_formatted' => $txn->date_time?->format('d-m-Y') ?? '-',
                'debit_formatted' => $debit > 0 ? number_format($debit, 2) : '-',
                'credit_formatted' => $credit > 0 ? number_format($credit, 2) : '-',
                'balance_formatted' => number_format($balance, 2),
            ];
        }

        return [
            'statement' => $entries,
            'summary' => [
                'opening_balance' => $openingBalance === null ? null : round($openingBalance, 2),
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'closing_balance' => round($balance, 2),
            ],
        ];
    }

    private function paymentDetails(Collection $transactions, int $tenantId): Collection
    {
        // Migrated receipt rows already have their receipt. Their payment IDs belong to the legacy receipts table.
        $paymentIds = $transactions->filter(fn ($txn) => strtoupper((string) $txn->dr_cr) === 'CR' && blank($txn->receipt_number))
            ->pluck('payment_id')->filter()->unique();
        if ($paymentIds->isEmpty()) {
            return collect();
        }

        $payments = DB::table('sys_pm_tenants_payments')->where('tenant_id', $tenantId)
            ->whereIntegerInRaw('id', $paymentIds)->get(['id', 'receipt_number', 'extract_id'])->keyBy('id');
        $bankPaymentIds = $payments->filter(fn ($payment) => $payment->extract_id)->keys();
        if ($bankPaymentIds->isEmpty()) {
            return $payments;
        }

        foreach (BankStatementBanks::all() as $key => $bank) {
            $lines = DB::table($bank['table'] . ' as l')
                ->join('cb_bank_statement_uploads as s', 's.id', '=', 'l.upload_id')
                ->where('s.bank', $key)
                ->where('l.match_status', 'Paid')->whereIntegerInRaw('l.payment_id', $bankPaymentIds)
                ->get(['l.upload_id', 'l.payment_id', 'l.' . $bank['method'] . ' as method']);

            foreach ($lines as $line) {
                $payment = $payments->get($line->payment_id);
                if ((int) $payment->extract_id === (int) $line->upload_id) {
                    $payment->payment_mode = trim((string) $line->method) ?: $bank['label'];
                }
            }
        }

        return $payments;
    }
}
