<?php

namespace App\Services\SalaryAdvances;

use App\Models\LeaveRequest;
use App\Models\Staff;
use App\Services\Leave\LeaveApprovalRouter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who decides a salary advance at the supervisor step. It follows leave: the supervisor is the holder of the position the staff
 * member's position reports to. When that supervisor is on approved leave, the relief colleague they named on that leave decides in
 * their place. A person whose request has no supervisor (a supervisor themselves, no position, nobody with a login) starts with HR.
 */
class AdvanceRouter
{
    public function __construct(private LeaveApprovalRouter $leave)
    {
    }

    /** Whether a request from this person starts with a supervisor (otherwise it starts with HR). */
    public function startsWithSupervisor(Staff $requester): bool
    {
        return $this->leave->routeFor($requester)['route'] === LeaveApprovalRouter::ROUTE_SUPERVISOR;
    }

    /**
     * The supervisors on approved leave on the given day, each with the relief colleague named on that leave.
     *
     * @return Collection<int, int|null> supervisor staff id => reliever staff id (null when none was named)
     */
    public function awaySupervisors(Staff $requester, ?CarbonInterface $on = null): Collection
    {
        $supervisors = $this->leave->supervisorStaffIds($requester);
        if ($supervisors->isEmpty()) {
            return collect();
        }
        $day = ($on ? CarbonImmutable::instance($on) : CarbonImmutable::now())->toDateString();

        return LeaveRequest::query()->whereIn('staff_id', $supervisors)->where('current_status_id', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '<=', $day)->whereDate('end_date', '>=', $day)->get(['staff_id', 'handover_staff_id'])
            ->groupBy('staff_id')->map(fn ($leaves) => $leaves->pluck('handover_staff_id')->filter()->first());
    }

    /**
     * The staff who can decide at the supervisor step: the supervisors who are in, and the relief colleague of each one who is away.
     * A relief colleague must still be current staff, and nobody can decide their own request.
     *
     * @return Collection<int, int>
     */
    public function supervisorStageIds(Staff $requester, ?CarbonInterface $on = null): Collection
    {
        $supervisors = $this->leave->supervisorStaffIds($requester);
        $away = $this->awaySupervisors($requester, $on);
        $relievers = Staff::query()->whereIn('id', $away->filter()->values())->where('current_status_id', 1)->pluck('id');

        return $supervisors->reject(fn ($id) => $away->has($id))->merge($relievers)
            ->reject(fn ($id) => (int) $id === (int) $requester->id)->unique()->values();
    }

    /** Whether this person is deciding as a reliever (their supervisor is on leave and named them) rather than as the supervisor. */
    public function isReliever(Staff $requester, int $actingStaffId, ?CarbonInterface $on = null): bool
    {
        return !$this->leave->supervisorStaffIds($requester)->contains($actingStaffId)
            && $this->supervisorStageIds($requester, $on)->contains($actingStaffId);
    }

    /** The supervisors' names for "waiting for ..." text (everyone who can decide right now). */
    public function waitingNames(Staff $requester): string
    {
        return Staff::whereIn('id', $this->supervisorStageIds($requester))->orderBy('full_names')->pluck('full_names')->implode(', ');
    }
}
