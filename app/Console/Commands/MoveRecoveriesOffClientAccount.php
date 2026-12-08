<?php

namespace App\Console\Commands;

use App\Exceptions\ClientAccountException;
use App\Models\Recovery;
use App\Models\ReturnSummary;
use App\Services\RecoveryService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Moves the recoveries that were posted to the client account off it. Until now confirming one of the five recovery
 * reasons (Paid Owner, Sat Deposit, Overpaid, Absconded, Paid Vacant) debited the client's account (codes 0007 and 0024, with a
 * REC- reference). The old system never did: the deduction was a Recoveries line on the return, taken from the tenant account.
 *
 * For every such debit still on the client account:
 *  - not yet on a return: the debit goes and the deduction is recorded for the return of the month it was confirmed in;
 *  - on a return that is not approved yet: the debit goes, the return's line becomes a tenant-account line, and the deduction
 *    is recorded as taken by that return (regenerating it frees the deduction and the new return takes it again);
 *  - on an approved return: the debit goes, the return's line becomes a tenant-account line, the return's RETURNS credit is
 *    lowered by the same amount (the client's balance does not change) and the deduction is recorded as taken by it.
 * A preview by default; --apply makes the changes, one row at a time, each all or nothing. Safe to run again.
 */
class MoveRecoveriesOffClientAccount extends Command
{
    protected $signature = 'recoveries:move-off-client-account {--apply : Make the changes (otherwise only a preview is shown)}';

    protected $description = 'Take confirmed recoveries off the client account and put them on the returns as tenant-account deductions (preview unless --apply)';

    /**
     * Preview or move the recoveries.
     *
     * @param RecoveryService $recoveries
     */
    public function handle(RecoveryService $recoveries): int
    {
        $apply = (bool) $this->option('apply');
        $rows = DB::table('cb_landlord_account')->whereIn('entry_type_code', ['0007', '0024'])->where('transaction_number', 'like', 'REC-%')
            ->where('debit_amount', '>', 0)->orderBy('id')->get();

        if ($rows->isEmpty()) {
            $this->info('No recovery is posted to a client account. Nothing to do.');

            return self::SUCCESS;
        }

        $table = [];
        $counts = ['free' => 0, 'unapproved' => 0, 'approved' => 0, 'skipped' => 0];

        foreach ($rows as $row) {
            $plan = $this->plan($row);

            if ($plan['action'] === 'skip') {
                $counts['skipped']++;
                $table[] = [$row->id, $row->transaction_number, $row->entry_type_code, number_format((float) $row->debit_amount, 2), $row->return_code ?: '-', 'SKIPPED: ' . $plan['why']];
                continue;
            }

            if ($apply) {
                try {
                    DB::transaction(fn () => $this->move($row, $plan, $recoveries));
                } catch (ClientAccountException $e) {
                    $counts['skipped']++;
                    $table[] = [$row->id, $row->transaction_number, $row->entry_type_code, number_format((float) $row->debit_amount, 2), $row->return_code ?: '-', 'FAILED: ' . $e->getMessage()];
                    continue;
                }
            }

            $counts[$plan['action']]++;
            $table[] = [$row->id, $row->transaction_number, $row->entry_type_code, number_format((float) $row->debit_amount, 2), $row->return_code ?: '-', ($apply ? 'moved: ' : 'would move: ') . $plan['label']];
        }

        $this->table(['Ledger id', 'Recovery', 'Code', 'Amount', 'Return', 'Result'], $table);
        $this->info(($apply ? 'Moved' : 'Would move') . ": {$counts['free']} not on a return, {$counts['unapproved']} on an unapproved return, {$counts['approved']} on an approved return. Skipped: {$counts['skipped']}.");

        if (!$apply) {
            $this->line('Preview only. Run with --apply to make the changes.');
        }

        return self::SUCCESS;
    }

    /**
     * Work out what moving one debit involves, or why it cannot be moved.
     *
     * @param object $row the client ledger row
     * @return array ['action' => free|unapproved|approved|skip, 'why' => string, 'label' => string, 'recovery' => Recovery, 'return' => ReturnSummary|null, 'credit_id' => int (approved only)]
     */
    protected function plan(object $row): array
    {
        $recovery = Recovery::where('ref_number', $row->transaction_number)->first();

        if (!$recovery) {
            return ['action' => 'skip', 'why' => 'no recovery record with this reference'];
        }

        if (!$row->return_code) {
            return ['action' => 'free', 'label' => 'recorded for ' . $row->year . '/' . str_pad((string) $row->month, 2, '0', STR_PAD_LEFT), 'recovery' => $recovery, 'return' => null];
        }

        $return = ReturnSummary::where('return_code', $row->return_code)->first();
        $line = DB::table('cb_returns_clients')->where('return_code', $row->return_code)->where('transaction_number', $row->transaction_number)
            ->where('dr_cr', 'DR')->where('transaction_source', 'LANDLORD ACCOUNT')->first();

        if (!$return || !$line) {
            return ['action' => 'skip', 'why' => 'its return or the return line could not be found'];
        }

        if ($return->paid_owner_correction_pending) {
            return ['action' => 'skip', 'why' => 'its return is waiting for a correction to be approved; run this again once it is'];
        }

        if ((int) $row->is_recovered !== 1) {
            return ['action' => 'unapproved', 'label' => 'line on ' . $row->return_code . ' becomes a tenant-account line', 'recovery' => $recovery, 'return' => $return];
        }

        $credit = DB::table('cb_landlord_account')->where('entry_type_code', '0005')->where('return_code', $row->return_code)->orderBy('id')->first(['id', 'total_amount']);

        if (!$credit || (float) $credit->total_amount + 0.005 < (float) $row->debit_amount) {
            return ['action' => 'skip', 'why' => 'its return has no RETURNS credit to lower'];
        }

        return ['action' => 'approved', 'label' => 'RETURNS credit of ' . $row->return_code . ' lowered by ' . number_format((float) $row->debit_amount, 2), 'recovery' => $recovery, 'return' => $return, 'credit_id' => (int) $credit->id];
    }

    /**
     * Make one move, inside the caller's transaction.
     *
     * @param object $row the client ledger row
     * @param array $plan from plan()
     * @param RecoveryService $recoveries
     */
    protected function move(object $row, array $plan, RecoveryService $recoveries): void
    {
        $when = Carbon::create((int) $row->year, (int) $row->month, 1);
        $amount = round((float) $row->debit_amount, 2);

        if ($plan['action'] !== 'free') {
            DB::table('cb_returns_clients')->where('return_code', $row->return_code)->where('transaction_number', $row->transaction_number)
                ->where('dr_cr', 'DR')->where('transaction_source', 'LANDLORD ACCOUNT')->update(['transaction_source' => 'TENANT ACCOUNT']);
        }

        if ($plan['action'] === 'approved') {
            // The credit column holds whole shillings and total_amount the exact figure, so both come from the exact one
            DB::table('cb_landlord_account')->where('id', $plan['credit_id'])->update([
                'credit_amount' => DB::raw('total_amount - ' . $amount),
                'total_amount' => DB::raw('total_amount - ' . $amount),
            ]);
        }

        // On a return (draft or approved) the deduction is marked as taken by it: a draft that is regenerated frees it, an approved one keeps it
        $recoveries->recordDeductionFor($plan['recovery'], $when, $plan['action'] === 'free' ? null : (int) $plan['return']->id);

        DB::table('cb_landlord_account')->where('id', $row->id)->where('transaction_number', $row->transaction_number)->delete();
    }
}
