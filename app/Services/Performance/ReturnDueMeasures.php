<?php

namespace App\Services\Performance;

use App\Models\Staff;
use App\Models\User;
use App\Models\UserStaffLink;
use App\Services\ReturnDueService;
use App\Services\ReturnHoldService;
use Carbon\Carbon;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\DB;

/**
 * The figures behind the three "returns on time" measures (see PerformanceMeasures): how many of the returns that fell due in a period
 * were prepared, approved and paid by the day the landlord was due to be paid. They read the same trail as the HR / Director page
 * (ReturnDueService), so the two can never disagree.
 *
 *  - Prepared: the main returns of the properties the person looks after (officer, zone manager or zone supervisor), judged by when the
 *    preparer's part was finished and the return was sent on.
 *  - Approved: the returns the person checked or approved, judged on their own stretch with the return. The old system's trail only
 *    holds names, so a name is credited to a staff member only when it clearly is that one person (the same words, or all the words of
 *    the shorter name, at least two, are in the longer one) and nobody else could be meant.
 *  - Paid: the paid date against the due date, for the people in the Accounts team, who pay as a team and so share one figure.
 *
 * A return that cannot be judged (no dates on record, not yet due) is left out, never counted as late; a return still undone after its
 * due date counts as late. Nothing here changes a score.
 */
#[Scoped]
class ReturnDueMeasures
{
    /** @var array<string, array> the returns of a period, by period, so one request works them out once */
    private array $periods = [];

    /** @var array<int, array<int, array<int, string>>>|null the words of every staff member's name and of their logins' names, by staff id */
    private ?array $directory = null;

    /** @var array<string, int|null> the one staff member a name clearly is, by name */
    private array $owners = [];

    public function __construct(private ReturnDueService $due) {}

    /**
     * The share of the returns due in the period, on the person's properties, that were prepared and sent on by the due date.
     *
     * @param Staff $staff
     * @param Carbon $start
     * @param Carbon $end
     * @return array{value: float|null, note: string|null}
     */
    public function prepared(Staff $staff, Carbon $start, Carbon $end): array {
        $codes = $this->portfolio($staff);
        if ($codes === []) {
            return ['value' => null, 'note' => 'No properties are assigned to this person.'];
        }
        $today = Carbon::today();
        $counts = ['on' => 0, 'late' => 0, 'left' => 0];
        foreach ($this->returns($start, $end, true) as $row) {
            if ($row['type'] !== 'MAINRETURN' || !in_array($row['property_code'], $codes, true)) {
                continue;
            }
            $part = self::preparing($row['holds']);
            $this->tally($counts, self::judge($part['ready'], $part['ready'] === null && !$part['waiting'], $row['due'], $today));
        }

        return $this->share($counts, 'returns on their properties were ready by the due date', 'No returns on their properties fell due in this period.');
    }

    /**
     * The share of the returns the person checked or approved that they acted on by the due date.
     *
     * @param Staff $staff
     * @param Carbon $start
     * @param Carbon $end
     * @return array{value: float|null, note: string|null}
     */
    public function approved(Staff $staff, Carbon $start, Carbon $end): array {
        $counts = ['on' => 0, 'late' => 0, 'left' => 0];
        foreach ($this->returns($start, $end, true) as $row) {
            if ($row['type'] !== 'MAINRETURN') {
                continue;
            }
            $mine = array_filter($row['holds'], fn ($hold) => $hold['role'] === ReturnHoldService::ROLE_APPROVER && $this->owner($hold['who']) === (int) $staff->id);
            if ($mine === []) {
                continue;
            }
            // Late when any stretch of theirs ran past the due date; a stretch still open and not yet late is not judged yet
            $late = (bool) array_filter($mine, fn ($hold) => $hold['delay'] > 0);
            $open = (bool) array_filter($mine, fn ($hold) => $hold['open']);
            $this->tally($counts, $late ? false : ($open ? null : true));
        }

        return $this->share($counts, 'returns they checked or approved were dealt with by the due date', 'No returns that fell due in this period have their name on the approval trail.');
    }

    /**
     * The share of the returns due in the period that Accounts paid by the due date, for a person in the Accounts team.
     *
     * @param Staff $staff
     * @param Carbon $start
     * @param Carbon $end
     * @return array{value: float|null, note: string|null}
     */
    public function paid(Staff $staff, Carbon $start, Carbon $end): array {
        if (!$this->inAccounts($staff)) {
            return ['value' => null, 'note' => 'This person is not in the Accounts team, who pay the returns.'];
        }
        $today = Carbon::today();
        $counts = ['on' => 0, 'late' => 0, 'left' => 0];
        $dated = 0;
        foreach ($this->returns($start, $end, false) as $row) {
            $dated += $row['paid_at'] ? 1 : 0;
            $this->tally($counts, self::judge($row['paid_at'], $row['paid'] && !$row['paid_at'], $row['due'], $today));
        }
        // Until paid dates are recorded, only the unpaid returns could be judged, which would read as everything late
        if ($dated === 0) {
            return ['value' => null, 'note' => 'The date a return is paid is only recorded from the day that was introduced, so no return in this period has one yet.'];
        }

        return $this->share($counts, 'returns were paid by the due date', 'No returns fell due in this period.');
    }

    /**
     * Whether something done at a date was on time against a due date: true when done by the due date, false when done after it or
     * still not done once the due date has passed, and null when it cannot be judged (nothing on record, or not due yet).
     *
     * @param Carbon|null $doneAt when it was done, if it was
     * @param bool $noRecord it was done but nothing says when, so there is nothing to judge it by
     * @param Carbon $due
     * @param Carbon $today
     */
    public static function judge(?Carbon $doneAt, bool $noRecord, Carbon $due, Carbon $today): ?bool {
        if ($doneAt !== null) {
            return ReturnHoldService::days($due, $doneAt) <= 0;
        }
        if ($noRecord) {
            return null;
        }

        return $due->lessThan($today->copy()->startOfDay()) ? false : null;
    }

    /**
     * The preparer's part of a return: when it was finished and the return sent on (the end of the last stretch the preparer had
     * before it went to an approver), or whether it is still with the preparer. Neither when nothing about it is on record.
     *
     * @param array $holds the return's stretches (ReturnHoldService::holds)
     * @return array{ready: Carbon|null, waiting: bool}
     */
    public static function preparing(array $holds): array {
        $ready = null;
        foreach ($holds as $hold) {
            if ($hold['role'] !== ReturnHoldService::ROLE_PREPARER) {
                break;
            }
            if ($hold['open']) {
                return ['ready' => null, 'waiting' => true];
            }
            $ready = $hold['to'];
        }

        return ['ready' => $ready, 'waiting' => false];
    }

    /**
     * The words of a name, upper case, for comparing the old system's names with staff records.
     *
     * @param string|null $name
     */
    public static function words(?string $name): array {
        return array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtoupper((string) $name)) ?: [])));
    }

    /**
     * Whether two names are the same person: the same words, or all the words of the shorter name (at least two) are in the longer.
     *
     * @param array $a words of one name
     * @param array $b words of the other
     */
    public static function sameName(array $a, array $b): bool {
        if ($a === [] || $b === []) {
            return false;
        }
        $shorter = count($a) <= count($b) ? $a : $b;
        $longer = $shorter === $a ? $b : $a;
        if (count($shorter) === count($longer)) {
            return !array_diff($shorter, $longer);
        }

        return count($shorter) >= 2 && !array_diff($shorter, $longer);
    }

    /**
     * Adds one judged return to the running counts.
     *
     * @param array $counts on, late and left (not judged)
     * @param bool|null $verdict
     */
    private function tally(array &$counts, ?bool $verdict): void {
        $counts[$verdict === null ? 'left' : ($verdict ? 'on' : 'late')]++;
    }

    /**
     * The figure and the note shown beside it from the counts, or "no data" when nothing could be judged (the note then says how many
     * returns were waiting to be judged, or that there were none).
     *
     * @param array $counts
     * @param string $what what was counted, finishing "N of M ..."
     * @param string $nothing what to say when there is nothing to judge
     */
    private function share(array $counts, string $what, string $nothing): array {
        $judged = $counts['on'] + $counts['late'];
        if ($judged === 0) {
            $left = $counts['left'];

            return ['value' => null, 'note' => $left > 0 ? $left . ($left === 1 ? ' return' : ' returns') . ' could not be judged yet (no dates on record, or not due yet).' : $nothing];
        }

        return ['value' => $counts['on'] / $judged * 100, 'note' => $counts['on'] . ' of ' . $judged . ' ' . $what . ($counts['left'] > 0 ? '; ' . $counts['left'] . ' more could not be judged (no dates on record, or not due yet).' : '.')];
    }

    /**
     * The returns that fell due in a period, as the HR / Director page builds them.
     *
     * @param Carbon $start
     * @param Carbon $end
     * @param bool $components include the property returns inside a merged return
     */
    private function returns(Carbon $start, Carbon $end, bool $components): array {
        $today = Carbon::today();
        $key = implode('|', [$start->toDateString(), $end->toDateString(), (int) $components, $today->toDateString()]);
        if (isset($this->periods[$key])) {
            return $this->periods[$key];
        }
        $rows = [];
        for ($month = $start->copy()->startOfMonth(); $month->lessThanOrEqualTo($end); $month->addMonth()) {
            foreach ($this->due->monthReport((int) $month->year, (int) $month->month, [], $today, $components)['rows'] as $row) {
                if ($row['due'] && $row['due']->greaterThanOrEqualTo($start) && $row['due']->lessThanOrEqualTo($end)) {
                    $rows[] = $row;
                }
            }
        }

        return $this->periods[$key] = $rows;
    }

    /**
     * The codes of the active properties the person looks after: officer, zone manager or zone supervisor.
     *
     * @param Staff $staff
     */
    private function portfolio(Staff $staff): array {
        return DB::table('sys_pm_properties')->where('active', 1)
            ->where(fn ($query) => $query->where('field_officer_id', $staff->id)->orWhere('zone_manager_id', $staff->id)->orWhere('zone_supervisor_id', $staff->id))
            ->whereNotNull('reference_number')->pluck('reference_number')->map(fn ($code) => (string) $code)->all();
    }

    /**
     * Whether a login of the person has an accountant role.
     *
     * @param Staff $staff
     */
    private function inAccounts(Staff $staff): bool {
        $users = User::where('staff_id', $staff->id)->pluck('id')->merge(UserStaffLink::where('staff_id', $staff->id)->pluck('user_id'))->unique()->values()->all();

        return $users !== [] && DB::table('cb_role_user as ru')->join('cb_roles as r', 'r.id', '=', 'ru.role_id')
            ->whereIn('ru.user_id', $users)->whereIn('r.name', ReturnDueService::ACCOUNTS_ROLES)->exists();
    }

    /**
     * The one staff member a name on a return clearly is, or null when it matches nobody or more than one.
     *
     * @param string $name
     */
    private function owner(string $name): ?int {
        $key = ReturnHoldService::personKey($name);
        if (array_key_exists($key, $this->owners)) {
            return $this->owners[$key];
        }
        $words = self::words($name);
        $found = [];
        foreach ($this->directory() as $staffId => $lists) {
            foreach ($lists as $list) {
                if (self::sameName($words, $list)) {
                    $found[$staffId] = true;
                    break;
                }
            }
        }

        return $this->owners[$key] = count($found) === 1 ? (int) array_key_first($found) : null;
    }

    /**
     * The words of every staff member's name and of the names of their logins, by staff id.
     */
    private function directory(): array {
        if ($this->directory !== null) {
            return $this->directory;
        }
        $names = [];
        foreach (DB::table('sys_staff')->get(['id', 'full_names']) as $staff) {
            $names[(int) $staff->id][] = self::words($staff->full_names);
        }
        $logins = DB::table('josya_users as u')->leftJoin('sys_user_staff_links as l', 'l.user_id', '=', 'u.id')->get(['u.name', 'u.staff_id', 'l.staff_id as linked']);
        foreach ($logins as $login) {
            foreach (array_unique(array_filter([(int) $login->staff_id, (int) $login->linked])) as $staffId) {
                $names[$staffId][] = self::words($login->name);
            }
        }

        return $this->directory = array_map(fn ($lists) => array_values(array_filter($lists)), $names);
    }
}
