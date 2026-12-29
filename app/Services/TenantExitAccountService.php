<?php

namespace App\Services;

use App\Models\DebtorInvoice;
use App\Models\Deposit;
use App\Models\LeaseAgreement;
use App\Models\TenantAccountTransaction;
use App\Models\TenantExit;
use App\Models\TempGeneratedInvoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantExitAccountService
{
    public const LEGACY_DEPOSIT_ITEMS = ['HOUSE DEPOSIT', 'ELECTRICITY DEPOSIT', 'WATER DEPOSIT'];
    public const DEPOSIT_ITEMS = ['SECURITY DEPOSIT', ...self::LEGACY_DEPOSIT_ITEMS];
    public const ADVANCE_INVOICE_REVERSAL = 'tenant-exit-reversal';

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

    /** Reconcile advance charges while the caller holds the approved exit row lock. */
    public function reconcileAdvanceInvoices(TenantExit $exit, User $user): array
    {
        $result = ['cancelled' => 0, 'blocked' => []];
        if (!$exit->process_1_completed_at || !$exit->actual_exit_date || (int) $exit->current_status_id === 2) {
            return $result;
        }
        $leaseId = $this->leaseId($exit);
        if (!$leaseId) {
            return $result;
        }

        $firstUnusedPeriod = InvoiceBillingService::firstExcludedPeriod($exit->actual_exit_date, true);
        $serviceCutoff = InvoiceBillingService::firstExcludedPeriod($exit->actual_exit_date, false);
        if (Schema::hasTable('temp_generated_invoices')) {
            TempGeneratedInvoice::where('lease_id', $leaseId)->where('pushed_to_main', false)
                ->whereDate('returns_period', '>=', $firstUnusedPeriod)->delete();
        }

        $items = DB::table('sys_set_invoiceable_items')->pluck('item_name', 'id');
        $invoices = DebtorInvoice::tenantInvoices()->where('lease_id', $leaseId)->where('tenant_id', $exit->tenant_id)
            ->whereIn('current_status_id', [1, 6, 8, 9])
            ->where(fn ($query) => $query->whereDate('returns_period', '>=', $firstUnusedPeriod)->orWhereNull('returns_period'))
            ->orderBy('id')->lockForUpdate()->get();
        $reversals = app(TenantReviewInvoiceService::class);
        foreach ($invoices as $invoice) {
            $invoice->item_name = $items[$invoice->item_type_id] ?? null;
            $item = InvoiceBillingService::itemName($invoice);
            if (!in_array($item, ['RENT', 'RENT CURRENT', 'RENT ARREARS', 'SERVICE CHARGE', 'SERVICE CHARGES'], true)) {
                continue;
            }
            $cutoff = str_starts_with($item, 'RENT') ? $firstUnusedPeriod : $serviceCutoff;
            if (!$invoice->returns_period) {
                // Imported invoices can carry the billing month in their narration only.
                if (!preg_match('/\bFOR\s+([a-z]+\s+\d{4})\b/i', $invoice->narration ?? '', $period)
                    || !($month = strtotime('1 '.$period[1])) || date('Y-m-01', $month) < $cutoff) {
                    continue;
                }
            } elseif (substr((string) $invoice->returns_period, 0, 10) < $cutoff) {
                continue;
            }
            unset($invoice->item_name);
            $approvedReturn = Schema::hasTable('cb_returns_clients') && Schema::hasTable('cb_returns_summary')
                && \App\Models\ReturnClient::where('invoice_id', $invoice->id)->whereHas('summary', fn ($summary) => $summary
                    ->where(fn ($status) => $status->where('approved_status', 1)->orWhere('paid_status', 1)))->exists();
            if (!$approvedReturn && $reversals->voidUnpaidInvoice($invoice, $user, self::ADVANCE_INVOICE_REVERSAL, 'Charge after approved move-out')) {
                $result['cancelled']++;
            } else {
                $result['blocked'][] = $invoice->reference_number ?: $invoice->id;
            }
        }

        return $result;
    }

    public function advanceInvoiceReviewMessage(array $references): string
    {
        return 'Accounts must reconcile advance invoices '.implode(', ', $references).' before settlement. Check payments, posted journals and approved landlord returns.';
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
        $affectedInvoices = [];
        foreach ($invoices as $invoice) {
            if ($remaining <= 0) {
                break;
            }
            $balance = round((float) ($invoice->current_balance ?? $invoice->total_amount), 2);
            $applied = min($remaining, $balance);
            $newBalance = round($balance - $applied, 2);
            $invoice->update(['current_balance' => $newBalance, 'current_status_id' => $newBalance > 0 ? 8 : 9]);
            $this->recordArrearsCredit($exit, $leaseId, $invoice, $applied, $reference, $userId);
            $affectedInvoices[] = $invoice;
            $remaining = round($remaining - $applied, 2);
        }

        // Some legacy arrears exist only on the tenant statement.
        if ($remaining > 0) {
            $this->recordArrearsCredit($exit, $leaseId, null, $remaining, $reference, $userId);
        }
        app(ReturnFinancialRefreshService::class)->invoicesChanged($affectedInvoices, 'Deposit applied to tenant arrears', $userId);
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
