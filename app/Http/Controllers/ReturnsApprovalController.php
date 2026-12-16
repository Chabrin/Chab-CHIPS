<?php

namespace App\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use App\Services\ErrorDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\ClientReturnsBatch;
use App\Models\ReturnSummary;
use App\Models\PaymentVoucherHeader;
use App\Models\PaymentVoucherLine;
use App\Models\ReturnClient;
use App\Traits\HandlesApprovalWorkflow;
use App\Traits\HandlesReturnApprovalWorkflow;
use App\Jobs\ProcessReturnsFinalApprovalJob;
use App\Services\ReturnApprovalWorkflowService;
use App\Services\ReturnApprovalInbox;
use App\Services\ReturnPostingService;
use App\Exceptions\ClientAccountException;
use App\Exceptions\ReturnApprovalException;

class ReturnsApprovalController extends Controller
{
    use HandlesApprovalWorkflow;
    use HandlesReturnApprovalWorkflow;

    protected ReturnApprovalWorkflowService $returnApprovals;
    protected ReturnPostingService $returnPosting;

    /**
     * Inject the service that decides who approves a return and the one that posts it when it is approved.
     */
    public function __construct(ReturnApprovalWorkflowService $returnApprovals, ReturnPostingService $returnPosting) {
        $this->returnApprovals = $returnApprovals;
        $this->returnPosting = $returnPosting;
    }

    /**
     * Get batch approvals data for timeline display (AJAX)
     */
    public function getBatchApprovals($encryptedId)
    {
        try {
            $id = decrypt($encryptedId);
            $batch = ClientReturnsBatch::findOrFail($id);

            // Get approval item for this batch
            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'returns')
                ->where('item_id', $batch->id)
                ->first();

            if (!$approvalItem) {
                return response()->json([
                    'success' => false,
                    'message' => 'No approval workflow found for this batch'
                ]);
            }

            // Get all approvers for this item
            $approvers = DB::table('cb_item_approvers as ia')
                ->leftJoin('josya_users as u', 'u.id', '=', 'ia.approver_id')
                ->where('ia.approval_item_id', $approvalItem->id)
                ->select(
                    'ia.*',
                    'u.name as approver_name',
                    'u.email as approver_email'
                )
                ->orderBy('ia.approver_level', 'asc')
                ->get();

            // Get all actions for each approver
            foreach ($approvers as $approver) {
                $approver->actions = DB::table('cb_approval_actions')
                    ->where('item_approver_id', $approver->id)
                    ->orderBy('sequence_number', 'asc')
                    ->get();
            }

            // Get current user info for permission checks
            $currentUser = auth()->user();
            $currentUserId = $currentUser->id;

            // Determine if current user can approve
            $canApprove = false;
            $canReject = false;
            $userApproverLevel = null;
            $isFirstLevel = false;
            $availableRejectLevels = [];
            $waitingForPrevious = false;
            $waitingMessage = null;

            foreach ($approvers as $approver) {
                if ($approver->approver_id == $currentUserId) {
                    $userApproverLevel = $approver->approver_level;
                    $isFirstLevel = ($userApproverLevel == 1);

                    // User can approve if:
                    // 1. It's their turn (current_level matches their level)
                    // 2. Status is Pending or InProgress
                    // 3. They haven't already approved
                    if (
                        $approvalItem->current_level == $userApproverLevel
                        && in_array($approvalItem->status, ['Pending', 'InProgress'])
                        && $approver->approval_status == 'Pending'
                    ) {
                        $canApprove = true;

                        // Can reject only if level 2 or higher
                        if ($userApproverLevel >= 2) {
                            $canReject = true;

                            // Get available levels to reject to (all levels below current)
                            for ($i = 1; $i < $userApproverLevel; $i++) {
                                $lowerApprover = collect($approvers)->firstWhere('approver_level', $i);
                                if ($lowerApprover) {
                                    $availableRejectLevels[] = [
                                        'level' => $i,
                                        'approver_name' => $lowerApprover->approver_name ?? 'Level ' . $i
                                    ];
                                }
                            }
                        }
                    } elseif (
                        $userApproverLevel > $approvalItem->current_level
                        && in_array($approvalItem->status, ['Pending', 'InProgress'])
                        && $approver->approval_status == 'Pending'
                    ) {
                        $waitingForPrevious = true;
                        $pendingApprover = collect($approvers)->firstWhere('approver_level', $approvalItem->current_level);
                        $pendingName = $pendingApprover->approver_name ?? ('Level ' . $approvalItem->current_level);
                        $waitingMessage = 'Waiting for Level ' . $approvalItem->current_level . ' (' . $pendingName . ') to approve before you can action.';
                    }
                    break;
                }
            }

            // Format approvers for timeline display
            $timeline = [];
            foreach ($approvers as $approver) {
                // Format actions for this approver
                $actions = [];
                foreach ($approver->actions as $action) {
                    $actions[] = [
                        'action' => $action->action,
                        'comments' => $action->comments ?? '',
                        'action_timestamp' => $action->action_timestamp,
                        'sequence_number' => $action->sequence_number,
                        'returned_to_level' => $action->returned_to_level ?? null
                    ];
                }

                $timeline[] = [
                    'level' => $approver->approver_level,
                    'approver_name' => $approver->approver_name ?? 'Unknown',
                    'approver_email' => $approver->approver_email ?? '',
                    'status' => $approver->approval_status,
                    'assigned_at' => $approver->assigned_at,
                    'actioned_at' => $approver->actioned_at,
                    'actions' => $actions,
                    'is_current' => ($approver->approver_level == $approvalItem->current_level),
                    'is_user' => ($approver->approver_id == $currentUserId)
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'approval_item' => $approvalItem,
                    'timeline' => $timeline,
                    'can_approve' => $canApprove,
                    'can_reject' => $canReject,
                    'available_reject_levels' => $availableRejectLevels,
                    'user_level' => $userApproverLevel,
                    'is_first_level' => $isFirstLevel,
                    'current_user_id' => $currentUserId,
                    'waiting_for_previous' => $waitingForPrevious,
                    'waiting_message' => $waitingMessage
                ]
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading batch approvals: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to load approval data'
            ], 500);
        }
    }

    /**
     * Add a comment to batch approval
     */
    public function addApprovalComment($encryptedId, Request $request)
    {
        try {
            $id = decrypt($encryptedId);
            $batch = ClientReturnsBatch::findOrFail($id);

            $request->validate([
                'comment' => 'required|string|max:1000'
            ]);

            // Get approval item
            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'returns')
                ->where('item_id', $batch->id)
                ->first();

            if (!$approvalItem) {
                return response()->json([
                    'success' => false,
                    'message' => 'No approval workflow found'
                ], 404);
            }

            // Get user's item_approver record
            $itemApprover = DB::table('cb_item_approvers')
                ->where('approval_item_id', $approvalItem->id)
                ->where('approver_id', auth()->id())
                ->first();

            if (!$itemApprover) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not an approver for this batch'
                ], 403);
            }

            // Insert comment action
            DB::table('cb_approval_actions')->insert([
                'item_approver_id' => $itemApprover->id,
                'approval_item_id' => $approvalItem->id,
                'actor_id' => auth()->id(),
                'from_level' => $itemApprover->approver_level,
                'to_level' => null,
                'action' => 'Commented',
                'comments' => $request->comment,
                'action_timestamp' => now(),
                'ip_address' => request()->ip(),
                'sequence_number' => DB::table('cb_approval_actions')
                    ->where('approval_item_id', $approvalItem->id)
                    ->max('sequence_number') + 1,
                'is_current' => 1,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Comment added successfully',
                'data' => [
                    'comment' => $request->comment,
                    'user_name' => auth()->user()->name,
                    'timestamp' => now()->format('d M Y, H:i')
                ]
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error adding approval comment: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to add comment'
            ], 500);
        }
    }

    /**
     * Approve a batch
     */
    public function approveBatch($encryptedId, Request $request)
    {
        if (!app(\App\Services\ReturnAccessService::class)->canApproveDirectly((int) auth()->id())) {
            return response()->json(['success' => false, 'message' => 'Use the individual return approval workflow. Only directors and the chief accountant can approve a legacy batch directly.'], 403);
        }
        try {
            $id = decrypt($encryptedId);
            $batch = ClientReturnsBatch::findOrFail($id);

            $request->validate([
                'comments' => 'nullable|string|max:1000'
            ]);

            // Get approval item
            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'returns')
                ->where('item_id', $batch->id)
                ->first();

            if (!$approvalItem) {
                return response()->json([
                    'success' => false,
                    'message' => 'No approval workflow found'
                ], 404);
            }

            // Check if overall status is Pending or InProgress
            if (!in_array($approvalItem->status, ['Pending', 'InProgress'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'This batch has already been processed'
                ], 400);
            }

            // Get user's item_approver record
            $itemApprover = DB::table('cb_item_approvers')
                ->where('approval_item_id', $approvalItem->id)
                ->where('approver_id', auth()->id())
                ->where('approver_level', $approvalItem->current_level)
                ->first();

            if (!$itemApprover) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to approve at this level'
                ], 403);
            }

            // Check if already approved
            if ($itemApprover->approval_status === 'Approved') {
                return response()->json([
                    'success' => false,
                    'message' => 'You have already approved this batch'
                ], 400);
            }

            DB::beginTransaction();

            try {
                // Update item approver status
                DB::table('cb_item_approvers')
                    ->where('id', $itemApprover->id)
                    ->update([
                        'approval_status' => 'Approved',
                        'actioned_at' => now(),
                        'updated_at' => now()
                    ]);

                // Insert approval action
                DB::table('cb_approval_actions')->insert([
                    'item_approver_id' => $itemApprover->id,
                    'approval_item_id' => $approvalItem->id,
                    'actor_id' => auth()->id(),
                    'from_level' => $itemApprover->approver_level,
                    'to_level' => $itemApprover->approver_level + 1,
                    'action' => 'Approved',
                    'comments' => $request->comments,
                    'action_timestamp' => now(),
                    'ip_address' => request()->ip(),
                    'sequence_number' => DB::table('cb_approval_actions')
                        ->where('approval_item_id', $approvalItem->id)
                        ->max('sequence_number') + 1,
                    'is_current' => 1,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // Check if current user is an accountant (final approver)
                $isAccountant = DB::table('cb_role_user as ru')
                    ->join('cb_roles as r', 'r.id', '=', 'ru.role_id')
                    ->where('ru.user_id', auth()->id())
                    ->where('r.name', 'accountants')
                    ->exists();

                // Check if this was the final approval (accountant approving)
                if ($isAccountant) {
                    // Validate batch before processing
                    $validation = $this->validateBatchForApproval($batch);
                    if (!$validation['valid']) {
                        DB::rollBack();
                        return response()->json([
                            'success' => false,
                            'message' => $validation['message']
                        ], 400);
                    }

                    // Final approval - update approval item to Approved
                    DB::table('cb_approval_items')
                        ->where('id', $approvalItem->id)
                        ->update([
                            'status' => 'Approved',
                            'current_level' => $itemApprover->approver_level,
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                            'updated_at' => now()
                        ]);

                    // Update batch approval_status to final approved
                    DB::table('sys_pm_clients_returns_batches')
                        ->where('id', $batch->id)
                        ->update([
                            'approval_status' => 102 // Final approval
                        ]);

                    // Dispatch background job for final approval workflow
                    // This handles:
                    // - Update returns to Approved status (current_status_id = 5)
                    // - Create landlord ledger credit entries
                    // - Create commission debit entries
                    // - Create GL entries for commission revenue
                    // - Record workflow activity
                    ProcessReturnsFinalApprovalJob::dispatch($batch->id, auth()->id(), $request->comments);

                    Log::info('Final approval job dispatched', [
                        'batch_id' => $batch->id,
                        'batch_number' => $batch->batch_number,
                        'approved_by' => auth()->id(),
                        'approver_level' => $itemApprover->approver_level
                    ]);

                    $message = 'Batch approved successfully (Final Approval). Processing landlord ledger entries in background.';
                } else {
                    // Move to next level
                    DB::table('cb_approval_items')
                        ->where('id', $approvalItem->id)
                        ->update([
                            'current_level' => $itemApprover->approver_level + 1,
                            'status' => 'InProgress',
                            'updated_at' => now()
                        ]);

                    // Update batch status to in progress
                    DB::table('sys_pm_clients_returns_batches')
                        ->where('id', $batch->id)
                        ->update([
                            'approval_status' => 101 // In progress
                        ]);

                    // Mark all return summaries under this batch as InProgress (2)
                    $propertyRef = DB::table('sys_pm_properties')
                        ->where('id', $batch->property_id)
                        ->value('reference_number');
                    if ($propertyRef) {
                        DB::table('cb_returns_summary')
                            ->where('property_code', $propertyRef)
                            ->where('return_period', $batch->batch_id)
                            ->where('approved_status', 0)
                            ->update(['approved_status' => 2]);
                    }

                    // Add next level approver automatically
                    $this->addNextLevelApprover($approvalItem, $batch, $itemApprover->approver_level);

                    $message = 'Batch approved successfully. Moved to Level ' . ($itemApprover->approver_level + 1);
                }
                DB::commit();
                return response()->json([
                    'success' => true,
                    'message' => $message
                ]);
            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error approving batch: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to approve batch'
            ], 500);
        }
    }

    // ═══════════════════════════════════════════════════════════════════
    // RETURN-SUMMARY LEVEL APPROVAL METHODS
    // ═══════════════════════════════════════════════════════════════════

    /**
     * Get return approvals data for timeline display (AJAX). Who may act is worked out now from the workflow: the
     * levels are the workflow's, a level shows who holds it until someone acts, then the person who did.
     */
    public function getReturnApprovals($encryptedId)
    {
        try {
            $id = decrypt($encryptedId);
            $returnSummary = ReturnSummary::findOrFail($id);

            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'return_summary')
                ->where('item_id', $returnSummary->id)
                ->first();

            if (!$approvalItem) {
                if (app(\App\Services\ReturnAccessService::class)->canApproveDirectly((int) auth()->id())
                    && $returnSummary->return_type !== 'MASTERRETURN' && (int) $returnSummary->approved_status !== 1 && (int) $returnSummary->paid_status !== 1 && (int) $returnSummary->voucher_generated !== 1) {
                    return response()->json(['success' => true, 'data' => [
                        'timeline' => [], 'payout' => number_format((float) $returnSummary->net_balance, 2), 'action_label' => 'Approve directly', 'direct_approval' => true,
                        'can_approve' => true, 'can_reject' => false, 'available_reject_levels' => [],
                        'waiting_for_previous' => false, 'waiting_message' => null,
                    ]]);
                }
                // A return that has not been forwarded is a draft: it is under no one's approval yet
                $draft = $this->returnApprovals->forwardRefusal($returnSummary) === null;
                $canForward = false;
                if ($draft) {
                    $propertyId = (int) DB::table('sys_pm_properties')->where('reference_number', $returnSummary->property_code)->value('id');
                    $canForward = $propertyId && $this->returnApprovals->zoneRefusal($propertyId) === null && $this->canForwardMenu();
                }

                return response()->json([
                    'success' => false,
                    'draft' => $draft,
                    'can_forward' => (bool) $canForward,
                    'forward_label' => $draft ? $this->returnApprovals->forwardLabel((object) ['item_id' => $returnSummary->id, 'item_reference' => $returnSummary->return_code]) : null,
                    'message' => $draft
                        ? 'The assigned field officer must forward this return for approval.'
                        : 'No approval workflow found for this return'
                ]);
            }

            if ($approvalItem->item_reference !== $returnSummary->return_code) {
                return response()->json(['success' => false, 'message' => 'Historical approval records do not match this return. Review the records before forwarding or approving.'], 422);
            }
            $currentUserId = (int) auth()->id();
            $levels = array_keys($this->returnApprovals->levels($approvalItem));
            $currentLevel = $this->returnApprovals->effectiveLevel($approvalItem);
            $isOpen = in_array($approvalItem->status, ['Pending', 'InProgress']);

            // Who acted at each level (the latest, when a return went back and forth), and every action by level
            $actors = DB::table('cb_item_approvers as ia')
                ->leftJoin('josya_users as u', 'u.id', '=', 'ia.approver_id')
                ->where('ia.approval_item_id', $approvalItem->id)
                ->where('ia.approver_level', '>=', 1)
                ->whereIn('ia.approval_status', ['Approved', 'Rejected'])
                ->select('ia.*', 'u.name as approver_name', 'u.email as approver_email')
                ->orderBy('ia.actioned_at', 'desc')
                ->get()
                ->groupBy('approver_level')
                ->map(fn ($rows) => $rows->first());
            $actionsByLevel = DB::table('cb_approval_actions as action')
                ->leftJoin('josya_users as author', 'author.id', '=', 'action.actor_id')
                ->where('action.approval_item_id', $approvalItem->id)
                ->where(fn ($q) => $q->where('action.from_level', '>=', 1)->orWhere('action.comments', 'like', 'Direct final approval%')
                    ->orWhere(fn ($q) => $q->where('action.action', 'Forwarded')->where('action.from_level', 0)))
                ->orderBy('action.sequence_number', 'asc')
                ->get(['action.*', 'author.name as actor_name'])
                ->groupBy(fn ($action) => str_starts_with((string) $action->comments, 'Direct final approval') || (int) $action->from_level === 0
                    ? $action->to_level : $action->from_level);
            $wasDirectlyApproved = $approvalItem->status === 'Approved' && $actionsByLevel->flatten(1)
                ->contains(fn ($action) => str_starts_with((string) $action->comments, 'Direct final approval'));

            $canApprove = false;
            $canReject = false;
            $userApproverLevel = null;
            $availableRejectLevels = [];
            $waitingForPrevious = false;
            $waitingMessage = null;
            $timeline = [];

            foreach ($levels as $level) {
                $actor = $actors->get($level);
                $label = $this->returnApprovals->levelLabel($approvalItem, $level);
                $isEligible = in_array($currentUserId, $this->returnApprovals->eligibleUserIds($approvalItem, $level), true);

                if ($isEligible && $userApproverLevel === null) {
                    $userApproverLevel = $level;
                }

                if ($isOpen && $level === $currentLevel) {
                    $canApprove = $this->returnApprovals->actorRefusal($approvalItem, $level, $currentUserId) === null;
                    $blocked = $this->returnApprovals->blockedReason($approvalItem, $level);
                    if ($blocked !== null) {
                        $waitingForPrevious = true;
                        $waitingMessage = $blocked;
                    }
                } elseif ($isOpen && $level > $currentLevel && $isEligible && !$waitingForPrevious) {
                    $waitingForPrevious = true;
                    $waitingMessage = 'Waiting for Level ' . $currentLevel . ' (' . $this->returnApprovals->levelLabel($approvalItem, $currentLevel) . ') to approve before you can action.';
                }

                $actions = [];
                foreach ($actionsByLevel->get($level, collect()) as $action) {
                    $actions[] = [
                        'action' => $action->action,
                        'comments' => $action->comments ?? '',
                        'actor_name' => $action->actor_name,
                        'action_timestamp' => $action->action_timestamp,
                        'sequence_number' => $action->sequence_number,
                        'returned_to_level' => $action->returned_to_level ?? null
                    ];
                }

                $timeline[] = [
                    'level' => $level,
                    'approver_name' => $actor->approver_name ?? $label,
                    'assigned_to' => $label,
                    'approver_email' => $actor->approver_email ?? '',
                    'status' => $isOpen && $level === $currentLevel ? 'Pending' : ($actor->approval_status ?? ($wasDirectlyApproved ? 'Skipped' : 'Pending')),
                    'assigned_at' => $approvalItem->initiated_at,
                    'actioned_at' => $actor->actioned_at ?? null,
                    'actions' => $actions,
                    'is_current' => ($isOpen && $level === $currentLevel),
                    'is_user' => $isEligible
                ];
            }

            $directApproval = app(\App\Services\ReturnAccessService::class)->canApproveDirectly($currentUserId)
                && $returnSummary->return_type !== 'MASTERRETURN' && (int) $returnSummary->approved_status !== 1
                && (int) $returnSummary->paid_status !== 1 && (int) $returnSummary->voucher_generated !== 1;
            if ($directApproval) {
                $canApprove = true;
                $waitingForPrevious = false;
                $waitingMessage = null;
            }
            $canForward = false;
            if ($isOpen && $currentLevel === 1 && $this->returnApprovals->forwardRefusal($returnSummary) === null) {
                $propertyId = (int) DB::table('sys_pm_properties')->where('reference_number', $returnSummary->property_code)->value('id');
                $canForward = $propertyId && $this->returnApprovals->zoneRefusal($propertyId) === null && $this->canForwardMenu();
            }

            if ($canApprove && $currentLevel >= 2 && (!$directApproval || $this->returnApprovals->actorRefusal($approvalItem, $currentLevel, $currentUserId) === null)) {
                $canReject = true;
                for ($i = 1; $i < $currentLevel; $i++) {
                    $availableRejectLevels[] = [
                        'level' => $i,
                        'approver_name' => $actors->get($i)->approver_name ?? $this->returnApprovals->levelLabel($approvalItem, $i)
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'approval_item' => $approvalItem,
                    'timeline' => $timeline,
                    'correction_pending' => (bool) $returnSummary->paid_owner_correction_pending,
                    'payout' => number_format((float) $returnSummary->net_balance, 2),
                    'approved' => (int) $returnSummary->approved_status === 1,
                    'action_label' => $directApproval ? 'Approve directly' : $this->returnApprovals->actionLabel($currentLevel, $approvalItem),
                    'forward_label' => $canForward ? $this->returnApprovals->forwardLabel($approvalItem) : null,
                    'direct_approval' => $directApproval,
                    'can_forward' => (bool) $canForward,
                    'can_approve' => $canApprove,
                    'can_reject' => $canReject,
                    'available_reject_levels' => $availableRejectLevels,
                    'user_level' => $userApproverLevel,
                    'current_user_id' => $currentUserId,
                    'waiting_for_previous' => $waitingForPrevious,
                    'waiting_message' => $waitingMessage
                ]
            ]);
        } catch (ReturnApprovalException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error loading return approvals: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to load approval data'], 500);
        }
    }

    /**
     * Whether the signed-in user holds the Generate Returns menu, which is what lets a user forward a return to the manager.
     */
    protected function canForwardMenu(): bool {
        if (!app(\App\Services\ReturnAccessService::class)->canForward((int) auth()->id())) return false;
        $subModuleIds = DB::table('cb_sub_modules')->where('sub_module_url', '/returns/generate')->pluck('id');
        $roleIds = DB::table('cb_role_user')->where('user_id', auth()->id())->pluck('role_id');

        return $subModuleIds->isNotEmpty() && $roleIds->isNotEmpty()
            && DB::table('cb_sub_module_permissions')->whereIn('sub_module_id', $subModuleIds)->whereIn('role_id', $roleIds)->exists();
    }

    /**
     * Approve a return summary. Level by level, by whoever holds the level now; whoever generated the return, or checked
     * it at a lower level, cannot approve it. The last level of the workflow gives the final approval.
     */
    public function approveReturn($encryptedId, Request $request)
    {
        try {
            $id = decrypt($encryptedId);
            $returnSummary = ReturnSummary::findOrFail($id);

            $request->validate(['comments' => 'nullable|string|max:1000']);

            if (app(\App\Services\ReturnAccessService::class)->canApproveDirectly((int) auth()->id())) {
                app(\App\Services\DirectReturnApprovalService::class)->approve((int) $id, (int) auth()->id(), $request->input('comments'), $request->ip());
                return response()->json(['success' => true, 'message' => 'Return approved directly (Final Approval).']);
            }

            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'return_summary')
                ->where('item_id', $returnSummary->id)
                ->first();

            if (!$approvalItem) {
                return response()->json(['success' => false, 'message' => 'No approval workflow found'], 404);
            }

            if (!in_array($approvalItem->status, ['Pending', 'InProgress'])) {
                return response()->json(['success' => false, 'message' => 'This return has already been processed'], 400);
            }

            $level = $this->returnApprovals->effectiveLevel($approvalItem);
            $refusal = $this->returnApprovals->actorRefusal($approvalItem, $level, (int) auth()->id());

            if ($refusal !== null) {
                return response()->json(['success' => false, 'message' => $refusal], 403);
            }

            DB::beginTransaction();
            try {
                // Serialise normal and direct approval of the same return, then recheck the current state.
                $returnSummary = ReturnSummary::whereKey($id)->lockForUpdate()->firstOrFail();
                $approvalItem = DB::table('cb_approval_items')->where('id', $approvalItem->id)->lockForUpdate()->first();
                if (!in_array($approvalItem->status, ['Pending', 'InProgress']) || (int) $returnSummary->approved_status === 1 || (int) $returnSummary->paid_status === 1) {
                    throw new ReturnApprovalException('This return has already been processed.');
                }
                $level = $this->returnApprovals->effectiveLevel($approvalItem);
                if ($refusal = $this->returnApprovals->actorRefusal($approvalItem, $level, (int) auth()->id())) throw new ReturnApprovalException($refusal);
                $actorRowId = $this->returnApprovals->recordActor((int) $approvalItem->id, $level, (int) auth()->id(), 'Approved');

                $actionId = DB::table('cb_approval_actions')->insertGetId([
                    'item_approver_id' => $actorRowId,
                    'approval_item_id' => $approvalItem->id,
                    'actor_id' => auth()->id(),
                    'from_level' => $level,
                    'to_level' => min($level + 1, $this->returnApprovals->totalLevels($approvalItem)),
                    'action' => 'Approved',
                    'comments' => $request->comments,
                    'action_timestamp' => now(),
                    'ip_address' => request()->ip(),
                    'sequence_number' => DB::table('cb_approval_actions')
                        ->where('approval_item_id', $approvalItem->id)->max('sequence_number') + 1,
                    'is_current' => 1,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // The last level of the returns approval workflow, as it is now, is the final approval
                $totalLevels = $this->returnApprovals->totalLevels($approvalItem);
                $isFinal = $level >= $totalLevels;

                if ($isFinal) {
                    DB::table('cb_approval_items')->where('id', $approvalItem->id)
                        ->update([
                            'status' => 'Approved',
                            'current_level' => $level,
                            'total_levels' => $totalLevels,
                            'approved_by' => auth()->id(),
                            'approved_at' => now(),
                            'updated_at' => now()
                        ]);

                    DB::table('cb_returns_summary')->where('id', $returnSummary->id)
                        ->update([
                            'approved_status' => 1,
                            'approved_by' => auth()->user()->name,
                            'approved_date' => now()
                        ]);

                    // Post the return to the client's ledger and the GL; refuses (and rolls back) when it cannot be posted.
                    // The payment voucher is made from Payments > Payment Vouchers once the return is approved.
                    $this->returnPosting->postApproval($returnSummary->fresh(), (int) auth()->id());

                    // The last property return of a merged return to be approved makes the merged return payable
                    $this->returnPosting->finaliseMasterIfReady($returnSummary->fresh(), (int) auth()->id());

                    $message = 'Return approved successfully (Final Approval).';
                } else {
                    // Refuses (and rolls back) when nobody can act at the next level, e.g. a zone with no manager login
                    $this->returnApprovals->assertSomeoneCanAct($approvalItem, $level + 1);

                    DB::table('cb_approval_items')->where('id', $approvalItem->id)
                        ->update(['current_level' => $level + 1, 'total_levels' => $totalLevels, 'status' => 'InProgress', 'updated_at' => now()]);

                    // Mark return summary as InProgress (2); the person who checked it is saved on the return
                    DB::table('cb_returns_summary')->where('id', $returnSummary->id)
                        ->update(['approved_status' => 2, 'checked_by' => auth()->user()->name]);

                    $message = 'Return verified. Moved to Level ' . ($level + 1) . ' for approval.';
                }

                app(ReturnApprovalInbox::class)->transition($approvalItem, $actionId, $isFinal ? null : $level + 1, (int) auth()->id());
                DB::commit();
                return response()->json(['success' => true, 'message' => $message]);
            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (ReturnApprovalException | ClientAccountException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error approving return: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to approve return'], 500);
        }
    }

    /**
     * Reject a return summary: send it back to a lower level. Only level 2 and above can, by whoever holds the level now.
     */
    public function rejectReturn($encryptedId, Request $request)
    {
        try {
            $id = decrypt($encryptedId);
            $returnSummary = ReturnSummary::findOrFail($id);

            $request->validate([
                'reason' => 'required|string|max:1000',
                'return_to_level' => 'required|integer|min:1'
            ]);

            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'return_summary')
                ->where('item_id', $returnSummary->id)
                ->first();

            if (!$approvalItem) {
                return response()->json(['success' => false, 'message' => 'No approval workflow found'], 404);
            }

            if (!in_array($approvalItem->status, ['Pending', 'InProgress'])) {
                return response()->json(['success' => false, 'message' => 'This return has already been processed'], 400);
            }

            $level = $this->returnApprovals->effectiveLevel($approvalItem);
            $refusal = $this->returnApprovals->actorRefusal($approvalItem, $level, (int) auth()->id());

            if ($refusal !== null) {
                return response()->json(['success' => false, 'message' => $refusal], 403);
            }

            if ($level < 2) {
                return response()->json(['success' => false, 'message' => 'Only level 2 and above can reject'], 403);
            }

            if ($request->return_to_level >= $level) {
                return response()->json(['success' => false, 'message' => 'Can only return to a lower level'], 400);
            }

            DB::beginTransaction();
            try {
                $returnSummary = ReturnSummary::whereKey($id)->lockForUpdate()->firstOrFail();
                $approvalItem = DB::table('cb_approval_items')->where('id', $approvalItem->id)->lockForUpdate()->first();
                if (!in_array($approvalItem->status, ['Pending', 'InProgress']) || (int) $returnSummary->approved_status === 1 || (int) $returnSummary->paid_status === 1) throw new ReturnApprovalException('This return has already been processed.');
                $level = $this->returnApprovals->effectiveLevel($approvalItem);
                if ($refusal = $this->returnApprovals->actorRefusal($approvalItem, $level, (int) auth()->id())) throw new ReturnApprovalException($refusal);
                if ((int) $request->return_to_level >= $level) throw new ReturnApprovalException('Can only return to a lower level.');
                $returnToApproverId = DB::table('cb_item_approvers')
                    ->where('approval_item_id', $approvalItem->id)
                    ->where('approver_level', $request->return_to_level)
                    ->orderByDesc('actioned_at')
                    ->value('approver_id');

                // The levels from the one it goes back to are open again; the person who sent it back is saved as Rejected
                $this->returnApprovals->reopenFrom((int) $approvalItem->id, (int) $request->return_to_level);
                $actorRowId = $this->returnApprovals->recordActor((int) $approvalItem->id, $level, (int) auth()->id(), 'Rejected');

                $actionId = DB::table('cb_approval_actions')->insertGetId([
                    'item_approver_id' => $actorRowId,
                    'approval_item_id' => $approvalItem->id,
                    'actor_id' => auth()->id(),
                    'from_level' => $level,
                    'to_level' => $request->return_to_level,
                    'action' => 'Returned',
                    'returned_to_approver_id' => $returnToApproverId,
                    'returned_to_level' => $request->return_to_level,
                    'comments' => $request->reason,
                    'action_timestamp' => now(),
                    'ip_address' => request()->ip(),
                    'sequence_number' => DB::table('cb_approval_actions')
                        ->where('approval_item_id', $approvalItem->id)->max('sequence_number') + 1,
                    'is_current' => 1,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                DB::table('cb_approval_items')->where('id', $approvalItem->id)
                    ->update(['status' => 'InProgress', 'current_level' => $request->return_to_level, 'updated_at' => now()]);

                app(ReturnApprovalInbox::class)->transition($approvalItem, $actionId, (int) $request->return_to_level, (int) auth()->id(), returned: true);
                DB::commit();
                return response()->json(['success' => true, 'message' => 'Return sent back to Level ' . $request->return_to_level . ' for revision']);
            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (ReturnApprovalException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error rejecting return: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to reject return'], 500);
        }
    }

    /**
     * Add a comment to return approval. Allowed to whoever holds the current level, and to anyone who already acted on
     * the return, including the person who generated it.
     */
    public function addReturnApprovalComment($encryptedId, Request $request)
    {
        try {
            $id = decrypt($encryptedId);
            $returnSummary = ReturnSummary::findOrFail($id);

            $request->validate(['comment' => 'required|string|max:1000']);

            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'return_summary')
                ->where('item_id', $returnSummary->id)
                ->first();

            if (!$approvalItem) {
                return response()->json(['success' => false, 'message' => 'No approval workflow found'], 404);
            }

            $userId = (int) auth()->id();
            $level = $this->returnApprovals->effectiveLevel($approvalItem);
            $existing = DB::table('cb_item_approvers')
                ->where('approval_item_id', $approvalItem->id)
                ->where('approver_id', $userId)
                ->orderBy('approver_level')
                ->first();

            if ($existing) {
                $itemApproverId = (int) $existing->id;
                $fromLevel = (int) $existing->approver_level >= 1 ? (int) $existing->approver_level : $level;
            } elseif (in_array($userId, $this->returnApprovals->eligibleUserIds($approvalItem, $level), true)) {
                $itemApproverId = $this->returnApprovals->recordActor((int) $approvalItem->id, $level, $userId, 'Pending');
                $fromLevel = $level;
            } else {
                return response()->json(['success' => false, 'message' => 'You are not an approver for this return'], 403);
            }

            DB::table('cb_approval_actions')->insert([
                'item_approver_id' => $itemApproverId,
                'approval_item_id' => $approvalItem->id,
                'actor_id' => auth()->id(),
                'from_level' => $fromLevel,
                'to_level' => null,
                'action' => 'Commented',
                'comments' => $request->comment,
                'action_timestamp' => now(),
                'ip_address' => request()->ip(),
                'sequence_number' => DB::table('cb_approval_actions')
                    ->where('approval_item_id', $approvalItem->id)->max('sequence_number') + 1,
                'is_current' => 1,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Comment added successfully',
                'data' => [
                    'comment' => $request->comment,
                    'user_name' => auth()->user()->name,
                    'timestamp' => now()->format('d M Y, H:i')
                ]
            ]);
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error adding return approval comment: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to add comment'], 500);
        }
    }

    /**
     * Reject a batch
     */
    public function rejectBatch($encryptedId, Request $request)
    {
        try {
            $id = decrypt($encryptedId);
            $batch = ClientReturnsBatch::findOrFail($id);

            $request->validate([
                'reason' => 'required|string|max:1000',
                'return_to_level' => 'required|integer|min:1'
            ]);

            // Get approval item
            $approvalItem = DB::table('cb_approval_items')
                ->where('item_type', 'returns')
                ->where('item_id', $batch->id)
                ->first();

            if (!$approvalItem) {
                return response()->json([
                    'success' => false,
                    'message' => 'No approval workflow found'
                ], 404);
            }

            // Check if overall status is Pending or InProgress
            if (!in_array($approvalItem->status, ['Pending', 'InProgress'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'This batch has already been processed'
                ], 400);
            }

            // Get user's item_approver record
            $itemApprover = DB::table('cb_item_approvers')
                ->where('approval_item_id', $approvalItem->id)
                ->where('approver_id', auth()->id())
                ->where('approver_level', $approvalItem->current_level)
                ->first();

            if (!$itemApprover) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to reject at this level'
                ], 403);
            }

            // Validate user is level 2 or higher
            if ($itemApprover->approver_level < 2) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only level 2 and above can reject'
                ], 403);
            }

            // Validate return_to_level is below current level
            if ($request->return_to_level >= $itemApprover->approver_level) {
                return response()->json([
                    'success' => false,
                    'message' => 'Can only return to a lower level'
                ], 400);
            }

            DB::beginTransaction();

            try {
                // Update item approver status to Rejected
                DB::table('cb_item_approvers')
                    ->where('id', $itemApprover->id)
                    ->update([
                        'approval_status' => 'Rejected',
                        'actioned_at' => now(),
                        'updated_at' => now()
                    ]);

                // Get the approver being returned to
                $returnToApprover = DB::table('cb_item_approvers')
                    ->where('approval_item_id', $approvalItem->id)
                    ->where('approver_level', $request->return_to_level)
                    ->first();

                if ($returnToApprover) {
                    // Reset the returned-to approver status to Pending
                    DB::table('cb_item_approvers')
                        ->where('id', $returnToApprover->id)
                        ->update([
                            'approval_status' => 'Pending',
                            'actioned_at' => null,
                            'updated_at' => now()
                        ]);
                }

                // Insert rejection action
                DB::table('cb_approval_actions')->insert([
                    'item_approver_id' => $itemApprover->id,
                    'approval_item_id' => $approvalItem->id,
                    'actor_id' => auth()->id(),
                    'from_level' => $itemApprover->approver_level,
                    'to_level' => $request->return_to_level,
                    'action' => 'Returned',
                    'returned_to_approver_id' => $returnToApprover ? $returnToApprover->approver_id : null,
                    'returned_to_level' => $request->return_to_level,
                    'comments' => $request->reason,
                    'action_timestamp' => now(),
                    'ip_address' => request()->ip(),
                    'sequence_number' => DB::table('cb_approval_actions')
                        ->where('approval_item_id', $approvalItem->id)
                        ->max('sequence_number') + 1,
                    'is_current' => 1,
                    'created_at' => now(),
                    'updated_at' => now()
                ]);

                // Update approval item to return to specified level
                DB::table('cb_approval_items')
                    ->where('id', $approvalItem->id)
                    ->update([
                        'status' => 'InProgress',
                        'current_level' => $request->return_to_level,
                        'updated_at' => now()
                    ]);

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Batch returned to Level ' . $request->return_to_level . ' for revision'
                ]);
            } catch (Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (Exception $e) {
            ErrorDispatcher::dispatch($e);
            Log::error('Error rejecting batch: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to reject batch'
            ], 500);
        }
    }
}
