<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReturnApprovalInbox
{
    public function __construct(private ReturnApprovalWorkflowService $workflow, private ReturnAccessService $access) {}

    /**
     * Called inside the workflow transaction, with the return and its approval item locked.
     */
    public function transition(object $item, int $actionId, ?int $nextLevel, int $actorId, bool $returned = false, ?string $refreshReason = null): void
    {
        if (!Schema::hasColumn('notifications', 'assignment_key')) {
            return;
        }

        $subject = 'return-approval:'.$item->id;
        $key = 'return-approval:'.$actionId;
        Notification::where('action_subject', $subject)->whereNotNull('assignment_key')
            ->where('assignment_key', '!=', $key)->whereNull('resolved_at')->update(['resolved_at' => now()]);

        $description = 'Landlord return '.$item->item_reference;
        $url = route('returns.details', ['id' => encrypt((int) $item->item_id)], false).'#approvals';
        $submitter = (int) $item->initiated_by;
        if ($nextLevel === null) {
            if ($submitter !== $actorId) {
                $this->sendOutcome($submitter, $actionId, $url, 'Landlord return approved', $description.' received final approval.');
            }

            return;
        }

        $return = $nextLevel === 1 ? DB::table('cb_returns_summary')->where('id', $item->item_id)->first() : null;
        $isForwarding = $return && $this->workflow->forwardRefusal($return) === null;
        $candidates = $isForwarding
            ? $this->workflow->fieldOfficerUserIds($item->item_reference)
            : $this->workflow->eligibleUserIds($item, $nextLevel);
        $users = User::whereIn('id', $candidates)->where('block', false)->pluck('id');
        $propertyId = $isForwarding
            ? (int) DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('id')
            : null;

        $names = User::whereIn('id', [$actorId, $submitter])->pluck('name', 'id');
        $assigned = [];
        foreach ($users as $userId) {
            $eligible = $isForwarding
                ? $propertyId && $this->access->canForward($userId) && $this->access->fieldOfficerOwnsProperty($userId, $propertyId)
                : $this->workflow->actorRefusal($item, $nextLevel, $userId) === null;
            if (!$eligible) {
                continue;
            }

            $assigned[] = (int) $userId;
            Notification::firstOrCreate([
                'assignment_key' => $key,
                'notifiable_type' => User::class,
                'notifiable_id' => $userId,
            ], [
                'action_subject' => $subject,
                'type' => 'ReturnApprovalAssigned',
                'data' => [
                    'forwarded_by' => $names[$actorId] ?? null,
                    'initiated_by' => $names[$submitter] ?? null,
                    'stage' => $isForwarding ? 'Field Officer forwarding' : 'Approval level '.$nextLevel,
                    'action_label' => $isForwarding ? 'Review and forward' : 'Review return'],
                'title' => $refreshReason !== null ? 'Landlord return automatically refreshed' : ($returned ? 'Landlord return sent back' : 'Landlord return ready for review'),
                'message' => $refreshReason !== null ? $description.' was refreshed: '.$refreshReason.'. Please verify the revised figures.' : $description.($returned ? ' was sent back to your step for revision.' : ' is waiting for your review.'),
                'action_url' => $url,
            ]);
        }

        if ($returned && $refreshReason === null && $submitter !== $actorId && !in_array($submitter, $assigned, true)) {
            $this->sendOutcome($submitter, $actionId, $url, 'Landlord return sent back', $description.' was returned for revision.');
        }
    }

    private function sendOutcome(int $userId, int $actionId, string $url, string $title, string $message): void
    {
        if (!User::whereKey($userId)->where('block', false)->exists()) {
            return;
        }

        Notification::firstOrCreate([
            'notifiable_type' => User::class,
            'notifiable_id' => $userId,
            'type' => 'ReturnApprovalUpdated',
            'action_subject' => 'return-approval-update:'.$actionId,
        ], [
            'data' => [],
            'title' => $title,
            'message' => $message,
            'action_url' => $url,
        ]);
    }
}
