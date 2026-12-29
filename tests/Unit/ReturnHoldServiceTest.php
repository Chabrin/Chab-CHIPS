<?php

namespace Tests\Unit;

use App\Services\ReturnHoldService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class ReturnHoldServiceTest extends TestCase
{
    private function day(string $date): Carbon
    {
        return Carbon::parse($date)->startOfDay();
    }

    public function test_the_due_date_is_the_payment_day_in_the_returns_own_month(): void
    {
        $this->assertSame('2026-06-06', ReturnHoldService::dueDate(2026, 6, 6)->toDateString());
        $this->assertSame('2026-12-31', ReturnHoldService::dueDate(2026, 12, 31)->toDateString());
    }

    public function test_a_payment_day_past_the_end_of_the_month_falls_on_its_last_day(): void
    {
        $this->assertSame('2026-02-28', ReturnHoldService::dueDate(2026, 2, 31)->toDateString());
        $this->assertSame('2028-02-29', ReturnHoldService::dueDate(2028, 2, 30)->toDateString());
        $this->assertSame('2026-04-30', ReturnHoldService::dueDate(2026, 4, 31)->toDateString());
    }

    public function test_there_is_no_due_date_without_a_usable_payment_day(): void
    {
        $this->assertNull(ReturnHoldService::dueDate(2026, 6, null));
        $this->assertNull(ReturnHoldService::dueDate(2026, 6, 0));
        $this->assertNull(ReturnHoldService::dueDate(2026, 6, 32));
        $this->assertNull(ReturnHoldService::dueDate(2026, 13, 5));
    }

    public function test_days_between_dates_ignore_the_time_of_day_and_carry_a_sign(): void
    {
        $this->assertSame(3, ReturnHoldService::days(Carbon::parse('2026-06-03 23:30'), Carbon::parse('2026-06-06 00:10')));
        $this->assertSame(-3, ReturnHoldService::days(Carbon::parse('2026-06-06 00:10'), Carbon::parse('2026-06-03 23:30')));
        $this->assertSame(0, ReturnHoldService::days(Carbon::parse('2026-06-06 01:00'), Carbon::parse('2026-06-06 23:00')));
        $this->assertSame(31, ReturnHoldService::days($this->day('2026-05-06'), $this->day('2026-06-06')));
    }

    public function test_an_unpaid_return_is_overdue_due_today_due_soon_or_upcoming(): void
    {
        $due = $this->day('2026-06-10');

        $this->assertSame('overdue', ReturnHoldService::bucket($due, $this->day('2026-06-11')));
        $this->assertSame('today', ReturnHoldService::bucket($due, $this->day('2026-06-10')));
        $this->assertSame('soon', ReturnHoldService::bucket($due, $this->day('2026-06-09')));
        $this->assertSame('soon', ReturnHoldService::bucket($due, $this->day('2026-06-07')));
        $this->assertSame('upcoming', ReturnHoldService::bucket($due, $this->day('2026-06-06')));
    }

    public function test_something_done_on_the_due_day_is_on_time_and_the_day_after_is_late(): void
    {
        $due = $this->day('2026-06-06');

        $this->assertSame('on_time', ReturnHoldService::timeliness($this->day('2026-06-05'), $due));
        $this->assertSame('on_time', ReturnHoldService::timeliness(Carbon::parse('2026-06-06 17:45'), $due));
        $this->assertSame('late', ReturnHoldService::timeliness($this->day('2026-06-07'), $due));
        $this->assertSame('unknown', ReturnHoldService::timeliness(null, $due));
        $this->assertSame('unknown', ReturnHoldService::timeliness($this->day('2026-06-07'), null));
    }

    public function test_one_person_is_one_key_however_the_name_was_typed(): void
    {
        $this->assertSame('LUCY WANJIRU', ReturnHoldService::personKey('Lucy  Wanjiru '));
        $this->assertSame(ReturnHoldService::personKey('LUCY WANJIRU'), ReturnHoldService::personKey("lucy\twanjiru"));
        $this->assertSame('-', ReturnHoldService::personKey(null));
        $this->assertSame('-', ReturnHoldService::personKey('   '));
    }

    public function test_only_the_days_after_the_due_date_count_as_delay(): void
    {
        $due = $this->day('2026-06-06');

        $this->assertSame(0, ReturnHoldService::delayDays($this->day('2026-06-01'), $this->day('2026-06-06'), $due));
        $this->assertSame(4, ReturnHoldService::delayDays($this->day('2026-06-01'), $this->day('2026-06-10'), $due));
        $this->assertSame(5, ReturnHoldService::delayDays($this->day('2026-06-08'), $this->day('2026-06-13'), $due));
        $this->assertSame(0, ReturnHoldService::delayDays($this->day('2026-06-08'), $this->day('2026-06-08'), $due));
        $this->assertSame(0, ReturnHoldService::delayDays($this->day('2026-06-01'), $this->day('2026-06-20'), null));
    }

    public function test_the_old_systems_three_steps_become_checkpoints_in_date_order(): void
    {
        $points = ReturnHoldService::checkpoints([
            'prepared_at' => $this->day('2026-06-04'), 'prepared_by' => 'LUCY WANJIRU',
            'checked_at' => $this->day('2026-06-05'), 'checked_by' => 'DENNIS GITONGA',
            'approved_at' => $this->day('2026-06-12'), 'approved_by' => 'ALBIN KANANA',
            'paid_at' => null,
        ], []);

        $this->assertSame(['prepared', 'checked', 'approved'], array_column($points, 'kind'));
        $this->assertSame(['LUCY WANJIRU', 'DENNIS GITONGA', 'ALBIN KANANA'], array_column($points, 'who'));
        $this->assertSame(['preparer', 'approver', 'approver'], array_column($points, 'role'));
    }

    public function test_workflow_events_replace_the_old_checked_and_approved_columns(): void
    {
        $facts = ['prepared_at' => $this->day('2026-06-02'), 'prepared_by' => 'LUCY WANJIRU', 'checked_at' => $this->day('2026-06-03'), 'checked_by' => 'OLD CHECKER',
            'approved_at' => $this->day('2026-06-04'), 'approved_by' => 'OLD APPROVER', 'paid_at' => $this->day('2026-06-20')];
        $flow = [
            ['at' => $this->day('2026-06-03'), 'who' => 'Lucy Wanjiru', 'action' => 'Forwarded', 'level' => 1],
            ['at' => $this->day('2026-06-09'), 'who' => 'Dennis Gitonga', 'action' => 'Approved', 'level' => 1],
        ];

        $points = ReturnHoldService::checkpoints($facts, $flow);

        $this->assertSame(['prepared', 'forwarded', 'approved', 'paid'], array_column($points, 'kind'));
        $this->assertNotContains('OLD CHECKER', array_column($points, 'who'));
        $this->assertSame(['preparer', 'preparer', 'approver', 'accounts'], array_column($points, 'role'));
        $this->assertSame('Accounts', end($points)['who']);
    }

    public function test_the_old_columns_are_kept_when_the_workflow_only_forwarded_the_return(): void
    {
        $points = ReturnHoldService::checkpoints(
            ['prepared_at' => $this->day('2026-06-02'), 'prepared_by' => 'A', 'approved_at' => $this->day('2026-06-05'), 'approved_by' => 'B'],
            [['at' => $this->day('2026-06-03'), 'who' => 'A', 'action' => 'Forwarded', 'level' => 1]]
        );

        $this->assertSame(['prepared', 'forwarded', 'approved'], array_column($points, 'kind'));
    }

    public function test_each_stretch_is_credited_to_the_person_who_acted_at_its_end(): void
    {
        $due = $this->day('2026-06-06');
        $points = ReturnHoldService::checkpoints([
            'prepared_at' => $this->day('2026-06-04'), 'prepared_by' => 'LUCY WANJIRU',
            'checked_at' => $this->day('2026-06-05'), 'checked_by' => 'DENNIS GITONGA',
            'approved_at' => $this->day('2026-06-12'), 'approved_by' => 'ALBIN KANANA',
            'paid_at' => $this->day('2026-06-14'),
        ], []);

        $holds = ReturnHoldService::holds($points, $this->day('2026-06-01'), $due, $this->day('2026-06-30'), null);

        $this->assertSame(['LUCY WANJIRU', 'DENNIS GITONGA', 'ALBIN KANANA', 'Accounts'], array_column($holds, 'who'));
        // The first 3 days of the month were spent preparing, before the due date, so nobody is late for them
        $this->assertSame([3, 1, 7, 2], array_column($holds, 'days'));
        $this->assertSame([0, 0, 6, 2], array_column($holds, 'delay'));
        $this->assertFalse($holds[3]['open']);
    }

    public function test_a_return_still_waiting_is_credited_to_whoever_holds_it_now(): void
    {
        $due = $this->day('2026-06-06');
        $points = ReturnHoldService::checkpoints(['prepared_at' => $this->day('2026-06-04'), 'prepared_by' => 'LUCY WANJIRU'], []);

        $holds = ReturnHoldService::holds($points, $this->day('2026-06-01'), $due, $this->day('2026-06-16'), ['label' => 'Zone Manager - Mary Njeri', 'person' => 'Mary Njeri', 'role' => 'approver']);

        $this->assertCount(2, $holds);
        $this->assertSame('Mary Njeri', $holds[1]['who']);
        $this->assertTrue($holds[1]['open']);
        $this->assertSame(12, $holds[1]['days']);
        $this->assertSame(10, $holds[1]['delay']);
        $this->assertSame('Zone Manager - Mary Njeri', $holds[1]['label']);
    }

    public function test_a_hand_over_dated_before_the_previous_one_never_gives_a_negative_stretch(): void
    {
        $points = ReturnHoldService::checkpoints([
            'prepared_at' => $this->day('2026-06-10'), 'prepared_by' => 'A', 'approved_at' => $this->day('2026-06-08'), 'approved_by' => 'B',
        ], []);

        $holds = ReturnHoldService::holds($points, $this->day('2026-06-01'), $this->day('2026-06-06'), $this->day('2026-06-30'), null);

        foreach ($holds as $hold) {
            $this->assertGreaterThanOrEqual(0, $hold['days']);
            $this->assertGreaterThanOrEqual(0, $hold['delay']);
        }
    }

    public function test_a_hand_over_before_the_month_starts_is_held_to_the_first_day(): void
    {
        $points = ReturnHoldService::checkpoints(['prepared_at' => $this->day('2026-05-28'), 'prepared_by' => 'A'], []);

        $holds = ReturnHoldService::holds($points, $this->day('2026-06-01'), $this->day('2026-06-06'), $this->day('2026-06-30'), null);

        $this->assertSame(0, $holds[0]['days']);
    }

    public function test_a_return_with_no_due_date_has_no_delay_for_anyone(): void
    {
        $points = ReturnHoldService::checkpoints(['prepared_at' => $this->day('2026-06-25'), 'prepared_by' => 'A'], []);

        $holds = ReturnHoldService::holds($points, $this->day('2026-06-01'), null, $this->day('2026-06-30'), ['label' => 'Accounts', 'person' => null, 'role' => 'accounts']);

        $this->assertSame([0, 0], array_column($holds, 'delay'));
        $this->assertSame([24, 5], array_column($holds, 'days'));
    }

    /**
     * The old system's free-text payment dates are read month first, in each of the layouts it used.
     */
    public function test_the_old_systems_payment_dates_are_read_in_every_layout_it_used(): void
    {
        $today = $this->day('2026-12-28');
        $read = fn (string $text, string $period) => ReturnHoldService::legacyPaidDate($text, $this->day($period), null, $today)?->toDateString();

        $this->assertSame('2025-03-21', $read('3/21/2025', '2025-03-01'));
        $this->assertSame('2026-01-12', $read('1/12/26', '2026-01-01'), 'month first: 12 January, not 1 December');
        $this->assertSame('2026-02-13', $read('13-Feb-26', '2026-02-01'));
        $this->assertSame('2026-04-10', $read('10 Apr 2026', '2026-04-01'));
        $this->assertSame('2026-03-09', $read('09-March-2026', '2026-03-01'));
        $this->assertSame('2025-09-08', $read(' 8 sept 2025 ', '2025-09-01'), 'capitals, spaces and a shortened month name do not matter');
        $this->assertSame('2025-11-05', $read('11/5/2025 4:09:16 PM', '2025-11-01'), 'a time after the date is ignored');
    }

    /**
     * Text that is not a date in one of those layouts, or names a day that does not exist, is unknown.
     */
    public function test_text_that_is_not_a_readable_date_is_unknown(): void
    {
        $today = $this->day('2026-12-28');

        foreach ([null, '', '   ', 'n/a', 'paid', '31/12/2025', '2/30/2025', '13-Foo-26', '5 Mark 2025', '2025-06-05', '6/5'] as $text) {
            $this->assertNull(ReturnHoldService::legacyPaidDate($text, $this->day('2025-06-01'), null, $today), var_export($text, true));
        }
    }

    /**
     * A date that cannot be right is not used: a return is not paid before its month began, before it was approved, or in the future.
     */
    public function test_a_payment_date_that_cannot_be_right_is_not_used(): void
    {
        $today = $this->day('2026-12-28');
        $period = $this->day('2026-06-01');
        $approved = Carbon::parse('2026-06-12 15:00');

        $this->assertNull(ReturnHoldService::legacyPaidDate('5/30/2026', $period, null, $today), 'before its month began');
        $this->assertNull(ReturnHoldService::legacyPaidDate('5/25/2026', $period, Carbon::parse('2026-05-20'), $today), 'an approval before the month does not lower that limit');
        $this->assertNull(ReturnHoldService::legacyPaidDate('6/10/2026', $period, $approved, $today), 'before it was approved');
        $this->assertSame('2026-06-12', ReturnHoldService::legacyPaidDate('6/12/2026', $period, $approved, $today)->toDateString(), 'paid on the day it was approved is fine, whatever the time');
        $this->assertSame('2026-06-01', ReturnHoldService::legacyPaidDate('6/1/2026', $period, null, $today)->toDateString(), 'the first day of the month is in range');
        $this->assertNull(ReturnHoldService::legacyPaidDate('12/29/2026', $period, null, $today), 'in the future');
        $this->assertSame('2026-12-28', ReturnHoldService::legacyPaidDate('12/28/2026', $period, null, $today)->toDateString(), 'today is not the future');
    }
}
