<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Explicit, repeatable setup for the business's return-review roles; never approves a return. */
class ConfigureReturnApprovalPolicy extends Command
{
    protected $signature = 'returns:configure-approval-policy {--apply : Apply the reviewed workflow configuration}';
    protected $description = 'Configure field officer, zone manager and final internal auditor review for client returns';

    public function handle(): int
    {
        if (app(\App\Services\ReturnApprovalSetupService::class)->available()) {
            $this->warn('Returns now use saved workflow versions. Manage and publish changes under Approval Control > Approval Setup.');
            return $this->option('apply') ? self::FAILURE : self::SUCCESS;
        }
        $this->table(['Level', 'Approver'], [[1, 'Assigned field officer (forwarding)'], [2, 'Property zone manager'], [3, 'Internal auditor (final)']]);
        $this->line('Directors and accountants retain separate direct approval access.');
        if (!$this->option('apply')) {
            $this->info('Preview only. Use --apply to update the returns_approval workflow.');
            return self::SUCCESS;
        }
        foreach ($this->applyPolicy() as $message) {
            $this->line($message);
        }
        $this->info('Return review policy applied to new and matching pending returns. Completed reviews were retained with an audited level translation. No return was approved or paid.');
        return self::SUCCESS;
    }

    /** Upgrade the legacy policy. Migrations may only auto-upgrade a recognised configuration. */
    public function applyPolicy(bool $knownLegacyOnly = false): array
    {
        return DB::transaction(function () use ($knownLegacyOnly) {
            $workflow = DB::table('approval_workflows')->where('workflow_name', 'returns_approval')->where('status', 1)->lockForUpdate()->first();
            if (!$workflow) throw new \RuntimeException('The active returns_approval workflow must exist before applying this policy.');
            $roles = DB::table('cb_roles')->whereIn('name', ['internal_auditor', 'directors', 'accountant'])->pluck('id', 'name');
            if ($roles->count() !== 3) throw new \RuntimeException('The internal_auditor, directors and accountant roles must exist.');
            $desired = [
                ['approval_level' => 1, 'position_type' => 'field_officer', 'role_id' => null, 'approver_id' => null, 'is_final' => 0],
                ['approval_level' => 2, 'position_type' => 'zone_manager', 'role_id' => null, 'approver_id' => null, 'is_final' => 0],
                ['approval_level' => 3, 'position_type' => 'role', 'role_id' => $roles['internal_auditor'], 'approver_id' => null, 'is_final' => 1],
            ];
            $before = DB::table('workflow_approvers')->where('workflow_id', $workflow->id)->where('is_active', 1)->get();
            $normalise = fn ($rows) => collect($rows)->map(fn ($row) => [
                (int) $row->approval_level, $row->position_type, $row->role_id ? (int) $row->role_id : null,
                $row->approver_id ? (int) $row->approver_id : null, (int) $row->is_final,
            ])->sort()->values()->all();
            if ($normalise($before) === $normalise(array_map(fn ($row) => (object) $row, $desired))) return [];
            $pending = DB::table('cb_approval_items as ai')
                ->join('cb_returns_summary as rs', 'rs.id', '=', 'ai.item_id')
                ->where('ai.item_type', 'return_summary')->whereColumn('ai.item_reference', 'rs.return_code')
                ->whereIn('ai.status', ['Pending', 'InProgress'])->whereIn('rs.approved_status', [0, 2])
                ->where('rs.paid_status', 0)->where('rs.return_type', '!=', 'MASTERRETURN')
                ->orderBy('ai.id')->lockForUpdate()->get(['ai.*']);
            // Only translate the previous known policy. Never guess what a legacy level meant.
            $oldLevels = \App\Services\ReturnApprovalWorkflowService::validateLevels($before->map(fn ($r) => [(int) $r->approval_level, (int) $r->approver_id, $r->position_type, (int) $r->role_id])->all());
            $knownLegacy = count($oldLevels) === 3
                && $oldLevels[1] === ['zone_manager']
                && $oldLevels[2] === ['role:' . $roles['internal_auditor']]
                && !array_diff($oldLevels[3], ['role:' . $roles['directors'], 'role:' . $roles['accountant']]);
            if ($knownLegacyOnly && !$knownLegacy) {
                throw new \RuntimeException('Cannot automatically upgrade this returns approval setup. Review the existing steps before changing them. Current steps: ' . json_encode($oldLevels));
            }
            if ($pending->isNotEmpty() && (!$knownLegacy || $pending->contains(fn ($item) => (int) $item->total_levels !== 3))) {
                throw new \RuntimeException('Pending returns use an unrecognised historical workflow. Review their recorded levels before translating them; no changes were applied.');
            }
            $messages = [];
            foreach ($pending as $item) {
                $level = $this->translatePending($workflow->id, $item);
                $messages[] = 'Updated pending return ' . $item->item_reference . ' to level ' . $level . ' of 3.';
            }
            DB::table('workflow_approvers')->where('workflow_id', $workflow->id)->where('is_active', 1)->update(['is_active' => 0]);
            foreach ($desired as $row) {
                DB::table('workflow_approvers')->updateOrInsert([
                    'workflow_id' => $workflow->id, 'approval_level' => $row['approval_level'],
                    'position_type' => $row['position_type'], 'role_id' => $row['role_id'], 'approver_id' => null,
                ], $row + ['is_active' => 1, 'added_on' => now()]);
            }
            DB::table('workflow_approvers_changes_log')->insert([
                'workflow_id' => $workflow->id, 'action' => 'Return policy configured', 'changed_on' => now(),
                'details' => json_encode(['previous_active_approvers' => $before, 'new_active_approvers' => $desired]),
            ]);
            return $messages;
        });
    }

    private function translatePending(int $workflowId, object $item): int
    {
        $actors = DB::table('cb_item_approvers')->where('approval_item_id', $item->id)->orderBy('id')->get();
        $actions = DB::table('cb_approval_actions')->where('approval_item_id', $item->id)->orderBy('sequence_number')->get();
        $forward = $actions->first(fn ($a) => in_array($a->action, ['Initiated', 'Forwarded'], true) &&
            str_contains(strtolower((string) $a->comments), 'forward') && app(\App\Services\ReturnAccessService::class)->canForward((int) $a->actor_id));
        $map = fn ($level) => $level === null ? null : ((int) $level > 0 ? min(3, (int) $level + 1) : (int) $level);
        foreach ($actors as $actor) {
            if ((int) $actor->approver_level > 0) DB::table('cb_item_approvers')->where('id', $actor->id)->update(['approver_level' => $map($actor->approver_level)]);
        }
        foreach ($actions as $action) {
            if ((int) $action->from_level < 1) continue; // Keep original initiation history intact.
            DB::table('cb_approval_actions')->where('id', $action->id)->update([
                'from_level' => $map($action->from_level), 'to_level' => $map($action->to_level),
                'returned_to_level' => $map($action->returned_to_level ?? null),
            ]);
        }
        if ($forward) {
            $actorId = DB::table('cb_item_approvers')->insertGetId([
                'approval_item_id' => $item->id, 'approver_id' => $forward->actor_id, 'approver_level' => 1,
                'is_optional' => 0, 'approval_status' => 'Approved', 'assigned_at' => $forward->action_timestamp,
                'actioned_at' => $forward->action_timestamp, 'created_at' => now(), 'updated_at' => now(),
            ]);
            // Preserve the event's person, timestamp and sequence; the audit below retains its original level labels.
            DB::table('cb_approval_actions')->where('id', $forward->id)->update([
                'item_approver_id' => $actorId,
                'from_level' => 1, 'to_level' => 2, 'action' => 'Forwarded',
            ]);
        }
        $hadReview = $actions->contains(fn ($a) => (int) $a->from_level >= 1 && in_array($a->action, ['Approved', 'Returned', 'Rejected'], true));
        $level = (int) $item->current_level === 1 ? ($forward || $hadReview ? 2 : 1) : $map($item->current_level);
        DB::table('cb_approval_items')->where('id', $item->id)->update(['current_level' => $level, 'total_levels' => 3, 'updated_at' => now()]);
        DB::table('workflow_approvers_changes_log')->insert([
            'workflow_id' => $workflowId, 'action' => 'Pending return levels translated', 'changed_on' => now(),
            'details' => json_encode(['previous_item' => $item, 'previous_actors' => $actors, 'previous_actions' => $actions,
                'current_level' => $level, 'total_levels' => 3, 'note' => 'Zone review moved 1 to 2; IA review moved 2 to 3. Existing IA verification does not automatically grant final approval.']),
        ]);
        return $level;
    }
}
