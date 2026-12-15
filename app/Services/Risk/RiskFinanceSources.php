<?php

namespace App\Services\Risk;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The finance figures the system already holds, read from the modules that own them so nobody has to type them in:
 *
 *   - income: the commission the Returns module records on each return. The rule is the one the Accounts returns status report uses: master
 *     returns are left out (they repeat the returns merged into them) and a return counts once it is approved or paid;
 *   - staff costs: gross pay from payroll, and the employer's side of the statutory costs worked out from it. The employer pays the same NSSF
 *     and the same Housing Levy as the employee, plus the NITA levy of a fixed amount per payslip.
 *
 * Everything else the scorecard needs (company expenses, premiums, training and recruitment costs, the benefit of training) is not held anywhere
 * in the system, so it stays typed in under Finance Inputs. {@see RiskFinance::GUIDE} says why for each figure.
 *
 * This only reads. The Returns module belongs to another developer and is never changed from here.
 */
class RiskFinanceSources
{
    /** The NITA levy an employer pays for each employee each month, in KES. */
    public function nitaPerPayslip(): float
    {
        return (float) config('risk.nita_per_employee_month', 50.0);
    }

    /**
     * Commission on approved and paid returns, by the month the return covers.
     *
     * @return array<string, float> "2026-10" => KES, for the months that have any
     */
    public function commissionByMonth(CarbonInterface $from, CarbonInterface $to): array
    {
        if (!Schema::hasTable('cb_returns_summary') || !Schema::hasColumn('cb_returns_summary', 'commission_amount')) {
            return [];
        }

        $rows = DB::table('cb_returns_summary')
            ->where(fn ($q) => $q->whereNull('return_type')->orWhere('return_type', '!=', 'MASTERRETURN'))
            ->where(fn ($q) => $q->where('paid_status', 1)->orWhere('approved_status', 1))
            ->whereRaw('(CAST(year AS INTEGER) * 100 + CAST(month AS INTEGER)) BETWEEN ? AND ?', [(int) $from->format('Ym'), (int) $to->format('Ym')])
            ->selectRaw('CAST(year AS INTEGER) AS y, CAST(month AS INTEGER) AS m, SUM(COALESCE(commission_amount, 0)) AS total')
            ->groupByRaw('CAST(year AS INTEGER), CAST(month AS INTEGER)')
            ->get();

        $byMonth = [];
        foreach ($rows as $row) {
            if ((float) $row->total > 0) {
                $byMonth[sprintf('%04d-%02d', $row->y, $row->m)] = (float) $row->total;
            }
        }
        ksort($byMonth);

        return $byMonth;
    }

    /**
     * Payroll for the months from the first of the first month to the end date: gross pay, the employee's NSSF and Housing Levy (the employer
     * pays the same) and the number of payslips (the NITA levy is charged on each).
     *
     * @return array<string, array{gross: float, nssf: float, housing_levy: float, payslips: int}> "2026-10" => figures, for the months that have payslips
     */
    public function payrollByMonth(CarbonInterface $from, CarbonInterface $to): array
    {
        if (!Schema::hasTable('sys_hr_payroll_summary')) {
            return [];
        }
        $columns = Schema::getColumnListing('sys_hr_payroll_summary');
        $sum = fn (string $column) => in_array($column, $columns, true) ? "SUM(COALESCE({$column}, 0))" : '0';

        $rows = DB::table('sys_hr_payroll_summary')
            ->whereDate('period', '>=', $from->startOfMonth()->toDateString())->whereDate('period', '<=', $to->toDateString())
            ->selectRaw("period, {$sum('total_earnings')} AS gross, {$sum('nssf')} AS nssf, {$sum('housing_levy')} AS housing_levy, COUNT(*) AS payslips")
            ->groupBy('period')->get();

        $byMonth = [];
        foreach ($rows as $row) {
            $key = CarbonImmutable::parse($row->period)->format('Y-m');
            $byMonth[$key] = [
                'gross' => ($byMonth[$key]['gross'] ?? 0.0) + (float) $row->gross, 'nssf' => ($byMonth[$key]['nssf'] ?? 0.0) + (float) $row->nssf,
                'housing_levy' => ($byMonth[$key]['housing_levy'] ?? 0.0) + (float) $row->housing_levy, 'payslips' => ($byMonth[$key]['payslips'] ?? 0) + (int) $row->payslips,
            ];
        }
        ksort($byMonth);

        return $byMonth;
    }

    /**
     * What the employer spends on staff over the months, from payroll alone: gross pay, employer NSSF, employer Housing Levy and NITA. Null when
     * payroll has nothing for them.
     *
     * @return array{gross: float, employer_nssf: float, employer_housing_levy: float, nita: float, total: float, payslips: int}|null
     */
    public function staffCosts(CarbonInterface $from, CarbonInterface $to): ?array
    {
        $months = $this->payrollByMonth($from, $to);
        $gross = array_sum(array_column($months, 'gross'));
        if ($gross <= 0) {
            return null;
        }
        $payslips = (int) array_sum(array_column($months, 'payslips'));
        $nssf = (float) array_sum(array_column($months, 'nssf'));
        $levy = (float) array_sum(array_column($months, 'housing_levy'));
        $nita = $payslips * $this->nitaPerPayslip();

        return ['gross' => (float) $gross, 'employer_nssf' => $nssf, 'employer_housing_levy' => $levy, 'nita' => $nita, 'total' => (float) $gross + $nssf + $levy + $nita, 'payslips' => $payslips];
    }

    /**
     * What the system supplies for one month, for the Finance Inputs page: label, amount (null when the system has nothing for the month) and
     * where it comes from.
     *
     * @return array<int, array{key: string, label: string, amount: ?float, source: string}>
     */
    public function forMonth(string $yearMonth): array
    {
        $month = CarbonImmutable::createFromFormat('!Y-m', $yearMonth)->startOfMonth();
        $commission = $this->commissionByMonth($month, $month->endOfMonth())[$yearMonth] ?? null;
        $costs = $this->staffCosts($month, $month->endOfMonth());

        return [
            ['key' => 'commission', 'label' => 'Income: commission on returns', 'amount' => $commission,
                'source' => 'The Returns module: commission on the approved and paid returns for the month. Master returns are left out, because they repeat the returns merged into them.'],
            ['key' => 'gross_pay', 'label' => 'Gross pay', 'amount' => $costs['gross'] ?? null, 'source' => 'Payroll: the gross pay of every payslip for the month.'],
            ['key' => 'employer_nssf', 'label' => 'Employer NSSF', 'amount' => $costs['employer_nssf'] ?? null, 'source' => 'Worked out from payroll: the employer pays the same NSSF as the employee.'],
            ['key' => 'employer_housing_levy', 'label' => 'Employer Housing Levy', 'amount' => $costs['employer_housing_levy'] ?? null, 'source' => 'Worked out from payroll: the employer pays the same Housing Levy as the employee.'],
            ['key' => 'nita', 'label' => 'NITA levy', 'amount' => $costs['nita'] ?? null,
                'source' => 'Worked out from payroll: KES ' . rtrim(rtrim(number_format($this->nitaPerPayslip(), 2), '0'), '.') . ' for each payslip' . ($costs ? ' (' . $costs['payslips'] . ' this month)' : '') . '.'],
        ];
    }
}
