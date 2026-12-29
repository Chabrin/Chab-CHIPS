<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The date arithmetic behind return due dates: when a return is due, how late it is, and who held it, for how long, while it
 * was past its due date. Nothing here reads the database, so every rule can be tested with plain dates.
 *
 * A return is handed from person to person. Each hand-over is a checkpoint (prepared, forwarded, checked, approved, paid)
 * and the days between two checkpoints are credited to the person who acted at the later one, because that is who the
 * return was waiting for. A return still waiting is credited to whoever holds it now. A day only counts as a delay when it
 * falls after the due date.
 */
class ReturnHoldService
{
    /** A pending return counts as "due soon" when it falls due within this many days. */
    const SOON_DAYS = 3;

    const ROLE_PREPARER = 'preparer';

    const ROLE_APPROVER = 'approver';

    const ROLE_ACCOUNTS = 'accounts';

    const ACCOUNTS = 'Accounts';

    /**
     * The date a return is due: the landlord payment day of the agreement, in the return's own month, held to the length of
     * that month (the 31st in February is the 28th or 29th). Null when there is no usable payment day.
     *
     * @param int $year
     * @param int $month
     * @param int|null $day
     */
    public static function dueDate(int $year, int $month, ?int $day): ?Carbon {
        if ($day === null || $day < 1 || $day > 31 || $month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            return null;
        }
        $first = Carbon::create($year, $month, 1)->startOfDay();

        return $first->copy()->day(min($day, $first->daysInMonth));
    }

    /**
     * Whole calendar days from one date to another: positive when $to is later, negative when it is earlier.
     *
     * @param CarbonInterface $from
     * @param CarbonInterface $to
     */
    public static function days(CarbonInterface $from, CarbonInterface $to): int {
        $diff = $from->copy()->startOfDay()->diff($to->copy()->startOfDay());

        return $diff->invert ? -$diff->days : $diff->days;
    }

    /**
     * Where a return that is not paid yet stands today: overdue, due today, due soon or upcoming.
     *
     * @param CarbonInterface $due
     * @param CarbonInterface $today
     */
    public static function bucket(CarbonInterface $due, CarbonInterface $today): string {
        $gap = self::days($today, $due);
        if ($gap < 0) {
            return 'overdue';
        }
        if ($gap === 0) {
            return 'today';
        }

        return $gap <= self::SOON_DAYS ? 'soon' : 'upcoming';
    }

    /**
     * Whether something that happened on a date was on time against the due date (on the due day itself is on time).
     *
     * @param CarbonInterface|null $at
     * @param CarbonInterface|null $due
     */
    public static function timeliness(?CarbonInterface $at, ?CarbonInterface $due): string {
        if ($at === null || $due === null) {
            return 'unknown';
        }

        return self::days($due, $at) > 0 ? 'late' : 'on_time';
    }

    /**
     * The day the old system recorded a return as paid. It kept the date as free text in a few layouts: 3/21/2025 and 1/12/26 (month
     * first, as every slash date in the data that can be told apart is), 13-Feb-26, 10 Apr 2026 and 09-March-2026, some followed by a time.
     * Null, meaning unknown and never counted late, when the text cannot be read or cannot be right: before the return's month began or
     * before it was approved, or in the future.
     *
     * @param string|null $text
     * @param CarbonInterface $periodStart the first day of the return's month
     * @param CarbonInterface|null $approvedAt
     * @param CarbonInterface $today
     */
    public static function legacyPaidDate(?string $text, CarbonInterface $periodStart, ?CarbonInterface $approvedAt, CarbonInterface $today): ?Carbon {
        $text = trim((string) preg_replace('/\s+\d{1,2}:\d{2}(:\d{2})?(\s*[AP]M)?$/i', '', trim((string) $text)));
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4}|\d{2})$#', $text, $found)) {
            [$month, $day, $year] = [(int) $found[1], (int) $found[2], (int) $found[3]];
        } elseif (preg_match('/^(\d{1,2})[ -]([A-Za-z]{3,9})[ -](\d{4}|\d{2})$/', $text, $found)) {
            [$month, $day, $year] = [self::monthNumber($found[2]), (int) $found[1], (int) $found[3]];
        } else {
            return null;
        }
        $year = $year < 100 ? 2000 + $year : $year;
        if (!$month || !checkdate($month, $day, $year)) {
            return null;
        }
        $date = Carbon::create($year, $month, $day)->startOfDay();
        $earliest = ($approvedAt && $approvedAt->greaterThan($periodStart) ? $approvedAt : $periodStart)->copy()->startOfDay();

        return $date->lessThan($earliest) || $date->greaterThan($today->copy()->startOfDay()) ? null : $date;
    }

    /**
     * The month an English month name stands for, in full or shortened to at least three letters ("March", "Mar", "Sept"), or null.
     *
     * @param string $word
     */
    private static function monthNumber(string $word): ?int {
        $word = strtolower($word);
        foreach (['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'] as $index => $name) {
            if (strlen($word) >= 3 && str_starts_with($name, $word)) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * One key for a person however their name was typed or capitalised, so the old system's "LUCY WANJIRU" and a login's
     * "Lucy  Wanjiru" are the same person.
     *
     * @param string|null $name
     */
    public static function personKey(?string $name): string {
        $name = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $name)));

        return $name === '' ? '-' : $name;
    }

    /**
     * The days of a stretch that fall after the due date: the delay credited to whoever held the return during it.
     *
     * @param CarbonInterface $from
     * @param CarbonInterface $to
     * @param CarbonInterface|null $due
     */
    public static function delayDays(CarbonInterface $from, CarbonInterface $to, ?CarbonInterface $due): int {
        if ($due === null) {
            return 0;
        }
        $start = $from->greaterThan($due) ? $from : $due;

        return max(0, self::days($start, $to));
    }

    /**
     * The hand-overs of a return, oldest first. Returns sent for approval under the current workflow carry their own
     * events (forwarded, approved, returned, rejected, each with who and when); older returns only have the names and dates
     * of the old system's three steps. The old "Initiated" records are not events: most were written long before the return.
     *
     * @param array $facts prepared_at, prepared_by, checked_at, checked_by, approved_at, approved_by, paid_at (dates as Carbon or null)
     * @param array $flow list of at (Carbon), who (name), action (Forwarded, Approved, Returned, Rejected) and level, in order
     */
    public static function checkpoints(array $facts, array $flow): array {
        $points = [];
        if (!empty($facts['prepared_at'])) {
            $points[] = ['at' => $facts['prepared_at'], 'who' => (string) ($facts['prepared_by'] ?? ''), 'role' => self::ROLE_PREPARER, 'kind' => 'prepared'];
        }
        $flowApproved = false;
        foreach ($flow as $event) {
            $flowApproved = $flowApproved || $event['action'] === 'Approved';
            $points[] = ['at' => $event['at'], 'who' => (string) $event['who'], 'role' => $event['action'] === 'Forwarded' ? self::ROLE_PREPARER : self::ROLE_APPROVER,
                'kind' => strtolower((string) $event['action']), 'level' => $event['level'] ?? null];
        }
        // The old system's checked and approved columns stand in for approvals the workflow did not record itself
        if (!$flowApproved) {
            if (!empty($facts['checked_at'])) {
                $points[] = ['at' => $facts['checked_at'], 'who' => (string) ($facts['checked_by'] ?? ''), 'role' => self::ROLE_APPROVER, 'kind' => 'checked'];
            }
            if (!empty($facts['approved_at'])) {
                $points[] = ['at' => $facts['approved_at'], 'who' => (string) ($facts['approved_by'] ?? ''), 'role' => self::ROLE_APPROVER, 'kind' => 'approved'];
            }
        }
        if (!empty($facts['paid_at'])) {
            $points[] = ['at' => $facts['paid_at'], 'who' => self::ACCOUNTS, 'role' => self::ROLE_ACCOUNTS, 'kind' => 'paid'];
        }
        usort($points, fn ($a, $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        return $points;
    }

    /**
     * Who held a return and for how long: one stretch between each pair of hand-overs, credited to the person who acted at
     * the end of it, and, for a return not paid yet, a last open stretch up to today credited to whoever holds it now.
     *
     * @param array $points the checkpoints
     * @param CarbonInterface $periodStart the first day of the return's month, where the work starts
     * @param CarbonInterface|null $due
     * @param CarbonInterface $today
     * @param array|null $current who holds it now (label, person, role), null when it is paid
     */
    public static function holds(array $points, CarbonInterface $periodStart, ?CarbonInterface $due, CarbonInterface $today, ?array $current): array {
        $holds = [];
        $cursor = $periodStart->copy()->startOfDay();
        foreach ($points as $point) {
            $to = $point['at']->copy()->startOfDay();
            if ($to->lessThan($cursor)) {
                $to = $cursor->copy();
            }
            $holds[] = self::hold($point['who'], $point['role'], $point['kind'], $cursor, $to, $due, false);
            $cursor = $to;
        }
        if ($current !== null) {
            $to = $today->copy()->startOfDay();
            if ($to->lessThan($cursor)) {
                $to = $cursor->copy();
            }
            $holds[] = self::hold((string) ($current['person'] ?? $current['label']), (string) $current['role'], 'holding', $cursor, $to, $due, true) + ['label' => $current['label']];
        }

        return $holds;
    }

    /**
     * One stretch of a return's life with one person.
     *
     * @param string $who
     * @param string $role
     * @param string $kind
     * @param CarbonInterface $from
     * @param CarbonInterface $to
     * @param CarbonInterface|null $due
     * @param bool $open
     */
    private static function hold(string $who, string $role, string $kind, CarbonInterface $from, CarbonInterface $to, ?CarbonInterface $due, bool $open): array {
        return ['who' => $who, 'key' => self::personKey($who), 'role' => $role, 'kind' => $kind, 'from' => $from->copy(), 'to' => $to->copy(),
            'days' => self::days($from, $to), 'delay' => self::delayDays($from, $to, $due), 'open' => $open];
    }
}
