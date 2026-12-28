<?php

namespace Tests\Integration;

use App\Traits\ReturnsDeductionsTrait;
use App\Traits\ReturnsSummaryTrait;
use Illuminate\Support\Facades\DB;
use Tests\Support\PostgresReturnFixtures;
use Tests\TestCase;

/**
 * How a return takes the recoveries (Paid Owner, Sat Deposit, Overpaid, Absconded, Paid Vacant): once, never more than it
 * owes the client, the rest left for the next return, and freed again when a draft return is regenerated. All SQL runs in
 * connection-local temporary tables, rolled back after each test.
 */
class RecoveryDeductionsPostgresTest extends TestCase
{
    use PostgresReturnFixtures { setUp as fixtureSetUp; }

    private $generator;

    protected function setUp(): void
    {
        $this->fixtureSetUp();
        DB::table('cb_returns_clients')->delete();
        $this->generator = new class
        {
            use ReturnsDeductionsTrait;
            use ReturnsSummaryTrait;

            public function take(string $period, int $property, ?string $code = null): int
            {
                return $this->insertRecoveryLines($period, '05-Dec-2026', 7, (int) substr($period, 0, 4), (int) substr($period, 4, 2), $property, $code);
            }

            public function link(): void
            {
                $this->linkTakenRecoveries();
            }

            public function free(array $summaryIds): void
            {
                $this->releaseMoneyRecoveries($summaryIds);
            }
        };
    }

    /** A draft rent return of property 1 with one rent line, as generation leaves it just before the recoveries. */
    private function rentReturn(string $code, int $period, float $rent, float $advance = 0): int
    {
        $id = DB::table('cb_returns_summary')->insertGetId([
            'return_code' => $code, 'return_period' => $period, 'return_type' => 'MAINRETURN', 'property_code' => 'P1',
            'approved_status' => 0, 'paid_status' => 0,
        ]);
        DB::table('cb_returns_clients')->insert(['return_code' => $code, 'return_period' => $period, 'return_id' => 1, 'property_id' => 1, 'client_id' => 1,
            'property_code' => 'P1', 'dr_cr' => 'CR', 'entry_type' => 'RENT CURRENT', 'net_amount' => $rent, 'commission_amount' => 0, 'vat_amount' => 0]);
        if ($advance > 0) {
            DB::table('cb_returns_clients')->insert(['return_code' => $code, 'return_period' => $period, 'return_id' => 1, 'property_id' => 1, 'client_id' => 1,
                'property_code' => 'P1', 'dr_cr' => 'DR', 'entry_type' => 'Advance', 'net_amount' => $advance, 'transaction_source' => 'LANDLORD ACCOUNT']);
        }

        return $id;
    }

    private function recovery(float $amount, int $year = 2026, int $month = 12, string $reference = 'REC-2026-00001', int $client = 1): int
    {
        return DB::table('cb_money_recoveries')->insertGetId([
            'transaction_number' => $reference, 'property_id' => 1, 'client_id' => $client, 'unit_id' => 1, 'tenant_id' => 10, 'unit_code' => 'P1-1',
            'tenant_name' => 'Tenant', 'year' => $year, 'month' => $month, 'transaction_class' => 'DR', 'transaction_description' => 'PAID OWNER',
            'debit_amount' => $amount, 'amount_returned' => $amount, 'balance_amount' => $amount, 'processing_status' => 0, 'record_status' => 1, 'is_locked' => true,
            'transaction_ref' => 'RENT FOR November 2026',
        ]);
    }

    /** Draft mini returns of property 1, each with one late collection of the given amount. */
    private function minis(array $codes): void
    {
        foreach ($codes as $code => $amount) {
            DB::table('cb_returns_summary')->insert(['return_code' => $code, 'return_period' => 202611, 'return_type' => 'MINIRETURN', 'property_code' => 'P1', 'approved_status' => 0, 'paid_status' => 0]);
            DB::table('cb_returns_clients')->insert(['return_code' => $code, 'return_period' => 202611, 'return_id' => 2, 'property_id' => 1, 'client_id' => 1,
                'property_code' => 'P1', 'dr_cr' => 'CR', 'entry_type' => 'OTHER PAYMENTS/DEPOSITS', 'net_amount' => $amount, 'commission_amount' => 0, 'vat_amount' => 0]);
        }
    }

    private function lines(string $code)
    {
        return DB::table('cb_returns_clients')->where('return_code', $code)->where('entry_type', 'Recoveries')->get();
    }

    public function test_a_return_takes_a_recovery_once_and_a_later_return_does_not_take_it_again(): void
    {
        $summary = $this->rentReturn('R1202612LAN-OLDP1', 202612, 100000);
        $this->recovery(5000);

        $this->assertSame(1, $this->generator->take('202612', 1));
        $this->generator->link();

        $line = $this->lines('R1202612LAN-OLDP1')->first();
        $this->assertSame('5000.00', $line->net_amount);
        $this->assertSame('DR', $line->dr_cr);
        $this->assertSame('After Comm', $line->deduction_point_2);
        $this->assertSame('No', $line->is_commissionable);
        $this->assertNull($line->transaction_source);
        $this->assertSame('REC-2026-00001', $line->transaction_number);
        $this->assertSame('RENT FOR November 2026', $line->transaction_ref);
        $this->assertSame($summary, (int) DB::table('cb_money_recoveries')->value('return_id'));

        $this->rentReturn('R1202701LAN-OLDP1', 202701, 80000);
        $this->assertSame(0, $this->generator->take('202701', 1));
        $this->assertCount(0, $this->lines('R1202701LAN-OLDP1'));
    }

    public function test_regenerating_a_draft_return_frees_its_recoveries_so_the_new_return_takes_them_again(): void
    {
        $summary = $this->rentReturn('R1202612LAN-OLDP1', 202612, 100000);
        $this->recovery(5000);
        $this->recovery(2000, 2026, 12, 'REC-2026-00002');
        $this->generator->take('202612', 1);
        $this->generator->link();
        $this->assertCount(2, $this->lines('R1202612LAN-OLDP1'));

        // What regenerating a draft does: free what it had taken, delete it, build it again
        $this->generator->free([$summary]);
        DB::table('cb_returns_clients')->where('return_code', 'R1202612LAN-OLDP1')->delete();
        DB::table('cb_returns_summary')->where('id', $summary)->delete();
        $again = $this->rentReturn('R1202612LAN-OLDP1', 202612, 100000);
        $this->assertSame(2, $this->generator->take('202612', 1));
        $this->generator->link();

        $this->assertCount(2, $this->lines('R1202612LAN-OLDP1'));
        $this->assertSame([$again, $again], DB::table('cb_money_recoveries')->orderBy('id')->pluck('return_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_return_takes_only_what_it_owes_the_client_and_the_rest_goes_to_the_next_return(): void
    {
        $first = $this->rentReturn('R1202612LAN-OLDP1', 202612, 9000);
        $this->recovery(10500);

        $this->assertSame(1, $this->generator->take('202612', 1));
        $this->generator->link();

        $this->assertSame('9000.00', $this->lines('R1202612LAN-OLDP1')->first()->net_amount);
        $rows = DB::table('cb_money_recoveries')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('9000.00', $rows[0]->debit_amount);
        $this->assertSame($first, (int) $rows[0]->return_id);
        $this->assertSame('1500.00', $rows[1]->debit_amount);
        $this->assertNull($rows[1]->return_id);
        $this->assertSame('REC-2026-00001', $rows[1]->transaction_number);

        $this->rentReturn('R1202701LAN-OLDP1', 202701, 20000);
        $this->assertSame(1, $this->generator->take('202701', 1));
        $this->generator->link();
        $this->assertSame('1500.00', $this->lines('R1202701LAN-OLDP1')->first()->net_amount);
        $this->assertSame(10500.0, round((float) DB::table('cb_money_recoveries')->sum('debit_amount'), 2));
    }

    public function test_the_room_is_what_the_return_has_left_after_its_other_deductions(): void
    {
        $this->rentReturn('R1202612LAN-OLDP1', 202612, 10000, 4000);
        $this->recovery(9000);

        $this->generator->take('202612', 1);
        $this->generator->link();

        $this->assertSame('6000.00', $this->lines('R1202612LAN-OLDP1')->first()->net_amount);
        $this->assertSame('3000.00', DB::table('cb_money_recoveries')->whereNull('return_id')->value('debit_amount'));
    }

    public function test_a_return_with_nothing_left_takes_nothing_and_the_recovery_stays_free(): void
    {
        $this->rentReturn('R1202612LAN-OLDP1', 202612, 4000, 4000);
        $this->recovery(500);

        $this->assertSame(0, $this->generator->take('202612', 1));
        $this->assertNull(DB::table('cb_money_recoveries')->value('return_id'));
        $this->assertSame('500.00', DB::table('cb_money_recoveries')->value('debit_amount'));
    }

    public function test_a_confirmed_recovery_of_an_earlier_month_rolls_forward_but_an_old_row_does_not_and_a_later_month_waits(): void
    {
        $this->rentReturn('R1202612LAN-OLDP1', 202612, 100000);
        $earlier = $this->recovery(1000, 2026, 10, 'REC-2026-00001');
        $legacy = $this->recovery(2000, 2026, 10, 'OLD-77');
        $later = $this->recovery(3000, 2027, 1, 'REC-2027-00001');
        $own = $this->recovery(4000, 2026, 12, 'OLD-78');

        $this->assertSame(2, $this->generator->take('202612', 1));
        $this->generator->link();

        $this->assertNotNull(DB::table('cb_money_recoveries')->where('id', $earlier)->value('return_id'));
        $this->assertNotNull(DB::table('cb_money_recoveries')->where('id', $own)->value('return_id'));
        $this->assertNull(DB::table('cb_money_recoveries')->where('id', $legacy)->value('return_id'));
        $this->assertNull(DB::table('cb_money_recoveries')->where('id', $later)->value('return_id'));
    }

    public function test_a_mini_return_takes_a_recovery_confirmed_after_the_main_return_up_to_its_own_money(): void
    {
        $main = $this->rentReturn('R1202611LAN-OLDP1', 202611, 100000);
        $mini = DB::table('cb_returns_summary')->insertGetId([
            'return_code' => 'R2202611LAN-OLDP1', 'return_period' => 202611, 'return_type' => 'MINIRETURN', 'property_code' => 'P1', 'approved_status' => 0, 'paid_status' => 0,
        ]);
        DB::table('cb_returns_clients')->insert(['return_code' => 'R2202611LAN-OLDP1', 'return_period' => 202611, 'return_id' => 2, 'property_id' => 1, 'client_id' => 1,
            'property_code' => 'P1', 'dr_cr' => 'CR', 'entry_type' => 'OTHER PAYMENTS/DEPOSITS', 'net_amount' => 3000, 'commission_amount' => 0, 'vat_amount' => 0]);
        $this->recovery(5000, 2026, 12);

        $this->assertSame(1, $this->generator->take('202611', 1, 'R2202611LAN-OLDP1'));
        $this->generator->link();

        $this->assertCount(0, $this->lines('R1202611LAN-OLDP1'));
        $this->assertSame('3000.00', $this->lines('R2202611LAN-OLDP1')->first()->net_amount);
        $this->assertSame($mini, (int) DB::table('cb_money_recoveries')->whereNotNull('return_id')->value('return_id'));
        $this->assertSame('2000.00', DB::table('cb_money_recoveries')->whereNull('return_id')->value('debit_amount'));
        $this->assertNotSame($main, $mini);
    }

    public function test_a_mini_return_leaves_the_old_rows_of_its_month_alone(): void
    {
        $this->rentReturn('R1202611LAN-OLDP1', 202611, 100000);
        $this->minis(['R2202611LAN-OLDP1' => 3000]);
        $old = $this->recovery(1000, 2026, 11, 'OLD-77');

        $this->assertSame(0, $this->generator->take('202611', 1, 'R2202611LAN-OLDP1'));
        $this->assertNull(DB::table('cb_money_recoveries')->where('id', $old)->value('return_id'));
    }

    public function test_two_mini_returns_of_one_run_do_not_take_the_same_recovery_twice(): void
    {
        $this->rentReturn('R1202611LAN-OLDP1', 202611, 100000);
        $this->minis(['R2202611LAN-OLDP1' => 3000, 'R2202611LAN-NEWP1' => 3000]);
        $this->recovery(4000, 2026, 12);

        $this->assertSame(1, $this->generator->take('202611', 1, 'R2202611LAN-OLDP1'));
        $this->assertSame(1, $this->generator->take('202611', 1, 'R2202611LAN-NEWP1'));

        $this->assertSame('3000.00', $this->lines('R2202611LAN-OLDP1')->first()->net_amount);
        $this->assertSame('1000.00', $this->lines('R2202611LAN-NEWP1')->first()->net_amount);
    }

    public function test_the_line_belongs_to_the_client_of_the_return_not_the_one_on_the_recovery(): void
    {
        $this->rentReturn('R1202612LAN-OLDP1', 202612, 100000);
        $this->recovery(500, 2026, 12, 'REC-2026-00001', 99);

        $this->generator->take('202612', 1);

        $this->assertSame(1, (int) $this->lines('R1202612LAN-OLDP1')->first()->client_id);
    }
}
