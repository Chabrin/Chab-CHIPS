<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing done to a bonus request (raised, approved, rejected, cancelled), with who and why. */
class BonusRequestEvent extends Model
{
    public const LABELS = [
        'requested' => 'Requested',
        'approved' => 'Approved and added to payroll',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
    ];

    public $timestamps = false;

    protected $table = 'sys_hr_bonus_request_events';

    protected $fillable = ['request_id', 'event', 'reason', 'details', 'user_id', 'created_at'];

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
