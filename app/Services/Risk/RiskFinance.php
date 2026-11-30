<?php

namespace App\Services\Risk;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The figures that come from accounts, not from HR, entered once a month: revenue, expenses, premiums, training and recruitment costs. They feed
 * revenue per employee, HC-ROI, HR cost, health care cost, training spend and ROI, and cost per hire. A month with no row simply has no figures.
 */
class RiskFinance
{
    public const FIELDS = [
        'gross_revenue' => 'Gross corporate revenue',
        'total_operating_expenses' => 'Total operating expenses',
        'hr_operating_expenses' => 'HR department operating expenses (besides salaries)',
        'human_capital_expenses' => 'Total human capital expenses (only if different from the payroll figure)',
        'health_insurance_premiums' => 'Private health insurance premiums',
        'wiba_premiums' => 'WIBA cover premiums',
        'training_costs' => 'Training costs',
        'training_benefits' => 'Financial benefits from training',
        'recruitment_internal' => 'Internal recruitment costs (staff time, vetting, background checks, interviews)',
        'recruitment_external' => 'External recruitment costs (agency fees, adverts)',
    ];

    public function tableExists(): bool
    {
        return Schema::hasTable('risk_finance_inputs');
    }

    /** The months of the period that have a row. @return Collection<string, object> keyed by "Y-m" */
    public function forPeriod(RiskPeriod $period): Collection
    {
        if (!$this->tableExists()) {
            return collect();
        }

        return DB::table('risk_finance_inputs')->whereDate('month', '>=', $period->from->startOfMonth()->toDateString())->whereDate('month', '<=', $period->to->toDateString())
            ->orderBy('month')->get()->keyBy(fn ($row) => CarbonImmutable::parse($row->month)->format('Y-m'));
    }

    /** Every month entered, newest first. */
    public function all(): Collection
    {
        return $this->tableExists() ? DB::table('risk_finance_inputs')->orderByDesc('month')->get() : collect();
    }

    public function find(string $yearMonth): ?object
    {
        return $this->tableExists() ? DB::table('risk_finance_inputs')->whereDate('month', CarbonImmutable::createFromFormat('!Y-m', $yearMonth)->startOfMonth()->toDateString())->first() : null;
    }

    /** The sum of a figure over the months of the period; null when no month has it. */
    public static function sum(Collection $rows, string $field): ?float
    {
        $values = $rows->pluck($field)->filter(fn ($value) => $value !== null);

        return $values->isEmpty() ? null : (float) $values->sum();
    }

    /**
     * Save one month. Blank figures are kept blank. A month with nothing in it is removed.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(string $yearMonth, array $input, ?int $userId): void
    {
        try {
            $month = CarbonImmutable::createFromFormat('!Y-m', $yearMonth)->startOfMonth();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['month' => ['Choose the month.']]);
        }
        if ($month->gt(CarbonImmutable::today()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => ['The month cannot be in the future.']]);
        }

        $values = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $raw = str_replace(',', '', trim((string) ($input[$field] ?? '')));
            if ($raw === '') {
                $values[$field] = null;

                continue;
            }
            if (!is_numeric($raw) || (float) $raw < 0) {
                throw ValidationException::withMessages([$field => ['Enter an amount, zero or more.']]);
            }
            $values[$field] = round((float) $raw, 2);
        }
        $covered = trim((string) ($input['employees_covered'] ?? ''));
        if ($covered !== '' && (!ctype_digit($covered))) {
            throw ValidationException::withMessages(['employees_covered' => ['Enter a whole number of employees.']]);
        }
        $values['employees_covered'] = $covered === '' ? null : (int) $covered;
        $values['notes'] = trim((string) ($input['notes'] ?? '')) ?: null;

        if (collect($values)->except('notes')->filter(fn ($value) => $value !== null)->isEmpty()) {
            DB::table('risk_finance_inputs')->whereDate('month', $month->toDateString())->delete();

            return;
        }
        DB::table('risk_finance_inputs')->updateOrInsert(['month' => $month->toDateString()], $values + ['entered_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }
}
