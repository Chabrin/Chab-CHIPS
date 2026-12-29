<?php

namespace App\Services;

use App\Models\GlAccountSetup;
use App\Models\UnitChange;
use App\Services\BankStatement\BankStatementBanks;
use App\Services\BankStatement\BankStatementPaymentService;
use App\Services\UnitChangeWorkflow as Check;
use App\Traits\GlPostingTrait;
use App\Traits\ReturnThresholdTrait;
use Illuminate\Support\Facades\DB;

class WrongCodeCorrection
{
    use GlPostingTrait;
    use ReturnThresholdTrait;

    public function payment(array $input, bool $lock = true): object
    {
        $rows = DB::table('sys_pm_tenants_payments')->where('reference', trim($input['reference']))
            ->whereDate('payment_date', $input['paid_on'])->where('amount', $input['amount'])
            ->whereIn('unit_id', DB::table('sys_pm_units')->where('unit_code', trim($input['wrong_code']))->select('id'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        if ($rows->count() !== 1) {
            Check::fail('No unique payment matches that reference, date, amount and original unit code. Verify the slip.');
        }

        return $rows->first();
    }

    public function inspect(array $input, object $lease, ?int $ignore): array
    {
        $p = $this->payment($input);
        if ($p->unit_id == $lease->unit_id || $p->recovery_type_id || ! in_array($p->current_status_id, [11, 12, 13])) {
            Check::fail('Choose a different unit and a valid posted tenant payment. Recoveries cannot be moved.');
        }
        if (UnitChange::where('payment_id', $p->id)->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->exists()) {
            Check::fail('A claim already exists for this payment. Check the claim history.');
        }
        $rows = DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $p->id)->orderBy('id')->lockForUpdate()->get();
        $allocated = round($rows->sum('amount_allocated'), 2);
        $amount = round($p->amount, 2);
        if ($amount <= 0 || $allocated < 0 || $allocated > $amount ||
            (int) $p->current_status_id !== ($allocated == 0 ? 11 : ($allocated == $amount ? 13 : 12))) {
            Check::fail('Payment status and allocation total disagree. Ask Accounts to reconcile the receipt before submitting the claim.');
        }

        return ['original_property' => DB::table('sys_pm_properties')->where('id', $p->property_id)->value('property_name'),
            'original_tenant' => DB::table('sys_pm_clients')->where('id', $p->tenant_id)->value('names'),
            'payment_id' => $p->id, 'reference' => $p->reference, 'paid_on' => substr($p->payment_date, 0, 10),
            'amount' => (float) $p->amount, 'wrong_code' => trim($input['wrong_code']), 'original_tenant_id' => $p->tenant_id,
            'original_unit_id' => $p->unit_id, 'original_lease_id' => $p->lease_id,
            'allocated' => $allocated, 'allocation_ids' => $rows->pluck('id')->all()];
    }

    private function guardReturn(object $invoice): void
    {
        if (strtolower($invoice->processed ?? '') === 'yes' || (float) ($invoice->paid_to_client ?? 0) > 0 ||
            DB::table('cb_returns_clients')->where('invoice_id', $invoice->id)->lockForUpdate()->first() ||
            DB::table('sys_pm_clients_returns')->where('invoice_id', $invoice->id)->where(function ($q) {
                $q->where('current_status_id', '!=', 1)->orWhereNotNull('date_paid_out');
            })->lockForUpdate()->first()) {
            Check::fail("Invoice #{$invoice->id} is tied to a landlord return. Have Accounts reconcile the return before correcting this payment.");
        }
    }

    private function undoJournal(object $p, object $allocation, UnitChange $change, int $actor): ?int
    {
        $headers = DB::table('sys_gl_transactions')->where('trans_type_id', 10)
            ->where('trans_details', $allocation->invoice_id.':'.$p->id.':'.$p->reference)->lockForUpdate()->get();
        if ($headers->isEmpty() && ! GlAccountSetup::query()->exists()) {
            return null;
        }
        if ($headers->count() !== 1) {
            Check::fail('The original allocation journal is missing or ambiguous. Ask Accounts to verify the journal.');
        }
        $lines = DB::table('sys_gl_transactions_91_repeat')->where('parent_id', $headers->first()->id)->lockForUpdate()->get();
        if ($lines->isEmpty() || round($lines->where('entry_type', 'Debit')->sum('amount'), 2) != round($allocation->amount_allocated, 2)) {
            Check::fail('Journal amount differs from the original allocation. Ask Accounts to reconcile it first.');
        }

        return $this->postGlEntry(['reference' => $change->reference(), 'trans_type_id' => 10, 'entered_by' => $actor,
            'trans_details' => 'Reverse allocation journal '.$headers->first()->id,
            'lines' => $lines->map(fn ($line) => ['account_id' => $line->account_id, 'amount' => abs($line->amount),
                'type' => $line->entry_type === 'Debit' ? 'Credit' : 'Debit', 'narration' => 'Wrong code correction '.$change->reference()])->all()])
            ?? Check::fail('The reversal could not be posted. Check the GL setup.');
    }

    /** Called under the request and payment locks. Original allocations are archived in the same transaction. */
    public function apply(UnitChange $change, int $actor): array
    {
        $d = $change->details;
        $p = $this->payment($d);
        $context = app(BankStatementPaymentService::class)->context($d['lease_id']);
        if (! $context['sla_id'] || $context['tenant_id'] != $d['tenant_id']) {
            Check::fail('Confirm the correct tenant and SLA before posting.');
        }
        $allocations = DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $p->id)->orderBy('id')->lockForUpdate()->get();
        $credits = DB::table('sys_pm_tenants_accounts_trans')->where('payment_id', $p->id)->where('current_status_id', 1)->lockForUpdate()->get();
        if ($credits->count() !== $allocations->count() || $allocations->sum('amount_allocated') > $p->amount + 0.001
            || $allocations->pluck('invoice_id')->unique()->count() !== $allocations->count()) {
            Check::fail('The original allocations and tenant credits need reconciliation by Accounts.');
        }
        $journals = [];
        $affectedInvoices = [];
        foreach ($allocations as $a) {
            $invoice = DB::table('sys_pm_debtors_invoices')->where('id', $a->invoice_id)->lockForUpdate()->first();
            $credit = $credits->firstWhere('invoice_id', $a->invoice_id);
            if (! $credit || ! $invoice || $credit->tenant_id != $p->tenant_id || $invoice->tenant_id != $p->tenant_id ||
                $credit->credit_amount != $a->amount_allocated || $a->amount_allocated <= 0 ||
                ! in_array($invoice->current_status_id, [8, 9]) || $invoice->current_balance + $a->amount_allocated > $invoice->total_amount + 0.001) {
                Check::fail('The original invoice and ledger credit disagree. Ask Accounts to reconcile them first.');
            }
            $this->guardReturn($invoice);
            $journals[] = $this->undoJournal($p, $a, $change, $actor);
            $balance = round($invoice->current_balance + $a->amount_allocated, 2);
            DB::table('sys_pm_debtors_invoices')->where('id', $invoice->id)->update(['current_balance' => $balance,
                'current_status_id' => $balance == $invoice->total_amount ? 1 : 8]);
            $reversal = (array) $credit;
            unset($reversal['id']);
            DB::table('sys_pm_tenants_accounts_trans')->insert(array_replace($reversal, [
                'date_time' => now(), 'entry_by' => $actor, 'dr_cr' => 'DR', 'credit_amount' => 0, 'debit_amount' => $a->amount_allocated,
                'entry_ref' => $change->reference(), 'narration' => 'Wrong code reversal of '.$p->reference, 'receipt_number' => null]));
            $this->executeThresholdUpdate($invoice->id, $p->id);
            $affectedInvoices[] = $invoice;
        }
        // Allocation sums drive both payment availability and invoice balance. Retire only the exact rows just reversed.
        DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $p->id)->whereIn('id', $d['allocation_ids'])->delete();
        DB::table('sys_pm_tenants_payments')->where('id', $p->id)->update($context + ['invoice_id' => null, 'current_status_id' => 11]);
        if ($p->extract_id && ($bank = DB::table('cb_bank_statement_uploads')->where('id', $p->extract_id)->value('bank'))) {
            $table = BankStatementBanks::get($bank)['table'];
            DB::table($table)->where('payment_id', $p->id)->update(array_intersect_key($context, array_flip(['tenant_id', 'property_id', 'lease_id', 'unit_id']))
                + ['match_note' => 'Corrected by '.$change->reference(), 'updated_at' => now()]);
        }
        $posted = app(PaymentAllocationService::class)->allocatePaymentById($p->id);
        $new = DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $p->id)->get();
        foreach ($new as $line) {
            $invoice = DB::table('sys_pm_debtors_invoices')->find($line->invoice_id);
            if ($invoice->tenant_id != $context['tenant_id'] || $invoice->client_id != $context['client_id']) {
                Check::fail('Allocation crossed tenant or landlord accounts. Review the lease history.');
            }
            $this->guardReturn($invoice);
        }

        app(ReturnFinancialRefreshService::class)->invoicesChanged($affectedInvoices, 'Wrong code claim: original payment reversed', $actor);
        return ['original_payment' => $p, 'original_allocations' => $allocations->all(), 'reversal_journals' => $journals,
            'new_allocations' => $new->all(), 'unallocated' => round($p->amount - $new->sum('amount_allocated'), 2), 'posting' => $posted];
    }
}
