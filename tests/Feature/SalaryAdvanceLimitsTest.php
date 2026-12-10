<?php

namespace Tests\Feature;

use App\Models\SalaryAdvanceSetting;
use App\Services\DeductionLimits;
use App\Services\SalaryAdvances\AdvanceLimits;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Salary advances, slice 1: how much can be given. The company rule (all deductions within two-thirds of basic pay) and the two legal
 * limits payroll already enforces, with the largest advance that passes all of them, and the larger one an emergency override allows.
 */
class SalaryAdvanceLimitsTest extends TestCase
{
    public function test_the_lower_of_the_company_rule_and_the_half_rule_wins(): void
    {
        // Basic 30,000 with nothing else on top, 4,000 of tax and statutory items:
        // company rule 20,000 - 4,000 = 16,000; half rule (30,000 - 4,000) / 2 = 13,000
        $limits = AdvanceLimits::calculate(30000, 30000, 4000, 0);

        $this->assertSame(13000.0, $limits['normal_max']);
        $this->assertSame('loan_half', $limits['binding']);
        $this->assertSame(13000.0, $limits['override_max'], 'the override cannot go past the legal half rule');
    }

    public function test_the_company_rule_wins_when_basic_is_much_lower_than_gross(): void
    {
        // Basic 20,000 and 20,000 of allowances, 6,000 of deductions: two-thirds of basic leaves 13,333.33 - 6,000
        $limits = AdvanceLimits::calculate(40000, 20000, 6000, 0);

        $this->assertSame(7333.33, $limits['normal_max']);
        $this->assertSame('deduction_share', $limits['binding']);
        $this->assertSame(17000.0, $limits['override_max'], 'an emergency can go up to the legal half rule: (40,000 - 6,000) / 2');
    }

    public function test_a_company_loan_already_being_repaid_takes_room_from_the_half_rule(): void
    {
        // 7,000 of deductions, 3,000 of them a loan. Half rule: (30,000 - 4,000) / 2 = 13,000, less the 3,000 loan = 10,000
        $limits = AdvanceLimits::calculate(30000, 30000, 7000, 3000);

        $this->assertSame(10000.0, $limits['normal_max']);
        $this->assertSame('loan_half', $limits['binding']);
    }

    public function test_nothing_can_be_given_when_the_month_is_already_over_a_limit(): void
    {
        $limits = AdvanceLimits::calculate(30000, 30000, 21000, 0);

        $this->assertSame(0.0, $limits['normal_max']);
        $this->assertSame(0.0, $limits['override_max']);
    }

    public function test_the_share_of_basic_and_an_extra_cap_come_from_the_settings(): void
    {
        // HR sets 75% of basic: 22,500 - 4,000 = 18,500 and the half rule is still 13,000, so the half rule still wins
        $this->assertSame(13000.0, AdvanceLimits::calculate(30000, 30000, 4000, 0, 75.0)['normal_max']);
        // HR sets 50%: 15,000 - 4,000 = 11,000, now the company rule is the lower one
        $half = AdvanceLimits::calculate(30000, 30000, 4000, 0, 50.0);
        $this->assertSame(11000.0, $half['normal_max']);
        $this->assertSame('deduction_share', $half['binding']);
        // An extra cap of 30% of basic: no single advance over 9,000
        $capped = AdvanceLimits::calculate(30000, 30000, 4000, 0, null, 30.0);
        $this->assertSame(9000.0, $capped['normal_max']);
        $this->assertSame('max_percent', $capped['binding']);
        $this->assertSame(13000.0, $capped['override_max'], 'the extra cap is a company rule, so an emergency lifts it too');
    }

    /** The largest advance has to be one payroll accepts, and a cent more has to be one payroll refuses. */
    public function test_the_largest_advance_is_exactly_what_the_legal_check_in_payroll_accepts(): void
    {
        mt_srand(20261209);
        $checked = 0;
        for ($i = 0; $i < 400; $i++) {
            $gross = round(mt_rand(1500000, 20000000) / 100, 2);
            $basic = round($gross * mt_rand(40, 100) / 100, 2);
            $deductions = round($gross * mt_rand(0, 60) / 100, 2);
            $loans = round(min($deductions, $gross * mt_rand(0, 25) / 100), 2);
            $others = round($deductions - $loans, 2);

            $items = fn (float $advance) => array_values(array_filter([
                $loans > 0 ? ['id' => 1, 'name' => 'Loan', 'kind' => 'salary_advance', 'amount' => $loans] : null,
                ['id' => 2, 'name' => 'Advance', 'kind' => 'salary_advance', 'amount' => $advance],
            ]));
            // Only months that are inside the limits before the advance are worth asking about
            if (!DeductionLimits::check($gross, $others, $items(0.0))['ok']) {
                continue;
            }

            $max = AdvanceLimits::calculate($gross, $basic, $deductions, $loans)['override_max'];
            $this->assertTrue(DeductionLimits::check($gross, $others, $items($max))['ok'], "gross $gross, deductions $deductions, loans $loans: $max should pass");
            $this->assertFalse(DeductionLimits::check($gross, $others, $items(round($max + 0.01, 2)))['ok'], "gross $gross, deductions $deductions, loans $loans: " . round($max + 0.01, 2) . ' should not pass');
            $checked++;
        }
        $this->assertGreaterThan(100, $checked, 'enough months were really checked');
    }

    public function test_the_settings_fall_back_to_the_agreed_defaults_and_can_be_changed(): void
    {
        // No settings table yet: the agreed design applies
        $this->assertFalse(Schema::hasTable('sys_hr_salary_advance_settings'));
        $this->assertSame(15, SalaryAdvanceSetting::openDay());
        $this->assertNull(SalaryAdvanceSetting::deductionPercent());
        $this->assertTrue(SalaryAdvanceSetting::emergenciesEnabled());
        $this->assertNull(SalaryAdvanceSetting::maxPercentOfBasic());
        $this->assertFalse(SalaryAdvanceSetting::probationEligible());

        (require database_path('migrations/2026_12_09_100000_create_salary_advance_tables.php'))->up();

        SalaryAdvanceSetting::put(SalaryAdvanceSetting::OPEN_DAY, 20);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::DEDUCTION_PERCENT, '60');
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::EMERGENCIES, false);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::PROBATION, true);
        $this->assertSame(20, SalaryAdvanceSetting::openDay());
        $this->assertSame(60.0, SalaryAdvanceSetting::deductionPercent());
        $this->assertFalse(SalaryAdvanceSetting::emergenciesEnabled());
        $this->assertTrue(SalaryAdvanceSetting::probationEligible());

        // Blank goes back to the default; a day that not every month has, or a percent that makes no sense, is ignored
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::DEDUCTION_PERCENT, '');
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::OPEN_DAY, 31);
        SalaryAdvanceSetting::put(SalaryAdvanceSetting::MAX_PERCENT, '250');
        $this->assertNull(SalaryAdvanceSetting::deductionPercent());
        $this->assertSame(15, SalaryAdvanceSetting::openDay());
        $this->assertNull(SalaryAdvanceSetting::maxPercentOfBasic());
    }

    public function test_the_messages_name_the_limit_that_stopped_the_amount(): void
    {
        $limits = AdvanceLimits::calculate(40000, 20000, 6000, 0);

        $this->assertStringContainsString('two-thirds of basic pay', AdvanceLimits::bindingMessage($limits));
        $this->assertStringContainsString('half of the pay left', AdvanceLimits::bindingMessage($limits, true));
    }
}
