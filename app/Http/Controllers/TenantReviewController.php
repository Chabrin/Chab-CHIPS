<?php

namespace App\Http\Controllers;

use App\Models\TenantReview;
use App\Services\TenantReviewService;
use App\Services\TenantExitWorkflow;
use App\Services\TenantReviewWorkflowService;
use App\Services\TenantReviewAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantReviewController extends Controller
{
    public function __construct(private TenantReviewService $reviews, private TenantReviewWorkflowService $workflows) {}

    public function index(Request $request)
    {
        $user = $request->user();
        abort_if($user->block, 403);
        abort_unless(TenantReviewAccess::allows($user, 'view_tenant_onboarding'), 403);
        $this->workflows->current();
        // Review access is determined by the workflow below, independently of property assignments.
        $query = TenantReview::with(['tenant', 'lease.property' => fn ($property) => $property->withoutGlobalScopes(), 'lease.unit', 'workflowVersion'])->orderByDesc('id');
        if (!$this->reviews->accounts($user) && !$this->reviews->directorApprovalAccess($user)) {
            $roleVersions = $this->workflows->eligibleVersions($user, 'role');
            $zoneVersions = $this->workflows->eligibleVersions($user, 'zone_manager');
            $staffIds = DB::table('sys_user_staff_links')->where('user_id', $user->id)->pluck('staff_id');
            $query->where(function ($q) use ($user, $staffIds, $roleVersions, $zoneVersions) {
                $q->where('prepared_by', $user->id)->orWhereIn('workflow_version_id', $roleVersions)
                    ->orWhere(function ($scoped) use ($staffIds, $zoneVersions) {
                        $scoped->whereIn('workflow_version_id', $zoneVersions)
                            ->whereHas('lease', fn ($lease) => $lease->whereIn('property_id',
                                DB::table('sys_pm_properties as p')->join('sys_set_zones as z', 'z.id', '=', 'p.zone_id')
                                    ->whereIn('z.zone_manager_id', $staffIds)->select('p.id')));
                    });
            });
        }
        $accountsOnly = $request->routeIs('tenant-reviews.reconciliation') || $request->boolean('accounts');
        if ($accountsOnly) {
            abort_unless($this->reviews->canReconcile($user), 403);
            $query->where('accounts_pending', true);
        }
        $items = $query->paginate(25)->withQueryString();
        return view('property.tenant-reviews.index', compact('items', 'accountsOnly'));
    }

    public function show(Request $request, TenantReview $review)
    {
        abort_unless($this->reviews->canView($review, $request->user()), 403);
        // Authorized reviewers need the recorded property even when it is outside their portfolio or inactive.
        $review->load(['tenant.documents', 'tenant.tenantBankDetails.bank', 'tenant.tenantNextOfKin', 'lease.property' => fn ($property) => $property->withoutGlobalScopes(), 'lease.unit', 'workflowVersion', 'events.actor']);
        $invoices = \App\Models\DebtorInvoice::where('lease_id', $review->lease_id)->get();
        $inspections = \App\Models\MoveInInspection::where('tenant_id', $review->tenant_id)->get();
        $canAct = $this->reviews->reviewer($review, $request->user());
        $canDirectApprove = $this->reviews->canDirectApprove($review, $request->user());
        $canAccounts = $review->accounts_pending && $this->reviews->canReconcile($request->user());
        $canCorrect = $review->stage === 'correction' && (int) $review->prepared_by === (int) $request->user()->id
            && TenantReviewAccess::permissionGranted($request->user(), 'update_tenants');
        return view('property.tenant-reviews.show', compact('review', 'canAct', 'canDirectApprove', 'canAccounts', 'canCorrect', 'invoices', 'inspections'));
    }

    public function decide(Request $request, TenantReview $review)
    {
        $data = $request->validate(['revision' => 'required|integer', 'stage' => 'required|string',
            'action' => 'required|in:approve,return,reject,direct_approve', 'reason' => 'required_if:action,direct_approve|nullable|string|max:2000']);
        $this->reviews->decide($review, $request->user(), $data['revision'], $data['stage'], $data['action'], $data['reason'] ?? null);
        return back()->with('success', 'Decision recorded.');
    }

    public function resubmit(Request $request, TenantReview $review)
    {
        $data = $request->validate(['revision' => 'required|integer']);
        DB::transaction(function () use ($request, $review, $data) {
            $locked = $this->reviews->lockForCorrection($review->tenant_id, $request->user());
            abort_unless($locked && $locked->revision === (int) $data['revision'], 409);
            $this->reviews->resubmit($locked, $request->user());
        });
        return back()->with('success', 'Signed and sent to '.$review->steps()[1]['label'].'.');
    }

    public function reconcile(Request $request, TenantReview $review)
    {
        abort_unless($this->reviews->canReconcile($request->user()), 403);
        $data = $request->validate(['reason' => 'required|string|max:2000', 'revision' => 'required|integer']);
        DB::transaction(function () use ($review, $request, $data) {
            $review = TenantReview::lockForUpdate()->findOrFail($review->id);
            abort_unless($review->accounts_pending && $review->revision === (int) $data['revision'], 409);
            $review->events()->create(['revision' => $review->revision, 'actor_id' => $request->user()->id,
                'stage' => 'accounts', 'action' => 'reconciled', 'reason' => $data['reason'], 'created_at' => now()]);
            $review->update(['accounts_pending' => false]);
        });
        return back()->with('success', 'Accounts reconciliation recorded.');
    }

    public function setup(Request $request)
    {
        $canManageWorkflows = $this->workflows->canManage($request->user());
        abort_unless($canManageWorkflows || app(\App\Services\TenantExitReviewService::class)->canViewSetup($request->user()), 403);
        $exit = app(TenantExitWorkflow::class);
        $extra = ['exitVersion' => $exit->published() ?? $exit->defaults(), 'exitInstalled' => $exit->installed()];
        if ($canManageWorkflows) {
            $extra['exitRoles'] = DB::table('cb_roles')->whereIn('id', $exit->roleIds())->orderBy('display_name')->get()
                ->reject(fn ($role) => app(\App\Services\UnitChangeWorkflow::class)->label($role) === 'Field Officer');
            $extra['exitAccounts'] = $exit->accounts();
            $extra['exitHistory'] = $exit->installed() ? DB::table(TenantExitWorkflow::TABLE.' as v')
                ->leftJoin('josya_users as u','v.author_id','=','u.id')->latest('v.version')->get(['v.*','u.name']) : collect();
            $extra['unitReviewers'] = DB::table('josya_users as u')->join('cb_role_user as r','r.user_id','=','u.id')
                ->where('u.block',false)->orderBy('u.name')->get(['u.id','u.name','r.role_id']);
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('unit_change_versions')) {
            $workflow = app(\App\Services\UnitChangeWorkflow::class);
            $extra['unitVersions'] = [];
            foreach (array_keys(\App\Models\UnitChange::LABELS) as $kind) {
                $extra['unitVersions'][$kind] = $workflow->current($kind);
            }
            if ($canManageWorkflows) {
                $extra['unitHistory'] = DB::table('unit_change_versions as v')->leftJoin('josya_users as u','v.author_id','=','u.id')
                    ->latest('v.id')->get(['v.*','u.name']);
            }
        }
        if (!$canManageWorkflows) {
            return view('property.tenant-reviews.setup', $extra + compact('canManageWorkflows'));
        }

        $version = $this->workflows->current();
        $roles = DB::table('cb_roles')->orderBy('display_name')->get(['id', 'name', 'display_name']);
        $history = \App\Models\TenantReviewWorkflowVersion::with('author')->orderByDesc('number')->get();
        $returnSetup = app(\App\Services\ReturnApprovalSetupService::class);
        $returnVersion = $returnSetup->available() ? $returnSetup->current() : null;
        $returnHistory = $returnVersion ? \App\Models\ReturnApprovalWorkflowVersion::with('author')->orderByDesc('number')->get() : collect();
        return view('property.tenant-reviews.setup', $extra + compact('version', 'roles', 'history', 'returnVersion', 'returnHistory',
            'canManageWorkflows'));
    }

    public function publishExit(Request $request, TenantExitWorkflow $workflow)
    {
        abort_unless($this->workflows->canManage($request->user()), 403);
        $data = $request->validate(['version' => 'required|integer', 'steps' => 'required|array|min:1|max:'.TenantExitWorkflow::MAX_STEPS,
            'steps.*.role_id' => 'required|integer', 'steps.*.user_id' => 'nullable|integer', 'accountant_id' => 'nullable|integer']);
        $version = $workflow->publish($request->user(), $data);

        return redirect()->route('tenant-reviews.setup')->with('success', "Tenant Exit approval version $version published.");
    }

    public function publish(Request $request)
    {
        abort_unless($this->workflows->canManage($request->user()), 403);
        $data = $request->validate(['version' => 'required|integer', 'steps' => 'required|array|min:1|max:11',
            'steps.*.role_id' => 'required|integer']);
        $version = $this->workflows->publish(array_column($data['steps'], 'role_id'), $data['version'], $request->user());
        return back()->with('success', 'Tenant approval version '.$version->number.' published.');
    }
}
