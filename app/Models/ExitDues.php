<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * The final dues of a staff exit: one record per exit, with lines for what is owed to the person and what they owe. See App\Services\Exits\FinalDues.
 */
class ExitDues extends Model
{
    public const DRAFT = 'draft';
    public const WITH_ACCOUNTANT = 'with_accountant';
    public const APPROVED = 'approved';
    public const PAID = 'paid';
    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::DRAFT => 'With HR',
        self::WITH_ACCOUNTANT => 'With the accountant',
        self::APPROVED => 'Approved',
        self::PAID => 'Paid',
        self::CANCELLED => 'Cancelled',
    ];

    public const STATUS_COLOURS = [
        self::DRAFT => 'warning',
        self::WITH_ACCOUNTANT => 'info',
        self::APPROVED => 'success',
        self::PAID => 'dark',
        self::CANCELLED => 'secondary',
    ];

    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'hr_exit_dues';

    protected $fillable = [
        'termination_id', 'staff_id', 'status', 'basic_salary', 'days_divisor', 'daily_rate', 'for_last_day', 'for_way', 'for_notice', 'payee_note', 'prepared_by', 'prepared_at', 'submitted_by', 'submitted_at',
        'approved_by', 'approved_at', 'approval_note', 'returned_by', 'returned_at', 'returned_reason', 'paid_by', 'paid_at', 'payment_date', 'payment_reference',
        'total_earnings', 'total_deductions', 'net_amount',
    ];

    protected $casts = [
        'basic_salary' => 'decimal:2',
        'daily_rate' => 'decimal:2',
        'total_earnings' => 'decimal:2',
        'total_deductions' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'prepared_at' => 'datetime',
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
        'returned_at' => 'datetime',
        'paid_at' => 'datetime',
        'payment_date' => 'date',
        'for_last_day' => 'date',
        'for_notice' => 'date',
    ];

    public function termination()
    {
        return $this->belongsTo(EmployeeTermination::class, 'termination_id');
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    public function lines()
    {
        return $this->hasMany(ExitDuesLine::class, 'dues_id')->orderBy('sort')->orderBy('id');
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function submitter()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getStatusColourAttribute(): string
    {
        return self::STATUS_COLOURS[$this->status] ?? 'secondary';
    }

    /** Approved or already paid: the accountant has agreed the figures. */
    public function isCleared(): bool
    {
        return in_array($this->status, [self::APPROVED, self::PAID], true);
    }

    /** The address segment for the page, so the id is not guessable. */
    public function getTokenAttribute(): string
    {
        return Crypt::encryptString((string) $this->id);
    }

    public static function fromToken(string $token): ?self
    {
        try {
            return self::find((int) Crypt::decryptString($token));
        } catch (\Throwable) {
            return null;
        }
    }
}
