<?php

namespace App\Http\Controllers;

use App\Models\DebtorInvoice;
use App\Models\TenantExit;
use App\Models\TenantExitReview;
use App\Models\TempGeneratedInvoice;
use App\Services\InvoiceBillingService;
use App\Services\TenantExitReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

class TenantExitReviewController extends Controller
{
    use \App\Traits\TenantExitSettlementCalculatorTrait;

    public function __construct(private TenantExitReviewService $reviews) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $canAccounts = $this->reviews->canReconcile($user);
        $settlementsOnly = $canAccounts && in_array($request->query('view'), ['settlements', 'accounts'], true);
        $visibleReviews = $this->reviews->visibleTo($user)->select('exit_id');
        $items = TenantExit::with(['tenant' => fn ($tenant) => $tenant->withAll(),
            'property' => fn ($property) => $property->withoutGlobalScopes(), 'unit', 'vacancyReview', 'settlement'])
            ->where(function ($exits) use ($visibleReviews, $canAccounts) {
                $exits->whereIn('id', $visibleReviews);
                if ($canAccounts) {
                    $exits->orWhere(fn ($legacy) => $legacy->whereDoesntHave('vacancyReview')->awaitingSettlementReview());
                }
            })
            ->when($settlementsOnly, fn ($exits) => $exits->awaitingSettlementReview()
                ->whereDoesntHave('vacancyReview', fn ($review) => $review->where('stage', '!=', TenantExitReview::APPROVED)))
            ->latest('updated_at')->paginate(25)->withQueryString();
        return view('property.tenants.exit.reviews', compact('items', 'settlementsOnly', 'canAccounts'));
    }

    public function show(Request $request, TenantExitReview $review)
    {
        abort_unless($this->reviews->visibleTo($request->user())->whereKey($review->id)->exists(), 403);

        return redirect()->route('tenant.exit.record', $review->exit_id);
    }

    public function record(Request $request, TenantExit $exit)
    {
        abort_unless($this->reviews->canViewCase($exit, $request->user()), 403);

        return view('property.tenants.exit.index', [
            'tenant' => null, 'caseTenant' => Crypt::encrypt((int) $exit->tenant_id), 'caseExitId' => $exit->id,
            'isDirector' => $this->reviews->isDirector($request->user()),
        ]);
    }

    public function actions(Request $request, TenantExit $exit)
    {
        $user = $request->user();
        abort_unless($this->reviews->canViewCase($exit, $user), 403);

        $review = Schema::hasTable('tenant_exit_reviews') ? $exit->vacancyReview : null;
        $review?->setRelation('exit', $exit)->load('preparer');
        $events = $review ? DB::table('tenant_exit_review_events as e')->leftJoin('josya_users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.review_id', $review->id)->orderBy('e.id')
            ->get(['e.stage', 'e.action', 'e.notes', 'e.details', 'e.created_at', 'u.name']) : collect();
        $canAccounts = $this->reviews->canReconcile($user);
        $invoices = collect();
        $stagedRent = collect();
        if ($review && $canAccounts) {
            $invoices = DebtorInvoice::query()->select('sys_pm_debtors_invoices.*', 'i.item_name')
                ->leftJoin('sys_set_invoiceable_items as i', 'i.id', '=', 'sys_pm_debtors_invoices.item_type_id')
                ->where('sys_pm_debtors_invoices.lease_id', $review->lease_id)
                ->where(fn ($period) => $period->whereDate('sys_pm_debtors_invoices.returns_period', '>=', $review->billing_hold_from)
                    ->orWhere(fn ($legacy) => $legacy->whereNull('sys_pm_debtors_invoices.returns_period')
                        ->whereDate('sys_pm_debtors_invoices.date_time', '>=', $review->billing_hold_from)))
                ->orderBy('sys_pm_debtors_invoices.date_time')->get()
                ->filter(fn ($invoice) => in_array(InvoiceBillingService::itemName($invoice), ['RENT', 'SERVICE CHARGE'], true));
            $stagedRent = TempGeneratedInvoice::where('lease_id', $review->lease_id)
                ->where('pushed_to_main', false)->whereDate('returns_period', '>=', $review->billing_hold_from)
                ->orderBy('returns_period')->get();
        }

        $proposal = $exit->settlement;
        $isDirector = $this->reviews->isDirector($user);
        $pendingProposal = (int) $proposal?->current_status_id === 1 && $exit->process_1_completed_at && (int) $exit->current_status_id !== 2;
        $canReviewSettlement = $review
            ? $review->stage === TenantExitReview::APPROVED && $this->reviews->canCloseReview($review, $user)
            : $this->reviews->canReviewLegacySettlement($user);
        $needsDifferentReviewer = $pendingProposal && $canReviewSettlement && (int) $proposal->settled_by === (int) $user->id
            && !$this->reviews->canApproveOwnSettlement($user, $review);
        $canClose = $pendingProposal && $canReviewSettlement && !$needsDifferentReviewer;
        $canDecide = $review && $this->reviews->canDecide($review, $user);
        $canDirect = $review && $isDirector && ($review->vacancyStep()
            || in_array($review->stage, [TenantExitReview::ZONE_MANAGER, TenantExitReview::AUDITOR], true));
        $calculated = $canClose ? $this->computeTenantExitSettlement($exit, (float) $proposal->other_deductions) : null;
        $tracksRefunds = Schema::hasColumn('cb_tenant_exit_deposit_refunds', 'paid_at');
        $refunds = (int) $exit->current_status_id === 2
            ? $exit->depositRefunds()->where('refund_amount', '>', 0)->get() : collect();
        $unrecordedRefunds = $refunds->filter(fn ($refund) => !$refund->paid_at);
        $canRecordRefund = $tracksRefunds && $canAccounts && $unrecordedRefunds->isNotEmpty();

        $html = view('property.tenants.exit.review', [
            'exit' => $exit, 'review' => $review, 'events' => $events, 'invoices' => $invoices, 'stagedRent' => $stagedRent,
            'canDecide' => $canDecide, 'canDirect' => $canDirect, 'canAccounts' => $canAccounts,
            'isDirector' => $isDirector, 'canClose' => $canClose, 'proposal' => $proposal, 'calculated' => $calculated,
            'needsDifferentReviewer' => $needsDifferentReviewer,
            'refunds' => $refunds, 'tracksRefunds' => $tracksRefunds,
            'outcomes' => TenantExitReviewService::ACCOUNTS_OUTCOMES,
        ])->render();

        return response()->json([
            'html' => $html, 'can_review_vacancy' => $canDecide || $canDirect,
            'can_close_settlement' => $canClose, 'can_record_refund' => $canRecordRefund,
            'refund_pending' => $unrecordedRefunds->isNotEmpty(),
            'refund_amount' => number_format((float) $unrecordedRefunds->sum('refund_amount'), 2),
        ]);
    }

    public function decide(Request $request, TenantExitReview $review)
    {
        $data = $request->validate([
            'revision' => 'required|integer', 'stage' => 'required|string',
            'action' => 'required|in:approve,return,direct_approve',
            'notes' => 'nullable|required_if:action,return,direct_approve|string|max:2000',
        ]);
        $this->reviews->decide($review, $request->user(), $data);
        $message = 'Vacancy decision recorded.';

        return $request->boolean('_inline') ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

}
