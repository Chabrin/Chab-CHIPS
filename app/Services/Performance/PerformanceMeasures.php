<?php

namespace App\Services\Performance;

use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\Staff;
use App\Models\User;
use App\Models\UserStaffLink;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The figures a criterion can be measured by (Performance Review > KPIs > "Measured by"). Each is worked out from what the
 * system already holds about the person for the cycle's period, defined once here and usable by any position:
 *
 *  - Everyone, by staff: absenteeism (HR's formula, from attendance), training attendance.
 *  - Portfolio, by the properties the person is the officer, zone manager or zone supervisor of: rent collection,
 *    occupancy (from leases, as the unit pages decide it), leases past their end date.
 *  - Support, by the tickets assigned to the person's login: answered and resolved within the due times.
 *  - Returns, by the due date of each landlord return (the payment day on the service agreement): prepared on time (the properties
 *    they look after), approved on time (their own name on the approval trail) and paid on time (the Accounts team).
 *
 * A measure never changes a score by itself. It gives the supervisor and HR the figure, the target HR set for the criterion
 * and a suggested rating from 1 to 10 (the target or better is 10, the catalogue's "worst" or worse is 1, straight line
 * between), which they can accept or change. A person with no records for a measure gets "no data", never zero.
 */
class PerformanceMeasures
{
    public const FLAG_GOOD = 'good';

    public const FLAG_WATCH = 'watch';

    public const FLAG_CONCERN = 'concern';

    public const FLAG_NONE = 'none';

    /** @var array<int, array<int>> properties already looked up, by staff id */
    private array $properties = [];

    public function __construct(private PerformanceMetrics $metrics, private ReturnDueMeasures $returns) {}

    /**
     * Every measure, which is also an entry in the criteria library HR picks from: the criterion's usual name and wording,
     * where its data comes from, what it is measured in, whether more is better, the usual target, the figure that earns the
     * lowest rating, who it suits (the sets in PerformanceStarterKpisSeeder, or '*' for everyone) and what it means.
     *
     * @return array<string, array{label: string, name: string, description: string, pulls_from: string, suits: array<int, string>, unit: string, higher_is_better: bool, target: float, worst: float, group: string, help: string}>
     */
    public static function catalogue(): array
    {
        return [
            'rent_collection_rate' => [
                'label' => 'Rent collection rate', 'name' => 'Rent collection',
                'description' => 'Rent billed on the properties they look after that has been collected.',
                'pulls_from' => 'Management: invoices and tenant payments on the properties they look after',
                'suits' => ['field_officer', 'zone_lead'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 98.0, 'worst' => 80.0, 'group' => 'Properties',
                'help' => 'Invoices raised in the period on their properties, and how much of that has been paid. Their properties are those they are the officer, zone manager or zone supervisor of.',
            ],
            'occupancy_rate' => [
                'label' => 'Occupancy (from leases)', 'name' => 'Occupancy',
                'description' => 'Units on their properties that have an active lease.',
                'pulls_from' => 'Management: units and leases on the properties they look after',
                'suits' => ['field_officer', 'zone_lead'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 95.0, 'worst' => 70.0, 'group' => 'Properties',
                'help' => 'Units on their properties that have an active lease, as at the day the review is opened. It uses leases, not the unit\'s occupied flag, which is not reliable.',
            ],
            'expired_lease_share' => [
                'label' => 'Leases past their end date', 'name' => 'Lease management',
                'description' => 'Leases renewed or closed when they end, so none stay open past their end date.',
                'pulls_from' => 'Management: leases on the properties they look after',
                'suits' => ['field_officer', 'zone_lead'],
                'unit' => 'percent', 'higher_is_better' => false, 'target' => 0.0, 'worst' => 5.0, 'group' => 'Properties',
                'help' => 'Active leases on their properties that are past their end date and are not open-ended, as a share of all their active leases. These need renewing or closing.',
            ],
            'absenteeism_rate' => [
                'label' => 'Absenteeism rate', 'name' => 'Attendance and punctuality',
                'description' => 'Days present against the days scheduled, and arriving on time.',
                'pulls_from' => 'HR: attendance records, approved leave and public holidays',
                'suits' => ['*'],
                'unit' => 'percent', 'higher_is_better' => false, 'target' => 3.0, 'worst' => 15.0, 'group' => 'Everyone',
                'help' => 'Days absent as a share of the scheduled working days (HR\'s formula). Approved leave and public holidays are not counted as absent. Needs attendance records.',
            ],
            'training_attendance_rate' => [
                'label' => 'Training attendance', 'name' => 'Training attendance',
                'description' => 'Attends the training sessions they are invited to.',
                'pulls_from' => 'HR: Learning and Development sessions they were invited to',
                'suits' => ['zone_lead', 'hr_operations'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 100.0, 'worst' => 40.0, 'group' => 'Everyone',
                'help' => 'Training sessions attended as a share of the sessions the person was invited to that fell in the period.',
            ],
            'ticket_response_rate' => [
                'label' => 'Tickets answered in time', 'name' => 'Help desk response',
                'description' => 'Support tickets are answered within the due time.',
                'pulls_from' => 'Support tickets assigned to their login',
                'suits' => ['it_support'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 95.0, 'worst' => 60.0, 'group' => 'Support',
                'help' => 'Support tickets assigned to them and created in the period that were answered by the response due time. Tickets still within their time are not counted yet.',
            ],
            'ticket_resolution_rate' => [
                'label' => 'Tickets resolved in time', 'name' => 'Help desk resolution',
                'description' => 'Support tickets are resolved within the due time.',
                'pulls_from' => 'Support tickets assigned to their login',
                'suits' => ['it_support'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 95.0, 'worst' => 60.0, 'group' => 'Support',
                'help' => 'Support tickets assigned to them and created in the period that were resolved by the resolution due time (time the ticket was paused is already allowed for).',
            ],
            'return_prepared_on_time' => [
                'label' => 'Returns ready by the due date', 'name' => 'Returns prepared on time',
                'description' => 'The returns of the properties they look after are prepared and sent on for approval by the day the landlord is due to be paid.',
                'pulls_from' => 'Management: returns, and the payment day on each service agreement, for the properties they look after',
                'suits' => ['field_officer', 'zone_lead'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 90.0, 'worst' => 40.0, 'group' => 'Returns',
                'help' => 'Of the returns that fell due in the period on their properties (as officer, zone manager or zone supervisor), the share that was ready and sent on by the landlord payment day on the service agreement. A return still with the preparer after that day counts as late; one with no dates on record is left out. Most agreements say the 6th, so this is a strict measure: set the target to suit.',
            ],
            'return_approved_on_time' => [
                'label' => 'Returns approved by the due date', 'name' => 'Returns approved on time',
                'description' => 'The returns that reach them to check or approve are dealt with by the day the landlord is due to be paid.',
                'pulls_from' => 'Management: the approval trail of each return, and the payment day on its service agreement',
                'suits' => ['zone_lead', 'property_management', 'audit'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 90.0, 'worst' => 40.0, 'group' => 'Returns',
                'help' => 'Of the returns that fell due in the period and have their name on the approval trail, the share they acted on by the due date. A return waiting with them after the due date counts as late. The old system only wrote names, so a name is credited to a staff member only when it clearly is that one person.',
            ],
            'return_paid_on_time' => [
                'label' => 'Returns paid by the due date', 'name' => 'Returns paid on time',
                'description' => 'Landlords are paid by the payment day on their service agreement.',
                'pulls_from' => 'Accounts: the date each return was paid, against the payment day on the service agreement',
                'suits' => ['accounts'],
                'unit' => 'percent', 'higher_is_better' => true, 'target' => 95.0, 'worst' => 50.0, 'group' => 'Returns',
                'help' => 'For people in the Accounts team: of the returns that fell due in the period, the share paid by the due date. Everyone in the team has the same figure, because the team pays them together. A return that is still unpaid after its due date counts as late; returns paid before paid dates were recorded are left out.',
            ],
        ];
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && $key !== '' && array_key_exists($key, self::catalogue());
    }

    /** The catalogue as the KPIs page needs it: a list, each with its key. */
    public static function options(): array
    {
        $out = [];
        foreach (self::catalogue() as $key => $definition) {
            $out[] = ['key' => $key] + $definition;
        }

        return $out;
    }

    /**
     * The suggested rating (1 to 10) for a figure against a target: the target or better is 10, the measure's worst or worse is
     * 1, and in between it is a straight line. Rounded to a whole number, like the ratings people give.
     */
    public static function suggest(string $key, float $value, float $target): int
    {
        $definition = self::catalogue()[$key];
        $worst = $definition['worst'];

        if ($definition['higher_is_better']) {
            if ($target <= $worst) {
                $worst = $target > 0 ? $target * 0.5 : $target - 1;
            }
            $share = $value >= $target ? 1.0 : ($value <= $worst ? 0.0 : ($value - $worst) / ($target - $worst));
        } else {
            if ($target >= $worst) {
                $worst = $target > 0 ? $target * 2 : $target + 1;
            }
            $share = $value <= $target ? 1.0 : ($value >= $worst ? 0.0 : ($worst - $value) / ($worst - $target));
        }

        return max(1, min(10, (int) round(1 + 9 * $share)));
    }

    public static function flagFor(?int $suggested): string
    {
        if ($suggested === null) {
            return self::FLAG_NONE;
        }

        return $suggested >= 8 ? self::FLAG_GOOD : ($suggested >= 5 ? self::FLAG_WATCH : self::FLAG_CONCERN);
    }

    /**
     * The measured criteria of a review, keyed by the review item's id. Each says what the figure was for the staff member over
     * the cycle's period, the target, the suggested rating and, when there is nothing to show, why. A measure that cannot be
     * worked out is "no data"; it never stops the others or the review.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forReview(PerformanceReview $review): array
    {
        $review->loadMissing(['cycle', 'staff', 'items']);
        $items = $review->items->filter(fn ($item) => self::exists($item->measure_key));
        if ($items->isEmpty() || ! $review->staff || ! $review->cycle) {
            return [];
        }

        $start = Carbon::parse($review->cycle->period_start)->startOfDay();
        $end = Carbon::parse($review->cycle->period_end)->startOfDay();
        $worked = [];
        $out = [];

        foreach ($items as $item) {
            $key = $item->measure_key;
            $worked[$key] ??= $this->work($key, $review->staff, $start, $end);
            $out[(int) $item->id] = $this->figureFrom($key, $worked[$key], $item->target_value !== null ? (float) $item->target_value : null);
        }

        return $out;
    }

    /**
     * One person's figure for a measure over a period, with the target and the rating it suggests: the same shape as a review
     * shows. The preview on the KPIs page and the reviews both come through here, so they can never disagree.
     *
     * @return array<string, mixed>
     */
    public function figure(string $key, Staff $staff, Carbon $start, Carbon $end, ?float $target = null): array
    {
        return $this->figureFrom($key, $this->work($key, $staff, $start->copy()->startOfDay(), $end->copy()->startOfDay()), $target);
    }

    /** @param array{value: float|null, note: string|null} $result */
    private function figureFrom(string $key, array $result, ?float $target): array
    {
        $definition = self::catalogue()[$key];
        $target ??= $definition['target'];
        $value = $result['value'];
        $suggested = $value === null ? null : self::suggest($key, $value, $target);

        return [
            'key' => $key,
            'label' => $definition['label'],
            'unit' => $definition['unit'],
            'higher_is_better' => $definition['higher_is_better'],
            'value' => $value === null ? null : round($value, 2),
            'display' => $value === null ? 'No data' : $this->show($value, $definition['unit']),
            'target' => $target,
            'target_display' => ($definition['higher_is_better'] ? 'at least ' : 'at most ').$this->show($target, $definition['unit']),
            'suggested' => $suggested,
            'flag' => self::flagFor($suggested),
            'note' => $result['note'],
        ];
    }

    /**
     * The criteria library for a position: every measure as a ready-made criterion (its name, wording, where its data comes
     * from, the usual target), the ones that suit the position's set first. $setKey is a set of PerformanceStarterKpisSeeder.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function library(?string $setKey): array
    {
        $entries = [];
        foreach (self::catalogue() as $key => $definition) {
            $suits = $setKey !== null && (in_array('*', $definition['suits'], true) || in_array($setKey, $definition['suits'], true));
            $entries[] = ['key' => $key, 'suggested' => $suits] + $definition;
        }
        // Suggested first, keeping the catalogue's own order inside each group
        usort($entries, fn ($a, $b) => [$b['suggested'], array_search($a['key'], array_keys(self::catalogue()), true)] <=> [$a['suggested'], array_search($b['key'], array_keys(self::catalogue()), true)]);

        return $entries;
    }

    /**
     * The period a preview looks at: the latest cycle that has ended, or the last 90 days when there is none.
     *
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    public static function previewPeriod(): array
    {
        $cycle = PerformanceCycle::whereDate('period_end', '<', Carbon::today())->orderByDesc('period_end')->first();
        if ($cycle) {
            $from = Carbon::parse($cycle->period_start)->startOfDay();
            $to = Carbon::parse($cycle->period_end)->startOfDay();

            return [$from, $to, $cycle->name.' ('.$from->format('d M Y').' to '.$to->format('d M Y').')'];
        }

        return [Carbon::today()->subDays(90), Carbon::yesterday(), 'the last 90 days'];
    }

    /**
     * What a measure would show today for the people who hold a position, so HR sees it calculate before adding the criterion.
     * Those with something to measure come first (a person with properties for a property measure, a login for tickets), and
     * it stops after $limit people or $seconds, saying how many there were in all.
     *
     * @return array{period: string, measure: array<string, mixed>, rows: array<int, array<string, mixed>>, total: int, shown: int, with_data: int}
     */
    public function preview(int $positionId, string $key, ?float $target = null, int $limit = 8, float $seconds = 15.0): array
    {
        [$start, $end, $label] = self::previewPeriod();
        $definition = self::catalogue()[$key];

        $holders = Staff::where('current_status_id', 1)->where('position_id', $positionId)->orderBy('full_names')->get();
        $first = $this->peopleWithSomethingToMeasure($definition['group']);
        if ($first !== []) {
            $holders = $holders->sortBy(fn ($staff) => isset($first[$staff->id]) ? 0 : 1)->values();
        }

        $began = microtime(true);
        $rows = [];
        foreach ($holders->take($limit) as $staff) {
            if ($rows !== [] && microtime(true) - $began > $seconds) {
                break;
            }
            $figure = $this->figure($key, $staff, $start, $end, $target);
            $rows[] = ['staff_id' => (int) $staff->id, 'name' => $staff->full_names] + $figure;
        }

        return [
            'period' => $label,
            'measure' => ['key' => $key, 'label' => $definition['label'], 'target' => $target ?? $definition['target'], 'target_display' => $rows[0]['target_display'] ?? null],
            'rows' => $rows,
            'total' => $holders->count(),
            'shown' => count($rows),
            'with_data' => count(array_filter($rows, fn ($row) => $row['value'] !== null)),
        ];
    }

    /** @return array<int, true> staff ids that have properties (for the property measures) or a login (for tickets) */
    private function peopleWithSomethingToMeasure(string $group): array
    {
        $ids = [];
        if (in_array($group, ['Properties', 'Returns'], true) && Schema::hasTable('sys_pm_properties')) {
            foreach (['field_officer_id', 'zone_manager_id', 'zone_supervisor_id'] as $column) {
                foreach (DB::table('sys_pm_properties')->where('active', 1)->whereNotNull($column)->distinct()->pluck($column) as $id) {
                    $ids[(int) $id] = true;
                }
            }
        } elseif ($group === 'Support') {
            foreach (User::whereNotNull('staff_id')->pluck('staff_id')->merge(UserStaffLink::pluck('staff_id')) as $id) {
                $ids[(int) $id] = true;
            }
        }

        return $ids;
    }

    // ── working the figures out ────────────────────────────────────────────

    /** @return array{value: float|null, note: string|null} */
    private function work(string $key, Staff $staff, Carbon $start, Carbon $end): array
    {
        try {
            return match ($key) {
                'absenteeism_rate' => $this->absenteeism($staff, $start, $end),
                'training_attendance_rate' => $this->training($staff, $start, $end),
                'rent_collection_rate' => $this->rentCollection($staff, $start, $end),
                'occupancy_rate' => $this->occupancy($staff),
                'expired_lease_share' => $this->expiredLeases($staff),
                'ticket_response_rate' => $this->tickets($staff, $start, $end, 'response_due', 'answered_at'),
                'ticket_resolution_rate' => $this->tickets($staff, $start, $end, 'resolution_due', 'resolved_at'),
                'return_prepared_on_time' => $this->returns->prepared($staff, $start, $end),
                'return_approved_on_time' => $this->returns->approved($staff, $start, $end),
                'return_paid_on_time' => $this->returns->paid($staff, $start, $end),
            };
        } catch (\Throwable $exception) {
            report($exception);

            return $this->none('This could not be worked out just now.');
        }
    }

    private function none(string $note): array
    {
        return ['value' => null, 'note' => $note];
    }

    private function absenteeism(Staff $staff, Carbon $start, Carbon $end): array
    {
        $figures = $this->metrics->figures($staff, $start, $end);
        if (! $figures['has_attendance'] || $figures['scheduled_days'] <= 0) {
            return $this->none('No attendance records for this period.');
        }

        return [
            'value' => $figures['absent_days'] / $figures['scheduled_days'] * 100,
            'note' => $this->number($figures['absent_days']).' days absent out of '.$this->number($figures['scheduled_days']).' scheduled.',
        ];
    }

    private function training(Staff $staff, Carbon $start, Carbon $end): array
    {
        if (! Schema::hasTable('training_session_attendees') || ! Schema::hasTable('training_sessions')) {
            return $this->none('Training records are not available.');
        }

        $until = $end->copy()->endOfDay();
        if ($until->gt(now())) {
            $until = now();
        }
        $base = DB::table('training_session_attendees as a')
            ->join('training_sessions as s', 's.id', '=', 'a.training_session_id')
            ->where('a.staff_id', $staff->id)
            ->whereBetween('s.scheduled_at', [$start->copy()->startOfDay(), $until]);

        $invited = (clone $base)->count();
        if ($invited === 0) {
            return $this->none('Not invited to any training session in this period.');
        }
        $attended = (clone $base)->whereNotNull('a.attended_at')->count();

        return ['value' => $attended / $invited * 100, 'note' => "Attended {$attended} of {$invited} sessions."];
    }

    /** The active properties the person looks after: officer, zone manager or zone supervisor (the same three the property pages use). */
    private function propertyIds(Staff $staff): array
    {
        if (isset($this->properties[$staff->id])) {
            return $this->properties[$staff->id];
        }
        if (! Schema::hasTable('sys_pm_properties')) {
            return $this->properties[$staff->id] = [];
        }

        return $this->properties[$staff->id] = DB::table('sys_pm_properties')
            ->where('active', 1)
            ->where(fn ($query) => $query->where('field_officer_id', $staff->id)->orWhere('zone_manager_id', $staff->id)->orWhere('zone_supervisor_id', $staff->id))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function rentCollection(Staff $staff, Carbon $start, Carbon $end): array
    {
        $ids = $this->propertyIds($staff);
        if ($ids === []) {
            return $this->none('No properties are assigned to this person.');
        }

        $row = DB::table('sys_pm_debtors_invoices')
            ->whereIn('property_id', $ids)
            ->whereBetween('date_time', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->selectRaw('COALESCE(SUM(total_amount), 0) as billed, COALESCE(SUM(current_balance), 0) as owing')
            ->first();

        $billed = (float) $row->billed;
        $owing = max(0.0, (float) $row->owing);
        if ($billed <= 0) {
            return $this->none('Nothing was invoiced on their properties in this period.');
        }

        return [
            'value' => max(0.0, min(100.0, ($billed - $owing) / $billed * 100)),
            'note' => 'Invoiced '.number_format($billed).' on '.count($ids).' properties; '.number_format($owing).' still owing today.',
        ];
    }

    /** A unit is occupied when it has an active lease, the rule Unit::activeLeaseAgreement() and the vacancy checks use. */
    private function occupancy(Staff $staff): array
    {
        $ids = $this->propertyIds($staff);
        if ($ids === []) {
            return $this->none('No properties are assigned to this person.');
        }

        $total = DB::table('sys_pm_units')->whereIn('property_id', $ids)->count();
        if ($total === 0) {
            return $this->none('Their properties have no units.');
        }
        $occupied = DB::table('sys_pm_units as u')->whereIn('u.property_id', $ids)
            ->whereExists(fn ($lease) => $this->activeLease($lease->selectRaw('1')->from('sys_pm_lease_agreements as l')->whereColumn('l.unit_id', 'u.id'), 'l'))
            ->count();

        return ['value' => $occupied / $total * 100, 'note' => "{$occupied} of {$total} units have an active lease today."];
    }

    private function expiredLeases(Staff $staff): array
    {
        $ids = $this->propertyIds($staff);
        if ($ids === []) {
            return $this->none('No properties are assigned to this person.');
        }

        $active = fn () => $this->activeLease(DB::table('sys_pm_lease_agreements as l')->whereIn('l.property_id', $ids), 'l');
        $total = $active()->count();
        if ($total === 0) {
            return $this->none('Their properties have no active leases.');
        }
        $expired = $active()->where('l.open_ended', false)->whereNotNull('l.date_end')->where('l.date_end', '<', Carbon::today())->count();

        return ['value' => $expired / $total * 100, 'note' => "{$expired} of {$total} active leases are past their end date."];
    }

    /** Pending or approved, and not on its way out: Unit::activeLeaseAgreement(). */
    private function activeLease($query, string $alias)
    {
        return $query->whereIn("{$alias}.current_status_id", [1, 5])
            ->where(fn ($inner) => $inner->whereNull("{$alias}.lease_status")->orWhere("{$alias}.lease_status", '!=', 'Vacating'));
    }

    private function tickets(Staff $staff, Carbon $start, Carbon $end, string $dueColumn, string $doneColumn): array
    {
        if (! Schema::hasTable('cb_tickets')) {
            return $this->none('Support tickets are not available.');
        }
        $users = User::where('staff_id', $staff->id)->pluck('id')
            ->merge(UserStaffLink::where('staff_id', $staff->id)->pluck('user_id'))->unique()->values()->all();
        if ($users === []) {
            return $this->none('This person has no login, so no tickets are assigned to them.');
        }

        // Counted once the time is up or the ticket is done; a ticket still inside its time is not a miss yet
        $counted = DB::table('cb_tickets')->whereIn('assigned_to', $users)
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->whereNotNull($dueColumn)
            ->where(fn ($query) => $query->whereNotNull($doneColumn)->orWhere($dueColumn, '<', now()));
        $total = (clone $counted)->count();
        if ($total === 0) {
            return $this->none('No tickets assigned to them in this period have reached their due time.');
        }
        $onTime = (clone $counted)->whereNotNull($doneColumn)->whereColumn($doneColumn, '<=', $dueColumn)->count();

        return ['value' => $onTime / $total * 100, 'note' => "{$onTime} of {$total} tickets on time."];
    }

    // ── showing them ───────────────────────────────────────────────────────

    private function show(float $value, string $unit): string
    {
        return $this->number($value, 1).($unit === 'percent' ? '%' : '');
    }

    private function number(float $value, int $decimals = 1): string
    {
        $text = number_format($value, $decimals, '.', '');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
