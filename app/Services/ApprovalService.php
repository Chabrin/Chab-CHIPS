<?php

namespace App\Services;

use App\Exceptions\ClientAccountException;
use App\Jobs\SendReturnJob;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\ApprovalRequestLog;
use App\Models\ApprovalWorkflow;
use App\Models\ClientAdvance;
use App\Models\WorkflowApprover;
use App\Models\PaymentVoucherHeader;
use App\Models\ReturnSummary;
use App\Models\LandlordAccount;
use App\Models\Client;
use App\Models\Property;
use App\Models\TransactionType;
use App\Traits\GlPostingTrait;

class ApprovalService
{
    use GlPostingTrait;

    protected ClientAdvanceService $clientAdvances;
    protected ReturnPostingService $returnPosting;

    /**
     * Inject the services that post an approved voucher: the bank side of an advance payout and the payout of a return.
     *
     * @param ClientAdvanceService $clientAdvances
     * @param ReturnPostingService $returnPosting
     */
    public function __construct(ClientAdvanceService $clientAdvances, ReturnPostingService $returnPosting) {
        $this->clientAdvances = $clientAdvances;
        $this->returnPosting = $returnPosting;
    }

    /**
     * Select the approver with the least pending workload at a given level.
     * If multiple approvers have the same count, select randomly.
     */
    protected function selectApproverWithLeastLoad(int $workflowId, int $level, bool $voucher = false): ?int
    {
        $approvers = WorkflowApprover::where('workflow_id', $workflowId)
            ->where('approval_level', $level)
            ->where('is_active', 1)
            ->when($voucher, fn ($query) => $query->whereIn('approver_id',
                DB::table('josya_users')->select('id')->where('block', 0)))
            ->pluck('approver_id')
            ->toArray();

        if (empty($approvers)) {
            return null;
        }

        if (count($approvers) === 1) {
            return $approvers[0];
        }

        $pendingCounts = [];
        foreach ($approvers as $approverId) {
            $count = ApprovalRequest::where('current_approver_id', $approverId)
                ->whereIn('status', [
                    ApprovalRequest::STATUS_PENDING,
                    ApprovalRequest::STATUS_IN_PROGRESS,
                    ApprovalRequest::STATUS_CHANGES_REQUESTED
                ])
                ->count();
            $pendingCounts[$approverId] = $count;
        }

        $minCount = min($pendingCounts);
        $approversWithMinLoad = array_keys(array_filter($pendingCounts, fn($c) => $c === $minCount));

        return $approversWithMinLoad[array_rand($approversWithMinLoad)];
    }

    private function missingVoucherApprover(int $level): string
    {
        return "Voucher Approval has no available approver at level {$level}. Ask an administrator to assign an active staff account at that level in Accounting Approvals. Then reopen this voucher and retry.";
    }

    /**
     * Initiate an approval request for a given item.
     */
    public function initiateApproval(string $requestType, int $requestId, string $workflowName, int $initiatedBy): ?ApprovalRequest
    {
        try {
            $workflow = ApprovalWorkflow::where('workflow_name', $workflowName)
                ->where('status', 1)
                ->first();

            if (!$workflow) {
                if ($requestType === 'voucher') {
                    throw new ClientAccountException('Voucher Approval is missing or disabled. Ask an administrator to enable it in Accounting Approvals, then resubmit this voucher.');
                }
                Log::warning("Approval workflow '{$workflowName}' not found or inactive");
                return null;
            }

            $approvers = WorkflowApprover::where('workflow_id', $workflow->id)
                ->where('is_active', 1)
                ->orderBy('approval_level')
                ->get();

            if ($approvers->isEmpty()) {
                if ($requestType === 'voucher') {
                    throw new ClientAccountException($this->missingVoucherApprover(1));
                }
                Log::warning("No active approvers found for workflow '{$workflowName}'");
                return null;
            }

            return DB::transaction(function () use ($requestType, $requestId, $workflow, $initiatedBy) {
                if ($requestType === 'voucher') {
                    $voucher = PaymentVoucherHeader::whereKey($requestId)->lockForUpdate()->firstOrFail();
                    if (!$voucher->isPendingVoucher()) {
                        throw new ClientAccountException('This voucher is closed or unavailable. Refresh Payment Vouchers and check its status before taking further action.');
                    }
                    if ($existing = $voucher->approvalRequest()) {
                        $message = $existing->status === ApprovalRequest::STATUS_CHANGES_REQUESTED
                            ? 'Open Voucher Details and use Resubmit for approval after the preparer makes the corrections.'
                            : 'Check Pending Approvals for the current stage. Do not create another voucher.';
                        throw new ClientAccountException("Voucher {$voucher->voucher_number} was already submitted. {$message}");
                    }
                    $voucher->assertLineTotals();
                }

                $assignedApproverId = $this->selectApproverWithLeastLoad($workflow->id, 1, $requestType === 'voucher');
                if ($requestType === 'voucher' && !$assignedApproverId) {
                    throw new ClientAccountException($this->missingVoucherApprover(1));
                }

                $approvalRequest = ApprovalRequest::create([
                    'request_type' => $requestType,
                    'request_id' => $requestId,
                    'workflow_id' => $workflow->id,
                    'current_level' => 1,
                    'current_approver_id' => $assignedApproverId,
                    'status' => ApprovalRequest::STATUS_PENDING,
                    'initiated_by' => $initiatedBy,
                    'initiated_on' => now(),
                ]);

                ApprovalRequestLog::logAction(
                    $approvalRequest->id,
                    $initiatedBy,
                    0,
                    ApprovalRequestLog::ACTION_SUBMITTED,
                    'Submitted for approval'
                );

                return $approvalRequest;
            });
        } catch (Exception $e) {
            Log::error("Error initiating approval: " . $e->getMessage());
            throw $e;
        }
    }

    public function canApproveVouchersDirectly(int $userId): bool
    {
        return Auth::id() === $userId && DB::table('cb_role_user as membership')
            ->join('cb_roles as role', 'role.id', '=', 'membership.role_id')
            ->join('josya_users as staff', 'staff.id', '=', 'membership.user_id')
            ->where('membership.user_id', $userId)
            ->where('membership.user_type', User::class)
            ->where('staff.block', 0)
            ->whereIn('role.name', ['directors', 'accountant'])
            ->exists();
    }

    public function approve(ApprovalRequest $request, int $approverId, ?string $comment = null, ?int $revision = null, bool $direct = false): array
    {
        if ($direct && ($request->request_type !== 'voucher' || !$this->canApproveVouchersDirectly($approverId))) {
            return ['success' => false, 'message' => 'Only a Director or Accountant can give direct final approval to a payment voucher.'];
        }
        if ($direct && ($revision === null || trim((string) $comment) === '')) {
            throw new ClientAccountException('Reopen this voucher and enter a reason for direct final approval.');
        }
        if (!$direct && !$request->canUserApprove($approverId)) {
            return ['success' => false, 'message' => $request->request_type === 'voucher'
                ? 'This step is not assigned to you or is no longer open. Refresh Pending Approvals and check the current approver.'
                : 'You are not authorized to approve at this level'];
        }

        if ($request->isComplete()) {
            return ['success' => false, 'message' => 'This request has already been completed'];
        }

        return DB::transaction(function () use ($request, $approverId, $comment, $revision, $direct) {
            if ($request->request_type === 'voucher') {
                [$request, $voucher] = $this->lockVoucherDecision($request, $approverId, $direct);
                if ($revision !== null && $revision !== $request->reviewRevision()) {
                    throw new ClientAccountException('The voucher review has changed. Reopen the approval and review the current voucher before approving.');
                }
                $voucher->assertLineTotals();
            }
            $currentLevel = $request->current_level;
            // Disabling the last approver must not turn an earlier review into a final payment.
            $maxLevel = $request->request_type === 'voucher'
                ? (int) WorkflowApprover::where('workflow_id', $request->workflow_id)->max('approval_level')
                : $request->getMaxLevel();

            ApprovalRequestLog::logAction(
                $request->id,
                $approverId,
                $currentLevel,
                $direct ? ApprovalRequestLog::ACTION_DIRECT_APPROVAL : ApprovalRequestLog::ACTION_APPROVED,
                $direct ? trim($comment) : $comment
            );

            if ($direct || $currentLevel >= $maxLevel) {
                $request->update([
                    'status' => ApprovalRequest::STATUS_APPROVED,
                    'current_approver_id' => null,
                    'completed_on' => now(),
                ]);

                $this->updateRelatedItemStatus($request, 'approved');

                return [
                    'success' => true,
                    'message' => $direct ? 'Voucher approved directly. The reason is in the approval trail.' : 'Final approval granted. Request is now approved.',
                    'is_final' => true,
                ];
            }

            $nextLevel = $currentLevel + 1;
            $nextApproverId = $this->selectApproverWithLeastLoad($request->workflow_id, $nextLevel, $request->request_type === 'voucher');
            if ($request->request_type === 'voucher' && !$nextApproverId) {
                throw new ClientAccountException($this->missingVoucherApprover($nextLevel));
            }

            $request->update([
                'current_level' => $nextLevel,
                'current_approver_id' => $nextApproverId,
                'status' => ApprovalRequest::STATUS_IN_PROGRESS,
            ]);

            return [
                'success' => true,
                'message' => 'Approved. Moved to next level for approval.',
                'is_final' => false,
            ];
        });
    }

    private function lockVoucherDecision(ApprovalRequest $request, int $approverId, bool $direct = false): array
    {
        $locked = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
        $voucher = PaymentVoucherHeader::whereKey($locked->request_id)->lockForUpdate()->first();
        if (!$voucher?->isPendingVoucher() || $voucher->approvalRequest()?->id !== $locked->id
            || $locked->request_type !== 'voucher' || $locked->request_id !== $request->request_id
            || (!$direct && !$locked->canUserApprove($approverId)) || $locked->current_level !== $request->current_level
            || $locked->status !== $request->status
            || !in_array($locked->status, [ApprovalRequest::STATUS_PENDING, ApprovalRequest::STATUS_IN_PROGRESS], true)) {
            throw new ClientAccountException('This voucher is no longer waiting for your review. Refresh the approval to see its current state.');
        }

        if (!ApprovalWorkflow::whereKey($locked->workflow_id)->where('status', 1)->exists()) {
            throw new ClientAccountException('Voucher Approval is disabled. Ask an administrator to enable it in Accounting Approvals, then reopen this review.');
        }
        if ($direct && !$this->canApproveVouchersDirectly($approverId)) {
            throw new ClientAccountException('Your direct approval access has changed. Refresh Pending Approvals.');
        }
        if (!$direct && !WorkflowApprover::where('workflow_id', $locked->workflow_id)
            ->where('approval_level', $locked->current_level)->where('approver_id', $approverId)
            ->where('is_active', 1)->whereIn('approver_id', DB::table('josya_users')->select('id')->where('block', 0))->exists()) {
            throw new ClientAccountException("Your assignment at level {$locked->current_level} is no longer active. Ask the administrator to check this pending voucher and its assigned approver in Accounting Approvals.");
        }
        $voucher->assertLineOwnership();

        return [$locked, $voucher];
    }

    /**
     * Reject the request.
     */
    public function reject(ApprovalRequest $request, int $approverId, ?string $comment = null): array
    {
        if (!$request->canUserApprove($approverId)) {
            return ['success' => false, 'message' => 'You are not authorized to reject at this level'];
        }

        if ($request->isComplete()) {
            return ['success' => false, 'message' => 'This request has already been completed'];
        }

        return DB::transaction(function () use ($request, $approverId, $comment) {
            if ($request->request_type === 'voucher') {
                [$request] = $this->lockVoucherDecision($request, $approverId);
            }
            ApprovalRequestLog::logAction(
                $request->id,
                $approverId,
                $request->current_level,
                ApprovalRequestLog::ACTION_REJECTED,
                $comment
            );

            $request->update([
                'status' => ApprovalRequest::STATUS_REJECTED,
                'current_approver_id' => null,
                'completed_on' => now(),
            ]);

            $this->updateRelatedItemStatus($request, 'rejected');

            return [
                'success' => true,
                'message' => 'Request has been rejected.',
            ];
        });
    }

    /**
     * Request changes from the initiator.
     */
    public function requestChanges(ApprovalRequest $request, int $approverId, ?string $comment = null): array
    {
        if (!$request->canUserApprove($approverId)) {
            return ['success' => false, 'message' => 'You are not authorized to request changes at this level'];
        }

        if ($request->isComplete()) {
            return ['success' => false, 'message' => 'This request has already been completed'];
        }

        return DB::transaction(function () use ($request, $approverId, $comment) {
            if ($request->request_type === 'voucher') {
                [$request] = $this->lockVoucherDecision($request, $approverId);
            }
            ApprovalRequestLog::logAction(
                $request->id,
                $approverId,
                $request->current_level,
                ApprovalRequestLog::ACTION_CHANGES_REQUESTED,
                $comment
            );

            $request->update([
                'status' => ApprovalRequest::STATUS_CHANGES_REQUESTED,
            ]);

            return [
                'success' => true,
                'message' => 'Changes have been requested.',
            ];
        });
    }

    /**
     * Return to a previous approval level.
     */
    public function returnToPreviousLevel(ApprovalRequest $request, int $approverId, int $targetLevel, ?string $comment = null): array
    {
        if (!$request->canUserApprove($approverId)) {
            return ['success' => false, 'message' => 'You are not authorized to return this request'];
        }

        if ($request->isComplete()) {
            return ['success' => false, 'message' => 'This request has already been completed'];
        }

        if ($targetLevel >= $request->current_level) {
            return ['success' => false, 'message' => 'Target level must be lower than current level'];
        }

        if ($targetLevel < 1) {
            return ['success' => false, 'message' => 'Invalid target level'];
        }

        if ($targetLevel !== $request->current_level - 1) {
            return ['success' => false, 'message' => 'Can only return to the immediate previous level'];
        }

        $targetApproverId = $this->selectApproverWithLeastLoad($request->workflow_id, $targetLevel, $request->request_type === 'voucher');

        if (!$targetApproverId) {
            return ['success' => false, 'message' => $request->request_type === 'voucher' ? $this->missingVoucherApprover($targetLevel) : 'No active approver found at target level'];
        }

        return DB::transaction(function () use ($request, $approverId, $targetLevel, $targetApproverId, $comment) {
            if ($request->request_type === 'voucher') {
                [$request] = $this->lockVoucherDecision($request, $approverId);
            }
            ApprovalRequestLog::logAction(
                $request->id,
                $approverId,
                $request->current_level,
                ApprovalRequestLog::ACTION_RETURNED,
                $comment,
                $targetLevel
            );

            $request->update([
                'current_level' => $targetLevel,
                'current_approver_id' => $targetApproverId,
                'status' => ApprovalRequest::STATUS_IN_PROGRESS,
            ]);

            return [
                'success' => true,
                'message' => "Request returned to Level {$targetLevel} for review.",
            ];
        });
    }

    /**
     * Resubmit after changes requested.
     */
    public function resubmit(ApprovalRequest $request, int $userId, ?string $comment = null): array
    {
        if ($request->status !== ApprovalRequest::STATUS_CHANGES_REQUESTED) {
            return ['success' => false, 'message' => 'This request is not awaiting changes'];
        }

        if ($request->request_type !== 'voucher' && $request->initiated_by !== $userId) {
            return ['success' => false, 'message' => 'Only the initiator can resubmit'];
        }

        return DB::transaction(function () use ($request, $userId, $comment) {
            $level = $request->current_level;
            if ($request->request_type === 'voucher') {
                $request = ApprovalRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                $voucher = PaymentVoucherHeader::whereKey($request->request_id)->lockForUpdate()->firstOrFail();
                if (!$voucher->isPendingVoucher() || $voucher->approvalRequest()?->id !== $request->id
                    || $request->status !== ApprovalRequest::STATUS_CHANGES_REQUESTED) {
                    throw new ClientAccountException('This voucher is no longer awaiting changes.');
                }
                if (!ApprovalWorkflow::whereKey($request->workflow_id)->where('status', 1)->exists()) {
                    throw new ClientAccountException('Voucher Approval is disabled. Ask an administrator to enable it in Accounting Approvals before resubmitting.');
                }
                $user = Auth::user();
                $canEdit = $user && $voucher->canEdit($user, $request);
                if (!$user || (int) $user->id !== $userId || !(
                    ($request->initiated_by === $userId && $user->isAbleTo(PaymentVoucherHeader::PRINT_PERMISSION))
                    || ($canEdit && $user->isAbleTo(PaymentVoucherHeader::CREATE_PERMISSION))
                )) {
                    throw new ClientAccountException('Ask the original submitter with Print Cheques access or the authorised preparer of the unprinted manual voucher to resubmit it.');
                }
                $voucher->assertLineTotals();

                // An edited manual voucher must go back through every review level.
                $level = $voucher->hasManualLines() ? 1 : $request->current_level;
            }

            $newApproverId = $this->selectApproverWithLeastLoad($request->workflow_id, $level, $request->request_type === 'voucher');
            if ($request->request_type === 'voucher' && !$newApproverId) {
                throw new ClientAccountException($this->missingVoucherApprover($level));
            }

            ApprovalRequestLog::logAction(
                $request->id,
                $userId,
                0,
                ApprovalRequestLog::ACTION_RESUBMITTED,
                $comment
            );

            $request->update([
                'current_level' => $level,
                'current_approver_id' => $newApproverId,
                'status' => ApprovalRequest::STATUS_IN_PROGRESS,
            ]);

            return [
                'success' => true,
                'message' => 'Request has been resubmitted for approval.',
            ];
        });
    }

    /**
     * Get approval timeline for display.
     */
    public function getTimeline(ApprovalRequest $request): array
    {
        $logs = $request->logs()->with('approver')->orderBy('action_on', 'asc')->get();

        return $logs->map(function ($log) {
            return [
                'id' => $log->id,
                'approver_name' => $log->approver?->name ?? 'System',
                'approver_email' => $log->approver?->email ?? null,
                'level' => $log->approval_level,
                'level_name' => self::getLevelName($log->approval_level),
                'action' => $log->action,
                'action_label' => $log->getActionLabel(),
                'action_badge_class' => $log->getActionBadgeClass(),
                'comment' => $log->comment,
                'returned_to_level' => $log->returned_to_level,
                'returned_to_level_name' => $log->returned_to_level ? self::getLevelName($log->returned_to_level) : null,
                'action_on' => $log->action_on?->format('d M Y, h:i A'),
                'action_on_relative' => $log->action_on?->diffForHumans(),
            ];
        })->toArray();
    }

    /**
     * Get approval request details including current state.
     */
    public function getRequestDetails(ApprovalRequest $request): array
    {
        $currentApprover = $request->getCurrentApprover();
        $currentApproverRecord = $request->getCurrentApproverRecord();
        $workflow = $request->workflow;

        return [
            'id' => $request->id,
            'request_type' => $request->request_type,
            'request_id' => $request->request_id,
            'workflow_name' => $workflow?->workflow_name,
            'current_level' => $request->current_level,
            'current_level_name' => $request->current_level ? self::getLevelName($request->current_level) : null,
            'max_level' => $request->getMaxLevel(),
            'status' => $request->status,
            'status_label' => ucwords(str_replace('_', ' ', $request->status)),
            'initiated_by' => $request->initiator?->name ?? 'Unknown',
            'initiated_on' => $request->initiated_on?->format('d M Y, h:i A'),
            'completed_on' => $request->completed_on?->format('d M Y, h:i A'),
            'current_approver' => $currentApprover ? [
                'id' => $currentApprover->id,
                'name' => $currentApprover->name,
                'email' => $currentApprover->email,
                'level' => $request->current_level,
                'level_name' => $request->current_level ? self::getLevelName($request->current_level) : null,
                'is_final' => $currentApproverRecord ? (bool) $currentApproverRecord->is_final : false,
            ] : null,
            'is_complete' => $request->isComplete(),
            'timeline' => $this->getTimeline($request),
        ];
    }

    /**
     * Convert approval level number to stage name.
     */
    public static function getLevelName(?int $level): ?string
    {
        if ($level === null) {
            return null;
        }
        
        return match($level) {
            1 => 'Checking Stage',
            2 => 'Verification Stage',
            3 => 'Approval Stage',
            default => "Level $level",
        };
    }

    /**
     * Get all pending approval requests assigned to a user.
     */
    public function getPendingForUser(int $userId): array
    {
        $direct = $this->canApproveVouchersDirectly($userId);
        $requests = ApprovalRequest::pending()
            ->where(function ($query) use ($userId, $direct) {
                $query->where('current_approver_id', $userId);
                if ($direct) {
                    $query->orWhere(fn ($q) => $q->openVouchers());
                }
            })
            ->with(['workflow', 'initiator'])
            ->orderBy('initiated_on', 'desc')
            ->get();

        $voucherIds = $requests->where('request_type', 'voucher')->pluck('request_id');
        $vouchers = $voucherIds->isNotEmpty()
            ? PaymentVoucherHeader::whereIn('id', $voucherIds)->get()->keyBy('id')
            : collect();

        return $requests->map(function ($request) use ($vouchers) {
            $voucher = $request->request_type === 'voucher' ? ($vouchers[$request->request_id] ?? null) : null;
            return [
                'id' => $request->id,
                'encrypted_id' => encrypt($request->id),
                'request_type' => $request->request_type,
                'request_id' => $request->request_id,
                'encrypted_request_id' => encrypt($request->request_id),
                'workflow_name' => $request->workflow?->workflow_name,
                'current_level' => $request->current_level,
                'current_level_name' => self::getLevelName($request->current_level),
                'status' => $request->status,
                'initiated_by' => $request->initiator?->name,
                'initiated_on' => $request->initiated_on?->format('d M Y'),
                'voucher_number' => $voucher?->voucher_number,
                'amount' => $voucher ? number_format((float) $voucher->debit_amount, 2) : null,
                'payee' => $voucher?->vendor_name,
            ];
        })->values()->toArray();
    }

    /**
     * Get historical approval requests for a user (requests they've acted on, or in their workflow but not assigned to them).
     */
    public function getHistoricalForUser(int $userId): array
    {
        $approverLevels = WorkflowApprover::where('approver_id', $userId)
            ->where('is_active', 1)
            ->get(['workflow_id', 'approval_level']);

        $workflowIds = $approverLevels->pluck('workflow_id')->unique()->toArray();

        $requestIdsUserActedOn = ApprovalRequestLog::where('approver_id', $userId)
            ->pluck('approval_request_id')
            ->unique()
            ->toArray();

        $requests = ApprovalRequest::where(function ($query) use ($workflowIds, $requestIdsUserActedOn) {
                $query->whereIn('workflow_id', $workflowIds)->orWhereIn('id', $requestIdsUserActedOn);
            })
            ->where(fn ($q) => $q->where('current_approver_id', '!=', $userId)->orWhereNull('current_approver_id'))
            ->when($this->canApproveVouchersDirectly($userId), fn ($q) => $q->whereNot(fn ($open) => $open->openVouchers()))
            ->with(['workflow', 'initiator'])
            ->orderBy('initiated_on', 'desc')
            ->get();

        $voucherIds = $requests->where('request_type', 'voucher')->pluck('request_id');
        $vouchers = $voucherIds->isNotEmpty()
            ? PaymentVoucherHeader::whereIn('id', $voucherIds)->get()->keyBy('id')
            : collect();

        return $requests->map(function ($request) use ($approverLevels, $userId, $vouchers) {
            $userLevel = $approverLevels->first(function ($level) use ($request) {
                return $level->workflow_id === $request->workflow_id;
            });

            $stage = 'waiting';
            if ($request->status === ApprovalRequest::STATUS_APPROVED) {
                $stage = 'approved';
            } elseif ($request->status === ApprovalRequest::STATUS_REJECTED) {
                $stage = 'rejected';
            } elseif ($userLevel && $request->current_level > $userLevel->approval_level) {
                $stage = 'passed';
            }

            $voucher = $request->request_type === 'voucher' ? ($vouchers[$request->request_id] ?? null) : null;
            return [
                'id' => $request->id,
                'encrypted_id' => encrypt($request->id),
                'request_type' => $request->request_type,
                'request_id' => $request->request_id,
                'encrypted_request_id' => encrypt($request->request_id),
                'workflow_name' => $request->workflow?->workflow_name,
                'current_level' => $request->current_level,
                'current_level_name' => self::getLevelName($request->current_level),
                'stage' => $stage,
                'status' => $request->status,
                'initiated_by' => $request->initiator?->name,
                'initiated_on' => $request->initiated_on?->format('d M Y'),
                'voucher_number' => $voucher?->voucher_number,
                'amount' => $voucher ? number_format((float) $voucher->debit_amount, 2) : null,
                'payee' => $voucher?->vendor_name,
            ];
        })->values()->toArray();
    }

    /**
     * Update the status of the related item (e.g., voucher) based on approval outcome.
     */
    protected function updateRelatedItemStatus(ApprovalRequest $request, string $status): void
    {
        try {
            if ($request->request_type === 'voucher') {
                $voucher = PaymentVoucherHeader::find($request->request_id);
                if (!$voucher) {
                    Log::warning("Voucher not found for approval request", ['request_id' => $request->request_id]);
                    return;
                }
                // Wrap all voucher updates in a single transaction - all or nothing
                DB::transaction(function () use ($voucher, $status) {
                    $voucherStatus = match($status) {
                        'approved' => 'Approved',
                        'rejected' => 'Rejected',
                        default => $voucher->voucher_status,
                    };
                    $voucher->update(['voucher_status' => $voucherStatus]);

                    if ($status === 'approved') {
                        $voucher->lines()
                            ->update(['is_approved' => 'Yes']);

                        // A return's payment voucher posts the payout: the FINAL PAYMENTS debit on the client's ledger
                        // and the GL (Clients Account to Accounts Payable to the bank). The RETURNS credit was posted when
                        // the return got its final approval.
                        $firstLine = $voucher->lines()->first();
                        if ($firstLine && $firstLine->voucher_type === 'client_returns') {
                            $returnSummaryId = $firstLine->entry_number;
                            if (!$returnSummaryId) {
                                throw new Exception("Missing return_summary_id in voucher line for client_returns voucher");
                            }

                            $return = ReturnSummary::find($returnSummaryId);
                            if (!$return) {
                                throw new Exception("Return summary not found: ID {$returnSummaryId}");
                            }

                            $this->returnPosting->postPayout($return, $voucher, (int) Auth::id());
                            // Emails the client once the approval is saved, if switched on (production only)
                            SendReturnJob::dispatch($return->id, (int) Auth::id())->afterCommit();
                        }

                        // A client advance payout: the advance is already on the client account and the GL,
                        // so approval only posts the bank side (debit Accounts Payable, credit the bank).
                        // The advance is found by its link to the voucher first, so a voucher whose lines were
                        // removed cannot be approved without posting the payout.
                        $advance = ClientAdvance::where('voucher_id', $voucher->id)->first();
                        if (!$advance && $firstLine && $firstLine->voucher_type === ClientAdvanceService::VOUCHER_TYPE) {
                            $advance = ClientAdvance::find($firstLine->entry_number);
                            if (!$advance) {
                                throw new Exception("Advance not found: ID {$firstLine->entry_number}");
                            }
                        }
                        if ($advance) {
                            $this->clientAdvances->postPayout($advance, $voucher, (int) Auth::id());
                        }
                    }

                    if ($status === 'rejected') {
                        $this->clientAdvances->releaseVoucher($voucher);
                        $this->returnPosting->releaseVoucher($voucher);
                    }
                });

                Log::info("Voucher status updated successfully", [
                    'voucher_id' => $voucher->id,
                    'status' => $status,
                ]);

            } elseif ($request->request_type === 'return') {
                // For returns: Update status only, NO posting to landlord account or GL
                $return = ReturnSummary::find($request->request_id);
                if (!$return) {
                    Log::warning("Return not found for approval request", ['request_id' => $request->request_id]);
                    return;
                }

                // Wrap return updates in a transaction
                DB::transaction(function () use ($return, $status) {
                    if ($status === 'approved') {
                        $return->update([
                            'approved_status' => 1,
                            'approved_by' => Auth::user()->name ?? 'SYSTEM',
                            'approved_date' => now(),
                        ]);
                    } elseif ($status === 'rejected') {
                        $return->update([
                            'approved_status' => 0,
                        ]);
                    }
                });

                Log::info("Return status updated successfully", [
                    'return_id' => $return->id,
                    'return_code' => $return->return_code,
                    'status' => $status,
                ]);
            }
        } catch (Exception $e) {
            Log::error("Failed to update related item status: " . $e->getMessage(), [
                'request_type' => $request->request_type ?? 'unknown',
                'request_id' => $request->request_id ?? 'unknown',
                'status' => $status,
                'trace' => $e->getTraceAsString(),
            ]);
            // Re-throw to ensure the calling transaction is also rolled back
            throw $e;
        }
    }
}
