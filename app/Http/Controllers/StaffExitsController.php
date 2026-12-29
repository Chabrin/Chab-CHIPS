<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RequiresPermission;
use App\Models\Contract;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationDocumentTracker;
use App\Models\Staff;
use App\Services\Exits\ExitClearanceNotice;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\StaffExits;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Staff exits (Human Resource > Employee Termination): start an exit, clearance, the exit interview, complete, reopen or cancel, and the
 * Certificate of Service. The rules are in App\Services\Exits\StaffExits.
 *
 * The addresses are the ones the termination pages always had, so the menu entry and the roles that can open it do not change. Permissions:
 * read_employee_terminations to see exits, create_employee_terminations to start one, update_employee_terminations for every step after that.
 */
class StaffExitsController extends Controller implements HasMiddleware
{
    private const FILE_RULE = 'file|mimes:pdf,jpg,jpeg,png,doc,docx|max:5120';

    private const FILTERS = ['open', 'completed', 'cancelled', 'all'];

    /** The stages an open exit can be at, offered under "Open exits" in the Show filter */
    private const OPEN_STAGES = [StaffExits::STAGE_DETAILS, StaffExits::STAGE_NOTICE, StaffExits::STAGE_CLEARANCE, StaffExits::STAGE_INTERVIEW,
        StaffExits::STAGE_PAYROLL, StaffExits::STAGE_READY];

    public function __construct(private StaffExits $exits, private ExitClearanceNotice $notices)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware(RequiresPermission::make('read_employee_terminations'), only: ['index', 'list', 'show', 'certificate']),
            new Middleware(RequiresPermission::make('create_employee_terminations'), only: ['create', 'store']),
            new Middleware(RequiresPermission::make('update_employee_terminations'),
                only: ['edit', 'update', 'documentDelete', 'clearance', 'notice', 'noticeGiven', 'interview', 'skipInterview', 'complete', 'cancel', 'reopen', 'removePast']),
            // The salary and items of a contract, offered on the termination form before the exit process
            new Middleware(RequiresPermission::make(['create_employee_terminations', 'update_employee_terminations']), only: ['contractList']),
        ];
    }

    /* ----------------------------------------------------------------- pages */

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        // How many there are of each, for the Show filter: open exits by stage, then completed and cancelled
        $counts = $this->exits->counts();
        $stages = $this->exits->rows(EmployeeTermination::OPEN)->countBy(fn (array $row) => $row['state']['stage'])->all();

        return view('staff.employee_termination.index', [
            'filters' => $filters, 'counts' => $counts, 'stageCounts' => $stages, 'openStages' => self::OPEN_STAGES,
            'types' => ExitTypes::allOptions(), 'filtered' => $filters !== $this->filters(new Request()),
            'canEditWays' => $this->mayEditWays(),
        ]);
    }

    /** The rows of the list, for its table, with the filters applied. */
    public function list(Request $request)
    {
        $filters = $this->filters($request);
        $canUpdate = Auth::user()->isAbleTo('update_employee_terminations');

        $rows = $this->exits->rows(in_array($filters['show'], self::FILTERS, true) ? $filters['show'] : EmployeeTermination::OPEN)
            ->filter(function (array $row) use ($filters) {
                $exit = $row['exit'];
                $last = $exit->last_working_day?->toDateString();

                return (!in_array($filters['show'], self::OPEN_STAGES, true) || $row['state']['stage'] === $filters['show'])
                    && ($filters['way'] === null || (int) $exit->termination_reason_id === $filters['way'])
                    && ($filters['from'] === null || ($last !== null && $last >= $filters['from']))
                    && ($filters['to'] === null || ($last !== null && $last <= $filters['to']));
            });

        $records = $rows->map(function (array $row) use ($canUpdate) {
            /** @var EmployeeTermination $exit */
            $exit = $row['exit'];
            $state = $row['state'];

            return [
                'id' => $exit->id,
                'url' => route('employee.termination.show', Crypt::encrypt($exit->id)),
                'staff' => $exit->staff?->full_names ?? 'Unknown staff member',
                'staff_number' => $exit->staff?->staff_number,
                'way' => $exit->way_label,
                'last_working_day' => $exit->last_working_day?->format('d M Y'),
                'last_working_day_sort' => $exit->last_working_day?->toDateString(),
                'stage' => $state['label'],
                'colour' => $state['colour'],
                'next' => $state['next'],
                'recorded' => $exit->date_time?->format('d M Y'),
                'recorded_by' => $exit->createdBy?->name,
                'can_update' => $canUpdate && $exit->isOpen(),
                'edit_url' => route('employee.termination.edit', $exit->id),
            ];
        })->values();

        return response()->json(['records' => $records]);
    }

    public function create(Request $request)
    {
        $staffId = $request->filled('staff') ? (int) $request->query('staff') : null;
        // Someone who left before the exit process: record their exit after the fact
        if ($request->boolean('past')) {
            $prefill = ['staff_id' => $staffId, 'way' => $request->filled('way') && ExitTypes::exists($request->query('way')) ? (int) $request->query('way') : null,
                'notice_date' => null, 'last_working_day' => null, 'reason' => null, 'from' => null];

            return view('staff.employee_termination.create', $this->formData(null, $prefill, true));
        }
        if ($staffId && ($open = $this->exits->openExitFor($staffId))) {
            return redirect()->route('employee.termination.show', Crypt::encrypt($open->id))->with('success', 'This person already has an open exit. Here it is.');
        }
        $prefill = $this->exits->prefill($staffId, $request->filled('contract') ? (int) $request->query('contract') : null, $request->filled('way') ? (int) $request->query('way') : null);
        // A dismissal from the disciplinary process keeps its case number on the exit
        $prefill['discipline_case'] = $request->query('discipline_case');

        return view('staff.employee_termination.create', $this->formData(null, $prefill));
    }

    public function store(Request $request)
    {
        $request->validate(['documents' => 'nullable|array', 'documents.*' => self::FILE_RULE], $this->fileMessages());
        $input = $request->only(['staff_id', 'way', 'notice_date', 'last_working_day', 'reason', 'discipline_case']);
        try {
            if ($request->boolean('past')) {
                $exit = $this->exits->recordPast($input, $request->file('documents', []), Auth::id());

                return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))
                    ->with('success', 'The past exit was recorded. ' . ($exit->staff?->full_names ?? 'Their') . "'s exit date is now " . $exit->last_working_day->format('d M Y') . '.');
            }
            $exit = $this->exits->start($input, $request->file('documents', []), Auth::id());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))
            ->with('success', 'The exit was started. ' . ($exit->staff?->full_names ?? 'Their') . "'s contract now ends on " . $exit->last_working_day->format('d M Y') . '.'
                . $this->notices->startedNote($exit));
    }

    public function show(string $encryptedTerminationID)
    {
        $exit = $this->findEncrypted($encryptedTerminationID);
        if (!$exit) {
            return redirect()->route('employee.termination.index')->with('error', 'That exit could not be found.');
        }
        $exit->load(['staff.position', 'contract.position', 'createdBy', 'documentTrackers', 'elements.element', 'disciplineCase', 'exitInterview.conductedBy',
            'finalDues', 'handoverStaff', 'completer', 'canceller', 'events.user']);
        $handoverOptions = $exit->isOpen()
            ? Staff::whereIn('current_status_id', StaffExits::EMPLOYED)->where('id', '!=', $exit->staff_id)->orderBy('full_names')->get(['id', 'full_names', 'staff_number'])
            : collect();

        return view('staff.employee_termination.show', [
            'record' => $exit,
            'encryptedId' => $encryptedTerminationID,
            'state' => $this->exits->state($exit),
            'facts' => $exit->staff ? $this->exits->facts($exit) : null,
            'warnings' => $exit->staff ? $this->exits->warnings($exit) : [],
            'handoverOptions' => $handoverOptions,
            'notice' => $this->notices->summary($exit),
            'start' => $exit->staff ? $this->exits->employmentStart($exit->staff) : null,
            'today' => CarbonImmutable::today(),
        ]);
    }

    public function edit($id)
    {
        $exit = EmployeeTermination::with('staff')->findOrFail($id);
        if (!$exit->isOpen()) {
            return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))->with('error', $exit->isCompleted() ? 'This exit is completed. Reopen it first to change it.' : 'This exit was cancelled.');
        }

        return view('staff.employee_termination.create', $this->formData($exit, [
            'staff_id' => $exit->staff_id, 'way' => ExitTypes::exists($exit->termination_reason_id) ? (int) $exit->termination_reason_id : null,
            'notice_date' => $exit->notice_date?->toDateString(), 'last_working_day' => $exit->last_working_day?->toDateString(), 'reason' => $exit->reason_details, 'from' => null,
        ]));
    }

    public function update(Request $request, $id)
    {
        $exit = EmployeeTermination::with('staff')->findOrFail($id);
        $request->validate(['documents' => 'nullable|array', 'documents.*' => self::FILE_RULE], $this->fileMessages());
        $hadNotice = $exit->clearance_notice_status !== null;
        try {
            $saved = $this->exits->updateDetails($exit, $request->only(['way', 'notice_date', 'last_working_day', 'reason']), $request->file('documents', []), Auth::id());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        // Changed to a way that sends a notice to clear: say what happened about it (not again for an exit that already had one)
        return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))
            ->with('success', 'The exit details were saved.' . ($hadNotice ? '' : $this->notices->startedNote($saved)));
    }

    public function documentDelete($id)
    {
        $doc = EmployeeTerminationDocumentTracker::findOrFail($id);
        $exit = EmployeeTermination::find($doc->parent_id);
        if ($exit && !$exit->isOpen()) {
            return response()->json(['error' => 'The documents of a completed or cancelled exit are kept.'], 422);
        }
        if ($exit && ExitTypes::requiresDocuments((int) $exit->termination_reason_id)
            && EmployeeTerminationDocumentTracker::where('parent_id', $exit->id)->where('id', '!=', $doc->id)->doesntExist()) {
            return response()->json(['error' => ExitTypes::label($exit->termination_reason_id) . ' needs at least one supporting document. Add another before removing this one.'], 422);
        }
        try {
            Storage::disk('public')->delete($doc->params);
            $doc->delete();
            if ($exit && !EmployeeTerminationDocumentTracker::where('parent_id', $exit->id)->exists()) {
                $exit->forceFill(['documents' => 'NO'])->save();
            }

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            Log::error('Deleting a termination document failed: ' . $e->getMessage());

            return response()->json(['error' => 'The document could not be deleted.'], 500);
        }
    }

    /** A staff member's contracts with their salary and items (kept for anything still calling the old termination form's lookup). */
    public function contractList($staffId)
    {
        $contracts = Contract::with('employee', 'position', 'createdBy', 'elements.payrollElement')->where('staff_id', $staffId)->orderBy('date_time', 'desc')->get()
            ->map(fn ($contract) => [
                'id' => $contract->id,
                'staff_id' => $contract->staff_id,
                'staff_number' => $contract->staff_number,
                'position_id' => $contract->position_id,
                'date_start' => $contract->date_start?->format('Y-m-d'),
                'date_end' => $contract->date_end?->format('Y-m-d'),
                'basic_salary' => $contract->basic_salary,
                'current_status_id' => $contract->current_status_id,
                'employee' => $contract->employee ? ['id' => $contract->employee->id, 'name' => $contract->employee->full_names] : null,
                'position' => $contract->position ? ['id' => $contract->position->id, 'position_name' => $contract->position->position_name] : null,
                'elements' => $contract->elements->map(fn ($element) => [
                    'id' => $element->payrollElement?->id,
                    'element_name' => $element->payrollElement?->element_name,
                    'entry_type' => $element->entry_type_id,
                    'amount' => $element->amount,
                ]),
            ]);

        return response()->json(['contracts' => $contracts]);
    }

    /* ----------------------------------------------------------------- steps */

    public function clearance(Request $request, $id)
    {
        return $this->step($id, 'clearance', 'Clearance was saved.', fn (EmployeeTermination $exit) => $this->exits->saveClearance($exit,
            $request->only(['assets_status', 'assets_notes', 'handover_status', 'handover_staff_id', 'handover_notes']), Auth::id()));
    }

    /** Email the notice to clear (or send it again to the same addresses). */
    public function notice($id)
    {
        return $this->step($id, 'notice', 'The notice to clear is being emailed. The days to clear start when it goes out.', fn (EmployeeTermination $exit) => $this->notices->send($exit, Auth::id()));
    }

    /** Record that the notice to clear was given another way (a call, a visit, a message). */
    public function noticeGiven(Request $request, $id)
    {
        return $this->step($id, 'notice', 'The notice to clear was recorded. The days to clear count from the day it was given.',
            fn (EmployeeTermination $exit) => $this->notices->recordGiven($exit, $request->only(['given_on', 'how']), Auth::id()));
    }

    public function interview(Request $request, $id)
    {
        return $this->step($id, 'interview', 'The exit interview was saved.', fn (EmployeeTermination $exit) => $this->exits->recordInterview($exit,
            $request->only(['reason_confirmation', 'feedback', 'would_recommend_rating']), Auth::id()));
    }

    public function skipInterview(Request $request, $id)
    {
        return $this->step($id, 'skip', 'The exit interview was marked as skipped.', fn (EmployeeTermination $exit) => $this->exits->skipInterview($exit, $request->input('skip_reason'), Auth::id()));
    }

    public function complete(Request $request, $id)
    {
        if (!$request->boolean('confirmed')) {
            return $this->backToExit($id, 'complete', ['complete' => ['Tick the box to confirm.']]);
        }

        return $this->step($id, 'complete', 'The exit was completed. The staff member is now marked Terminated.', fn (EmployeeTermination $exit) => $this->exits->complete($exit, Auth::id()));
    }

    public function cancel(Request $request, $id)
    {
        return $this->step($id, 'cancel', 'The exit was cancelled.', fn (EmployeeTermination $exit) => $this->exits->cancel($exit, $request->input('cancel_reason'), Auth::id()));
    }

    public function reopen(Request $request, $id)
    {
        return $this->step($id, 'reopen', 'The exit was reopened. Correct it, then complete it again.', fn (EmployeeTermination $exit) => $this->exits->reopen($exit, $request->input('reopen_reason'), Auth::id()));
    }

    public function removePast(Request $request, $id)
    {
        return $this->step($id, 'remove', 'The past exit was removed. It can be recorded again.', fn (EmployeeTermination $exit) => $this->exits->removePast($exit, $request->input('remove_reason'), Auth::id()));
    }

    public function certificate($id)
    {
        $exit = EmployeeTermination::with(['staff.position'])->findOrFail($id);
        $data = $this->exits->certificate($exit);
        if ($data === null) {
            return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))->with('error', 'The Certificate of Service is available once the exit is completed.');
        }
        // The company name comes from the settings, as on the probation letter: there is no company table to read a letterhead from
        $company = (string) config('exits.company_name', config('probation.company_name', 'Chabrin Agencies Ltd'));
        $name = preg_replace('/[^A-Za-z0-9]+/', '_', (string) $data['name']) ?: 'staff';

        return Pdf::loadView('staff.employee_termination.certificate', ['certificate' => $data, 'company' => $company])->setPaper('a4')
            ->stream('Certificate_of_Service_' . $name . '.pdf');
    }

    /* --------------------------------------------------------------- helpers */

    private function step($id, string $pane, string $done, callable $work)
    {
        $exit = EmployeeTermination::with('staff')->findOrFail($id);
        try {
            $work($exit);
        } catch (ValidationException $e) {
            return $this->backToExit($exit->id, $pane, $e->errors());
        }

        return redirect()->route('employee.termination.show', Crypt::encrypt($exit->id))->with('success', $done);
    }

    private function backToExit($id, string $pane, array $errors)
    {
        return redirect()->route('employee.termination.show', Crypt::encrypt((int) $id))->withErrors($errors)->withInput(request()->except('documents') + ['pane' => $pane]);
    }

    /**
     * The list filters: show (open, a stage of an open exit, completed, cancelled or all), the way of leaving, and a range of last working days.
     *
     * @return array{show: string, way: ?int, from: ?string, to: ?string}
     */
    private function filters(Request $request): array
    {
        $show = (string) $request->query('show', 'open');
        $date = function ($value) {
            $value = trim((string) $value);

            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        };

        return [
            'show' => in_array($show, self::FILTERS, true) || in_array($show, self::OPEN_STAGES, true) ? $show : 'open',
            'way' => ExitTypes::exists($request->query('way')) ? (int) $request->query('way') : null,
            'from' => $date($request->query('from')),
            'to' => $date($request->query('to')),
        ];
    }

    /** The list of ways of leaving is HR policy: only the HR manager and the directors may open its settings. */
    private function mayEditWays(): bool
    {
        $user = Auth::user();

        return $user !== null && $user->hasRole(config('exits.hr_roles', []));
    }

    private function findEncrypted(string $encrypted): ?EmployeeTermination
    {
        try {
            return EmployeeTermination::find((int) Crypt::decrypt($encrypted));
        } catch (\Throwable) {
            return null;
        }
    }

    private function formData(?EmployeeTermination $exit, array $prefill, bool $past = false): array
    {
        return [
            'exit' => $exit,
            'prefill' => $prefill,
            'past' => $past,
            'staffOptions' => $exit || $past ? collect() : $this->exits->staffWhoCanLeave(),
            'pastOptions' => $past ? $this->exits->staffWhoLeftWithoutExit() : collect(),
            // An exit keeps its way even if HR has since switched that way off, so it is offered (marked) on the form for that exit
            'types' => ExitTypes::options() + ($exit && ExitTypes::exists($exit->termination_reason_id) && !ExitTypes::isSelectable($exit->termination_reason_id)
                ? [(int) $exit->termination_reason_id => ExitTypes::label($exit->termination_reason_id) . ' (switched off)'] : []),
            'hints' => ExitTypes::hints(),
            'withNotice' => ExitTypes::withNotice(),
            'withDocuments' => ExitTypes::withDocuments(),
            'noticeWays' => ExitTypes::withClearanceNotice(),
            'noticeDays' => $this->notices->days(),
            'noticeEmails' => $this->noticeEmails($exit),
            'noticeSent' => $exit?->clearance_notice_status !== null,
            'noticeMonths' => (int) config('exits.notice_months', 1),
            'probationDays' => (int) config('exits.probation_notice_days', 7),
            'today' => CarbonImmutable::today(),
        ];
    }

    /**
     * The addresses a notice to clear would go to, by staff member, for the start form to say where it will be emailed. Only worked out when some
     * way of leaving sends a notice. @return array<int, string[]>
     */
    private function noticeEmails(?EmployeeTermination $exit): array
    {
        if (ExitTypes::withClearanceNotice() === []) {
            return [];
        }
        $people = $exit ? Staff::whereKey($exit->staff_id)->get() : Staff::whereIn('current_status_id', StaffExits::EMPLOYED)->get();

        return $people->mapWithKeys(fn (Staff $staff) => [(int) $staff->id => $this->notices->addresses($staff)])->all();
    }

    private function fileMessages(): array
    {
        return [
            'documents.*.mimes' => 'Each document must be a PDF, Word document or image (PNG or JPG).',
            'documents.*.max' => 'Each document can be up to 5 MB.',
            'documents.*.file' => 'A document could not be uploaded. Try again.',
        ];
    }
}
