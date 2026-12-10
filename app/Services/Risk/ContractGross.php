<?php

namespace App\Services\Risk;

use App\Models\ContractElement;
use App\Models\ContractElementExclusion;
use App\Models\PayrollElement;

/**
 * The gross pay a contract carries for a full month, added up the way the payroll run adds it: basic salary, the earnings on the contract
 * that repeat every month, and the earnings paid to all staff (unless the contract leaves one out, or holds its own amount for it).
 * One-off items, part-month reductions and sick leave are left out, because this is the salary of the job and not one month's pay.
 */
class ContractGross
{
    private const EARNING = '2';

    private const PERCENT_OF_GROSS = 3;

    /**
     * @param  array<int, float>  $basicByContract  basic salary keyed by contract id
     * @return array<int, float>  monthly gross keyed by contract id
     */
    public function monthly(array $basicByContract): array
    {
        if (!$basicByContract) {
            return [];
        }
        $ids = array_keys($basicByContract);
        $rows = ContractElement::with('payrollElement')->whereIn('parent_id', $ids)->get()->groupBy('parent_id');
        $excluded = ContractElementExclusion::whereIn('contract_id', $ids)->get()->groupBy('contract_id');
        $forEveryone = PayrollElement::approved()->where('applies_to', PayrollElement::ALL_STAFF)->where('recurrence', PayrollElement::RECURRING)
            ->where('element_type', self::EARNING)->get()->reject(fn (PayrollElement $element) => $element->isStatutory() || $element->isSystem())->values();

        $gross = [];
        foreach ($basicByContract as $contractId => $basic) {
            $basic = round((float) $basic, 2);
            $total = $basic;
            $onContract = [];
            foreach ($rows->get($contractId, collect()) as $row) {
                $element = $row->payrollElement;
                if (!$element || $element->isSystem() || $element->isOneTime() || $row->isOnce()) {
                    continue;
                }
                $onContract[$element->id] = true;
                if ((string) $element->element_type === self::EARNING) {
                    $total += round((float) $row->amount, 2);
                }
            }

            $left = $excluded->get($contractId, collect())->pluck('element_id')->map(fn ($id) => (int) $id)->all();
            $shared = $forEveryone->reject(fn (PayrollElement $element) => isset($onContract[$element->id]) || in_array((int) $element->id, $left, true));
            foreach ($shared->reject(fn (PayrollElement $element) => (int) $element->formula_id === self::PERCENT_OF_GROSS) as $element) {
                $total += max(0.0, $element->defaultAmount($basic, 0.0));
            }
            // A percentage of gross payment is worked on everything earned before it, the same base for each such item
            $base = $total;
            foreach ($shared->filter(fn (PayrollElement $element) => (int) $element->formula_id === self::PERCENT_OF_GROSS) as $element) {
                $total += max(0.0, $element->defaultAmount($basic, $base));
            }

            $gross[$contractId] = round($total, 2);
        }

        return $gross;
    }
}
