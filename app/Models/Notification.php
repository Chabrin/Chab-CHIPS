<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    /**
     * The notifications that pop up on screen when they arrive, besides the ones waiting for someone's action (which always do): the HR
     * ones, because staff, leave, payroll, advances, bonuses, final dues, performance, probation, discipline, risk and exits all need
     * to be seen at once. A type belongs when it starts with one of these, so a new "SalaryAdvanceCancelled" joins without a change here.
     */
    public const POPUP_TYPE_PREFIXES = [
        'BonusRequest', 'SalaryAdvance', 'FinalDues', 'PayrollRun', 'Performance', 'Probation', 'RiskEscalation',
        'StaffExit', 'StaffOnboarding', 'StaffRehire', 'Discipline', 'Leave', 'EmployeeContract',
    ];

    /** Whether a notification of this type pops up when it arrives. */
    public static function popsUp(?string $type): bool
    {
        if ($type === null) {
            return false;
        }
        foreach (self::POPUP_TYPE_PREFIXES as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected $fillable = [
        'type',
        'notifiable_type',
        'notifiable_id',
        'data',
        'title',
        'message',
        'action_url',
        'read_at',
        'action_subject',
        'assignment_key',
        'resolved_at',
    ];

    protected $casts = [
        'data' => 'array',
        'read_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    /**
     * Get the owning notifiable model.
     */
    public function notifiable()
    {
        return $this->morphTo();
    }

    /**
     * Mark notification as read
     */
    public function markAsRead()
    {
        $this->update(['read_at' => now()]);
    }

    /**
     * Check if notification is read
     */
    public function isRead()
    {
        return !is_null($this->read_at);
    }

    /**
     * Scope to get unread notifications
     */
    public function scopeUnread($query)
    {
        return $query->whereNull('read_at');
    }

    /**
     * Scope to get read notifications
     */
    public function scopeRead($query)
    {
        return $query->whereNotNull('read_at');
    }
}
