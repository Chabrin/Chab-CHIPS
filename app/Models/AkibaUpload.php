<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One Akiba schedule uploaded for a payroll month (UAT A11). It is "pending" while HR looks at the preview, "confirmed" once HR confirms
 * (the one payroll uses for that month), and "replaced" when a later upload for the same month is confirmed. The original file is kept.
 */
class AkibaUpload extends Model
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REPLACED = 'replaced';
    public const ABANDONED = 'abandoned';

    public const STATUS_LABELS = [
        self::PENDING => 'Waiting for confirmation',
        self::CONFIRMED => 'Current',
        self::REPLACED => 'Replaced',
        self::ABANDONED => 'Not confirmed',
    ];

    public const STATUS_COLOURS = [
        self::PENDING => 'warning',
        self::CONFIRMED => 'success',
        self::REPLACED => 'secondary',
        self::ABANDONED => 'dark',
    ];

    protected $table = 'sys_hr_akiba_uploads';

    protected $fillable = [
        'period_id', 'status', 'original_name', 'file_path', 'rows_count', 'staff_count', 'total_amount', 'loan_total', 'contribution_total',
        'problems_count', 'warnings_count', 'uploaded_by', 'confirmed_by', 'confirmed_at', 'replaced_at',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'loan_total' => 'decimal:2',
        'contribution_total' => 'decimal:2',
        'confirmed_at' => 'datetime',
        'replaced_at' => 'datetime',
    ];

    public function rows()
    {
        return $this->hasMany(AkibaUploadRow::class, 'upload_id')->orderBy('row_number')->orderBy('id');
    }

    public function period()
    {
        return $this->belongsTo(PayrollPeriod::class, 'period_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function confirmer()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    public function getStatusColourAttribute(): string
    {
        return self::STATUS_COLOURS[$this->status] ?? 'secondary';
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', self::CONFIRMED);
    }
}
