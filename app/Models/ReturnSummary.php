<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReturnSummary extends Model
{
    protected $table = 'cb_returns_summary';
    public $timestamps = false;

    protected $fillable = [
        'return_workflow_version_id',
        'paid_owner_correction_pending',
        'return_code',
        'landlord_code',
        'property_code',
        'year',
        'month',
        'return_description',
        'return_period',
        'return_type',
        'commission_rate',
        'total_credit',
        'commission_total',
        'vatable_total',
        'commission_amount',
        'total_debit',
        'net_amount',
        'transaction_amount',
        'net_balance',
        'prepared_by',
        'prepared_status',
        'prepared_date',
        'checked_by',
        'checked_status',
        'checked_date',
        'saved_status',
        'finalized_status',
        'finalized_by',
        'finalized_date',
        'approved_by',
        'approved_status',
        'approved_date',
        'paid_status',
        'voucher_generated',
        'voucher_number',
        'remarks',
        'remarks_2',
        'rebate_year',
        'rebate_month',
        'return_tag',
        'return_status',
        'cheque_number',
        'bank_account',
        'amount_paid',
        'amount_overdraft',
        'payment_date',
        'return_zone',
        'auth_2m',
        'auth_un',
        'overdraft_percentage',
        'return_id',
        'reconciled_by',
        'reconciled_at',
        'reconciled_total',
        'tenant_exit_snapshot',
    ];

    protected $casts = [
        'return_workflow_version_id' => 'integer',
        'paid_owner_correction_pending' => 'boolean',
        'commission_rate' => 'decimal:2',
        'total_credit' => 'decimal:2',
        'total_debit' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'prepared_date' => 'datetime',
        'checked_date' => 'datetime',
        'finalized_date' => 'datetime',
        'approved_date' => 'datetime',
        'reconciled_at' => 'datetime',
        'reconciled_total' => 'decimal:2',
        'tenant_exit_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $return) {
            $setup = app(\App\Services\ReturnApprovalSetupService::class);
            if ($return->return_type !== 'MASTERRETURN' && !$return->return_workflow_version_id && $setup->available()) {
                $return->return_workflow_version_id = $setup->current()->id;
            }
        });
    }

    public function details()
    {
        return $this->hasMany(ReturnClient::class, 'return_code', 'return_code');
    }

    public function scopePaid($query)
    {
        return $query->where('paid_status', 1);
    }

    public function scopeUnpaid($query)
    {
        return $query->where('paid_status', 0);
    }

    /** Batch members cannot be paid individually, including before their merged return has been created. */
    public function scopeEligibleForVoucher($query)
    {
        return $query->whereRaw('COALESCE(cb_returns_summary.is_merged, FALSE) = FALSE')
            ->whereRaw("COALESCE(cb_returns_summary.parent_return_code, '') = ''")
            ->where(function ($q) {
                $q->whereNull('cb_returns_summary.return_type')
                    ->orWhereNotIn('cb_returns_summary.return_type', ['MAINRETURN', 'UTILITYRETURN'])
                    ->orWhereNotExists(function ($batch) {
                        $batch->selectRaw('1')->from('cb_returns_merge_batch_items as mbi')
                            ->join('cb_returns_merge_batches as mb', 'mb.id', '=', 'mbi.batch_id')
                            ->join('sys_pm_properties as p', 'p.id', '=', 'mbi.property_id')
                            ->whereColumn('p.reference_number', 'cb_returns_summary.property_code')
                            ->where(function ($owner) {
                                $owner->whereColumn('mbi.landlord_ref', 'cb_returns_summary.landlord_code')
                                    ->orWhereNull('mbi.landlord_ref');
                            });
                    });
            });
    }
}
