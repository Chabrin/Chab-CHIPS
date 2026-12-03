<?php

namespace App\Services;

use App\Exceptions\ClientAccountException;
use App\Models\Client;
use App\Models\LandlordAccount;
use App\Models\PaymentVoucherHeader;
use App\Models\ReturnSummary;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The banking services charge of a return payout (client ledger code 0019, 100 in the old system's 2026 data).
 *
 * post() takes the charge off a return that is about to be paid: a debit on the client's ledger (already flagged recovered
 * against the return), a deduction line on the return (on the merged return's "Less" list for a merged return), and the
 * return's net lowered by it, so the voucher pays the net of the charge. undoForVoucher() puts all of that back when the
 * voucher is cancelled or rejected before it is paid.
 *
 * Both work inside the caller's database transaction. A failure throws a ClientAccountException, so nothing is half posted.
 * The GL is not touched: the income account for the charge is still to be agreed with the accountant.
 */
class ReturnBankChargeService
{
    const CODE = '0019';
    const DESCRIPTION = 'BANKING SERVICES';
    // Marks the charge rows this service posts, so they can be told from banking services rows posted by other means
    const MARK_REF = 'BANK CHARGE';
    const MARK_TYPE = 'RETURN VOUCHER';

    /**
     * The charge to take, from the accounting settings.
     */
    public static function defaultAmount(): float {
        return round((float) config('accounting.return_bank_charge', 100), 2);
    }

    /**
     * Whether a return has room for the charge: its net must stay above zero after the charge.
     *
     * @param ReturnSummary $return
     * @param float $amount
     */
    public static function fits(ReturnSummary $return, float $amount): bool {
        return round((float) $return->net_balance - $amount, 2) > 0;
    }

    /**
     * Take the banking services charge off a return, for the voucher that is about to be created. The return must be the
     * caller's locked copy. The caller sets the voucher number on the ledger row with attachVoucher() once it has one.
     *
     * @param ReturnSummary $return the locked return the voucher will pay
     * @param float $amount the charge
     * @param int $userId the user who ticked the charge
     * @return int the id of the ledger row that was posted
     * @throws ClientAccountException when the charge cannot be taken
     */
    public function post(ReturnSummary $return, float $amount, int $userId): int {
        $amount = round($amount, 2);
        $code = (string) $return->return_code;

        if ($amount <= 0) {
            throw new ClientAccountException('The banking services charge must be more than zero.');
        }

        if ($message = ReturnReconciliationService::creditRefusal($return)) {
            throw new ClientAccountException($message);
        }

        if (!self::fits($return, $amount)) {
            throw new ClientAccountException('Return ' . $code . ' is for ' . number_format((float) $return->net_balance, 2) . ', which is too little to take a charge of ' . number_format($amount, 2) . '.');
        }

        $existing = DB::table('cb_landlord_account')->where('return_code', $code)->where('entry_type_code', self::CODE)
            ->where('payment_ref', self::MARK_REF)->where('payment_ref_type', self::MARK_TYPE)->exists();

        if ($existing) {
            throw new ClientAccountException('Return ' . $code . ' already has a banking services charge.');
        }

        $client = Client::withoutGlobalScope('user_clients_properties')->where('reference_number', $return->landlord_code)->first();

        if (!$client) {
            throw new ClientAccountException('Client ' . $return->landlord_code . ' of return ' . $code . ' could not be found.');
        }

        $isMaster = $return->return_type === 'MASTERRETURN';
        $property = $isMaster || !$return->property_code ? null : DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->first(['id', 'property_name']);
        $monthName = date('F', mktime(0, 0, 0, (int) $return->month, 1));
        $label = $isMaster ? 'MERGED RETURN' : ($property->property_name ?? ($return->property_code ?: 'RETURN'));
        $particulars = mb_substr(self::DESCRIPTION . '-' . $label . ' ' . $monthName . ' ' . $return->year, 0, 100);
        $maxId = DB::table('cb_landlord_account')->max('id') ?? 0;
        $transactionNumber = 'A' . ($maxId + 1);

        $row = LandlordAccount::create([
            'year' => $return->year,
            'month' => $return->month,
            'landlord_code' => $return->landlord_code,
            'landlord_name' => mb_substr((string) $client->names, 0, 50),
            'property_code' => $return->property_code,
            'transaction_number' => $transactionNumber,
            'entry_sequence' => null,
            'entry_date' => now(),
            'account_status' => 0,
            'interest_rate' => 0.00,
            'audit_user' => mb_substr((string) (User::find($userId)->name ?? $userId), 0, 20),
            'vendor_id' => null,
            'is_recovered' => 1,
            'recovery_year' => $return->year,
            'recovery_month' => $return->month,
            'return_transaction' => null,
            'client_id' => $client->id,
            'property_id' => $property->id ?? null,
            'entry_type_code' => self::CODE,
            'entry_description' => self::DESCRIPTION,
            'entry_particulars' => $particulars,
            'debit_amount' => $amount,
            'credit_amount' => 0.00,
            'total_amount' => $amount,
            'payment_ref' => self::MARK_REF,
            'payment_ref_type' => self::MARK_TYPE,
            'gl_account' => null,
            'pv_number' => null,
            'return_code' => $code,
        ]);

        DB::table('cb_landlord_account')->where('id', $row->id)->update(['recovery_server_time' => now()]);

        $this->insertReturnLine($return, $transactionNumber, $particulars, $amount, $client->id, $property->id ?? null, $userId, $isMaster);

        $return->update([
            'total_debit' => round((float) $return->total_debit + $amount, 2),
            'net_amount' => round((float) $return->net_amount - $amount, 2),
            'net_balance' => round((float) $return->net_balance - $amount, 2),
        ]);

        Log::info('ReturnBankChargeService: banking services charge taken', ['return_code' => $code, 'amount' => $amount, 'user_id' => $userId]);

        return (int) $row->id;
    }

    /**
     * Link the charge to the voucher that now pays the return net of it, so cancelling the voucher can undo it.
     *
     * @param int $ledgerId the ledger row post() returned
     * @param string $voucherNumber
     */
    public function attachVoucher(int $ledgerId, string $voucherNumber): void {
        DB::table('cb_landlord_account')->where('id', $ledgerId)->where('entry_type_code', self::CODE)->update(['pv_number' => $voucherNumber]);
    }

    /**
     * Put back the banking services charge of a voucher that was cancelled or rejected before it was paid: the ledger row
     * and the return line are removed and the return's net goes back up. Does nothing for a voucher with no such charge, or
     * when the return has been paid.
     *
     * @param PaymentVoucherHeader $voucher
     */
    public static function undoForVoucher(PaymentVoucherHeader $voucher): void {
        $rows = DB::table('cb_landlord_account')->where('pv_number', (string) $voucher->voucher_number)->where('entry_type_code', self::CODE)
            ->where('payment_ref', self::MARK_REF)->where('payment_ref_type', self::MARK_TYPE)->lockForUpdate()->get();

        foreach ($rows as $row) {
            $return = ReturnSummary::where('return_code', $row->return_code)->lockForUpdate()->first();

            if (!$return || (int) $return->paid_status === 1) {
                continue;
            }

            $amount = round((float) $row->debit_amount, 2);

            DB::table('cb_returns_clients')->where('return_code', $row->return_code)->where('transaction_number', $row->transaction_number)
                ->where('dr_cr', 'DR')->where('transaction_source', ReturnPostingService::SOURCE_LEDGER)->delete();

            DB::table('cb_landlord_account')->where('id', $row->id)->where('transaction_number', $row->transaction_number)->where('pv_number', $row->pv_number)->delete();

            $return->update([
                'total_debit' => round((float) $return->total_debit - $amount, 2),
                'net_amount' => round((float) $return->net_amount + $amount, 2),
                'net_balance' => round((float) $return->net_balance + $amount, 2),
            ]);

            Log::info('ReturnBankChargeService: banking services charge put back', ['return_code' => $row->return_code, 'voucher' => $voucher->voucher_number, 'amount' => $amount]);
        }
    }

    /**
     * Add the charge to the return as a deduction line: the same shape the return generation uses, so the return's
     * statement, the merged return's "Less" list and the voucher breakdown list it like any other client expense.
     *
     * @param ReturnSummary $return
     * @param string $transactionNumber the ledger row's transaction number
     * @param string $particulars
     * @param float $amount
     * @param int $clientId
     * @param int|null $propertyId
     * @param int $userId
     * @param bool $isMaster whether the return is a merged return
     */
    protected function insertReturnLine(ReturnSummary $return, string $transactionNumber, string $particulars, float $amount, int $clientId, ?int $propertyId, int $userId, bool $isMaster): void {
        $first = DB::table('cb_returns_clients')->where('return_code', $return->return_code)->orderBy('id')->first();

        if ($isMaster) {
            DB::table('cb_returns_clients')->insert([
                'return_code' => $return->return_code,
                'return_period' => (int) $return->return_period,
                'transaction_number' => $transactionNumber,
                'transaction_date' => now()->format('d-M-Y'),
                'entry_description' => 'DEDUCTION',
                'entry_type' => 'Advance Payments-From Landlord Acc',
                'narration' => $particulars,
                'transaction_ref' => trim(self::MARK_REF . ' ' . self::MARK_TYPE),
                'source_date' => now(),
                'property_code' => '',
                'dr_cr' => 'DR',
                'amount_text' => number_format($amount, 2, '.', ''),
                'amount_payable_landlord' => 0,
                'amount_payable_tenant' => 0,
                'residual_debit' => $amount,
                'residual_credit' => 0,
                'net_amount' => $amount,
                'remarks' => 'Payment OK',
                'transaction_source' => ReturnPostingService::SOURCE_LEDGER,
                'vat_amount' => 0,
                'commission_amount' => 0,
                'property_id' => null,
                'client_id' => $clientId,
                'return_id' => $return->return_id,
                'server_time' => now(),
                'user_id' => $userId,
            ]);

            return;
        }

        DB::table('cb_returns_clients')->insert([
            'return_code' => $return->return_code,
            'return_period' => (int) $return->return_period,
            'transaction_number' => $transactionNumber,
            'transaction_date' => now()->format('d-M-Y'),
            'entry_description' => self::DESCRIPTION,
            'entry_type' => self::DESCRIPTION,
            'dr_cr' => 'DR',
            'property_code' => $return->property_code,
            'net_amount' => $amount,
            'narration' => $particulars,
            'property_id' => $propertyId ?? ($first->property_id ?? null),
            'client_id' => $clientId,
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
            'source_date' => now(),
            'transaction_ref' => trim(self::MARK_REF . ' ' . self::MARK_TYPE),
        ]);
    }
}
