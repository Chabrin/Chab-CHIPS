<?php

namespace Tests\Unit;

use App\Services\Performance\ReturnDueMeasures;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class ReturnDueMeasuresTest extends TestCase
{
    private function day(string $date): Carbon
    {
        return Carbon::parse($date)->startOfDay();
    }

    private function hold(string $role, string $to, bool $open = false): array
    {
        return ['role' => $role, 'to' => $this->day($to), 'open' => $open];
    }

    public function test_something_done_by_the_due_date_is_on_time_and_after_it_is_late(): void
    {
        $due = $this->day('2026-06-06');
        $today = $this->day('2026-07-04');

        $this->assertTrue(ReturnDueMeasures::judge($this->day('2026-06-04'), false, $due, $today));
        $this->assertTrue(ReturnDueMeasures::judge(Carbon::parse('2026-06-06 17:30'), false, $due, $today), 'on the due day itself is on time');
        $this->assertFalse(ReturnDueMeasures::judge($this->day('2026-06-07'), false, $due, $today));
    }

    public function test_something_still_not_done_is_late_only_once_the_due_date_has_passed(): void
    {
        $due = $this->day('2026-06-06');

        $this->assertFalse(ReturnDueMeasures::judge(null, false, $due, $this->day('2026-06-07')));
        $this->assertNull(ReturnDueMeasures::judge(null, false, $due, $this->day('2026-06-06')), 'due today and not done is not late yet');
        $this->assertNull(ReturnDueMeasures::judge(null, false, $due, $this->day('2026-06-01')));
    }

    public function test_something_done_with_no_date_on_record_is_not_judged_at_all(): void
    {
        $this->assertNull(ReturnDueMeasures::judge(null, true, $this->day('2026-06-06'), $this->day('2026-12-01')));
    }

    public function test_the_preparers_part_ends_when_the_return_goes_to_an_approver(): void
    {
        $part = ReturnDueMeasures::preparing([
            $this->hold('preparer', '2026-06-03'), $this->hold('preparer', '2026-06-04'), $this->hold('approver', '2026-06-10'), $this->hold('accounts', '2026-06-12'),
        ]);

        $this->assertSame('2026-06-04', $part['ready']->toDateString());
        $this->assertFalse($part['waiting']);
    }

    public function test_a_return_still_with_the_preparer_is_waiting_not_ready(): void
    {
        $part = ReturnDueMeasures::preparing([$this->hold('preparer', '2026-06-04'), $this->hold('preparer', '2026-07-04', true)]);

        $this->assertNull($part['ready'], 'generated, but not sent on yet');
        $this->assertTrue($part['waiting']);
    }

    public function test_a_return_with_no_preparer_on_record_has_neither(): void
    {
        $this->assertSame(['ready' => null, 'waiting' => false], ReturnDueMeasures::preparing([]));
        $this->assertSame(['ready' => null, 'waiting' => false], ReturnDueMeasures::preparing([$this->hold('accounts', '2026-06-20')]));
    }

    public function test_the_words_of_a_name_ignore_case_spacing_and_punctuation(): void
    {
        $this->assertSame(['LUCY', 'WANJIRU'], ReturnDueMeasures::words(' Lucy  wanjiru '));
        $this->assertSame(['MARY', 'ANN', 'O', 'BRIEN'], ReturnDueMeasures::words("Mary-Ann O'Brien"));
        $this->assertSame([], ReturnDueMeasures::words(null));
    }

    public function test_a_name_on_the_old_trail_is_the_staff_member_with_the_same_words_or_a_longer_name_containing_them(): void
    {
        $trail = ReturnDueMeasures::words('ALBIN KANANA');

        $this->assertTrue(ReturnDueMeasures::sameName($trail, ReturnDueMeasures::words('Albin Kanana Kirimania')));
        $this->assertTrue(ReturnDueMeasures::sameName($trail, ReturnDueMeasures::words('KANANA ALBIN')));
        $this->assertTrue(ReturnDueMeasures::sameName(ReturnDueMeasures::words('Albin Kanana Kirimania'), $trail), 'either way round');
        $this->assertFalse(ReturnDueMeasures::sameName($trail, ReturnDueMeasures::words('Albin Mwangi Kirimania')));
        $this->assertFalse(ReturnDueMeasures::sameName($trail, ReturnDueMeasures::words('Albert Kanana')));
    }

    public function test_one_word_is_not_enough_to_say_two_names_are_the_same_person(): void
    {
        $this->assertFalse(ReturnDueMeasures::sameName(['JOHN'], ReturnDueMeasures::words('John Kamau Njuguna')));
        $this->assertTrue(ReturnDueMeasures::sameName(['JOHN'], ['JOHN']), 'unless it is exactly the same');
        $this->assertFalse(ReturnDueMeasures::sameName([], ['JOHN']));
        $this->assertFalse(ReturnDueMeasures::sameName(['ACCOUNTS'], ReturnDueMeasures::words('Alice Accounts')));
    }
}
