<?php

namespace App\Services;

use App\Exceptions\ClientAccountException;
use App\Exceptions\ReturnApprovalException;
use App\Models\ApprovalRequest;
use App\Models\PaymentVoucherHeader;
use App\Models\PaymentVoucherLine;
use App\Models\ReturnSummary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PaidOwnerReturnCorrectionService
{
    public function __construct(
        private ReturnAccessService $access,
        private ReturnApprovalWorkflowService $workflow,
        private VoucherCancellationService $vouchers,
    ) {}

    /** Serialize posting a Paid Owner debit with the final decision to pay this landlord. */
    public static function lockLandlord(string $landlordCode): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['paid-owner-payout', $landlordCode]);
        }
    }

    /** The approved return where the tenant's invoice already contributes to an unpaid payout. */
    public static function reservedForUnpaidPayoutSql(): string
    {
        $credit = self::invoiceCreditSql();

        return "la.entry_type_code = '0007' AND EXISTS (
            SELECT 1
            FROM sys_pm_recoveries r
            JOIN sys_pm_debtors_invoices i ON i.id = r.offset_invoice_id
            JOIN cb_returns_clients l ON {$credit}
            JOIN cb_returns_summary rs ON rs.return_code = l.return_code
            LEFT JOIN cb_returns_summary master ON master.return_code = rs.parent_return_code
            WHERE r.ref_number = la.transaction_number
              AND r.current_status_id = " . RecoveryService::CONFIRMED . "
              AND rs.return_code <> b.return_code
              AND rs.landlord_code = la.landlord_code AND rs.property_code = la.property_code
              AND rs.paid_status = 0 AND COALESCE(master.paid_status, 0) = 0
              AND (rs.approved_status = 1 OR rs.paid_owner_correction_pending)
              AND rs.net_balance >= la.debit_amount
              AND (master.id IS NULL OR master.net_balance >= la.debit_amount)
        )";
    }

    private static function invoiceCreditSql(bool $withClient = true): string
    {
        $client = $withClient ? 'AND l.client_id = la.client_id' : '';

        return "l.dr_cr = 'CR' AND l.net_amount > 0
            AND l.property_id = r.property_id {$client}
            AND l.tenant_id = r.tenant_id AND l.unit_id = r.unit_id
            AND (l.invoice_id = i.id OR (l.invoice_id IS NULL AND l.transaction_ref <> '' AND l.transaction_ref = i.reference_number))";
    }

    public function returnForRecovery(int $recoveryId): ?ReturnSummary
    {
        $ledger = DB::table('cb_landlord_account as la')
            ->join('sys_pm_recoveries as r', 'r.ref_number', '=', 'la.transaction_number')
            ->where('la.entry_type_code', '0007')->where('r.id', $recoveryId)
            ->where('r.current_status_id', RecoveryService::CONFIRMED);
        $appliedCode = (clone $ledger)->whereNotNull('la.return_code')->value('la.return_code');
        if ($appliedCode && ($return = ReturnSummary::where('return_code', $appliedCode)->first())) {
            return $return;
        }

        $credit = self::invoiceCreditSql();
        $returnCode = $ledger->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'r.offset_invoice_id')
            ->join('cb_returns_clients as l', fn ($join) => $join->whereRaw($credit))
            ->join('cb_returns_summary as rs', 'rs.return_code', '=', 'l.return_code')
            ->whereColumn('rs.landlord_code', 'la.landlord_code')->whereColumn('rs.property_code', 'la.property_code')
            ->where('rs.paid_status', 0)->where('rs.approved_status', 1)
            ->orderByDesc('rs.return_period')->orderByDesc('rs.id')->value('rs.return_code');

        if ($returnCode) {
            return ReturnSummary::where('return_code', $returnCode)->first();
        }

        // A recovery confirmed after the change is a deduction row for the returns (cb_money_recoveries), not a ledger row: the
        // return that took it, else the approved, unpaid return its invoice already contributes to
        $recovery = DB::table('sys_pm_recoveries')->where('id', $recoveryId)->where('current_status_id', RecoveryService::CONFIRMED)->first(['ref_number']);
        if (!$recovery) {
            return null;
        }

        $takenBy = DB::table('cb_money_recoveries')->where('transaction_number', $recovery->ref_number)->where('transaction_class', 'DR')->whereNotNull('return_id')->orderByDesc('id')->value('return_id');
        if ($takenBy && ($return = ReturnSummary::find($takenBy))) {
            return $return;
        }

        $code = DB::table('sys_pm_recoveries as r')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'r.offset_invoice_id')
            ->join('cb_returns_clients as l', fn ($join) => $join->whereRaw(self::invoiceCreditSql(false)))
            ->join('cb_returns_summary as rs', 'rs.return_code', '=', 'l.return_code')
            ->where('r.id', $recoveryId)->where('rs.paid_status', 0)->where('rs.approved_status', 1)
            ->orderByDesc('rs.return_period')->orderByDesc('rs.id')->value('rs.return_code');

        return $code ? ReturnSummary::where('return_code', $code)->first() : null;
    }

    public function assertPayoutReady(ReturnSummary $return): void
    {
        self::lockLandlord((string) $return->landlord_code);
        if ($this->preview($return, false) !== []) {
            throw new ClientAccountException('A confirmed recovery applies to this payout. Open the unpaid return and send it back for correction before paying it.');
        }
    }

    /** One preview per property return that can absorb a newly confirmed debit. */
    public function preview(ReturnSummary $return, bool $includeLinks = true): array
    {
        if ((int) $return->paid_status !== 0 || (int) $return->approved_status !== 1 || $return->paid_owner_correction_pending) {
            return [];
        }

        $properties = $return->return_type === 'MASTERRETURN'
            ? ReturnSummary::where('parent_return_code', $return->return_code)->unpaid()->where('approved_status', 1)->orderBy('id')->get()
            : collect([$return]);
        $payout = $return->return_type === 'MASTERRETURN' ? $return : $this->payoutReturn($return);
        if ((int) $payout->paid_status !== 0) {
            return [];
        }

        return $properties->map(function (ReturnSummary $property) use ($payout, $includeLinks) {
            $recoveries = $this->deductions($property, $payout);
            if ($recoveries->isEmpty()) {
                return null;
            }
            $amount = round((float) $recoveries->sum('take'), 2);

            return [
                'return_code' => $property->return_code,
                'property_code' => $property->property_code,
                'recoveries' => $recoveries->pluck('transaction_number')->all(),
                'amount' => number_format($amount, 2),
                'revised_payout' => number_format((float) $payout->net_balance - $amount, 2),
                'details_url' => $includeLinks ? route('returns.details', encrypt($property->id)) : null,
            ];
        })->filter()->values()->all();
    }

    public function sendBack(int $returnId, int $userId, string $reason, ?string $ip): void
    {
        if (!$this->access->canApproveDirectly($userId)) {
            throw new ReturnApprovalException('Only directors and the chief accountant can send an approved return back for correction.');
        }

        DB::transaction(function () use ($returnId, $userId, $reason, $ip) {
            $return = ReturnSummary::findOrFail($returnId);
            $payout = $this->payoutReturn($return);
            $voucherIds = $this->activeVoucherIds($payout);

            // Voucher approval takes these locks in the same order: approval request, voucher, then return.
            ApprovalRequest::where('request_type', 'voucher')->whereIn('request_id', $voucherIds)
                ->orderBy('id')->lockForUpdate()->get();
            $vouchers = PaymentVoucherHeader::whereIn('id', $voucherIds)->orderBy('id')->lockForUpdate()->get();
            $return = ReturnSummary::whereKey($returnId)->lockForUpdate()->firstOrFail();
            $payout = $this->payoutReturn($return, true);

            if ((int) $return->approved_status !== 1 || (int) $return->paid_status !== 0 || (int) $payout->paid_status !== 0 || $return->return_type === 'MASTERRETURN') {
                throw new ReturnApprovalException('Choose a finally approved, unpaid property return.');
            }
            if ($this->activeVoucherIds($payout) !== $voucherIds) {
                throw new ReturnApprovalException('The payment voucher changed. Refresh the return and try again.');
            }
            if ((int) $payout->voucher_generated === 1 && $vouchers->isEmpty()) {
                throw new ReturnApprovalException('The existing voucher could not be located. Review it before correcting this return.');
            }

            self::lockLandlord((string) $return->landlord_code);
            $recoveries = $this->deductions($return, $payout, true);
            if ($recoveries->isEmpty()) {
                throw new ReturnApprovalException('There are no confirmed recoveries that fit this payout.');
            }

            $item = DB::table('cb_approval_items')->where('item_type', ReturnApprovalWorkflowService::ITEM_TYPE)
                ->where('item_id', $return->id)->lockForUpdate()->first();
            if (!$item || $item->status !== 'Approved' || $item->item_reference !== $return->return_code) {
                throw new ReturnApprovalException('The original approval record could not be located. Review the return before correcting it.');
            }
            if (!DB::table('cb_landlord_account')->where('return_code', $return->return_code)
                ->where('entry_type_code', ReturnPostingService::RETURNS_CODE)->exists()) {
                throw new ReturnApprovalException('The original accounting entry could not be located. Review the return before correcting it.');
            }

            $amount = round((float) $recoveries->sum('take'), 2);
            $oldNet = (float) $return->net_balance;
            $references = $recoveries->pluck('transaction_number')->implode(', ');
            $auditReason = 'Recovery correction (' . $references . '), payout KES ' . number_format($oldNet, 2)
                . ' to KES ' . number_format($oldNet - $amount, 2) . '. ' . $reason;

            $userName = (string) DB::table('josya_users')->where('id', $userId)->value('name');
            foreach ($vouchers as $voucher) {
                if ($message = $this->vouchers->refusal($voucher)) {
                    throw new ReturnApprovalException($message);
                }
                $this->vouchers->cancel($voucher, $userId, $userName, $auditReason);
            }

            // Cancelling a voucher can put a banking services charge back on the return (ReturnBankChargeService), which moves its net:
            // work from the return as it is now, not from the copy loaded before the cancel
            $return->refresh();
            if ($payout->id !== $return->id) {
                $payout->refresh();
            }

            $this->applyDeductions($return, $recoveries, $amount, $userId);
            if ($payout->id !== $return->id) {
                $this->updateMergedReturn($payout, $return, $amount);
            }
            $this->restartApproval($item, $userId, $auditReason, $ip);
        }, 3);
    }

    private function payoutReturn(ReturnSummary $return, bool $lock = false): ReturnSummary
    {
        if (!$return->parent_return_code) {
            return $return;
        }

        $query = ReturnSummary::where('return_code', $return->parent_return_code)->where('return_type', 'MASTERRETURN');

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function activeVoucherIds(ReturnSummary $return): array
    {
        $headers = (new PaymentVoucherHeader())->getTable();
        $lines = (new PaymentVoucherLine())->getTable();

        return PaymentVoucherHeader::whereExists(function ($query) use ($headers, $lines, $return) {
            $query->selectRaw('1')->from($lines . ' as line')->whereRaw('CAST(line.entry_id AS text) = CAST(' . $headers . '.id AS text)')
                ->where('line.voucher_type', 'client_returns')->where('line.entry_number', $return->id);
        })->whereNotIn('voucher_status', ['Cancelled', 'Rejected'])
            ->whereRaw('COALESCE(is_deleted, 0) = 0')->orderBy('id')->pluck('id')->all();
    }

    private function deductions(ReturnSummary $property, ReturnSummary $payout, bool $lock = false): Collection
    {
        $available = (int) round(min((float) $property->net_balance, (float) $payout->net_balance) * 100);
        if ($available <= 0 || !$property->property_code) {
            return collect();
        }

        $rows = DB::table('cb_landlord_account as la')
            ->join('sys_pm_recoveries as r', 'r.ref_number', '=', 'la.transaction_number')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'r.offset_invoice_id')
            ->where('r.current_status_id', RecoveryService::CONFIRMED)
            ->where('la.landlord_code', $property->landlord_code)->where('la.property_code', $property->property_code)
            ->where('la.entry_type_code', '0007')->where('la.debit_amount', '>', 0)
            ->whereNull('la.return_code')->whereRaw('COALESCE(la.is_recovered, 0) = 0')
            ->whereExists(function ($lines) use ($property) {
                $lines->selectRaw('1')->from('cb_returns_clients as l')
                    ->where('l.return_code', $property->return_code)->whereRaw(self::invoiceCreditSql());
            })
            ->orderBy('la.id')->select('la.*', 'r.tenant_id', 'r.unit_id', 'r.offset_invoice_id');

        // The recoveries confirmed since they stopped being ledger debits: free deduction rows whose invoice is on this return
        $money = DB::table('cb_money_recoveries as mr')
            ->join('sys_pm_recoveries as r', 'r.ref_number', '=', 'mr.transaction_number')
            ->join('sys_pm_debtors_invoices as i', 'i.id', '=', 'r.offset_invoice_id')
            ->join('sys_pm_properties as p', 'p.id', '=', 'mr.property_id')
            ->where('r.current_status_id', RecoveryService::CONFIRMED)
            ->where('p.reference_number', $property->property_code)
            ->where('mr.transaction_class', 'DR')->where('mr.transaction_number', 'like', 'REC-%')->where('mr.debit_amount', '>', 0)->whereNull('mr.return_id')
            ->whereExists(function ($lines) use ($property) {
                $lines->selectRaw('1')->from('cb_returns_clients as l')
                    ->where('l.return_code', $property->return_code)->whereRaw(self::invoiceCreditSql(false));
            })
            ->orderBy('mr.id')->select('mr.*');

        if ($lock) {
            $rows->lock(DB::connection()->getDriverName() === 'pgsql' ? 'for update of la' : true);
            $money->lock(DB::connection()->getDriverName() === 'pgsql' ? 'for update of mr' : true);
        }

        $chosen = collect();
        foreach ($rows->get() as $row) {
            $cents = (int) round((float) $row->debit_amount * 100);
            if ($available - $cents < 0) {
                break;
            }
            $available -= $cents;
            $row->kind = 'ledger';
            $row->take = round((float) $row->debit_amount, 2);
            $chosen->push($row);
        }

        // A deduction row that does not fit is taken in part: the rest stays free for the next return
        foreach ($money->get() as $row) {
            if ($available <= 0) {
                break;
            }
            $cents = min($available, (int) round((float) $row->debit_amount * 100));
            $available -= $cents;
            $row->kind = 'money';
            $row->take = round($cents / 100, 2);
            $row->entry_particulars = $row->transaction_description;
            $chosen->push($row);
        }

        return $chosen;
    }

    private function applyDeductions(ReturnSummary $return, Collection $recoveries, float $amount, int $userId): void
    {
        $ledgerRows = $recoveries->where('kind', 'ledger');
        $unitCodes = DB::table('sys_pm_units')->whereIn('id', $ledgerRows->pluck('unit_id'))->pluck('unit_code', 'id');
        foreach ($ledgerRows as $recovery) {
            DB::table('cb_returns_clients')->insert([
                'return_code' => $return->return_code, 'return_period' => $return->return_period, 'return_id' => $return->return_id,
                'transaction_number' => $recovery->transaction_number, 'transaction_date' => now()->format('d-M-Y'),
                'entry_description' => 'Paid Owner', 'entry_type' => 'Paid Owner', 'dr_cr' => 'DR',
                'property_code' => $return->property_code, 'property_id' => $recovery->property_id, 'client_id' => $recovery->client_id,
                'unit_id' => $recovery->unit_id, 'unit_code' => $unitCodes[$recovery->unit_id] ?? null, 'tenant_id' => $recovery->tenant_id,
                'net_amount' => $recovery->debit_amount, 'narration' => $recovery->entry_particulars,
                'transaction_ref' => $recovery->transaction_number,
                'transaction_source' => ReturnPostingService::SOURCE_LEDGER, 'is_commissionable' => 'No',
                'source_date' => $recovery->entry_date, 'server_time' => now(), 'user_id' => $userId,
            ]);
        }

        if ($ledgerRows->isNotEmpty()) {
            DB::table('cb_landlord_account')->whereIn('id', $ledgerRows->pluck('id'))->update(['return_code' => $return->return_code]);
        }

        // A deduction row goes on the return as a Recoveries line taken from the tenant account (as a generated return does it) and is
        // marked with the return, so no other return takes it
        foreach ($recoveries->where('kind', 'money') as $recovery) {
            if ($recovery->take < round((float) $recovery->debit_amount, 2) - 0.005) {
                RecoveryService::splitMoneyRow($recovery, $recovery->take);
            }

            DB::table('cb_returns_clients')->insert([
                'return_code' => $return->return_code, 'return_period' => $return->return_period, 'return_id' => $return->return_id,
                'transaction_number' => (string) $recovery->transaction_number, 'transaction_date' => now()->format('d-M-Y'),
                'entry_description' => $recovery->transaction_description, 'entry_type' => 'Recoveries', 'dr_cr' => 'DR',
                'property_code' => $return->property_code, 'property_id' => $recovery->property_id, 'client_id' => $return->client_id,
                'unit_id' => $recovery->unit_id, 'unit_code' => $recovery->unit_code, 'tenant_id' => $recovery->tenant_id, 'tenant_name' => $recovery->tenant_name,
                'net_amount' => $recovery->take, 'narration' => $recovery->transaction_description,
                'transaction_ref' => $recovery->transaction_ref,
                'deduction_point_2' => 'After Comm', 'is_commissionable' => 'No',
                'server_time' => now(), 'user_id' => $userId,
            ]);

            DB::table('cb_money_recoveries')->where('id', $recovery->id)->update(['return_id' => $return->id, 'is_locked' => true]);
        }

        $return->update([
            'total_debit' => round((float) $return->total_debit + $amount, 2),
            'net_amount' => round((float) $return->net_amount - $amount, 2),
            'net_balance' => round((float) $return->net_balance - $amount, 2),
            'paid_owner_correction_pending' => true,
            'approved_status' => 0, 'approved_by' => null, 'approved_date' => null, 'checked_by' => null, 'checked_date' => null,
            'voucher_generated' => 0, 'voucher_number' => null,
        ]);
    }

    private function updateMergedReturn(ReturnSummary $master, ReturnSummary $child, float $amount): void
    {
        $updated = DB::table('cb_returns_clients')->where('return_code', $master->return_code)
            ->where('transaction_ref', $child->return_code)->where('entry_type', 'RETURN NET SUM')->update([
                'net_amount' => $child->net_amount, 'amount_payable_landlord' => $child->net_amount,
                'residual_debit' => $child->total_debit, 'amount_text' => $child->net_amount,
            ]);
        if ($updated !== 1) {
            throw new ReturnApprovalException('The merged return does not have a unique line for this property. Review it before correcting the payout.');
        }

        $master->update([
            'total_credit' => round((float) $master->total_credit - $amount, 2),
            'total_debit' => round((float) $master->total_debit + $amount, 2),
            'net_amount' => round((float) $master->net_amount - $amount, 2),
            'net_balance' => round((float) $master->net_balance - $amount, 2),
            'paid_owner_correction_pending' => $master->paid_owner_correction_pending || (int) $master->approved_status === 1,
            'approved_status' => 0, 'approved_by' => null, 'approved_date' => null,
            'voucher_generated' => 0, 'voucher_number' => null,
        ]);
    }

    private function restartApproval(object $item, int $userId, string $reason, ?string $ip): void
    {
        $level = max(1, (int) $item->current_level);
        $actor = $this->workflow->recordActor((int) $item->id, $level, $userId, 'Pending');
        $this->workflow->reopenFrom((int) $item->id, 1);
        $actions = DB::table('cb_approval_actions')->where('approval_item_id', $item->id);
        $sequence = (int) $actions->max('sequence_number') + 1;
        $actions->update(['is_current' => 0]);
        $actionId = DB::table('cb_approval_actions')->insertGetId([
            'approval_item_id' => $item->id, 'item_approver_id' => $actor, 'actor_id' => $userId,
            'from_level' => $level, 'to_level' => 1, 'returned_to_level' => 1, 'action' => 'Returned',
            'comments' => $reason, 'sequence_number' => $sequence, 'is_current' => 1, 'ip_address' => $ip,
            'action_timestamp' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cb_approval_items')->where('id', $item->id)->update([
            'status' => 'Pending', 'current_level' => 1, 'approved_by' => null, 'approved_at' => null, 'updated_at' => now(),
        ]);
        app(ReturnApprovalInbox::class)->transition($item, $actionId, 1, $userId, returned: true);
    }
}
