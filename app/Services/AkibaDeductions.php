<?php

namespace App\Services;

use App\Models\AkibaUpload;
use App\Models\AkibaUploadRow;
use App\Models\DocumentType;
use App\Models\EmployeeDocument;

/**
 * What payroll takes for Akiba from one staff member in a month (UAT A11): the amounts on the confirmed upload for that month, as an
 * "Akiba loan repayment" and an "Akiba contribution". Nothing is taken for a month with no confirmed upload.
 */
class AkibaDeductions
{
    /**
     * @return array{loan: float, contribution: float, upload_id: ?int, held: bool}  held: left out because the staff member has no Akiba consent on file
     *         and the setting akiba.require_consent is on
     */
    public function forStaff(int $staffId, int $periodId): array
    {
        $none = ['loan' => 0.0, 'contribution' => 0.0, 'upload_id' => null, 'held' => false];

        $upload = AkibaUpload::where('period_id', $periodId)->confirmed()->latest('id')->first();
        if (!$upload) {
            return $none;
        }

        $rows = AkibaUploadRow::where('upload_id', $upload->id)->where('staff_id', $staffId)->whereNotNull('amount')->get();
        if ($rows->isEmpty()) {
            return $none;
        }

        if (config('akiba.require_consent') && !$this->hasConsent($staffId)) {
            return ['upload_id' => (int) $upload->id, 'held' => true] + $none;
        }

        return [
            'loan' => round((float) $rows->where('type', AkibaUploads::LOAN)->sum('amount'), 2),
            'contribution' => round((float) $rows->where('type', AkibaUploads::CONTRIBUTION)->sum('amount'), 2),
            'upload_id' => (int) $upload->id,
            'held' => false,
        ];
    }

    /** Whether the Akiba consent is attached to the staff member's documents. */
    public function hasConsent(int $staffId): bool
    {
        $typeId = DocumentType::where('name', config('akiba.document_type'))->value('id');

        return $typeId && EmployeeDocument::where('employee_id', $staffId)->where('document_type_id', $typeId)->exists();
    }
}
