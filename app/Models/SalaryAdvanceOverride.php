<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An emergency override HR (or the Directors) granted on a salary advance: which rule, why, and who. Kept for the overrides list. */
class SalaryAdvanceOverride extends Model
{
    public $timestamps = false;

    protected $table = 'sys_hr_salary_advance_overrides';

    protected $fillable = ['advance_id', 'rule', 'reason', 'granted_by', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public function advance()
    {
        return $this->belongsTo(SalaryAdvance::class, 'advance_id');
    }

    public function grantedBy()
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function getRuleLabelAttribute(): string
    {
        return SalaryAdvance::OVERRIDE_LABELS[$this->rule] ?? ucfirst(str_replace('_', ' ', (string) $this->rule));
    }
}
