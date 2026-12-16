<?php

namespace App\Observers;

use App\Models\ApprovalRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class ApprovalInboxObserver implements ShouldHandleEventsAfterCommit
{
    public function saved(ApprovalRequest $request): void
    {
        $this->sync($request->getKey());
    }

    public function deleted(ApprovalRequest $request): void
    {
        $this->sync($request->getKey());
    }

    // Reload under lock so a delayed callback cannot reopen a previous step.
    public function sync(int $id): void
    {
        try {
            if (!Schema::hasColumn('notifications', 'assignment_key')) {
                return;
            }
            DB::transaction(function () use ($id) {
                $request = ApprovalRequest::lockForUpdate()->find($id);
                $subject = 'approval-request:'.$id;
                $open = Notification::where('action_subject', $subject)->whereNotNull('assignment_key')
                    ->whereNull('resolved_at');
                $status = $request?->status;
                $revision = $status === ApprovalRequest::STATUS_CHANGES_REQUESTED;
                $pending = in_array($status, [ApprovalRequest::STATUS_PENDING, ApprovalRequest::STATUS_IN_PROGRESS], true);
                $recipient = $revision ? $request->initiated_by : ($pending ? $request->current_approver_id : null);
                $step = $revision ? 'revision' : 'level-'.$request?->current_level;
                $active = (clone $open)->get();
                if ($recipient && $active->count() === 1 && (int) $active->first()->notifiable_id === $recipient
                    && ($active->first()->data['step'] ?? null) === $step) {
                    return;
                }
                $open->update(['resolved_at' => now(), 'read_at' => now()]);
                if (!$request) {
                    return;
                }
                $final = in_array($status, [ApprovalRequest::STATUS_APPROVED, ApprovalRequest::STATUS_REJECTED], true);
                $recipient = $final ? $request->initiated_by : $recipient;
                if (!$recipient || !User::whereKey($recipient)->where('block', false)->exists()) {
                    return;
                }
                $name = Str::headline($request->request_type).' #'.$request->request_id;
                $title = $final ? $name.' '.$status : $name.($revision ? ' needs changes' : ' needs approval');
                $actor = Schema::hasTable('approval_requests_logs')
                    ? $request->logs()->reorder('id', 'desc')->value('approver_id') : null;
                $names = User::whereIn('id', [$actor, $request->initiated_by])->pluck('name', 'id');
                $values = [
                    'type' => $final ? 'ApprovalOutcome' : 'ApprovalAssigned',
                    'notifiable_type' => User::class,
                    'notifiable_id' => $recipient,
                    'action_subject' => $subject,
                    'title' => $title,
                    'message' => $final ? 'The approval request was '.$status.'.'
                        : ($revision ? 'Review the requested changes and resubmit.' : 'Review the request at level '.$request->current_level.'.'),
                    'data' => ['step' => $step,
                        'forwarded_by' => $names[$actor] ?? null,
                        'initiated_by' => $names[$request->initiated_by] ?? null,
                        'stage' => $revision ? 'Changes requested' : 'Approval level '.$request->current_level, 'action_label' => $revision ? 'Review changes' : 'Review request'],
                    'action_url' => route('accounting.pending.approvals', ['review' => $id], false),
                ];
                if ($final) {
                    Notification::firstOrCreate(array_intersect_key($values, array_flip([
                        'action_subject', 'type', 'notifiable_id', 'title',
                    ])), $values);
                } else {
                    Notification::create($values + ['assignment_key' => $subject.':'.Str::uuid()]);
                }
            });
        } catch (Throwable $error) {
            // An inbox delivery failure must not cause a committed approval to be retried.
            report($error);
        }
    }
}
