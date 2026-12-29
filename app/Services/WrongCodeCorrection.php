<?php

namespace App\Services;

use App\Exceptions\PaymentReversalException;
use App\Models\UnitChange;
use App\Services\BankStatement\BankStatementBanks;
use App\Services\BankStatement\BankStatementPaymentService;
use App\Services\UnitChangeWorkflow as Check;
use Illuminate\Support\Facades\DB;

class WrongCodeCorrection
{
    private PaymentReversalService $reversal;

    /**
     * Inject the reversal shared with the payment recall.
     *
     * @param PaymentReversalService $reversal
     */
    public function __construct(PaymentReversalService $reversal) {
        $this->reversal = $reversal;
    }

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
        if ($this->reversal->isOnReturn($invoice)) {
            Check::fail("Invoice #{$invoice->id} is tied to a landlord return. Have Accounts reconcile the return before correcting this payment.");
        }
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
        DB::table('sys_pm_tenants_accounts_trans')->where('payment_id', $p->id)->lockForUpdate()->get(['id']);
        // Net of debits, because a recalled allocation leaves its credit and the debit that cancels it on the ledger
        if ($this->reversal->ledgerCredit($p->id) != round($allocations->sum('amount_allocated'), 2) || $allocations->sum('amount_allocated') > $p->amount + 0.001
            || $allocations->pluck('invoice_id')->unique()->count() !== $allocations->count()) {
            Check::fail('The original allocations and tenant credits need reconciliation by Accounts.');
        }
        $journals = [];
        $affectedInvoices = [];
        foreach ($allocations as $a) {
            $invoice = DB::table('sys_pm_debtors_invoices')->where('id', $a->invoice_id)->lockForUpdate()->first();
            if (! $invoice || $invoice->tenant_id != $p->tenant_id || $a->amount_allocated <= 0 ||
                $this->reversal->ledgerCredit($p->id, $a->invoice_id, $p->tenant_id) != round($a->amount_allocated, 2) ||
                ! $this->reversal->canReopen($invoice, $a->amount_allocated)) {
                Check::fail('The original invoice and ledger credit disagree. Ask Accounts to reconcile them first.');
            }
            $this->guardReturn($invoice);
            try {
                $journals[] = $this->reversal->reverse($p, $a, $invoice, $change->reference(), 'Wrong code reversal of '.$p->reference, $actor)['journal_id'];
                $affectedInvoices[] = $invoice;
            } catch (PaymentReversalException $e) {
                Check::fail($e->getMessage());
            }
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
