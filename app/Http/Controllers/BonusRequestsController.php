<?php

namespace App\Http\Controllers;

use App\Models\BonusRequest;
use App\Models\BonusSetting;
use App\Models\PayrollPeriod;
use App\Models\Staff;
use App\Services\Bonuses\BonusRequests;
use App\Services\Gratuity\Gratuity;
use App\Services\Performance\PerformanceAccess;
use App\Services\Performance\PerformanceAnalysis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Bonus Requests under Payroll: HR (or the Directors) asks for a bonus for a staff member and a payroll month, a second person approves it,
 * and on approval it becomes a one-time item on that month's payroll.
 *
 * What each person can do is decided by the permissions below and by who they are on the request (see BonusRequests); the menu entry only
 * decides who sees the page.
 */
class BonusRequestsController extends Controller
{
    public function __construct(private BonusRequests $bonuses)
    {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to do this with bonus requests.');
    }

    private function find(string $token): BonusRequest
    {
        $request = BonusRequest::fromToken($token);

        return $request ? $request->load(['staff', 'period', 'element', 'review.cycle', 'item']) : abort(404);
    }

    public function index(Request $request)
    {
        $this->allow('read_bonus_requests');
        $user = Auth::user();

        $status = (string) $request->query('status', 'open');
        $month = $request->query('month');
        $query = BonusRequest::with(['staff', 'element'])->orderByDesc('id');
        if ($status === 'open') {
            $query->where('status', BonusRequest::WITH_APPROVER);
        } elseif (isset(BonusRequest::STATUS_LABELS[$status])) {
            $query->where('status', $status);
        }
        if ($month && preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            $query->whereDate('payroll_month', $month . '-01');
        }

        $levels = app(PerformanceAnalysis::class)->levels();
        $canCreate = $user->isAbleTo('create_bonus_requests');

        return view('payroll.bonus-requests.index', [
            'rows' => $query->limit(300)->get(),
            'status' => $status,
            'month' => $month,
            'waitingCount' => $this->bonuses->waitingFor($user)->count(),
            'canCreate' => $canCreate,
            'canManage' => $user->isAbleTo('manage_bonus_settings'),
            'staffList' => $canCreate ? Staff::where('current_status_id', 1)->orderBy('full_names')->get(['id', 'full_names', 'staff_number']) : collect(),
            'periods' => $canCreate ? $this->bonuses->openPeriods() : collect(),
            'earnings' => $canCreate ? $this->bonuses->earnings() : collect(),
            'levels' => $levels,
            'settings' => BonusSetting::current(array_keys($levels)),
            'tab' => in_array($request->query('tab'), ['gratuity', 'settings'], true) ? $request->query('tab') : 'requests',
            // The Gratuity tab: who earns gratuity on a current contract, what is earned so far and what is owed, and the terms a new contract starts with
            'gratuityRows' => $request->query('tab') === 'gratuity' ? app(Gratuity::class)->overview() : collect(),
            'gratuityDefaults' => BonusSetting::gratuityDefaults(),
            'gratuityBases' => Gratuity::BASES,
        ]);
    }

    /** What a bonus would be and what is wrong with it, for the form to say so before it is sent. Also the staff member's reviews. */
    public function check(Request $request): JsonResponse
    {
        $this->allow('create_bonus_requests');
        $staff = $request->filled('staff') ? Staff::find((int) $request->query('staff')) : null;
        if (!$staff) {
            return response()->json(['problems' => [], 'amount' => null, 'basic' => null, 'percent' => null, 'reviews' => [], 'contracts' => [], 'note' => null]);
        }
        $period = $request->filled('period') ? PayrollPeriod::find((int) $request->query('period')) : null;
        $quote = $this->bonuses->quote($staff, $period, $request->query(), false);

        return response()->json([
            'problems' => $quote['problems'],
            'amount' => $quote['amount'],
            'basic' => $quote['basic'],
            'percent' => $quote['percent'],
            'note' => $quote['note'],
            'contracts' => $this->bonuses->gratuityContracts((int) $staff->id),
            'reviews' => $this->bonuses->reviewsFor((int) $staff->id)->map(fn (array $row) => [
                'id' => $row['review']->id, 'label' => $row['label'], 'usable' => $row['usable'], 'why' => $row['why'], 'percent' => $row['percent'],
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $this->allow('create_bonus_requests');
        $data = $request->validate([
            'staff_id' => 'required|integer|exists:sys_staff,id',
            'period_id' => 'required|integer',
            'element_id' => 'required|integer',
            'basis' => 'required|in:fixed,percent,review,gratuity',
            'contract_id' => 'nullable|integer',
            'amount' => 'nullable|numeric',
            'percent' => 'nullable|numeric',
            'review_id' => 'nullable|integer',
            'reason' => 'required|string|max:2000',
        ]);
        $bonus = $this->bonuses->create(Staff::findOrFail((int) $data['staff_id']), $data, Auth::user());

        return redirect()->route('bonus-requests.show', $bonus->token)->with('success', 'The bonus request was sent for approval.');
    }

    public function show(string $token)
    {
        $this->allow('read_bonus_requests');
        $user = Auth::user();
        $bonus = $this->find($token)->load(['events.user', 'requester', 'approver']);
        $review = $bonus->review;

        return view('payroll.bonus-requests.show', [
            'bonus' => $bonus,
            'canDecide' => $this->bonuses->approvalDenial($user, $bonus) === null,
            // Why an approver cannot decide this one (they asked for it, or it is for them), so the page can say so
            'approveDenial' => $bonus->isWaiting() && $user->isAbleTo('approve_bonus_requests') ? $this->bonuses->approvalDenial($user, $bonus) : null,
            'canCancel' => $this->bonuses->cancelDenial($user, $bonus) === null,
            'payrollState' => $this->bonuses->payrollState($bonus),
            'levelLabel' => $bonus->level_key ? (app(PerformanceAnalysis::class)->levels()[$bonus->level_key]['label'] ?? $bonus->level_key) : null,
            'canSeeReview' => $review && ($user->isAbleTo('approve_bonus_requests') || $user->isAbleTo('create_bonus_requests')),
            // A review can still be appealed for a while after it is finalised; say so while the bonus waits on it
            'appealOpenUntil' => $review && $bonus->isWaiting() && ($deadline = app(PerformanceAccess::class)->appealDeadline($review)) && $deadline->isFuture() ? $deadline : null,
        ]);
    }

    public function approve(Request $request, string $token)
    {
        $request->validate(['note' => 'nullable|string|max:2000']);
        $this->bonuses->approve($this->find($token), Auth::user(), $request->input('note'));

        return redirect()->route('bonus-requests.show', $token)->with('success', 'Approved. It was added to the payroll month as a one-time item.');
    }

    public function reject(Request $request, string $token)
    {
        $this->bonuses->reject($this->find($token), Auth::user(), (string) $request->input('reason'));

        return redirect()->route('bonus-requests.show', $token)->with('success', 'The request was rejected.');
    }

    public function cancel(string $token)
    {
        $this->bonuses->cancel($this->find($token), Auth::user());

        return redirect()->route('bonus-requests.show', $token)->with('success', 'The request was cancelled.');
    }

    /** The gratuity terms a new contract starts with. Each contract keeps its own once it is saved. */
    public function saveGratuityDefaults(Request $request)
    {
        $this->allow('manage_bonus_settings');
        $data = $request->validate([
            'gratuity_basis' => 'required|in:percent,days',
            'gratuity_rate' => 'required|numeric|gt:0|max:100',
        ]);
        BonusSetting::put(BonusSetting::GRATUITY_BASIS, $data['gratuity_basis']);
        BonusSetting::put(BonusSetting::GRATUITY_RATE, $data['gratuity_rate']);

        return redirect()->route('bonus-requests.index', ['tab' => 'gratuity'])->with('success', 'The gratuity defaults were saved. They fill in new contracts; contracts already saved keep their own terms.');
    }

    public function saveSettings(Request $request)
    {
        $this->allow('manage_bonus_settings');
        $keys = array_keys(app(PerformanceAnalysis::class)->levels());
        $request->validate([
            'level_percent' => 'nullable|array',
            'level_percent.*' => 'nullable|numeric|gt:0|max:500',
            'max_percent' => 'nullable|numeric|gt:0|max:500',
        ]);
        foreach ($keys as $key) {
            BonusSetting::putLevelPercent($key, $request->input("level_percent.{$key}"));
        }
        BonusSetting::put(BonusSetting::MAX_PERCENT, $request->input('max_percent'));

        return redirect()->route('bonus-requests.index', ['tab' => 'settings'])->with('success', 'The settings were saved.');
    }
}
