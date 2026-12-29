<?php

namespace Tests\Integration;

use App\Traits\ReturnsPayThresholdTrait;
use App\Traits\ReturnsRentLinesTrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/**
 * Rent paid late: a month's return made again after a later return carried its rent as arrears must not pay that rent a
 * second time. Temporary tables only, as in the other PostgreSQL return tests.
 */
class LateRentRegenerationPostgresTest extends TestCase
{
    use PostgresReturnFixtures;

    private const NOV = 21;
    private const DEC = 22;
    private const JAN = 23;
    private const FEB = 24;

    /**
     * One tenant at 10,000 a month, November paid and December to February unpaid.
     */
    private function seedRent(): void
    {
        DB::statement('ALTER TABLE sys_pm_debtors_invoices ALTER COLUMN date_due TYPE date USING date_due::date');
        DB::statement('ALTER TABLE cb_returns_clients ALTER COLUMN pay_percentage TYPE text');
        DB::statement('ALTER TABLE cb_returns_clients ADD COLUMN IF NOT EXISTS current_balance numeric, ADD COLUMN IF NOT EXISTS total_amount numeric,
            ADD COLUMN IF NOT EXISTS threshold_percentage numeric, ADD COLUMN IF NOT EXISTS payable_status_reason text');
        DB::table('sys_set_invoiceable_items')->where('id', 1)->update(['billing_code' => '0024']);
        DB::table('sys_pm_debtors_invoices')->delete();
        DB::table('cb_returns_clients')->delete();
        foreach ([self::NOV => '2026-11', self::DEC => '2026-12', self::JAN => '2027-01', self::FEB => '2027-02'] as $id => $month) {
            $paid = $id === self::NOV;
            DB::table('sys_pm_debtors_invoices')->insert([
                'id' => $id, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'lease_id' => 2, 'client_id' => 1, 'sla_id' => 3,
                'item_type_id' => 1, 'debtor_type_id' => '2', 'current_status_id' => $paid ? 9 : 1, 'returns_period' => $month . '-01',
                'date_time' => $month . '-01 08:00:00', 'date_due' => $month . '-05', 'created_by' => 1, 'total_amount' => 10000,
                'current_balance' => $paid ? 0 : 10000, 'narration' => 'RENT FOR ' . $month, 'reference_number' => 'RENT-' . $id,
            ]);
        }
    }

    /**
     * Record money received on an invoice.
     */
    private function pay(int $invoiceId, float $amount): void
    {
        $balance = (float) DB::table('sys_pm_debtors_invoices')->where('id', $invoiceId)->value('current_balance') - $amount;
        DB::table('sys_pm_debtors_invoices')->where('id', $invoiceId)->update(['current_balance' => $balance, 'current_status_id' => $balance > 0 ? 8 : 9]);
        DB::table('sys_pm_tenants_payments_invoices')->insert(['invoice_id' => $invoiceId, 'amount_allocated' => $amount, 'trans_date_time' => '2027-02-03', 'date_time' => '2027-02-03']);
    }

    /**
     * Make (or make again) a month's main return: its lines replaced, then the 85% rule, as generation does.
     */
    private function generate(string $period): void
    {
        $generator = new class {
            use ReturnsRentLinesTrait, ReturnsPayThresholdTrait;

            /**
             * Run the two rent steps of generation for property 2.
             */
            public function run(string $period): void
            {
                $date = CarbonImmutable::createFromFormat('!Ym', $period);
                DB::table('cb_returns_clients')->where('return_period', (int) $period)->delete();
                $this->insertRentLines($period, $date->toDateString(), $date->endOfMonth()->format('d-M-Y'), 100, 1, $date->format('F'), $date->year, 2);
                $this->updatePayThresholds($period, $date->toDateString(), $date->subMonth()->toDateString(), 2);
            }
        };
        $generator->run($period);
    }

    private function line(int $invoiceId, string $period): object
    {
        return DB::table('cb_returns_clients')->where('invoice_id', $invoiceId)->where('return_period', (int) $period)->sole();
    }

    private function paidOut(int $invoiceId): float
    {
        return (float) DB::table('cb_returns_clients')->where('invoice_id', $invoiceId)->sum('net_amount');
    }

    public function test_january_made_again_after_february_carried_it_pays_nothing_more(): void
    {
        $this->seedRent();
        $this->generate('202612');
        $this->generate('202701');
        $this->assertSame(10000.0, $this->paidOut(self::DEC));
        $this->assertSame(0.0, $this->paidOut(self::JAN), 'January is withheld while December is unpaid');

        $this->pay(self::DEC, 10000);
        $this->pay(self::JAN, 10000);
        $this->generate('202702');
        $this->assertSame('RENT ARREARS', $this->line(self::JAN, '202702')->entry_type);
        $this->assertSame(10000.0, (float) $this->line(self::JAN, '202702')->net_amount);

        $this->generate('202701');
        $january = $this->line(self::JAN, '202701');
        $this->assertSame('RENT CURRENT', $january->entry_type);
        $this->assertSame(0.0, (float) $january->net_amount);
        $this->assertSame(0.0, (float) $january->commission_amount);
        $this->assertSame(0.0, (float) $january->vat_amount);
        $this->assertSame(10000.0, (float) $january->amount_payable_landlord, 'the statement still shows what was invoiced');
        $this->assertSame(10000.0, $this->paidOut(self::JAN));
    }

    public function test_january_made_again_pays_only_what_february_did_not_carry(): void
    {
        $this->seedRent();
        $this->generate('202612');
        $this->generate('202701');
        $this->pay(self::DEC, 10000);
        $this->pay(self::JAN, 6000);
        $this->generate('202702');
        $this->assertSame(6000.0, (float) $this->line(self::JAN, '202702')->net_amount);

        $this->generate('202701');
        $january = $this->line(self::JAN, '202701');
        $this->assertSame(4000.0, (float) $january->net_amount);
        $this->assertSame(400.0, (float) $january->commission_amount);
        $this->assertSame(64.0, (float) $january->vat_amount);
        $this->assertSame(10000.0, $this->paidOut(self::JAN));

        // Made again in turn, February has nothing more to add than what was collected and not yet passed on
        $this->generate('202702');
        $this->assertSame(2000.0, (float) $this->line(self::JAN, '202702')->net_amount);
        $this->assertLessThanOrEqual(10000.0, $this->paidOut(self::JAN));
    }

    /**
     * December withheld nothing, January withheld because December was unpaid; then December is cleared and part of
     * January paid before February's return is made.
     */
    private function janPaidLate(float $janPaid): void
    {
        $this->seedRent();
        $this->generate('202612');
        $this->generate('202701');
        $this->pay(self::DEC, 10000);
        $this->pay(self::JAN, $janPaid);
        $this->generate('202702');
    }

    /**
     * The tenant pays the rest of January, and March's return is made.
     */
    private function restOfJanuaryThenMarch(float $janPaid): void
    {
        $this->pay(self::JAN, 10000 - $janPaid);
        DB::table('sys_pm_debtors_invoices')->insert([
            'id' => 25, 'property_id' => 2, 'unit_id' => 2, 'tenant_id' => 10, 'lease_id' => 2, 'client_id' => 1, 'sla_id' => 3,
            'item_type_id' => 1, 'debtor_type_id' => '2', 'current_status_id' => 1, 'returns_period' => '2027-03-01',
            'date_time' => '2027-03-01 08:00:00', 'date_due' => '2027-03-05', 'created_by' => 1, 'total_amount' => 10000,
            'current_balance' => 10000, 'narration' => 'RENT FOR 2027-03', 'reference_number' => 'RENT-25',
        ]);
        $this->generate('202703');
    }

    public function test_late_rent_paid_90_percent_is_paid_in_full_and_the_rest_is_not_paid_again(): void
    {
        $this->janPaidLate(9000);
        $january = $this->line(self::JAN, '202702');
        $this->assertSame('RENT ARREARS', $january->entry_type);
        $this->assertSame(10000.0, (float) $january->net_amount);
        $this->assertSame(1000.0, (float) $january->commission_amount);
        $this->assertSame(160.0, (float) $january->vat_amount);
        $this->assertSame(10000.0, (float) $this->line(self::FEB, '202702')->net_amount, 'February passes: January is 90% paid');

        $this->restOfJanuaryThenMarch(9000);
        $this->assertSame(0, DB::table('cb_returns_clients')->where('invoice_id', self::JAN)->where('return_period', 202703)->count());
        $this->assertSame(10000.0, $this->paidOut(self::JAN));
    }

    public function test_late_rent_paid_exactly_85_percent_is_paid_in_full(): void
    {
        $this->janPaidLate(8500);
        $this->assertSame(10000.0, (float) $this->line(self::JAN, '202702')->net_amount);
        $this->assertSame(10000.0, (float) $this->line(self::FEB, '202702')->net_amount);
    }

    public function test_late_rent_paid_below_85_percent_is_paid_as_collected(): void
    {
        $this->janPaidLate(5000);
        $this->assertSame(5000.0, (float) $this->line(self::JAN, '202702')->net_amount);
        $this->assertSame(500.0, (float) $this->line(self::JAN, '202702')->commission_amount);
        $this->assertSame(0.0, (float) $this->line(self::FEB, '202702')->net_amount, 'February is withheld: January is only half paid');

        $this->restOfJanuaryThenMarch(5000);
        $this->assertSame(5000.0, (float) $this->line(self::JAN, '202703')->net_amount);
        $this->assertSame(10000.0, $this->paidOut(self::JAN));
    }

    public function test_months_made_in_order_still_pay_the_whole_invoice(): void
    {
        $this->seedRent();
        // An old return line of an earlier month that happens to carry the same invoice number takes nothing off
        DB::table('cb_returns_clients')->insert(['invoice_id' => self::JAN, 'return_code' => 'R1202501OLD', 'property_id' => 1, 'return_period' => 202501,
            'dr_cr' => 'CR', 'net_amount' => 10000]);
        $this->generate('202612');
        $this->generate('202701');
        $this->pay(self::DEC, 10000);
        $this->pay(self::JAN, 10000);

        $this->generate('202701');
        $this->assertSame(10000.0, (float) $this->line(self::JAN, '202701')->net_amount);
        $this->assertSame(1000.0, (float) $this->line(self::JAN, '202701')->commission_amount);

        $this->generate('202702');
        $this->assertSame(0, DB::table('cb_returns_clients')->where('invoice_id', self::JAN)->where('return_period', 202702)->count());
        $this->assertSame(10000.0, (float) $this->line(self::FEB, '202702')->net_amount);
    }

    /**
     * The invoice the 85% rule looks at is the month before, whatever its due date: December due late in January still
     * counts, and January due before the month starts is not its own previous month.
     */
    public function test_the_previous_month_is_the_month_billed_not_the_due_date(): void
    {
        $this->seedRent();
        DB::table('sys_pm_debtors_invoices')->where('id', self::DEC)->update(['date_due' => '2027-01-10']);
        $this->generate('202701');
        $this->assertSame(0.0, $this->paidOut(self::JAN), 'December is unpaid, though it was due after January began');

        $this->pay(self::DEC, 10000);
        DB::table('sys_pm_debtors_invoices')->where('id', self::JAN)->update(['date_due' => '2026-12-28']);
        $this->generate('202701');
        $this->assertSame(10000.0, $this->paidOut(self::JAN), 'December is cleared; January itself, due in December, is not looked at');
    }

    public function test_a_month_billed_at_nothing_is_passed_over(): void
    {
        $this->seedRent();
        DB::table('sys_pm_debtors_invoices')->where('id', self::DEC)->update(['total_amount' => 0, 'current_balance' => 0, 'current_status_id' => 9]);
        $this->generate('202701');
        $this->assertSame(10000.0, $this->paidOut(self::JAN), 'November, the last month charged, is paid');

        DB::table('sys_pm_debtors_invoices')->where('id', self::NOV)->update(['current_balance' => 10000, 'current_status_id' => 1]);
        $this->generate('202701');
        $this->assertSame(0.0, $this->paidOut(self::JAN), 'November, the last month charged, is unpaid');
    }

    public function test_just_under_85_percent_is_not_rounded_up(): void
    {
        $this->seedRent();
        $this->pay(self::DEC, 8499.60);
        $this->generate('202701');
        $january = $this->line(self::JAN, '202701');
        $this->assertSame(0.0, (float) $january->net_amount);
        $this->assertSame('84.99', $january->pay_percentage);

        $this->pay(self::DEC, 0.40);
        $this->generate('202701');
        $january = $this->line(self::JAN, '202701');
        $this->assertSame(10000.0, (float) $january->net_amount);
        $this->assertSame(85.0, (float) $january->pay_percentage);
    }

    /**
     * December's rent raised only after December's return was approved is on no return, so the next one takes it, once.
     */
    public function test_rent_that_missed_its_approved_return_goes_on_the_next_one_once(): void
    {
        $this->seedRent();
        $this->pay(self::DEC, 10000);
        $this->generate('202701');
        $this->assertSame(0.0, $this->paidOut(self::DEC), 'December has no approved return: its own return is made instead');

        DB::table('cb_returns_summary')->insert(['return_code' => 'R1202612LAN-OLDP2', 'property_code' => 'P2', 'return_period' => '202612',
            'return_type' => 'MAINRETURN', 'approved_status' => 1, 'paid_status' => 0]);
        $this->generate('202701');
        $december = $this->line(self::DEC, '202701');
        $this->assertSame(['RENT ARREARS', 10000.0, 1000.0], [$december->entry_type, (float) $december->net_amount, (float) $december->commission_amount]);

        $this->generate('202702');
        $this->assertSame(10000.0, $this->paidOut(self::DEC));
    }

    public function test_rent_already_returned_under_another_invoice_is_not_sent_again(): void
    {
        $this->seedRent();
        $this->pay(self::DEC, 10000);
        DB::table('cb_returns_summary')->insert(['return_code' => 'R1202612LAN-OLDP2', 'property_code' => 'P2', 'return_period' => '202612',
            'return_type' => 'MAINRETURN', 'approved_status' => 1, 'paid_status' => 1]);
        DB::table('cb_returns_clients')->insert(['invoice_id' => 99, 'return_code' => 'R1202612LAN-OLDP2', 'property_id' => 2, 'client_id' => 1, 'unit_id' => 2,
            'tenant_id' => 10, 'return_period' => 202612, 'dr_cr' => 'CR', 'entry_type' => 'RENT CURRENT', 'entry_description' => 'RENT', 'net_amount' => 10000]);
        $this->generate('202701');
        $this->assertSame(0.0, $this->paidOut(self::DEC));
    }

    /**
     * The same tenant rents unit 3 as well, cleared every month while unit 2 is not.
     */
    public function test_a_tenant_with_two_units_is_judged_on_each_unit(): void
    {
        $this->seedRent();
        DB::table('sys_pm_units')->insert(['id' => 3, 'unit_code' => 'P2-2', 'vat_able' => 'No']);
        $columns = ['property_id' => 2, 'unit_id' => 3, 'tenant_id' => 10, 'lease_id' => 3, 'client_id' => 1, 'sla_id' => 3, 'item_type_id' => 1, 'debtor_type_id' => '2',
            'created_by' => 1, 'total_amount' => 10000];
        DB::table('sys_pm_debtors_invoices')->insert(['id' => 32, 'current_balance' => 0, 'current_status_id' => 9, 'returns_period' => '2026-12-01', 'date_time' => '2026-12-01', 'date_due' => '2026-12-05', 'reference_number' => 'RENT-32'] + $columns);
        DB::table('sys_pm_debtors_invoices')->insert(['id' => 33, 'current_balance' => 10000, 'current_status_id' => 1, 'returns_period' => '2027-01-01', 'date_time' => '2027-01-01', 'date_due' => '2027-01-05', 'reference_number' => 'RENT-33'] + $columns);
        $this->generate('202701');
        $this->assertSame([0.0, 10000.0], [$this->paidOut(self::JAN), $this->paidOut(33)], 'unit 2 is withheld, unit 3 is paid');

        // The other way round: unit 2 clears December and unit 3 does not
        $this->pay(self::DEC, 10000);
        DB::table('sys_pm_debtors_invoices')->where('id', 32)->update(['current_balance' => 10000, 'current_status_id' => 1]);
        $this->generate('202701');
        $this->assertSame([10000.0, 0.0], [$this->paidOut(self::JAN), $this->paidOut(33)]);

        // With no December of its own, unit 3 is new to the tenant
        DB::table('sys_pm_debtors_invoices')->where('id', 32)->delete();
        $this->generate('202701');
        $this->assertSame(10000.0, $this->paidOut(33));
    }

    public function test_an_old_invoice_without_a_unit_still_counts_for_its_tenant(): void
    {
        $this->seedRent();
        DB::table('sys_pm_debtors_invoices')->where('id', self::DEC)->update(['unit_id' => null]);
        $this->generate('202701');
        $this->assertSame(0.0, $this->paidOut(self::JAN));
    }
}
