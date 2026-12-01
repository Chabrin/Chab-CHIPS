<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;

class TenantStatementExport extends DefaultValueBinder implements FromCollection, WithHeadings, WithStyles, WithTitle, WithCustomStartCell, WithCustomValueBinder
{
    public function __construct(private array $data) {}

    public function startCell(): string
    {
        return 'A6';
    }

    public function collection()
    {
        return collect($this->data['statement'])->map(function ($entry) {
            return [
                'date' => $entry['date']?->format('jS M Y') ?? '-',
                'reference' => $entry['reference'],
                'narration' => $entry['narration'],
                'payment_mode' => $entry['payment_mode'],
                'receipt_number' => $entry['receipt_number'],
                'debit' => $entry['debit'] > 0 ? number_format($entry['debit'], 2) : '',
                'credit' => $entry['credit'] > 0 ? number_format($entry['credit'], 2) : '',
                'balance' => number_format($entry['balance'], 2),
            ];
        });
    }

    public function headings(): array
    {
        return [
            'Date',
            'Reference',
            'Narration',
            'Pay Mode',
            'Receipt No.',
            'Dr',
            'Cr',
            'Balance'
        ];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if ($cell->getRow() >= 7 && in_array($cell->getColumn(), ['D', 'E'], true) && $value !== null) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet)
    {
        $tenantInfo = $this->data['tenantInfo'];
        $summary = $this->data['summary'];

        // Set tenant info header
        $sheet->setCellValue('A1', 'TENANT STATEMENT');
        $sheet->mergeCells('A1:H1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->setCellValue('A2', 'Tenant: ' . $tenantInfo['tenant_name']);
        $sheet->mergeCells('A2:H2');
        $sheet->getStyle('A2')->getFont()->setBold(true);

        $sheet->setCellValue('A3', 'Property: ' . $tenantInfo['property_name'] . ' | Unit: ' . $tenantInfo['unit_name']);
        $sheet->mergeCells('A3:H3');

        $sheet->setCellValue('A4', 'Period: ' . $this->data['dateFrom'] . ' to ' . $this->data['dateTo']);
        $sheet->mergeCells('A4:H4');

        if ($summary['opening_balance'] !== null) {
            $sheet->mergeCells('A5:G5');
            $sheet->setCellValue('A5', 'Opening Balance');
            $sheet->setCellValue('H5', number_format($summary['opening_balance'], 2));
            $sheet->getStyle('H5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        // Column widths
        $sheet->getColumnDimension('A')->setWidth(15);
        $sheet->getColumnDimension('B')->setWidth(18);
        $sheet->getColumnDimension('C')->setWidth(35);
        $sheet->getColumnDimension('D')->setWidth(22);
        $sheet->getColumnDimension('E')->setWidth(20);
        $sheet->getColumnDimension('F')->setWidth(15);
        $sheet->getColumnDimension('G')->setWidth(15);
        $sheet->getColumnDimension('H')->setWidth(15);

        // Header row styling
        $sheet->getStyle('A6:H6')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '3598DB']
            ],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000']
                ]
            ]
        ]);

        // Data rows borders and alignment
        $lastRow = 6 + count($this->data['statement']);
        $totalsRow = $lastRow + 1;

        // Totals row values
        $totalDebit = $summary['total_debit'];
        $totalCredit = $summary['total_credit'];
        $closingBalance = $summary['closing_balance'];

        $sheet->mergeCells('A' . $totalsRow . ':E' . $totalsRow);
        $sheet->setCellValue('A' . $totalsRow, 'Closing Balance');
        $sheet->setCellValue('F' . $totalsRow, $totalDebit > 0 ? number_format($totalDebit, 2) : '');
        $sheet->setCellValue('G' . $totalsRow, $totalCredit > 0 ? number_format($totalCredit, 2) : '');
        $sheet->setCellValue('H' . $totalsRow, number_format($closingBalance, 2));

        $sheet->getStyle('A' . $totalsRow . ':H' . $totalsRow)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '3598DB']
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '2a7ab5']
                ]
            ]
        ]);
        $sheet->getStyle('F' . $totalsRow . ':H' . $totalsRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        $sheet->getStyle('A6:H' . $totalsRow)->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'CCCCCC']
                ]
            ]
        ]);

        if ($lastRow >= 7) {
            $sheet->getStyle('F7:H' . $lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle('A' . $lastRow . ':H' . $lastRow)->getFont()->setBold(true);
        }

        return [];
    }

    public function title(): string
    {
        return 'Tenant Statement';
    }

}
