<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only recovery details, shared by the return statement and its exports. */
class ReturnRecoveryNarrationService
{
    private function invoiceNarration(?string $value): bool
    {
        return (bool) preg_match('/\b(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)[ -]+\d{4}\b/i', (string) $value);
    }

    public function details(object $line, string $room, ?int $summaryId = null): array
    {
        $reason = trim((string) ($line->narration ?: $line->entry_description));
        $number = trim((string) ($line->transaction_number ?? ''));
        $reference = trim((string) ($line->transaction_ref ?? ''));
        $period = $this->invoiceNarration($reference) ? $reference : '';
        $date = $line->source_date ?? null;
        $amount = (float) ($line->net_amount ?? 0);

        // Legacy generated lines lost the invoice narration, even though the money recovery retained it.
        // Only use an exact recovery reference and the same property/unit/tenant; never guess by rent amount.
        $identity = ['property_id' => $line->property_id ?? null, 'unit_id' => $line->unit_id ?? null,
            'tenant_id' => $line->tenant_id ?? null];
        if (($number !== '' || $summaryId) && !in_array(null, $identity, true) && !in_array(0, $identity, false)
            && Schema::hasTable('cb_money_recoveries')) {
            $source = DB::table('cb_money_recoveries')->where($identity)->where('transaction_class', 'DR')
                ->when($number !== '', fn ($q) => $q->where('transaction_number', $number),
                    fn ($q) => $q->where('return_id', $summaryId)->where('debit_amount', $amount))
                ->get(['transaction_number', 'transaction_ref', 'transaction_date']);
            if ($number === '' && $source->count() === 1) $number = (string) $source->first()->transaction_number;
            $narrations = $source->pluck('transaction_ref')->filter(fn ($value) => $this->invoiceNarration($value))->unique()->values();
            if ($period === '' && $narrations->count() === 1) $period = $narrations->first();
            $dates = $source->pluck('transaction_date')->filter()->unique()->values();
            if (!$date && $dates->count() === 1) $date = $dates->first();
        }

        $references = array_values(array_unique(array_filter([$number, $this->invoiceNarration($reference) ? '' : $reference])));
        if ($references && !in_array(null, $identity, true) && !in_array(0, $identity, false)
            && Schema::hasTable('sys_pm_tenants_payments_allocated')) {
            $allocations = DB::table('sys_pm_tenants_payments_allocated')->where($identity)
                ->whereIn('payment_mode', ['PO', 'REC'])
                ->where(fn ($q) => $q->whereIn('receipt_number', $references)->orWhereIn('reference_number', $references))
                ->get(['narration', 'payment_date', 'amount']);
            $narrations = $allocations->pluck('narration')->filter(fn ($value) => $this->invoiceNarration($value))->unique()->values();
            if ($narrations->count() === 1 && ($period === '' || strcasecmp($period, $narrations->first()) === 0)) {
                $period = $narrations->first();
                $dates = $allocations->pluck('payment_date')->filter()->unique()->values();
                if ($dates->count() === 1) $date = $dates->first();
            } elseif ($narrations->count() > 1 && $allocations->every(fn ($a) => $this->invoiceNarration($a->narration) && $a->amount > 0)
                && abs((float) $allocations->sum('amount') - $amount) < 0.005 && $period === '') {
                // A legacy recovery may cover several invoices under one receipt. Only break it down when the
                // allocations reconcile exactly to the recorded deduction, never when a partial recovery is ambiguous.
                return $allocations->map(fn ($a) => $this->record($reason, $room, $a->narration, $number ?: $reference,
                    $a->payment_date, (float) $a->amount))->all();
            }
        }

        return [$this->record($reason, $room, $period, $number ?: ($this->invoiceNarration($reference) ? '' : $reference), $date, $amount)];
    }

    private function record(string $reason, string $room, string $period, string $ref, $date, float $amount): array
    {
        $label = $reason . ($room !== '' ? ' - Room ' . $room : '');
        if ($period !== '' && stripos($reason, $period) === false) $label .= ' - ' . $period;
        if ($period === '' && !$this->invoiceNarration($reason)) $label .= ' - Invoice period not recorded';
        return ['label' => $label, 'ref' => $ref, 'date' => $date, 'amount' => $amount];
    }
}
