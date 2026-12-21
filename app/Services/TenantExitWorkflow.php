<?php

namespace App\Services;

use App\Models\TenantExitReview;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TenantExitWorkflow
{
    public const MAX_STEPS = 10;
    public const TABLE = 'tenant_exit_workflow_versions';

    public function installed(): bool
    {
        return Schema::hasTable(self::TABLE) && Schema::hasColumn('tenant_exit_reviews', 'workflow');
    }

    public function published(): ?array
    {
        $row = $this->installed() ? DB::table(self::TABLE)->orderByDesc('version')->first() : null;

        return $row ? ['version' => (int) $row->version, 'steps' => json_decode($row->steps, true, flags: JSON_THROW_ON_ERROR),
            'accountant_id' => $row->accountant_id] : null;
    }

    public function defaults(): array
    {
        $roles = app(UnitChangeWorkflow::class)->roles();
        $steps = [];
        foreach (['Zone Manager', 'Internal Auditor'] as $label) {
            $role = $roles->first(fn ($r) => app(UnitChangeWorkflow::class)->label($r) === $label);
            $steps[] = ['label' => $label, 'role_id' => $role?->id, 'user_id' => null];
        }

        return ['version' => 1, 'steps' => $steps, 'accountant_id' => null];
    }

    public function accounts()
    {
        $roles = TenantExitReviewService::ACCOUNTS_ROLES;

        return User::where('block', false)->whereIn('id', DB::table('cb_role_user as ru')
            ->join('cb_roles as r', 'r.id', '=', 'ru.role_id')
            ->where(fn ($q) => $q->whereIn('r.name', $roles)->orWhereIn('r.display_name', $roles))
            ->whereIn('r.id', $this->roleIds())->select('ru.user_id'))
            ->orderBy('name')->get(['id','name'])
            ->filter(fn ($user) => TenantReviewAccess::permissionGranted($user, TenantExitReview::ACCOUNTS_PERMISSION));
    }

    public function roleIds()
    {
        return DB::table('cb_sub_module_permissions as p')->join('cb_sub_modules as m','m.id','=','p.sub_module_id')
            ->where('m.sub_module_url', TenantExitReview::PAGE)->select('p.role_id');
    }

    public function publish(User $actor, array $data): int
    {
        abort_unless(app(TenantReviewWorkflowService::class)->canManage($actor), 403);
        abort_unless($this->installed(), 409, 'Install the Tenant Exit approval migration first.');

        return DB::transaction(function () use ($actor, $data) {
            DB::table('cb_roles')->orderBy('id')->lockForUpdate()->first();
            $version = $this->published()['version'] ?? 1;
            if ($version !== (int) $data['version']) {
                $this->invalid('Another manager published a new version. Refresh before editing.');
            }
            $roles = app(UnitChangeWorkflow::class)->roles();
            $steps = [];
            foreach ($data['steps'] as $item) {
                $role = $roles->get($item['role_id']);
                if (!$role || !TenantReviewAccess::roleHasPage($role->id, TenantExitReview::PAGE)) {
                    $this->invalid('Choose a role with Tenant Exit Approvals access.');
                }
                $label = app(UnitChangeWorkflow::class)->label($role);
                $person = (int) ($item['user_id'] ?? 0);
                $step = ['role_id' => $role->id, 'label' => $label, 'user_id' => $person ?: null];
                if ($label === 'Field Officer') {
                    $this->invalid('The assigned Field Officer submits the exit and cannot review their own submission.');
                }
                if ($label === 'Zone Manager' && $person) {
                    $this->invalid('Use the assigned Zone Manager for each property instead of a single named manager.');
                }
                if ($this->eligible($step)->isEmpty()) {
                    $this->invalid("Choose an active reviewer holding the $label role.");
                }
                $steps[] = $step;
            }
            $this->checkSequence($steps);
            $accountant = (int) ($data['accountant_id'] ?? 0);
            if ($accountant && !$this->accounts()->contains('id', $accountant)) {
                $this->invalid('Select an active Accounts reviewer with permission to reconcile tenant exit charges.');
            }
            DB::table(self::TABLE)->insert(['version' => ++$version, 'steps' => json_encode($steps, JSON_THROW_ON_ERROR),
                'accountant_id' => $accountant ?: null, 'author_id' => $actor->id, 'created_at' => now()]);

            return $version;
        });
    }

    public function eligible(array $step, ?int $property = null)
    {
        $q = DB::table('cb_role_user as r')->join('josya_users as u','u.id','=','r.user_id')
            ->where('r.role_id',$step['role_id'])->whereIn('r.role_id', $this->roleIds())->where('u.block',false)
            ->when($step['user_id'], fn ($q, $id) => $q->where('u.id',$id));
        if ($property && $step['label'] === 'Zone Manager') {
            $q->whereIn('u.id', DB::table('sys_pm_properties as p')->join('sys_set_zones as z','p.zone_id','=','z.id')
                ->join('sys_user_staff_links as s', 's.staff_id','=','z.zone_manager_id')->where('p.id',$property)->select('s.user_id'));
        }

        return $q->distinct()->pluck('u.id');
    }

    /** Ensure a distinct reviewer exists for every remaining step, including named staff. */
    public function checkSequence(array $steps, ?int $property = null, array $excluded = []): void
    {
        $choices = [];
        foreach ($steps as $step) {
            $ids = $this->eligible($step,$property)->diff($excluded)->all();
            if (!$ids) {
                $this->invalid('No eligible '.$step['label'].' remains. Check the property zone, staff access and earlier decisions.');
            }
            $choices[] = $ids;
        }
        $assigned = [];
        $match = function ($index, &$seen) use (&$match, &$assigned, $choices) {
            foreach ($choices[$index] as $id) {
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                if (!isset($assigned[$id]) || $match($assigned[$id], $seen)) {
                    $assigned[$id] = $index;
                    return true;
                }
            }
            return false;
        };
        foreach (array_keys($choices) as $index) {
            $seen = [];
            if (!$match($index, $seen)) {
                $this->invalid('Vacancy approvals require a different person at each step. Check the assigned reviewers.');
            }
        }
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['workflow' => $message]);
    }
}
