<?php

namespace App\Services;

use App\Models\ReturnClient;
use App\Models\ReturnSummary;
use App\Traits\PdfPageNumbers;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * The PDF of a return. The download on the return pages and the email to the client both come from here, so a client
 * gets the same document staff see.
 */
class ReturnPdfService
{
    use PdfPageNumbers;

    /** The return types that have a PDF. */
    public const TYPES = ['MINIRETURN', 'MAINRETURN', 'UTILITYRETURN', 'MASTERRETURN'];

    protected ReturnStatementService $statements;

    /**
     * @param ReturnStatementService $statements
     */
    public function __construct(ReturnStatementService $statements) {
        $this->statements = $statements;
    }

    /**
     * Render the PDF of a return, locked with a password when one is given.
     *
     * @param ReturnSummary $return
     * @param string $part rent or utility side only, for a client who wants two reports
     * @param string|null $password needed to open the PDF
     */
    public function render(ReturnSummary $return, string $part = ReturnStatementService::PART_ALL, ?string $password = null): array {
        $signoff = $this->signoffData($return);

        if ($return->return_type === 'MASTERRETURN') {
            $pdf = Pdf::loadView('property.processed-returns.master-pdf', array_merge($this->masterData($return), [
                'return' => $return,
                'signoff' => $signoff,
            ]))->setPaper('A4', 'portrait');
            $filename = 'Return_' . $return->return_code . '_' . date('Y-m-d') . '.pdf';
        } else {
            $lines = ReturnClient::forReturn($return->return_code);
            $statement = $this->statements->statement($return, $lines, null, $part);
            $landlordName = $return->landlord_name
                ?: DB::table('sys_pm_clients')->where('reference_number', $return->landlord_code)->value('names');
            $propertyName = $return->property_name
                ?: DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('property_name');
            $exportInfo = $this->exportInfo($return, $propertyName, $part);

            $propertyDisplay = $propertyName
                ? trim($propertyName . ' - ' . ($return->property_code ?? ''))
                : ($return->property_code ?? '-');
            $landlordDisplay = $landlordName
                ? trim($landlordName . ' (' . ($return->landlord_code ?? '') . ')')
                : ($return->landlord_code ?? '-');

            $data = $statement + compact('return', 'signoff', 'propertyDisplay', 'landlordDisplay', 'exportInfo');

            $pdf = Pdf::loadView($part === ReturnStatementService::PART_UTILITY ? 'property.processed-returns.utility-pdf' : 'property.processed-returns.pdf', $data)
                ->setPaper('A4', 'landscape');
            $filename = $exportInfo['filename_stem'] . '.pdf';
        }

        $pdf->setOption(['enable_font_subsetting' => true]);

        // Render first so total page count is accurate, then draw page numbers.
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        $this->addPdfPageNumbers($dompdf);

        $content = $dompdf->output();

        return ['content' => $password === null ? $content : $this->lock($content, $password), 'filename' => $filename];
    }

    /**
     * Lock a finished PDF with a password (AES). Dompdf's own encryption is not used: it breaks searching and copying
     * of the text.
     *
     * @param string $content the unlocked PDF
     * @param string $password needed to open it
     */
    protected function lock(string $content, string $password): string {
        $pdf = new Fpdi();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        // The list is what is NOT allowed. A random owner password, so the opening password does not remove the lock
        $pdf->SetProtection(['modify', 'annot-forms', 'fill-forms', 'assemble'], $password, Str::random(32), 2);

        $pages = $pdf->setSourceFile(StreamReader::createByString($content));
        for ($page = 1; $page <= $pages; $page++) {
            $template = $pdf->importPage($page);
            $size = $pdf->getTemplateSize($template);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($template);
        }

        return $pdf->Output('', 'S');
    }

    /**
     * Who prepared, checked and approved the return.
     *
     * @param ReturnSummary $return
     */
    public function signoffData(ReturnSummary $return): array
    {
        return [
            'prepared' => [
                'name' => $return->prepared_by ?: '-',
                'date' => $this->formatSignoffDate($return->prepared_date),
            ],
            'checked' => [
                'name' => $return->checked_by ?: '-',
                'date' => $this->formatSignoffDate($return->checked_date),
            ],
            'approved' => [
                'name' => $return->approved_by ?: '-',
                'date' => $this->formatSignoffDate($return->approved_date),
            ],
        ];
    }

    /**
     * The lines and totals of a merged return.
     *
     * @param ReturnSummary $return
     */
    public function masterData(ReturnSummary $return): array
    {
        $lines = ReturnClient::where('return_code', $return->return_code)
            ->orderBy('source_date')
            ->orderBy('transaction_date')
            ->orderBy('entry_type')
            ->orderBy('transaction_ref')
            ->orderBy('narration')
            ->get();

        $credits = [];
        $otherReceipts = [];
        $debits = [];
        $totalCredits = 0.0;
        $totalOtherReceipts = 0.0;
        $totalDebits = 0.0;

        foreach ($lines as $line) {
            $amount = (float) ($line->net_amount ?? $line->amount_payable_landlord ?? 0);
            $item = [
                'narration' => $line->narration ?: ($line->entry_type ?: $line->entry_description ?: '-'),
                'ref' => $line->transaction_ref ?: '-',
                'amount' => $amount,
                'date' => $line->source_date
                    ? $line->source_date->format('d-m-Y')
                    : (!empty($line->transaction_date) ? date('d-m-Y', strtotime((string) $line->transaction_date)) : '-'),
                'sort_date' => $line->source_date
                    ? $line->source_date->format('Y-m-d')
                    : (!empty($line->transaction_date) ? date('Y-m-d', strtotime((string) $line->transaction_date)) : '9999-12-31'),
            ];

            $narrationText = strtoupper(trim((string) ($line->narration ?: $line->entry_type ?: $line->entry_description ?: '')));

            if (str_starts_with(strtoupper(trim((string) $line->entry_type)), 'OTHER RECEIPTS') || str_contains($narrationText, 'OPENING AT START OF MONTH')) {
                $otherReceipts[] = $item;
                $totalOtherReceipts += $amount;
                continue;
            }

            if (strtoupper((string) $line->dr_cr) === 'DR') {
                $debits[] = $item;
                $totalDebits += $amount;
            } else {
                $credits[] = $item;
                $totalCredits += $amount;
            }
        }

        usort($debits, function ($left, $right) {
            return strcmp($left['sort_date'], $right['sort_date']);
        });

        $landlordName = $return->landlord_name
            ?: DB::table('sys_pm_clients')->where('reference_number', $return->landlord_code)->value('names');
        $landlordDisplay = $landlordName
            ? trim($landlordName . ' (' . ($return->landlord_code ?? '') . ')')
            : ($return->landlord_code ?? '-');

        $isMaster = ($return->return_type === 'MASTERRETURN');
        if ($isMaster) {
            $childCodes = !empty($return->transaction_ref)
                ? array_filter(array_map('trim', explode(',', $return->transaction_ref)))
                : [];

            $childQuery = DB::table('cb_returns_summary as rs')
                ->leftJoin('sys_pm_properties as p', 'p.reference_number', '=', 'rs.property_code');
            if (!empty($childCodes)) {
                $childQuery->whereIn('rs.return_code', $childCodes);
            } else {
                $childQuery->where('rs.return_type', 'MAINRETURN')
                    ->where('rs.landlord_code', $return->landlord_code)
                    ->where('rs.year', $return->year)
                    ->where('rs.month', $return->month);
            }
            $children = $childQuery->select('rs.property_code', 'p.property_name')
                ->orderBy('rs.property_code')
                ->get();

            $propertyDisplay = $children
                ->map(fn($c) => trim(($c->property_name ? $c->property_name . ' - ' : '') . (string) $c->property_code))
                ->filter()
                ->implode(', ') ?: '-';
        } else {
            $propertyName = $return->property_name
                ?: DB::table('sys_pm_properties')->where('reference_number', $return->property_code)->value('property_name');
            $propertyDisplay = $propertyName
                ? trim($propertyName . ' - ' . ($return->property_code ?? ''))
                : ($return->property_code ?? '-');
        }

        return [
            'credits' => $credits,
            'otherReceipts' => $otherReceipts,
            'debits' => $debits,
            'totals' => [
                'credits' => $totalCredits,
                'other_receipts' => $totalOtherReceipts,
                'debits' => $totalDebits,
                'amount_payable' => ($totalCredits + $totalOtherReceipts) - $totalDebits,
                'amount_paid' => (float) ($return->amount_paid ?? 0),
                'balance' => (($totalCredits + $totalOtherReceipts) - $totalDebits) - (float) ($return->amount_paid ?? 0),
            ],
            'landlordName' => $landlordDisplay,
            'propertyName' => $propertyDisplay,
            'monthLabel' => date('F Y', strtotime(sprintf('%04d-%02d-01', (int) $return->year, (int) $return->month))),
        ];
    }

    /**
     * The title and file name of a property return.
     *
     * @param ReturnSummary $return
     * @param string|null $propertyName
     * @param string $part
     */
    public function exportInfo(ReturnSummary $return, ?string $propertyName, string $part = ReturnStatementService::PART_ALL): array
    {
        $period = date('F Y', mktime(0, 0, 0, (int) $return->month, 1, (int) $return->year));
        $type = 'Main Return';
        if ($return->return_type === 'UTILITYRETURN') {
            $type = 'Utility Return';
        }
        if ($return->return_type === 'MINIRETURN') {
            $type = str_starts_with($return->return_code, 'RU') ? 'Utility Mini Return' : 'Mini Return';
            if (preg_match('/^RU?([2-9])/i', $return->return_code, $matches)) {
                $type .= ' ' . ((int) $matches[1] - MiniReturnService::FIRST_SEQUENCE + 1);
            } else {
                $type .= ' ' . $return->id;
            }
        }

        // A client who wants two reports gets a rent report and a utility report of the same return
        if ($part === ReturnStatementService::PART_RENT) {
            $type .= ' - Rent Report';
        } elseif ($part === ReturnStatementService::PART_UTILITY) {
            $type .= ' - Utility Report';
        }

        $property = trim($propertyName ?? '') ?: ($return->property_code ?: 'Property ' . $return->id);
        $filenameProperty = str_replace(['<', '>', ':', '"', '/', '\\', '|', '?', '*'], ' ', $property);
        $filenameProperty = preg_replace('/[\s\p{Cc}]+/u', ' ', $filenameProperty);
        $filenameProperty = trim(mb_strcut($filenameProperty, 0, 180, 'UTF-8'), ' .') ?: 'Property ' . $return->id;

        return [
            'title' => "{$property} - {$period} - {$type}",
            'type' => $type,
            'filename_stem' => "{$filenameProperty} - {$period} - {$type}",
        ];
    }

    /**
     * A sign-off date as shown on the return.
     *
     * @param mixed $value
     */
    private function formatSignoffDate($value): string
    {
        if (empty($value)) {
            return '-';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('d-m-Y');
        }

        $timestamp = strtotime((string) $value);
        if ($timestamp === false) {
            return '-';
        }

        return date('d-m-Y', $timestamp);
    }
}
