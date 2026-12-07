<?php

namespace App\Services;

use App\Exceptions\ClientAccountException;
use App\Models\ReturnSummary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reconciling an approved return against the client's account, between its final approval and its payment voucher.
 *
 * A return holds every expense that was on the client account when it was generated (advances, caretaker salary, charges,
 * registration fee ...). Expenses posted after that are not on it. lateExpenses() finds them, by the rule the return
 * generation uses to pick expenses (the same entry types, the same month rule, the same advance rule), and reconcile()
 * adds the ones the accountant ticks: each becomes a deduction line on the return (on the "Less" list of a merged
 * return), is flagged recovered against it, and lowers the return's net, so the voucher pays the net of them. The RETURNS
 * credit stays as approval posted it, so the client's ledger still ends at nil once the payout is posted.
 *
 * reconcile() works inside the caller's database transaction. When the expenses use up the whole return the return is
 * settled without a voucher, flagged paid for nothing, as a payout would flag it.
 */
class ReturnReconciliationService
{
    /** Ledger entry types that are client expenses a return deducts (same list the return generation uses). */
    const EXPENSE_CODES = ['0007', '0008', '0009', '0010', '0012', '0013', '0014', '0015', '0016', '0019', '0020', '0023', '0024', '0026', '0030', '0036'];

    protected ClientAdvanceService $advances;

    /**
     * Inject the advance service, which updates an advance when a return recovers its instalment.
     *
     * @param ClientAdvanceService $advances
     */
    public function __construct(ClientAdvanceService $advances) {
        $this->advances = $advances;
    }

    /**
     * SQL condition that keeps an advance's ledger rows off a return until the advance has been paid to the client: its
     * payment voucher is Approved. An advance with no voucher is only taken when it was posted before advances were posted
     * to the GL, as those were paid under the old process. Rows that are not advance rows are not affected. This is the
     * one place the rule is written; the return generation uses it too.
     *
     * @param string $alias the cb_landlord_account table or alias in the query
     */
    public static function advancePaidSql(string $alias): string {
        return "AND ({$alias}.advance_id IS NULL OR EXISTS (
            SELECT 1 FROM sys_pm_clients_advances_requisitions adv
            WHERE adv.id = {$alias}.advance_id
              AND (
                  EXISTS (SELECT 1 FROM cb_payment_vouchers_headers_new pv WHERE pv.id = adv.voucher_id AND pv.voucher_status = 'Approved')
                  OR (adv.voucher_id IS NULL AND NOT EXISTS (SELECT 1 FROM sys_gl_transactions g WHERE g.trans_details::text = 'advance_id:' || adv.id || ':principal'))
              )
        ))";
    }

    /**
     * Why a return cannot be reconciled, or null when it can.
     *
     * @param ReturnSummary $return
     */
    public function refusal(ReturnSummary $return): ?string {
        if ((int) $return->approved_status !== 1) {
            return 'This return is not approved yet.';
        }

        if ((int) $return->paid_status !== 0 || (int) $return->voucher_generated !== 0) {
            return 'This return already has a payment voucher, or is paid.';
        }

        if ($return->paid_owner_correction_pending) {
            return 'This return is waiting for a Paid Owner correction to be approved.';
        }

        if (!ReturnSummary::whereKey($return->id)->eligibleForVoucher()->exists()) {
            return 'This property return is paid through its merged return.';
        }

        return null;
    }

    /**
     * Why a return cannot take expenses or a charge because it has no RETURNS credit on the client account, or null when it has
     * one. A return approved before returns posted at approval has none: its payout cannot be posted, so changing its figure
     * would only leave it stuck. A merged return has no credit of its own, each property return in it must have one.
     *
     * @param ReturnSummary $return
     */
    public static function creditRefusal(ReturnSummary $return): ?string {
        $codes = $return->return_type === 'MASTERRETURN' ? ReturnSummary::where('parent_return_code', $return->return_code)->pluck('return_code')->all() : [(string) $return->return_code];
        $withCredit = $codes ? DB::table('cb_landlord_account')->where('entry_type_code', ReturnPostingService::RETURNS_CODE)->whereIn('return_code', $codes)->distinct()->count('return_code') : 0;

        if ($withCredit < count($codes) || !$codes) {
            return 'Return ' . $return->return_code . ' has no RETURNS credit on the client account: it was approved before returns posted at approval. Generate and approve it again.';
        }

        return null;
    }

    /**
     * The expenses already on the return: the debits the return generation reserved for it (and any added by an earlier
     * reconcile). They are part of its figure and cannot be taken off.
     *
     * @param ReturnSummary $return
     * @return Collection
     */
    public function lockedExpenses(ReturnSummary $return): Collection {
        return collect(DB::select("
            SELECT la.id, la.entry_type_code, la.entry_description, la.entry_particulars, la.debit_amount, la.entry_date, la.property_code, la.transaction_number
            FROM cb_landlord_account la
            WHERE la.return_code = ? AND la.debit_amount > 0
            ORDER BY la.id
        ", [$return->return_code]));
    }

    /**
     * The expenses posted since the return was generated that it could still take: unrecovered debits of its client, due up
     * to the return's month, that no other return has reserved, and posted after the return was generated. Expenses older
     * than the return were seen by the generation and left (they did not fit), so they are not late. Future advance
     * instalments are not due, so they do not appear. With $sinceReview only what was posted after the return was last
     * reconciled is returned: what the accountant saw at the last reconcile and left does not hold the voucher back.
     *
     * @param ReturnSummary $return
     * @param bool $lock lock the rows, for use inside reconcile()
     * @param bool $sinceReview only the expenses posted after the last reconcile
     * @return Collection
     */
    public function lateExpenses(ReturnSummary $return, bool $lock = false, bool $sinceReview = false): Collection {
        // The return generation never deducts from a utility return (RU): a client's expenses go on the rent return
        if ($return->return_type === 'UTILITYRETURN' || str_starts_with((string) $return->return_code, 'RU')) {
            return collect();
        }

        $clientId = $this->clientId($return);

        if (!$clientId) {
            return collect();
        }

        [$sql, $bindings] = $this->candidateSql($return, $clientId, $sinceReview);

        return collect(DB::select($sql . ' ORDER BY la.id' . ($lock ? ' FOR UPDATE OF la' : ''), $bindings));
    }

    /**
     * The expenses that were already on the client account, due, and not reserved by another return when this return was
     * generated, but that the generation did not take: one it left because it did not fit, or one the rule of the time did not
     * include (a registration fee tied to a property, on a merged return generated before a merged return took every client
     * expense). Same rule as lateExpenses() but dated up to the generation. They never hold the voucher back: the accountant
     * adds the ones that belong on this return.
     *
     * @param ReturnSummary $return
     * @param bool $lock lock the rows, for use inside reconcile()
     * @return Collection
     */
    public function olderExpenses(ReturnSummary $return, bool $lock = false): Collection {
        if ($return->return_type === 'UTILITYRETURN' || str_starts_with((string) $return->return_code, 'RU') || !$return->prepared_date) {
            return collect();
        }

        $clientId = $this->clientId($return);

        if (!$clientId) {
            return collect();
        }

        [$sql, $bindings] = $this->candidateSql($return, $clientId, false, true);

        return collect(DB::select($sql . ' ORDER BY la.id' . ($lock ? ' FOR UPDATE OF la' : ''), $bindings));
    }

    /**
     * How many late expenses still to reconcile (posted since the return was generated or last reconciled), and how much, each
     * of the given returns has, for the list.
     *
     * @param Collection $returns return summaries
     * @return array return id => ['count' => int, 'total' => float]
     */
    public function lateTotals(Collection $returns): array {
        return $this->rowTotals($returns, fn (ReturnSummary $return) => $this->lateExpenses($return, false, true));
    }

    /**
     * How many older expenses (see olderExpenses()), and how much, each of the given returns could still take, for the list.
     *
     * @param Collection $returns return summaries
     * @return array return id => ['count' => int, 'total' => float]
     */
    public function olderTotals(Collection $returns): array {
        return $this->rowTotals($returns, fn (ReturnSummary $return) => $this->olderExpenses($return));
    }

    /**
     * Count and total the rows a finder returns for each return. Clients with no open expense row at all are skipped with one
     * query, so the list does not run a query per return.
     *
     * @param Collection $returns return summaries
     * @param \Closure $find ReturnSummary => Collection of ledger rows
     * @return array return id => ['count' => int, 'total' => float]
     */
    protected function rowTotals(Collection $returns, \Closure $find): array {
        $codes = "'" . implode("','", self::EXPENSE_CODES) . "'";
        $clients = DB::table('sys_pm_clients')->whereIn('reference_number', $returns->pluck('landlord_code')->unique()->all())->pluck('id', 'reference_number');

        if ($clients->isEmpty()) {
            return [];
        }

        $withOpenRows = DB::table('cb_landlord_account as la')->whereIn('la.client_id', $clients->values()->all())
            ->where('la.debit_amount', '>', 0)->whereRaw('COALESCE(la.is_recovered, 0) != 1')->whereNull('la.return_code')
            ->whereRaw("la.entry_type_code IN ({$codes})")->distinct()->pluck('la.client_id')->flip();

        $totals = [];

        foreach ($returns as $return) {
            $clientId = $clients[$return->landlord_code] ?? null;

            if (!$clientId || !isset($withOpenRows[$clientId])) {
                continue;
            }

            $rows = $find($return);

            if ($rows->isNotEmpty()) {
                $totals[$return->id] = ['count' => $rows->count(), 'total' => round((float) $rows->sum('debit_amount'), 2)];
            }
        }

        return $totals;
    }

    /**
     * Add the ticked late expenses to the return. The return is locked first, every ticked row must still be one the return
     * could take, and together they cannot be more than the return's net. The caller's transaction holds it all.
     *
     * @param ReturnSummary $return
     * @param array $ledgerIds the cb_landlord_account ids the accountant ticked; none means the return was reviewed and nothing is added
     * @param int $userId
     * @param string $userName
     * @return array ['count' => int, 'total' => float, 'net_balance' => float, 'settled' => bool]
     * @throws ClientAccountException when the return cannot take them
     */
    public function reconcile(ReturnSummary $return, array $ledgerIds, int $userId, string $userName): array {
        $return = ReturnSummary::whereKey($return->id)->lockForUpdate()->firstOrFail();

        if ($message = $this->refusal($return)) {
            throw new ClientAccountException($message);
        }

        if ($message = self::creditRefusal($return)) {
            throw new ClientAccountException($message);
        }

        $ledgerIds = array_values(array_unique(array_map('intval', $ledgerIds)));

        // Nothing ticked is a review: the accountant has looked at what was posted since and chooses to add none of it
        if (empty($ledgerIds)) {
            $return->update(['reconciled_by' => mb_substr($userName, 0, 255), 'reconciled_at' => now()]);

            return ['count' => 0, 'total' => 0.0, 'net_balance' => round((float) $return->net_balance, 2), 'settled' => false];
        }

        // Everything the return could take: posted since generation (reviewed or not) and the older expenses the generation left
        $late = $this->lateExpenses($return, true)->concat($this->olderExpenses($return, true))->keyBy('id');
        $chosen = collect($ledgerIds)->map(fn ($id) => $late[$id] ?? null);

        if ($chosen->contains(null)) {
            throw new ClientAccountException('One of the expenses ticked can no longer be added to this return. Reload the page and try again.');
        }

        $total = round((float) $chosen->sum('debit_amount'), 2);
        $net = round((float) $return->net_balance, 2);

        if ($total > $net) {
            throw new ClientAccountException('The expenses ticked (' . number_format($total, 2) . ') are more than the return (' . number_format($net, 2) . ').');
        }

        $code = (string) $return->return_code;
        $isMaster = $return->return_type === 'MASTERRETURN';
        $first = DB::table('cb_returns_clients')->where('return_code', $code)->orderBy('id')->first();
        $names = DB::table('sys_set_invoiceable_items')->whereIn('billing_code', $chosen->pluck('entry_type_code')->unique()->all())->pluck('item_name', 'billing_code');

        foreach ($chosen as $row) {
            if ($isMaster) {
                $this->insertMasterLine($return, $row, $userId);
            } else {
                $this->insertPropertyLine($return, $row, $first, (string) ($names[$row->entry_type_code] ?? $row->entry_description), $userId);
            }
        }

        DB::table('cb_landlord_account')->whereIn('id', $chosen->pluck('id')->all())->update([
            'return_code' => $code,
            'is_recovered' => 1,
            'recovery_year' => $return->year,
            'recovery_month' => $return->month,
            'recovery_server_time' => now(),
        ]);

        // A late advance instalment is paid by this return: update the advance and its GL, under a key of its own so the
        // approval's advance journal for the same return does not hide it
        $this->advances->recoverFromReturn($chosen, $code . '/RC' . $chosen->first()->id, $userId);

        $newNet = round($net - $total, 2);

        $return->update([
            'total_debit' => round((float) $return->total_debit + $total, 2),
            'net_amount' => round((float) $return->net_amount - $total, 2),
            'net_balance' => $newNet,
            'reconciled_by' => mb_substr($userName, 0, 255),
            'reconciled_at' => now(),
            'reconciled_total' => round((float) ($return->reconciled_total ?? 0) + $total, 2),
        ]);

        $settled = $newNet <= 0;

        if ($settled) {
            $this->settleWithoutVoucher($return);
        }

        Log::info('ReturnReconciliationService: expenses added to the return', ['return_code' => $code, 'count' => $chosen->count(), 'total' => $total, 'net_balance' => $newNet, 'user_id' => $userId]);

        return ['count' => $chosen->count(), 'total' => $total, 'net_balance' => $newNet, 'settled' => $settled];
    }

    /**
     * Flag a return the expenses used up as paid, as a payout would, so it leaves the list: there is no cheque to write.
     * A merged return's property returns are flagged with it, and the invoices on them are marked processed.
     *
     * @param ReturnSummary $return the return whose net is now nil
     */
    protected function settleWithoutVoucher(ReturnSummary $return): void {
        $code = (string) $return->return_code;
        $isMaster = $return->return_type === 'MASTERRETURN';
        $codes = $isMaster ? ReturnSummary::where('parent_return_code', $code)->pluck('return_code')->all() : [];

        ReturnSummary::where('id', $return->id)->update(['paid_status' => 1, 'amount_paid' => 0]);

        if ($isMaster) {
            ReturnSummary::where('parent_return_code', $code)->where('paid_status', 0)->update(['paid_status' => 1, 'amount_paid' => DB::raw('net_balance')]);
        }

        DB::table('sys_pm_debtors_invoices')
            ->whereIn('id', DB::table('cb_returns_clients')->whereIn('return_code', array_merge([$code], $codes))->whereNotNull('invoice_id')->select('invoice_id'))
            ->update(['processed' => 'Yes']);
    }

    /**
     * The client the return belongs to, found without the user's zone restrictions.
     *
     * @param ReturnSummary $return
     */
    protected function clientId(ReturnSummary $return): ?int {
        $id = DB::table('sys_pm_clients')->where('reference_number', $return->landlord_code)->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * The query for the expenses a return could take, by the rule the return generation uses.
     * - A merged return takes the client's expenses with no property and those of the batch's properties, except the
     *   paid-owner and recovery debits (they stay with their property's own return).
     * - A property return of a client with a merge batch takes only the expenses tied to its property.
     * - Any other return takes all the client's expenses.
     *
     * @param ReturnSummary $return
     * @param int $clientId
     * @param bool $sinceReview only the expenses posted after the last reconcile
     * @param bool $older the expenses posted up to the generation instead of after it
     * @return array [sql, bindings]
     */
    protected function candidateSql(ReturnSummary $return, int $clientId, bool $sinceReview, bool $older = false): array {
        $codes = "'" . implode("','", self::EXPENSE_CODES) . "'";
        $isMaster = $return->return_type === 'MASTERRETURN';
        $bindings = [(string) $return->return_code, $clientId];
        $paidOwnerHold = '';
        $advance = self::advancePaidSql('la');

        if ($isMaster) {
            $ownCodes = "'" . implode("','", MergedReturnService::PROPERTY_RETURN_ONLY_CODES) . "'";
            $scope = "AND (la.property_id IS NULL OR (la.entry_type_code NOT IN ({$ownCodes}) AND la.property_id IN (
                        SELECT p.id FROM sys_pm_properties p JOIN cb_returns_summary child ON child.property_code = p.reference_number
                        WHERE child.parent_return_code = ?)))";
            $bindings[] = (string) $return->return_code;
            $due = "((la.year = ? AND la.month = ?) OR (la.year * 100 + la.month < ? AND (la.advance_id IS NOT NULL OR la.entry_type_code = '0023')))";
        } else {
            $hasBatch = DB::table('cb_returns_merge_batches')->where('landlord_id', $clientId)->exists();
            $scope = '';

            if ($hasBatch) {
                // As the generation does for a property of a client with a batch: the expenses tied to the property, and for a
                // property that is in the batch only the paid-owner and recovery debits (the rest are on the merged return)
                $ownCodes = "'" . implode("','", MergedReturnService::PROPERTY_RETURN_ONLY_CODES) . "'";
                $scope = "AND la.property_id = ? AND (la.entry_type_code IN ({$ownCodes}) OR NOT EXISTS (
                            SELECT 1 FROM cb_returns_merge_batch_items mbi WHERE mbi.property_id = la.property_id))";
                $bindings[] = (int) DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('id');
            }

            $paidOwnerHold = 'AND NOT (' . PaidOwnerReturnCorrectionService::reservedForUnpaidPayoutSql() . ')';
            $due = "((la.year = ? AND la.month = ?) OR (la.year * 100 + la.month < ? AND (la.advance_id IS NOT NULL OR la.entry_type_code IN ('0023', '0007') OR (la.entry_type_code = '0024' AND la.transaction_number LIKE 'REC-%'))))";

            if (in_array($return->return_type, ['MINIRETURN', 'UTILITYRETURN'], true)) {
                $advance = 'AND la.advance_id IS NULL';
            }
        }

        array_push($bindings, (int) $return->year, (int) $return->month, (int) $return->year * 100 + (int) $return->month);

        // Posted after the return was generated, or after it was last reconciled
        $since = collect([$return->prepared_date, $sinceReview ? $return->reconciled_at : null])->filter()->max();
        $sinceSql = '';

        if ($older) {
            $sinceSql = 'AND la.entry_date <= CAST(? AS timestamp)';
            $bindings[] = $return->prepared_date->format('Y-m-d H:i:s');
        } elseif ($since) {
            $sinceSql = 'AND la.entry_date > CAST(? AS timestamp)';
            $bindings[] = $since->format('Y-m-d H:i:s');
        }

        $sql = "
            SELECT la.id, la.entry_type_code, la.entry_description, la.entry_particulars, la.debit_amount, la.entry_date, la.property_code,
                   la.property_id, la.client_id, la.advance_id, la.schedule_id, la.transaction_number, la.payment_ref, la.payment_ref_type,
                   la.year, la.month
            FROM cb_landlord_account la
            CROSS JOIN (SELECT CAST(? AS varchar) AS return_code) b
            WHERE la.client_id = ?
              AND la.debit_amount > 0
              AND COALESCE(la.is_recovered, 0) != 1
              AND la.return_code IS NULL
              AND la.entry_type_code IN ({$codes})
              {$scope}
              {$paidOwnerHold}
              {$advance}
              AND {$due}
              {$sinceSql}";

        return [$sql, $bindings];
    }

    /**
     * Add one expense to a property return as a deduction line, in the shape the return generation uses.
     *
     * @param ReturnSummary $return
     * @param object $row the ledger row
     * @param object|null $first the return's first line, for the zone fields
     * @param string $name the expense's name
     * @param int $userId
     */
    protected function insertPropertyLine(ReturnSummary $return, object $row, ?object $first, string $name, int $userId): void {
        DB::table('cb_returns_clients')->insert([
            'return_code' => $return->return_code,
            'return_period' => (int) $return->return_period,
            'transaction_number' => $row->transaction_number,
            'transaction_date' => now()->format('d-M-Y'),
            'entry_description' => $name,
            'entry_type' => $name,
            'dr_cr' => 'DR',
            'property_code' => $return->property_code,
            'net_amount' => $row->debit_amount,
            'narration' => $row->entry_particulars ?: $row->entry_description,
            'property_id' => $first->property_id ?? $row->property_id,
            'client_id' => $row->client_id,
            'zone_id' => $first->zone_id ?? null,
            'field_officer_id' => $first->field_officer_id ?? null,
            'zone_supervisor_id' => $first->zone_supervisor_id ?? null,
            'zone_manager_id' => $first->zone_manager_id ?? null,
            'return_id' => $return->return_id,
            'deduction_point_2' => null,
            'is_commissionable' => 'No',
            'transaction_source' => ReturnPostingService::SOURCE_LEDGER,
            'server_time' => now(),
            'user_id' => $userId,
            'source_date' => $row->entry_date,
            'transaction_ref' => trim(($row->payment_ref ?? '') . ' ' . ($row->payment_ref_type ?? '')),
        ]);
    }

    /**
     * Add one expense to a merged return's "Less" list, in the shape the merged return generation uses.
     *
     * @param ReturnSummary $return the merged return
     * @param object $row the ledger row
     * @param int $userId
     */
    protected function insertMasterLine(ReturnSummary $return, object $row, int $userId): void {
        DB::table('cb_returns_clients')->insert([
            'return_code' => $return->return_code,
            'return_period' => (int) $return->return_period,
            'transaction_number' => '',
            'transaction_date' => now()->format('d-M-Y'),
            'entry_description' => 'DEDUCTION',
            'entry_type' => 'Advance Payments-From Landlord Acc',
            'narration' => $row->entry_particulars ?: $row->entry_description,
            'transaction_ref' => trim(($row->payment_ref ?? '') . ' ' . ($row->payment_ref_type ?? '')) ?: null,
            'source_date' => $row->entry_date,
            'property_code' => (string) ($row->property_code ?? ''),
            'dr_cr' => 'DR',
            'amount_text' => number_format((float) $row->debit_amount, 2, '.', ''),
            'amount_payable_landlord' => 0,
            'amount_payable_tenant' => 0,
            'residual_debit' => (float) $row->debit_amount,
            'residual_credit' => 0,
            'net_amount' => (float) $row->debit_amount,
            'remarks' => 'Payment OK',
            'transaction_source' => ReturnPostingService::SOURCE_LEDGER,
            'vat_amount' => 0,
            'commission_amount' => 0,
            'property_id' => $row->property_id,
            'client_id' => $row->client_id,
            'return_id' => $return->return_id,
            'server_time' => now(),
            'user_id' => $userId,
        ]);
    }
}
