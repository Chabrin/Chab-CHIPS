<?php

namespace App\Http\Controllers;

use App\Models\DebtorInvoice;
use App\Models\TenantExitReview;
use App\Models\TempGeneratedInvoice;
use App\Services\InvoiceBillingService;
use App\Services\TenantExitReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantExitReviewController extends Controller
{
    use \App\Traits\TenantExitSettlementCalculatorTrait;

    public function __construct(private TenantExitReviewService $reviews) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $canAccounts = $this->reviews->canReconcile($user);
        $accountsOnly = $canAccounts && $request->query('view', $this->reviews->isDirector($user) ? 'all' : 'accounts') === 'accounts';
        $items = $this->reviews->visibleTo($user)
            ->with(['exit.tenant', 'exit.property' => fn ($property) => $property->withoutGlobalScopes(), 'exit.unit', 'exit.settlement'])
            ->when($accountsOnly, fn ($query) => $query->whereHas('exit', fn ($exit) => $exit->where('current_status_id', 1)))
            ->latest('updated_at')->paginate(25)->withQueryString();
        return view('property.tenants.exit.reviews', compact('items', 'accountsOnly', 'canAccounts'));
    }

    public function show(Request $request, TenantExitReview $review)
    {
        $user = $request->user();
        abort_unless($this->reviews->visibleTo($user)->whereKey($review->id)->exists(), 403);
        $review->load(['exit.tenant', 'exit.property' => fn ($property) => $property->withoutGlobalScopes(), 'exit.unit', 'exit.settlement', 'preparer', 'lease']);
        $events = DB::table('tenant_exit_review_events as e')->leftJoin('josya_users as u', 'u.id', '=', 'e.actor_id')
            ->where('e.review_id', $review->id)->orderBy('e.id')
            ->get(['e.stage', 'e.action', 'e.notes', 'e.details', 'e.created_at', 'u.name']);
        $canAccounts = $this->reviews->canReconcile($user);
        $invoices = collect();
        $stagedRent = collect();
        if ($canAccounts) {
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

        $proposal = $review->exit->settlement;
        $isDirector = $this->reviews->isDirector($user);
        $canClose = $this->reviews->canCloseReview($review, $user) && $review->stage === TenantExitReview::APPROVED
            && (int) $proposal?->current_status_id === 1 && ($isDirector || (int) $proposal->settled_by !== (int) $user->id);
        $calculated = $canClose ? $this->computeTenantExitSettlement($review->exit, (float) $proposal->other_deductions) : null;
        return view('property.tenants.exit.review', [
            'review' => $review, 'events' => $events, 'invoices' => $invoices, 'stagedRent' => $stagedRent,
            'canDecide' => $this->reviews->canDecide($review, $user), 'canAccounts' => $canAccounts,
            'isDirector' => $isDirector, 'canClose' => $canClose, 'proposal' => $proposal, 'calculated' => $calculated,
            'canPrepare' => $this->reviews->canPrepare($review->exit, $user),
            'outcomes' => TenantExitReviewService::ACCOUNTS_OUTCOMES,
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
        return back()->with('success', 'Vacancy decision recorded.');
    }

}
