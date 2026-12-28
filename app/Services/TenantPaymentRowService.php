<?php

namespace App\Services;

use App\Models\TenantPaymentAllocated;
use App\Services\BankStatement\BankStatementBanks;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rows of the Tenant Payments page: one for each payment made through a bank statement, with what was paid in, what
 * is on invoices and what is free. Old system records stay as they are, one row for each record, because they carry no
 * payment to group them by.
 */
class TenantPaymentRowService
{
    /**
     * Turn the report's allocation records into page rows, and add the property's payments that are on no invoice, such
     * as one that has been recalled.
     *
     * @param Collection $records old system rows and bank statement rows, the latter carrying bank_payment_id
     * @param int $propertyId
     * @param string $from
     * @param string $to
     */
    public function rows(Collection $records, int $propertyId, string $from, string $to): Collection {
        [$bank, $old] = $records->partition(fn ($record) => $record->bank_payment_id !== null);
        $lines = DB::table('sys_pm_tenants_payments_invoices as a')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'a.invoice_id')
            ->whereIn('a.payment_id', $bank->pluck('bank_payment_id')->unique()->all())
            ->orderBy('a.id')
            ->get(['a.payment_id', 'a.amount_allocated', 'i.reference_number'])
            ->groupBy('payment_id');

        $paid = $bank->groupBy('bank_payment_id')->map(function (Collection $group, $paymentId) use ($lines) {
            $row = clone $group->first();
            $allocated = round((float) $lines->get($paymentId)?->sum('amount_allocated'), 2);

            // The whole payment's figures, because a recall takes it off every invoice, not only this property's
            $row->amount = $allocated;
            $row->property_amount = round((float) $group->sum('amount'), 2);
            $row->free = round((float) $row->trans_amount - $allocated, 2);
            $row->invoice_ref = $lines->get($paymentId)?->pluck('reference_number')->unique()->implode(', ');
            $row->narration = $group->pluck('narration')->filter()->unique()->implode(', ');
            $row->date_time = $group->max('date_time');

            return $row;
        });

        return $old->concat($paid->values())->concat($this->unallocated($propertyId, $from, $to))
            ->sortBy([['payment_date', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * The property's bank statement payments that are on no invoice at all.
     *
     * @param int $propertyId
     * @param string $from
     * @param string $to
     */
    private function unallocated(int $propertyId, string $from, string $to): Collection {
        $banks = BankStatementBanks::all();
        $payments = DB::table('sys_pm_tenants_payments as p')
            ->join('cb_bank_statement_uploads as s', 's.id', '=', 'p.extract_id')
            ->where('p.property_id', $propertyId)
            ->whereDate('p.payment_date', '>=', $from)
            ->whereDate('p.payment_date', '<=', $to)
            ->whereNotExists(fn (Builder $allocated) => $allocated->selectRaw('1')->from('sys_pm_tenants_payments_invoices as a')->whereColumn('a.payment_id', 'p.id'))
            ->where(function (Builder $query) use ($banks) {
                foreach ($banks as $key => $bank) {
                    $query->orWhere(function (Builder $source) use ($key, $bank) {
                        $source->where('s.bank', $key)->whereExists(fn (Builder $lines) => $lines->selectRaw('1')->from($bank['table'] . ' as l')
                            ->whereColumn('l.upload_id', 's.id')->whereColumn('l.payment_id', 'p.id')->where('l.match_status', 'Paid'));
                    });
                }
            })
            ->get(['p.id as bank_payment_id', 'p.tenant_id', 'p.payment_date', 'p.amount as trans_amount', 'p.reference', 'p.receipt_number', 'p.narration', 's.bank']);

        return collect(TenantPaymentAllocated::hydrate($payments->map(fn ($payment) => array_replace((array) $payment, [
            'id' => $payment->bank_payment_id,
            'amount' => 0,
            'property_amount' => 0,
            'free' => (float) $payment->trans_amount,
            'payment_mode' => 'Bank statement',
            'payment_channel' => $banks[$payment->bank]['label'],
            'trans_remarks' => implode(' \u{00b7} ', array_filter([$payment->receipt_number, $payment->reference], 'filled')),
        ]))->all())->load('tenant.tenantRecord')->all());
    }
}
