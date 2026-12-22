<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A staff member's request for part of their pay early ("My Salary Advancements").
 *
 * Status: with_supervisor (their supervisor or a reliever decides), with_hr, with_accountant (approved, waiting to be paid), paid (the
 * accountant paid it, so payroll takes it back), rejected and cancelled. Only one request a payroll month stays open or paid at a time,
 * unless HR allows a second one as an emergency.
 */
class SalaryAdvance extends Model
{
    public const WITH_SUPERVISOR = 'with_supervisor';
    public const WITH_HR = 'with_hr';
    public const WITH_ACCOUNTANT = 'with_accountant';
    public const PAID = 'paid';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::WITH_SUPERVISOR => 'With supervisor',
        self::WITH_HR => 'With HR',
        self::WITH_ACCOUNTANT => 'Waiting to be paid',
        self::PAID => 'Paid',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
    ];

    public const STATUS_COLOURS = [
        self::WITH_SUPERVISOR => 'warning',
        self::WITH_HR => 'warning',
        self::WITH_ACCOUNTANT => 'info',
        self::PAID => 'success',
        self::REJECTED => 'danger',
        self::CANCELLED => 'secondary',
    ];

    /** Requests that are still moving towards being paid. */
    public const OPEN = [self::WITH_SUPERVISOR, self::WITH_HR, self::WITH_ACCOUNTANT];

    /** Requests that count as the payroll month's advance (a rejected or cancelled one does not). */
    public const COUNTING = [self::WITH_SUPERVISOR, self::WITH_HR, self::WITH_ACCOUNTANT, self::PAID];

    /** The rules HR can override in an emergency, and what each one means. */
    public const OVERRIDE_LABELS = [
        'date' => 'Applied before the opening day of the month',
        'company_limit' => 'Above the company limit (two-thirds of basic pay), within the legal limit',
        'second_advance' => 'A second advance in the same payroll month',
        'after_payroll' => 'After payroll was processed: recovered from the next month',
        'supervisor' => 'Supervisor step skipped',
    ];

    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'sys_hr_salary_advances';

    protected $fillable = [
        'staff_id', 'payroll_month', 'period_id', 'amount', 'approved_amount', 'reason', 'is_emergency', 'emergency_reason', 'needs_overrides',
        'status', 'applied_by', 'declaration_at', 'limit_snapshot', 'supervisor_by', 'supervisor_at', 'supervisor_note', 'hr_by', 'hr_at',
        'hr_note', 'paid_by', 'paid_at', 'payment_date', 'payment_reference', 'rejected_by', 'rejected_at', 'rejected_stage', 'rejected_reason',
        'cancelled_at', 'recover_month', 'scheduled_deduction_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'approved_amount' => 'decimal:2',
        'payroll_month' => 'date',
        'recover_month' => 'date',
        'is_emergency' => 'boolean',
        'needs_overrides' => 'array',
        'limit_snapshot' => 'array',
        'declaration_at' => 'datetime',
        'supervisor_at' => 'datetime',
        'hr_at' => 'datetime',
        'paid_at' => 'datetime',
        'payment_date' => 'date',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** The encrypted id used in links, as for scheduled deductions. */
    public function getTokenAttribute(): string
    {
        return Crypt::encryptString((string) $this->id);
    }

    /** The request a link points to, or null when the link is not one of ours. */
    public static function fromToken(?string $token): ?self
    {
        if (!$token) {
            return null;
        }
        try {
            return static::find((int) Crypt::decryptString($token));
        } catch (DecryptException) {
            return null;
        }
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    public function events()
    {
        return $this->hasMany(SalaryAdvanceEvent::class, 'advance_id')->orderBy('id');
    }

    public function overrides()
    {
        return $this->hasMany(SalaryAdvanceOverride::class, 'advance_id')->orderBy('id');
    }

    public function deduction()
    {
        return $this->belongsTo(ScheduledDeduction::class, 'scheduled_deduction_id');
    }

    /** What is paid out and taken back: the approved amount when HR lowered it, else the amount asked for. */
    public function getFinalAmountAttribute(): float
    {
        return (float) ($this->approved_amount ?? $this->amount);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function getStatusColourAttribute(): string
    {
        return self::STATUS_COLOURS[$this->status] ?? 'secondary';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** The rules a request breaks that HR still has to override before it can be approved (those not yet granted). */
    public function overridesStillNeeded(): array
    {
        $granted = $this->overrides->pluck('rule')->all();

        return array_values(array_diff((array) ($this->needs_overrides ?? []), $granted));
    }
}
