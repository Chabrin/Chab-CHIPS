<?php

namespace App\Exports;

use App\Services\AkibaUploads;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The sheet Akiba fills in each month (UAT A11): four columns, one row for each deduction, and a second sheet saying how to fill it in.
 * It is kept simple and stable so Akiba's own system can produce the same file later.
 */
class AkibaTemplateExport implements WithMultipleSheets
{
    public function sheets(): array
    {
        return [
            new class implements FromArray, WithTitle, WithStyles, WithColumnFormatting, ShouldAutoSize {
                public function array(): array
                {
                    return [AkibaUploads::HEADINGS];
                }

                public function title(): string
                {
                    return 'Akiba deductions';
                }

                public function styles(Worksheet $sheet): array
                {
                    return [1 => ['font' => ['bold' => true]]];
                }

                public function columnFormats(): array
                {
                    // Staff numbers such as C-001 or 007 stay as typed
                    return ['A' => NumberFormat::FORMAT_TEXT, 'C' => NumberFormat::FORMAT_TEXT];
                }
            },
            new class implements FromArray, WithTitle, ShouldAutoSize {
                public function array(): array
                {
                    return [
                        ['How to fill in the Akiba deductions sheet'],
                        [''],
                        ['Fill the sheet called "Akiba deductions", one row for each deduction. Keep the four headings in the first row.'],
                        ['Staff Number: the staff number as it is on the staff record, for example C-001 or 219.'],
                        ['Staff Name: the staff member\'s name. The words can be in any order.'],
                        ['Type: write "Loan repayment" or "Contribution".'],
                        ['Amount for the month: the amount in KES for this month only, for example 2500 or 2,500.00. It must be more than zero.'],
                        ['A person who has both a loan repayment and a contribution has two rows, one for each type.'],
                        ['The same staff number and type must not appear twice.'],
                        ['HR checks every row before anything is applied. A row with a problem is listed with its row number.'],
                    ];
                }

                public function title(): string
                {
                    return 'How to fill it in';
                }
            },
        ];
    }
}
