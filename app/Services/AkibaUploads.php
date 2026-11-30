<?php

namespace App\Services;

use App\Models\AkibaUpload;
use App\Models\AkibaUploadRow;
use App\Models\DocumentType;
use App\Models\EmployeeContract;
use App\Models\EmployeeDocument;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollSummary;
use App\Models\Staff;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * The monthly Akiba schedule (UAT A11). HR picks the payroll month and uploads the sheet Akiba sent; every row is checked and shown in a
 * preview, and nothing is applied until HR confirms and there are no problems. A confirmed upload is what payroll takes for that month,
 * a later one replaces it until the month's payroll is approved, and after that the month is locked.
 *
 * The sheet has four columns: Staff Number, Staff Name, Type (loan repayment or contribution) and Amount for the month.
 */
class AkibaUploads
{
    /** The uploaded sheet is kept privately, like staff documents. */
    public const DISK = 'local';

    public const LOAN = 'loan';

    public const CONTRIBUTION = 'contribution';

    public const TYPE_LABELS = [self::LOAN => 'Loan repayment', self::CONTRIBUTION => 'Contribution'];

    public const HEADINGS = ['Staff Number', 'Staff Name', 'Type', 'Amount for the month'];

    public const MAX_ROWS = 2000;

    public const MAX_AMOUNT = 99999999.99;

    public function __construct(private AkibaLimitEstimate $estimate)
    {
    }

    public static function monthLabel(PayrollPeriod $period): string
    {
        return $period->start_date->format('F Y');
    }

    // ── what a month allows ─────────────────────────────────────────────

    /** Why a month cannot take an upload any more: its payroll is approved or paid. */
    public function lockReason(PayrollPeriod $period): ?string
    {
        $run = PayrollRun::where('period_id', $period->id)->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])->first();

        return $run ? 'The payroll for ' . self::monthLabel($period) . ' is ' . strtolower($run->status_label) . ', so its Akiba upload is locked.' : null;
    }

    /** A warning when the month was processed but not approved: that run does not have what is uploaded now. */
    public function processedWarning(PayrollPeriod $period): ?string
    {
        $run = PayrollRun::where('period_id', $period->id)
            ->whereIn('status', [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_WITH_ACCOUNTANT, PayrollRun::STATUS_RETURNED])->first();

        return $run ? 'The payroll for ' . self::monthLabel($period) . ' was already processed (' . $run->status_label . '). It will not pick up these amounts unless it is discarded and processed again.' : null;
    }

    // ── upload, check, confirm ──────────────────────────────────────────

    /** Read the sheet, check every row and keep it as a pending upload for HR to look at. Nothing is applied. */
    public function receive(PayrollPeriod $period, UploadedFile $file, ?int $userId): AkibaUpload
    {
        if ($reason = $this->lockReason($period)) {
            throw ValidationException::withMessages(['period_id' => [$reason]]);
        }
        $parsed = $this->parse($file->getRealPath(), strtolower($file->getClientOriginalExtension()));

        return DB::transaction(function () use ($period, $file, $userId, $parsed) {
            $upload = AkibaUpload::create([
                'period_id' => $period->id,
                'status' => AkibaUpload::PENDING,
                'original_name' => $file->getClientOriginalName(),
                'file_path' => Storage::disk(self::DISK)->putFile('akiba_uploads/' . $period->id, $file),
                'uploaded_by' => $userId,
            ]);
            // Only the newest upload waits for confirmation
            AkibaUpload::where('period_id', $period->id)->where('status', AkibaUpload::PENDING)->where('id', '!=', $upload->id)
                ->update(['status' => AkibaUpload::ABANDONED]);
            $this->persist($upload, $this->annotate($period, $parsed));

            return $upload->fresh();
        });
    }

    /** Check the stored rows again, as things may have changed since the file was uploaded (a staff member left, a contract ended). */
    public function recheck(AkibaUpload $upload): AkibaUpload
    {
        $raw = AkibaUploadRow::where('upload_id', $upload->id)->orderBy('row_number')->orderBy('id')->get()->map(fn ($row) => [
            'row_number' => $row->row_number, 'staff_number' => (string) $row->staff_number, 'staff_name' => (string) $row->staff_name,
            'type_text' => (string) $row->type_text, 'amount_text' => (string) $row->amount_text,
        ])->all();
        $this->persist($upload, $this->annotate($upload->period, $raw));

        return $upload->fresh();
    }

    /** Make this upload the one payroll uses for its month. Refused while any row has a problem or once the month's payroll is approved. */
    public function confirm(AkibaUpload $upload, ?int $userId): void
    {
        if ($upload->status !== AkibaUpload::PENDING) {
            throw ValidationException::withMessages(['file' => ['This upload is ' . strtolower($upload->status_label) . ' and cannot be confirmed.']]);
        }
        if ($reason = $this->lockReason($upload->period)) {
            throw ValidationException::withMessages(['file' => [$reason]]);
        }

        $upload = $this->recheck($upload);
        if ($upload->problems_count > 0) {
            throw ValidationException::withMessages(['file' => ['Nothing is applied while a row has a problem. Fix the file and upload it again.']]);
        }

        DB::transaction(function () use ($upload, $userId) {
            AkibaUpload::where('period_id', $upload->period_id)->where('status', AkibaUpload::CONFIRMED)->update(['status' => AkibaUpload::REPLACED, 'replaced_at' => now()]);
            AkibaUpload::where('period_id', $upload->period_id)->where('status', AkibaUpload::PENDING)->where('id', '!=', $upload->id)->update(['status' => AkibaUpload::ABANDONED]);
            $upload->update(['status' => AkibaUpload::CONFIRMED, 'confirmed_by' => $userId, 'confirmed_at' => now()]);
        });
    }

    /** Drop an upload that is waiting for confirmation. */
    public function discard(AkibaUpload $upload): void
    {
        if ($upload->status !== AkibaUpload::PENDING) {
            throw ValidationException::withMessages(['file' => ['Only an upload that is waiting for confirmation can be dropped.']]);
        }
        $upload->update(['status' => AkibaUpload::ABANDONED]);
    }

    // ── the consent, attached from the preview ──────────────────────────

    /** The two notes a row carries when its staff member has no consent (see annotate()), so attaching one can take them off. */
    private const NO_CONSENT_NOTES = [
        'No Akiba consent on file. Payroll holds this amount back until it is attached.',
        'No Akiba consent on file for this staff member.',
    ];

    /**
     * Attach the Akiba consent to the staff member a row is for, so HR does not have to open their Edit page. It is saved exactly as the
     * Documents tab saves it (a staff document of type "Akiba Consent", the same file rules, the same check against a file already saved
     * for someone else), then every row of this upload for that person stops being flagged.
     *
     * @return bool  true when the file was attached; false when the person already had a consent (nothing is added, the rows are just brought up to date)
     * @throws ValidationException  (key documents.akiba) when the upload or the row cannot take a consent, or the file is refused
     */
    public function attachConsent(AkibaUpload $upload, AkibaUploadRow $row, UploadedFile $file, ?int $userId): bool
    {
        $refuse = fn (string $message) => throw ValidationException::withMessages(['documents.akiba' => [$message]]);

        if (!in_array($upload->status, [AkibaUpload::PENDING, AkibaUpload::CONFIRMED], true)) {
            $refuse('This upload is ' . strtolower($upload->status_label) . ', so a consent cannot be attached from it. Use the staff member\'s Edit page.');
        }
        if ((int) $row->upload_id !== (int) $upload->id || !$row->staff_id || !Staff::whereKey($row->staff_id)->exists()) {
            $refuse('This row is not matched to a staff record, so there is nobody to attach the consent to.');
        }
        $typeId = DocumentType::where('name', config('akiba.document_type'))->value('id');
        if (!$typeId) {
            $refuse('The "' . config('akiba.document_type') . '" document type is missing. Run the latest migrations first.');
        }

        $staffId = (int) $row->staff_id;
        if (EmployeeDocument::where('employee_id', $staffId)->where('document_type_id', $typeId)->exists()) {
            $this->markConsentOnFile($upload, $staffId);

            return false;
        }

        app(EmployeeUploadGuard::class)->validate(['documents.akiba' => $file], $staffId);

        $path = $file->store("employee_documents/{$staffId}", self::DISK);
        try {
            DB::transaction(function () use ($upload, $staffId, $typeId, $file, $path, $userId) {
                EmployeeDocument::create([
                    'employee_id' => $staffId,
                    'document_type_id' => $typeId,
                    'title' => (string) config('akiba.document_type'),
                    'file_path' => $path,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => (int) round($file->getSize() / 1024),
                    'mime_type' => $file->getMimeType(),
                    'uploaded_by' => $userId,
                ]);
                $this->markConsentOnFile($upload, $staffId);
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete($path);
            throw $e;
        }

        return true;
    }

    /** Every row of this upload for the staff member now has a consent: no flag, and the count of rows with a note comes down. */
    public function markConsentOnFile(AkibaUpload $upload, int $staffId): void
    {
        foreach (AkibaUploadRow::where('upload_id', $upload->id)->where('staff_id', $staffId)->get() as $row) {
            $notes = array_values(array_diff((array) $row->warnings, self::NO_CONSENT_NOTES));
            $row->update(['has_consent' => true, 'warnings' => $notes ?: null]);
        }
        $upload->update(['warnings_count' => AkibaUploadRow::where('upload_id', $upload->id)->whereNotNull('warnings')->count()]);
    }

    // ── reading the sheet ───────────────────────────────────────────────

    /**
     * The data rows of the first sheet, found by their headings (any order, capitals and spacing ignored). Blank rows are skipped.
     *
     * @return array<int, array{row_number: int, staff_number: string, staff_name: string, type_text: string, amount_text: string}>
     */
    public function parse(string $path, string $extension): array
    {
        $readerType = ['xlsx' => 'Xlsx', 'xls' => 'Xls', 'csv' => 'Csv'][$extension] ?? null;
        $problem = 'The file could not be read. Use the Akiba template (.xlsx), or a .csv with the same four columns.';
        if ($readerType === null) {
            throw ValidationException::withMessages(['file' => [$problem]]);
        }

        try {
            $reader = IOFactory::createReader($readerType);
            $reader->setReadDataOnly(true);
            $grid = $reader->load($path)->getActiveSheet()->toArray(null, true, false, false);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => [$problem]]);
        }

        // The heading row: within the first 10 rows, the one that names the staff number and the amount
        $columns = null;
        $headingRow = null;
        foreach (array_slice($grid, 0, 10, true) as $index => $cells) {
            $found = [];
            foreach ($cells as $position => $cell) {
                $name = preg_replace('/[^a-z]/', '', strtolower(self::cleanText($cell)));
                if (in_array($name, ['staffnumber', 'staffno', 'staffnum'], true)) {
                    $found['staff_number'] = $position;
                } elseif (in_array($name, ['staffname', 'name', 'employeename'], true)) {
                    $found['staff_name'] = $position;
                } elseif ($name === 'type') {
                    $found['type'] = $position;
                } elseif (in_array($name, ['amountforthemonth', 'amountforthismonth', 'amountforthemonthkes', 'amount', 'amountkes'], true)) {
                    $found['amount'] = $position;
                }
            }
            if (isset($found['staff_number'], $found['amount'])) {
                $columns = $found;
                $headingRow = $index;
                break;
            }
        }
        if ($columns === null) {
            throw ValidationException::withMessages(['file' => ['The first row must have the headings Staff Number, Staff Name, Type and Amount for the month. Download the template to see them.']]);
        }

        $rows = [];
        foreach (array_slice($grid, $headingRow + 1, null, true) as $index => $cells) {
            $row = [
                'row_number' => $index + 1,
                'staff_number' => self::cleanText($cells[$columns['staff_number']] ?? null),
                'staff_name' => self::cleanText($cells[$columns['staff_name'] ?? -1] ?? null),
                'type_text' => self::cleanText($cells[$columns['type'] ?? -1] ?? null),
                'amount_text' => self::cleanText($cells[$columns['amount']] ?? null),
            ];
            if ($row['staff_number'] === '' && $row['staff_name'] === '' && $row['type_text'] === '' && $row['amount_text'] === '') {
                continue;
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['The file has no rows under the headings.']]);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => ['The file has more than ' . self::MAX_ROWS . ' rows. Check that it is the Akiba schedule.']]);
        }

        return $rows;
    }

    /** A cell as plain text: numbers without a trailing .0, and no hidden characters or odd spaces from copying. */
    public static function cleanText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value)) {
            return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
        }
        $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x{00A0}]/u', ' ', (string) $value) ?? (string) $value;

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }

    // ── checking the rows ───────────────────────────────────────────────

    /**
     * What the check says about every row. A problem stops the upload from being confirmed; a warning does not.
     *
     * @param  array<int, array{row_number: int, staff_number: string, staff_name: string, type_text: string, amount_text: string}>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function annotate(PayrollPeriod $period, array $rows): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $annotated = [];
        foreach ($rows as $row) {
            $problems = [];
            $type = self::typeFrom((string) $row['type_text']);
            if ($type === null) {
                $problems[] = 'The type must be "Loan repayment" or "Contribution".';
            }
            $amount = self::amountFrom((string) $row['amount_text'], $problems);
            $annotated[] = [
                'row_number' => (int) $row['row_number'], 'staff_number' => (string) $row['staff_number'], 'staff_name' => (string) $row['staff_name'],
                'type_text' => (string) $row['type_text'], 'type' => $type, 'amount_text' => (string) $row['amount_text'], 'amount' => $amount,
                'staff_id' => null, 'has_consent' => null, 'problems' => $problems, 'warnings' => [],
            ];
        }

        // The staff records the numbers point to, who is paid this month, and who has an Akiba consent on file
        $numbers = [];
        foreach ($annotated as $r) {
            if ($r['staff_number'] !== '') {
                $numbers[mb_strtolower($r['staff_number'])] = true;
            }
        }
        $found = $numbers
            ? Staff::whereIn(DB::raw('LOWER(staff_number)'), array_keys($numbers))->get(['id', 'staff_number', 'full_names', 'current_status_id'])
                ->keyBy(fn ($staff) => mb_strtolower(trim((string) $staff->staff_number)))
            : collect();
        $ids = $found->pluck('id')->all();
        $paid = $ids ? EmployeeContract::active()->coveringPeriod($start, $end)->whereIn('staff_id', $ids)->pluck('staff_id')->unique()->flip() : collect();
        $typeId = DocumentType::where('name', config('akiba.document_type'))->value('id');
        $consented = $ids && $typeId ? EmployeeDocument::where('document_type_id', $typeId)->whereIn('employee_id', $ids)->pluck('employee_id')->unique()->flip() : collect();

        foreach ($annotated as &$r) {
            if ($r['staff_number'] === '') {
                $r['problems'][] = 'The staff number is blank.';

                continue;
            }
            $staff = $found->get(mb_strtolower($r['staff_number']));
            if (!$staff) {
                $r['problems'][] = 'Staff number ' . $r['staff_number'] . ' was not found.';

                continue;
            }
            $r['staff_id'] = (int) $staff->id;
            if (!self::namesMatch($r['staff_name'], (string) $staff->full_names)) {
                $r['problems'][] = 'The name does not match the staff record, which has ' . $staff->full_names . '.';
            }
            $status = (int) $staff->current_status_id;
            if (!in_array($status, [1, 4], true)) {
                $r['problems'][] = 'This staff member has left or is not active (' . (Staff::STATUSES[$status] ?? 'unknown status') . ').';
            } elseif (!isset($paid[$staff->id])) {
                $r['problems'][] = 'This staff member has no current contract in ' . self::monthLabel($period) . ', so payroll would not take it.';
            }
            $r['has_consent'] = isset($consented[$staff->id]);
            if (!$r['has_consent']) {
                $r['warnings'][] = config('akiba.require_consent')
                    ? 'No Akiba consent on file. Payroll holds this amount back until it is attached.'
                    : 'No Akiba consent on file for this staff member.';
            }
        }
        unset($r);

        // The same staff number and type twice
        $groups = [];
        foreach ($annotated as $i => $r) {
            if ($r['staff_number'] !== '' && $r['type'] !== null) {
                $groups[mb_strtolower($r['staff_number']) . '|' . $r['type']][] = $i;
            }
        }
        foreach ($groups as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            $numbersOfRows = array_map(fn ($i) => $annotated[$i]['row_number'], $indexes);
            foreach ($indexes as $i) {
                $others = array_values(array_diff($numbersOfRows, [$annotated[$i]['row_number']]));
                $annotated[$i]['problems'][] = 'Duplicate: the same staff number and type is also on row ' . implode(', ', $others) . '.';
            }
        }

        // The legal limit on deductions (Employment Act, section 19), worked out the way payroll works it out
        $byStaff = [];
        foreach ($annotated as $i => $r) {
            if ($r['staff_id'] && $r['type'] !== null && $r['amount'] !== null && !$r['problems']) {
                $byStaff[$r['staff_id']][] = $i;
            }
        }
        foreach ($byStaff as $staffId => $indexes) {
            $estimate = $this->estimate->forStaff((int) $staffId, $period);
            if (!$estimate) {
                continue;
            }
            $items = array_map(fn ($i) => [
                'id' => null, 'name' => 'Akiba ' . strtolower(self::TYPE_LABELS[$annotated[$i]['type']]), 'kind' => 'other', 'amount' => (float) $annotated[$i]['amount'],
            ], $indexes);
            $check = DeductionLimits::check((float) $estimate['gross'], (float) $estimate['other_total'], $items);
            if ($check['ok']) {
                continue;
            }
            $cut = array_sum(array_column($check['reduce'], 'reduce_by'));
            $text = 'Over the legal limit on deductions. ' . $check['breaches'][0]['message'] . ($cut > 0 ? ' The Akiba amount for this person would have to come down by KES ' . number_format($cut, 2) . '.' : '');
            foreach ($indexes as $i) {
                $annotated[$i]['problems'][] = $text;
            }
        }

        return $annotated;
    }

    /**
     * What an upload adds up to: how many staff, the total, and the loan and contribution parts.
     *
     * @param  array<int, array<string, mixed>>  $annotated
     */
    public function totals(array $annotated): array
    {
        $staff = [];
        $total = $loan = $contribution = 0;
        $problems = $warnings = 0;
        foreach ($annotated as $r) {
            if ($r['staff_number'] !== '') {
                $staff[mb_strtolower($r['staff_number'])] = true;
            }
            if ($r['amount'] !== null) {
                $total += (int) round($r['amount'] * 100);
                if ($r['type'] === self::LOAN) {
                    $loan += (int) round($r['amount'] * 100);
                } elseif ($r['type'] === self::CONTRIBUTION) {
                    $contribution += (int) round($r['amount'] * 100);
                }
            }
            $problems += $r['problems'] ? 1 : 0;
            $warnings += $r['warnings'] ? 1 : 0;
        }

        return [
            'rows_count' => count($annotated), 'staff_count' => count($staff), 'total_amount' => $total / 100, 'loan_total' => $loan / 100,
            'contribution_total' => $contribution / 100, 'problems_count' => $problems, 'warnings_count' => $warnings,
        ];
    }

    private function persist(AkibaUpload $upload, array $annotated): void
    {
        DB::transaction(function () use ($upload, $annotated) {
            AkibaUploadRow::where('upload_id', $upload->id)->delete();
            foreach (array_chunk($annotated, 200) as $chunk) {
                AkibaUploadRow::insert(array_map(fn ($r) => [
                    'upload_id' => $upload->id, 'row_number' => $r['row_number'], 'staff_number' => $r['staff_number'] !== '' ? $r['staff_number'] : null,
                    'staff_name' => $r['staff_name'] !== '' ? $r['staff_name'] : null, 'type_text' => $r['type_text'] !== '' ? $r['type_text'] : null,
                    'type' => $r['type'], 'amount_text' => $r['amount_text'] !== '' ? $r['amount_text'] : null, 'amount' => $r['amount'],
                    'staff_id' => $r['staff_id'], 'has_consent' => $r['has_consent'],
                    'problems' => $r['problems'] ? json_encode($r['problems']) : null, 'warnings' => $r['warnings'] ? json_encode($r['warnings']) : null,
                ], $chunk));
            }
            $upload->update($this->totals($annotated));
        });
    }

    // ── the report for Akiba ────────────────────────────────────────────

    /**
     * The rows of an upload as the monthly report gives them back to Akiba: who, what and how much, and whether payroll took it.
     *
     * @return array<int, array{staff_number: string, staff_name: string, type: string, amount: float, payroll: string}>
     */
    public function reportRows(AkibaUpload $upload): array
    {
        $run = PayrollRun::where('period_id', $upload->period_id)->first();
        $approved = $run && in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true);
        $summaries = $approved ? PayrollSummary::where('period_id', $upload->period_id)->get(['staff_id', 'loan_deductions'])->keyBy('staff_id') : collect();

        return $upload->rows()->with('staff:id,full_names')->get()->map(function (AkibaUploadRow $row) use ($upload, $approved, $summaries) {
            if ($upload->status !== AkibaUpload::CONFIRMED) {
                $payroll = 'Not applied';
            } elseif (!$approved) {
                $payroll = 'Waiting for payroll';
            } else {
                $taken = collect($summaries->get($row->staff_id)?->loan_deductions['akiba'] ?? [])->where('type', $row->type)->sum('amount');
                $payroll = $taken > 0 ? 'Deducted' : 'Not deducted';
            }

            return [
                'staff_number' => (string) $row->staff_number,
                'staff_name' => (string) ($row->staff?->full_names ?? $row->staff_name),
                'type' => self::TYPE_LABELS[$row->type] ?? (string) $row->type_text,
                'amount' => (float) $row->amount,
                'payroll' => $payroll,
            ];
        })->all();
    }

    // ── reading one value ───────────────────────────────────────────────

    /** Loan repayment or contribution, from however the sheet words it. */
    public static function typeFrom(string $text): ?string
    {
        $text = strtolower($text);
        if (str_contains($text, 'contrib') || str_contains($text, 'share') || str_contains($text, 'saving')) {
            return self::CONTRIBUTION;
        }
        if (str_contains($text, 'loan') || str_contains($text, 'repay')) {
            return self::LOAN;
        }

        return null;
    }

    /** An amount from text such as 1,500.00 or KES 1 500, or null with the reason added to $problems. */
    public static function amountFrom(string $text, array &$problems): ?float
    {
        if (trim($text) === '') {
            $problems[] = 'The amount is blank.';

            return null;
        }
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $text)) ?? '';
        if ($clean === '' || !is_numeric($clean)) {
            $problems[] = 'The amount is not a number.';

            return null;
        }
        $amount = round((float) $clean, 2);
        if ($amount < 0) {
            $problems[] = 'The amount is negative.';

            return null;
        }
        if ($amount == 0.0) {
            $problems[] = 'The amount is zero.';

            return null;
        }
        if ($amount > self::MAX_AMOUNT) {
            $problems[] = 'The amount is too large.';

            return null;
        }

        return $amount;
    }

    /** The same person: the names share at least two words (or the one word they have), in any order and any capitals. */
    public static function namesMatch(string $sheetName, string $recordName): bool
    {
        $words = fn (string $name) => array_values(array_unique(array_filter(preg_split('/\s+/', strtoupper(preg_replace('/[^A-Za-z]+/', ' ', $name)) ?? ''))));
        $a = $words($sheetName);
        $b = $words($recordName);
        if ($a === [] || $b === []) {
            return false;
        }

        return count(array_intersect($a, $b)) >= min(2, count($a), count($b));
    }
}
