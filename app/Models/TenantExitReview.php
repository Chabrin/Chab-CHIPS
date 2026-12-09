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

    public function stageLabel(): string
    {
        return match ($this->stage) {
            self::ZONE_MANAGER => 'Waiting for Zone Manager',
            self::AUDITOR => 'Waiting for Internal Auditor',
            self::RETURNED => 'Returned to Field Officer',
            self::APPROVED => 'Vacancy approved',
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
