<?php

namespace App\Services;

use App\Models\LeaseAgreement;
use App\Models\LeaseEscalation;
use App\Models\TenantHistory;
use App\Models\TenantMovement;
use App\Models\UnitChange;
use App\Services\UnitChangeWorkflow as Check;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UnitChangeEffects
{
    /**
     * @param ReturnThresholdOverrideService $overrides saves a threshold override at its last approval
     */
    public function __construct(private ReturnThresholdOverrideService $overrides) {}

    public static function today(): string
    {
        return now('Africa/Nairobi')->toDateString();
    }

    public static function unit(int $id)
    {
        return DB::table('sys_pm_units as u')->join('sys_pm_properties as p', 'p.id', '=', 'u.property_id')
            ->where('u.id', $id)->first(['u.*', 'p.property_name', 'p.client_id as owner', 'p.zone_id as zone']);
    }

    private function lease(int $id): ?object
    {
        $leases = DB::table('sys_pm_lease_agreements')->where('unit_id', $id)
            ->whereIn('current_status_id', [1, 5])->where(fn ($q) => $q->whereNull('lease_status')->orWhere('lease_status', '!=', 'Vacating'))
            ->lockForUpdate()->get();
        if ($leases->count() > 1) {
            Check::fail('Multiple current leases exist for this unit. Resolve the lease assignments first.');
        }

        return $leases->first();
    }

    /** Lock units in the same order for competing transfers. Build all amounts from the database. */
    public function inspect(string $kind, array $input, string $date, ?int $ignore = null): array
    {
        $id = (int) $input['unit_id'];
        $dest = $kind === 'movement' ? (int) $input['destination_id'] : null;
        $ids = array_filter([$id, $dest]);
        DB::table('sys_pm_units')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $unit = self::unit($id);
        if (! $unit) {
            Check::fail('Select an existing unit.');
        }
        if ($kind !== 'claim' && UnitChange::whereIn('state', ['pending', 'scheduled', 'blocked'])
            ->whereNotIn('kind', ['claim', ReturnThresholdOverrideService::KIND])->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->where(fn ($q) => $q->whereIn('unit_id', $ids)->orWhereIn('destination_id', $ids))->exists()) {
            Check::fail('A unit already has an open request. Complete or cancel it first.');
        }
        if ($kind !== 'claim' && (TenantMovement::where('current_status_id', 1)
            ->where(fn ($q) => $q->whereIn('unit_from_id', $ids)->orWhereIn('unit_to_id', $ids))->exists()
            || LeaseEscalation::whereIn('status', ['pending_zm', 'pending_pm', 'approved_pending_effective'])->whereIn('unit_id', $ids)->exists())) {
            Check::fail('An earlier movement or rent review is still open for this unit. Check the register before submitting another change.');
        }
        $lease = $this->lease($id);
        $current = in_array((string) $unit->unit_type_id, ['2', '3'], true) ? (int) $unit->unit_type_id : 1;
        $base = ['unit_id' => $id, 'property_id' => $unit->property_id, 'property' => $unit->property_name,
            'unit' => $unit->unit_code, 'owner_id' => $unit->owner, 'original_classification' => $unit->unit_type_id, 'current_type' => $current,
            'rent' => round((float) $unit->rent_amount, 2), 'reason' => trim($input['reason'])];

        if ($kind === 'status') {
            $type = (int) $input['type'];
            if ($type === $current) {
                Check::fail('Select a different use for this unit.');
            }
            if ($lease || DB::table('sys_pm_clients')->where('unit_id', $id)->where('type_id', 2)->exists()) {
                Check::fail('This unit still has a tenant or lease. Complete the movement or exit before changing how it is used.');
            }
            $pending = DB::table('sys_pm_recoveries')->where('unit_id', $id)->where('current_status_id', 1)->sum('amount');
            $arrears = DB::table('sys_pm_debtors_invoices')->where('unit_id', $id)->whereIn('current_status_id', [1, 8])->sum('current_balance');
            if ($type !== 1 && ! trim($input['occupant'] ?? '')) {
                Check::fail('Enter the owner or caretaker name.');
            }

            return $base + ['type' => $type, 'occupant' => $type === 1 ? null : trim($input['occupant']),
                'pending_recoveries' => (float) $pending, 'outstanding' => (float) $arrears];
        }
        if (! $lease || $lease->lease_status !== 'Active' || $lease->property_id != $unit->property_id ||
            ($lease->client_id && $lease->client_id != $unit->owner) || $current !== 1) {
            Check::fail('Select a normal rental unit with one active lease under the current landlord.');
        }
        if ($lease->date_start && $date < substr($lease->date_start, 0, 10)) {
            Check::fail('The effective date precedes this lease.');
        }
        if (Schema::hasTable('tenant_reviews') && DB::table('tenant_reviews')->where('lease_id', $lease->id)->where('stage', '!=', 'approved')->exists()) {
            Check::fail('Complete the tenant onboarding review first.');
        }
        $tenant = DB::table('sys_pm_clients')->where('id', $lease->tenant_id)->lockForUpdate()->first();
        if (! $tenant) {
            Check::fail('The lease has no tenant record.');
        }
        $identity = Schema::hasTable('cb_tenant_records') ? DB::table('cb_tenant_records')->find($tenant->id) : null;
        $base += ['lease_id' => $lease->id, 'tenant_id' => $tenant->id, 'tenant' => $identity->names ?? $tenant->names];
        if ($kind === 'movement') {
            $document = $identity->national_id ?? $identity->passport_number ?? $tenant->national_id ?? null;
            $base += ['phone' => $identity->phone ?? $tenant->mobile_number ?? null,
                'identity' => $document ? '…'.substr($document, -4) : null];
        }
        if ($kind === 'claim') {
            return $base + app(WrongCodeCorrection::class)->inspect($input, $lease, $ignore);
        }
        if (Schema::hasTable('cb_tenant_exits') && DB::table('cb_tenant_exits')->where('tenant_id', $tenant->id)
            ->where('unit_id', $id)->where('current_status_id', 1)->exists()) {
            Check::fail('Resolve the pending tenant exit first.');
        }

        if ($kind === 'rent') {
            $value = (float) $input['value'];
            $new = round(match ($input['mode']) {
                'percent' => $base['rent'] * (1 + $value / 100),
                'flat' => $base['rent'] + $value,
                'exact' => $value,
            }, 2);
            if ($new <= 0 || $new > 999999999.99 || $new == $base['rent']) {
                Check::fail('Enter a positive new rent different from the existing amount.');
            }

            return $base + ['mode' => $input['mode'], 'value' => $value, 'new_rent' => $new, 'difference' => round($new - $base['rent'], 2)];
        }

        $to = self::unit($dest);
        if (! $to || $id === $dest || $this->lease($dest) || in_array((string) $to->unit_type_id, ['2', '3'], true) ||
            $to->rent_amount <= 0 || DB::table('sys_pm_clients')->where('unit_id', $dest)->where('type_id', 2)->exists()) {
            Check::fail('Choose another vacant normal rental unit with rent set and no existing assignment.');
        }
        if ($tenant->unit_id && $tenant->unit_id != $id) {
            Check::fail('The tenant record points to another unit. Check the assignment first.');
        }
        $sla = DB::table('sys_pm_service_agreements')->where('property_id', $to->property_id)->where('current_status_id', 5)
            ->where(fn ($q) => $q->whereNull('date_start')->orWhereDate('date_start', '<=', $date))
            ->orderByDesc('date_start')->orderByDesc('id')->first();
        if (! $sla || (! empty($sla->client_d) && $sla->client_d != $to->owner)) {
            Check::fail('The destination property needs an approved SLA for its landlord.');
        }
        if ($sla->date_start && substr($sla->date_start, 0, 10) > $date) {
            Check::fail('The destination SLA has not started by the move date.');
        }
        $deposit = DB::table('sys_pm_deposits')->where('lease_id', $lease->id)->where('tenant_id', $tenant->id)->lockForUpdate()->get();
        $arrears = DB::table('sys_pm_debtors_invoices')->where('lease_id', $lease->id)->where('tenant_id', $tenant->id)
            ->whereIn('current_status_id', [1, 8])->where('current_balance', '>', 0)->lockForUpdate()->get();
        $carry = (bool) ($input['carry'] ?? false);
        if (! $unit->owner || ! $to->owner) {
            Check::fail('Both properties need an assigned landlord.');
        }
        $sameOwner = $unit->owner == $to->owner;
        if (! $sameOwner && $carry) {
            Check::fail('Arrears belong to the original landlord. Clear the carry option for this transfer.');
        }
        $held = (float) $deposit->sum('amount');
        $required = (float) $input['required_deposit'];

        $items = app(MovementBilling::class)->inspect($input['billing'] ?? [], (float) $to->rent_amount);

        return $base + ['billing' => $items, 'destination_id' => $dest, 'new_property' => $to->property_name, 'new_property_id' => $to->property_id,
            'new_unit' => $to->unit_code, 'new_owner_id' => $to->owner, 'new_rent' => (float) $to->rent_amount, 'new_sla' => $sla->id,
            'zone' => $to->zone, 'end' => $input['end'], 'carry' => $carry, 'arrears' => round($arrears->sum('current_balance'), 2),
            'deposit' => $held, 'required_deposit' => $required, 'deposit_difference' => round($required - ($sameOwner ? $held : 0), 2),
            'deposit_instruction' => $sameOwner ? 'Transfer existing deposit' : 'Retain with original landlord for separate settlement',
            'open_invoice_ids' => $arrears->pluck('id')->sort()->values()->all(), 'deposit_ids' => $deposit->pluck('id')->sort()->values()->all()];
    }

    public function apply(UnitChange $change, int $actor): array
    {
        // A threshold override is not about the unit: its last approval only saves the override for the next generation.
        if ($change->kind === ReturnThresholdOverrideService::KIND) {
            return $this->overrides->apply($change, $actor);
        }
        $date = $change->effective_on->toDateString();
        $d = $this->inspect($change->kind, $change->details, $date, $change->id);
        $approved = $change->details;
        // Requests submitted before billing lines were added already approved the destination rent.
        if ($change->kind === 'movement' && ! isset($approved['billing'])) {
            $approved['billing'] = $d['billing'];
        }
        if ($d != $approved) {
            Check::fail('The unit, tenant or financial amounts changed. Return this request for fresh review.');
        }
        if ($change->kind === 'claim') {
            return app(WrongCodeCorrection::class)->apply($change, $actor);
        }
        $unit = DB::table('sys_pm_units')->where('id', $change->unit_id);
        if ($change->kind === 'status') {
            if ($d['pending_recoveries'] != 0) {
                Check::fail('Resolve pending recoveries before changing how this unit is used.');
            }
            $classification = $d['type'];
            if ($classification === 1) {
                $prior = UnitChange::where('unit_id', $change->unit_id)->where('kind', 'status')->where('state', 'completed')->latest('id')->get()
                    ->first(fn ($previous) => $previous->details['current_type'] === 1);
                $classification = $prior?->details['original_classification'] ?? 1;
            }
            $unit->update(['unit_type_id' => $classification, 'occupancy_status_id' => $d['type'] === 1 ? 31 : 38]);

            return ['status' => UnitChange::TYPES[$d['type']]];
        }
        $month = substr($date, 0, 7).'-01';
        $rent = DB::table('sys_set_invoiceable_items')->where('billing_code', '0024')->pluck('id');
        $future = DB::table('sys_pm_debtors_invoices')->where('lease_id', $d['lease_id'])->where('current_status_id', '!=', 3)
            ->whereRaw('COALESCE(returns_period, date_due) >= ?', [$month]);
        if ($change->kind === 'rent') {
            $future->where(fn ($q) => $q->whereIn('item_type_id', $rent)->orWhereRaw("UPPER(return_type_id) = 'RENT'")
                ->orWhereRaw("UPPER(narration) LIKE 'RENT FOR %'"));
            if ($future->exists()) {
                Check::fail('Rent is already invoiced for this period. Review the invoice or select a later effective month.');
            }
            $unit->update(['rent_amount' => $d['new_rent']]);
            DB::table('sys_pm_clients')->where('id', $d['tenant_id'])->where('unit_id', $d['unit_id'])->update(['rent_amount' => $d['new_rent']]);
            DB::table('sys_pm_lease_agreements_27_repeat')->where('parent_id', $d['lease_id'])->whereIn('item_id', $rent)->update(['amount' => $d['new_rent']]);
            $record = LeaseEscalation::create(['date_time' => $change->created_at, 'reference_number' => $change->reference(),
                'client_id' => $d['owner_id'], 'property_id' => $d['property_id'], 'unit_id' => $d['unit_id'], 'lease_agreement_id' => $d['lease_id'],
                'scope' => 'unit', 'escalation_type' => $d['mode'] === 'percent' ? 'percentage' : 'flat_rate',
                'escalation_value' => $d['mode'] === 'percent' ? $d['value'] : $d['difference'], 'previous_amount' => $d['rent'],
                'new_amount' => $d['new_rent'], 'effective_date' => $date, 'status' => 'applied', 'applied_at' => now(),
                'created_by_id' => $change->creator_id, 'notes' => $d['reason'], 'current_status_id' => 5]);

            return ['rent_review_id' => $record->id, 'rent' => $d['new_rent']];
        }
        if ($future->whereRaw('COALESCE(returns_period, date_due) >= ?', [$date])->exists()) {
            Check::fail('The previous lease already has invoices from the movement date. Reconcile them before effecting this move.');
        }

        return $this->move($change, $actor, $date, $d);
    }

    private function move(UnitChange $change, int $actor, string $date, array $d): array
    {
        $old = LeaseAgreement::findOrFail($d['lease_id']);
        $start = CarbonImmutable::parse($date);
        $old->update(['lease_status' => 'Terminated', 'current_status_id' => 28, 'date_end' => $date, 'open_ended' => false]);
        $to = self::unit($d['destination_id']);
        $new = LeaseAgreement::create(['date_time' => now(), 'date_start' => $date, 'date_end' => $d['end'], 'open_ended' => false,
            'years' => max(1, (int) $start->diffInYears($d['end'])), 'tenant_id' => $d['tenant_id'], 'client_id' => $to->owner,
            'property_id' => $to->property_id, 'unit_id' => $to->id, 'zone_id' => $to->zone, 'sla_id' => $d['new_sla'],
            'service_charges_amount' => collect($d['billing'])->firstWhere('code', '2001')['amount'] ?? null,
            'linked_lease_id' => $old->id, 'created_by_id' => $actor, 'lease_status' => 'Active', 'current_status_id' => 5,
            'auto_renewal' => $old->auto_renewal, 'escalation_rate' => $old->escalation_rate ?? 0,
            'escalation_frequency' => $old->escalation_frequency ?? 'Annually', 'initial_water_meter_reading' => $to->initial_water_meter_reading ?? 0]);
        $new->update(['ref_number' => sprintf('%s-L%05d', $to->unit_code, $new->id)]);
        DB::table('sys_pm_units')->where('id', $old->unit_id)->update(['occupancy_status_id' => 31]);
        DB::table('sys_pm_units')->where('id', $to->id)->update(['occupancy_status_id' => 38]);
        DB::table('sys_pm_clients')->where('id', $old->tenant_id)->update(['unit_id' => $to->id, 'property_id' => $to->property_id,
            'sla_id' => $new->sla_id, 'rent_amount' => $to->rent_amount, 'lease_start_date' => $date, 'lease_years' => $new->years]);
        TenantHistory::create(['tenant_id' => $old->tenant_id, 'unit_id' => $old->unit_id, 'property_id' => $old->property_id,
            'landlord_id' => $old->client_id, 'lease_start_date' => $old->date_start, 'rent_amount' => $d['rent'], 'sla_id' => $old->sla_id,
            'exit_date' => $date, 'duration_days' => $old->date_start ? (int) $old->date_start->diffInDays($start) : 0,
            'exit_reason' => 'Movement '.$change->reference(), 'recorded_by' => $actor]);
        $context = ['unit_id' => $to->id, 'property_id' => $to->property_id, 'zone_id' => $to->zone, 'lease_id' => $new->id, 'sla_id' => $new->sla_id];
        if ($d['new_owner_id'] == $d['owner_id']) {
            DB::table('sys_pm_deposits')->whereIn('id', $d['deposit_ids'])->update($context);
            if ($d['carry']) {
                if (DB::table('cb_returns_clients')->whereIn('invoice_id', $d['open_invoice_ids'])->exists()) {
                    Check::fail('An outstanding invoice is already on a landlord return. Keep it on the previous lease or reconcile the return first.');
                }
                DB::table('sys_pm_debtors_invoices')->whereIn('id', $d['open_invoice_ids'])->update($context);
            }
        }
        $movement = TenantMovement::create(['date_time' => now(), 'movement_date' => $date, 'created_by' => $change->creator_id,
            'zone_id' => $old->zone_id, 'client_id' => $old->client_id, 'property_id' => $old->property_id, 'sla_id' => $old->sla_id,
            'lease_id' => $old->id, 'unit_from_id' => $old->unit_id, 'unit_to_id' => $to->id, 'new_lease_id' => $new->id,
            'tenant_id' => $old->tenant_id, 'current_status_id' => 5, 'current_balance' => $d['arrears'], 'move_with_balance' => $d['carry'],
            'reference_number' => $change->reference(), 'new_lease_start_date' => $date, 'new_lease_end_date' => $d['end']]);

        app(MovementBilling::class)->store($movement->id, $new->id, $d['billing']);

        return ['movement_id' => $movement->id, 'lease_id' => $new->id, 'lease_reference' => $new->ref_number];
    }
}
