<?php

namespace Tests\Unit;

use App\Services\WaterBillingService;
use PHPUnit\Framework\TestCase;

class WaterBillingPolicyTest extends TestCase
{
    public function test_previous_month_uses_previous_consumption_period_and_full_collection(): void {
        $this->assertSame('2026-12-01', WaterBillingService::billPeriod('previous', '2027-01-01'));
        $this->assertSame('2026-11-01', WaterBillingService::billPeriod('previous', '2026-12-01'));
        $this->assertSame('fully_collected', WaterBillingService::paymentRule('previous', 'advance'));
    }
    public function test_current_month_water_is_advance_payable(): void {
        $this->assertSame('2026-12-01', WaterBillingService::billPeriod('current', '2026-12-01'));
        $this->assertSame('advance', WaterBillingService::paymentRule('current', 'fully_collected'));
    }
    public function test_fixed_water_supports_either_return_policy(): void {
        $this->assertSame('2026-12-01', WaterBillingService::billPeriod('fixed', '2026-12-01'));
        $this->assertSame('advance', WaterBillingService::paymentRule('fixed', 'advance'));
        $this->assertSame('fully_collected', WaterBillingService::paymentRule('fixed', 'fully_collected'));
    }
    public function test_water_bill_classification_does_not_match_rent_or_deposit(): void {
        $this->assertTrue(WaterBillingService::isWater((object)['billing_code'=>'0003','item_name'=>'Water Bill']));
        $this->assertFalse(WaterBillingService::isWater((object)['billing_code'=>'0024','item_name'=>'RENT']));
        $this->assertFalse(WaterBillingService::isWater((object)['billing_code'=>'0006','item_name'=>'Water Deposit']));
    }
}
