<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Database\Eloquent\Model;

/** A member of the Risk Committee: someone a Critical risk is escalated to. */
class RiskCommitteeMember extends Model
{
    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'risk_committee_members';

    protected $fillable = ['staff_id', 'added_by', 'is_secretary'];

    protected $casts = ['is_secretary' => 'boolean'];

    public function staff()
    {
        return $this->belongsTo(Staff::class, 'staff_id');
    }
}
