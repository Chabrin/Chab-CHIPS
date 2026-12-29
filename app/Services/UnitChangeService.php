<?php

namespace App\Services;

use App\Models\LeaseEscalation;
use App\Models\LeaseEscalationNotificationSetting;
use App\Models\Notification;
use App\Models\UnitChange;
use App\Models\User;
use App\Services\UnitChangeWorkflow as Check;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class UnitChangeService
{
    public function __construct(public Check $workflow, private UnitChangeEffects $effects) {}

    public function visible(User $user, ?int $id = null)
    {
        abort_unless($this->workflow->hasPage($user), 403);
        $q = UnitChange::query()->when($id, fn ($q) => $q->whereKey($id));
        if ($this->workflow->holds($user, 'Director')) {
            return $q;
        }
        $roles = DB::table('cb_role_user')->where('user_id', $user->id)->pluck('role_id');
        $ids = DB::table('unit_change_events')->where('actor_id', $user->id)->select('change_id');

        return $q->where(function ($query) use ($user, $roles, $ids, $id) {
            $query->where('creator_id', $user->id)->orWhereIn('id', $ids);
            if ($this->rentRole($user, 'cancel_roles') || $this->rentRole($user, 'notify_roles')) {
                $query->orWhere(fn ($q) => $q->where('kind', 'rent')->where('state', 'scheduled'));
            }
            // Scope visibility to the current assignment, including named staff and property zones.
            $pending = UnitChange::where('state', 'pending')->when($id, fn ($q) => $q->whereKey($id))
                ->when(DB::getDriverName() === 'pgsql', fn ($q) => $q->whereIn(DB::raw("CAST(steps -> CAST(step AS integer) ->> 'role_id' AS bigint)"), $roles))
                ->get(['id', 'steps', 'step', 'revision', 'property_id', 'creator_id', 'kind']);
            $query->orWhereIn('id', $pending->filter(fn ($c) => $roles->contains($c->steps[$c->step]['role_id'])
                && $this->workflow->eligible($c, $c->step)->contains($user->id))->pluck('id'));
        });
    }

    public function submit(User $actor, string $kind, array $data, ?string $file = null): array
    {
        abort_unless($this->workflow->hasPage($actor), 403);

        return DB::transaction(function () use ($actor, $kind, $data, $file) {
            $changes = [];
            $version = $this->workflow->current($kind);
            $ids = $data['units'];
            sort($ids);
            foreach ($ids as $id) {
                $c = new UnitChange($version + ['creator_id' => $actor->id, 'kind' => $kind, 'revision' => 1]);
                if (! empty($data['resubmit'])) {
                    $c = UnitChange::where('kind', $kind)->where('creator_id', $actor->id)->lockForUpdate()->findOrFail($data['resubmit']);
                    abort_unless($c->state === 'returned' && count($ids) === 1, 409);
                    $c->revision++;
                }
                $unit = UnitChangeEffects::unit($id);
                abort_unless($unit && $this->workflow->properties($actor)->where('id', $unit->property_id)->exists(), 403);
                $details = $this->effects->inspect($kind, ['unit_id' => $id] + $data, $data['effective_on'], $c->id);
                $c->fill(['state' => 'pending', 'step' => 0, 'property_id' => $unit->property_id, 'unit_id' => $id,
                    'effective_on' => $data['effective_on'], 'evidence' => $file ?: $c->evidence, 'details' => $details,
                    'payment_id' => $details['payment_id'] ?? null, 'destination_id' => $details['destination_id'] ?? null])->save();
                $this->record($c, $actor->id, 'submitted', $details['reason'], ['details' => $details, 'evidence' => $c->evidence]);
                if ($data['action'] === 'direct') {
                    $this->finish($c, $actor, true, $data['notes'] ?? '');
                } else {
                    $this->notify($c, $actor->id);
                }
                $changes[] = $c;
            }

            return $changes;
        }, 3);
    }

    /**
     * Open an approval request that a feature has already checked, with no unit inspection and no unit lock.
     * It starts at the first approver of the published flow; the last approval takes effect on the effective date.
     *
     * @param User $actor the field officer asking
     * @param string $kind the flow, for example override
     * @param array $details what the approvers see; needs property_id, unit_id, property, unit, tenant and reason
     * @param string $date effective date, Y-m-d
     */
    public function submitPrepared(User $actor, string $kind, array $details, string $date): UnitChange
    {
        abort_unless($this->workflow->hasPage($actor), 403);

        return DB::transaction(function () use ($actor, $kind, $details, $date) {
            $c = new UnitChange($this->workflow->current($kind) + ['creator_id' => $actor->id, 'kind' => $kind, 'revision' => 1]);
            $c->fill(['state' => 'pending', 'step' => 0, 'property_id' => $details['property_id'], 'unit_id' => $details['unit_id'],
                'effective_on' => $date, 'details' => $details])->save();
            $this->record($c, $actor->id, 'submitted', $details['reason'], ['details' => $details]);
            // A Director can confirm the request directly, so a first approver that nobody holds yet must not stop it being asked for
            $this->notify($c, $actor->id, $this->workflow->direct($actor, (bool) $c->direct, $kind));

            return $c;
        }, 3);
    }

    private function rentRole(User $user, string $setting): bool
    {
        $roles = LeaseEscalationNotificationSetting::first()?->$setting ?? [];

        return $roles && DB::table('cb_role_user as ru')->join('cb_roles as r', 'ru.role_id', '=', 'r.id')
            ->where('ru.user_id', $user->id)->whereIn('r.name', $roles)->exists();
    }

    public function canCancel(User $user, UnitChange $change): bool
    {
        if (! in_array($change->state, ['pending', 'returned', 'blocked', 'scheduled'])) {
            return false;
        }
        if ($this->workflow->direct($user, $change->direct, $change->kind)) {
            return true;
        }
        if ($change->kind === 'rent' && $change->state === 'scheduled' &&
            (LeaseEscalationNotificationSetting::first()?->cancel_roles ?? [])) {
            return $this->rentRole($user, 'cancel_roles');
        }

        return $change->creator_id == $user->id;
    }

    public function decide(User $user, int $id, array $data): UnitChange
    {
        return DB::transaction(function () use ($user, $id, $data) {
            $c = UnitChange::lockForUpdate()->findOrFail($id);
            abort_unless($this->workflow->hasPage($user), 403);
            if ($c->step != $data['step'] || $c->revision != $data['revision'] || $c->state !== $data['state']) {
                Check::fail('This request changed. Refresh to see the current stage.');
            }
            $action = $data['action'];
            $notes = trim($data['notes'] ?? '');
            $direct = $this->workflow->direct($user, $c->direct, $c->kind);
            if ($action === 'cancel') {
                abort_unless($this->canCancel($user, $c), 403);
                $c->state = 'cancelled';
                $c->payment_id = null;
                $this->record($c, $user->id, 'cancelled', $notes);
            } elseif ($c->state === 'blocked') {
                abort_unless($action === 'return' && ($direct || $c->creator_id == $user->id), 403);
                $c->state = 'returned';
                $c->error = null;
                $this->record($c, $user->id, 'returned', $notes);
            } else {
                abort_unless($c->state === 'pending', 409);
                $assigned = $this->workflow->eligible($c, $c->step)->contains($user->id);
                abort_unless($action === 'direct' ? $direct : ($assigned || ($direct && in_array($action, ['return', 'reject']))), 403);
                if (in_array($action, ['return', 'reject'])) {
                    $c->state = $action === 'return' ? 'returned' : 'rejected';
                    if ($action === 'reject') {
                        $c->payment_id = null;
                    }
                    $this->record($c, $user->id, $c->state, $notes);
                } elseif ($action === 'direct' || $c->step === count($c->steps) - 1) {
                    $this->finish($c, $user, $action === 'direct', $notes);

                    return $c;
                } else {
                    if ($c->kind === 'claim' && $c->step === 0 && $notes === '') {
                        Check::fail('Record who you contacted and how the correct unit was verified.');
                    }
                    $this->record($c, $user->id, 'approved', $notes);
                    $c->step++;
                }
            }
            $c->save();
            $this->notify($c, $user->id);

            return $c;
        }, 3);
    }

    private function finish(UnitChange $c, User $user, bool $direct, string $notes): void
    {
        if ($direct) {
            abort_unless($this->workflow->direct($user, $c->direct, $c->kind), 403);
            if (trim($notes) === '') {
                Check::fail('Give a reason for Director direct approval.');
            }
        }
        $this->record($c, $user->id, $direct ? 'direct_approved' : 'approved', $notes,
            $direct ? ['skipped' => array_slice($c->steps, $c->step)] : null);
        $c->state = 'scheduled';
        if ($c->effective_on->toDateString() <= UnitChangeEffects::today()) {
            $this->complete($c, $user->id);
        } else {
            $c->save();
            $this->notify($c, $user->id);
        }
    }

    private function complete(UnitChange $c, int $actor): void
    {
        $c->result = $this->effects->apply($c, $actor);
        $c->state = 'completed';
        $c->save();
        $this->record($c, $actor, 'completed');
        $this->notify($c, $actor);
    }

    /** Use the existing escalation lead times and recipients without scheduling a second rent update. */
    public function remindRentReviewers(): void
    {
        $roles = LeaseEscalationNotificationSetting::first()?->notify_roles ?? [];
        if (! $roles || ! Schema::hasColumn('notifications', 'action_subject')) {
            return;
        }
        $recipients = DB::table('cb_role_user as ru')->join('cb_roles as r', 'ru.role_id', '=', 'r.id')
            ->join('josya_users as u', 'ru.user_id', '=', 'u.id')->join('cb_sub_module_permissions as a', 'a.role_id', '=', 'r.id')
            ->join('cb_sub_modules as m', 'm.id', '=', 'a.sub_module_id')
            ->where('m.sub_module_url', UnitChange::PAGE)->where('u.block', false)->whereIn('r.name', $roles)->distinct()->pluck('u.id');
        if ($recipients->isEmpty()) {
            return;
        }
        $today = now('Africa/Nairobi')->startOfDay();
        UnitChange::where('kind', 'rent')->where('state', 'scheduled')
            ->where('effective_on', '>', $today->toDateString())->where('effective_on', '<=', $today->copy()->addDays(30)->toDateString())
            ->whereNotExists(fn ($q) => $q->from('unit_change_events as e')->selectRaw('1')
                ->whereColumn('e.change_id', 'unit_changes.id')->whereColumn('e.revision', 'unit_changes.revision')->where('action', 'reminded'))
            ->chunkById(100, function ($changes) use ($today, $recipients) {
                foreach ($changes as $change) {
                    $review = new LeaseEscalation(['date_time' => $change->created_at, 'effective_date' => $change->effective_on]);
                    if ($today->copy()->addDays($review->notificationLeadDays())->toDateString() < $change->effective_on->toDateString()) {
                        continue;
                    }
                    DB::transaction(function () use ($change, $recipients) {
                        $c = UnitChange::lockForUpdate()->findOrFail($change->id);
                        if ($c->state !== 'scheduled' || $c->revision !== $change->revision ||
                            DB::table('unit_change_events')->where('change_id', $c->id)->where('revision', $c->revision)->where('action', 'reminded')->exists()) {
                            return;
                        }
                        foreach ($recipients as $id) {
                            Notification::create(['type' => 'RentReviewReminder', 'notifiable_type' => User::class, 'notifiable_id' => $id,
                                'action_subject' => 'unit-change:'.$c->id, 'title' => 'Upcoming rent review '.$c->reference(),
                                'message' => $c->details['property'].' / '.$c->details['unit'].' effective '.$c->effective_on->format('d M Y'),
                                'action_url' => route('unit-changes.register', 'rent', false), 'data' => ['action_label' => 'Open Rent Review']]);
                        }
                        $this->record($c, null, 'reminded', 'Scheduled rent review reminder');
                    });
                }
            });
    }

    public function runDue(): void
    {
        UnitChange::where('state', 'scheduled')->whereDate('effective_on', '<=', UnitChangeEffects::today())->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row) {
                    $c = UnitChange::lockForUpdate()->findOrFail($row->id);
                    if ($c->state !== 'scheduled') {
                        return;
                    }
                    $actor = DB::table('unit_change_events')->where('change_id', $c->id)->whereIn('action', ['approved', 'direct_approved'])->latest('id')->value('actor_id');
                    try {
                        DB::transaction(fn () => $this->complete($c, $actor));
                    } catch (ValidationException $e) {
                        $c->refresh();
                        $c->update(['state' => 'blocked', 'error' => $e->getMessage()]);
                        $this->record($c, null, 'blocked', $c->error);
                        $this->notify($c, $actor);
                    }
                }, 3);
            }
        });
    }

    private function record(UnitChange $c, ?int $actor, string $action, ?string $notes = null, ?array $snapshot = null): void
    {
        DB::table('unit_change_events')->insert(['change_id' => $c->id, 'revision' => $c->revision, 'step' => $c->step,
            'actor_id' => $actor, 'action' => $action, 'notes' => $notes, 'created_at' => now(), 'snapshot' => $snapshot ? json_encode($snapshot) : null]);
    }

    /**
     * Tell the people who now have to act on the request: the eligible approvers of the current step, or the creator
     * once it is no longer waiting for approval.
     *
     * @param UnitChange $c
     * @param int $actor the user who caused the change
     * @param bool $directorStandsIn when true, a pending request whose step has no eligible approver is left without a notification instead of being refused
     */
    private function notify(UnitChange $c, int $actor, bool $directorStandsIn = false): void
    {
        $pending = $c->state === 'pending';
        $users = $pending ? $this->workflow->eligible($c, $c->step) : collect([$c->creator_id]);
        if ($users->isEmpty() && $pending && $directorStandsIn) {
            return;
        }
        if ($users->isEmpty()) {
            Check::fail('No eligible '.$c->steps[$c->step]['label'].' is assigned. Check the zone, role, access and Approval Setup.');
        }
        if (! Schema::hasColumn('notifications', 'assignment_key')) {
            return;
        }
        $subject = 'unit-change:'.$c->id;
        Notification::where('action_subject', $subject)->whereNotNull('assignment_key')->whereNull('resolved_at')->update(['resolved_at' => now()]);
        $action = $pending || in_array($c->state, ['returned', 'blocked']);
        $names = DB::table('josya_users')->whereIn('id', [$actor, $c->creator_id])->pluck('name', 'id');
        foreach ($users as $id) {
            Notification::create(['type' => 'UnitChangeUpdated', 'notifiable_type' => User::class, 'notifiable_id' => $id,
                'action_subject' => $subject, 'assignment_key' => $action ? "$subject:$c->revision:$c->step:$c->state" : null,
                'title' => UnitChange::LABELS[$c->kind].' '.$c->reference(), 'message' => $c->details['property'].' / '.$c->details['unit'].' · '.$c->stage(),
                'action_url' => route('unit-changes.show', $c->id, false),
                'data' => ['stage' => $c->stage(), 'forwarded_by' => $names[$actor] ?? null, 'initiated_by' => $names[$c->creator_id] ?? null, 'action_label' => 'Open request']]);
        }
    }
}
