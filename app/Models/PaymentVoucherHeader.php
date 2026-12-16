<?php

namespace App\Models;

use App\Exceptions\ClientAccountException;
use App\Services\ClientAdvanceService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

class PaymentVoucherHeader extends Model
{
    /** Key of the database lock that makes two people creating a voucher at the same moment take turns. */
    private const SEQUENCE_LOCK_KEY = 7340011;

    public const CREATE_PERMISSION = 'create_payment_vouchers';
    public const PRINT_PERMISSION = 'update_cheques_printing';

    protected $table = 'cb_payment_vouchers_headers_new';

    /**
     * Take the next voucher sequence number. Every place that creates a voucher header uses this, so no two
     * vouchers get the same number. It must be called inside an open transaction, and the header must be saved
     * in that same transaction: the lock is held until the transaction ends, so the next person waits and then
     * sees this voucher when they read the highest number.
     */
    public static function nextSequence(): int {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('nextSequence() must be called inside a database transaction.');
        }

        // Postgres only (production and dev). The SQLite test database has a single connection, so there is nothing to wait for.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::SEQUENCE_LOCK_KEY]);
        }

        return ((int) static::max('voucher_sequence')) + 1;
    }

    /** Keep the sequence lock while skipping numbers already used by imports or orphaned lines. */
    public static function nextReference(int $year, int $month): array
    {
        $sequence = static::nextSequence();
        $prefix = sprintf('PV%04d%02d', $year, $month);
        while (static::where('voucher_number', $prefix.$sequence)->exists()
            || PaymentVoucherLine::where('voucher_number', $prefix.$sequence)->exists()) {
            ++$sequence;
        }

        return [$sequence, $prefix.$sequence];
    }

    protected $fillable = [
        'voucher_sequence',
        'voucher_number',
        'year',
        'month',
        'voucher_date',
        'description',
        'vendor_id',
        'vendor_name',
        'vendor_type',
        'debit_amount',
        'credit_amount',
        'entry_count',
        'voucher_status',
        'is_deleted',
        'prepared_by',
        'prepared_by_user_id',
        'checked_status',
        'checked_by',
        'authorized_status',
        'authorized_by',
        'is_printed',
        'checked_date',
        'authorized_date',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
    ];

    protected $casts = [
        'debit_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
        'prepared_by_user_id' => 'integer',
        'voucher_date' => 'datetime',
        'checked_date' => 'datetime',
        'authorized_date' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function lines()
    {
        return $this->hasMany(PaymentVoucherLine::class, 'voucher_number', 'voucher_number');
    }

    // Imported lines have legacy entry IDs. Only a unique voucher number can identify
    // their header. Lines created by CHIPS also carry the current header ID.
    public function lineOwnershipIssue(): ?string
    {
        if (blank($this->voucher_number)) {
            return "Voucher ID {$this->id} has no voucher number. Ask Finance to verify the original reference before processing it.";
        }
        if (static::where('voucher_number', $this->voucher_number)->whereKeyNot($this->getKey())->exists()) {
            return "Voucher {$this->voucher_number} is shared by multiple records. Give Finance this number and record ID {$this->id} to reconcile the original payment lines. Do not issue a replacement payment.";
        }

        $lines = $this->lines();
        if ($this->prepared_by_user_id === null) {
            $lines->whereIn('voucher_type', ['general_voucher', 'internal_voucher', 'client_returns', ClientAdvanceService::VOUCHER_TYPE]);
        }
        if ($lines->where(fn ($q) => $q->whereNull('entry_id')->orWhere('entry_id', '<>', (string) $this->getKey()))->exists()) {
            return "Voucher {$this->voucher_number} has lines linked to a different or missing record ID. Ask Finance to reconcile the lines against record {$this->id} before retrying.";
        }

        return null;
    }

    public function assertLineOwnership(): void
    {
        if ($issue = $this->lineOwnershipIssue()) {
            throw new ClientAccountException($issue);
        }
    }

    public function approvalRequest()
    {
        return ApprovalRequest::where('request_type', 'voucher')
            ->where('request_id', $this->id)
            ->oldest('id')->first();
    }

    public function isPendingVoucher(): bool
    {
        return !$this->is_deleted && in_array($this->voucher_status, ['Draft', 'Pending'], true);
    }

    public function canEdit(User $user, ?ApprovalRequest $approval): bool
    {
        return $this->isPendingVoucher()
            && !$this->is_printed
            && (!$approval || $approval->status === ApprovalRequest::STATUS_CHANGES_REQUESTED)
            && $this->isPreparedBy($user)
            && !$this->lineOwnershipIssue()
            && $this->hasManualLines();
    }

    private function isPreparedBy(User $user): bool
    {
        if ($this->prepared_by_user_id !== null) {
            return $this->prepared_by_user_id === (int) $user->id;
        }

        // Older vouchers store only the preparer's name. Allow a match only if it identifies one account.
        return filled($this->prepared_by) && $this->prepared_by === $user->name
            && !User::where('name', $user->name)->whereKeyNot($user->id)->exists();
    }

    public function hasManualLines(): bool
    {
        return !$this->lines()->whereIn('voucher_type', ['client_returns', ClientAdvanceService::VOUCHER_TYPE])->exists()
            && !ClientAdvance::where('voucher_id', $this->id)->exists();
    }

    public function hasEditablePayee(): bool
    {
        return $this->vendor_type === 'Other' && blank($this->vendor_id);
    }

    public function refreshLineTotals(): void
    {
        $this->assertLineOwnership();
        $totals = $this->lineTotals();
        $this->update(['debit_amount' => $totals->amount, 'entry_count' => $totals->line_count]);
    }

    public function assertLineTotals(): void
    {
        $this->assertLineOwnership();
        $totals = $this->lineTotals();
        $number = $this->voucher_number;
        $expected = (int) $this->entry_count;
        $recorded = BigDecimal::of($this->debit_amount ?? '0')->toScale(2, RoundingMode::HALF_UP);
        $guidance = $this->is_printed
            ? 'Ask Finance to check the issued cheque before any replacement. Do not print again.'
            : 'Open Payment Vouchers and check the entries. For a manual voucher, ask the preparer to correct it. For a return or advance, ask Finance to check the source record.';
        if (!$totals->line_count) {
            if ($expected !== 0 || !$recorded->isZero()) {
                throw new ClientAccountException("Voucher {$number} records {$expected} entries and KES {$recorded}, but no payment lines were found. Ask Finance to trace the original entries before creating any payment.");
            }
            if ($this->prepared_by_user_id === null) {
                throw new ClientAccountException("Voucher {$number} has no payment lines and a zero total. Ask Finance to verify the original record before processing any payment.");
            }
            throw new ClientAccountException("Voucher {$number} has no payment lines. Open Payment Vouchers, select Edit voucher and add a line with a positive amount before submitting.");
        }

        $lineAmount = BigDecimal::of($totals->amount)->toScale(2, RoundingMode::HALF_UP);
        if (!$lineAmount->isPositive()) {
            throw new ClientAccountException("Voucher {$number} has a line total of KES {$lineAmount}. A payment requires a positive amount. {$guidance}");
        }
        if ((int) $totals->line_count !== $expected || !$lineAmount->isEqualTo($recorded)) {
            throw new ClientAccountException("Voucher {$number} records {$expected} entries totalling KES {$recorded}. We found {$totals->line_count} entries totalling KES {$lineAmount}. {$guidance}");
        }
    }

    private function lineTotals(): object
    {
        return $this->lines()->selectRaw('COUNT(*) AS line_count, COALESCE(SUM(amount), 0) AS amount')->toBase()->first();
    }

    public function getApprovalStatus(): ?string
    {
        $request = $this->approvalRequest();
        return $request?->status;
    }
}
