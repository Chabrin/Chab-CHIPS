<?php

namespace App\Services;

use App\Exceptions\ClientAccountException;
use App\Models\AuditLogs;
use App\Traits\ReturnsDeductionsTrait;
use App\Traits\ReturnsPayThresholdTrait;
use App\Traits\ReturnsRentLinesTrait;
use App\Traits\ReturnsSummaryTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Financial posting hooks refresh only existing, unpaid and unapproved returns.
 * Run at the end of the source transaction so the posting and revised return are
 * committed together. No background scheduler or separate generation is needed.
 * Returns made by the old system are never refreshed; staff rebuild them with Generate Return.
 */
class ReturnFinancialRefreshService
{
    use ReturnsRentLinesTrait, ReturnsPayThresholdTrait, ReturnsDeductionsTrait, ReturnsSummaryTrait;

    public function __construct(private ReturnApprovalWorkflowService $approvals) {}

    public static function available(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable('cb_returns_summary');
    }

    /** Source invoice changes may change its own period, later collections and the next rent threshold. */
    public function invoiceChanged(object $invoice, string $reason, int $actor = 0): void
    {
        $this->invoicesChanged([$invoice], $reason, $actor);
    }

    /** Batch calling sites group by property rather than recalculating for every invoice. */
    public function invoicesChanged(iterable $invoices, string $reason, int $actor = 0): void
    {
        if (!self::available()) return;
        $periods = [];
        foreach ($invoices as $invoice) {
            if (empty($invoice->property_id) || empty($invoice->returns_period)) continue;
            if (isset($invoice->debtor_type_id) && (string) $invoice->debtor_type_id !== '2') continue;
            $property = (int) $invoice->property_id;
            $period = CarbonImmutable::parse($invoice->returns_period)->format('Ym');
            $periods[$property] = min($periods[$property] ?? $period, $period);
        }
        ksort($periods);
        foreach ($periods as $property => $period) {
            $this->propertyChanged($property, $period, $reason, $actor);
        }
    }

    /** The source posting's first eligible month; later existing drafts may contain its arrears or deductions. */
    public function propertyChanged(int $propertyId, string $firstPeriod, string $reason, int $actor = 0): void
    {
        if (!$propertyId || !preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $firstPeriod)
            || !self::available()) return;

        try {
            DB::transaction(function () use ($propertyId, $firstPeriod, $reason, $actor) {
                $property = DB::table('sys_pm_properties')->where('id', $propertyId)->lockForUpdate()->first();
                if (!$property) return;

                // Lock in the same order as manual generation; approvals also lock the return before acting.
                $returns = DB::table('cb_returns_summary')->where('property_code', $property->reference_number)
                    ->where('return_period', '>=', $firstPeriod)
                    ->whereIn('return_type', ['MAINRETURN', 'UTILITYRETURN', 'MINIRETURN'])
                    ->where('approved_status', '!=', 1)->where('paid_status', '!=', 1)
                    ->where(fn ($q) => $q->whereNull('parent_return_code')->orWhere('parent_return_code', ''))
                    ->orderBy('return_period')->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn ($row) => $this->mutable($row));
                $oldSystem = $this->oldSystemCodes($returns->pluck('return_code')->all());
                $returns = $returns->reject(fn ($row) => in_array($row->return_code, $oldSystem, true));

                foreach ($returns->groupBy('return_period') as $period => $monthly) {
                    foreach ($monthly->groupBy(fn ($r) => (int) substr(ltrim($r->return_code, 'RU'), 0, 1))->sortKeys() as $sequence => $group) {
                        if ($sequence >= 1 && $sequence <= 9) {
                            $this->refreshGroup($propertyId, (string) $period, (int) $sequence, $group, $reason, $actor);
                        }
                    }
                }
            }, 3);
        } catch (\Throwable $e) {
            Log::error('Financial return refresh failed', ['property_id' => $propertyId, 'first_period' => $firstPeriod, 'reason' => $reason, 'exception' => $e]);
            throw new ClientAccountException('The financial transaction could not complete because the return for property ID '.$propertyId.' could not refresh. Please contact Accounts support before retrying.', 0, $e);
        }
    }

    /** Account-level entries can be eligible on a client's properties, but never another client's returns. */
    public function clientChanged(int $clientId, ?int $propertyId, string $period, string $reason, int $actor = 0): void
    {
        if (!self::available()) return;
        if ($propertyId) {
            $this->propertyChanged($propertyId, $period, $reason, $actor);
            return;
        }
        foreach (DB::table('sys_pm_properties')->where('client_id', $clientId)->orderBy('id')->pluck('id') as $id) {
            $this->propertyChanged((int) $id, $period, $reason, $actor);
        }
    }

    private function mutable(object $row): bool
    {
        return (int) $row->approved_status !== 1 && (int) $row->paid_status !== 1
            && empty($row->is_merged) && empty($row->parent_return_code)
            && empty($row->paid_owner_correction_pending) && (int) ($row->voucher_generated ?? 0) !== 1
            && empty($row->voucher_number) && (float) ($row->transaction_amount ?? 0) == 0;
    }

    /**
     * The returns the old system made: its lines have no creation time, every line made here has one. Their lines cannot
     * be swapped one by one (the commission is a line of its own, and an agreement without a client gives another return
     * code), so they are left as they are until staff generate them again.
     *
     * @param array $codes return codes to check
     */
    private function oldSystemCodes(array $codes): array {
        return DB::table('cb_returns_clients')->whereIn('return_code', $codes)->whereNull('server_time')->distinct()->pluck('return_code')->all();
    }

    /**
     * Whether lines these returns had are now built under another return code (the agreement got a client or changed it, or
     * the utilities were split off). A refresh would remove them here and put them nowhere. A line that is simply no
     * longer due (invoice cancelled, payment recalled) comes back under no code at all and is not counted.
     *
     * @param Collection $before lines before the refresh, grouped by return code
     * @param array $codes codes of the returns being refreshed
     * @param CarbonImmutable $date first day of the return month
     * @param int $propertyId
     * @param int $sequence 1 for the main return, 2 to 9 for a mini return
     * @param int $actor
     */
    private function linesMovedToAnotherCode(Collection $before, array $codes, CarbonImmutable $date, int $propertyId, int $sequence, int $actor): bool {
        $kept = DB::table('cb_returns_clients')->whereIn('return_code', $codes)->whereNotNull('invoice_id')->pluck('invoice_id');
        $missing = $before->flatten(1)->pluck('invoice_id')->filter()->diff($kept)->unique()->values()->all();
        if (!$missing) return false;

        $elsewhere = fn () => DB::table('cb_returns_clients')->where('return_period', (int) $date->format('Ym'))
            ->whereIn('invoice_id', $missing)->whereNotIn('return_code', $codes)->count();
        $already = $elsewhere();
        // Build the lines once more without the limit to these codes, only to see where they go, and undo it.
        DB::beginTransaction();
        try {
            $this->insertRentLines($date->format('Ym'), $date->toDateString(), $date->day(5)->format('d-M-Y'), $this->getNextReturnIdBase(),
                $actor, $date->format('F'), $date->year, $propertyId, $sequence);

            return $elsewhere() > $already;
        } finally {
            DB::rollBack();
        }
    }

    private function refreshGroup(int $propertyId, string $period, int $sequence, Collection $returns, string $reason, int $actor): void
    {
        $codes = $returns->pluck('return_code')->all();
        $ids = $returns->pluck('id')->all();
        $date = CarbonImmutable::createFromFormat('!Ym', $period);
        $displayDate = $date->day(5)->format('d-M-Y');
        $before = DB::table('cb_returns_clients')->whereIn('return_code', $codes)->orderBy('id')->lockForUpdate()->get()->groupBy('return_code');

        // A savepoint lets an unchanged refresh leave the original rows and reservations untouched.
        DB::beginTransaction();
        try {
            $this->takenRecoveryRows = [];
            $reserved = DB::table('cb_money_recoveries')->whereIn('return_id', $ids)->lockForUpdate()->get();
            // Only release traceable source reservations. Preserve legacy/manual lines whose source cannot be identified.
            $landlordRows = DB::table('cb_landlord_account')->whereIn('return_code', $codes)
                ->where(fn ($q) => $q->where('is_recovered', '!=', 1)->orWhereNull('is_recovered'))->lockForUpdate()->get();
            $deleteIds = [];
            $releaseRecoveryIds = [];
            $releaseLandlordIds = [];
            foreach ($before as $code => $lines) {
                foreach ($lines as $line) {
                    $class = $line->entry_type === 'Recoveries' ? 'DR'
                        : ($sequence === 1 && $line->entry_type === 'OTHER PAYMENTS/DEPOSITS' ? 'CR' : null);
                    $matched = $class ? $reserved->filter(fn ($r) => $r->transaction_class === $class
                        && (string) $r->transaction_number === (string) $line->transaction_number
                        && (int) $r->unit_id === (int) $line->unit_id && (int) $r->tenant_id === (int) $line->tenant_id) : collect();
                    $matchedLandlord = $line->transaction_source === 'LANDLORD ACCOUNT'
                        ? $landlordRows->filter(fn ($r) => $r->return_code === $code && (string) $r->transaction_number === (string) $line->transaction_number) : collect();
                    if ($line->invoice_id || $line->entry_type === 'COMMISSION' || $matched->isNotEmpty() || $matchedLandlord->isNotEmpty()) {
                        $deleteIds[] = $line->id;
                        array_push($releaseRecoveryIds, ...$matched->pluck('id')->all());
                        array_push($releaseLandlordIds, ...$matchedLandlord->pluck('id')->all());
                    }
                }
            }
            DB::table('cb_money_recoveries')->whereIn('id', array_unique($releaseRecoveryIds))->update(['return_id' => null]);
            DB::table('cb_landlord_account')->whereIn('id', array_unique($releaseLandlordIds))
                ->update(['return_code' => null, 'recovery_year' => null, 'recovery_month' => null, 'recovery_server_time' => null]);
            DB::table('cb_returns_clients')->whereIn('id', $deleteIds)->delete();

            $this->insertRentLines($period, $date->toDateString(), $displayDate, $this->getNextReturnIdBase(),
                $actor, $date->format('F'), $date->year, $propertyId, $sequence, $codes);
            if ($this->linesMovedToAnotherCode($before, $codes, $date, $propertyId, $sequence, $actor)) {
                DB::rollBack();
                Log::warning('Landlord return not refreshed: its lines now belong under another return code. Generate the return again.', ['return_codes' => $codes, 'reason' => $reason]);
                return;
            }
            $raw = DB::table('cb_returns_clients')->whereIn('return_code', $codes)->whereNotNull('invoice_id')->get()->keyBy('id');
            // Unlinked legacy rent cannot be reconciled to a regenerated invoice safely. Never double-pay it.
            $legacyRent = $before->flatten(1)->filter(fn ($r) => !$r->invoice_id && in_array($r->entry_type, ['RENT CURRENT', 'RENT ARREARS'], true));
            foreach ($legacyRent as $legacy) {
                if ($raw->contains(fn ($r) => $r->return_code === $legacy->return_code && $r->entry_type === $legacy->entry_type
                    && (string) $r->unit_code === (string) $legacy->unit_code && (string) $r->tenant_name === (string) $legacy->tenant_name)) {
                    throw new \RuntimeException('Existing legacy rent is not linked to an invoice on return '.$legacy->return_code.'. Reconcile the legacy line before refreshing.');
                }
            }
            if ($sequence === 1) {
                $this->updatePayThresholds($period, $date->toDateString(), $date->subMonth()->toDateString(), $propertyId, $codes);
                $this->preserveOverrides($before, $raw);
            }

            // Exactly the existing rent/mini deduction and recovery rules, limited to mutable codes.
            foreach ($returns as $return) {
                $code = $return->return_code;
                if (str_starts_with($code, 'RU')) continue;
                $this->insertAdvancePaymentLines($period, $displayDate, $actor, $date->year, $date->month, $propertyId, $code);
                if ($sequence === 1) {
                    $this->insertAdvancePaymentLines($period, $displayDate, $actor, $date->year, $date->month, $propertyId, $code, true);
                }
            }
            if ($sequence === 1) {
                $this->insertCollectionLines($period, $displayDate, $actor, $date->year, $date->month, $propertyId, $codes);
            }
            foreach ($returns as $return) {
                if (str_starts_with($return->return_code, 'RU')) continue;
                $this->insertRecoveryLines($period, $displayDate, $actor, $date->year, $date->month, $propertyId, $return->return_code);
                $this->insertCommissionLines($period, $displayDate, $actor, $propertyId, $return->return_code);
            }
            $this->linkTakenRecoveries();

            $changed = [];
            foreach ($returns as $return) {
                $code = $return->return_code;
                $prior = $before->get($code, collect());
                $retained = $prior->whereNotIn('id', $deleteIds)->filter(fn ($r) => !$r->invoice_id && !empty($r->transaction_number));
                $fresh = DB::table('cb_returns_clients')->where('return_code', $code)->whereNotIn('id', $prior->pluck('id'))->get();
                foreach ($retained as $legacy) {
                    if ($fresh->contains(fn ($r) => $this->lineKey($r) === $this->lineKey($legacy))) {
                        throw new \RuntimeException('A legacy financial entry would be duplicated on return '.$code.'. Reconcile its source before refreshing.');
                    }
                }
                $this->restoreRemarks($code, $prior);
                // Preserve both the summary id and the original legacy return_id used by its lines.
                if ($return->return_id !== null) DB::table('cb_returns_clients')->where('return_code', $code)->update(['return_id' => $return->return_id]);
                $after = DB::table('cb_returns_clients')->where('return_code', $code)->get();
                $totals = $this->calculateTotals($code);
                if ($this->fingerprint($prior) !== $this->fingerprint($after)
                    || collect($totals)->contains(fn ($value, $key) => abs((float) $value - (float) ($return->$key ?? 0)) > 0.00001)) {
                    $changed[] = [$return, $totals];
                }
            }

            if (!$changed) {
                DB::rollBack();
                return;
            }
            foreach ($changed as [$return, $totals]) {
                DB::table('cb_returns_summary')->where('id', $return->id)->update($totals);
                $this->returnToChecker($return, $reason, $actor);
                Log::info('Automatically refreshed landlord return', ['return_code' => $return->return_code, 'reason' => $reason, 'actor' => $actor]);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            $this->takenRecoveryRows = [];
        }
    }

    /** Keep explicitly marked recovery/override decisions, but use the new invoice amounts. */
    private function preserveOverrides(Collection $before, Collection $raw): void
    {
        $old = $before->flatten(1)->filter(fn ($r) => $r->invoice_id && ($r->payable_status_reason || ((int) $r->payable_status === 3 && (!empty($r->auth_2m) || !empty($r->auth_un)))))
            ->keyBy(fn ($r) => $r->return_code.':'.$r->invoice_id);
        foreach ($raw as $line) {
            if ($line->entry_type !== 'RENT CURRENT') continue;
            $prior = $old->get($line->return_code.':'.$line->invoice_id);
            if (!$prior) continue;
            $values = ['payable_status' => $prior->payable_status, 'payable_status_reason' => $prior->payable_status_reason, 'auth_2m' => $prior->auth_2m, 'auth_un' => $prior->auth_un];
            if (in_array((int) $prior->payable_status, [1, 2, 3], true)) {
                $values += ['net_amount' => $line->amount_payable_landlord, 'commission_amount' => $line->commission_amount, 'vat_amount' => $line->vat_amount];
            }
            DB::table('cb_returns_clients')->where('id', $line->id)->update($values);
        }
    }

    private function lineKey(object $r): string
    {
        if ($r->invoice_id) return json_encode([(int) $r->invoice_id, (string) $r->entry_type, (string) $r->dr_cr]);
        return json_encode([(string) $r->entry_type, (string) $r->transaction_number, (int) $r->unit_id, (int) $r->tenant_id, (string) $r->dr_cr, (string) $r->transaction_source]);
    }

    private function restoreRemarks(string $code, Collection $old): void
    {
        $new = DB::table('cb_returns_clients')->where('return_code', $code)->orderBy('id')->get();
        $groups = $old->whereNotIn('id', $new->pluck('id'))->groupBy(fn ($r) => $this->lineKey($r));
        foreach ($new as $line) {
            if ($old->contains('id', $line->id)) continue;
            $prior = $groups->get($this->lineKey($line))?->shift();
            if (!$prior || $prior->id === $line->id) continue;
            DB::table('cb_returns_clients')->where('id', $line->id)->update([
                'id' => $prior->id, 'remarks' => $prior->remarks, 'unit_seq_id' => $prior->unit_seq_id,
            ]);
        }
    }

    /** Compare the actual payable figures/eligibility and line membership, not regenerated ids or timestamps. */
    private function fingerprint(Collection $lines): array
    {
        return $lines->map(fn ($r) => json_encode([
            $this->lineKey($r), (float) $r->net_amount, (float) $r->amount_payable_landlord,
            (float) $r->commission_amount, (float) $r->vat_amount, (int) $r->payable_status,
            (string) $r->payable_status_reason, (float) $r->pay_percentage,
        ]))->sort()->values()->all();
    }

    private function calculateTotals(string $code): array
    {
        $fields = $this->returnFinancialAggregates();
        $select = implode(', ', array_map(fn ($key, $expr) => "$expr AS $key", array_keys($fields), array_values($fields)));
        return (array) DB::table('cb_returns_clients as rc')->where('rc.return_code', $code)
            ->whereRaw("COALESCE(rc.entry_type, '') <> 'COMMISSION'")->selectRaw($select)->first();
    }

    /** Call for an existing direct line override as well, only when the decision actually changed. */
    public function lineDecisionChanged(object $return, string $reason, int $actor): void
    {
        if (!$this->mutable($return)) return;
        DB::table('cb_returns_summary')->where('id', $return->id)->update($this->calculateTotals($return->return_code));
        $this->returnToChecker($return, $reason, $actor);
    }

    private function returnToChecker(object $return, string $reason, int $actor): void
    {
        if ($actor && Schema::hasTable('cb_audit_logs')) {
            AuditLogs::create(['table_name' => 'cb_returns_summary', 'record_id' => $return->id, 'operation' => 'automatic_return_refresh',
                'user_id' => $actor ?: null, 'old_data' => ['net_amount' => $return->net_amount],
                'new_data' => ['reason' => $reason, 'net_amount' => DB::table('cb_returns_summary')->where('id', $return->id)->value('net_amount')]]);
        }
        if (!Schema::hasTable('cb_approval_items')) return;
        $item = DB::table('cb_approval_items')->where('item_type', ReturnApprovalWorkflowService::ITEM_TYPE)
            ->where('item_id', $return->id)->lockForUpdate()->first();
        if (!$item || !in_array($item->status, ['Pending', 'InProgress'], true)) return;
        $levels = $this->approvals->levels($item);
        $checker = ($levels[1] ?? []) === [ReturnApprovalWorkflowService::SEAT_FIELD_OFFICER] ? 2 : 1;
        $current = $this->approvals->effectiveLevel($item);
        // A manually returned item awaiting its preparer's corrections is not automatically forwarded.
        if ($current < $checker) return;
        $this->approvals->reopenFrom((int) $item->id, $checker);
        // Financial event actor is recorded at level zero, not as a reviewer or preparer.
        $actorRow = $this->approvals->recordActor((int) $item->id, 0, $actor, 'Pending');
        $actions = DB::table('cb_approval_actions')->where('approval_item_id', $item->id);
        $sequence = (int) $actions->max('sequence_number') + 1;
        $actions->update(['is_current' => 0]);
        $action = DB::table('cb_approval_actions')->insertGetId([
            'item_approver_id' => $actorRow, 'approval_item_id' => $item->id, 'actor_id' => $actor,
            'from_level' => $current, 'to_level' => $checker, 'returned_to_level' => $checker,
            'action' => 'Returned', 'comments' => 'Automatically refreshed: '.$reason.'. Revised figures require verification.',
            'metadata' => json_encode(['automatic_return_refresh' => true, 'reason' => $reason]),
            'action_timestamp' => now(), 'sequence_number' => $sequence,
            'is_current' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cb_approval_items')->where('id', $item->id)->update(['current_level' => $checker, 'status' => 'InProgress', 'updated_at' => now()]);
        DB::table('cb_returns_summary')->where('id', $return->id)->update(['approved_status' => 0, 'checked_by' => null, 'checked_status' => 0, 'checked_date' => null]);
        app(ReturnApprovalInbox::class)->transition($item, $action, $checker, $actor, returned: true, refreshReason: $reason);
    }
}
