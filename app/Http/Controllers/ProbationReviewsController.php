<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\EmployeeDocument;
use App\Models\ProbationReview;
use App\Models\Staff;
use App\Services\ProbationReviews;
use App\Services\StaffDocumentAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Probation reviews (UAT A4): the open tasks (a meeting to schedule, a decision to record, a deadline missed), and for each contract the
 * review meeting and the outcome: Confirm, Extend or Terminate.
 *
 * Permissions: read_probation_reviews (see them) and update_probation_reviews (schedule the meeting, record the outcome). Both go to the HR
 * Manager and Directors. Recording an outcome attaches staff documents, so it also needs a role that is allowed near staff documents.
 */
class ProbationReviewsController extends Controller
{
    private const FILTERS = ['open', 'needs_meeting', 'meeting', 'overdue', 'decided', 'none'];

    private const FILE_RULE = 'required|file|mimes:pdf,png,jpg,jpeg|max:5120';

    public function __construct(private ProbationReviews $probation)
    {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to use probation reviews.');
    }

    /** Recording a decision saves staff documents: besides the permission it needs a role that is allowed near them (HR and Directors). */
    private function mayChange(): bool
    {
        return Auth::check() && Auth::user()->isAbleTo('update_probation_reviews') && app(StaffDocumentAccess::class)->roleAllowed(Auth::user());
    }

    private function allowChange(): void
    {
        abort_unless($this->mayChange(), 403, 'Only the HR Manager and the Directors can schedule or record a probation review.');
    }

    private function find(string $encryptedId): Contract
    {
        try {
            $id = Crypt::decrypt($encryptedId);
        } catch (DecryptException) {
            abort(404);
        }

        return Contract::with(['employee', 'position', 'probationReview'])->findOrFail($id);
    }

    public function index(Request $request)
    {
        $this->allow('read_probation_reviews');

        $filter = in_array($request->query('filter'), self::FILTERS, true) ? $request->query('filter') : 'open';
        $open = $this->probation->openRows();
        $count = fn (array $stages) => $open->filter(fn ($row) => in_array($row['state']['stage'], $stages, true))->count();
        $decided = $this->probation->decidedRows();
        $none = $this->probation->noProbationRecorded();

        $rows = match ($filter) {
            'needs_meeting' => $open->filter(fn ($row) => $row['state']['stage'] === ProbationReviews::STAGE_NEEDS_MEETING)->values(),
            'meeting' => $open->filter(fn ($row) => in_array($row['state']['stage'], [ProbationReviews::STAGE_MEETING_SET, ProbationReviews::STAGE_MEETING_DUE, ProbationReviews::STAGE_MEETING_HELD], true))->values(),
            'overdue' => $open->filter(fn ($row) => $row['state']['stage'] === ProbationReviews::STAGE_OVERDUE)->values(),
            'decided' => $decided,
            'none' => collect(),
            default => $open,
        };

        return view('probation.index', [
            'filter' => $filter,
            'rows' => $rows,
            'none' => $filter === 'none' ? $none : collect(),
            'counts' => [
                'open' => $open->count(),
                'needs_meeting' => $count([ProbationReviews::STAGE_NEEDS_MEETING]),
                'meeting' => $count([ProbationReviews::STAGE_MEETING_SET, ProbationReviews::STAGE_MEETING_DUE, ProbationReviews::STAGE_MEETING_HELD]),
                'overdue' => $count([ProbationReviews::STAGE_OVERDUE]),
                'decided' => $decided->count(),
                'none' => $none->count(),
            ],
            'today' => CarbonImmutable::today(),
        ]);
    }

    public function show(string $encryptedId)
    {
        $this->allow('read_probation_reviews');
        $contract = $this->find($encryptedId);
        abort_unless($contract->probation_end, 404);

        $staff = $contract->employee;
        $manager = $this->probation->lineManager($staff);
        $access = app(StaffDocumentAccess::class);

        return view('probation.show', [
            'contract' => $contract,
            'staff' => $staff,
            'state' => $this->probation->state($contract),
            'review' => $contract->probationReview,
            'events' => $this->probation->events($contract),
            'manager' => $manager,
            'canChange' => $this->mayChange(),
            'canOpenDocuments' => $access->allows(Auth::user()),
            'documents' => EmployeeDocument::where('employee_id', $staff->id)
                ->whereIn('title', [ProbationReviews::DOC_MINUTES, ProbationReviews::DOC_EVALUATION, ProbationReviews::DOC_AGREEMENT, ProbationReviews::DOC_LETTER])->orderByDesc('id')->get(),
            'attendeeChoices' => Staff::whereIn('current_status_id', [1, 2, 4])->orderBy('full_names')->get(['id', 'full_names', 'staff_number']),
            'defaultAttendees' => array_values(array_filter([(int) $staff->id, $manager?->id ? (int) $manager->id : null])),
            'encryptedId' => $encryptedId,
            'maxStep' => (int) config('probation.max_extension_months', 6),
            'maxTotal' => (int) config('probation.max_total_months', 12),
            'noticeDays' => (int) config('probation.notice_days', 7),
            'today' => CarbonImmutable::today(),
        ]);
    }

    public function meeting(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate([
            'meeting_date' => 'required|date',
            'meeting_time' => 'required|date_format:H:i',
            'venue' => 'nullable|string|max:255',
            'attendees' => 'nullable|array',
            'attendees.*' => 'integer',
        ], [
            'meeting_date.required' => 'Choose the date of the review meeting.',
            'meeting_time.required' => 'Choose the time of the review meeting.',
            'meeting_time.date_format' => 'Enter the time like 14:30.',
        ]);

        $at = CarbonImmutable::parse($data['meeting_date'] . ' ' . $data['meeting_time']);
        $review = $this->probation->scheduleMeeting($contract, $at, $data['venue'] ?? null, $data['attendees'] ?? [], Auth::id());

        return redirect()->route('probation.show', $encryptedId)->with('success', 'The review meeting is set for ' . $review->meeting_at->format('d M Y \a\t H:i') . '. The reminders have stopped.');
    }

    /** The review meeting really took place: when, who was there, and the minutes or an attendance sheet. This unlocks the decision. */
    public function meetingHeld(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate([
            'held_date' => 'required|date|before_or_equal:today',
            'held_time' => 'required|date_format:H:i',
            'attendees' => 'required|array|min:1',
            'attendees.*' => 'integer',
            'minutes' => self::FILE_RULE,
            'notes' => 'nullable|string|max:2000',
            'confirmed' => 'accepted',
        ], $this->messages() + [
            'held_date.required' => 'Enter the date the meeting took place.',
            'held_date.before_or_equal' => 'The meeting cannot be recorded as held on a day that has not come yet.',
            'held_time.required' => 'Enter the time the meeting started.',
            'held_time.date_format' => 'Enter the time like 14:30.',
            'attendees.required' => 'Choose who attended the meeting.',
            'attendees.min' => 'Choose who attended the meeting.',
            'minutes.required' => 'Attach the minutes of the meeting, or an attendance sheet signed by those who attended.',
            'confirmed.accepted' => 'Tick the box to confirm that the meeting took place with the people listed.',
        ]);

        $at = CarbonImmutable::parse($data['held_date'] . ' ' . $data['held_time']);
        $this->probation->recordMeetingHeld($contract, $at, $data['attendees'], $request->file('minutes'), $data['notes'] ?? null, Auth::id());

        return redirect()->route('probation.show', $encryptedId)->with('success', 'The review meeting is recorded as held. You can now record the decision.');
    }

    /** The meeting did not take place on the planned day: the date is cleared and has to be set again. */
    public function meetingNotHeld(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate(['reason' => 'required|string|min:5|max:2000'], [
            'reason.required' => 'Say why the meeting did not take place.',
            'reason.min' => 'Say why the meeting did not take place (at least 5 characters).',
        ]);
        $this->probation->recordMeetingNotHeld($contract, $data['reason'], Auth::id());

        return redirect()->route('probation.show', $encryptedId)->with('success', 'Recorded: the meeting did not take place. Set a new date for the review meeting.');
    }

    public function confirm(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate($this->commonRules(), $this->messages());
        $this->probation->confirm($contract, $data['comments'], $request->file('evaluation'), Auth::id());

        return redirect()->route('probation.show', $encryptedId)->with('success', 'Probation confirmed for ' . $contract->employee->full_names . '. You can now download the confirmation letter.');
    }

    public function extend(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate($this->commonRules() + [
            'months' => 'required|integer|min:1',
            'agreement' => self::FILE_RULE,
        ], $this->messages() + [
            'months.required' => 'Enter how many months to extend probation by.',
            'agreement.required' => 'Attach the employee\'s signed agreement to the extension. Probation cannot be extended without it.',
        ]);
        $review = $this->probation->extend($contract, (int) $data['months'], $data['comments'], $request->file('evaluation'), $request->file('agreement'), Auth::id());
        $contract->refresh();

        return redirect()->route('probation.show', $encryptedId)->with('success', 'Probation extended. It now ends on ' . $contract->probation_end->format('d M Y') . ', and the reminders will start again a month before.');
    }

    public function terminate(Request $request, string $encryptedId)
    {
        $this->allow('update_probation_reviews');
        $this->allowChange();
        $contract = $this->find($encryptedId);

        $data = $request->validate([
            'reasons' => 'required|string|min:10|max:2000',
            'notice_date' => 'required|date|before_or_equal:today|after_or_equal:' . ($contract->date_start?->toDateString() ?? '1900-01-01'),
            'response' => 'nullable|string|max:2000',
            'evaluation' => self::FILE_RULE,
            'letter' => self::FILE_RULE,
        ], $this->messages() + [
            'reasons.required' => 'Record the reasons for ending employment.',
            'reasons.min' => 'Give the reasons in a sentence or two (at least 10 characters).',
            'notice_date.required' => 'Enter the date the employee was given notice.',
            'notice_date.before_or_equal' => 'The notice date cannot be in the future.',
            'notice_date.after_or_equal' => 'The notice date cannot be before the contract started.',
            'letter.required' => 'Attach the letter given to the employee.',
        ]);
        $this->probation->terminate($contract, $data['reasons'], CarbonImmutable::parse($data['notice_date']), $data['response'] ?? null, $request->file('evaluation'), $request->file('letter'), Auth::id());

        return redirect()->route('probation.show', $encryptedId)->with('success', 'The termination is recorded for ' . $contract->employee->full_names . '. Employment has not ended yet: complete it in Employee Termination.');
    }

    /** The confirmation letter for a confirmed probation, made from the template. */
    public function letter(string $encryptedId)
    {
        $this->allow('read_probation_reviews');
        $contract = $this->find($encryptedId);
        $data = $this->probation->letterData($contract);
        abort_unless($data, 404);

        $pdf = Pdf::loadView('probation.confirmation-letter', ['letter' => $data, 'generatedBy' => Auth::user()?->name])->setPaper('a4');

        return $pdf->download('probation-confirmation-' . Str::slug(($data['staff_number'] ?: 'staff') . ' ' . ($data['name'] ?: '')) . '.pdf');
    }

    private function commonRules(): array
    {
        return [
            'comments' => 'required|string|min:3|max:2000',
            'evaluation' => self::FILE_RULE,
        ];
    }

    private function messages(): array
    {
        return [
            'comments.required' => 'Add your comments on the review.',
            'comments.min' => 'Add your comments on the review.',
            'evaluation.required' => 'Attach the signed evaluation form.',
            'evaluation.mimes' => 'The file must be a PDF or an image (PNG or JPG).',
            'evaluation.max' => 'The file is too big (the limit is 5 MB).',
            'agreement.mimes' => 'The file must be a PDF or an image (PNG or JPG).',
            'agreement.max' => 'The file is too big (the limit is 5 MB).',
            'letter.mimes' => 'The file must be a PDF or an image (PNG or JPG).',
            'letter.max' => 'The file is too big (the limit is 5 MB).',
            'minutes.mimes' => 'The file must be a PDF or an image (PNG or JPG).',
            'minutes.max' => 'The file is too big (the limit is 5 MB).',
        ];
    }
}
