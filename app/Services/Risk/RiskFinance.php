<?php

namespace App\Services\Risk;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * The finance figures that are typed in, once a month. The system already supplies income (commission from the Returns module) and the staff
 * costs in payroll (see RiskFinanceSources), so what is left here is only what no module holds. For each figure GUIDE says why it has to be
 * typed; the page shows that next to the box. A figure typed for a month wins over the one the system works out, so HR or the accountant can
 * correct a month. They feed revenue per employee, HC-ROI, HR cost, health care cost, training spend and ROI, and cost per hire.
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

    /** The groups the page shows, and the figures in each. */
    public const GROUPS = [
        'Income' => ['gross_revenue'],
        'Company expenses' => ['total_operating_expenses', 'hr_operating_expenses'],
        'Staff costs' => ['human_capital_expenses'],
        'Health cover' => ['health_insurance_premiums', 'wiba_premiums', 'employees_covered'],
        'Training' => ['training_costs', 'training_benefits'],
        'Recruitment' => ['recruitment_internal', 'recruitment_external'],
    ];

    /**
     * Why each figure is typed in rather than read from the system. replaces: the system works out a figure itself, and what is typed only
     * replaces it for that month (so it is normally left empty).
     */
    public const GUIDE = [
        'gross_revenue' => ['replaces' => true, 'label' => 'Total income, to replace the commission figure',
            'why' => 'Income is read from the Returns module (commission on approved and paid returns), so leave this empty unless the company also had income that is not commission, for example valuation fees. The system records no other income. A figure typed here replaces the commission figure for the month, so enter the total.'],
        'total_operating_expenses' => ['replaces' => false, 'label' => 'Total operating expenses',
            'why' => 'The system does not record the company\'s expenses. The accounts ledger has expense accounts, but nothing is posted to them: it holds only rent collections and commission. HC-ROI needs this figure.'],
        'hr_operating_expenses' => ['replaces' => false, 'label' => 'HR department operating expenses (besides salaries)',
            'why' => 'Same reason: the system does not record the company\'s expenses. HR salaries are read from payroll, so only the other HR costs are typed.'],
        'human_capital_expenses' => ['replaces' => true, 'label' => 'Total human capital expenses, to replace the system total',
            'why' => 'Normally empty. The system adds up gross pay, the employer\'s NSSF and Housing Levy and NITA from payroll, plus the premiums and training costs below. Type a figure only to replace that total for the month.'],
        'health_insurance_premiums' => ['replaces' => false, 'label' => 'Private health insurance premiums',
            'why' => 'No insurance policy or premium is recorded anywhere in the system.'],
        'wiba_premiums' => ['replaces' => false, 'label' => 'WIBA cover premiums',
            'why' => 'No insurance policy or premium is recorded anywhere in the system.'],
        'employees_covered' => ['replaces' => false, 'label' => 'Employees signed up for health care',
            'why' => 'Nothing in the system says who is on the health cover.'],
        'training_costs' => ['replaces' => false, 'label' => 'Training costs',
            'why' => 'Training sessions are recorded under Learning and Development, but what each one cost is not.'],
        'training_benefits' => ['replaces' => false, 'label' => 'Financial benefits from training',
            'why' => 'The benefit of training is a judgement, not something the system records. Until it is typed, Training ROI stays "Needs data".'],
        'recruitment_internal' => ['replaces' => false, 'label' => 'Internal recruitment costs (staff time, vetting, background checks, interviews)',
            'why' => 'There is no recruitment record in the system (the Vacancies menu entry has no page behind it), so nothing holds what hiring cost.'],
        'recruitment_external' => ['replaces' => false, 'label' => 'External recruitment costs (agency fees, adverts)',
            'why' => 'There is no recruitment record in the system, so nothing holds what hiring cost.'],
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
