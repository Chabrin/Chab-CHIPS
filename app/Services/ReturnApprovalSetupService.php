<?php

namespace App\Services;

use App\Exceptions\ReturnApprovalException;
use App\Models\ReturnApprovalWorkflowVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Published routes are immutable; each individual return keeps the version it started with. */
class ReturnApprovalSetupService
{
    public const REVIEW_PERMISSION = 'review_client_returns';
    public const REVIEW_PAGE = '/returns/list';

    public function available(): bool
    {
        return Schema::hasTable('return_approval_workflows');
    }

    public function current(): ReturnApprovalWorkflowVersion
    {
        if (!$this->available()) throw new ReturnApprovalException('Apply the flexible returns approval migration first.');
        $id = DB::table('return_approval_workflows')->where('id', 1)->value('published_version_id');
        $version = ReturnApprovalWorkflowVersion::find($id);
        if (!$version) throw new ReturnApprovalException('The published returns approval version is missing.');
        return $version;
    }

    public function forReturn(object $return): ReturnApprovalWorkflowVersion
    {
        if (!empty($return->return_workflow_version_id)) {
            $version = ReturnApprovalWorkflowVersion::find($return->return_workflow_version_id);
            if (!$version) throw new ReturnApprovalException('The saved returns approval version is missing.');
            return $version;
        }
        return $this->current();
    }

    public function canManage(User $user): bool
    {
        return app(TenantReviewWorkflowService::class)->canManage($user);
    }

    public function roleCanReview(int $roleId): bool
    {
        return TenantReviewAccess::roleHasPage($roleId, self::REVIEW_PAGE) && DB::table('cb_permission_role as grant')
            ->join('cb_permissions as p', 'p.id', '=', 'grant.permission_id')
            ->where('grant.role_id', $roleId)->where('p.name', self::REVIEW_PERMISSION)->exists();
    }

    public function userCanReview(int $userId): bool
    {
        if (!DB::table('josya_users')->where('id', $userId)->where(fn ($q) => $q->where('block', 0)->orWhereNull('block'))->exists()) return false;
        return DB::table('cb_role_user')->where('user_id', $userId)->pluck('role_id')->contains(fn ($role) => $this->roleCanReview((int) $role));
    }

    public function publish(array $roleIds, int $expectedVersion, User $user): ReturnApprovalWorkflowVersion
    {
        abort_unless($this->canManage($user), 403);
        if (!$roleIds || count($roleIds) > 11) throw ValidationException::withMessages(['steps' => 'Choose between one and eleven approval steps after the Field Officer.']);
        $steps = [$this->current()->steps[0]];
        foreach ($roleIds as $roleId) {
            $role = DB::table('cb_roles')->find($roleId);
            if (!$role) throw ValidationException::withMessages(['steps' => 'Choose an existing approver role for every step.']);
            if (!$this->roleCanReview((int) $role->id)) throw ValidationException::withMessages(['steps' => 'Give ' . ($role->display_name ?: $role->name) . ' the Returns List module and review_client_returns permission in Roles before selecting it.']);
            $zone = strtolower(str_replace(' ', '_', trim($role->name))) === 'zone_manager';
            $steps[] = ['role_id' => (int) $role->id, 'label' => $role->display_name ?: $role->name,
                'scope' => $zone ? 'zone_manager' : 'role', 'seats' => [$zone ? 'zone_manager' : 'role:' . $role->id]];
        }
        return DB::transaction(function () use ($steps, $expectedVersion, $user) {
            $head = DB::table('return_approval_workflows')->where('id', 1)->lockForUpdate()->first();
            if (!$head || (int) $head->published_version_id !== $expectedVersion) throw ValidationException::withMessages(['version' => 'The returns setup changed. Refresh before publishing.']);
            $version = ReturnApprovalWorkflowVersion::create(['number' => (int) ReturnApprovalWorkflowVersion::max('number') + 1,
                'steps' => $steps, 'published_by' => $user->id, 'created_at' => now()]);
            DB::table('return_approval_workflows')->where('id', 1)->update(['published_version_id' => $version->id]);
            return $version;
        });
    }

    /** Scoped role reviewers can see the returns assigned to their saved route, without gaining generation access. */
    public function reviewReturnIds(int $userId, int $year, int $month): array
    {
        if (!$this->available() || !$this->userCanReview($userId)) return [];
        $roles = DB::table('cb_role_user')->where('user_id', $userId)->pluck('role_id')->map(fn ($id) => (int) $id)->all();
        $versions = ReturnApprovalWorkflowVersion::get()->filter(fn ($v) => collect(array_slice($v->steps, 1))->contains(fn ($s) =>
            $s['scope'] === 'role' && in_array((int) ($s['role_id'] ?? 0), $roles, true)))->pluck('id');
        return DB::table('cb_returns_summary')->where('year', $year)->where('month', $month)
            ->whereIn('return_workflow_version_id', $versions)->where('return_type', '!=', 'MASTERRETURN')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
