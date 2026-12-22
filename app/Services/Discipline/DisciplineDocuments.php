<?php

namespace App\Services\Discipline;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The files of a case are confidential: they are kept on the private disk and handed out only after a permission check. Files uploaded before
 * this change are still on the public disk until "php artisan discipline:privatise-files --apply" moves them.
 */
class DisciplineDocuments
{
    /** type => [file table, its path column, its name column, parent table, the column pointing at the parent] */
    public const TYPES = [
        'incident' => ['discipline_incident_documents', 'document_path', 'document_name', 'discipline_incident_reports', 'incident_report_id'],
        'evidence' => ['discipline_evidence_files', 'file_path', 'file_name', 'discipline_evidence', 'evidence_id'],
        'witness' => ['discipline_witness_documents', 'document_path', 'document_name', 'discipline_witness_statements', 'witness_statement_id'],
        'show_cause' => ['discipline_show_cause_documents', 'document_path', 'document_name', 'discipline_show_cause_notices', 'show_cause_id'],
        'response' => ['discipline_response_documents', 'document_path', 'document_name', 'discipline_employee_responses', 'response_id'],
        'hearing' => ['discipline_hearing_documents', 'document_path', 'document_name', 'discipline_hearings', 'hearing_id'],
        'outcome' => ['discipline_outcome_documents', 'document_path', 'document_name', 'discipline_outcomes', 'outcome_id'],
    ];

    /** @return array{case_id: int, path: string, name: string}|null */
    public function find(string $type, int $id): ?array
    {
        if (!isset(self::TYPES[$type])) {
            return null;
        }
        [$table, $pathColumn, $nameColumn, $parent, $foreign] = self::TYPES[$type];
        $row = DB::table($table)->join($parent, "{$parent}.id", '=', "{$table}.{$foreign}")->where("{$table}.id", $id)
            ->select("{$table}.{$pathColumn} as path", "{$table}.{$nameColumn} as name", "{$parent}.case_id")->first();

        return $row ? ['case_id' => (int) $row->case_id, 'path' => (string) $row->path, 'name' => (string) $row->name] : null;
    }

    /** The disk a file is on: private, or public for one uploaded before. */
    public function diskOf(string $path): ?string
    {
        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /** A private copy of a file already on the case (used to attach evidence to the show cause letter). */
    public function copy(string $from, string $to): bool
    {
        $disk = $this->diskOf($from);
        if (!$disk) {
            return false;
        }

        return Storage::disk('local')->put($to, Storage::disk($disk)->get($from));
    }
}
