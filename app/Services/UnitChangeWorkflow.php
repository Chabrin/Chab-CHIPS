<?php

namespace App\Services;

use App\Models\UnitChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitChangeWorkflow
{
    public const DEFAULTS = [
        'movement' => ['Zone Manager', 'Internal Auditor', 'Assistant Auditor'],
        'rent' => ['Zone Manager', 'Property Manager', 'Internal Auditor', 'Assistant Auditor'],
        'status' => ['Zone Manager', 'Property Manager', 'Internal Auditor', 'Assistant Auditor'],
        'claim' => ['Assistant Auditor', 'Internal Auditor', 'Assistant Auditor'],
        // A threshold override starts with the field officer, then follows the same route as a rent review.
        'override' => ['Zone Manager', 'Property Manager', 'Internal Auditor', 'Assistant Auditor'],
    ];

    public function label(object $role): string
    {
        foreach ([$role->name, $role->display_name] as $name) {
            $label = match (strtolower(preg_replace('/[^a-z0-9]/i', '', $name ?? ''))) {
                'fieldofficer' => 'Field Officer',
                'zonemanager' => 'Zone Manager',
                'propertymanager' => 'Property Manager',
                'internalauditor' => 'Internal Auditor',
                'assistantauditor', 'assistantinternalauditor' => 'Assistant Auditor',
                'directors', 'director' => 'Director',
                default => null,
            };
            if ($label) {
                return $label;
            }
        }

        return $role->display_name ?: $role->name;
    }

    public function roles()
    {
        return DB::table('cb_roles')->orderBy('id')->get(['id', 'name', 'display_name'])->keyBy('id');
    }

    public function current(string $kind): array
    {
        abort_unless(isset(self::DEFAULTS[$kind]), 404);
        $row = DB::table('unit_change_versions')->where('kind', $kind)->latest('version')->first();
        if ($row) {
            return ['version' => $row->version, 'steps' => json_decode($row->steps, true), 'direct' => (bool) $row->direct];
        }
        $roles = $this->roles();
        $steps = [];
        foreach (self::DEFAULTS[$kind] as $label) {
            $role = $roles->first(fn ($r) => $this->label($r) === $label);
            $steps[] = ['role_id' => $role?->id, 'label' => $label, 'user_id' => null];
        }

        return ['version' => 1, 'steps' => $steps, 'direct' => true];
    }

    public function publish(string $kind, array $data, User $actor): void
    {
        abort_unless(app(TenantReviewWorkflowService::class)->canManage($actor), 403);
        DB::transaction(function () use ($kind, $data, $actor) {
            DB::table('cb_roles')->orderBy('id')->lockForUpdate()->first();
            $current = $this->current($kind);
            if ($current['version'] != $data['version']) {
                self::fail('Approval Setup changed. Refresh before publishing.');
            }
            $roles = $this->roles();
            $steps = [];
            foreach ($data['steps'] as $item) {
                $role = $roles->get($item['role_id']);
                if (! $role || ! TenantReviewAccess::roleHasPage($role->id, UnitChange::PAGE)) {
                    self::fail('Grant each selected role Unit Change Approvals in Roles before publishing.');
                }
                $user = (int) ($item['user_id'] ?? 0);
                if ($user && ! DB::table('cb_role_user as r')->join('josya_users as u', 'u.id', '=', 'r.user_id')
                    ->where('u.block', false)->where('r.role_id', $role->id)->where('u.id', $user)->exists()) {
                    self::fail('Choose an active staff member who holds the selected role.');
                }
                $steps[] = ['role_id' => $role->id, 'label' => $this->label($role), 'user_id' => $user ?: null];
            }
            $save = function ($version, $steps, $direct, $author) use ($kind) {
                DB::table('unit_change_versions')->insert(compact('kind', 'version', 'direct') + [
                    'steps' => json_encode($steps), 'author_id' => $author, 'created_at' => now()]);
            };
            if ($current['version'] == 1) {
                $save(1, $current['steps'], true, null);
            }
            $save($current['version'] + 1, $steps, (bool) ($data['direct'] ?? false), $actor->id);
        });
    }

    public static function fail(string $message): never
    {
        throw ValidationException::withMessages(['request' => $message]);
    }

    public function hasPage(User $actor, string $page = UnitChange::PAGE): bool
    {
        return ! $actor->block && DB::table('cb_role_user')->where('user_id', $actor->id)->pluck('role_id')
            ->contains(fn ($id) => TenantReviewAccess::roleHasPage($id, $page));
    }

    public function holds(User $actor, string $label): bool
    {
        return ! $actor->block && DB::table('cb_roles as r')->join('cb_role_user as ru', 'ru.role_id', '=', 'r.id')
            ->where('ru.user_id', $actor->id)->get(['r.name', 'r.display_name'])->contains(fn ($r) => $this->label($r) === $label);
    }

    /**
     * Whether the actor may use Director direct approval. It is a testing aid on local, testing and staging; a threshold
     * override is the exception: a Director can confirm it in every environment while the properties have no field officer.
     * The "direct approval" switch of the flow in Approval Setup still turns it off.
     *
     * @param User $actor
     * @param bool $enabled the direct approval switch of the flow version
     * @param string|null $kind the kind of request, when known
     */
    public function direct(User $actor, bool $enabled = true, ?string $kind = null): bool
    {
        $allowedHere = $kind === ReturnThresholdOverrideService::KIND || app()->environment(['local', 'testing', 'staging']);

        return $enabled && $allowedHere && $this->holds($actor, 'Director') && $this->hasPage($actor);
    }

    public function properties(User $actor)
    {
        $q = DB::table('sys_pm_properties');
        if ($this->holds($actor, 'Director')) {
            return $q;
        }
        abort_unless($this->holds($actor, 'Field Officer'), 403);

        return $q->whereIn('field_officer_id', DB::table('sys_user_staff_links')->where('user_id', $actor->id)->select('staff_id'));
    }

    public function eligible(UnitChange $change, int $index)
    {
        $step = $change->steps[$index];
        if (! $step['role_id'] || ! TenantReviewAccess::roleHasPage($step['role_id'], UnitChange::PAGE)) {
            return collect();
        }
        $users = DB::table('josya_users as u')->join('cb_role_user as r', 'u.id', '=', 'r.user_id')
            ->where('r.role_id', $step['role_id'])->where('u.block', false)->where('u.id', '!=', $change->creator_id);
        if ($step['user_id']) {
            $users->where('u.id', $step['user_id']);
        }
        if (in_array($step['label'], ['Zone Manager', 'Field Officer'])) {
            $p = DB::table('sys_pm_properties')->find($change->property_id);
            $staff = $step['label'] === 'Field Officer' ? $p->field_officer_id :
                (DB::table('sys_set_zones')->where('id', $p->zone_id)->value('zone_manager_id') ?: ($p->zone_manager_id ?? null));
            if (! $staff) {
                return collect();
            }
            $users->whereIn('u.id', DB::table('sys_user_staff_links')->where('staff_id', $staff)->select('user_id'));
        }
        // An Assistant Auditor can verify and later effect the same claim, never perform its independent audit.
        $prior = DB::table('unit_change_events')->where('change_id', $change->id)->where('revision', $change->revision)
            ->where('action', 'approved')->get(['step', 'actor_id']);
        foreach ($prior as $event) {
            if ($change->kind === 'claim' && $step['label'] === 'Assistant Auditor'
                && $change->steps[$event->step]['label'] === 'Assistant Auditor' && $index === count($change->steps) - 1) {
                continue;
            }
            $users->where('u.id', '!=', $event->actor_id);
        }

        return $users->distinct()->pluck('u.id');
    }
}
