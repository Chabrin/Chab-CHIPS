<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequiresPermission;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\ExitDues;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\FinalDues;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

/**
 * Final dues of staff exits (Payroll Mgt > Final Dues): HR works them out and sends them, the accountant approves or sends them back and records the
 * payment. The rules are in App\Services\Exits\FinalDues.
 *
 * This is a page of its own, not part of the exit page, so the accountant sees the money and nothing of the exit interview or the HR notes.
 * Permissions: read_final_dues (see them), update_employee_terminations (HR: prepare, change, send, take back), approve_final_dues (the accountant:
 * approve, send back, record the payment). A person who prepared or sent the final dues cannot approve them.
 */
class FinalDuesController extends Controller implements HasMiddleware
{
    private const FILTERS = ['open', 'draft', 'with_accountant', 'approved', 'paid', 'all'];

    public function __construct(private FinalDues $dues)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware(RequiresPermission::make('read_final_dues'), only: ['index', 'show']),
            new Middleware(RequiresPermission::make('update_employee_terminations'), only: ['prepare', 'save', 'recalculate', 'submit', 'reopen']),
            new Middleware(RequiresPermission::make('approve_final_dues'), only: ['approve', 'sendBack', 'settle']),
        ];
    }

    /* ----------------------------------------------------------------- pages */

    public function index(Request $request)
    {
        $show = in_array($request->query('show'), self::FILTERS, true) ? $request->query('show') : 'open';

        return view('payroll.final-dues.index', [
            'show' => $show, 'rows' => $this->dues->rows($show), 'counts' => $this->dues->counts(), 'user' => Auth::user(),
        ]);
    }

    public function show(string $token)
    {
        $dues = ExitDues::fromToken($token);
        if (!$dues) {
            return redirect()->route('final-dues.index')->with('error', 'Those final dues could not be found.');
        }
        $dues->load(['lines', 'staff.position', 'preparer', 'submitter', 'approver', 'payer']);
        $exit = EmployeeTermination::with(['staff', 'contract'])->find($dues->termination_id);
        $user = Auth::user();
        $mine = (int) $dues->prepared_by === (int) $user->id || (int) $dues->submitted_by === (int) $user->id;
        $stale = $exit && $dues->status === ExitDues::DRAFT && $this->dues->isStale($dues, $exit);
        $exitOpen = $exit?->isOpen() ?? false;

        return view('payroll.final-dues.show', [
            'dues' => $dues, 'exit' => $exit, 'stale' => $stale, 'mine' => $mine,
            'canEdit' => $dues->status === ExitDues::DRAFT && $exitOpen && $user->isAbleTo('update_employee_terminations'),
            'canApprove' => $dues->status === ExitDues::WITH_ACCOUNTANT && $exitOpen && $user->isAbleTo('approve_final_dues') && !$mine,
            'canSettle' => $dues->status === ExitDues::APPROVED && $user->isAbleTo('approve_final_dues') && (int) $dues->prepared_by !== (int) $user->id,
            'canTakeBack' => in_array($dues->status, [ExitDues::WITH_ACCOUNTANT, ExitDues::APPROVED], true) && $exitOpen && $user->isAbleTo('update_employee_terminations'),
            'canSeeExit' => $user->isAbleTo('read_employee_terminations') && $exit,
            'exitUrl' => $exit ? route('employee.termination.show', Crypt::encrypt($exit->id)) : null,
            'wayLabel' => $exit ? ExitTypes::label($exit->termination_reason_id) : '',
            'events' => $exit ? $exit->events()->where('type', 'like', 'dues_%')->get() : collect(),
            'today' => CarbonImmutable::today(),
        ]);
    }

    /* --------------------------------------------------------------- actions */

    /** Open the final dues of an exit, from the exit page. */
    public function prepare(Request $request, $exitId)
    {
        $exit = EmployeeTermination::with('staff')->findOrFail($exitId);
        try {
            $dues = $this->dues->prepare($exit, Auth::id());
        } catch (ValidationException $e) {
            return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))->withErrors($e->errors());
        }

        return redirect()->route('final-dues.show', $dues->token)->with('success', 'The final dues were worked out from what the system knows. Check each line, change what needs changing, then send them to the accountant.');
    }

    public function save(Request $request, string $token)
    {
        return $this->act($token, 'The changes were saved.', fn (ExitDues $dues) => $this->dues->saveLines($dues, $request->only(['lines', 'payee_note']), Auth::id()));
    }

    public function recalculate(Request $request, string $token)
    {
        return $this->act($token, 'The final dues were worked out again from the system.', fn (ExitDues $dues) => $this->dues->recalculate($dues, Auth::id()));
    }

    /** Saves what was typed, then sends the final dues to the accountant. */
    public function submit(Request $request, string $token)
    {
        return $this->act($token, 'The final dues were sent to the accountant.', function (ExitDues $dues) use ($request) {
            $dues = $this->dues->saveLines($dues, $request->only(['lines', 'payee_note']), Auth::id());

            return $this->dues->submit($dues->fresh('lines'), Auth::id());
        });
    }

    public function approve(Request $request, string $token)
    {
        return $this->act($token, 'The final dues were approved.', fn (ExitDues $dues) => $this->dues->approve($dues, Auth::user(), $request->input('note')), 'approve');
    }

    public function sendBack(Request $request, string $token)
    {
        return $this->act($token, 'The final dues were sent back to HR.', fn (ExitDues $dues) => $this->dues->sendBack($dues, Auth::user(), $request->input('reason')), 'return');
    }

    public function reopen(Request $request, string $token)
    {
        return $this->act($token, 'The final dues were taken back to HR. Change them, then send them to the accountant again.', fn (ExitDues $dues) => $this->dues->reopen($dues, Auth::user(), $request->input('reason')), 'reopen');
    }

    public function settle(Request $request, string $token)
    {
        return $this->act($token, 'The payment was recorded.', fn (ExitDues $dues) => $this->dues->settle($dues, Auth::user(), $request->input('payment_date'), $request->input('payment_reference')), 'settle');
    }

    /* --------------------------------------------------------------- helpers */

    private function act(string $token, string $done, callable $work, string $pane = 'lines')
    {
        $dues = ExitDues::with('lines')->find(ExitDues::fromToken($token)?->id);
        if (!$dues) {
            return redirect()->route('final-dues.index')->with('error', 'Those final dues could not be found.');
        }
        try {
            $work($dues);
        } catch (ValidationException $e) {
            return redirect()->route('final-dues.show', $dues->token)->withErrors($e->errors())->withInput(request()->except(['_token']) + ['pane' => $pane]);
        }

        return redirect()->route('final-dues.show', $dues->token)->with('success', $done);
    }
}
