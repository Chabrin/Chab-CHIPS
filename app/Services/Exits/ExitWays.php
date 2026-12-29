<?php

namespace App\Services\Exits;

use App\Models\EmployeeTermination;
use App\Models\ExitWay;
use App\Models\Staff;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The list of ways a staff member can leave: reads it for the exit pages and keeps it for HR (Employee Termination > Ways of leaving).
 *
 * The eleven built-in ways have rules in code behind them (notice for probation, severance for redundancy, what is done when someone dies), so
 * they can be renamed, given another explanation, have notice or documents switched on or off, and be switched off (except the ones the Discipline
 * and probation pages create exits with), but they cannot be deleted. A way HR adds has the plain rules: notice only if HR says so. Nothing already
 * saved changes: a termination record keeps the number it was saved with, so it keeps showing its way even after the way is renamed or switched off.
 */
final class ExitWays
{
    /** @var array<int, array<string, mixed>>|null id => the way, read once per request */
    private ?array $rows = null;

    /**
     * Every way in the order HR sees them, switched-off ones included.
     *
     * @return array<int, array{id: int, key: string, name: string, hint: ?string, expects_notice: bool, requires_documents: bool, sends_clearance_notice: bool, is_active: bool, is_builtin: bool, is_core: bool, sort_order: int}>
     */
    public function all(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $rows = [];
        // The notice to clear needs the fields the exit keeps about it; until they are there no way sends one
        $notices = Schema::hasTable('hr_employment_termination') && Schema::hasColumn('hr_employment_termination', 'clearance_notice_status');
        if (Schema::hasTable('hr_exit_ways')) {
            foreach (ExitWay::orderBy('sort_order')->orderBy('id')->get() as $way) {
                $rows[(int) $way->id] = [
                    'id' => (int) $way->id, 'key' => $way->key, 'name' => $way->name, 'hint' => $way->hint, 'expects_notice' => $way->expects_notice,
                    'requires_documents' => $way->requires_documents, 'sends_clearance_notice' => $notices && $way->sends_clearance_notice,
                    'is_active' => $way->is_active, 'is_builtin' => $way->is_builtin, 'is_core' => $way->is_core, 'sort_order' => $way->sort_order,
                ];
            }
        }

        if ($rows === []) {
            // Before the migration: the ways as they always were, none needing documents
            foreach (ExitTypes::BUILT_IN as $id => [$key, $name, $hint, $notice]) {
                $rows[$id] = [
                    'id' => $id, 'key' => $key, 'name' => $name, 'hint' => $hint, 'expects_notice' => $notice, 'requires_documents' => false, 'sends_clearance_notice' => false, 'is_active' => true,
                    'is_builtin' => true, 'is_core' => in_array($id, [ExitTypes::TERMINATION, ExitTypes::PROBATION], true), 'sort_order' => $id,
                ];
            }
        }

        return $this->rows = $rows;
    }

    public function flush(): void
    {
        $this->rows = null;
    }

    /** @return array<int, int> way number => how many exits were made with it (open, completed or cancelled) */
    public function usage(): array
    {
        if (!Schema::hasTable('hr_employment_termination')) {
            return [];
        }
        $out = [];
        foreach (EmployeeTermination::query()->selectRaw('termination_reason_id as way, count(*) as total')->groupBy('termination_reason_id')->get() as $row) {
            if (is_numeric($row->way)) {
                $out[(int) $row->way] = (int) $row->total;
            }
        }

        return $out;
    }

    // ── HR's edits ─────────────────────────────────────────────────────────

    /** @param array<string, mixed> $input name, hint, expects_notice, requires_documents, sends_clearance_notice, is_active, sort_order */
    public function create(array $input): ExitWay
    {
        $data = $this->checked($input, null);
        $way = ExitWay::create([
            'key' => $this->freeKey($data['name']), 'name' => $data['name'], 'hint' => $data['hint'], 'expects_notice' => $data['expects_notice'],
            'requires_documents' => $data['requires_documents'], 'is_active' => $data['is_active'], 'is_builtin' => false, 'is_core' => false,
            'sort_order' => $data['sort_order'] ?? ((int) ExitWay::max('sort_order') + 1),
        ] + $this->noticeField($data));
        $this->flush();

        return $way;
    }

    /** @param array<string, mixed> $input */
    public function update(ExitWay $way, array $input): ExitWay
    {
        $data = $this->checked($input, $way);
        if (!$data['is_active'] && $way->is_core) {
            throw ValidationException::withMessages(['is_active' => ["{$way->name} is used by other pages, so it cannot be switched off."]]);
        }
        $changes = ['name' => $data['name'], 'hint' => $data['hint'], 'expects_notice' => $data['expects_notice'], 'requires_documents' => $data['requires_documents'], 'is_active' => $data['is_active']]
            + $this->noticeField($data);
        if ($data['sort_order'] !== null) {
            $changes['sort_order'] = $data['sort_order'];
        }
        $way->update($changes);
        $this->flush();

        return $way->refresh();
    }

    public function delete(ExitWay $way): void
    {
        if ($way->is_builtin) {
            throw ValidationException::withMessages(['way' => ["{$way->name} is one of the built-in ways, so it cannot be deleted. Switch it off instead."]]);
        }
        $used = ($this->usage()[(int) $way->id] ?? 0) > 0 || (Schema::hasColumn('sys_staff', 'exit_type') && Staff::where('exit_type', $way->key)->exists());
        if ($used) {
            throw ValidationException::withMessages(['way' => ["{$way->name} has been used for an exit, so it cannot be deleted. Switch it off instead and it stays on the old records."]]);
        }
        $way->delete();
        $this->flush();
    }

    /**
     * Checks what HR typed.
     *
     * @return array{name: string, hint: ?string, expects_notice: bool, requires_documents: bool, sends_clearance_notice: bool, is_active: bool, sort_order: ?int}
     */
    private function checked(array $input, ?ExitWay $existing): array
    {
        $errors = [];
        $name = trim(preg_replace('/\s+/', ' ', (string) ($input['name'] ?? '')));
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Give the way of leaving a name, for example Dismissal for absence.';
        } elseif (mb_strlen($name) > 80) {
            $errors['name'] = 'Keep the name under 80 characters.';
        } elseif (ExitWay::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->when($existing, fn ($query) => $query->where('id', '!=', $existing->id))->exists()) {
            $errors['name'] = "There is already a way of leaving called {$name}.";
        }

        $hint = trim((string) ($input['hint'] ?? ''));
        if (mb_strlen($hint) > 255) {
            $errors['hint'] = 'Keep the explanation under 255 characters.';
        }

        $order = $input['sort_order'] ?? null;
        if ($order !== null && $order !== '' && (!is_numeric($order) || (int) $order < 0 || (int) $order > 65000)) {
            $errors['sort_order'] = 'The order must be a number from 0 to 65000.';
        }

        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($message) => [$message], $errors));
        }

        return [
            'name' => $name,
            'hint' => $hint !== '' ? $hint : null,
            'expects_notice' => filter_var($input['expects_notice'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'requires_documents' => filter_var($input['requires_documents'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'sends_clearance_notice' => filter_var($input['sends_clearance_notice'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'is_active' => filter_var($input['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'sort_order' => $order === null || $order === '' ? null : (int) $order,
        ];
    }

    /** The notice switch, saved only once the column is there (before the migration the way list works as it did). @return array<string, bool> */
    private function noticeField(array $data): array
    {
        return Schema::hasColumn('hr_exit_ways', 'sends_clearance_notice') ? ['sends_clearance_notice' => $data['sends_clearance_notice']] : [];
    }

    /** A key for the staff record that nothing else has: the name in lower case with underscores, numbered if it is taken. */
    private function freeKey(string $name): string
    {
        $base = Str::limit(Str::slug($name, '_'), 50, '') ?: 'way';
        $key = $base;
        for ($i = 2; ExitWay::where('key', $key)->exists(); $i++) {
            $key = $base . '_' . $i;
        }

        return $key;
    }
}
