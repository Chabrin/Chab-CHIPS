<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantExitDepositRefund extends Model
{
    public const PAYMENT_STATUSES = [
        'awaiting_payment' => 'Awaiting Payment',
        'paid' => 'Paid',
        'unverified' => 'Payment Unverified',
        'no_refund' => 'No Refund',
    ];

    protected $table = 'cb_tenant_exit_deposit_refunds';

    protected $fillable = [
        'exit_id',
        'tenant_id',
        'refund_amount',
        'refund_notes',
        'refunded_by',
        'refunded_at',
        'approved_at',
        'paid_at',
        'payment_reference',
        'payment_voucher_id',
        'payment_recorded_by',
        'payment_recorded_at',
    ];

    protected $casts = [
        'refund_amount' => 'decimal:2',
        'refunded_at'   => 'datetime',
        'approved_at'   => 'datetime',
        'paid_at'       => 'date',
        'payment_recorded_at' => 'datetime',
    ];

    // ── Relationships ──────────────────────────────────────────────────────────

    public function exit(): BelongsTo
    {
        return $this->belongsTo(TenantExit::class, 'exit_id');
    }

    public function refundedBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'refunded_by');
    }

    public function paymentVoucher(): BelongsTo
    {
        return $this->belongsTo(PaymentVoucherHeader::class, 'payment_voucher_id');
    }

    public function paymentStatus(): string
    {
        if ($this->paid_at) {
            return 'paid';
        }

        return $this->approved_at ? 'awaiting_payment' : 'unverified';
    }

    public function paymentStatusLabel(): string
    {
        return self::PAYMENT_STATUSES[$this->paymentStatus()];
    }
}
