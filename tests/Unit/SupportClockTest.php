<?php

namespace Tests\Unit;

use App\Services\SupportClock;
use PHPUnit\Framework\TestCase;

class SupportClockTest extends TestCase
{
    public function test_friday_carries_over_to_monday(): void
    {
        $target = SupportClock::add('2026-12-18 16:45', 30, SupportClock::DEFAULTS);
        $this->assertSame('2026-12-21 08:15', $target->format('Y-m-d H:i'));
    }

    public function test_after_hours_and_weekends_start_at_next_opening(): void
    {
        foreach (['2026-12-18 17:00', '2026-12-19 13:00', '2026-12-21 06:00'] as $start) {
            $this->assertSame('2026-12-21 17:00', SupportClock::add($start, 540, SupportClock::DEFAULTS)->format('Y-m-d H:i'));
        }
    }

    public function test_pause_only_counts_working_time(): void
    {
        $this->assertSame(30, SupportClock::elapsed('2026-12-18 16:45', '2026-12-21 08:15', SupportClock::DEFAULTS));
        $this->assertSame(0, SupportClock::elapsed('2026-12-18 18:00', '2026-12-21 07:15', SupportClock::DEFAULTS));
    }

    public function test_custom_schedule_and_multi_day_round_trip(): void
    {
        $calendar = ['start'=>9, 'end'=>16];
        $start = '2026-12-17 14:20';
        foreach ([5, 100, 420, 1620, 2700] as $minutes) {
            $due = SupportClock::add($start, $minutes, $calendar);
            $this->assertSame($minutes, SupportClock::elapsed($start, $due, $calendar));
        }
    }
}
