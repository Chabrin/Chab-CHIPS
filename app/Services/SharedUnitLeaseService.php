<?php

namespace App\Services;

use App\Models\LeaseAgreement;
use App\Models\TenantExitReview;
use App\Models\UnitChange;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Units with more than one lease to bill in the same month. The rent belongs to one tenant and the system cannot tell
 * which, so scheduled billing skips the unit and lists it until staff end the wrong lease.
 */
class SharedUnitLeaseService
{
    /**
     * The units to skip in a month, keyed by unit id, each with its property and the leases on it. Leases the month would
     * not bill anyway (not started, rejected, held by a tenant exit, a rent-free unit) do not count.
     *
     * @param string $month any date in the month being billed
     * @param int|null $propertyId one property, or null for all
     */
    public function forMonth(string $month, ?int $propertyId = null): Collection {
        $month = InvoiceBillingService::firstOfMonth($month);
        $lease = 'sys_pm_lease_agreements';
        $hold = TenantExitReview::billingHoldQuery($month)?->whereNotNull('lease_id')->select('lease_id');

        return LeaseAgreement::query()->billable()
            ->join('sys_pm_units as u', 'u.id', '=', "{$lease}.unit_id")
            ->join('sys_pm_properties as p', 'p.id', '=', "{$lease}.property_id")
            ->leftJoin('sys_pm_clients as t', 't.id', '=', "{$lease}.tenant_id")
            ->whereIn("{$lease}.unit_id", LeaseAgreement::query()->billable()->select('unit_id')->groupBy('unit_id')->havingRaw('COUNT(*) > 1'))
            ->whereRaw(InvoiceBillingService::leaseStartedSql($lease, $month))
            ->when(UnitChange::installed(), fn ($q) => $q->whereRaw(InvoiceBillingService::unitPaysRentSql("{$lease}.unit_id", $month)))
            ->when($hold, fn ($q) => $q->whereNotIn("{$lease}.id", $hold))
            ->when($propertyId, fn ($q) => $q->where("{$lease}.property_id", $propertyId))
            ->select("{$lease}.id", "{$lease}.unit_id", "{$lease}.date_start", 'u.unit_code', 'p.property_name', 'p.reference_number', 't.names as tenant')
            ->selectSub(DB::table('sys_pm_debtors_invoices as i')->selectRaw('MIN(i.returns_period)')->whereColumn('i.lease_id', "{$lease}.id"), 'first_billed')
            ->orderBy('p.property_name')->orderBy('u.unit_code')->orderBy("{$lease}.id")
            ->get()->toBase()->groupBy('unit_id')->filter(fn ($leases) => $leases->count() > 1)
            ->map(fn ($leases) => (object) ['unit_code' => $leases[0]->unit_code, 'property' => trim("{$leases[0]->property_name} ({$leases[0]->reference_number})"), 'leases' => $leases]);
    }

    /**
     * One line of text per unit: the unit, its property and the tenants on it (one name when it is entered twice).
     *
     * @param Collection $units as returned by forMonth()
     */
    public function lines(Collection $units): array {
        return $units->map(fn ($unit) => "{$unit->unit_code}, {$unit->property}: " . $unit->leases->map(fn ($lease) => trim((string) $lease->tenant) ?: "lease {$lease->id}")->unique()->implode(' / ') . " ({$unit->leases->count()} leases)")->values()->all();
    }
}
