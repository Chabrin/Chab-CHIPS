<?php

namespace App\Services;

use App\Exceptions\PaymentReversalException;
use App\Models\UnitChange;
use App\Services\BankStatement\BankStatementPaymentService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move a payment that was paid in to the wrong unit. The whole payment has to be free, so it is recalled first. It takes
 * the tenant, unit and landlord of the chosen lease and is then spread over that lease's unpaid invoices by the same
 * allocation a bank statement payment goes through. Nothing is paid in again and no receipt is sent. All of it is saved,
 * or none of it.
 */
class PaymentMoveService
{
    private const CONTEXT = ['client_id', 'property_id', 'unit_id', 'lease_id', 'tenant_id'];

    private PaymentReversalService $reversal;

    private PaymentRecallService $recalls;

    private PaymentAllocationService $allocation;

    private BankStatementPaymentService $payments;

    /**
     * Inject the ledger check, the bank line lookups shared with the recall, the allocation and the lease details a
     * payment carries.
     *
     * @param PaymentReversalService $reversal
     * @param PaymentRecallService $recalls
     * @param PaymentAllocationService $allocation
     * @param BankStatementPaymentService $payments
     */
    public function __construct(PaymentReversalService $reversal, PaymentRecallService $recalls, PaymentAllocationService $allocation, BankStatementPaymentService $payments) {
        $this->reversal = $reversal;
        $this->recalls = $recalls;
        $this->allocation = $allocation;
        $this->payments = $payments;
    }

    /**
     * The reference of a move, for example PMV-000001.
     *
     * @param int $id
     */
    public static function reference(int $id): string {
        return 'PMV-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Whether the record of moves is there, so that moving is not offered before its migration has run.
     */
    public function installed(): bool {
        return Schema::hasTable('cb_payment_moves');
    }

    /**
     * Why this payment cannot be moved, written for the person doing it. Empty when it can.
     *
     * @param int $paymentId
     * @return array<int, string>
     */
    public function refusals(int $paymentId): array {
        $payment = DB::table('sys_pm_tenants_payments')->where('id', $paymentId)->first();

        return $payment ? $this->blockers($payment) : ['That payment no longer exists.'];
    }

    /**
     * What the payment page shows about a payment and whether it can be moved, or null when there is no such payment.
     * Writes nothing.
     *
     * @param int $paymentId
     */
    public function preview(int $paymentId): ?array {
        if (!$payment = DB::table('sys_pm_tenants_payments')->where('id', $paymentId)->first()) {
            return null;
        }

        return [
            'payment_id' => $paymentId,
            'receipt_number' => $payment->receipt_number,
            'reference' => $payment->reference,
            'date' => $payment->payment_date ? Carbon::parse($payment->payment_date)->format('d M Y') : '-',
            'amount' => (float) $payment->amount,
            'allocated' => round((float) DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $paymentId)->sum('amount_allocated'), 2),
            'tenant' => DB::table('sys_pm_clients')->where('id', $payment->tenant_id)->value('names'),
            'unit' => DB::table('sys_pm_units')->where('id', $payment->unit_id)->value('unit_code'),
            'property' => DB::table('sys_pm_properties')->where('id', $payment->property_id)->value('property_name'),
            'receipt_status' => $this->recalls->receiptStatus($payment),
            'on_invoices' => $this->onInvoices($paymentId),
            'blockers' => $this->blockers($payment),
        ];
    }

    /**
     * Move the payment to a lease and spread it over that lease's unpaid invoices, in one transaction.
     *
     * @param int $paymentId
     * @param int $unitId the unit chosen on the page
     * @param int $leaseId the lease chosen on the page
     * @param string $reason
     * @param int $actor the user doing it
     * @return object the record of the move
     * @throws PaymentReversalException when it is not allowed
     */
    public function move(int $paymentId, int $unitId, int $leaseId, string $reason, int $actor): object {
        $id = DB::transaction(function () use ($paymentId, $unitId, $leaseId, $reason, $actor) {
            // Locked first, so nothing else can allocate, recall or move it while it is checked
            $payment = DB::table('sys_pm_tenants_payments')->where('id', $paymentId)->lockForUpdate()->first()
                ?? throw new PaymentReversalException('That payment no longer exists.');

            if ($blockers = $this->blockers($payment)) {
                throw new PaymentReversalException($blockers[0]);
            }

            $lease = DB::table('sys_pm_lease_agreements')->where('id', $leaseId)->first(['id', 'unit_id']);

            if (!$lease || (int) $lease->unit_id !== $unitId) {
                throw new PaymentReversalException('That tenant is not on the unit you chose. Choose the tenant again.');
            }
            if ((int) $payment->lease_id === $leaseId) {
                throw new PaymentReversalException('The payment is already with that unit and tenant. Use Allocate now to put it on an invoice.');
            }

            $context = $this->payments->context($leaseId);
            $from = array_intersect_key((array) $payment, array_flip(self::CONTEXT));
            $details = ['from' => $from, 'to' => array_intersect_key($context, array_flip(self::CONTEXT))];

            DB::table('sys_pm_tenants_payments')->where('id', $paymentId)->update($context + ['invoice_id' => null, 'current_status_id' => 11]);

            $id = DB::table('cb_payment_moves')->insertGetId([
                'payment_id' => $paymentId,
                'amount' => $payment->amount,
                'from_tenant_id' => $payment->tenant_id,
                'from_unit_id' => $payment->unit_id,
                'to_tenant_id' => $context['tenant_id'],
                'to_unit_id' => $context['unit_id'],
                'reason' => $reason,
                'moved_by' => $actor,
                'details' => json_encode($details),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->moveBankLine($payment, $context, 'Moved by ' . self::reference($id));
            $this->allocation->allocatePaymentById($paymentId);

            $lines = DB::table('sys_pm_tenants_payments_invoices as a')->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'a.invoice_id')
                ->where('a.payment_id', $paymentId)->orderBy('a.id')->get(['i.reference_number', 'a.amount_allocated']);

            DB::table('cb_payment_moves')->where('id', $id)->update([
                'allocated' => $lines->sum('amount_allocated'),
                'details' => json_encode($details + ['invoices' => $lines->all()]),
            ]);

            return $id;
        });

        return $this->history($paymentId)->firstWhere('id', $id);
    }

    /**
     * The moves made of this payment, newest first, with who made each one and the units and tenants by name.
     *
     * @param int $paymentId
     * @return Collection<int, object>
     */
    public function history(int $paymentId): Collection {
        if (!$this->installed()) {
            return collect();
        }

        return DB::table('cb_payment_moves as m')
            ->leftJoin('sys_pm_units as fu', 'fu.id', '=', 'm.from_unit_id')
            ->leftJoin('sys_pm_units as tu', 'tu.id', '=', 'm.to_unit_id')
            ->leftJoin('sys_pm_clients as ft', 'ft.id', '=', 'm.from_tenant_id')
            ->leftJoin('sys_pm_clients as tt', 'tt.id', '=', 'm.to_tenant_id')
            ->leftJoin('josya_users as u', 'u.id', '=', 'm.moved_by')
            ->where('m.payment_id', $paymentId)->orderByDesc('m.id')
            ->get(['m.*', 'fu.unit_code as from_unit', 'tu.unit_code as to_unit', 'ft.names as from_tenant', 'tt.names as to_tenant', 'u.name as moved_by_name'])
            ->map(function (object $move) {
                $move->reference = self::reference((int) $move->id);
                $move->invoices = collect(json_decode($move->details, true)['invoices'] ?? [])->pluck('reference_number')->implode(', ');

                return $move;
            });
    }

    /**
     * Which of these payments have been moved.
     *
     * @param array<int, int> $paymentIds
     * @return Collection<int, int>
     */
    public function movedPayments(array $paymentIds): Collection {
        if (!$this->installed()) {
            return collect();
        }

        return DB::table('cb_payment_moves')->whereIn('payment_id', $paymentIds)->pluck('payment_id')->map(fn ($id) => (int) $id)->unique()->values();
    }

    /**
     * Every reason this payment cannot be moved.
     *
     * @param object $payment
     * @return array<int, string>
     */
    private function blockers(object $payment): array {
        if (!in_array((int) $payment->current_status_id, PaymentRecallService::CHIPS_PAYMENT_STATUSES)) {
            return ['This is a record from the old system. Only payments made in CHIPS can be moved.'];
        }

        $blockers = [];

        if (!empty($payment->recovery_type_id)) {
            $blockers[] = 'This is a recovery, such as Paid Owner, not money the tenant paid in. It cannot be moved.';
        }
        if ($this->onInvoices((int) $payment->id)) {
            $blockers[] = 'This payment is on invoices. Recall it first.';
        } elseif ($this->reversal->ledgerCredit((int) $payment->id, null, (int) $payment->tenant_id) != 0.0) {
            $blockers[] = 'The tenant ledger does not agree with this payment. Ask Accounts to reconcile it first.';
        }
        if (UnitChange::installed() && UnitChange::where('payment_id', $payment->id)->whereNotIn('state', ['completed', 'rejected', 'cancelled'])->exists()) {
            $blockers[] = 'A wrong code claim is open on this payment. Finish or cancel the claim first.';
        }

        return $blockers;
    }

    /**
     * Whether any of the payment is on an invoice.
     *
     * @param int $paymentId
     */
    private function onInvoices(int $paymentId): bool {
        return DB::table('sys_pm_tenants_payments_invoices')->where('payment_id', $paymentId)->exists();
    }

    /**
     * Move the statement line with the payment, so the Bank Statements page shows where the money is now.
     *
     * @param object $payment
     * @param array $context the lease details the payment now carries
     * @param string $note
     */
    private function moveBankLine(object $payment, array $context, string $note): void {
        if ($table = $this->recalls->bankTable($payment)) {
            DB::table($table)->where('payment_id', $payment->id)->update([
                'unit_code' => DB::table('sys_pm_units')->where('id', $context['unit_id'])->value('unit_code'),
                'unit_id' => $context['unit_id'],
                'lease_id' => $context['lease_id'],
                'tenant_id' => $context['tenant_id'],
                'property_id' => $context['property_id'],
                'match_note' => $note,
                'updated_at' => now(),
            ]);
        }
    }
}
