<?php

namespace App\Services;

use App\Models\UnitChange;
use App\Models\User;
use App\Services\UnitChangeWorkflow as Check;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Overrides of the 85% rule on a rent line of a draft return.
 *
 * The 85% rule only decides whether a rent line is paid to the landlord (payable) or withheld. An override is a request
 * that goes through the 'override' flow of Approval Setup (Unit Change Approvals) and has no effect on the return until
 * the last approval. The approved override is then saved here and read by generation (ReturnsPayThresholdTrait), so a
 * regenerated draft keeps it. The field officer regenerates the property's draft to apply it.
 */
class ReturnThresholdOverrideService
{
    public const KIND = 'override';
    public const RELEASE = 'release';
    public const WITHHOLD = 'withhold';
    public const TABLE = 'cb_returns_threshold_overrides';

    /** States of a request that is still waiting for a decision or for the final approval to take effect. */
    private const OPEN_STATES = ['pending', 'scheduled', 'blocked'];

    /**
     * @param UnitChangeWorkflow $workflow who may ask, which properties a field officer owns
     * @param ReturnApprovalWorkflowService $approvals tells whether a return was already forwarded
     */
    public function __construct(private UnitChangeWorkflow $workflow, private ReturnApprovalWorkflowService $approvals) {}

    /**
     * Whether the override tables exist (the unit change and override migrations have run).
     */
    public function installed(): bool {
        return UnitChange::installed() && Schema::hasTable(self::TABLE);
    }

    /**
     * Plain label of a direction, for screens and messages.
     *
     * @param string $direction
     */
    public function directionLabel(string $direction): string {
        return $direction === self::RELEASE ? 'Pay this rent' : 'Hold back this rent';
    }

    /**
     * Whether the user may start an override on a property: the field officer of the property (or a director), who
     * also holds the Unit Change Approvals page.
     *
     * @param User $actor
     * @param int $propertyId
     */
    public function actorMayRequest(User $actor, int $propertyId): bool {
        if (! $this->installed() || ! $this->workflow->hasPage($actor)) {
            return false;
        }
        try {
            return $this->workflow->properties($actor)->where('id', $propertyId)->exists();
        } catch (HttpException $e) {
            return false;
        }
    }

    /**
     * Whether a return line can be overridden at all: a rent line of the month, of a draft main return.
     *
     * @param object $line row of cb_returns_clients
     */
    public function lineIsEligible(object $line): bool {
        return ($line->entry_type ?? null) === 'RENT CURRENT' && ($line->dr_cr ?? null) === 'CR'
            && ! empty($line->invoice_id) && ! empty($line->property_id) && ! empty($line->unit_id) && $line->payable_status !== null;
    }

    /**
     * Whether the 85% decision on the line currently pays the landlord.
     *
     * @param object $line row of cb_returns_clients
     */
    public function linePays(object $line): bool {
        return in_array((int) $line->payable_status, [1, 2, 3], true);
    }

    /**
     * Check a request and build its details. Nothing is saved: the controller opens the approval request with them.
     * Refuses with a plain message when the line, the return, the direction or the user does not qualify.
     *
     * @param User $actor
     * @param int $lineId
     * @param string $direction release or withhold
     * @param string $reason
     * @return array details of the request, with unit_id and property_id
     */
    public function prepareRequest(User $actor, int $lineId, string $direction, string $reason): array {
        if (! $this->installed()) {
            Check::fail('Threshold overrides are not set up yet. Run the database migrations first.');
        }
        $reason = trim($reason);
        if (! in_array($direction, [self::RELEASE, self::WITHHOLD], true)) {
            Check::fail('Choose whether to pay or hold back this rent.');
        }
        if (mb_strlen($reason) < 5) {
            Check::fail('Give a reason of at least five characters.');
        }
        $line = DB::table('cb_returns_clients')->where('id', $lineId)->first();
        if (! $line || ! $this->lineIsEligible($line)) {
            Check::fail('Only the rent line of a unit, with an 85% decision, can be overridden.');
        }
        $return = DB::table('cb_returns_summary')->where('return_code', $line->return_code)->orderBy('id')->first();
        if (! $return || $return->return_type !== 'MAINRETURN') {
            Check::fail('Only a property return can carry an override.');
        }
        if ((int) $return->approved_status === 1 || (int) $return->paid_status === 1) {
            Check::fail('This return is already approved or paid.');
        }
        // Once the field officer has forwarded the return to the approvers its figures are frozen.
        if ($message = $this->approvals->forwardRefusal($return)) {
            Check::fail($message);
        }
        if (! $this->actorMayRequest($actor, (int) $line->property_id)) {
            Check::fail('Only the field officer of this property or a Director can ask for a threshold override.');
        }
        if (in_array((int) $line->payable_status, [34, 35, 36, 37], true)) {
            Check::fail('A recovery is marked on this line. Clear it before asking for an override.');
        }
        $pays = $this->linePays($line);
        if ($direction === self::RELEASE && $pays) {
            Check::fail('This rent is already being paid.');
        }
        if ($direction === self::WITHHOLD && ! $pays) {
            Check::fail('This rent is already held back.');
        }
        $invoice = DB::table('sys_pm_debtors_invoices')->where('id', $line->invoice_id)->first(['id', 'created_by']);
        if ($direction === self::WITHHOLD && (! $invoice || empty($invoice->created_by))) {
            Check::fail('This invoice came from the old system. Held-back rent of an old invoice is not picked up by a later return, so it cannot be held back.');
        }
        $period = (int) $line->return_period;
        if ($this->openRequest((int) $line->property_id, $period, (int) $line->invoice_id)) {
            Check::fail('An override request for this rent is already waiting for approval.');
        }

        return [
            'property_id' => (int) $line->property_id,
            'unit_id' => (int) $line->unit_id,
            'property' => (string) DB::table('sys_pm_properties')->where('id', $line->property_id)->value('property_name'),
            'unit' => (string) $line->unit_code,
            'tenant' => (string) $line->tenant_name,
            'tenant_id' => $line->tenant_id ? (int) $line->tenant_id : null,
            'invoice_id' => (int) $line->invoice_id,
            'return_period' => (string) $period,
            'return_code' => (string) $line->return_code,
            'direction' => $direction,
            'action' => $this->directionLabel($direction),
            'pay_percentage' => $line->pay_percentage,
            'rent_amount' => round((float) $line->amount_payable_landlord, 2),
            'reason' => $reason,
        ];
    }

    /**
     * Take effect at the last approval: save the override so the next generation of the property reads it. The return
     * itself is not touched here. An earlier active override of the same rent is superseded and keeps its row.
     *
     * @param UnitChange $change the approved request
     * @param int $actor the user giving the last approval
     * @return array saved in the request as its result
     */
    public function apply(UnitChange $change, int $actor): array {
        $details = $change->details;
        $invoiceId = (int) $details['invoice_id'];
        $period = (int) $details['return_period'];
        $propertyCode = DB::table('sys_pm_properties')->where('id', $details['property_id'])->value('reference_number');
        $closed = DB::table('cb_returns_summary')->where('property_code', $propertyCode)->where('return_period', (string) $period)
            ->where(fn ($query) => $query->where('approved_status', 1)->orWhere('paid_status', 1))->exists();
        if ($closed) {
            Check::fail('The return of this property for the period is already approved or paid, so the override cannot be applied. Reject this request.');
        }

        return DB::transaction(function () use ($change, $details, $actor, $invoiceId, $period) {
            DB::table(self::TABLE)->where('invoice_id', $invoiceId)->where('return_period', $period)->whereNull('reversed_at')
                ->update(['reversed_at' => now(), 'reversed_by' => $actor]);
            $id = DB::table(self::TABLE)->insertGetId([
                'invoice_id' => $invoiceId,
                'return_period' => $period,
                'property_id' => (int) $details['property_id'],
                'unit_id' => $details['unit_id'] ?? null,
                'tenant_id' => $details['tenant_id'] ?? null,
                'direction' => $details['direction'],
                'reason' => $details['reason'],
                'unit_change_id' => $change->id,
                'requested_by' => $change->creator_id,
                'approved_by' => $actor,
                'created_at' => now(),
            ]);

            return ['override_id' => $id, 'direction' => $details['direction']];
        });
    }

    /**
     * The open request for one rent, if any.
     *
     * @param int $propertyId
     * @param int $period YYYYMM
     * @param int $invoiceId
     */
    public function openRequest(int $propertyId, int $period, int $invoiceId): ?UnitChange {
        return $this->openRequests($propertyId, $period)->first(fn ($change) => (int) ($change->details['invoice_id'] ?? 0) === $invoiceId);
    }

    /**
     * Requests of a property and period that are still waiting for a decision or for the final approval.
     *
     * @param int $propertyId
     * @param int $period YYYYMM
     */
    public function openRequests(int $propertyId, int $period) {
        return UnitChange::where('kind', self::KIND)->whereIn('state', self::OPEN_STATES)->where('property_id', $propertyId)->get()
            ->filter(fn ($change) => (string) ($change->details['return_period'] ?? '') === (string) $period)->values();
    }

    /**
     * Active overrides of a property and period, newest last.
     *
     * @param int $propertyId
     * @param int $period YYYYMM
     */
    public function activeOverrides(int $propertyId, int $period) {
        return DB::table(self::TABLE)->where('property_id', $propertyId)->where('return_period', $period)
            ->whereNull('reversed_at')->orderBy('id')->get();
    }

    /**
     * What the details page shows against each rent line: the open request or the active override, keyed by invoice.
     *
     * @param int $propertyId
     * @param int $period YYYYMM
     * @return array invoice id => state (pending, approved or applied), direction, reference, url
     */
    public function lineStates(int $propertyId, int $period): array {
        if (! $this->installed()) {
            return [];
        }
        $states = [];
        foreach ($this->activeOverrides($propertyId, $period) as $override) {
            $states[(int) $override->invoice_id] = ['state' => $override->applied_at ? 'applied' : 'approved', 'direction' => $override->direction,
                'reference' => null, 'url' => null, 'reason' => $override->reason];
        }
        foreach ($this->openRequests($propertyId, $period) as $change) {
            $states[(int) $change->details['invoice_id']] = ['state' => 'pending', 'direction' => $change->details['direction'],
                'reference' => $change->reference(), 'url' => route('unit-changes.show', $change->id, false), 'reason' => $change->details['reason'] ?? null];
        }

        return $states;
    }

    /**
     * Everything the return details page needs to show overrides: per rent line whether a button is offered and what a
     * new request would ask for, the open request or active override on it, and the banner above the lines.
     *
     * @param User $actor
     * @param object $return row of cb_returns_summary
     * @return array lines keyed by the line id (each with the encrypted token to post back), and the banner
     */
    public function pageData(User $actor, object $return): array {
        $empty = ['lines' => [], 'banner' => ['pending' => 0, 'unapplied' => 0, 'references' => [], 'regenerate' => null]];
        if (! $this->installed() || $return->return_type !== 'MAINRETURN' || empty($return->property_code)) {
            return $empty;
        }
        $propertyId = (int) DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('id');
        $period = (int) $return->return_period;
        if (! $propertyId || ! $period) {
            return $empty;
        }
        $draft = (int) $return->approved_status !== 1 && (int) $return->paid_status !== 1 && $this->approvals->forwardRefusal($return) === null;
        $mayRequest = $draft && $this->actorMayRequest($actor, $propertyId);
        $states = $this->lineStates($propertyId, $period);
        $lines = DB::table('cb_returns_clients')->where('return_code', $return->return_code)->where('entry_type', 'RENT CURRENT')
            ->where('dr_cr', 'CR')->whereNotNull('invoice_id')->get();
        $created = DB::table('sys_pm_debtors_invoices')->whereIn('id', $lines->pluck('invoice_id'))->pluck('created_by', 'id');
        $page = [];
        foreach ($lines as $line) {
            if (! $this->lineIsEligible($line)) {
                continue;
            }
            $pays = $this->linePays($line);
            $direction = $pays ? self::WITHHOLD : self::RELEASE;
            $state = $states[(int) $line->invoice_id] ?? null;
            $open = $state && in_array($state['state'], ['pending', 'approved'], true);
            $recovery = in_array((int) $line->payable_status, [34, 35, 36, 37], true);
            $page[(int) $line->id] = [
                'token' => encrypt($line->id),
                'can_override' => $mayRequest && ! $open && ! $recovery && ($direction === self::RELEASE || ! empty($created[$line->invoice_id])),
                'direction' => $direction,
                'action' => $this->directionLabel($direction),
                'override' => $state,
            ];
        }
        $pending = collect($states)->where('state', 'pending');
        $unapplied = collect($states)->where('state', 'approved')->count();

        return ['lines' => $page, 'banner' => [
            'pending' => $pending->count(),
            'unapplied' => $unapplied,
            'references' => $pending->pluck('reference')->values()->all(),
            'regenerate' => $draft && $this->actorMayRequest($actor, $propertyId) ? [
                'month' => sprintf('%04d-%02d', (int) $return->year, (int) $return->month),
                'property_id' => $propertyId,
                'url' => route('returns.generate.process'),
            ] : null,
        ]];
    }

    /**
     * Why a return of a property cannot go forward or be approved yet because of an override: a request still waiting
     * for approval, or an approved override that the draft has not picked up (it has to be regenerated).
     * Reads only the database, so it can be called from the approval services directly.
     *
     * @param object $return row of cb_returns_summary
     */
    public static function forwardBlock(object $return): ?string {
        if (! UnitChange::installed() || ! Schema::hasTable(self::TABLE) || empty($return->property_code)) {
            return null;
        }
        $propertyId = (int) DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('id');
        $period = (int) ($return->return_period ?? 0);
        if (! $propertyId || ! $period) {
            return null;
        }
        $open = UnitChange::where('kind', self::KIND)->whereIn('state', self::OPEN_STATES)->where('property_id', $propertyId)->get()
            ->first(fn ($change) => (string) ($change->details['return_period'] ?? '') === (string) $period);
        if ($open) {
            return 'An override request (' . $open->reference() . ') on this return is waiting for approval. Forward or approve the return after it is decided.';
        }
        $unapplied = DB::table(self::TABLE)->where('property_id', $propertyId)->where('return_period', $period)
            ->whereNull('reversed_at')->whereNull('applied_at')->exists();
        if ($unapplied) {
            return 'An approved override is not on this return yet. Regenerate the return to apply it, then forward or approve it.';
        }

        return null;
    }
}
