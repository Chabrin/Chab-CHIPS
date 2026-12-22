<?php

namespace App\Services\Gratuity;

use App\Models\BonusRequest;
use App\Models\BonusSetting;
use App\Models\Contract;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Gratuity earned on a contract.
 *
 * A contract carries its own terms (see the contract form): whether it earns a gratuity, how it is worked out and the rate. Two ways:
 *  - percent: a percentage of the basic pay earned during the contract, that is the basic pay × the months served × the rate;
 *  - days: a number of days of basic pay for each year served, that is the rate × the daily rate (basic ÷ 30, the same as final dues) × the years served.
 * The months served run from the contract's start to today, or to its end date once that has passed, and part months count by the day (30 to a month).
 * The basic pay used is the contract's current basic pay.
 *
 * Gratuity is earned as the contract runs and paid later: at the end of the contract through a bonus request (basis "gratuity"), or in the final dues
 * when the person leaves. What is owed is what is earned less what has already been asked for or paid through a bonus request, so it is never paid twice.
 */
class Gratuity
{
    public const PERCENT = 'percent';

    public const DAYS = 'days';

    public const BASES = [
        self::PERCENT => 'A percentage of the basic pay earned during the contract',
        self::DAYS => 'Days of basic pay for each year served',
    ];

    /** Whether this database has the gratuity columns yet (they come with a migration), so nothing breaks before it is run. */
    public function ready(): bool
    {
        return Schema::hasTable('sys_hr_employee_contracts') && Schema::hasColumn('sys_hr_employee_contracts', 'gratuity_enabled');
    }

    /** What a new contract's gratuity starts with: the company's default terms. */
    public function defaults(): array
    {
        return BonusSetting::gratuityDefaults();
    }

    /** The contract's terms, or null when it earns no gratuity. @return array{basis: string, rate: float}|null */
    public function terms(object $contract): ?array
    {
        if (!$this->ready() || !($contract->gratuity_enabled ?? false)) {
            return null;
        }
        $basis = (string) ($contract->gratuity_basis ?? '');
        $rate = (float) ($contract->gratuity_rate ?? 0);

        return isset(self::BASES[$basis]) && $rate > 0 ? ['basis' => $basis, 'rate' => $rate] : null;
    }

    /** The terms in words: "25% of the basic pay earned" or "15 days' basic pay for each year served". */
    public function termsText(array $terms): string
    {
        $rate = rtrim(rtrim(number_format($terms['rate'], 2, '.', ''), '0'), '.');

        return $terms['basis'] === self::PERCENT ? "{$rate}% of the basic pay earned" : "{$rate} days' basic pay for each year served";
    }

    /**
     * What a contract has earned by a day (today when none is given), or null when it earns no gratuity.
     *
     * @return array{amount: float, months: float, from: CarbonImmutable, to: CarbonImmutable, basic: float, basis: string, rate: float, terms: string, text: string}|null
     */
    public function earned(object $contract, ?CarbonInterface $asOf = null): ?array
    {
        $terms = $this->terms($contract);
        if ($terms === null || !$contract->date_start) {
            return null;
        }
        $from = CarbonImmutable::parse($contract->date_start->toDateString());
        $day = $asOf ? CarbonImmutable::parse($asOf->toDateString()) : CarbonImmutable::today();
        $to = $contract->date_end && CarbonImmutable::parse($contract->date_end->toDateString())->lessThan($day) ? CarbonImmutable::parse($contract->date_end->toDateString()) : $day;
        $months = $to->lessThan($from) ? 0.0 : $this->months($from, $to);
        $basic = (float) $contract->basic_salary;
        $divisor = max(1, (int) config('exits.dues_days_divisor', 30));

        $amount = $terms['basis'] === self::PERCENT
            ? $basic * $months * $terms['rate'] / 100
            : $terms['rate'] * ($basic / $divisor) * ($months / 12);
        $amount = round($amount, 2);

        $kes = fn (float $value) => 'KES ' . number_format($value, 2);
        $monthsText = rtrim(rtrim(number_format($months, 2, '.', ''), '0'), '.') ?: '0';
        $working = $terms['basis'] === self::PERCENT
            ? "{$kes($basic)} basic × {$monthsText} months × " . rtrim(rtrim(number_format($terms['rate'], 2, '.', ''), '0'), '.') . '%'
            : rtrim(rtrim(number_format($terms['rate'], 2, '.', ''), '0'), '.') . " days × {$kes(round($basic / $divisor, 2))} a day × " . rtrim(rtrim(number_format($months / 12, 2, '.', ''), '0'), '.') . ' years';

        return [
            'amount' => $amount,
            'months' => $months,
            'from' => $from,
            'to' => $to,
            'basic' => $basic,
            'basis' => $terms['basis'],
            'rate' => $terms['rate'],
            'terms' => $this->termsText($terms),
            'text' => 'Contract from ' . $from->format('d M Y') . ' to ' . $to->format('d M Y') . ': ' . $this->termsText($terms) . '. ' . $working . ' = ' . $kes($amount) . '.',
        ];
    }

    /**
     * Months from one day to another, the last day included: whole calendar months, and the days left over as a part of a month of 30 days.
     * 1 Jan to 30 Jun is 6 months; 1 Jan to 15 Mar is 2.5.
     */
    public function months(CarbonImmutable $from, CarbonImmutable $to): float
    {
        $stop = $to->addDay();
        if ($stop->lessThanOrEqualTo($from)) {
            return 0.0;
        }
        $whole = ($stop->year - $from->year) * 12 + ($stop->month - $from->month);
        if ($from->addMonthsNoOverflow($whole)->greaterThan($stop)) {
            $whole--;
        }
        $whole = max(0, $whole);
        $rest = (int) round($from->addMonthsNoOverflow($whole)->floatDiffInDays($stop));

        return $whole + min(30, $rest) / 30;
    }

    /** What has been asked for or paid as gratuity on the contract through bonus requests (waiting or approved). */
    public function requested(int $contractId, ?int $exceptRequestId = null): float
    {
        if (!Schema::hasTable('sys_hr_bonus_requests') || !Schema::hasColumn('sys_hr_bonus_requests', 'contract_id')) {
            return 0.0;
        }

        return round((float) BonusRequest::query()->where('contract_id', $contractId)->where('basis', BonusRequest::BASIS_GRATUITY)
            ->whereIn('status', BonusRequest::ACTIVE)->when($exceptRequestId, fn ($query) => $query->where('id', '!=', $exceptRequestId))->sum('amount'), 2);
    }

    /**
     * What is earned, already requested or paid, and still owed on a contract by a day. Null when it earns no gratuity.
     *
     * @return array{contract: Contract, earned: array, requested: float, owed: float, text: string}|null
     */
    public function position(Contract $contract, ?CarbonInterface $asOf = null, ?int $exceptRequestId = null): ?array
    {
        $earned = $this->earned($contract, $asOf);
        if ($earned === null) {
            return null;
        }
        $requested = $this->requested((int) $contract->id, $exceptRequestId);
        $owed = max(0.0, round($earned['amount'] - $requested, 2));
        $kes = fn (float $value) => 'KES ' . number_format($value, 2);

        return [
            'contract' => $contract,
            'earned' => $earned,
            'requested' => $requested,
            'owed' => $owed,
            'text' => $earned['text'] . ($requested > 0 ? ' Less ' . $kes($requested) . ' already asked for or paid = ' . $kes($owed) . ' owed.' : ''),
        ];
    }

    /**
     * Every contract of a staff member that earns gratuity, with what is owed on each by a day, oldest contract first.
     *
     * @return Collection<int, array{contract: Contract, earned: array, requested: float, owed: float, text: string}>
     */
    public function forStaff(int $staffId, ?CarbonInterface $asOf = null, ?int $exceptRequestId = null): Collection
    {
        if (!$this->ready()) {
            return collect();
        }

        return Contract::where('staff_id', $staffId)->where('gratuity_enabled', true)->where('current_status_id', 5)->orderBy('date_start')->orderBy('id')->get()
            ->map(fn (Contract $contract) => $this->position($contract, $asOf, $exceptRequestId))->filter()->values();
    }

    /**
     * Everyone with gratuity on a current contract, for the Gratuity tab: what is earned so far, what has been asked for or paid, and what is owed.
     *
     * @return Collection<int, array{contract: Contract, earned: array, requested: float, owed: float, text: string}>
     */
    public function overview(?CarbonInterface $asOf = null): Collection
    {
        if (!$this->ready()) {
            return collect();
        }

        return Contract::with('employee')->where('gratuity_enabled', true)->where('current_status_id', 5)
            ->whereHas('employee', fn ($staff) => $staff->whereIn('current_status_id', [1, 4]))->get()
            ->map(fn (Contract $contract) => $this->position($contract, $asOf))->filter()
            ->sortBy(fn (array $row) => $row['contract']->employee?->full_names)->values();
    }
}
