<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What happened to a staff exit, in order: started, details changed, clearance, interview, login switched off, completed, reopened, cancelled.
 */
class EmployeeTerminationEvent extends Model
{
    public const STARTED = 'started';
    public const CHANGED = 'changed';
    public const CLEARANCE = 'clearance';
    public const INTERVIEW = 'interview';
    public const INTERVIEW_SKIPPED = 'interview_skipped';
    public const LOGIN_BLOCKED = 'login_blocked';
    public const LOGIN_RESTORED = 'login_restored';
    public const COMPLETED = 'completed';
    public const REOPENED = 'reopened';
    public const CANCELLED = 'cancelled';
    public const RECORDED_PAST = 'recorded_past';
    public const NOTICE_SENT = 'notice_sent';
    public const NOTICE_GIVEN = 'notice_given';
    public const NOTICE_FAILED = 'notice_failed';
    public const DUES_PREPARED = 'dues_prepared';
    public const DUES_CHANGED = 'dues_changed';
    public const DUES_SUBMITTED = 'dues_submitted';
    public const DUES_APPROVED = 'dues_approved';
    public const DUES_RETURNED = 'dues_returned';
    public const DUES_REOPENED = 'dues_reopened';
    public const DUES_PAID = 'dues_paid';
    public const DUES_CANCELLED = 'dues_cancelled';

    protected $table = 'hr_employment_termination_events';

    public $timestamps = false;

    protected $fillable = ['termination_id', 'staff_id', 'type', 'summary', 'data', 'user_id', 'created_at'];

    protected $casts = ['data' => 'array', 'created_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
