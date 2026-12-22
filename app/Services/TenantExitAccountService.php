<?php

namespace App\Services;

use App\Models\DebtorInvoice;
use App\Models\Deposit;
use App\Models\LeaseAgreement;
use App\Models\TenantAccountTransaction;
use App\Models\TenantExit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantExitAccountService
{
    public const LEGACY_DEPOSIT_ITEMS = ['HOUSE DEPOSIT', 'ELECTRICITY DEPOSIT', 'WATER DEPOSIT'];
    public const DEPOSIT_ITEMS = ['SECURITY DEPOSIT', ...self::LEGACY_DEPOSIT_ITEMS];

    public function leaseId(TenantExit $exit): ?int
    {
        if (Schema::hasTable('tenant_exit_reviews') && $exit->vacancyReview) {
            return (int) $exit->vacancyReview->lease_id;
        }

        return LeaseAgreement::where('tenant_id', $exit->tenant_id)
            ->where('property_id', $exit->property_id)->where('unit_id', $exit->unit_id)
            ->where('lease_status', 'Vacating')->latest('id')->value('id');
    }

    public function accountRows(Builder $query, TenantExit $exit, ?int $leaseId): Builder
    {
        return $query->where('tenant_id', $exit->tenant_id)
            ->where(fn ($property) => $property->where('property_id', $exit->property_id)->orWhereNull('property_id'))
            ->where(fn ($unit) => $unit->where('unit_id', $exit->unit_id)->orWhereNull('unit_id'))
            ->where(function ($lease) use ($leaseId) {
                $lease->whereNull('lease_id');
                if ($leaseId !== null) {
                    $lease->orWhere('lease_id', $leaseId);
                }
            });
    }

    public function lockArrearsInvoices(TenantExit $exit, ?int $leaseId): Collection
    {
        $depositItems = DB::table('sys_set_invoiceable_items')
            ->whereIn(DB::raw('UPPER(TRIM(item_name))'), self::DEPOSIT_ITEMS)->select('id');
        $depositInvoices = $this->accountRows(Deposit::query(), $exit, $leaseId)->whereNotNull('invoice_id')->select('invoice_id');
        $legacyDepositInvoices = $this->accountRows(TenantAccountTransaction::query(), $exit, $leaseId)
            ->whereIn(DB::raw('UPPER(TRIM(pay_for))'), self::DEPOSIT_ITEMS)->whereNotNull('invoice_id')->select('invoice_id');

        return $this->accountRows(DebtorInvoice::query(), $exit, $leaseId)
            ->where('debtor_type_id', 2)->whereIn('current_status_id', [1, 8])
            ->whereRaw('COALESCE(current_balance, total_amount) > 0')
            ->where(fn ($item) => $item->whereNull('item_type_id')->orWhereNotIn('item_type_id', $depositItems))
            // Deposit invoice IDs are stored as text and may contain older non-numeric references.
            ->whereNotIn(DB::raw('CAST(sys_pm_debtors_invoices.id AS VARCHAR)'), $depositInvoices)
            ->whereNotIn('id', $legacyDepositInvoices)
            ->orderBy('date_due')->orderBy('id')->lockForUpdate()->get();
    }

    public function applyArrearsCredit(TenantExit $exit, ?int $leaseId, Collection $invoices, float $amount, string $reference, int $userId): void
    {
        // Use the same lock and current balance as a payment, with a non-cash credit on the statement.
        $remaining = $amount;
        foreach ($invoices as $invoice) {
            if ($remaining <= 0) {
                break;
            }
            $balance = round((float) ($invoice->current_balance ?? $invoice->total_amount), 2);
            $applied = min($remaining, $balance);
            $newBalance = round($balance - $applied, 2);
            $invoice->update(['current_balance' => $newBalance, 'current_status_id' => $newBalance > 0 ? 8 : 9]);
            $this->recordArrearsCredit($exit, $leaseId, $invoice, $applied, $reference, $userId);
            $remaining = round($remaining - $applied, 2);
        }

        // Some legacy arrears exist only on the tenant statement.
        if ($remaining > 0) {
            $this->recordArrearsCredit($exit, $leaseId, null, $remaining, $reference, $userId);
        }
    }

    private function recordArrearsCredit(TenantExit $exit, ?int $leaseId, ?DebtorInvoice $invoice, float $amount, string $reference, int $userId): void
    {
        TenantAccountTransaction::create([
            'date_time' => now(),
            'narration' => 'Exit settlement - deposit applied to arrears',
            'pay_for' => TenantAccountTransaction::EXIT_DEPOSIT_CREDIT,
            'dr_cr' => 'CR',
            'debit_amount' => 0,
            'credit_amount' => $amount,
            'entry_ref' => $reference,
            'entry_by' => $userId,
            'invoice_id' => $invoice?->id,
            'invoice_number' => $invoice?->reference_number,
            'lease_id' => $invoice?->lease_id ?? $leaseId,
            'tenant_id' => $exit->tenant_id,
            'property_id' => $exit->property_id,
            'unit_id' => $exit->unit_id,
            'client_id' => $invoice?->client_id,
            'current_status_id' => 1,
        ]);
    }
}
