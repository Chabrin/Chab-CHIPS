<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use App\Services\Exits\ExitTypes;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff exit (Human Resource > Employee Termination). It is opened with the way of leaving and the last working day, goes through clearance
 * and the exit interview, and is completed once the last working day has passed and the final payroll is done. See App\Services\Exits\StaffExits.
 *
 * termination_reason_id holds the way of leaving (ExitTypes). current_status_id is kept as the page always showed it: 1 while the exit is open or
 * cancelled, 5 once it is completed; exit_status says which.
 */
class EmployeeTermination extends Model
{
    public const OPEN = 'open';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    public const ASSETS = ['returned' => 'Returned', 'none' => 'Nothing to return'];
    public const HANDOVER = ['done' => 'Handed over', 'not_needed' => 'Not needed'];

    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'hr_employment_termination';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'date_time',
        'staff_id',
        'discipline_case_id',
        'discipline_outcome_id',
        'contract_id',
        'years_served',
        'pay_per_year',
        'severerance_payment',
        'termination_reason_id',
        'documents',
        'current_status_id',
        'created_by_id',
        'exit_status', 'notice_date', 'last_working_day', 'reason_details', 'contract_ends_before',
        'assets_status', 'assets_notes', 'handover_status', 'handover_staff_id', 'handover_notes', 'clearance_done_at', 'clearance_done_by',
        'interview_skipped_reason', 'interview_skipped_at', 'interview_skipped_by', 'login_blocked_at', 'blocked_user_ids', 'ready_notified_at',
        'completed_at', 'completed_by', 'staff_status_before', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'past_record',
    ];

    protected $casts = [
        'date_time' => 'datetime',
        'incident_date_time' => 'datetime',
        'notice_date' => 'date',
        'last_working_day' => 'date',
        'contract_ends_before' => 'array',
        'blocked_user_ids' => 'array',
        'clearance_done_at' => 'datetime',
        'interview_skipped_at' => 'datetime',
        'login_blocked_at' => 'datetime',
        'ready_notified_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        // Recorded after the person had already left (before the exit process existed): saved as completed straight away
        'past_record' => 'boolean',
    ];

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id', 'id');
    }

    public function contract()
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function elements()
    {
        return $this->hasMany(EmployeeTerminationElement::class, 'parent_id', 'id');
    }

    public function documentTrackers()
    {
        return $this->hasMany(EmployeeTerminationDocumentTracker::class, 'parent_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function disciplineCase()
    {
        return $this->belongsTo(DisciplineCase::class, 'discipline_case_id');
    }

    public function disciplineOutcome()
    {
        return $this->belongsTo(DisciplineOutcome::class, 'discipline_outcome_id');
    }

    public function exitInterview()
    {
        return $this->hasOne(ExitInterview::class, 'termination_id');
    }

    public function finalDues()
    {
        return $this->hasOne(FinalDues::class, 'termination_id');
    }

    public function events()
    {
        return $this->hasMany(EmployeeTerminationEvent::class, 'termination_id')->orderByDesc('id');
    }

    /** The final dues of this exit (the latest one that was not cancelled). */
    public function dues()
    {
        return $this->hasOne(ExitDues::class, 'termination_id')->where('status', '!=', ExitDues::CANCELLED)->latestOfMany();
    }

    public function handoverStaff()
    {
        return $this->belongsTo(Staff::class, 'handover_staff_id');
    }

    public function completer()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isOpen(): bool
    {
        return ($this->exit_status ?: self::OPEN) === self::OPEN;
    }

    public function isCompleted(): bool
    {
        return $this->exit_status === self::COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->exit_status === self::CANCELLED;
    }

    public function getWayLabelAttribute(): string
    {
        return ExitTypes::label($this->termination_reason_id);
    }

    /** Both clearance questions are answered. */
    public function clearanceDone(): bool
    {
        return $this->assets_status !== null && $this->handover_status !== null;
    }
}
