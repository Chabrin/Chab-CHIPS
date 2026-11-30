<?php

namespace App\Http\Controllers;

use App\Models\DeductionType;
use App\Models\ScheduledDeduction;
use App\Models\Staff;
use App\Services\DeductionSchedule;
use App\Services\ScheduledDeductions;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Scheduled deductions (UAT A6): money a staff member owes that payroll takes a set amount a month until it is paid off.
 * The Payroll menu entry is "Scheduled Deductions", between HELB Loans and Prorated Deductions.
 *
 * Who may do what is a set of permissions, all given to the HR Manager and Directors roles to begin with and changed on the roles screen:
 * read_, create_, update_ (consent, pause, resume, change the monthly amount), close_ (stop early) and manage_deduction_types.
 */
class ScheduledDeductionsController extends Controller
{
    public function __construct(private ScheduledDeductions $deductions)
    {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to do this with scheduled deductions.');
    }

    private function find(string $encryptedId): ScheduledDeduction
    {
        try {
            $id = Crypt::decrypt($encryptedId);
        } catch (DecryptException) {
            abort(404);
        }

        return ScheduledDeduction::with(['staff', 'type', 'creator'])->findOrFail($id);
    }

    /**
     * One row per staff member, however many deductions they have: the row adds up the deductions that match the filter and its
     * View button opens the person's page, where each of their deductions is listed and opened on its own.
     */
    public function index(Request $request)
    {
        $this->allow('read_scheduled_deductions');

        $filter = (string) $request->query('status', 'open');
        $query = ScheduledDeduction::with(['staff', 'type'])->orderByDesc('id');
        if ($filter === 'open') {
            $query->open();
        } elseif (array_key_exists($filter, ScheduledDeduction::STATUS_LABELS)) {
            $query->where('status', $filter);
        } else {
            $filter = 'all';
        }
        $deductions = $query->get();

        // The numbers in the filter box count people, because each row is a person
        $perStatus = ScheduledDeduction::selectRaw('status, count(distinct staff_id) as n')->groupBy('status')->pluck('n', 'status');

        return view('deductions.scheduled.index', [
            // groupBy keeps the order the deductions came in, so the person with the newest deduction is first
            'people' => $deductions->groupBy('staff_id')->map(fn (Collection $items) => $this->summarise($items))->values(),
            'deductionCount' => $deductions->count(),
            'filter' => $filter,
            'counts' => $perStatus,
            'openCount' => ScheduledDeduction::open()->distinct()->count('staff_id'),
            'allCount' => ScheduledDeduction::distinct()->count('staff_id'),
            'types' => DeductionType::orderBy('name')->get(),
        ]);
    }

    /** What one row of the list says about a person's deductions (the ones that match the filter). */
    private function summarise(Collection $items): array
    {
        $ends = $items->map(fn (ScheduledDeduction $deduction) => $deduction->end_month?->format('Y-m'))->filter();

        return [
            'staff' => $items->first()->staff,
            'first_id' => $items->first()->id,
            'count' => $items->count(),
            // "Salary advance (2), Loss / damage recovery": the same type twice is said once with its count
            'types' => $items->groupBy('type_id')->map(fn (Collection $same) => ($same->first()->type?->name ?? 'Unknown') . ($same->count() > 1 ? ' (' . $same->count() . ')' : ''))->implode(', '),
            'notes' => $items->pluck('description')->filter()->implode(' · '),
            'statuses' => $items->countBy('status'),
            'total' => (float) $items->sum(fn (ScheduledDeduction $deduction) => (float) $deduction->total_amount),
            'monthly' => (float) $items->sum(fn (ScheduledDeduction $deduction) => (float) $deduction->monthly_amount),
            'balance' => (float) $items->sum(fn (ScheduledDeduction $deduction) => (float) $deduction->balance),
            'ends' => $ends->max(),
        ];
    }

    /**
     * Everything for one person: what they owe in all, then each deduction on its own line with a button to open it, and the button to
     * add another one (the Add form opens with this person already chosen).
     */
    public function person(string $staffToken)
    {
        $this->allow('read_scheduled_deductions');
        $staff = Staff::findOrFail(ScheduledDeductions::staffIdFromToken($staffToken) ?? abort(404));

        $lines = ScheduledDeduction::with('type')->where('staff_id', $staff->id)->orderBy('id')->get()->map(function (ScheduledDeduction $deduction) {
            $schedule = $this->deductions->schedule($deduction);

            return [
                'deduction' => $deduction,
                'token' => Crypt::encrypt($deduction->id),
                'taken' => (float) $schedule['taken']->sum('amount'),
                'months_left' => $schedule['months_left'],
                'end_month' => $schedule['end_month'],
            ];
        });
        $open = $lines->filter(fn (array $line) => $line['deduction']->isOpen())->values();

        return view('deductions.scheduled.person', [
            'staff' => $staff,
            'open' => $open,
            'finished' => $lines->reject(fn (array $line) => $line['deduction']->isOpen())->values(),
            'statuses' => $open->countBy(fn (array $line) => $line['deduction']->status),
            // What payroll takes from the pay now: the active ones, and never more than is still owed
            'monthly' => (float) $open->filter(fn (array $line) => $line['deduction']->status === ScheduledDeduction::ACTIVE)
                ->sum(fn (array $line) => min((float) $line['deduction']->monthly_amount, (float) $line['deduction']->balance)),
            'owed' => (float) $open->sum(fn (array $line) => (float) $line['deduction']->balance),
            'takenInAll' => (float) $lines->sum('taken'),
            'hasLeft' => (int) $staff->current_status_id === 3,
            'staffToken' => $staffToken,
        ]);
    }

    public function create(Request $request)
    {
        $this->allow('create_scheduled_deductions');

        $staff = Staff::where('current_status_id', '!=', 3)->orderBy('full_names')->get(['id', 'staff_number', 'full_names']);
        // Opened from a person's page, the person is already chosen (a link that is not ours, or someone who has left, chooses nobody)
        $chosen = ScheduledDeductions::staffIdFromToken($request->query('staff'));

        return view('deductions.scheduled.create', [
            'staff' => $staff,
            'types' => DeductionType::active()->orderBy('name')->get(),
            'chosenStaff' => $staff->contains('id', $chosen) ? $chosen : null,
        ]);
    }

    /** The month-by-month schedule for what is typed so far, shown before anything is saved. */
    public function preview(Request $request)
    {
        $this->allow('create_scheduled_deductions');

        $plan = $this->planFrom($request);
        $result = DeductionSchedule::build($plan['total'], $plan['monthly'], $plan['start'], $plan['months'], $plan['end']);

        return response()->json([
            'rows' => $result['rows'],
            'months' => $result['months'],
            'monthly' => $result['monthly'],
            'last_amount' => $result['last_amount'],
            'end_month' => $result['rows'] ? end($result['rows'])['label'] : null,
            'total' => $plan['total'],
            'problems' => $result['problems'],
            'notes' => $result['notes'],
        ]);
    }

    public function store(Request $request)
    {
        $this->allow('create_scheduled_deductions');

        $data = $request->validate([
            'staff_id' => 'required|integer|exists:sys_staff,id',
            'type_id' => 'required|integer|exists:sys_hr_deduction_types,id',
            'description' => 'nullable|string|max:255',
            'total_amount' => 'required|numeric|min:0.01|max:99999999',
            'plan_by' => 'required|in:monthly,months,end',
            'monthly_amount' => 'required_if:plan_by,monthly|nullable|numeric|min:0.01|max:99999999',
            'months' => 'required_if:plan_by,months|nullable|integer|min:1|max:' . DeductionSchedule::MAX_MONTHS,
            'end_month' => 'required_if:plan_by,end|nullable|date_format:Y-m',
            'start_month' => 'required|date_format:Y-m',
            'consent' => 'nullable|file|mimes:pdf|max:5120',
        ], [
            'monthly_amount.required_if' => 'Enter the amount to take each month.',
            'months.required_if' => 'Enter the number of months.',
            'end_month.required_if' => 'Choose the month it should finish by.',
            'consent.mimes' => 'The signed consent form must be a PDF.',
            'consent.max' => 'The signed consent form is too big (the limit is 5 MB).',
        ]);

        // Only the one the plan is built from counts; the others are worked out from it
        $by = $data['plan_by'];
        $deduction = $this->deductions->create([
            'staff_id' => $data['staff_id'],
            'type_id' => $data['type_id'],
            'description' => $data['description'] ?? null,
            'total_amount' => $data['total_amount'],
            'monthly_amount' => $by === 'monthly' ? $data['monthly_amount'] : null,
            'months' => $by === 'months' ? $data['months'] : null,
            'end_month' => $by === 'end' ? $data['end_month'] : null,
            'start_month' => $data['start_month'],
        ], $request->file('consent'), Auth::id());

        $message = $deduction->status === ScheduledDeduction::ACTIVE
            ? 'The deduction is saved and will be taken from the ' . $deduction->start_month->format('F Y') . ' payroll.'
            : 'The deduction is saved and is on hold: nothing is taken until the signed consent form is added.';

        // Back to the person's page, so a second deduction for the same person is seen next to the first
        return redirect()->route('scheduled-deductions.staff', ScheduledDeductions::staffToken((int) $deduction->staff_id))->with('success', $message);
    }

    public function show(string $encryptedId)
    {
        $this->allow('read_scheduled_deductions');
        $deduction = $this->find($encryptedId);

        return view('deductions.scheduled.show', [
            'deduction' => $deduction,
            'schedule' => $this->deductions->schedule($deduction),
            'events' => $deduction->events()->with('user')->orderByDesc('id')->get(),
            'encryptedId' => $encryptedId,
            'staffToken' => $deduction->staff ? ScheduledDeductions::staffToken((int) $deduction->staff_id) : null,
            'theirDeductions' => ScheduledDeduction::where('staff_id', $deduction->staff_id)->count(),
        ]);
    }

    /** A report of one deduction to keep or print: who, what, how much, what has been taken, what is left and everything done to it. */
    public function downloadPdf(string $encryptedId)
    {
        $this->allow('read_scheduled_deductions');
        $deduction = $this->find($encryptedId);

        $pdf = Pdf::loadView('deductions.scheduled.pdf', [
            'deduction' => $deduction,
            'schedule' => $this->deductions->schedule($deduction),
            'events' => $deduction->events()->with('user')->orderBy('id')->get(),
            'generatedBy' => Auth::user()?->name,
            'generatedAt' => now(),
        ])->setPaper('a4');

        $name = Str::slug(($deduction->staff?->staff_number ?: 'staff') . ' ' . ($deduction->type?->name ?: 'deduction'));

        return $pdf->download('scheduled-deduction-' . $name . '-' . $deduction->id . '.pdf');
    }

    public function storeConsent(Request $request, string $encryptedId)
    {
        $this->allow('update_scheduled_deductions');
        $deduction = $this->find($encryptedId);
        $request->validate(['consent' => 'required|file|mimes:pdf|max:5120'], [
            'consent.required' => 'Choose the signed consent form (a PDF).',
            'consent.mimes' => 'The signed consent form must be a PDF.',
            'consent.max' => 'The signed consent form is too big (the limit is 5 MB).',
        ]);

        $wasOnHold = $deduction->status === ScheduledDeduction::ON_HOLD;
        $this->deductions->addConsent($deduction, $request->file('consent'), Auth::id());

        return back()->with('success', $wasOnHold ? 'The consent form is saved and the deduction is now active.' : 'The consent form is saved.');
    }

    public function downloadConsent(string $encryptedId)
    {
        $this->allow('read_scheduled_deductions');
        $deduction = $this->find($encryptedId);
        abort_unless($deduction->hasConsent() && Storage::disk(ScheduledDeductions::DISK)->exists($deduction->consent_path), 404);

        return Storage::disk(ScheduledDeductions::DISK)->response($deduction->consent_path, $deduction->consent_name ?: 'consent.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function pause(Request $request, string $encryptedId)
    {
        $this->allow('update_scheduled_deductions');
        $deduction = $this->find($encryptedId);
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $this->deductions->pause($deduction, $data['reason'], Auth::id());

        return back()->with('success', 'The deduction is paused. Nothing is taken until it is resumed.');
    }

    public function resume(string $encryptedId)
    {
        $this->allow('update_scheduled_deductions');
        $deduction = $this->find($encryptedId);

        $this->deductions->resume($deduction, Auth::id());

        return back()->with('success', $deduction->fresh()->status === ScheduledDeduction::ACTIVE ? 'The deduction is active again.' : 'There is no signed consent form, so the deduction is on hold.');
    }

    public function close(Request $request, string $encryptedId)
    {
        $this->allow('close_scheduled_deductions');
        $deduction = $this->find($encryptedId);
        $data = $request->validate(['reason' => 'required|string|max:1000']);

        $this->deductions->close($deduction, $data['reason'], Auth::id());

        return back()->with('success', 'The deduction is closed. Nothing more will be taken.');
    }

    public function changeMonthly(Request $request, string $encryptedId)
    {
        $this->allow('update_scheduled_deductions');
        $deduction = $this->find($encryptedId);
        $data = $request->validate([
            'monthly_amount' => 'required|numeric|min:0.01|max:99999999',
            'reason' => 'required|string|max:1000',
        ], ['monthly_amount.required' => 'Enter the new monthly amount.']);

        $this->deductions->changeMonthly($deduction, (float) $data['monthly_amount'], $data['reason'], Auth::id());

        return back()->with('success', 'The monthly amount is changed.');
    }

    public function storeType(Request $request)
    {
        $this->allow('manage_deduction_types');
        $data = $request->validate([
            // HELB is deducted by law and needs no consent, so it is not a scheduled deduction: it has its own HELB Loans screen
            'name' => ['required', 'string', 'max:100', 'unique:sys_hr_deduction_types,name', 'not_regex:/helb/i'],
            'is_company_loan' => 'nullable|boolean',
        ], [
            'name.unique' => 'There is already a type with that name.',
            'name.not_regex' => 'HELB is deducted by law and has its own screen: use HELB Loans.',
        ]);

        DeductionType::create([
            'name' => trim($data['name']),
            'is_company_loan' => (bool) ($data['is_company_loan'] ?? false),
            'is_active' => true,
            'created_by' => Auth::id(),
        ]);

        return back()->with('success', 'The type "' . trim($data['name']) . '" is added. You can choose it when adding a deduction.');
    }

    /** Hide a type from the list when adding a deduction (or show it again). Deductions already made with it are not touched. */
    public function toggleType(DeductionType $type)
    {
        $this->allow('manage_deduction_types');
        $type->is_active = !$type->is_active;
        $type->save();

        return back()->with('success', 'The type "' . $type->name . '" is now ' . ($type->is_active ? 'shown' : 'hidden') . '.');
    }

    /** @return array{total: float, monthly: ?float, months: ?int, end: ?string, start: string} */
    private function planFrom(Request $request): array
    {
        $by = $request->input('plan_by', 'monthly');
        $start = (string) $request->input('start_month');
        $start = preg_match('/^\d{4}-\d{2}$/', $start) ? $start . '-01' : now()->startOfMonth()->toDateString();

        return [
            'total' => (float) $request->input('total_amount'),
            'monthly' => $by === 'monthly' && $request->filled('monthly_amount') ? (float) $request->input('monthly_amount') : null,
            'months' => $by === 'months' && $request->filled('months') ? (int) $request->input('months') : null,
            'end' => $by === 'end' && $request->filled('end_month') ? (string) $request->input('end_month') : null,
            'start' => $start,
        ];
    }
}
