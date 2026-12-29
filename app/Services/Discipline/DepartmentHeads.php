<?php

namespace App\Services\Discipline;

use App\Models\Department;
use App\Models\Position;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may be the head of a department, and who is it now. A head or alternate has to be staff of that department who is still employed
 * (not Inactive or Terminated, the same two statuses the approval pages refuse). A selection that no longer holds, because the person left or
 * moved, counts as no head at all, so a disciplinary case never goes to someone who cannot act on it: it goes to HR instead.
 */
class DepartmentHeads
{
    /** Staff statuses that cannot hold the role: 2 Inactive, 3 Terminated. */
    private const OUT = [2, 3];

    /** Staff of the department who can be chosen. */
    public function eligible(int $departmentId): Builder
    {
        return $this->employed()->where('department_id', $departmentId);
    }

    public function isEligible(int $departmentId, int $staffId): bool
    {
        return $this->eligible($departmentId)->whereKey($staffId)->exists();
    }

    /** The head, or null when none is selected or the selection no longer holds. */
    public function headOf(Department $department): ?Staff
    {
        return $this->pick($department, $department->head_staff_id);
    }

    public function alternateOf(Department $department): ?Staff
    {
        return $this->pick($department, $department->alternate_staff_id);
    }

    /** Why this department has no usable head, in words for HR, or null when it has one. Pass the head if it was already looked up. */
    public function problem(Department $department, ?Staff $head = null): ?string
    {
        if ($head ?? $this->headOf($department)) {
            return null;
        }

        return $department->head_staff_id ? 'The head is no longer an active member of this department' : 'No head selected';
    }

    /**
     * The people HR can choose from, for every department at once: department id => [id, name, position].
     *
     * @return Collection<int, Collection<int, array{id: int, name: string, position: ?string}>>
     */
    public function options(): Collection
    {
        $staff = $this->employed()->whereNotNull('department_id')->orderBy('full_names')->get(['id', 'full_names', 'department_id', 'position_id']);
        $positions = Position::whereIn('id', $staff->pluck('position_id')->filter()->unique())->pluck('position_name', 'id');

        return $staff->groupBy('department_id')->map(fn (Collection $group) => $group->map(fn (Staff $person) => [
            'id' => (int) $person->id,
            'name' => (string) $person->full_names,
            'position' => $positions[$person->position_id] ?? null,
        ])->values());
    }

    private function employed(): Builder
    {
        return Staff::query()->where(fn (Builder $query) => $query->whereNotIn('current_status_id', self::OUT)->orWhereNull('current_status_id'));
    }

    private function pick(Department $department, int|string|null $staffId): ?Staff
    {
        return $staffId ? $this->eligible((int) $department->id)->whereKey((int) $staffId)->first() : null;
    }
}
