<?php

namespace App\Services\Risk;

use App\Models\PerformanceCommitteeMember;
use App\Models\RiskCommitteeMember;
use App\Models\Staff;
use App\Models\User;
use App\Services\SalaryAdvances\AdvanceNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The Risk Committee: the people a Critical risk is escalated to. HR or the Directors choose the members; the list can be started from the
 * Performance Review committee with one click (a copy: the two lists stay separate afterwards). A member with no working login is shown as such,
 * because the bell cannot reach them. Members who are not HR or Directors are told what they need in the bell itself (the measure, the figure, the
 * red line and what to do), so they do not need access to the scorecard.
 *
 * One member is the committee secretary (the HR Manager by default). Only the secretary writes down the committee's decision, so there is one
 * conclusion. The secretary has to be reachable and able to open the Risk pages, otherwise nobody could record anything.
 */
class RiskCommittee
{
    public function tableExists(): bool
    {
        return Schema::hasTable('risk_committee_members');
    }

    /**
     * The members, with whether they can be reached.
     *
     * @return Collection<int, array{id: int, staff_id: int, name: string, number: ?string, position: ?string, reachable: bool, can_open: bool, secretary: bool}>
     */
    public function members(): Collection
    {
        if (!$this->tableExists()) {
            return collect();
        }
        $rows = RiskCommitteeMember::with('staff.position')->orderBy('id')->get()->filter(fn (RiskCommitteeMember $member) => $member->staff !== null);
        $users = app(AdvanceNotifications::class)->usersOfStaff($rows->pluck('staff_id'));
        $staffOfUser = $users->mapWithKeys(fn (User $user) => [(int) $user->id => (int) ($user->staff_id ?: $user->staffLink?->staff_id)]);
        $reachableStaff = $staffOfUser->filter()->unique()->flip();
        $openerIds = $this->usersWhoCanOpen($staffOfUser->keys()->all());
        $openStaff = $staffOfUser->filter(fn ($staffId, $userId) => $staffId > 0 && in_array((int) $userId, $openerIds, true))->unique()->flip();

        return $rows->map(fn (RiskCommitteeMember $member) => [
            'id' => (int) $member->id, 'staff_id' => (int) $member->staff_id, 'name' => (string) $member->staff->full_names, 'number' => $member->staff->staff_number,
            'position' => $member->staff->position?->position_name, 'reachable' => $reachableStaff->has((int) $member->staff_id),
            'can_open' => $openStaff->has((int) $member->staff_id), 'secretary' => (bool) $member->is_secretary,
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /** @return string[] the names, for the alert box */
    public function names(): array
    {
        return $this->members()->pluck('name')->all();
    }

    /** The logins that can be told: members with a working login. */
    public function users(): Collection
    {
        if (!$this->tableExists()) {
            return collect();
        }

        return app(AdvanceNotifications::class)->usersOfStaff(RiskCommitteeMember::pluck('staff_id'));
    }

    /** Staff who can be added: employed, and not on the committee already. */
    public function candidates(): Collection
    {
        $on = $this->tableExists() ? RiskCommitteeMember::pluck('staff_id')->all() : [];

        return Staff::whereIn('current_status_id', (array) config('risk.employed_statuses', [1, 2, 4]))->whereNotIn('id', $on)->orderBy('full_names')->get(['id', 'full_names', 'staff_number']);
    }

    public function add(int $staffId, ?int $userId): RiskCommitteeMember
    {
        $staff = Staff::whereIn('current_status_id', (array) config('risk.employed_statuses', [1, 2, 4]))->find($staffId);
        if (!$staff) {
            throw ValidationException::withMessages(['staff_id' => ['Choose a staff member who is still employed.']]);
        }
        if (RiskCommitteeMember::where('staff_id', $staffId)->exists()) {
            throw ValidationException::withMessages(['staff_id' => [$staff->full_names . ' is already on the Risk Committee.']]);
        }

        $member = RiskCommitteeMember::create(['staff_id' => $staffId, 'added_by' => $userId]);
        $this->chooseDefaultSecretary();

        return $member;
    }

    public function remove(int $memberId): ?string
    {
        $member = RiskCommitteeMember::with('staff')->find($memberId);
        if (!$member) {
            return null;
        }
        $name = $member->staff?->full_names;
        $member->delete();

        return $name;
    }

    /**
     * Start the list from the Performance Review committee: everyone on it who is still employed and not already here is added. It is a copy, so
     * the two lists stay separate afterwards. Returns how many were added.
     */
    public function copyFromPerformanceReview(?int $userId): int
    {
        if (!Schema::hasTable('performance_committee_members')) {
            return 0;
        }
        $have = RiskCommitteeMember::pluck('staff_id')->all();
        $staffIds = PerformanceCommitteeMember::pluck('staff_id')->unique()->diff($have);
        $employed = Staff::whereIn('id', $staffIds)->whereIn('current_status_id', (array) config('risk.employed_statuses', [1, 2, 4]))->pluck('id');

        return DB::transaction(function () use ($employed, $userId) {
            foreach ($employed as $staffId) {
                RiskCommitteeMember::create(['staff_id' => $staffId, 'added_by' => $userId]);
            }
            $this->chooseDefaultSecretary();

            return $employed->count();
        });
    }

    // ── the secretary ───────────────────────────────────────────────────

    /** The member who writes down decisions, or null when none has been chosen. */
    public function secretary(): ?RiskCommitteeMember
    {
        if (!$this->tableExists() || !Schema::hasColumn('risk_committee_members', 'is_secretary')) {
            return null;
        }

        return RiskCommitteeMember::with('staff')->where('is_secretary', true)->first();
    }

    /** Whether this login is the committee secretary. */
    public function isSecretary(?User $user): bool
    {
        if (!$user || !$this->tableExists() || !Schema::hasColumn('risk_committee_members', 'is_secretary')) {
            return false;
        }
        $staffId = (int) ($user->staff_id ?: $user->staffLink?->staff_id);

        return $staffId > 0 && RiskCommitteeMember::where('staff_id', $staffId)->where('is_secretary', true)->exists();
    }

    /** Make one member the secretary; the others stop being it. The member needs a working login and access to the Risk pages. */
    public function setSecretary(int $memberId): RiskCommitteeMember
    {
        $member = RiskCommitteeMember::with('staff')->find($memberId);
        if (!$member) {
            throw ValidationException::withMessages(['member' => ['That member is not on the Risk Committee any more.']]);
        }
        $row = $this->members()->firstWhere('id', $member->id);
        if (!$row || !$row['reachable']) {
            throw ValidationException::withMessages(['member' => [$member->staff?->full_names . ' has no working login, so cannot write down decisions.']]);
        }
        if (!$row['can_open']) {
            throw ValidationException::withMessages(['member' => [$member->staff?->full_names . ' cannot open the Risk and Compliance pages, so cannot write down decisions.']]);
        }
        DB::transaction(function () use ($member) {
            RiskCommitteeMember::where('is_secretary', true)->update(['is_secretary' => false]);
            $member->update(['is_secretary' => true]);
        });

        return $member->refresh();
    }

    /** When there is no secretary yet, the first member who is the HR Manager becomes it. */
    private function chooseDefaultSecretary(): void
    {
        if (!Schema::hasColumn('risk_committee_members', 'is_secretary') || RiskCommitteeMember::where('is_secretary', true)->exists()) {
            return;
        }
        foreach (RiskCommitteeMember::orderBy('id')->get() as $member) {
            $users = app(AdvanceNotifications::class)->usersOfStaff([$member->staff_id]);
            if ($users->isNotEmpty() && User::whereKey($users->pluck('id'))->whereHas('roles', fn ($query) => $query->where('name', 'hr_manager'))->exists()) {
                $member->update(['is_secretary' => true]);

                return;
            }
        }
    }

    /** Of these logins, the ones whose role grants the Risk and Compliance read permission. @return int[] */
    private function usersWhoCanOpen(array $userIds): array
    {
        if ($userIds === [] || !Schema::hasTable('cb_permissions') || !Schema::hasTable('cb_permission_role') || !Schema::hasTable('cb_role_user')) {
            return [];
        }

        return DB::table('cb_role_user')
            ->join('cb_permission_role', 'cb_permission_role.role_id', '=', 'cb_role_user.role_id')
            ->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
            ->whereIn('cb_role_user.user_id', $userIds)->where('cb_permissions.name', 'read_risk_compliance')
            ->pluck('cb_role_user.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** How many people the Performance Review committee has, for the copy button. */
    public function performanceReviewCount(): int
    {
        return Schema::hasTable('performance_committee_members') ? (int) PerformanceCommitteeMember::distinct('staff_id')->count('staff_id') : 0;
    }
}
