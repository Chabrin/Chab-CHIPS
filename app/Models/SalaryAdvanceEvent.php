<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing done to a salary advance request (asked, approved, rejected, lowered, override granted, paid, cancelled...), with who and why. */
class SalaryAdvanceEvent extends Model
{
    public const LABELS = [
        'requested' => 'Requested',
        'supervisor_approved' => 'Approved by supervisor',
        'reliever_approved' => 'Approved by reliever',
        'hr_approved' => 'Approved by HR',
        'hr_approved_directly' => 'Approved by HR, supervisor step skipped',
        'amount_lowered' => 'Amount lowered',
        'override_granted' => 'Emergency override granted',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'paid' => 'Paid',
    ];

    public $timestamps = false;

    protected $table = 'sys_hr_salary_advance_events';

    protected $fillable = ['advance_id', 'event', 'reason', 'details', 'user_id', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getLabelAttribute(): string
    {
        return self::LABELS[$this->event] ?? ucfirst(str_replace('_', ' ', (string) $this->event));
    }
}
