<?php

namespace App\Services;

use App\Exceptions\ReturnApprovalException;
use Illuminate\Support\Facades\DB;

/**
 * Who approves a client return: the levels of the 'returns_approval' workflow (Accounting > Approvals). The last level is
 * the final approval.
 *
 * A level is made of seats. A seat is a named user (their id), the manager of the return's zone ('zone_manager') or
 * everybody holding a role ('role:ID'). Each return keeps its published route; users holding those saved seats are
 * resolved when it is opened or acted on, so staff changes do not require rewriting approval history.
 *
 * A return waiting for approval has one row in cb_approval_items. cb_item_approvers records the field officer who
 * forwarded at level 1 and each user who reviewed it. Older histories also retain the original level 0 initiator.
 * In the normal review path, the forwarding user cannot approve the return or act again at a higher level.
 * Directors and the Chief Accountant use the separate, explicitly audited direct-final-approval path.
 */
class ReturnApprovalWorkflowService
{
    const WORKFLOW_NAME = 'returns_approval';
    const ITEM_TYPE = 'return_summary';
    const SEAT_FIELD_OFFICER = 'field_officer';
    const SEAT_ZONE_MANAGER = 'zone_manager';
    const SEAT_ROLE_PREFIX = 'role:';

    /**
     * Read the workflow's levels from the database.
     *
     * @return array level number => list of seats (user id, 'zone_manager' or 'role:ID')
     */
    public function levels(?object $approvalItem = null): array {
        $setup = app(ReturnApprovalSetupService::class);
        if ($setup->available()) {
            if ($approvalItem) {
                $return = DB::table('cb_returns_summary')->where('id', $approvalItem->item_id)->first();
                if (!$return || (string) $return->return_code !== (string) $approvalItem->item_reference) throw new ReturnApprovalException('Approval records do not match this return.');
                return $setup->forReturn($return)->levels();
            }
            return $setup->current()->levels();
        }
        return $this->legacyLevels();
    }

    public function legacyLevels(): array {
        $workflow = $this->workflow();

        $rows = DB::table('workflow_approvers')
            ->where('workflow_id', $workflow->id)
            ->where('is_active', 1)
            ->orderBy('approval_level')
            ->orderBy('id')
            ->get(['approval_level', 'approver_id', 'position_type', 'role_id'])
            ->map(fn ($row) => [(int) $row->approval_level, (int) $row->approver_id, $row->position_type, (int) $row->role_id])
            ->all();

        return self::validateLevels($rows);
    }

    /**
     * Turn the workflow's approver rows into levels, and refuse a workflow that cannot run: no approvers, or levels
     * that skip a number (a return would stop at the gap with nobody to approve it).
     *
     * @param array $rows list of [level, approver user id, position type or null, role id]
     * @return array level number => list of seats, in level order
     */
    public static function validateLevels(array $rows): array {
        $levels = [];
        foreach ($rows as $row) {
            $level = (int) ($row[0] ?? 0);
            $seat = self::seatOf((int) ($row[1] ?? 0), $row[2] ?? null, (int) ($row[3] ?? 0));

            if ($level < 1 || $seat === null) {
                continue;
            }
            if (!in_array($seat, $levels[$level] ?? [], true)) {
                $levels[$level][] = $seat;
            }
        }

        if (empty($levels)) {
            throw new ReturnApprovalException("The '" . self::WORKFLOW_NAME . "' approval workflow has no active approvers. Add them under Accounting > Approvals, then generate the returns again.");
        }

        ksort($levels);
        $expected = 1;
        foreach (array_keys($levels) as $level) {
            if ($level !== $expected) {
                throw new ReturnApprovalException("Level {$expected} of the '" . self::WORKFLOW_NAME . "' approval workflow has no approver. Add one under Accounting > Approvals, then generate the returns again.");
            }
            $expected++;
        }

        return $levels;
    }

    /**
     * The seat a workflow approver row stands for: the user, the zone manager or a role. Null when the row has none.
     *
     * @param int $approverId the user of the row, 0 when it is a position
     * @param string|null $positionType 'zone_manager', 'role' or null for a named user
     * @param int $roleId the role of a 'role' position
     * @return int|string|null
     */
    public static function seatOf(int $approverId, ?string $positionType, int $roleId) {
        if (in_array($positionType, [self::SEAT_ZONE_MANAGER, self::SEAT_FIELD_OFFICER], true)) {
            return $positionType;
        }
        if ($positionType === 'role') {
            return $roleId > 0 ? self::SEAT_ROLE_PREFIX . $roleId : null;
        }

        return $approverId > 0 ? $approverId : null;
    }

    /**
     * Why a user may not act on a return at a level, or null when they may. Whoever generated the return cannot check or
     * approve it, and whoever acted at a lower level cannot act at a higher one.
     *
     * @param int $userId the user who wants to act
     * @param int $initiatedBy the user who generated the return
     * @param array $earlierActorIds users who already acted at a lower level of this return
     * @param bool $isEligible whether the user holds a seat of the level
     * @return string|null
     */
    public static function refusal(int $userId, int $initiatedBy, array $earlierActorIds, bool $isEligible): ?string {
        if (!$isEligible) {
            return 'You are not authorized to act on this return at this level';
        }
        if ($userId === $initiatedBy) {
            return 'You generated this return, so someone else has to check and approve it';
        }
        if (in_array($userId, array_map('intval', $earlierActorIds), true)) {
            return 'You already checked this return at a lower level, so someone else has to approve it';
        }

        return null;
    }

    /**
     * Refuse to go on when the returns approval workflow is missing, inactive or incomplete.
     */
    public function assertConfigured(): void {
        $this->levels();
    }

    /**
     * The number of levels a return goes through, as the workflow is now.
     */
    public function totalLevels(?object $approvalItem = null): int {
        return count($this->levels($approvalItem));
    }

    /**
     * The current level, bounded by the route saved on this return. Older records without version storage use the legacy route.
     *
     * @param object $approvalItem the cb_approval_items row
     */
    public function effectiveLevel(object $approvalItem): int {
        $levels = $this->levels($approvalItem);
        $level = (int) $approvalItem->current_level;
        $total = count($levels);
        if (in_array($approvalItem->status, ['Pending', 'InProgress'], true)
            && app(ReturnApprovalSetupService::class)->available()
            && ((int) $approvalItem->total_levels !== $total || !isset($levels[$level]))) {
            throw new ReturnApprovalException('This return’s recorded levels do not match its saved workflow. Review its approval history before continuing.');
        }
        return max(1, min($level, $total));
    }

    /**
     * Whether a level is the last one, which gives the final approval.
     *
     * @param int $level
     */
    public function isFinalLevel(int $level, ?object $approvalItem = null): bool {
        return $level >= $this->totalLevels($approvalItem);
    }

    /**
     * The users who may act on a return at a level right now.
     *
     * @param object $approvalItem the cb_approval_items row
     * @param int $level
     * @return array user ids
     */
    public function eligibleUserIds(object $approvalItem, int $level): array {
        $ids = [];
        foreach ($this->levels($approvalItem)[$level] ?? [] as $seat) {
            if (is_int($seat)) {
                $ids[] = $seat;
            } elseif ($seat === self::SEAT_FIELD_OFFICER) {
                $ids = array_merge($ids, $this->fieldOfficerUserIds((string) $approvalItem->item_reference));
            } elseif ($seat === self::SEAT_ZONE_MANAGER) {
                $ids = array_merge($ids, $this->zoneManagerUserIds((string) $approvalItem->item_reference));
            } elseif (str_starts_with($seat, self::SEAT_ROLE_PREFIX)) {
                $ids = array_merge($ids, DB::table('cb_role_user')->where('role_id', (int) substr($seat, strlen(self::SEAT_ROLE_PREFIX)))->pluck('user_id')->map(fn ($id) => (int) $id)->all());
            }
        }
        $setup = app(ReturnApprovalSetupService::class);
        if ($setup->available() && in_array(self::SEAT_ZONE_MANAGER, $this->levels($approvalItem)[$level] ?? [], true)) {
            $return = DB::table('cb_returns_summary')->where('id', $approvalItem->item_id)->first();
            $role = $setup->forReturn($return)->steps[$level - 1]['role_id'] ?? null;
            if ($role) $ids = DB::table('cb_role_user')->where('role_id', $role)->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        }
        return array_values(array_unique($ids));
    }

    /**
     * A readable name for who holds a level of a return: the named users, the manager of the return's zone, or the role.
     *
     * @param object $approvalItem the cb_approval_items row
     * @param int $level
     * @return string
     */
    public function levelLabel(object $approvalItem, int $level): string {
        $labels = [];
        foreach ($this->levels($approvalItem)[$level] ?? [] as $seat) {
            if (is_int($seat)) {
                $labels[] = (string) (DB::table('josya_users')->where('id', $seat)->value('name') ?? ('User ' . $seat));
            } elseif ($seat === self::SEAT_FIELD_OFFICER) {
                $names = DB::table('josya_users')->whereIn('id', $this->fieldOfficerUserIds((string) $approvalItem->item_reference))->pluck('name')->all();
                $labels[] = 'Field Officer' . (empty($names) ? ' (none set)' : ' - ' . implode(', ', $names));
            } elseif ($seat === self::SEAT_ZONE_MANAGER) {
                $names = DB::table('josya_users')->whereIn('id', $this->zoneManagerUserIds((string) $approvalItem->item_reference))->pluck('name')->all();
                $labels[] = 'Zone Manager' . (empty($names) ? ' (none set)' : ' - ' . implode(', ', $names));
            } elseif (str_starts_with($seat, self::SEAT_ROLE_PREFIX)) {
                $labels[] = (string) (DB::table('cb_roles')->where('id', (int) substr($seat, strlen(self::SEAT_ROLE_PREFIX)))->value('name') ?? 'Role') . ' (role)';
            }
        }

        return implode(' / ', $labels);
    }

    /**
     * The logins of the managers of the zones a return belongs to: the zone of each of its lines, or of its property
     * when it has none. A master return belongs to the zones of every property it covers.
     *
     * @param string $returnCode
     * @return array user ids
     */
    public function zoneManagerUserIds(string $returnCode): array {
        $staffIds = DB::table('sys_set_zones')
            ->whereIn('id', $this->zoneIdsOfReturn($returnCode))
            ->whereNotNull('zone_manager_id')
            ->pluck('zone_manager_id')
            ->all();

        if (empty($staffIds)) {
            return [];
        }

        return DB::table('sys_user_staff_links')->whereIn('staff_id', $staffIds)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public function fieldOfficerUserIds(string $returnCode): array {
        return DB::table('cb_returns_summary as rs')
            ->join('sys_pm_properties as p', 'p.reference_number', '=', 'rs.property_code')
            ->join('sys_user_staff_links as l', 'l.staff_id', '=', 'p.field_officer_id')
            ->where('rs.return_code', $returnCode)->pluck('l.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * The zones a return belongs to.
     *
     * @param string $returnCode
     * @return array zone ids
     */
    protected function zoneIdsOfReturn(string $returnCode): array {
        $fromLines = DB::table('cb_returns_clients')->where('return_code', $returnCode)->whereNotNull('zone_id')->distinct()->pluck('zone_id')->all();
        $fromProperty = DB::table('cb_returns_summary as rs')
            ->join('sys_pm_properties as p', 'p.reference_number', '=', 'rs.property_code')
            ->where('rs.return_code', $returnCode)
            ->whereNotNull('p.zone_id')
            ->pluck('p.zone_id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($fromLines, $fromProperty))));
    }

    /**
     * Why a return cannot move because nobody holds the seat of its zone: the zones with no manager, or whose manager has
     * no login. Null when the level has someone who can act.
     *
     * @param object $approvalItem the cb_approval_items row
     * @param int $level
     * @return string|null
     */
    public function blockedReason(object $approvalItem, int $level): ?string {
        if (!in_array(self::SEAT_ZONE_MANAGER, $this->levels($approvalItem)[$level] ?? [], true)) {
            return null;
        }

        $zones = $this->zonesWithoutManagerLogin($this->zoneIdsOfReturn((string) $approvalItem->item_reference));

        return empty($zones) ? null : $this->noManagerMessage($zones);
    }

    /**
     * The zones, among the given ones, that have no manager or whose manager has no login.
     *
     * @param array $zoneIds
     * @return array zone names
     */
    public function zonesWithoutManagerLogin(array $zoneIds): array {
        if (empty($zoneIds)) {
            return [];
        }

        return DB::table('sys_set_zones as z')
            ->whereIn('z.id', $zoneIds)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))->from('sys_user_staff_links as l')->whereColumn('l.staff_id', 'z.zone_manager_id');
            })
            ->orderBy('z.zone_name')
            ->pluck('z.zone_name')
            ->all();
    }

    /**
     * The message that says which zones need a manager.
     *
     * @param array $zoneNames
     */
    protected function noManagerMessage(array $zoneNames): string {
        return 'Zone ' . implode(', ', $zoneNames) . ' has no zone manager with a login, so its returns cannot be checked. Set the zone manager under Zones (the person needs a login), then try again.';
    }

    /**
     * Why a user may not act on a return at a level, or null when they may.
     *
     * @param object $approvalItem the cb_approval_items row
     * @param int $level
     * @param int $userId
     * @return string|null
     */
    public function actorRefusal(object $approvalItem, int $level, int $userId): ?string {
        $return = DB::table('cb_returns_summary')->where('id', $approvalItem->item_id)->first();
        if (!$return || (string) $return->return_code !== (string) $approvalItem->item_reference) {
            return 'Approval records do not match this return. Review the records before approving.';
        }
        $access = app(ReturnAccessService::class);
        $setup = app(ReturnApprovalSetupService::class);
        $versioned = $setup->available();
        if ($level === 1 && (!$versioned || ($setup->forReturn($return)->levels()[1] ?? []) === [self::SEAT_FIELD_OFFICER]
            || $this->legacyCorrectionNeedsForwarding($return, $approvalItem))) {
            return 'The assigned field officer must forward this return for approval.';
        }
        if ($versioned) {
            if (!$setup->userCanReview($userId)) return 'You need the Returns List module and review_client_returns permission to review returns.';
        } elseif (!$access->canApproveDirectly($userId)) {
            $roles = $access->roles($userId);
            if ($level === 2 && (!in_array('zone_manager', $roles, true) || !in_array($userId, $this->zoneManagerUserIds((string) $approvalItem->item_reference), true))) {
                return 'Only the property\'s zone manager can verify the return at level 2.';
            }
            if ($level === 3 && !in_array('internal_auditor', $roles, true)) return 'Only an internal auditor can give final approval at level 3.';
        }
        $isEligible = in_array($userId, $this->eligibleUserIds($approvalItem, $level), true);

        return self::refusal($userId, (int) $approvalItem->initiated_by, $this->earlierActorIds((int) $approvalItem->id, $level), $isEligible);
    }

    /**
     * Refuse to move a return to a level at which nobody could act: nobody holds the seat (a zone with no manager login,
     * an empty role), or the only holders are the person who generated the return or who already acted below.
     *
     * @param object $approvalItem the cb_approval_items row
     * @param int $level the level the return would move to
     */
    public function assertSomeoneCanAct(object $approvalItem, int $level): void {
        $excluded = array_merge([(int) $approvalItem->initiated_by], $this->earlierActorIds((int) $approvalItem->id, $level));
        $candidates = array_diff($this->eligibleUserIds($approvalItem, $level), $excluded);
        if (app(ReturnApprovalSetupService::class)->available()) $candidates = array_filter($candidates, fn ($id) => app(ReturnApprovalSetupService::class)->userCanReview((int) $id));

        if (empty($candidates)) {
            throw new ReturnApprovalException($this->blockedReason($approvalItem, $level) ?? "Nobody can act on this return at level {$level}: the people who hold it are the one who generated the return or who already checked it. Add another person or position for level {$level} under Accounting > Approvals.");
        }
    }

    /**
     * The users who acted on a return at a level below the given one.
     *
     * @param int $approvalItemId
     * @param int $level
     * @return array user ids
     */
    public function earlierActorIds(int $approvalItemId, int $level): array {
        return DB::table('cb_item_approvers')
            ->where('approval_item_id', $approvalItemId)
            ->where('approver_level', '>=', 1)
            ->where('approver_level', '<', $level)
            ->where('approval_status', 'Approved')
            ->pluck('approver_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Save that a user acted on a return at a level, and return the row the action log points to. Acting again at the
     * same level (after the return was sent back to it) updates the same row.
     *
     * @param int $approvalItemId
     * @param int $level
     * @param int $userId
     * @param string $status Approved, Rejected or Pending (a comment only)
     * @return int the cb_item_approvers id
     */
    public function recordActor(int $approvalItemId, int $level, int $userId, string $status): int {
        $row = DB::table('cb_item_approvers')
            ->where('approval_item_id', $approvalItemId)
            ->where('approver_level', $level)
            ->where('approver_id', $userId)
            ->first();

        $actioned = $status === 'Pending' ? null : now();

        if ($row) {
            if ($status !== 'Pending') {
                DB::table('cb_item_approvers')->where('id', $row->id)->update(['approval_status' => $status, 'actioned_at' => $actioned, 'updated_at' => now()]);
            }

            return (int) $row->id;
        }

        return (int) DB::table('cb_item_approvers')->insertGetId([
            'approval_item_id' => $approvalItemId,
            'approver_id' => $userId,
            'approver_level' => $level,
            'is_optional' => 0,
            'approval_status' => $status,
            'assigned_at' => now(),
            'actioned_at' => $actioned,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Put the levels from the given one upwards back to waiting, after the return was sent back to that level.
     *
     * @param int $approvalItemId
     * @param int $level
     */
    public function reopenFrom(int $approvalItemId, int $level): void {
        DB::table('cb_item_approvers')
            ->where('approval_item_id', $approvalItemId)
            ->where('approver_level', '>=', $level)
            ->where('approver_level', '>=', 1)
            ->update(['approval_status' => 'Pending', 'actioned_at' => null, 'updated_at' => now()]);
    }

    /**
     * Refuse to generate returns for a zone that has no manager with a login, since nobody could check them.
     *
     * @param string $returnPeriod YYYYMM
     * @param int|null $propertyId only this property, or every unapproved return of the period when null
     */
    public function assertZoneManagers(string $returnPeriod, ?int $propertyId = null): void {
        $needed = false;
        foreach ($this->levels() as $seats) {
            $needed = $needed || in_array(self::SEAT_ZONE_MANAGER, $seats, true);
        }
        if (!$needed) {
            return;
        }

        $zoneIds = DB::table('cb_returns_summary as rs')
            ->join('sys_pm_properties as p', 'p.reference_number', '=', 'rs.property_code')
            ->where('rs.return_period', $returnPeriod)
            ->where('rs.approved_status', 0)
            ->whereNotNull('p.zone_id')
            ->when($propertyId, fn ($query) => $query->where('p.id', $propertyId))
            ->distinct()
            ->pluck('p.zone_id')
            ->all();

        $zones = $this->zonesWithoutManagerLogin($zoneIds);
        if (!empty($zones)) {
            throw new ReturnApprovalException($this->noManagerMessage($zones));
        }
    }

    /**
     * Why a return cannot be forwarded to the manager, or null when it can: it must be a property return that is not
     * approved or paid, and either a draft or waiting at field officer level 1. The menu is checked by the caller.
     *
     * @param object $return a cb_returns_summary row
     * @return string|null
     */
    public function forwardRefusal(object $return): ?string {
        if (($return->return_type ?? null) === 'MASTERRETURN' || empty($return->property_code)) {
            return 'A merged return is not forwarded: it is approved when every property return in it is approved.';
        }
        if ((int) $return->approved_status === 1 || (int) $return->paid_status === 1) {
            return 'This return is already approved.';
        }
        $item = DB::table('cb_approval_items')->where('item_type', self::ITEM_TYPE)->where('item_id', $return->id)->first();
        if ($item && (string) ($item->item_reference ?? '') !== (string) $return->return_code) {
            return 'Approval records do not match this return. Review the return before forwarding.';
        }
        if ($item && (!in_array($item->status, ['Pending', 'InProgress'], true) || (int) $item->current_level !== 1)) {
            return 'This return has already been forwarded.';
        }
        if ($item && app(ReturnApprovalSetupService::class)->available()
            && ($this->levels($item)[1] ?? []) !== [self::SEAT_FIELD_OFFICER]
            && !$this->legacyCorrectionNeedsForwarding($return, $item)) {
            return 'This return has already been forwarded.';
        }

        return null;
    }

    private function legacyCorrectionNeedsForwarding(object $return, object $item): bool {
        return !empty($return->paid_owner_correction_pending) && (int) $item->current_level === 1
            && DB::table('cb_approval_actions')->where('approval_item_id', $item->id)
                ->whereIn('action', ['Returned', 'Forwarded', 'Approved', 'Initiated'])
                ->orderByDesc('sequence_number')->value('action') === 'Returned';
    }

    /**
     * Why the signed-in user may not forward a property's return, or null when they may: a user limited to a zone can
     * forward only the returns of properties in their own zone (the same limit as generating).
     *
     * @param int $propertyId
     * @return string|null
     */
    public function zoneRefusal(int $propertyId): ?string {
        $access = app(ReturnAccessService::class);
        $userId = (int) auth()->id();
        if (!$access->canForward($userId)) return 'Only field officers can forward returns for approval.';
        return $access->fieldOfficerOwnsProperty($userId, $propertyId) ? null : 'Only the assigned field officer can forward this property\'s returns.';
    }

    /**
     * Whether a return has been forwarded, that is whether it has an approval item.
     *
     * @param int $returnId
     */
    public function isForwarded(int $returnId): bool {
        return DB::table('cb_approval_items')->where('item_type', self::ITEM_TYPE)->where('item_id', $returnId)->exists();
    }

    /**
     * Forward one return to the first reviewer on its saved route.
     *
     * @param object $return a cb_returns_summary row
     * @param int $userId the user who forwards it
     * @param string|null $ipAddress
     * @throws ReturnApprovalException when it cannot be forwarded
     */
    public function forward(object $return, int $userId, ?string $ipAddress): void {
        if ($message = $this->forwardRefusal($return)) {
            throw new ReturnApprovalException($message);
        }
        // An override request still waiting for approval, or an approved one the draft does not carry yet, holds the return back.
        if ($message = ReturnThresholdOverrideService::forwardBlock($return)) {
            throw new ReturnApprovalException($message);
        }

        $propertyId = (int) DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('id');
        if (!$propertyId) {
            throw new ReturnApprovalException('The property of this return was not found.');
        }

        $access = app(ReturnAccessService::class);
        if (!$access->canForward($userId) || !$access->fieldOfficerOwnsProperty($userId, $propertyId)) {
            throw new ReturnApprovalException('Only the assigned field officer can forward this property\'s returns.');
        }

        DB::transaction(function () use ($return, $userId, $ipAddress, $propertyId) {
            $locked = DB::table('cb_returns_summary')->where('id', $return->id)->lockForUpdate()->first();
            if (!$locked || ($message = $this->forwardRefusal($locked))) throw new ReturnApprovalException($message ?? 'Return not found.');
            if ($message = ReturnThresholdOverrideService::forwardBlock($locked)) throw new ReturnApprovalException($message);
            $access = app(ReturnAccessService::class);
            if (!$access->canForward($userId) || !$access->fieldOfficerOwnsProperty($userId, $propertyId)) throw new ReturnApprovalException('Only the assigned field officer can forward this property\'s returns.');
            if (app(ReturnApprovalSetupService::class)->available() && empty($locked->return_workflow_version_id)) {
                DB::table('cb_returns_summary')->where('id', $locked->id)->update(['return_workflow_version_id' => app(ReturnApprovalSetupService::class)->current()->id]);
            }
            $routeItem = (object) ['item_id' => $locked->id, 'item_reference' => $locked->return_code];
            $levels = $this->levels($routeItem);
            $total = count($levels);
            $forwardLevel = ($levels[1] ?? []) === [self::SEAT_FIELD_OFFICER] ? 1 : 0;
            $reviewLevel = $forwardLevel + 1;
            if ($total < $reviewLevel || (!$forwardLevel && !app(ReturnApprovalSetupService::class)->available())) {
                throw new ReturnApprovalException('Configure field officer forwarding followed by at least one approval step.');
            }
            $item = DB::table('cb_approval_items')->where('item_type', self::ITEM_TYPE)->where('item_id', $locked->id)->lockForUpdate()->first();
            if ($item) $this->effectiveLevel($item);
            if (!$item) {
                $id = DB::table('cb_approval_items')->insertGetId([
                    'item_type' => self::ITEM_TYPE, 'item_id' => $locked->id, 'item_reference' => $locked->return_code,
                    'status' => 'Pending', 'current_level' => 1, 'total_levels' => $total, 'initiated_by' => $userId,
                    'initiated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $item = DB::table('cb_approval_items')->where('id', $id)->first();
            }
            $actor = $this->recordActor((int) $item->id, $forwardLevel, $userId, 'Approved');
            $this->assertSomeoneCanAct($item, $reviewLevel);
            $actionId = DB::table('cb_approval_actions')->insertGetId([
                'approval_item_id' => $item->id, 'item_approver_id' => $actor, 'actor_id' => $userId,
                'from_level' => $forwardLevel, 'to_level' => $reviewLevel, 'action' => 'Forwarded',
                'comments' => 'Field officer forwarded for approval to ' . $this->levelLabel($item, $reviewLevel) . '.',
                'action_timestamp' => now(), 'ip_address' => $ipAddress,
                'sequence_number' => (int) DB::table('cb_approval_actions')->where('approval_item_id', $item->id)->max('sequence_number') + 1,
                'is_current' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('cb_approval_items')->where('id', $item->id)->update(['current_level' => $reviewLevel, 'total_levels' => $total, 'status' => 'InProgress', 'updated_at' => now()]);
            app(ReturnApprovalInbox::class)->transition($item, $actionId, $reviewLevel, $userId);
        });
    }

    /**
     * What the button of a level says: the levels before the last one verify, the last one approves.
     *
     * @param int $level
     * @return string Verify or Approve
     */
    public function actionLabel(int $level, ?object $approvalItem = null): string {
        $levels = $this->levels($approvalItem);
        if ($level === 1 && ($levels[1] ?? []) === [self::SEAT_FIELD_OFFICER]) {
            return $this->forwardLabelFor($levels[2] ?? []);
        }
        return self::labelFor($level, count($levels));
    }

    public function forwardLabel(?object $approvalItem = null): string {
        $levels = $this->levels($approvalItem);
        $reviewLevel = ($levels[1] ?? []) === [self::SEAT_FIELD_OFFICER] ? 2 : 1;
        return $this->forwardLabelFor($levels[$reviewLevel] ?? []);
    }

    private function forwardLabelFor(array $reviewSeats): string {
        return in_array(self::SEAT_ZONE_MANAGER, $reviewSeats, true) ? 'Forward to zone manager' : 'Forward for approval';
    }

    /**
     * The button word for a level of a workflow with this many levels: Verify before the last level, Approve at it.
     *
     * @param int $level
     * @param int $totalLevels
     * @return string
     */
    public static function labelFor(int $level, int $totalLevels): string {
        return $level < $totalLevels ? 'Verify' : 'Approve';
    }

    /**
     * The active returns approval workflow, or an error that says how to set it up.
     */
    protected function workflow(): object {
        $workflow = DB::table('approval_workflows')
            ->where('workflow_name', self::WORKFLOW_NAME)
            ->where('status', 1)
            ->first();

        if (!$workflow) {
            throw new ReturnApprovalException("The '" . self::WORKFLOW_NAME . "' approval workflow is missing or inactive. Set it up under Accounting > Approvals, then generate the returns again.");
        }

        return $workflow;
    }
}
