<?php

namespace App\Http\Controllers;

use App\Models\LeaseEscalation;
use App\Models\LeaseEscalationNotificationSetting;
use App\Models\UnitChange;
use App\Services\MovementBilling;
use App\Services\TenantReviewAccess;
use App\Services\UnitChangeEffects;
use App\Services\UnitChangeRegister;
use App\Services\UnitChangeService;
use App\Services\UnitChangeWorkflow;
use App\Services\WrongCodeCorrection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class UnitChangeController extends Controller
{
    public function __construct(private UnitChangeService $service, private UnitChangeWorkflow $workflow) {}

    public function index(Request $request, ?string $kind = null)
    {
        $actor = $request->user();
        $filters = $request->validate(['state' => 'nullable|string|max:40', 'q' => 'nullable|string|max:150',
            'property' => 'nullable|integer', 'month' => 'nullable|date_format:Y-m', 'process' => 'nullable|in:movement,rent,status,claim,override']);
        $register = app(UnitChangeRegister::class)->search($actor, $kind ?? ($filters['process'] ?? null), $filters);
        $create = $this->workflow->holds($actor, 'Field Officer') || $this->workflow->holds($actor, 'Director');

        $rentRoles = null;
        $rentSettings = null;
        if ($kind === 'rent' && TenantReviewAccess::permissionGranted($actor, 'create_lease_escalations')) {
            $rentSettings = LeaseEscalationNotificationSetting::first();
            $rentRoles = $this->workflow->roles()->sortBy('display_name');
        }

        return view('property.unit-changes.index', $register + compact('kind', 'filters', 'create', 'rentRoles', 'rentSettings'));
    }

    public function rentRecord(Request $request, int $id)
    {
        $actor = $request->user();
        abort_unless(app(UnitChangeRegister::class)->original($actor, 'rent')->where('r.id', $id)->exists(), 404);
        $review = LeaseEscalation::with(['property', 'unit', 'client', 'createdBy', 'leaseAgreement', 'approvals.user'])->findOrFail($id);
        $canReview = app(UnitChangeRegister::class)->mayReviewEarlierRent($actor, $review);
        $canCancel = false;
        if ($review->isApprovedPendingEffective()) {
            $roles = LeaseEscalationNotificationSetting::first()?->cancel_roles ?? [];
            $canCancel = empty($roles) || $actor->hasRole($roles);
        }

        return view('property.unit-changes.rent-record', compact('review', 'canReview', 'canCancel'));
    }

    public function create(Request $request, string $kind)
    {
        // A threshold override is asked for on the return itself, not from this form.
        abort_if($kind === 'override', 404);
        $actor = $request->user();
        abort_unless($this->workflow->hasPage($actor), 403);
        $prior = $request->filled('resubmit') ? UnitChange::where('kind', $kind)->where('creator_id', $actor->id)
            ->where('state', 'returned')->findOrFail($request->integer('resubmit')) : null;
        $properties = $this->workflow->properties($actor)->orderBy('property_name')->get(['id', 'property_name', 'reference_number']);
        $version = $this->workflow->current($kind);
        $direct = $this->workflow->direct($actor, $prior?->direct ?? $version['direct'], $kind);
        $destinations = $kind === 'movement' ? DB::table('sys_pm_properties as p')->leftJoin('sys_pm_clients as c', 'c.id', '=', 'p.client_id')
            ->orderBy('p.property_name')->get(['p.id', 'p.property_name', 'p.reference_number', 'c.names']) : [];

        $billing = $kind === 'movement' ? app(MovementBilling::class)->options() : [];

        return view('property.unit-changes.create', compact('billing', 'kind', 'properties', 'destinations', 'prior', 'direct', 'version'));
    }

    public function units(Request $request, int $property)
    {
        $actor = $request->user();
        abort_unless($this->workflow->hasPage($actor), 403);
        $destination = $request->boolean('destination');
        $allowed = $this->workflow->properties($actor);
        if (! $destination) {
            abort_unless($allowed->where('id', $property)->exists(), 403);
        }
        $q = DB::table('sys_pm_units as u')->where('u.property_id', $property);
        $fields = ['u.id', 'u.unit_code', 'u.unit_name', 'u.rent_amount', 'u.unit_type_id'];
        if ($destination) {
            $q->where(fn ($q) => $q->whereNull('u.unit_type_id')->orWhereNotIn('u.unit_type_id', ['2', '3']))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sys_pm_lease_agreements as l')->whereColumn('l.unit_id', 'u.id')
                    ->whereIn('l.current_status_id', [1, 5])->where(fn ($q) => $q->whereNull('l.lease_status')->orWhere('l.lease_status', '!=', 'Vacating')))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('sys_pm_clients as t')->whereColumn('t.unit_id', 'u.id')->where('t.type_id', 2));
        } else {
            $q->leftJoin('sys_pm_lease_agreements as l', fn ($join) => $join->on('l.unit_id', '=', 'u.id')->whereIn('l.current_status_id', [1, 5])->where('l.lease_status', 'Active'))
                ->leftJoin('sys_pm_clients as t', 't.id', '=', 'l.tenant_id');
            $names = 't.names';
            if (Schema::hasTable('cb_tenant_records')) {
                $q->leftJoin('cb_tenant_records as tr', 'tr.id', '=', 't.id');
                $names = DB::raw('COALESCE(tr.names,t.names) as names');
            }
            $fields = array_merge($fields, ['l.id as lease_id', $names,
                DB::raw('(select sum(a.current_balance) from sys_pm_debtors_invoices a where a.lease_id=l.id and a.tenant_id=l.tenant_id and a.current_balance>0 and a.current_status_id in (1,8)) as arrears'),
                DB::raw('(select sum(d.amount) from sys_pm_deposits d where d.lease_id=CAST(l.id AS varchar) and d.tenant_id=l.tenant_id) as deposit')]);
        }

        return response()->json($q->orderBy('u.unit_code')->get($fields));
    }

    public function paymentPreview(Request $request, WrongCodeCorrection $correction)
    {
        $actor = $request->user();
        abort_unless($this->workflow->hasPage($actor) && $this->workflow->hasPage($actor, '/unit-changes/claim'), 403);
        $properties = $this->workflow->properties($actor);
        $input = $request->validate(self::PAYMENT_RULES);
        $payment = $correction->payment($input, false);
        $property = $properties->where('id', $payment->property_id)->value('property_name');
        $tenant = $property ? DB::table('sys_pm_clients')->where('id', $payment->tenant_id)->value('names') : null;

        return response()->json(['property' => $property, 'tenant' => $tenant, 'amount' => $payment->amount,
            'code' => trim($input['wrong_code'])])->header('Cache-Control', 'no-store');
    }

    private const PAYMENT_RULES = ['reference' => 'required|string|max:255', 'paid_on' => 'required|date_format:Y-m-d',
        'wrong_code' => 'required|string|max:255', 'amount' => 'required|numeric|gt:0|decimal:0,2'];

    public function store(Request $request, string $kind)
    {
        abort_if($kind === 'override', 404);
        abort_unless($this->workflow->hasPage($request->user()), 403);
        if ($kind === 'claim') {
            $request->merge(['effective_on' => UnitChangeEffects::today()]);
        }
        $rules = ['units' => 'required|array|min:1|max:'.($kind === 'rent' ? 200 : 1), 'units.*' => 'required|integer|distinct',
            'effective_on' => 'required|date_format:Y-m-d', 'reason' => 'required|string|max:1500',
            'action' => 'required|in:submit,direct', 'notes' => 'nullable|required_if:action,direct|string|max:1500',
            'evidence' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|max:10240', 'resubmit' => 'nullable|integer'];
        $rules += match ($kind) {
            'movement' => ['destination_id' => 'required|integer', 'end' => 'required|date_format:Y-m-d|after:effective_on',
                'billing' => 'sometimes|array', 'billing.*.item' => 'required|integer|distinct',
                'billing.*.cycle' => 'required|integer', 'billing.*.amount' => 'required|numeric|gt:0|max:999999999|decimal:0,2',
                'carry' => 'nullable|boolean', 'required_deposit' => 'required|numeric|min:0|max:999999999|decimal:0,2'],
            'rent' => ['mode' => 'required|in:exact,flat,percent', 'value' => 'required|numeric|decimal:0,2|between:-999999999,999999999'],
            'status' => ['type' => 'required|integer|in:1,2,3', 'occupant' => 'nullable|string|max:255'],
            'claim' => self::PAYMENT_RULES,
        };
        if ($kind === 'claim' && ! $request->filled('resubmit')) {
            $rules['evidence'] = 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:10240';
        }
        $data = $request->validate($rules);
        if ($kind !== 'claim' && $data['effective_on'] < UnitChangeEffects::today()) {
            UnitChangeWorkflow::fail('Choose today or a future effective date. Prior periods need a separate accounting review.');
        }
        if ($kind === 'rent' && DB::table('sys_pm_units')->whereIn('id', $data['units'])->distinct()->count('property_id') !== 1) {
            UnitChangeWorkflow::fail('Choose units from one property per rent review.');
        }
        $file = $request->file('evidence')?->store('unit-changes', 'local');
        if ($file === false) {
            UnitChangeWorkflow::fail('The attachment could not be saved. Retry the upload.');
        }
        try {
            $rows = $this->service->submit($request->user(), $kind, $data, $file);
        } catch (\Throwable $e) {
            if ($file) {
                Storage::disk('local')->delete($file);
            }
            throw $e;
        }
        if (count($rows) > 1) {
            return redirect()->route('property.escalations.index')->with('success', count($rows).' rent reviews saved. '.$rows[0]->stage());
        }

        return redirect()->route('unit-changes.show', $rows[0]->id)->with('success', $rows[0]->reference().' saved. '.$rows[0]->stage());
    }

    public function show(Request $request, int $id)
    {
        $actor = $request->user();
        $c = $this->service->visible($actor, $id)->firstOrFail();
        $assigned = $c->state === 'pending' && $this->workflow->eligible($c, $c->step)->contains($actor->id);
        $direct = $this->workflow->direct($actor, $c->direct, $c->kind);
        $canCancel = $this->service->canCancel($actor, $c);
        $events = DB::table('unit_change_events as e')->leftJoin('josya_users as u', 'e.actor_id', '=', 'u.id')
            ->where('e.change_id', $id)->orderBy('e.id')->get(['e.*', 'u.name']);

        return view('property.unit-changes.show', compact('c', 'events', 'assigned', 'direct', 'actor', 'canCancel'));
    }

    public function evidence(Request $request, int $id)
    {
        $c = $this->service->visible($request->user(), $id)->firstOrFail();
        abort_unless($c->evidence, 404);

        return Storage::disk('local')->download($c->evidence, $c->reference().'.'.pathinfo($c->evidence, PATHINFO_EXTENSION));
    }

    public function decide(Request $request, int $id)
    {
        $data = $request->validate(['action' => 'required|in:approve,direct,reject,return,cancel', 'step' => 'required|integer',
            'revision' => 'required|integer', 'state' => 'required|string', 'notes' => 'nullable|required_unless:action,approve|string|max:1500']);
        $c = $this->service->decide($request->user(), $id, $data);

        return redirect()->route('unit-changes.show', $id)->with('success', 'Decision recorded. '.$c->stage());
    }

    public function publish(Request $request, string $kind)
    {
        $data = $request->validate(['version' => 'required|integer', 'steps' => 'required|array|min:1|max:10',
            'steps.*.role_id' => 'required|integer', 'steps.*.user_id' => 'nullable|integer', 'direct' => 'nullable|boolean']);
        $this->workflow->publish($kind, $data, $request->user());

        $version = $data['version'] + 1;

        return redirect(route('tenant-reviews.setup').'#'.$kind.'-approval')
            ->with('published_kind', $kind)
            ->with('success', UnitChange::LABELS[$kind].' version '.$version.' published.');
    }
}
