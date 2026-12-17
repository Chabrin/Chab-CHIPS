<?php

namespace App\Services\Discipline;

use App\Models\DisciplineOutcome;
use App\Models\PublicHoliday;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

/** Working days: Monday to Friday, without the public holidays in HR Settings. Used for the appeal window. */
class DisciplineCalendar
{
    public function addWorkingDays(CarbonInterface $from, int $days): CarbonImmutable
    {
        $day = CarbonImmutable::parse($from->toDateString());
        $holidays = $this->holidays();
        for ($counted = 0, $guard = 0; $counted < $days && $guard < 400; $guard++) {
            $day = $day->addDay();
            if (!$day->isWeekend() && !$this->isHoliday($day, $holidays)) {
                $counted++;
            }
        }

        return $day;
    }

    /** The last day an appeal can be filed for a decision recorded today. */
    public function appealDeadline(?CarbonInterface $from = null): CarbonImmutable
    {
        return $this->addWorkingDays($from ?? CarbonImmutable::today(), (int) config('discipline.appeal_working_days', 7));
    }

    /** True once the employee can no longer appeal. A window of zero days (testing only) counts as closed at once. */
    public function appealWindowClosed(DisciplineOutcome $outcome): bool
    {
        if (!$outcome->appeal_allowed || (int) config('discipline.appeal_working_days', 7) === 0) {
            return true;
        }

        return $outcome->appeal_deadline !== null && now()->startOfDay()->gt(CarbonImmutable::parse($outcome->appeal_deadline)->endOfDay());
    }

    private function holidays(): array
    {
        if (!Schema::hasTable('sys_hr_public_holidays')) {
            return [];
        }

        return PublicHoliday::query()->get(['start_date', 'end_date', 'recurrent'])->filter(fn ($holiday) => $holiday->start_date)->map(fn ($holiday) => [
            'start' => CarbonImmutable::parse($holiday->start_date)->startOfDay(),
            'end' => CarbonImmutable::parse($holiday->end_date ?: $holiday->start_date)->startOfDay(),
            'yearly' => in_array(strtolower((string) $holiday->recurrent), ['1', 'yes', 'true'], true),
        ])->all();
    }

    private function isHoliday(CarbonImmutable $day, array $holidays): bool
    {
        foreach ($holidays as $holiday) {
            if ($holiday['yearly']) {
                if ($day->format('m-d') >= $holiday['start']->format('m-d') && $day->format('m-d') <= $holiday['end']->format('m-d')) {
                    return true;
                }
            } elseif ($day->betweenIncluded($holiday['start'], $holiday['end'])) {
                return true;
            }
        }

        return false;
    }
}
