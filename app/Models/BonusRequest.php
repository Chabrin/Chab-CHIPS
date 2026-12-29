<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * A bonus HR asks for, for one staff member and one payroll month. A second person approves it; on approval it becomes a one-time item on
 * that month's payroll, so it is paid and taxed with the salary.
 *
 * Status: with_approver (waiting for approval), approved (on the month's payroll), rejected and cancelled. How the amount was set is the key
 * of a way (see BonusWay): fixed (typed in), percent (a share of basic pay), review (the share set for the level of a finalised performance
 * review), gratuity (what is owed on a contract that has gratuity/service pay terms), or a way HR added.
 */
class BonusRequest extends Model
{
    public const WITH_APPROVER = 'with_approver';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::WITH_APPROVER => 'Waiting for approval',
        self::APPROVED => 'Approved',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
    ];

    public const STATUS_COLOURS = [
        self::WITH_APPROVER => 'warning',
        self::APPROVED => 'success',
        self::REJECTED => 'danger',
        self::CANCELLED => 'secondary',
    ];

    /** Requests that still count: waiting, or approved and on the payroll. A rejected or cancelled one does not. */
    public const ACTIVE = [self::WITH_APPROVER, self::APPROVED];

    public const BASIS_FIXED = 'fixed';
    public const BASIS_PERCENT = 'percent';
    public const BASIS_REVIEW = 'review';
    public const BASIS_GRATUITY = 'gratuity';

    public const BASIS_LABELS = [
        self::BASIS_FIXED => 'A fixed amount',
        self::BASIS_PERCENT => 'A share of basic pay',
        self::BASIS_REVIEW => 'From a performance review',
        self::BASIS_GRATUITY => 'Gratuity/service pay owed on the contract',
    ];

    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'sys_hr_bonus_requests';

    protected $fillable = [
        'staff_id', 'period_id', 'payroll_month', 'element_id', 'basis', 'percent', 'basic_salary', 'review_id', 'level_key', 'amount', 'reason',
        'status', 'requested_by', 'approved_by', 'approved_at', 'approver_note', 'rejected_by', 'rejected_at', 'rejected_reason',
        'cancelled_by', 'cancelled_at', 'period_item_id', 'contract_id', 'basis_note',
    ];

    protected $casts = [
        'payroll_month' => 'date',
        'percent' => 'decimal:2',
        'basic_salary' => 'decimal:2',
        'amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** The encrypted id used in links, as for salary advances. */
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

    /**
     * Whether a one-time payroll item was put there by an approved bonus request. Such an item is changed or removed from the request, not
     * on the Monthly Items page, so the approval cannot be got around. False on a database that has no bonus requests yet.
     */
    public static function fixesItem(int $itemId): bool
    {
        return Schema::hasTable('sys_hr_bonus_requests') && static::query()->where('period_item_id', $itemId)->where('status', self::APPROVED)->exists();
    }

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }

    public function period()
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function element()
    {
        return $this->belongsTo(PayrollElement::class, 'element_id');
    }

    public function review()
    {
        return $this->belongsTo(PerformanceReview::class, 'review_id');
    }

    public function contract()
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function item()
    {
        return $this->belongsTo(PayrollPeriodItem::class, 'period_item_id');
    }

    public function events()
    {
        return $this->hasMany(BonusRequestEvent::class, 'request_id')->orderBy('id');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function getStatusColourAttribute(): string
    {
        return self::STATUS_COLOURS[$this->status] ?? 'secondary';
    }

    /** How the amount was set, by the name of the way (HR can rename the ways on the Settings tab). */
    public function getBasisLabelAttribute(): string
    {
        return BonusWay::labelOf($this->basis);
    }

    /** A short line under the name in the list: the share of basic pay, or what a way HR added set (a number of days, a set amount). */
    public function getBasisDetailAttribute(): ?string
    {
        if ($this->percent !== null && $this->basis !== self::BASIS_FIXED) {
            return rtrim(rtrim(number_format((float) $this->percent, 2, '.', ''), '0'), '.') . '% of basic';
        }

        return $this->basis_note && !isset(BonusWay::BUILT_IN[$this->basis]) ? $this->basis_note : null;
    }

    public function isWaiting(): bool
    {
        return $this->status === self::WITH_APPROVER;
    }
}
