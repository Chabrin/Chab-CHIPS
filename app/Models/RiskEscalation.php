<?php

namespace App\Models;

use App\Observers\AuditLogsObserver;
use Illuminate\Database\Eloquent\Model;

/** A Critical risk sent to the Risk Committee, and the decision the committee took on it. */
class RiskEscalation extends Model
{
    protected static function boot()
    {
        parent::boot();
        static::observe(AuditLogsObserver::class);
    }

    protected $table = 'risk_escalations';

    protected $fillable = [
        'metric_key', 'metric_name', 'figure', 'working', 'red_line', 'action', 'period_from', 'period_to', 'escalated_by', 'escalated_by_name', 'escalated_at',
        'notified_count', 'decision_note', 'decided_by', 'decided_by_name', 'decided_at', 'decision_history', 'amendment_reason',
    ];

    protected $casts = ['period_from' => 'date', 'period_to' => 'date', 'escalated_at' => 'datetime', 'decided_at' => 'datetime', 'decision_history' => 'array'];

    /** True until the committee's decision has been written down. */
    public function isOpen(): bool
    {
        return $this->decision_note === null || $this->decision_note === '';
    }
}
