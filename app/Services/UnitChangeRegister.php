<?php

namespace App\Services;

use App\Models\LeaseEscalation;
use App\Models\LeaseEscalationNotificationSetting;
use App\Models\TenantMovement;
use App\Models\UnitChange;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Page the original records and the workflow requests together, without importing or reposting them. */
class UnitChangeRegister
{
    public function __construct(private UnitChangeService $service) {}

    public function page(User $actor, ?string $kind, ?string $state): LengthAwarePaginator
    {
        return $this->search($actor, $kind, ['state' => $state])['changes'];
    }

    public function search(User $actor, ?string $kind, array $filters): array
    {
        $term = trim($filters['q'] ?? '');
        $scope = $this->service->visible($actor)->when($kind, fn ($q) => $q->where('kind', $kind))->toBase();
        $moves = ! $kind || $kind === 'movement' ? $this->original($actor, 'movement') : null;
        $reviews = ! $kind || $kind === 'rent' ? $this->original($actor, 'rent') : null;
        // Keep the full set of accessible choices available even when a search has no results.
        $propertyIds = (clone $scope)->select('property_id');
        foreach ([$moves, $reviews] as $earlier) {
            if ($earlier) {
                $propertyIds->unionAll((clone $earlier)->select('r.property_id'));
            }
        }
        $properties = DB::table('sys_pm_properties')->whereIn('id', $propertyIds)
            ->orderBy('property_name')->get(['id', 'property_name', 'reference_number']);
        $query = $scope->selectRaw("id, 'request' as source, created_at as entered, state, property_id, effective_on");
        if ($term !== '') {
            $query->whereRaw("strpos(lower(concat_ws(' ', upper(left(kind,3)) || '-' || lpad(id::text, greatest(6,length(id::text)), '0'),
                details->>'property', details->>'unit', details->>'tenant', details->>'occupant', details->>'new_property',
                details->>'new_unit', details->>'reference', details->>'wrong_code')), lower(?)) > 0", [$term]);
        }
        if ($moves) {
            $query->unionAll($this->earlier($moves, 'movement', $term)->selectRaw("r.id, 'movement' as source, r.date_time as entered,
                CASE r.current_status_id WHEN 1 THEN 'pending' WHEN 5 THEN 'completed' WHEN 41 THEN 'rejected' ELSE 'recorded' END as state,
                r.property_id, coalesce(r.new_lease_start_date,r.movement_date)::date as effective_on"));
        }
        if ($reviews) {
            $query->unionAll($this->earlier($reviews, 'rent', $term)->selectRaw("r.id, 'rent' as source, r.date_time as entered,
                CASE r.status WHEN 'pending_zm' THEN 'pending' WHEN 'pending_pm' THEN 'pending'
                WHEN 'approved_pending_effective' THEN 'scheduled' WHEN 'applied' THEN 'completed' ELSE r.status END as state,
                r.property_id, r.effective_date::date as effective_on"));
        }
        $entries = DB::query()->fromSub($query, 'register_entries');
        if (! empty($filters['property'])) {
            $entries->where('property_id', $filters['property']);
        }
        if (! empty($filters['month'])) {
            $start = Carbon::parse($filters['month'].'-01');
            $entries->whereBetween('effective_on', [$start->toDateString(), $start->endOfMonth()->toDateString()]);
        }
        // Keep all status totals available when switching from one status to another.
        $counts = (clone $entries)->groupBy('state')->selectRaw('state, count(*) as total')->pluck('total', 'state');
        $page = $entries->when($filters['state'] ?? null, fn ($q, $state) => $q->where('state', $state))
            ->orderByRaw('CASE WHEN entered IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('entered')->orderByDesc('id')->orderBy('source')->paginate(25)->withQueryString();
        $changes = $this->hydrate($page);

        return compact('changes', 'counts', 'properties');
    }

    private function earlier(Builder $q, string $kind, string $term): Builder
    {
        if ($term === '') {
            return $q;
        }
        $move = $kind === 'movement';
        if ($move) {
            $q->leftJoin('sys_pm_units as dest', 'dest.id', '=', 'r.unit_to_id')
                ->leftJoin('sys_pm_properties as dp', 'dp.id', '=', 'dest.property_id');
        } else {
            $q->leftJoin('sys_pm_lease_agreements as lease', 'lease.id', '=', 'r.lease_agreement_id');
        }
        $extra = $move ? ', dest.unit_code, dp.property_name' : '';

        return $q->leftJoin('sys_pm_properties as prop', 'prop.id', '=', 'r.property_id')
            ->leftJoin('sys_pm_units as unit', 'unit.id', '=', $move ? 'r.unit_from_id' : 'r.unit_id')
            ->leftJoin('sys_pm_clients as tenant', 'tenant.id', '=', $move ? 'r.tenant_id' : 'lease.tenant_id')
            ->leftJoin('cb_tenant_records as record', 'record.id', '=', 'tenant.id')
            ->whereRaw("strpos(lower(concat_ws(' ', coalesce(nullif(r.reference_number,''), '#' || r.id::text),
                prop.property_name, unit.unit_code, coalesce(record.names,tenant.names)$extra)), lower(?)) > 0", [$term]);
    }

    private function hydrate(LengthAwarePaginator $page): LengthAwarePaginator
    {
        $ids = fn ($source) => $page->getCollection()->where('source', $source)->pluck('id');
        $requests = UnitChange::whereKey($ids('request'))->get()->keyBy('id');
        $verified = DB::table('unit_change_events as e')->join('unit_changes as c', 'c.id', '=', 'e.change_id')
            ->whereIn('e.change_id', $ids('request'))->whereColumn('e.revision', 'c.revision')
            ->where('c.kind', 'claim')->where('e.step', 0)->whereIn('e.action', ['approved', 'direct_approved'])->pluck('e.action', 'e.change_id');
        $moves = TenantMovement::with(['property', 'unitFrom', 'unitTo.property', 'tenant.tenantRecord'])->whereKey($ids('movement'))->get()->keyBy('id');
        $reviews = LeaseEscalation::with(['property', 'unit', 'leaseAgreement.tenant.tenantRecord'])->whereKey($ids('rent'))->get()->keyBy('id');

        return $page->through(function ($entry) use ($requests, $moves, $reviews, $verified) {
            $id = $entry->id;
            if ($entry->source === 'request') {
                $c = $requests[$id];
                $d = $c->details;

                return (object) ['kind' => $c->kind, 'reference' => $c->reference(), 'property' => $d['property'], 'unit' => $d['unit'],
                    'destination' => $d['new_unit'] ?? null, 'destinationProperty' => $d['new_property'] ?? null,
                    'details' => $d, 'verification' => match ($verified[$id] ?? null) {
                        'approved' => 'Verified', 'direct_approved' => 'Director bypass', default => 'Unverified',
                    },
                    'tenant' => $d['tenant'] ?? $d['occupant'] ?? '-', 'date' => $c->effective_on,
                    'stage' => $c->stage(), 'state' => $c->state, 'url' => route('unit-changes.show', $id)];
            }
            $movement = $entry->source === 'movement';
            $row = $movement ? $moves[$id] : $reviews[$id];
            $date = $movement ? ($row->new_lease_start_date ?? $row->movement_date) : $row->effective_date;

            return (object) ['kind' => $entry->source, 'reference' => $row->reference_number ?: '#'.$id,
                'details' => $movement ? ['arrears' => $row->current_balance] : ['rent' => $row->previous_amount, 'new_rent' => $row->new_amount],
                'property' => $row->property?->property_name ?? '-',
                'unit' => $movement ? $row->unitFrom?->unit_code : ($row->unit?->unit_code ?? 'All units'),
                'destination' => $movement ? $row->unitTo?->unit_code : null, 'destinationProperty' => $movement ? $row->unitTo?->property?->property_name : null,
                'tenant' => ($movement ? $row->tenant?->names : $row->leaseAgreement?->tenant?->names) ?? '-',
                'date' => $date ? Carbon::parse($date) : null,
                'state' => $entry->state, 'stage' => $movement ? ($entry->state === 'pending' ? 'Pending confirmation' : ucfirst($entry->state)) : $row->status_label,
                'url' => route($movement ? 'property.movements.show' : 'unit-changes.rent-record', $id)];
        });
    }

    public function mayReviewEarlierRent(User $actor, LeaseEscalation $review): bool
    {
        if (! $review->isPending() || $review->created_by_id == $actor->id) {
            return false;
        }
        if (! $this->service->workflow->holds($actor, $review->isPendingZm() ? 'Zone Manager' : 'Property Manager')) {
            return false;
        }

        return $this->original($actor, 'rent')->where('r.id', $review->id)->exists();
    }

    public function original(User $actor, string $kind): Builder
    {
        $workflow = $this->service->workflow;
        abort_unless($workflow->hasPage($actor), 403);
        $move = $kind === 'movement';
        $key = $move ? 'movement_id' : 'rent_review_id';
        $query = DB::table(($move ? 'sys_pm_movement_requests' : 'cb_lease_escalations').' as r');
        // The result ID is the link. A matching reference alone is not evidence of the same request.
        $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('unit_changes as c')
            ->where('c.kind', $kind)->where('c.state', 'completed')->whereRaw("CAST(c.result ->> '$key' AS BIGINT) = r.id"));
        if ($workflow->holds($actor, 'Director')) {
            return $query;
        }
        $page = $move ? '/tenant/movements' : '/property/escalations';
        if (! $workflow->hasPage($actor, $page)) {
            return $query->whereRaw('1=0');
        }
        if (TenantReviewAccess::permissionGranted($actor, $move ? 'read_tenant_movements' : 'read_lease_escalations')) {
            return $query;
        }
        if (! $move && $workflow->holds($actor, 'Property Manager')) {
            return $query;
        }
        $cancelRoles = $move ? [] : (LeaseEscalationNotificationSetting::first()?->cancel_roles ?? []);
        $cancel = $cancelRoles && DB::table('cb_role_user as ru')->join('cb_roles as r', 'ru.role_id', '=', 'r.id')
            ->where('ru.user_id', $actor->id)->whereIn('r.name', $cancelRoles)->exists();

        return $query->where(function ($q) use ($move, $actor, $workflow, $cancel) {
            if ($cancel) {
                $q->orWhere('r.status', 'approved_pending_effective');
            }
            $q->orWhere($move ? 'r.created_by' : 'r.created_by_id', $actor->id);
            if ($workflow->holds($actor, 'Field Officer')) {
                $q->orWhereIn('r.property_id', $workflow->properties($actor)->select('id'));
            }
            if ($workflow->holds($actor, 'Zone Manager')) {
                $q->orWhereIn('r.property_id', DB::table('sys_pm_properties as p')->join('sys_set_zones as z', 'z.id', '=', 'p.zone_id')
                    ->join('sys_user_staff_links as s', 's.staff_id', '=', 'z.zone_manager_id')->where('s.user_id', $actor->id)->select('p.id'));
            }
        });
    }
}
