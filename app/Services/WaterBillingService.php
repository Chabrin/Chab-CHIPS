<?php

namespace App\Services;

use App\Models\DebtorInvoice;
use App\Models\InvoiceableItem;
use App\Models\LeaseAgreement;
use App\Models\Property;
use App\Models\Unit;
use App\Traits\InvoiceCreationTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class WaterBillingService
{
    use InvoiceCreationTrait;

    public const CODE = '0003';
    public const MODES = ['previous', 'current', 'fixed', 'disabled'];
    public const RULES = ['collected', 'advance'];

    public function __construct(InvoiceJournalService $journals) {
        $this->invoiceJournals = $journals;
    }

    public static function installed(): bool {
        return Schema::hasTable('property_water_billing_policies');
    }

    public static function isWater($item): bool {
        return $item && ($item->billing_code === self::CODE || strtoupper(trim($item->item_name)) === 'WATER BILL');
    }

    public static function policy(int $propertyId, string $month): ?object {
        if (!self::installed()) return null;
        $policy = DB::table('property_water_billing_policies')->where('property_id', $propertyId)
            ->where('effective_month', '<=', InvoiceBillingService::firstOfMonth($month))
            ->orderByDesc('effective_month')->orderByDesc('id')->first();
        // Interpret old saved settings under the corrected rules without rewriting their history.
        if ($policy) $policy->payment_rule = self::paymentRule($policy->mode, $policy->payment_rule);
        return $policy;
    }

    public static function billPeriod(string $mode, string $month): string {
        $date = CarbonImmutable::parse($month)->startOfMonth();
        return (match ($mode) {
            'previous' => $date->subMonths(2),
            'current' => $date->subMonth(),
            default => $date,
        })->toDateString();
    }

    public static function paymentRule(string $mode, string $rule): string {
        return match ($mode) {
            'previous' => 'collected',
            'current', 'fixed' => 'advance',
            'disabled' => 'collected',
            default => throw new RuntimeException('Invalid water billing mode.'),
        };
    }

    /** Legacy full-collection snapshots were saved before the corrected rules. The linked policy
     * distinguishes old fixed charges (advance) from actual collection-based bills. */
    public static function invoicePaymentRule(?string $rule, ?string $mode = null): ?string {
        if ($rule === null) return null;
        return $rule === 'advance' || $mode === 'fixed' ? 'advance' : 'collected';
    }

    // Include occupants of the consumption period, even if they have since vacated.
    public function leases(int $propertyId, string $period, bool $fixed = false) {
        $end = CarbonImmutable::parse($period)->endOfMonth()->toDateString();
        $q = LeaseAgreement::query()->where('property_id', $propertyId)
            ->where(fn($q) => $q->whereNull('date_start')->orWhereDate('date_start', '<=', $end))
            ->where(fn($q) => $q->whereNull('date_end')->orWhereDate('date_end', '>=', $period))
            ->where(fn($q) => $q->whereNull('current_status_id')->orWhere('current_status_id', '!=', LeaseAgreementApprovalService::STATUS_REJECTED))
            ->whereNotNull('tenant_id')->whereNotNull('unit_id');
        if (Schema::hasTable('cb_tenant_history')) {
            $q->whereNotExists(function($h) use ($period) {
                $h->selectRaw('1')->from('cb_tenant_history as h')
                    ->whereColumn('h.property_id','sys_pm_lease_agreements.property_id')
                    ->whereColumn('h.unit_id','sys_pm_lease_agreements.unit_id')
                    ->whereColumn('h.tenant_id','sys_pm_lease_agreements.tenant_id')
                    ->whereDate('h.exit_date','<',$period)
                    ->whereRaw('(sys_pm_lease_agreements.date_start IS NULL OR h.exit_date >= sys_pm_lease_agreements.date_start)');
            });
        }
        if ($fixed) {
            $q->billable();
            if (\App\Models\UnitChange::installed()) {
                $q->whereRaw("NOT EXISTS (SELECT 1 FROM unit_changes uc WHERE uc.unit_id = sys_pm_lease_agreements.unit_id
                    AND uc.kind = 'status' AND uc.state = 'completed' AND uc.effective_on <= ?::date
                    AND CAST(uc.details->>'type' AS integer) IN (2,3)
                    AND NOT EXISTS (SELECT 1 FROM unit_changes newer WHERE newer.kind = 'status' AND newer.state = 'completed'
                        AND newer.unit_id = uc.unit_id AND newer.id > uc.id AND newer.effective_on <= ?::date))", [$period,$period]);
            }
        } else {
            $q->whereIn('lease_status', ['Active', 'Vacating', 'Terminated']);
        }
        return $q->orderBy('unit_id')->orderBy('id')->get();
    }

    public function post(Property $property, int $leaseId, string $month, string $due, ?float $amount, ?int $expectedPolicy = null, bool $skipExisting = false, ?string $batchNumber = null): ?DebtorInvoice {
        $month = InvoiceBillingService::firstOfMonth($month);
        return DB::transaction(function () use ($property, $leaseId, $month, $due, $amount, $expectedPolicy, $skipExisting, $batchNumber) {
            Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
            $policy = self::policy($property->id, $month);
            if (!$policy || $policy->mode === 'disabled') throw new RuntimeException('Configure an enabled water billing policy for this property and month first.');
            if ($expectedPolicy !== null && (int)$policy->id !== $expectedPolicy) throw new RuntimeException('Water billing settings changed. Reload and review the amounts.');
            $period = self::billPeriod($policy->mode, $month);
            $lease = $this->leases($property->id, $period, $policy->mode === 'fixed')->firstWhere('id', $leaseId);
            if (!$lease) throw new RuntimeException('Lease '.$leaseId.' did not qualify for the selected water billing period.');
            $item = InvoiceableItem::where('billing_code', self::CODE)->first();
            if (!$item || strtoupper(trim($item->item_name)) !== 'WATER BILL') throw new RuntimeException('Configure invoiceable item 0003 as Water Bill before posting.');
            $duplicate = DebtorInvoice::where('property_id', $property->id)->where('tenant_id', $lease->tenant_id)->where('unit_id', $lease->unit_id)->where('water_bill_period', $period)->exists();
            // Do not create a second invoice where an old manual invoice was already posted for this billing month.
            $legacy = DebtorInvoice::where('unit_id', $lease->unit_id)->where('tenant_id', $lease->tenant_id)
                ->whereNull('water_bill_period')->whereDate('returns_period', $month)
                ->whereRaw("(item_type_id = ? OR (item_type_id IS NULL AND (return_type_id = ? OR (COALESCE(return_type_id, '') = '' AND LOWER(narration) LIKE ?))))", [$item->id, $item->item_name, strtolower($item->item_name).' for %'])->exists();
            if ($duplicate || $legacy) {
                if ($skipExisting) return null;
                throw new RuntimeException('A water invoice already exists for lease '.$leaseId.' and this billing period. Review it before posting.');
            }
            if ($policy->mode === 'fixed') {
                $rates = json_decode($policy->unit_amounts ?? '{}', true);
                // Unconfigured/blank units are not charged; zero explicitly removes a recurring charge.
                $amount = (float)($rates[$lease->unit_id] ?? 0);
                if ($amount === 0.0) return null;
            }
            if ($amount === null || !is_finite($amount) || $amount <= 0 || $amount > 9999999999.99) throw new RuntimeException('Enter a positive water amount for lease '.$leaseId.'.');
            return $this->createSingleDebtorInvoice([
                'tenant_id'=>$lease->tenant_id, 'property_id'=>$property->id, 'unit_id'=>$lease->unit_id,
                'lease_id'=>$lease->id, 'item_type_id'=>$item->id, 'date_due'=>$due, 'returns_period'=>$month,
                'total_amount'=>round($amount, 2), 'water_policy_id'=>$policy->id,
                'water_bill_period'=>$period, 'water_payment_rule'=>$policy->payment_rule, 'batch_number'=>$batchNumber,
            ]);
        });
    }

    // Run with the monthly invoice transaction; failure rolls back the whole batch.
    public function generateFixed(string $month, string $due, ?int $propertyId = null, ?int $leaseId = null, ?string $batchNumber = null): int {
        if (!self::installed()) return 0;
        $ids = DB::table('property_water_billing_policies')->where('effective_month', '<=', $month)
            ->when($propertyId, fn($q) => $q->where('property_id', $propertyId))->distinct()->pluck('property_id');
        $count = 0;
        foreach (Property::whereIn('id', $ids)->orderBy('id')->get() as $property) {
            $policy = self::policy($property->id, $month);
            if ($policy?->mode !== 'fixed') continue;
            $leases = $this->leases($property->id, $month, true);

            $rates = json_decode($policy->unit_amounts ?? '{}', true);
            $leases = $leases->filter(fn($lease) => (float)($rates[$lease->unit_id] ?? 0) > 0);
            if ($leases->groupBy('unit_id')->contains(fn($group) => $group->count() > 1)) {
                throw new RuntimeException('Multiple billable leases share a unit at '.$property->property_name.'. Resolve the occupancy before fixed water billing.');
            }
            foreach ($leases as $lease) {
                if ($leaseId && (int)$lease->id !== $leaseId) continue;
                if ($this->post($property, $lease->id, $month, $due, null, (int)$policy->id, true, $batchNumber)) $count++;
            }
        }
        return $count;
    }

    /**
     * Bill fixed water for the monthly invoice run, one property at a time: a property with a faulty water setup is
     * undone on its own and reported, so it cannot undo the invoices of every other property.
     *
     * @param string $month
     * @param string $due
     * @param string|null $batchNumber
     */
    public function generateFixedForRun(string $month, string $due, ?string $batchNumber = null): array {
        $run = ['count' => 0, 'skipped' => []];
        if (!self::installed()) return $run;
        $ids = DB::table('property_water_billing_policies')->where('effective_month', '<=', $month)->distinct()->pluck('property_id');
        foreach (Property::whereIn('id', $ids)->orderBy('id')->get() as $property) {
            try {
                $run['count'] += DB::transaction(fn() => $this->generateFixed($month, $due, (int)$property->id, null, $batchNumber));
            } catch (\Throwable $e) {
                ErrorDispatcher::dispatch($e);
                $reason = $e instanceof \PDOException ? 'A database error stopped its water billing.' : $e->getMessage();
                Log::warning('Fixed water not billed for property '.$property->id.': '.$e->getMessage());
                $run['skipped'][] = trim($property->property_name.' ('.$property->reference_number.')').': '.$reason;
            }
        }
        return $run;
    }
}
