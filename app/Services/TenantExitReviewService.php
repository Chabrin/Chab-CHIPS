<?php

namespace App\Services;

use App\Models\LeaseAgreement;
use App\Models\Notification;
use App\Models\Property;
use App\Models\TenantExit;
use App\Models\TenantExitReview;
use App\Models\TenantHistory;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TenantExitReviewService
{
    public const ASSISTANT_AUDITORS = ['assistant_internal_auditor', 'assistant_auditor', 'Assistant Internal Auditor', 'Assistant Auditor'];
    public const ACCOUNTS_ROLES = ['accounts', 'accountant', 'Accounts', 'Accountant'];
    public const PREPARATION_SUPPORT_ROLES = ['senior_field_officer', 'Senior Field Officer', 'property_manager', 'Property Manager'];

    public const ACCOUNTS_OUTCOMES = [
        'adjusted' => 'Charges adjusted or posted',
        'retained' => 'Existing charges confirmed',
        'none_due' => 'No rent or service charges due',
    ];

    public function canReconcile(User $user): bool
    {
        return $this->isDirector($user)
            || (!$user->block && $this->hasRole($user, self::ACCOUNTS_ROLES)
                && TenantReviewAccess::permissionGranted($user, TenantExitReview::ACCOUNTS_PERMISSION));
    }

    public function canCloseReview(TenantExitReview $review, User $user): bool
    {
        if ($this->isDirector($user)) {
            return true;
        }
        $accountant = $review->workflow['accountant_id'] ?? null;
        return (!$accountant || $accountant == $user->id) && $this->canReconcile($user);
    }

    public function isDirector(User $user): bool
    {
        return !$user->block && $this->hasRole($user, ['directors', 'Directors']);
    }

    public function canPrepare(TenantExit $exit, User $user): bool
    {
        return $this->canPrepareProperty($exit->property_id, $user);
    }

    public function canEditPreparation(int $propertyId, User $user): bool
    {
        return $this->canPrepareProperty($propertyId, $user)
            || (!$user->block && $this->hasRole($user, self::PREPARATION_SUPPORT_ROLES));
    }

    private function canPrepareProperty(int $propertyId, User $user): bool
    {
        return $this->isDirector($user)
            || (!$user->block && $this->hasRole($user, ['field_officer', 'Field Officer'])
                && $this->assignedStaff($user, DB::table('sys_pm_properties')->where('id', $propertyId)->value('field_officer_id')));
    }

    public function canViewAll(User $user): bool
    {
        return !$user->block && ($this->hasRole($user, ['internal_auditor', 'Internal Auditor', 'directors', 'Directors'])
            || $this->canReconcile($user));
    }

    public function canViewCase(TenantExit $exit, User $user): bool
    {
        if ($user->block) {
            return false;
        }
        if ($this->canPrepare($exit, $user) || $this->canViewAll($user)) {
            return true;
        }

        $review = Schema::hasTable('tenant_exit_reviews') ? $exit->vacancyReview : null;
        if ($review && $this->visibleTo($user)->whereKey($review->id)->exists()) {
            return true;
        }

        return (!$review || $this->canEditPreparation($exit->property_id, $user))
            && Property::withoutGlobalScope('status_active')->whereKey($exit->property_id)->exists();
    }

    public function canReviewLegacySettlement(User $user): bool
    {
        return $this->canReconcile($user) || (!$user->block
            && TenantReviewAccess::allows($user, 'update_tenant_exit_settlements', '/property/confirmations'));
    }

    public function canApproveOwnSettlement(User $user, ?TenantExitReview $review): bool
    {
        return $this->isDirector($user) && ($review !== null || app()->environment('local', 'testing'));
    }

    public function canViewSetup(User $user): bool
    {
        if ($user->block) {
            return false;
        }

        $role = (int) DB::table('cb_role_user')->where('user_id', $user->id)->value('role_id');

        return TenantReviewAccess::roleHasPage($role, TenantReviewAccess::SETUP)
            && TenantReviewAccess::roleHasPage($role, TenantExitReview::PAGE);
    }

    public function visibleTo(User $user)
    {
        abort_if($user->block, 403);
        $query = TenantExitReview::query();
        if ($this->canViewAll($user)) {
            return $query;
        }

        $staff = DB::table('sys_user_staff_links')->where('user_id', $user->id)->pluck('staff_id');
        $fieldOfficer = $this->hasRole($user, ['field_officer', 'Field Officer']);
        $zoneManager = $this->hasRole($user, ['zone_manager', 'Zone Manager']);
        $workflow = app(TenantExitWorkflow::class);
        $roles = $workflow->installed() ? DB::table('cb_role_user')->where('user_id', $user->id)
            ->whereIn('role_id', $workflow->roleIds())->pluck('role_id')->all() : [];

        return $query->where(function ($visible) use ($user, $staff, $fieldOfficer, $zoneManager, $roles) {
            $visible->where('prepared_by', $user->id);
            if ($roles) {
                $visible->orWhereIn('id', DB::table('tenant_exit_review_events')->where('actor_id', $user->id)
                    ->whereIn('action', ['approved', 'returned'])->select('review_id'));
                // Scope at the database before pagination. Zone managers use the property assignment below.
                for ($i = 0; $i < TenantExitWorkflow::MAX_STEPS; $i++) {
                    $visible->orWhere(function ($step) use ($i, $roles, $user) {
                        $path = "workflow->steps[{$i}]";
                        $step->where('stage', 'review_'.$i)->whereIn($path.'->role_id', $roles)
                            ->where($path.'->label', '!=', 'Zone Manager')
                            ->where(fn ($person) => $person->whereNull($path.'->user_id')
                                ->orWhere($path.'->user_id', $user->id));
                    });
                }
            }
            if ($fieldOfficer) {
                $visible->orWhereHas('exit', fn ($exit) => $exit->whereIn('property_id',
                    DB::table('sys_pm_properties')->whereIn('field_officer_id', $staff)->select('id')));
            }
            if ($zoneManager) {
                $visible->orWhereHas('exit', fn ($exit) => $exit->whereIn('property_id',
                    DB::table('sys_pm_properties as p')->join('sys_set_zones as z', 'z.id', '=', 'p.zone_id')
                        ->whereIn('z.zone_manager_id', $staff)->select('p.id')));
            }
        });
    }

    public function canDecide(TenantExitReview $review, User $user): bool
    {
        if ($user->block || (int) $review->prepared_by === (int) $user->id) {
            return false;
        }
        if ($step = $review->vacancyStep()) {
            return app(TenantExitWorkflow::class)->eligible($step,$review->exit->property_id)->contains($user->id)
                && !$this->previousApprovers($review)->contains($user->id);
        }
        if ($review->stage === TenantExitReview::ZONE_MANAGER) {
            return $this->hasRole($user, ['zone_manager', 'Zone Manager'])
                && $this->assignedStaff($user, $this->zoneManager($review->exit->property_id));
        }
        return $review->stage === TenantExitReview::AUDITOR
            && $this->hasRole($user, ['internal_auditor', 'Internal Auditor'])
            && !DB::table('tenant_exit_review_events')->where('review_id', $review->id)->where('revision', $review->revision)
                ->where('actor_id', $user->id)->where('action', 'approved')->exists();
    }

    private function previousApprovers(TenantExitReview $review)
    {
        return DB::table('tenant_exit_review_events')->where('review_id',$review->id)
            ->where('revision',$review->revision)->where('action','approved')->pluck('actor_id');
    }

    public function submit(array $data, User $user): TenantExitReview
    {
        abort_unless(Schema::hasTable('tenant_exit_reviews'), 503, 'Tenant Exit Approvals must be installed first.');
        return DB::transaction(function () use ($data, $user) {
            $exit = TenantExit::where('tenant_id', $data['tenant_id'])->lockForUpdate()->findOrFail($data['exit_id']);
            $direct = ($data['action'] ?? 'submit') === 'direct_approve';
            abort_unless($direct ? $this->isDirector($user) : $this->canPrepare($exit, $user), 403, 'The assigned Field Officer or a Director must confirm this vacancy.');
            if ($direct) {
                $this->requireDirectorReason($data['director_reason'] ?? null);
            }
            abort_if($exit->process_1_completed_at || (int) $exit->current_status_id !== 1, 409, 'This unit has already passed vacancy approval.');

            $review = TenantExitReview::where('exit_id', $exit->id)->lockForUpdate()->first();
            if ($review && $review->stage !== TenantExitReview::RETURNED) {
                if ($direct) {
                    $this->approveDirectly($exit, $review, $user, $data['director_reason']);
                }
                return $review;
            }
            $lease = $this->activeLease($exit)->lockForUpdate()->first();
            $date = CarbonImmutable::parse($data['actual_exit_date']);
            if (!$lease || ($lease->date_start && $date->lt($lease->date_start->startOfDay()))) {
                throw ValidationException::withMessages(['actual_exit_date' => 'Check the active lease and enter a move-out date on or after it began.']);
            }
            abort_if($review && (int) $review->lease_id !== (int) $lease->id, 409, 'The lease changed. Review the tenant assignment before continuing.');

            // A returned review keeps its original assignment, including the legacy null version.
            $workflow = $review ? $review->workflow : app(TenantExitWorkflow::class)->published();
            if (!$direct) {
                if ($workflow) {
                    app(TenantExitWorkflow::class)->checkSequence($workflow['steps'], $exit->property_id, [$user->id]);
                } else {
                    $this->checkAssignedReviewers($exit, $user);
                }
            }

            $review ??= new TenantExitReview(['exit_id' => $exit->id, 'lease_id' => $lease->id, 'revision' => 0]);
            if ($workflow) {
                $review->workflow = $workflow;
            }
            $holdFrom = $date->startOfMonth()->toDateString();
            if ($review->billing_hold_from) {
                $holdFrom = min($holdFrom, $review->billing_hold_from->toDateString());
            }
            $review->fill([
                'prepared_by' => $user->id,
                'stage' => $workflow ? 'review_0' : TenantExitReview::ZONE_MANAGER,
                'revision' => $review->revision + 1,
                'vacated_on' => $date->toDateString(),
                'billing_hold_from' => $holdFrom,
                'keys_returned' => $data['keys_returned'],
                'evidence' => $data['evidence'],
                'accounts_resolved_at' => null,
            ])->save();
            $exit->update(['actual_exit_date' => $date->toDateString(), 'updated_by' => $user->id]);
            $this->log($review, $user, $direct ? 'director' : 'field_officer', 'submitted', $data['evidence'], [
                'vacated_on' => $date->toDateString(), 'keys_returned' => $data['keys_returned'], 'workflow_version' => $workflow['version'] ?? 1,
            ]);
            if ($direct) {
                $this->approveDirectly($exit, $review, $user, $data['director_reason']);
            }
            return $review;
        });
    }

    public function decide(TenantExitReview $review, User $user, array $data): void
    {
        DB::transaction(function () use ($review, $user, $data) {
            $exit = TenantExit::lockForUpdate()->findOrFail($review->exit_id);
            $review = TenantExitReview::lockForUpdate()->findOrFail($review->id);
            $review->setRelation('exit', $exit);
            abort_unless($review->revision === (int) $data['revision'] && $review->stage === $data['stage'], 409, 'The review has changed. Refresh to see the latest status.');
            if ($data['action'] === 'direct_approve') {
                abort_unless($this->isDirector($user) && ($review->vacancyStep() || in_array($review->stage, [TenantExitReview::ZONE_MANAGER, TenantExitReview::AUDITOR], true)), 403);
                $this->requireDirectorReason($data['notes'] ?? null);
                $this->approveDirectly($exit, $review, $user, $data['notes']);
                return;
            }
            abort_unless($this->canDecide($review, $user), 403);
            $stage = $review->stage;
            $details = $review->vacancyStep();

            if ($data['action'] === 'return') {
                $review->update(['stage' => TenantExitReview::RETURNED, 'accounts_resolved_at' => null]);
                $this->log($review, $user, $stage, 'returned', $data['notes'], $details);
                return;
            }

            $next = $review->nextVacancyStage();
            if (!$next) {
                $this->releaseVacancy($exit, $review, $user);
                $review->update(['stage' => TenantExitReview::APPROVED]);
            } else {
                if ($review->workflow) {
                    app(TenantExitWorkflow::class)->checkSequence(
                        array_slice($review->workflow['steps'], (int) substr($next,7)), $exit->property_id,
                        [...$this->previousApprovers($review),$review->prepared_by,$user->id]);
                }
                $review->update(['stage' => $next]);
            }
            $this->log($review, $user, $stage, 'approved', $data['notes'] ?? null, $details);
        });
    }

    /** Called inside the settlement transaction, after the account has closed successfully. */
    public function recordClosure(TenantExitReview $review, User $user, array $data, bool $director): void
    {
        $this->log($review, $user, 'accounts', $director ? 'director_closed' : 'account_closed', $data['notes'], [
            'outcome' => $data['outcome'], 'reference' => $data['reference'] ?? null,
        ]);
        $review->update(['accounts_resolved_at' => now()]);
    }

    public function recordSettlementReturn(TenantExitReview $review, User $user, string $notes): void
    {
        $this->log($review, $user, 'accounts', 'proposal_returned', $notes);
        $review->update(['accounts_resolved_at' => null]);
    }

    public function settlementBlock(TenantExit $exit): ?string
    {
        if (!$exit->process_1_completed_at) {
            return 'Complete vacancy approval before settling the deposit.';
        }
        return null;
    }

    private function approveDirectly(TenantExit $exit, TenantExitReview $review, User $user, string $reason): void
    {
        $this->releaseVacancy($exit, $review, $user);
        $this->log($review, $user, 'director', 'direct_approved', trim($reason), ['previous_stage' => $review->stage]);
        $review->update(['stage' => TenantExitReview::APPROVED]);
    }

    private function requireDirectorReason(?string $reason): void
    {
        if (!trim((string) $reason)) {
            throw ValidationException::withMessages(['director_reason' => 'Enter a reason for direct Director approval.']);
        }
    }

    private function checkAssignedReviewers(TenantExit $exit, User $user): void
    {
        $manager = $this->zoneManager($exit->property_id);
        if (!$manager || !$this->eligibleUsers(['zone_manager', 'Zone Manager'])->where('u.id', '!=', $user->id)
            ->whereIn('u.id', DB::table('sys_user_staff_links')->where('staff_id', $manager)->select('user_id'))->exists()) {
            throw ValidationException::withMessages(['approver' => 'This property needs an assigned Zone Manager with an active Zone Manager login.']);
        }
        if (!$this->eligibleUsers(['internal_auditor', 'Internal Auditor'])->where('u.id', '!=', $user->id)->exists()) {
            throw ValidationException::withMessages(['approver' => 'An active Internal Auditor login is needed for final approval.']);
        }
    }

    private function releaseVacancy(TenantExit $exit, TenantExitReview $review, User $user): void
    {
        $unit = Unit::withoutGlobalScopes()->where('property_id', $exit->property_id)->lockForUpdate()->findOrFail($exit->unit_id);
        $lease = $this->activeLease($exit)->lockForUpdate()->find($review->lease_id);
        abort_if($exit->process_1_completed_at || !$lease
            || $unit->activeLeaseAgreement()->where('sys_pm_lease_agreements.id', '!=', $review->lease_id)->exists(),
            409, 'The unit or lease changed. Review the assignment before approving this vacancy.');

        $date = $review->vacated_on->toDateString();
        $lease->update(['lease_status' => 'Vacating', 'current_status_id' => 2, 'date_end' => $date, 'open_ended' => false]);
        $unit->update(['occupancy_status_id' => 31]);
        $exit->update(['actual_exit_date' => $date, 'process_1_completed_at' => now(), 'updated_by' => $user->id]);
        app(TenantExitAccountService::class)->reconcileAdvanceInvoices($exit, $user);
        \App\Models\Client::withoutGlobalScopes()->whereKey($exit->tenant_id)
            ->where('property_id', $exit->property_id)->where('unit_id', $exit->unit_id)
            ->update(['unit_id' => null, 'property_id' => null]);
        TenantHistory::updateOrCreate(['exit_id' => $exit->id], [
            'tenant_id' => $exit->tenant_id, 'property_id' => $exit->property_id, 'unit_id' => $unit->id,
            'landlord_id' => $unit->client_id ?: DB::table('sys_pm_properties')->where('id', $exit->property_id)->value('client_id'),
            'lease_start_date' => $lease->date_start, 'exit_date' => $date,
            'duration_days' => $lease->date_start ? (int) $lease->date_start->startOfDay()->diffInDays($review->vacated_on) : null,
            'exit_reason' => $exit->exit_reason, 'recorded_by' => $user->id,
        ]);
    }

    private function activeLease(TenantExit $exit)
    {
        return LeaseAgreement::query()->billable()->where('tenant_id', $exit->tenant_id)
            ->where('property_id', $exit->property_id)->where('unit_id', $exit->unit_id);
    }

    private function zoneManager(int $propertyId): ?int
    {
        $staff = DB::table('sys_pm_properties as p')->join('sys_set_zones as z', 'z.id', '=', 'p.zone_id')
            ->where('p.id', $propertyId)->value('z.zone_manager_id');
        return $staff ? (int) $staff : null;
    }

    private function assignedStaff(User $user, ?int $staff): bool
    {
        return $staff && DB::table('sys_user_staff_links')->where('user_id', $user->id)->where('staff_id', $staff)->exists();
    }

    private function hasRole(User $user, array $roles): bool
    {
        return $this->eligibleUsers($roles)->where('u.id', $user->id)->exists();
    }

    private function eligibleUsers(array $roles)
    {
        return DB::table('josya_users as u')->join('cb_role_user as ru', 'ru.user_id', '=', 'u.id')
            ->join('cb_roles as r', 'r.id', '=', 'ru.role_id')->where('u.block', false)
            ->where(fn ($role) => $role->whereIn('r.name', $roles)->orWhereIn('r.display_name', $roles));
    }

    private function syncInbox(int $id): void
    {
        try {
            if (!Schema::hasColumn('notifications', 'assignment_key')) {
                return;
            }
            DB::transaction(function () use ($id) {
                $review = TenantExitReview::lockForUpdate()->findOrFail($id);
                $subject = 'tenant-exit:'.$id;
                $closed = $review->stage === TenantExitReview::APPROVED && $review->accounts_resolved_at;
                $roles = match ($review->stage) {
                    TenantExitReview::ZONE_MANAGER => ['zone_manager', 'Zone Manager'],
                    TenantExitReview::AUDITOR => ['internal_auditor', 'Internal Auditor'],
                    TenantExitReview::APPROVED => self::ACCOUNTS_ROLES,
                    default => [],
                };
                $ids = $closed || !$roles ? [$review->prepared_by] : $this->eligibleUsers($roles)->pluck('u.id');
                if ($step = $review->vacancyStep()) {
                    $ids = app(TenantExitWorkflow::class)->eligible($step, $review->exit->property_id);
                }
                $recipients = User::whereIn('id', $ids)->where('block', false)->get()
                    ->filter(fn ($user) => ($closed || match ($review->stage) {
                        TenantExitReview::RETURNED => $this->canPrepare($review->exit, $user),
                        TenantExitReview::APPROVED => $this->canCloseReview($review,$user),
                        default => $this->canDecide($review, $user),
                    }) && $this->visibleTo($user)->whereKey($id)->exists());
                $latest = DB::table('tenant_exit_review_events')->where('review_id', $id)->latest('id')->first();
                $event = $latest->id;
                $names = User::whereIn('id', [$latest->actor_id, $review->prepared_by])->pluck('name', 'id');
                $key = $subject.':'.$event;
                Notification::where('action_subject', $subject)->whereNotNull('assignment_key')
                    ->whereNull('resolved_at')->where(function ($query) use ($key, $recipients, $closed) {
                        $query->where('assignment_key', '!=', $key)
                            ->orWhereNotIn('notifiable_id', $closed ? [] : $recipients->modelKeys());
                    })->update(['resolved_at' => now(), 'read_at' => now()]);
                $label = $closed ? 'Account closed' : ($review->stage === TenantExitReview::APPROVED
                    ? 'Account closure required' : $review->stageLabel());
                foreach ($recipients as $user) {
                    Notification::firstOrCreate([
                        'action_subject' => $subject,
                        'assignment_key' => $closed ? null : $key,
                        'notifiable_id' => $user->id,
                        'notifiable_type' => User::class,
                    ], [
                        'type' => $closed ? 'TenantExitClosed' : 'TenantExitAssigned',
                        'title' => 'Tenant exit #'.$review->exit_id.' - '.$label,
                        'message' => 'Tenant exit review #'.$id.'. '.$label.'.',
                        'data' => [
                            'action_label' => 'Review tenant exit',
                            'stage' => $label,
                            'forwarded_by' => $names[$latest->actor_id] ?? null,
                            'initiated_by' => $names[$review->prepared_by] ?? null,
                        ],
                        'action_url' => route('tenant-exit-reviews.show', ['review' => $id], false),
                    ]);
                }
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function log(TenantExitReview $review, User $user, string $stage, string $action, ?string $notes, ?array $details = null): void
    {
        DB::afterCommit(fn () => $this->syncInbox($review->id));
        DB::table('tenant_exit_review_events')->insert([
            'review_id' => $review->id, 'revision' => $review->revision, 'actor_id' => $user->id,
            'stage' => $stage, 'action' => $action, 'notes' => $notes,
            'details' => $details === null ? null : json_encode($details, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
