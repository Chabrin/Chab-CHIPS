<?php

namespace App\Http\Controllers;

use App\Models\SalaryAdvance;
use App\Models\SalaryAdvanceOverride;
use App\Models\SalaryAdvanceSetting;
use App\Models\Staff;
use App\Services\SalaryAdvances\AdvanceLimits;
use App\Services\SalaryAdvances\AdvanceRouter;
use App\Services\SalaryAdvances\SalaryAdvances;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Salary advances: "My Salary Advancements" under Self Service (ask for one, follow it, and decide the ones waiting for a supervisor or
 * reliever) and "Salary Advances" under Payroll (HR and the accountant decide, pay, override and change the settings).
 *
 * What each person can do is decided by the permissions below and by who they are on the request (see SalaryAdvances); the menu entries
 * only decide who sees the pages.
 */
class SalaryAdvancesController extends Controller
{
    public function __construct(private SalaryAdvances $advances)
    {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to do this with salary advances.');
    }

    private function find(string $token): SalaryAdvance
    {
        $advance = SalaryAdvance::fromToken($token);

        return $advance ? $advance->load(['staff', 'overrides']) : abort(404);
    }

    /* ------------------------------------------------------- My Salary Advancements */

    public function mine()
    {
        $user = Auth::user();
        $staff = $user->linkedStaff();

        return view('self-service.my-salary-advancements', [
            'staff' => $staff,
            'evaluation' => $staff ? $this->advances->evaluate($staff, null) : null,
            'mine' => $staff ? $this->advances->forStaff((int) $staff->id) : collect(),
            // The inbox of a supervisor or reliever; HR and the accountant work from the Salary Advances page
            'waiting' => $this->advances->waitingFor($user)->where('status', SalaryAdvance::WITH_SUPERVISOR)->values(),
            'openDay' => SalaryAdvanceSetting::openDay(),
            'emergencies' => SalaryAdvanceSetting::emergenciesEnabled(),
            'shareText' => AdvanceLimits::shareText(),
        ]);
    }

    /** What an amount would need, for the form to say so before it is sent. Staff ask about themselves; HR can ask about a staff member. */
    public function check(Request $request): JsonResponse
    {
        $staff = $request->filled('staff')
            ? (Auth::user()->isAbleTo('create_salary_advances') ? Staff::find((int) $request->query('staff')) : abort(403))
            : Auth::user()->linkedStaff();
        if (!$staff) {
            return response()->json(['blocked' => ['Your login is not linked to a staff record. Ask HR to link it.']]);
        }

        $amount = $request->filled('amount') && is_numeric($request->query('amount')) ? round((float) $request->query('amount'), 2) : null;
        $evaluation = $this->advances->evaluate($staff, $amount);

        return response()->json([
            'blocked' => $evaluation['blocked'],
            'needs' => array_map(fn (string $rule) => SalaryAdvance::OVERRIDE_LABELS[$rule], $evaluation['needs']),
            'max' => $evaluation['max'],
            'max_override' => $evaluation['max_override'],
            'month' => $evaluation['month']?->format('F Y'),
            'binding' => $evaluation['limits'] ? AdvanceLimits::bindingMessage($evaluation['limits']) : null,
        ]);
    }

    public function apply(Request $request)
    {
        $staff = Auth::user()->linkedStaff();
        if (!$staff) {
            return back()->with('error', 'Your login is not linked to a staff record. Ask HR to link it.');
        }
        $this->advances->apply($staff, $this->requestData($request), Auth::user());

        return back()->with('success', 'Your request was sent.');
    }

    public function supervisorApprove(Request $request, string $token)
    {
        $this->advances->supervisorApprove($this->find($token), Auth::user(), $request->input('note'));

        return back()->with('success', 'Approved. It now goes to HR.');
    }

    public function supervisorReject(Request $request, string $token)
    {
        $this->advances->supervisorReject($this->find($token), Auth::user(), (string) $request->input('reason'));

        return back()->with('success', 'The request was rejected.');
    }

    /** Withdraw a request before HR has approved it: the staff member's own, or one HR entered or may decide. */
    public function cancel(string $token)
    {
        $this->advances->cancel($this->find($token), Auth::user());

        return back()->with('success', 'The request was cancelled.');
    }

    /* ----------------------------------------------------------------- Salary Advances */

    public function index(Request $request)
    {
        $this->allow('read_salary_advances');
        $user = Auth::user();

        $status = (string) $request->query('status', 'open');
        $month = $request->query('month');
        $query = SalaryAdvance::with(['staff', 'overrides'])->orderByDesc('id');
        if ($status === 'open') {
            $query->whereIn('status', SalaryAdvance::OPEN);
        } elseif (isset(SalaryAdvance::STATUS_LABELS[$status])) {
            $query->where('status', $status);
        }
        if ($month && preg_match('/^\d{4}-\d{2}$/', (string) $month)) {
            $query->whereDate('payroll_month', $month . '-01');
        }
        $rows = $query->limit(300)->get();
        $router = app(AdvanceRouter::class);
        $rows->each(fn (SalaryAdvance $advance) => $advance->waiting_on = $this->waitingOn($advance, $router));

        return view('payroll.salary-advances.index', [
            'rows' => $rows,
            'status' => $status,
            'month' => $month,
            'waitingCount' => $this->advances->waitingFor($user)->count(),
            'overrides' => SalaryAdvanceOverride::with(['advance.staff', 'grantedBy'])->orderByDesc('id')->limit(200)->get(),
            'settings' => SalaryAdvanceSetting::current(),
            'staffList' => $user->isAbleTo('create_salary_advances') ? Staff::where('current_status_id', 1)->orderBy('full_names')->get(['id', 'full_names', 'staff_number']) : collect(),
            'canCreate' => $user->isAbleTo('create_salary_advances'),
            'canManage' => $user->isAbleTo('manage_salary_advance_settings'),
            'shareText' => AdvanceLimits::shareText(),
            'tab' => in_array($request->query('tab'), ['overrides', 'settings'], true) ? $request->query('tab') : 'requests',
        ]);
    }

    public function show(string $token)
    {
        $this->allow('read_salary_advances');
        $user = Auth::user();
        $advance = $this->find($token)->load(['events.user']);
        $evaluation = $this->advances->evaluate($advance->staff, $advance->final_amount, $advance->period_id ? \App\Models\PayrollPeriod::find($advance->period_id) : null, null, $advance);
        $needsNow = $advance->isOpen() ? $this->needsNow($advance, $evaluation) : [];

        return view('payroll.salary-advances.show', [
            'advance' => $advance,
            'evaluation' => $evaluation,
            'needsNow' => $needsNow,
            'unmet' => array_values(array_diff($needsNow, $advance->overrides->pluck('rule')->all())),
            'waitingOn' => $this->waitingOn($advance, app(AdvanceRouter::class)),
            // HR approves at its own step; before the supervisor has decided it takes the override permission (canHrSkip). HR can reject at either step.
            'canHr' => $advance->status === SalaryAdvance::WITH_HR && $this->advances->hrDenial($user, $advance) === null,
            'canHrReject' => $this->advances->hrDenial($user, $advance) === null,
            'canHrSkip' => $advance->status === SalaryAdvance::WITH_SUPERVISOR && $this->advances->hrDenial($user, $advance, true) === null,
            'canPay' => $this->advances->payDenial($user, $advance) === null,
            'canOverride' => $user->isAbleTo('override_salary_advances') && $advance->isOpen(),
            'canCancel' => in_array($advance->status, [SalaryAdvance::WITH_SUPERVISOR, SalaryAdvance::WITH_HR], true) && $user->isAbleTo('approve_salary_advances'),
        ]);
    }

    /** HR (or the Directors) applies for a staff member, for example one who has no login. They accept the declaration on the staff member's behalf. */
    public function storeForStaff(Request $request)
    {
        $this->allow('create_salary_advances');
        $request->validate(['staff_id' => 'required|integer|exists:sys_staff,id']);
        $advance = $this->advances->apply(Staff::findOrFail((int) $request->input('staff_id')), $this->requestData($request), Auth::user());

        return redirect()->route('salary-advances.show', $advance->token)->with('success', 'The request was entered.');
    }

    public function hrApprove(Request $request, string $token)
    {
        $request->validate(['approved_amount' => 'nullable|numeric|min:0.01', 'note' => 'nullable|string|max:2000', 'overrides' => 'nullable|array']);
        $this->advances->hrApprove(
            $this->find($token), Auth::user(), $request->filled('approved_amount') ? (float) $request->input('approved_amount') : null,
            $request->input('note'), (array) $request->input('overrides', [])
        );

        return redirect()->route('salary-advances.show', $token)->with('success', 'Approved. It now waits for the accountant to pay it.');
    }

    public function hrReject(Request $request, string $token)
    {
        $this->advances->hrReject($this->find($token), Auth::user(), (string) $request->input('reason'));

        return redirect()->route('salary-advances.show', $token)->with('success', 'The request was rejected.');
    }

    public function override(Request $request, string $token)
    {
        $request->validate(['rule' => 'required|string', 'reason' => 'required|string|max:2000']);
        $this->advances->grantOverride($this->find($token), Auth::user(), (string) $request->input('rule'), (string) $request->input('reason'));

        return redirect()->route('salary-advances.show', $token)->with('success', 'The override was recorded.');
    }

    public function pay(Request $request, string $token)
    {
        $this->advances->pay($this->find($token), Auth::user(), (string) $request->input('payment_date'), (string) $request->input('payment_reference'));

        return redirect()->route('salary-advances.show', $token)->with('success', 'Marked as paid. Payroll will take it back.');
    }

    public function payReject(Request $request, string $token)
    {
        $this->advances->payReject($this->find($token), Auth::user(), (string) $request->input('reason'));

        return redirect()->route('salary-advances.show', $token)->with('success', 'The request was rejected.');
    }

    public function saveSettings(Request $request)
    {
        $this->allow('manage_salary_advance_settings');
        $data = $request->validate([
            'open_day' => 'required|integer|between:1,28',
            'deduction_percent' => 'nullable|numeric|between:1,100',
            'max_percent' => 'nullable|numeric|between:1,100',
        ]);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::OPEN_DAY, (int) $data['open_day']);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::DEDUCTION_PERCENT, $data['deduction_percent'] ?? null);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::MAX_PERCENT, $data['max_percent'] ?? null);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::EMERGENCIES, $request->boolean('emergencies_enabled'));
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::PROBATION, $request->boolean('probation_eligible'));

        return redirect()->route('salary-advances.index', ['tab' => 'settings'])->with('success', 'The settings were saved.');
    }

    /* ------------------------------------------------------------------- helpers */

    /** The fields of a request, the same whoever enters it. */
    private function requestData(Request $request): array
    {
        $request->validate([
            'amount' => 'required|numeric|min:0.01|max:99999999',
            'reason' => 'required|string|max:2000',
            'emergency_reason' => 'nullable|string|max:2000',
        ]);

        return [
            'amount' => $request->input('amount'),
            'reason' => $request->input('reason'),
            'emergency' => $request->boolean('emergency'),
            'emergency_reason' => $request->input('emergency_reason'),
            'declaration' => $request->boolean('declaration'),
        ];
    }

    /** Who a request is waiting on, in words. */
    private function waitingOn(SalaryAdvance $advance, AdvanceRouter $router): ?string
    {
        return match ($advance->status) {
            SalaryAdvance::WITH_SUPERVISOR => 'Supervisor' . ($advance->staff && ($names = $router->waitingNames($advance->staff)) !== '' ? ': ' . $names : ' (nobody is available; HR can approve it directly)'),
            SalaryAdvance::WITH_HR => 'HR',
            SalaryAdvance::WITH_ACCOUNTANT => 'Accountant',
            default => null,
        };
    }

    /** The rules the request breaks as things stand, for the page to show what HR has to override. */
    private function needsNow(SalaryAdvance $advance, array $evaluation): array
    {
        try {
            return $this->advances->currentNeeds($advance, $advance->final_amount, $evaluation);
        } catch (ValidationException) {
            return (array) $advance->needs_overrides;
        }
    }
}
