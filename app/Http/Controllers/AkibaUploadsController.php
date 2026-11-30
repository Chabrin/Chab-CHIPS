<?php

namespace App\Http\Controllers;

use App\Exports\AkibaTemplateExport;
use App\Exports\GenericReportExport;
use App\Models\AkibaUpload;
use App\Models\AkibaUploadRow;
use App\Models\PayrollPeriod;
use App\Services\AkibaUploads;
use App\Services\StaffDocumentAccess;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Monthly Akiba deductions upload (UAT A11): Payroll > Akiba Deductions Upload.
 *
 * Permissions: read_akiba_uploads (see the uploads, download the file and the report) and create_akiba_uploads (upload, confirm, drop).
 * The HR Manager and Directors roles hold both to begin with; others are given them on the roles screen.
 */
class AkibaUploadsController extends Controller
{
    public function __construct(private AkibaUploads $uploads)
    {
    }

    private function allow(string $permission): void
    {
        abort_unless(Auth::check() && Auth::user()->isAbleTo($permission), 403, 'You do not have permission to use the Akiba deductions upload.');
    }

    private function find(string $encryptedId): AkibaUpload
    {
        try {
            $id = Crypt::decrypt($encryptedId);
        } catch (DecryptException) {
            abort(404);
        }

        return AkibaUpload::with(['period', 'uploader', 'confirmer'])->findOrFail($id);
    }

    public function index()
    {
        $this->allow('read_akiba_uploads');

        $periods = PayrollPeriod::whereNotNull('start_date')->whereNotNull('end_date')->orderByDesc('start_date')->limit(24)->get();
        $current = AkibaUpload::confirmed()->whereIn('period_id', $periods->pluck('id'))->get()->keyBy('period_id');
        $options = $periods->map(fn (PayrollPeriod $period) => [
            'id' => $period->id,
            'label' => AkibaUploads::monthLabel($period),
            'locked' => $this->uploads->lockReason($period) !== null,
            'current' => $current->get($period->id),
        ]);

        return view('deductions.akiba.index', [
            'periods' => $options,
            'defaultPeriod' => $options->firstWhere('locked', false)['id'] ?? null,
            'uploads' => AkibaUpload::with(['period', 'uploader'])->orderByDesc('id')->limit(100)->get(),
        ]);
    }

    /** The sheet Akiba fills in. */
    public function template()
    {
        $this->allow('read_akiba_uploads');

        return Excel::download(new AkibaTemplateExport(), 'akiba-deductions-template.xlsx');
    }

    /** Read the sheet and check it. Nothing is applied: HR looks at the preview and confirms. */
    public function store(Request $request)
    {
        $this->allow('create_akiba_uploads');

        $data = $request->validate([
            'period_id' => 'required|integer|exists:sys_hr_payroll_periods,id',
            'file' => 'required|file|max:5120',
        ], [
            'period_id.required' => 'Choose the payroll month.',
            'file.required' => 'Choose the Akiba sheet.',
            'file.max' => 'The file is too big (the limit is 5 MB).',
        ]);
        if (!in_array(strtolower($request->file('file')->getClientOriginalExtension()), ['xlsx', 'xls', 'csv'], true)) {
            return back()->withInput()->withErrors(['file' => 'The file must be an Excel sheet (.xlsx or .xls) or a .csv.']);
        }

        $upload = $this->uploads->receive(PayrollPeriod::findOrFail($data['period_id']), $request->file('file'), Auth::id());

        $message = $upload->problems_count > 0
            ? $upload->problems_count . ' row(s) have a problem. Nothing is applied until they are fixed: correct the file and upload it again.'
            : 'The file is checked and every row is fine. Compare the totals with Akiba\'s, then confirm.';

        return redirect()->route('akiba.show', Crypt::encrypt($upload->id))->with($upload->problems_count > 0 ? 'error' : 'success', $message);
    }

    public function show(Request $request, string $encryptedId)
    {
        $this->allow('read_akiba_uploads');
        $upload = $this->find($encryptedId);
        $period = $upload->period;

        $show = in_array($request->query('show'), ['problems', 'warnings'], true) ? $request->query('show') : 'all';
        $rows = $upload->rows()->with('staff:id,full_names')->get();
        if ($show === 'problems') {
            $rows = $rows->filter(fn ($row) => $row->hasProblems())->values();
        } elseif ($show === 'warnings') {
            $rows = $rows->filter(fn ($row) => !empty($row->warnings))->values();
        }

        $pending = $upload->status === AkibaUpload::PENDING;

        return view('deductions.akiba.show', [
            'upload' => $upload,
            'period' => $period,
            'month' => AkibaUploads::monthLabel($period),
            'rows' => $rows,
            'show' => $show,
            'encryptedId' => $encryptedId,
            'lockReason' => $this->uploads->lockReason($period),
            'processedWarning' => $pending ? $this->uploads->processedWarning($period) : null,
            'replaces' => $pending ? AkibaUpload::confirmed()->where('period_id', $period->id)->with('uploader')->first() : null,
            'typeLabels' => AkibaUploads::TYPE_LABELS,
            'canAttachConsent' => $this->mayAttachConsent() && in_array($upload->status, [AkibaUpload::PENDING, AkibaUpload::CONFIRMED], true),
        ]);
    }

    /**
     * Attaching a consent saves a staff document, so besides the Akiba permission it needs a role that is allowed near staff documents
     * (the HR role and the Directors, config/staff_documents.php). The Accountant can be given the Akiba screens without gaining that.
     */
    private function mayAttachConsent(): bool
    {
        return Auth::check() && Auth::user()->isAbleTo('create_akiba_uploads') && app(StaffDocumentAccess::class)->roleAllowed(Auth::user());
    }

    /** Attach the signed Akiba consent to the staff member a row is for, without leaving the preview. */
    public function attachConsent(Request $request, string $encryptedId)
    {
        $this->allow('create_akiba_uploads');
        abort_unless($this->mayAttachConsent(), 403, 'Only the HR roles can attach a staff member\'s documents.');
        $upload = $this->find($encryptedId);

        $data = $request->validate([
            'row_id' => 'required|integer',
            'documents' => 'required|array',
            'documents.akiba' => 'required|file|mimes:pdf,png,jpg,jpeg|max:5120',
        ], [
            'documents.required' => 'Choose the signed Akiba consent.',
            'documents.akiba.required' => 'Choose the signed Akiba consent.',
            'documents.akiba.mimes' => 'The consent must be a PDF or an image (PNG or JPG).',
            'documents.akiba.max' => 'The file is too big (the limit is 5 MB).',
            'documents.akiba.uploaded' => 'The file could not be received. Choose a smaller file.',
        ], ['documents.akiba' => 'Akiba consent']);

        $row = AkibaUploadRow::with('staff:id,full_names')->where('upload_id', $upload->id)->find($data['row_id']);
        if (!$row) {
            return back()->withErrors(['documents.akiba' => 'That row is not on this upload any more. Reload the page and try again.']);
        }

        $name = $row->staff?->full_names ?? $row->staff_name;
        $attached = $this->uploads->attachConsent($upload, $row, $request->file('documents.akiba'), Auth::id());

        $show = in_array($request->input('show'), ['problems', 'warnings'], true) ? ['show' => $request->input('show')] : [];

        return redirect()->route('akiba.show', ['encryptedId' => $encryptedId] + $show)->with('success', $attached
            ? 'The Akiba consent is attached to ' . $name . ' (under Documents on their record).'
            : $name . ' already had an Akiba consent on file, so nothing was added. The page is up to date.');
    }

    public function confirm(string $encryptedId)
    {
        $this->allow('create_akiba_uploads');
        $upload = $this->find($encryptedId);

        $this->uploads->confirm($upload, Auth::id());

        return redirect()->route('akiba.show', $encryptedId)->with('success', 'Confirmed. These amounts will be taken in the ' . AkibaUploads::monthLabel($upload->period) . ' payroll.');
    }

    public function discard(string $encryptedId)
    {
        $this->allow('create_akiba_uploads');
        $upload = $this->find($encryptedId);

        $this->uploads->discard($upload);

        return redirect()->route('akiba.index')->with('success', 'The upload was dropped. Nothing was applied.');
    }

    /** The sheet exactly as it was uploaded. */
    public function file(string $encryptedId)
    {
        $this->allow('read_akiba_uploads');
        $upload = $this->find($encryptedId);
        abort_unless(Storage::disk(AkibaUploads::DISK)->exists($upload->file_path), 404);

        return Storage::disk(AkibaUploads::DISK)->download($upload->file_path, $upload->original_name);
    }

    /** The month's Akiba deductions to give back to Akiba, to support the payment to the Akiba bank account. */
    public function report(string $encryptedId)
    {
        $this->allow('read_akiba_uploads');
        $upload = $this->find($encryptedId);
        abort_unless($upload->status === AkibaUpload::CONFIRMED, 404);

        $month = AkibaUploads::monthLabel($upload->period);
        $rows = [
            ['Akiba deductions: ' . $month, '', '', '', ''],
            ['Uploaded by ' . ($upload->uploader?->name ?? 'unknown') . ' on ' . $upload->created_at?->format('d M Y H:i') . ', confirmed ' . $upload->confirmed_at?->format('d M Y H:i'), '', '', '', ''],
            ['Generated ' . now()->format('d M Y H:i') . '. ' . $upload->staff_count . ' staff, KES ' . number_format((float) $upload->total_amount, 2), '', '', '', ''],
            ['', '', '', '', ''],
            ['Staff Number', 'Staff Name', 'Type', 'Amount (KES)', 'Payroll'],
        ];
        foreach ($this->uploads->reportRows($upload) as $row) {
            $rows[] = [$row['staff_number'], $row['staff_name'], $row['type'], $row['amount'], $row['payroll']];
        }
        $rows[] = ['', '', 'Total', (float) $upload->total_amount, ''];

        return Excel::download(
            new GenericReportExport($rows, 5, 5, ['A' => 16, 'B' => 34, 'C' => 18, 'D' => 16, 'E' => 22], true),
            'akiba-deductions-' . str_replace(' ', '-', $month) . '.xlsx'
        );
    }
}
