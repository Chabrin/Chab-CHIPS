<?php

namespace App\Services;

use App\Exceptions\ReturnApprovalException;
use App\Models\Client;
use App\Models\ReturnApprovalWorkflowVersion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * When each return has to be paid to the landlord, and where it stands against that date.
 *
 * A return is due on the landlord payment day of the property's service agreement, in the return's own month. Main returns
 * and merged (master) returns have a due date; the property returns inside a merged return do not, because the landlord is
 * paid through the master, and mini returns do not, because they only pay late money. A return with no usable payment day
 * on its agreement has no due date and is left out of the counts.
 *
 * Every person sees the returns their Returns List already shows them, so a count never includes a return they cannot open.
 * HR managers and Directors see all of them, with the names of who held each return. The date arithmetic is in
 * ReturnHoldService, and the work is read from the live tables, so nothing here has to be recorded in advance.
 */
class ReturnDueService
{
    const LIST_URL = '/returns/list';

    const GRANULAR_ROLES = ['hr_manager', 'directors'];

    const ACCOUNTS_ROLES = ['accountant', 'assistant_accountant'];

    public function __construct(private ReturnApprovalWorkflowService $workflow, private ReturnApprovalSetupService $setup) {}

    /**
     * The first month the bar and the card count from: last month, so returns from before that, which nobody is working on any
     * more, do not show as overdue for ever. They stay in the lists.
     *
     * @param Carbon $today
     */
    public function startMonth(Carbon $today): Carbon {
        return $today->copy()->startOfMonth()->subMonthNoOverflow()->startOfMonth();
    }

    /**
     * What a user may see here: whether the bar and card show for them, which returns they cover (all of them, those of
     * their zones and approval routes, or none), whether they are HR or a Director (who see names), and who they are.
     *
     * @param User $user
     */
    public function viewer(User $user): array {
        $roles = DB::table('cb_role_user as ru')->join('cb_roles as r', 'r.id', '=', 'ru.role_id')->where('ru.user_id', $user->id)->get(['r.id', 'r.name', 'r.is_global']);
        $names = $roles->map(fn ($role) => strtolower(str_replace(' ', '_', trim((string) $role->name))))->all();
        $roleIds = $roles->pluck('id')->map(fn ($id) => (int) $id)->all();
        $granular = (bool) array_intersect($names, self::GRANULAR_ROLES);
        $global = $granular || $roles->contains(fn ($role) => (bool) $role->is_global);
        $staffId = DB::table('sys_user_staff_links')->where('user_id', $user->id)->value('staff_id');
        $mode = $global ? 'all' : ($staffId ? 'zone' : 'none');

        return ['user_id' => (int) $user->id, 'visible' => $mode !== 'none' && ($granular || $this->menuAllowed($roleIds, self::LIST_URL)), 'mode' => $mode,
            'granular' => $granular, 'staff_id' => $staffId ? (int) $staffId : null, 'role_ids' => $roleIds, 'role_names' => $names];
    }

    /**
     * Whether any of the roles is linked to a menu page, by the same tables as the menu and the access checker.
     *
     * @param array $roleIds
     * @param string $url
     */
    private function menuAllowed(array $roleIds, string $url): bool {
        if (!$roleIds) {
            return false;
        }
        $pages = DB::table('cb_sub_modules')->where('sub_module_url', $url)->pluck('id');

        return $pages->isNotEmpty() && DB::table('cb_sub_module_permissions')->whereIn('sub_module_id', $pages)->whereIn('role_id', $roleIds)->exists();
    }

    /**
     * The figures for the bar and the card: returns of this user's scope that are overdue, due today and due within the next
     * few days (and how many of those they hold themselves), and how many of this month's returns due so far are paid.
     *
     * @param User $user
     * @param Carbon|null $today
     */
    public function summary(User $user, ?Carbon $today = null): array {
        $viewer = $this->viewer($user);
        if (!$viewer['visible']) {
            return ['visible' => false];
        }

        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $from = $this->startMonth($today);
        $rows = $this->pendingRows($viewer, $from, $today->copy()->addDays(ReturnHoldService::SOON_DAYS));
        $context = $this->context($rows, false);
        $counts = ['overdue' => [0, 0], 'today' => [0, 0], 'soon' => [0, 0]];
        $earliest = null;
        foreach ($rows as $row) {
            $bucket = ReturnHoldService::bucket($row->due, $today);
            if (!isset($counts[$bucket])) {
                continue;
            }
            $counts[$bucket][0]++;
            $counts[$bucket][1] += $this->heldBy($context[(int) $row->id]['holder'] ?? null, $viewer) ? 1 : 0;
            $earliest = $earliest === null || $row->due->lessThan($earliest) ? $row->due : $earliest;
        }

        $progress = $this->scoped($this->universe()->where('rs.year', $today->year)->where('rs.month', $today->month)
            ->where('rs.due_date', '<=', $today->toDateString()), $viewer, $today->copy()->startOfMonth(), $today)
            ->selectRaw('COUNT(*) AS due, COUNT(*) FILTER (WHERE COALESCE(rs.paid_status, 0) = 1) AS paid')->first();
        $target = $earliest ?? $today;

        return ['visible' => true, 'granular' => $viewer['granular'], 'soon_days' => ReturnHoldService::SOON_DAYS, 'since' => $from->toDateString(),
            'overdue' => $counts['overdue'][0], 'overdue_mine' => $counts['overdue'][1], 'today' => $counts['today'][0], 'today_mine' => $counts['today'][1],
            'soon' => $counts['soon'][0], 'soon_mine' => $counts['soon'][1], 'month_due' => (int) ($progress->due ?? 0), 'month_paid' => (int) ($progress->paid ?? 0),
            'url' => $viewer['granular'] ? route('returns.due.page', ['month' => $target->format('Y-m')]) : url(self::LIST_URL) . '?year=' . $target->year . '&month=' . $target->month];
    }

    /**
     * The overdue returns for a user's morning alert: how many of their scope are past the due date, how many of those they hold
     * themselves, how many of each were due yesterday, and the page to open. Counted from the same month as the card, so the totals agree.
     * A merged return waiting for its property returns also counts as held by whoever holds one of those, once per merged return.
     *
     * @param User $user
     * @param array $delayed what delayedMergedReturns() gives
     * @param Carbon|null $today
     */
    public function overdueAlert(User $user, array $delayed, ?Carbon $today = null): array {
        $viewer = $this->viewer($user);
        $alert = ['visible' => $viewer['visible'], 'granular' => $viewer['granular'], 'overdue' => 0, 'overdue_mine' => 0, 'yesterday' => 0, 'yesterday_mine' => 0, 'url' => self::LIST_URL];
        if (!$viewer['visible']) {
            return $alert;
        }

        $yesterday = ($today ?? Carbon::today())->copy()->startOfDay()->subDay();
        $rows = $this->pendingRows($viewer, $this->startMonth($yesterday->copy()->addDay()), $yesterday);
        $context = $this->context($rows, false);
        $delayed = array_filter($delayed, fn ($merged) => (bool) array_filter($merged['holders'], fn ($holder) => $this->heldBy($holder, $viewer)));
        // An approver outside the zone holds the property return without the merged one being in their list, so it is added here
        $seen = array_flip(array_map(fn ($row) => (int) $row->id, $rows));
        $rows = array_merge($rows, array_column(array_diff_key($delayed, $seen), 'row'));
        $earliest = null;
        foreach ($rows as $row) {
            $mine = isset($delayed[(int) $row->id]) || $this->heldBy($context[(int) $row->id]['holder'] ?? null, $viewer);
            $new = $row->due->isSameDay($yesterday);
            $alert['overdue']++;
            $alert['overdue_mine'] += $mine ? 1 : 0;
            $alert['yesterday'] += $new ? 1 : 0;
            $alert['yesterday_mine'] += $mine && $new ? 1 : 0;
            // The link opens the oldest month the alert is about: any overdue return for HR and Directors, their own for everyone else
            if (($viewer['granular'] || $mine) && ($earliest === null || $row->due->lessThan($earliest))) {
                $earliest = $row->due;
            }
        }
        if ($earliest) {
            $alert['url'] = $viewer['granular'] ? route('returns.due.page', ['month' => $earliest->format('Y-m')], false) : self::LIST_URL . '?year=' . $earliest->year . '&month=' . $earliest->month;
        }

        return $alert;
    }

    /**
     * The overdue merged returns that wait for the approval of their property returns, with who holds each of those that is not
     * approved: merged return id => its row and the holders. The same for every user, so the morning alert works it out once.
     *
     * @param Carbon|null $today
     */
    public function delayedMergedReturns(?Carbon $today = null): array {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $masters = $this->withDue($this->universe()->where('rs.return_type', 'MASTERRETURN')->whereRaw('COALESCE(rs.paid_status, 0) <> 1')
            ->whereBetween('rs.due_date', [$this->startMonth($today)->toDateString(), $today->copy()->subDay()->toDateString()])->get());
        $context = $this->context($masters, false);
        $masters = array_filter($masters, fn ($row) => $context[(int) $row->id]['stage'] === 'Awaiting property approvals');
        if (!$masters) {
            return [];
        }

        $inside = $this->universe(true)->where('rs.return_type', 'MAINRETURN')->whereIn('rs.landlord_code', array_values(array_unique(array_map(fn ($row) => $row->landlord_code, $masters))))
            ->whereRaw('COALESCE(rs.paid_status, 0) <> 1')->whereRaw('COALESCE(rs.approved_status, 0) <> 1')->get();
        $holders = $this->context($inside->all(), false);
        $out = [];
        foreach ($masters as $master) {
            $listed = array_filter(explode(',', str_replace(' ', '', (string) $master->transaction_ref)));
            $held = $inside->filter(fn ($row) => $row->landlord_code === $master->landlord_code && (int) $row->year === (int) $master->year && (int) $row->month === (int) $master->month
                && ($row->parent_return_code === $master->return_code || ($listed ? in_array($row->return_code, $listed, true) : !str_starts_with((string) $master->return_code, 'RU'))));
            $out[(int) $master->id] = ['row' => $master, 'holders' => $held->map(fn ($row) => $holders[(int) $row->id]['holder'])->values()->all()];
        }

        return $out;
    }

    /**
     * The unpaid returns of a scope that fall due between two dates, each with its due date as a Carbon in ->due.
     *
     * @param array $viewer
     * @param Carbon $from
     * @param Carbon $to
     */
    public function pendingRows(array $viewer, Carbon $from, Carbon $to): array {
        $query = $this->universe()->whereRaw('COALESCE(rs.paid_status, 0) <> 1')->whereBetween('rs.due_date', [$from->toDateString(), $to->toDateString()]);

        return $this->withDue($this->scoped($query, $viewer, $from, $to)->get());
    }

    /**
     * Adds the due date as a Carbon in ->due to each row.
     *
     * @param iterable $rows
     */
    private function withDue(iterable $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $row->due = $row->due_date ? Carbon::parse($row->due_date)->startOfDay() : null;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * The month's returns with where each stands, for the drill-down page: the day-by-day table, the stages and holders of
     * what is still unpaid, and the delay each person is credited with. $filters may hold stage, person, property and zone.
     *
     * @param int $year
     * @param int $month
     * @param array $filters
     * @param Carbon|null $today
     * @param bool $components include the property returns inside a merged return, each with its own property's payment day (for the
     *        people who prepare and approve them); the page leaves them out, because the landlord is paid through the merged return
     */
    public function monthReport(int $year, int $month, array $filters = [], ?Carbon $today = null, bool $components = false): array {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $all = $this->withDue($this->universe($components)->where('rs.year', $year)->where('rs.month', $month)->orderBy('rs.return_code')->get());
        $context = $this->context($all, true);
        $oldDates = $this->componentPaymentTexts($all);
        $rows = [];
        $zones = [];
        $stageOptions = [];
        foreach ($all as $row) {
            $built = $this->buildRow($row, $context[(int) $row->id], $start, $today, $oldDates[(int) $row->id] ?? []);
            $stageOptions[$built['stage']] = $built['stage'];
            if ($built['zone_id']) {
                $zones[$built['zone_id']] = $built['zone'];
            }
            if ($this->passes($built, $filters)) {
                $rows[] = $built;
            }
        }
        asort($zones);
        sort($stageOptions);

        return ['year' => $year, 'month' => $month, 'today' => $today, 'rows' => $rows, 'zones' => $zones, 'stage_options' => $stageOptions] + $this->aggregate($rows, $start);
    }

    /**
     * One return as the page shows it: its due date, whether it was approved and paid on time, its stage and holder, and the
     * delay credited to each person who held it after the due date.
     *
     * @param object $row
     * @param array $context
     * @param Carbon $start
     * @param Carbon $today
     * @param array $componentTexts the old payment dates, as written, of the property returns inside a merged return
     */
    private function buildRow(object $row, array $context, Carbon $start, Carbon $today, array $componentTexts = []): array {
        $paid = (int) $row->paid_status === 1;
        $at = fn ($value) => $value ? Carbon::parse($value) : null;
        $stamped = $at($row->paid_at ?? null);
        $facts = ['prepared_at' => $at($row->prepared_date), 'prepared_by' => $row->prepared_by, 'checked_at' => $at($row->checked_date), 'checked_by' => $row->checked_by,
            'approved_at' => $at($row->approved_date), 'approved_by' => $row->approved_by, 'paid_at' => $stamped];
        // A return paid before paid_at was stamped has no exact paid date. The old system's free-text payment date, written on the return or on
        // the property returns inside a merged return, says whether it was paid on time when it can be right; it never credits anyone with delay days
        $old = $paid && !$stamped ? array_filter(array_map(fn ($text) => ReturnHoldService::legacyPaidDate($text, $start, $at($row->approved_date), $today), array_merge([$row->payment_date ?? null], $componentTexts))) : [];
        $paidAt = $stamped ?? ($old ? max($old) : null);
        $points = ReturnHoldService::checkpoints($facts, $context['flow']);
        $approvedAt = $facts['approved_at'];
        foreach ($context['flow'] as $event) {
            $approvedAt = $event['action'] === 'Approved' ? $event['at'] : $approvedAt;
        }
        $credited = !$paid && ($context['holder']['credit'] ?? true) ? $context['holder'] : null;
        $holds = ReturnHoldService::holds($points, $start, $row->due, $today, $credited);
        $delayedBy = [];
        foreach ($holds as $hold) {
            if ($hold['delay'] > 0) {
                $delayedBy[$hold['key']] = ['who' => $hold['who'], 'days' => ($delayedBy[$hold['key']]['days'] ?? 0) + $hold['delay'], 'role' => $hold['role']];
            }
        }
        $approved = (int) $row->approved_status === 1 || $paid;

        return ['id' => (int) $row->id, 'return_code' => $row->return_code, 'type' => $row->return_type, 'landlord' => (string) ($row->due_landlord_name ?: $row->landlord_code),
            'property_code' => (string) $row->property_code, 'property' => (string) ($row->due_property_name ?: $row->property_code), 'zone_id' => $row->due_zone_id ? (int) $row->due_zone_id : null,
            'zone' => (string) ($row->due_zone_name ?? ''), 'net' => (float) $row->net_balance, 'due' => $row->due, 'sla_day' => $row->sla_day ? (int) $row->sla_day : null, 'paid' => $paid,
            'paid_at' => $paidAt, 'payment' => $paid ? ($paidAt ? ReturnHoldService::timeliness($paidAt, $row->due) : 'unknown') : 'pending',
            'approved' => $approved, 'approved_at' => $approvedAt, 'approval' => $approved ? ReturnHoldService::timeliness($approvedAt, $row->due) : 'pending',
            'stage' => $context['stage'], 'holder' => $paid ? null : $context['holder'], 'holds' => $holds, 'delayed_by' => array_values($delayedBy),
            'overdue_days' => !$paid && $row->due ? max(0, ReturnHoldService::days($row->due, $today)) : 0, 'bucket' => !$paid && $row->due ? ReturnHoldService::bucket($row->due, $today) : null];
    }

    /**
     * The old system wrote the payment date on the property returns inside a merged return, not on the merged return itself. For each
     * paid merged return, the payment dates (as written) of the property returns it holds, found the way the Returns List finds them.
     * Keyed by the merged return's id.
     *
     * @param array $rows universe rows
     */
    private function componentPaymentTexts(array $rows): array {
        $ids = array_values(array_map(fn ($row) => (int) $row->id, array_filter($rows, fn ($row) => $row->return_type === 'MASTERRETURN' && (int) $row->paid_status === 1)));
        $texts = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $found = DB::table('cb_returns_summary as m')
                ->join('cb_returns_summary as c', fn ($join) => $join->on('c.landlord_code', '=', 'm.landlord_code')->on('c.year', '=', 'm.year')->on('c.month', '=', 'm.month'))
                ->whereIn('m.id', $chunk)->where('c.return_type', 'MAINRETURN')->whereRaw("NULLIF(BTRIM(c.payment_date), '') IS NOT NULL")
                ->whereRaw("(NULLIF(BTRIM(m.transaction_ref), '') IS NULL OR c.return_code = ANY (string_to_array(REPLACE(m.transaction_ref, ' ', ''), ',')))")
                ->get(['m.id as master_id', 'c.payment_date']);
            foreach ($found as $row) {
                $texts[(int) $row->master_id][] = $row->payment_date;
            }
        }

        return $texts;
    }

    /**
     * Whether a built row passes the page's filters.
     *
     * @param array $row
     * @param array $filters
     */
    private function passes(array $row, array $filters): bool {
        if (!empty($filters['stage']) && $row['stage'] !== $filters['stage']) {
            return false;
        }
        if (!empty($filters['zone']) && (int) $row['zone_id'] !== (int) $filters['zone']) {
            return false;
        }
        if (!empty($filters['property']) && stripos($row['property'] . ' ' . $row['property_code'] . ' ' . $row['return_code'] . ' ' . $row['landlord'], $filters['property']) === false) {
            return false;
        }
        if (!empty($filters['person'])) {
            $names = array_map(fn ($hold) => $hold['who'], $row['holds']);
            $names[] = $row['holder']['label'] ?? '';

            return stripos(implode(' | ', $names), $filters['person']) !== false;
        }

        return true;
    }

    /**
     * The month's totals: tiles, the day-by-day table, what is unpaid by stage and by holder, and the days of delay credited to
     * each person.
     *
     * @param array $rows built rows
     * @param Carbon $start
     */
    private function aggregate(array $rows, Carbon $start): array {
        $tiles = ['due' => 0, 'paid' => 0, 'paid_on_time' => 0, 'paid_late' => 0, 'paid_unknown' => 0, 'pending' => 0, 'overdue' => 0, 'approved_on_time' => 0, 'approved_late' => 0, 'no_due_date' => 0];
        $days = [];
        for ($day = 1; $day <= $start->daysInMonth; $day++) {
            $days[$day] = ['date' => $start->copy()->day($day)] + array_fill_keys(['due', 'paid', 'paid_on_time', 'paid_late', 'paid_unknown', 'pending', 'overdue', 'approved_on_time', 'approved_late'], 0);
        }
        $stages = [];
        $holders = [];
        $people = [];
        foreach ($rows as $row) {
            if (!$row['due']) {
                $tiles['no_due_date']++;
                continue;
            }
            $cells = ['due' => 1, 'paid' => (int) $row['paid'], 'paid_on_time' => (int) ($row['payment'] === 'on_time'), 'paid_late' => (int) ($row['payment'] === 'late'),
                'paid_unknown' => (int) ($row['payment'] === 'unknown'), 'pending' => (int) !$row['paid'], 'overdue' => (int) ($row['bucket'] === 'overdue'),
                'approved_on_time' => (int) ($row['approval'] === 'on_time'), 'approved_late' => (int) ($row['approval'] === 'late')];
            foreach ($cells as $name => $count) {
                $tiles[$name] += $count;
                $days[$row['due']->day][$name] += $count;
            }
            if (!$row['paid']) {
                $stages[$row['stage']] = ($stages[$row['stage']] ?? 0) + 1;
                $label = $row['holder']['label'] ?? '-';
                $holders[$label] ??= ['label' => $label, 'pending' => 0, 'overdue' => 0];
                $holders[$label]['pending']++;
                $holders[$label]['overdue'] += $row['bucket'] === 'overdue' ? 1 : 0;
            }
            foreach ($row['holds'] as $hold) {
                if ($hold['key'] === '-') {
                    continue;
                }
                $people[$hold['key']] ??= ['who' => $hold['who'], 'role' => $hold['role'], 'returns' => [], 'held_days' => 0, 'delay_days' => 0, 'late_returns' => []];
                $people[$hold['key']]['returns'][$row['id']] = true;
                $people[$hold['key']]['held_days'] += $hold['days'];
                $people[$hold['key']]['delay_days'] += $hold['delay'];
                if ($hold['delay'] > 0) {
                    $people[$hold['key']]['late_returns'][$row['id']] = true;
                }
            }
        }
        $people = array_map(fn ($person) => ['who' => $person['who'], 'role' => $person['role'], 'returns' => count($person['returns']), 'held_days' => $person['held_days'],
            'delay_days' => $person['delay_days'], 'late_returns' => count($person['late_returns'])], $people);
        usort($people, fn ($a, $b) => [$b['delay_days'], $b['held_days']] <=> [$a['delay_days'], $a['held_days']]);
        uasort($holders, fn ($a, $b) => [$b['overdue'], $b['pending']] <=> [$a['overdue'], $a['pending']]);
        arsort($stages);

        return ['tiles' => $tiles, 'days' => $days, 'stages' => $stages, 'holders' => array_values($holders), 'people' => $people];
    }

    // ── what is due, where ─────────────────────────────────────────────────

    /**
     * The returns that have a due date, as a query on alias rs. A return has one when it is a main or merged return that is
     * not a component of a merged return; its payment day comes from the agreement of its property (of the landlord's
     * properties, the earliest day, for a merged return), taken from the latest agreement that was not rejected.
     *
     * @param bool $components also the property returns inside a merged return
     */
    public function universe(bool $components = false): Builder {
        return DB::query()->fromSub($this->universeSql($components), 'rs');
    }

    /**
     * The SQL behind universe(). The due date is computed here so the lists can filter on it.
     *
     * @param bool $components include the property returns inside a merged return
     */
    private function universeSql(bool $components): string {
        $inside = $components ? '' : "AND NOT (rs.return_type <> 'MASTERRETURN' AND (
                COALESCE(rs.parent_return_code, '') <> '' OR COALESCE(rs.is_merged, FALSE) = TRUE
                OR EXISTS (SELECT 1 FROM cb_returns_summary m WHERE m.return_type = 'MASTERRETURN' AND m.year = rs.year AND m.month = rs.month AND m.landlord_code = rs.landlord_code
                    AND ((NULLIF(BTRIM(m.transaction_ref), '') IS NOT NULL AND rs.return_code = ANY (string_to_array(REPLACE(m.transaction_ref, ' ', ''), ',')))
                      OR (NULLIF(BTRIM(m.transaction_ref), '') IS NULL AND m.return_code NOT LIKE 'RU%'))
                )))";

        return "SELECT t.*, CASE WHEN t.sla_day IS NOT NULL AND t.year BETWEEN 2000 AND 2100 AND t.month BETWEEN 1 AND 12
                THEN make_date(t.year, t.month, LEAST(t.sla_day, EXTRACT(DAY FROM (make_date(t.year, t.month, 1) + INTERVAL '1 month' - INTERVAL '1 day'))::int)) END AS due_date
            FROM (
                WITH sla AS (
                    SELECT DISTINCT ON (s.property_id) s.property_id,
                        NULLIF(SUBSTRING(COALESCE(s.landlord_payment_date, '') FROM '^[^0-9]*([0-9]{1,2})([^0-9]|$)'), '')::int AS sla_day
                    FROM sys_pm_service_agreements s
                    WHERE COALESCE(s.current_status_id, 0) <> 41
                    ORDER BY s.property_id, s.date_start DESC NULLS LAST, s.id DESC
                ), landlord_sla AS (
                    SELECT lp.client_id, MIN(sla.sla_day) AS sla_day FROM sla JOIN sys_pm_properties lp ON lp.id = sla.property_id WHERE sla.sla_day BETWEEN 1 AND 31 GROUP BY lp.client_id
                )
                SELECT rs.*, p.property_name AS due_property_name, p.zone_id AS due_zone_id, z.zone_name AS due_zone_name, c.names AS due_landlord_name,
                    CASE WHEN rs.return_type = 'MASTERRETURN' THEN ls.sla_day WHEN ps.sla_day BETWEEN 1 AND 31 THEN ps.sla_day END AS sla_day
                FROM cb_returns_summary rs
                LEFT JOIN sys_pm_properties p ON p.reference_number = rs.property_code
                LEFT JOIN sys_set_zones z ON z.id = p.zone_id
                LEFT JOIN sla ps ON ps.property_id = p.id
                LEFT JOIN sys_pm_clients c ON c.reference_number = rs.landlord_code
                LEFT JOIN landlord_sla ls ON ls.client_id = c.id
                WHERE rs.return_type IN ('MAINRETURN', 'MASTERRETURN') AND rs.year BETWEEN 2000 AND 2100 AND rs.month BETWEEN 1 AND 12 {$inside}
            ) t";
    }

    /**
     * Narrows a query on universe() to the returns a viewer may see: all of them, or, for a user tied to zones, the property
     * returns of their properties and zones, the returns routed to them to review, and the merged returns that include one of
     * their properties. These are the returns the Returns List shows them.
     *
     * @param Builder $query
     * @param array $viewer
     * @param Carbon $from
     * @param Carbon $to
     */
    private function scoped(Builder $query, array $viewer, Carbon $from, Carbon $to): Builder {
        if ($viewer['mode'] === 'all') {
            return $query;
        }
        if ($viewer['mode'] !== 'zone') {
            return $query->whereRaw('1 = 0');
        }

        $staff = (int) $viewer['staff_id'];
        $allowed = fn () => DB::table('sys_pm_properties as spp')->leftJoin('sys_set_zones as spz', 'spz.id', '=', 'spp.zone_id')
            ->where(fn ($zone) => Client::addZoneAccessPredicate($zone, $staff))->select('spp.reference_number');
        $review = [];
        for ($month = $from->copy()->startOfMonth(); $month->lessThanOrEqualTo($to); $month->addMonth()) {
            $review = array_merge($review, $this->setup->reviewReturnIds($viewer['user_id'], (int) $month->year, (int) $month->month));
        }

        return $query->where(function ($where) use ($allowed, $review) {
            $where->where(fn ($main) => $main->where('rs.return_type', 'MAINRETURN')->whereIn('rs.property_code', $allowed()));
            if ($review) {
                $where->orWhereIn('rs.id', array_values(array_unique($review)));
            }
            $where->orWhere(fn ($master) => $master->where('rs.return_type', 'MASTERRETURN')->whereExists(function ($child) use ($allowed) {
                $child->selectRaw('1')->from('cb_returns_summary as c')->where('c.return_type', 'MAINRETURN')
                    ->whereColumn('c.landlord_code', 'rs.landlord_code')->whereColumn('c.year', 'rs.year')->whereColumn('c.month', 'rs.month')
                    ->whereIn('c.property_code', $allowed())
                    ->whereRaw("(NULLIF(BTRIM(rs.transaction_ref), '') IS NULL OR c.return_code = ANY (string_to_array(REPLACE(rs.transaction_ref, ' ', ''), ',')))");
            }));
        });
    }

    // ── stage and holder ───────────────────────────────────────────────────

    /**
     * The stage of each return, who holds it now when it is unpaid and, when asked, the approval events of the current
     * workflow with who acted and when. The stage names are the Returns Flow page's.
     *
     * @param array $rows universe rows
     * @param bool $withFlow also load the approval events
     */
    private function context(array $rows, bool $withFlow): array {
        if (!$rows) {
            return [];
        }
        $ids = array_map(fn ($row) => (int) $row->id, $rows);
        $items = DB::table('cb_approval_items')->where('item_type', ReturnApprovalWorkflowService::ITEM_TYPE)->whereIn('item_id', $ids)
            ->get(['id', 'item_id', 'status', 'current_level', 'total_levels'])->keyBy('item_id');
        $vouchers = $this->vouchers($ids);
        $lookups = $this->lookups($rows);
        $events = $withFlow ? $this->flowEvents($items->pluck('id')->all()) : [];
        $out = [];
        foreach ($rows as $row) {
            $item = $items->get((int) $row->id);
            $stage = $this->stageOf($row, $item, $vouchers[(int) $row->id] ?? null);
            $out[(int) $row->id] = ['stage' => $stage, 'flow' => $item ? ($events[(int) $item->id] ?? []) : [],
                'holder' => (int) $row->paid_status === 1 ? null : $this->holderOf($row, $stage, $item, $lookups)];
        }

        return $out;
    }

    /**
     * The stage of a return. A merged return has no approval levels of its own: while it is not approved it waits for the
     * approvals of its property returns.
     *
     * @param object $row
     * @param object|null $item the approval item
     * @param object|null $voucher
     */
    private function stageOf(object $row, ?object $item, ?object $voucher): string {
        $stage = ReturnsFlowService::stageOf(['paid_status' => $row->paid_status, 'voucher_status' => $voucher->voucher_status ?? null, 'approved_status' => $row->approved_status,
            'item_id' => $item->id ?? null, 'item_status' => $item->status ?? null, 'current_level' => $item->current_level ?? null, 'total_levels' => $item->total_levels ?? null]);
        if ($row->return_type === 'MASTERRETURN' && $stage !== ReturnsFlowService::STAGE_PAID && !in_array($stage, [ReturnsFlowService::STAGE_VOUCHER_WAITING, ReturnsFlowService::STAGE_VOUCHER_APPROVED], true)
            && (int) $row->approved_status !== 1) {
            return 'Awaiting property approvals';
        }

        return $stage;
    }

    /**
     * The newest payment voucher of each return: return id => voucher number and status.
     *
     * @param array $ids
     */
    private function vouchers(array $ids): array {
        $map = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = DB::table('cb_payment_vouchers_lines_new as vl')->join('cb_payment_vouchers_headers_new as vh', 'vh.voucher_number', '=', 'vl.voucher_number')
                ->where('vl.voucher_type', 'client_returns')->whereIn('vl.entry_number', $chunk)->orderBy('vh.id')->get(['vl.entry_number', 'vh.voucher_number', 'vh.voucher_status']);
            foreach ($rows as $row) {
                $map[(int) $row->entry_number] = $row;
            }
        }

        return $map;
    }

    /**
     * The approvals the current workflow recorded, per approval item, in order: when, who, what and from which level. Only
     * forwarding, approving, returning and rejecting count; the older "Initiated" records were written long before the work.
     *
     * @param array $itemIds
     */
    private function flowEvents(array $itemIds): array {
        $events = [];
        foreach (array_chunk($itemIds, 1000) as $chunk) {
            $rows = DB::table('cb_approval_actions as a')->leftJoin('josya_users as u', 'u.id', '=', 'a.actor_id')->whereIn('a.approval_item_id', $chunk)
                ->whereIn('a.action', ['Forwarded', 'Approved', 'Returned', 'Rejected'])->orderBy('a.approval_item_id')->orderBy('a.sequence_number')->orderBy('a.id')
                ->get(['a.approval_item_id', 'a.action', 'a.from_level', 'a.action_timestamp', 'a.created_at', 'u.name']);
            foreach ($rows as $row) {
                $at = $row->action_timestamp ?: $row->created_at;
                if ($at) {
                    $events[(int) $row->approval_item_id][] = ['at' => Carbon::parse($at), 'who' => (string) ($row->name ?: 'Unknown user'), 'action' => $row->action, 'level' => (int) $row->from_level];
                }
            }
        }

        return $events;
    }

    /**
     * What the holder look-ups need, loaded for all the returns at once: their properties, zones and staff, the approval route
     * each follows and the names its seats stand for.
     *
     * @param array $rows
     */
    private function lookups(array $rows): array {
        $codes = array_values(array_unique(array_filter(array_map(fn ($row) => $row->property_code, $rows))));
        $properties = $codes ? DB::table('sys_pm_properties')->whereIn('reference_number', $codes)->get(['reference_number', 'field_officer_id', 'zone_id'])->keyBy('reference_number') : collect();
        $zones = $properties->pluck('zone_id')->filter()->unique()->values();
        $zoneManagers = $zones->isNotEmpty() ? DB::table('sys_set_zones')->whereIn('id', $zones)->pluck('zone_manager_id', 'id') : collect();
        $staffIds = $properties->pluck('field_officer_id')->merge($zoneManagers->values())->filter()->unique()->values();
        $staff = $staffIds->isNotEmpty() ? DB::table('sys_staff')->whereIn('id', $staffIds)->pluck('full_names', 'id') : collect();
        $links = $staffIds->isNotEmpty() ? DB::table('sys_user_staff_links')->whereIn('staff_id', $staffIds)->get(['staff_id', 'user_id'])->groupBy('staff_id') : collect();

        $versionIds = collect($rows)->pluck('return_workflow_version_id')->filter()->unique()->values();
        $levels = $versionIds->isNotEmpty() ? ReturnApprovalWorkflowVersion::whereIn('id', $versionIds)->get()->mapWithKeys(fn ($version) => [(int) $version->id => $version->levels()])->all() : [];
        $current = $this->currentLevels();
        $seats = collect($levels)->push($current)->flatten(2);
        $users = DB::table('josya_users')->whereIn('id', $seats->filter(fn ($seat) => is_int($seat))->values())->pluck('name', 'id');
        $roles = DB::table('cb_roles')->whereIn('id', $seats->filter(fn ($seat) => is_string($seat) && str_starts_with($seat, 'role:'))->map(fn ($seat) => (int) substr($seat, 5))->values())->pluck('name', 'id');
        $accounts = DB::table('cb_roles')->whereIn('name', self::ACCOUNTS_ROLES)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return compact('properties', 'zoneManagers', 'staff', 'links', 'levels', 'current', 'users', 'roles', 'accounts');
    }

    /**
     * The levels of the published approval route, or none when it is not set up.
     */
    private function currentLevels(): array {
        try {
            return $this->setup->available() ? $this->setup->current()->levels() : $this->workflow->legacyLevels();
        } catch (ReturnApprovalException $e) {
            return [];
        }
    }

    /**
     * Who holds a return that is not paid: its field officer while it is a draft or rejected, the people of the level it is
     * waiting at, or Accounts once it is approved.
     *
     * @param object $row
     * @param string $stage
     * @param object|null $item
     * @param array $lookups
     */
    private function holderOf(object $row, string $stage, ?object $item, array $lookups): array {
        if ($stage === 'Awaiting property approvals') {
            // Not a person: the wait belongs to whoever holds each property return, so it is not credited to anybody here
            return $this->holder('Property returns still being approved', null, ReturnHoldService::ROLE_APPROVER) + ['credit' => false];
        }
        if (in_array($stage, [ReturnsFlowService::STAGE_APPROVED, ReturnsFlowService::STAGE_VOUCHER_WAITING, ReturnsFlowService::STAGE_VOUCHER_APPROVED], true)) {
            return $this->holder(ReturnHoldService::ACCOUNTS, null, ReturnHoldService::ROLE_ACCOUNTS, [], [], $lookups['accounts']);
        }
        if (str_starts_with($stage, 'Awaiting approval level')) {
            return $this->levelHolder($row, (int) ($item->current_level ?? 1), $lookups);
        }

        return $this->officerHolder($row, $lookups);
    }

    /**
     * The field officer of the return's property, or, when none is set, whoever prepared it.
     *
     * @param object $row
     * @param array $lookups
     */
    private function officerHolder(object $row, array $lookups): array {
        $staffId = (int) ($lookups['properties'][$row->property_code]->field_officer_id ?? 0);
        $name = $staffId ? ($lookups['staff'][$staffId] ?? null) : null;
        if ($name) {
            return $this->holder('Field Officer - ' . $name, $name, ReturnHoldService::ROLE_PREPARER, $this->usersOf($staffId, $lookups), [$staffId]);
        }
        $preparer = trim((string) $row->prepared_by);

        return $this->holder('Field Officer (none set)' . ($preparer !== '' ? ' - prepared by ' . $preparer : ''), $preparer !== '' ? $preparer : null, ReturnHoldService::ROLE_PREPARER);
    }

    /**
     * The people a level of the approval route stands for on this return: named users, the property's field officer, the
     * manager of its zone, and the people of a role.
     *
     * @param object $row
     * @param int $level
     * @param array $lookups
     */
    private function levelHolder(object $row, int $level, array $lookups): array {
        $levels = $row->return_workflow_version_id ? ($lookups['levels'][(int) $row->return_workflow_version_id] ?? $lookups['current']) : $lookups['current'];
        $labels = [];
        $people = [];
        $users = [];
        $staff = [];
        $roles = [];
        foreach ($levels[$level] ?? [] as $seat) {
            if (is_int($seat)) {
                $name = (string) ($lookups['users'][$seat] ?? 'Assigned approver');
                $labels[] = $name;
                $people[] = $name;
                $users[] = $seat;
            } elseif ($seat === ReturnApprovalWorkflowService::SEAT_FIELD_OFFICER) {
                $officer = $this->officerHolder($row, $lookups);
                $labels[] = $officer['label'];
                $people[] = $officer['person'];
                $users = array_merge($users, $officer['user_ids']);
                $staff = array_merge($staff, $officer['staff_ids']);
            } elseif ($seat === ReturnApprovalWorkflowService::SEAT_ZONE_MANAGER) {
                $zone = $lookups['properties'][$row->property_code]->zone_id ?? null;
                $managerId = (int) ($zone ? ($lookups['zoneManagers'][$zone] ?? 0) : 0);
                $name = $managerId ? ($lookups['staff'][$managerId] ?? null) : null;
                $labels[] = 'Zone Manager' . ($name ? ' - ' . $name : ' (none set)');
                $people[] = $name;
                $users = array_merge($users, $managerId ? $this->usersOf($managerId, $lookups) : []);
                $staff = array_merge($staff, $managerId ? [$managerId] : []);
            } elseif (is_string($seat) && str_starts_with($seat, ReturnApprovalWorkflowService::SEAT_ROLE_PREFIX)) {
                $roleId = (int) substr($seat, strlen(ReturnApprovalWorkflowService::SEAT_ROLE_PREFIX));
                $labels[] = ($lookups['roles'][$roleId] ?? 'Role') . ' (role)';
                $roles[] = $roleId;
                $people[] = null;
            }
        }
        $named = array_values(array_unique(array_filter($people)));
        $single = count($named) === 1 && count($people) === 1 ? $named[0] : null;

        return $this->holder($labels ? implode(' / ', $labels) : 'Level ' . $level . ' approver (not set)', $single,
            ($levels[$level] ?? null) === [ReturnApprovalWorkflowService::SEAT_FIELD_OFFICER] ? ReturnHoldService::ROLE_PREPARER : ReturnHoldService::ROLE_APPROVER, $users, $staff, $roles);
    }

    /**
     * The logins linked to a staff member.
     *
     * @param int $staffId
     * @param array $lookups
     */
    private function usersOf(int $staffId, array $lookups): array {
        return ($lookups['links'][$staffId] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The shape of a holder.
     *
     * @param string $label what the lists show
     * @param string|null $person the one person it is, when it is one
     * @param string $role
     * @param array $users login ids
     * @param array $staff staff ids
     * @param array $roles role ids, for a seat held by everybody with a role
     */
    private function holder(string $label, ?string $person, string $role, array $users = [], array $staff = [], array $roles = []): array {
        return ['label' => $label, 'person' => $person, 'role' => $role, 'user_ids' => array_values(array_unique($users)), 'staff_ids' => array_values(array_unique($staff)), 'role_ids' => array_values(array_unique($roles))];
    }

    /**
     * Whether a holder is the viewer: their login, their staff record, or a role they have.
     *
     * @param array|null $holder
     * @param array $viewer
     */
    public function heldBy(?array $holder, array $viewer): bool {
        if (!$holder) {
            return false;
        }

        return in_array($viewer['user_id'], $holder['user_ids'], true) || ($viewer['staff_id'] && in_array($viewer['staff_id'], $holder['staff_ids'], true))
            || (bool) array_intersect($viewer['role_ids'], $holder['role_ids']);
    }
}
