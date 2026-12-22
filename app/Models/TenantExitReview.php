<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TenantExitReview extends Model
{
    public const PAGE = '/approvals/tenant-exits';
    public const ACCOUNTS_PERMISSION = 'reconcile_tenant_exit_charges';
    public const ZONE_MANAGER = 'zone_manager';
    public const AUDITOR = 'internal_auditor';
    public const RETURNED = 'returned';
    public const APPROVED = 'approved';

    protected $guarded = [];

    protected $casts = [
        'workflow' => 'array',
        'revision' => 'integer',
        'vacated_on' => 'date',
        'billing_hold_from' => 'date',
        'accounts_resolved_at' => 'datetime',
    ];

    public function exit()
    {
        return $this->belongsTo(TenantExit::class);
    }

    public function lease()
    {
        return $this->belongsTo(LeaseAgreement::class);
    }

    public function preparer()
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function vacancyStep(): ?array
    {
        if (!$this->workflow || !preg_match('/^review_(\d+)$/', $this->stage, $parts)) {
            return null;
        }
        return $this->workflow['steps'][(int) $parts[1]] ?? null;
    }

    public function nextVacancyStage(): ?string
    {
        if (!$this->workflow) {
            return $this->stage === self::ZONE_MANAGER ? self::AUDITOR : null;
        }
        $next = (int) substr($this->stage, 7) + 1;
        return isset($this->workflow['steps'][$next]) ? 'review_'.$next : null;
    }

    public function stageLabel(): string
    {
        return match ($this->stage) {
            self::ZONE_MANAGER => 'Waiting for Zone Manager',
            self::AUDITOR => 'Waiting for Internal Auditor',
            self::RETURNED => 'Returned to Field Officer',
            self::APPROVED => 'Vacancy approved',
            default => 'Waiting for '.($this->vacancyStep()['label'] ?? 'review'),
        };
    }

    public static function billingHoldQuery(string $period)
    {
        if (!Schema::hasTable('tenant_exit_reviews')) {
            return null;
        }

        // Keep automatic billing out of the affected periods even after Accounts records its decision.
        $nextMonth = CarbonImmutable::parse($period)->startOfMonth()->addMonth()->toDateString();
        return DB::table('tenant_exit_reviews')->where('billing_hold_from', '<', $nextMonth);
    }
}
