<?php

namespace App\Services\Risk;

use App\Models\Staff;
use App\Services\ProbationReviews;
use App\Services\StaffDisabilityExpiry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The compliance checklist: staff by staff, what is missing or about to run out. Each check lists the people behind its count so HR can fix
 * each record. A check that cannot be made because the data is not held says so, and one that fails does not stop the others.
 */
class ComplianceChecklist
{
    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    /** The most hours the document allows in two consecutive weeks. */
    public const TWO_WEEK_CAP_HOURS = 116;

    public function __construct(private Workforce $workforce)
    {
    }

    /**
     * @return array<int, array{key: string, title: string, severity: string, why: string, fix: string, count: int, rows: array<int, array{id: ?int, name: string, number: ?string, detail: string}>, state: string, note: ?string}>
     */
    public function run(?CarbonInterface $today = null): array
    {
        $today = ($today ? CarbonImmutable::instance($today) : CarbonImmutable::today())->startOfDay();
        $employed = (array) config('risk.employed_statuses', [1, 2, 4]);

        $checks = [
            fn () => $this->probation($today),
            fn () => $this->contractsExpired($today, $employed),
            fn () => $this->contractsExpiring($today, $employed),
            fn () => $this->noContract($today, $employed),
            fn () => $this->workPermits($today, $employed),
            fn () => $this->disabilityCertificates(),
            fn () => $this->loginsOfLeavers(),
            fn () => $this->twoWeekHours($today),
            fn () => $this->missingField('no_hire_date', 'No hire date', self::MEDIUM, 'Tenure, headcount and leave allocation cannot be worked out.', 'Enter the hire date on the staff record.', $employed,
                fn ($q) => $q->where(fn ($w) => $w->whereNull('hire_date')->orWhere('hire_date', '')), 'No hire date recorded'),
            fn () => $this->missingField('no_kra_pin', 'No KRA PIN', self::MEDIUM, 'PAYE and statutory returns need each staff member\'s PIN.', 'Enter the KRA PIN on the staff record.', $employed,
                fn ($q) => $q->where(fn ($w) => $w->whereNull('pin_number')->orWhere('pin_number', '')), 'No KRA PIN recorded'),
            fn () => $this->missingField('no_nssf', 'No NSSF number', self::MEDIUM, 'NSSF returns need each staff member\'s number.', 'Enter the NSSF number on the staff record.', $employed,
                fn ($q) => $q->where(fn ($w) => $w->whereNull('nssf_number')->orWhere('nssf_number', '')), 'No NSSF number recorded'),
            fn () => $this->missingField('no_sha', 'No SHA number', self::MEDIUM, 'SHA contributions need each staff member\'s number.', 'Enter the SHA number on the staff record.', $employed,
                fn ($q) => $q->where(fn ($w) => $w->whereNull('nhif_number')->orWhere('nhif_number', '')), 'No SHA number recorded'),
            fn () => $this->missingField('no_id', 'No ID or passport number', self::HIGH, 'Every staff member needs an identity document number on record.', 'Enter the national ID or passport number on the staff record.', $employed,
                fn ($q) => $q->where(fn ($w) => $w->whereNull('national_id')->orWhere('national_id', ''))->where(fn ($w) => $w->whereNull('passport')->orWhere('passport', '')), 'No ID or passport number recorded'),
            fn () => $this->helbCertificate($employed),
            fn () => $this->leftWithNoExitDate(),
            fn () => $this->needsData('sick_leave_certificate', 'Sick leave without a medical certificate', self::MEDIUM,
                'Section 30 of the Employment Act 2007 asks for a medical certificate for sick leave.',
                'Leave applications do not record whether a certificate was attached, so this cannot be checked yet.'),
        ];

        $results = [];
        foreach ($checks as $check) {
            try {
                $results[] = $check();
            } catch (\Throwable $exception) {
                report($exception);
                $results[] = ['key' => 'error_' . count($results), 'title' => 'A check could not be made', 'severity' => self::LOW, 'why' => '', 'fix' => '', 'count' => 0, 'rows' => [], 'state' => 'error',
                    'note' => 'It failed with: ' . $exception->getMessage()];
            }
        }

        return $results;
    }

    /** @return array{high: int, medium: int, low: int, total: int} the number of people on the checks that need attention, by severity */
    public static function counts(array $checks): array
    {
        $counts = [self::HIGH => 0, self::MEDIUM => 0, self::LOW => 0, 'total' => 0];
        foreach ($checks as $check) {
            if ($check['state'] === 'attention') {
                $counts[$check['severity']] += $check['count'];
                $counts['total'] += $check['count'];
            }
        }

        return $counts;
    }

    // ── the checks ──────────────────────────────────────────────────────

    private function check(string $key, string $title, string $severity, string $why, string $fix, Collection $rows, ?string $note = null): array
    {
        return ['key' => $key, 'title' => $title, 'severity' => $severity, 'why' => $why, 'fix' => $fix, 'count' => $rows->count(), 'rows' => $rows->values()->all(),
            'state' => $rows->isEmpty() ? 'clear' : 'attention', 'note' => $note];
    }

    private function needsData(string $key, string $title, string $severity, string $why, string $note): array
    {
        return ['key' => $key, 'title' => $title, 'severity' => $severity, 'why' => $why, 'fix' => '', 'count' => 0, 'rows' => [], 'state' => 'needs_data', 'note' => $note];
    }

    private function row(object|array $staff, string $detail): array
    {
        // An Eloquent model must be read through its attributes: casting it to an array gives its internals, not the record
        $staff = $staff instanceof \Illuminate\Database\Eloquent\Model ? $staff->getAttributes() : (array) $staff;

        return ['id' => isset($staff['id']) ? (int) $staff['id'] : null, 'name' => (string) ($staff['full_names'] ?? $staff['name'] ?? ''), 'number' => $staff['staff_number'] ?? $staff['number'] ?? null, 'detail' => $detail];
    }

    private function missingField(string $key, string $title, string $severity, string $why, string $fix, array $employed, callable $missing, string $detail): array
    {
        $rows = $missing(DB::table('sys_staff')->whereIn('current_status_id', $employed))->orderBy('full_names')->get(['id', 'full_names', 'staff_number'])->map(fn ($s) => $this->row($s, $detail));

        return $this->check($key, $title, $severity, $why, $fix, $rows);
    }

    /** The newest active contract of each employed staff member. @return Collection<int, object> keyed by staff id */
    private function newestContracts(array $employed): Collection
    {
        $contracts = DB::table('sys_hr_employee_contracts as c')->join('sys_staff as s', 's.id', '=', 'c.staff_id')->whereIn('s.current_status_id', $employed)
            ->where('c.current_status_id', 5)->orderByDesc('c.date_start')->orderByDesc('c.id')->get(['c.staff_id', 'c.date_end', 's.full_names', 's.staff_number']);

        return $contracts->unique('staff_id')->keyBy('staff_id');
    }

    private function contractsExpired(CarbonImmutable $today, array $employed): array
    {
        $rows = $this->newestContracts($employed)->filter(fn ($c) => $c->date_end && CarbonImmutable::parse($c->date_end)->startOfDay()->lt($today))
            ->map(fn ($c) => $this->row(['id' => $c->staff_id, 'full_names' => $c->full_names, 'staff_number' => $c->staff_number], 'Contract ended on ' . CarbonImmutable::parse($c->date_end)->format('d M Y')))->sortBy('name');

        return $this->check('contract_expired', 'Contract has expired', self::HIGH, 'The person is still employed on a contract that has ended.', 'Renew the contract, or record the termination.', $rows);
    }

    private function contractsExpiring(CarbonImmutable $today, array $employed): array
    {
        $rows = $this->newestContracts($employed)->filter(function ($c) use ($today) {
            $end = $c->date_end ? CarbonImmutable::parse($c->date_end)->startOfDay() : null;

            return $end && $end->gte($today) && $end->lte($today->addDays(30));
        })->map(fn ($c) => $this->row(['id' => $c->staff_id, 'full_names' => $c->full_names, 'staff_number' => $c->staff_number], 'Contract ends on ' . CarbonImmutable::parse($c->date_end)->format('d M Y')))->sortBy('name');

        return $this->check('contract_expiring', 'Contract ends within 30 days', self::MEDIUM, 'Renewals need to be decided before the contract ends.', 'Prepare the renewal or the exit.', $rows);
    }

    private function noContract(CarbonImmutable $today, array $employed): array
    {
        // A contract with no staff member would turn NOT IN into "nobody", so blanks are dropped
        $with = DB::table('sys_hr_employee_contracts')->where('current_status_id', 5)->pluck('staff_id')->filter()->unique()->values()->all();
        $rows = DB::table('sys_staff')->whereIn('current_status_id', $employed)->whereNotIn('id', $with)->orderBy('full_names')->get(['id', 'full_names', 'staff_number'])
            ->map(fn ($s) => $this->row($s, 'No active contract'));

        return $this->check('no_contract', 'Employed with no active contract', self::HIGH, 'No contract means no salary for payroll to pay, and no terms on record.', 'Add the contract, or correct the staff status.', $rows);
    }

    private function workPermits(CarbonImmutable $today, array $employed): array
    {
        $limit = $today->addDays((int) config('risk.expiry_window_days', 60));
        $rows = DB::table('sys_staff')->whereIn('current_status_id', $employed)->whereNotNull('work_permit_expiry')->whereDate('work_permit_expiry', '<=', $limit->toDateString())
            ->orderBy('work_permit_expiry')->get(['id', 'full_names', 'staff_number', 'work_permit_expiry'])
            ->map(function ($s) use ($today) {
                $end = CarbonImmutable::parse($s->work_permit_expiry)->startOfDay();

                return $this->row($s, $end->lt($today) ? 'Permit expired on ' . $end->format('d M Y') : 'Permit expires on ' . $end->format('d M Y'));
            });

        return $this->check('work_permit', 'Work permit expired or expiring', self::HIGH, 'Employing someone without a valid work permit is an offence.', 'Renew the permit and record the new expiry date.', $rows);
    }

    private function disabilityCertificates(): array
    {
        $summary = app(StaffDisabilityExpiry::class)->summary();
        $rows = collect($summary['staff'])->map(fn ($s) => $this->row(['id' => $s['id'], 'name' => $s['name'], 'number' => $s['staff_number']],
            $s['days'] < 0 ? 'Certificate expired on ' . $s['expires'] : 'Certificate expires on ' . $s['expires']));
        $missing = Staff::whereRaw('upper(trim(disability)) = ?', ['YES'])->where('current_status_id', '!=', 3)->whereNull('disability_exemption_expiry')->orderBy('full_names')->get(['id', 'full_names', 'staff_number'])
            ->map(fn ($s) => $this->row($s, 'Marked as having a disability with no certificate expiry date'));

        return $this->check('disability_certificate', 'Tax exemption certificate expired, expiring or undated', self::MEDIUM,
            'The tax exemption only applies while the certificate is valid.', 'Get the renewed certificate, or record its expiry date.', $rows->concat($missing));
    }

    private function loginsOfLeavers(): array
    {
        $links = DB::table('sys_user_staff_links')->pluck('staff_id', 'user_id');
        $rows = DB::table('josya_users as u')->where(fn ($q) => $q->whereNull('u.block')->orWhere('u.block', 0))->get(['u.id', 'u.name', 'u.staff_id'])
            ->map(function ($user) use ($links) {
                $staffId = $user->staff_id ?: ($links[$user->id] ?? null);

                return $staffId ? [$user, (int) $staffId] : null;
            })->filter()->map(function ($pair) {
                [$user, $staffId] = $pair;
                $staff = DB::table('sys_staff')->where('id', $staffId)->where('current_status_id', 3)->first(['id', 'full_names', 'staff_number']);

                return $staff ? $this->row($staff, 'Login "' . $user->name . '" is still active') : null;
            })->filter()->unique('id');

        return $this->check('login_terminated', 'Staff who have left still have a working login', self::HIGH,
            'Someone who has left should not be able to open the system.', 'Block the login on the System Users page.', $rows->sortBy('name'));
    }

    private function twoWeekHours(CarbonImmutable $today): array
    {
        $cap = self::TWO_WEEK_CAP_HOURS;
        $title = 'Over ' . $cap . ' hours in two weeks';
        $why = $cap . ' hours is the most anyone should work in two consecutive weeks.';
        $since = $today->subDays(90);
        $records = DB::table('sys_hr_employees_attendance_255_repeat as r')->join('sys_hr_employees_attendance as a', 'a.id', '=', 'r.parent_id')
            ->whereBetween('r.date', [$since->toDateString() . ' 00:00:00', $today->toDateString() . ' 23:59:59'])->get(['a.employee_id', 'r.date', 'r.time_in', 'r.time_out', 'r.hours']);
        if ($records->isEmpty()) {
            return $this->needsData('two_week_hours', $title, self::HIGH, $why, 'There are no attendance records in the last 90 days.');
        }

        $rows = collect();
        $names = DB::table('sys_staff')->get(['id', 'full_names', 'staff_number'])->keyBy(fn ($s) => (string) $s->staff_number);
        foreach ($records->groupBy('employee_id') as $number => $days) {
            $perDay = [];
            foreach ($days as $day) {
                $date = substr((string) $day->date, 0, 10);
                $hours = $day->hours !== null && (float) $day->hours > 0 ? (float) $day->hours
                    : ($day->time_in && $day->time_out && strtotime($day->time_out) > strtotime($day->time_in) ? (strtotime($day->time_out) - strtotime($day->time_in)) / 3600 : 0.0);
                $perDay[$date] = max($perDay[$date] ?? 0.0, $hours);
            }
            $worst = 0.0;
            $worstStart = null;
            foreach (array_keys($perDay) as $start) {
                $end = CarbonImmutable::parse($start)->addDays(13)->toDateString();
                $sum = array_sum(array_filter($perDay, fn ($d) => $d >= $start && $d <= $end, ARRAY_FILTER_USE_KEY));
                if ($sum > $worst) {
                    [$worst, $worstStart] = [$sum, $start];
                }
            }
            if ($worst > $cap && ($staff = $names->get((string) $number))) {
                $rows->push($this->row($staff, round($worst, 1) . ' hours in the two weeks from ' . CarbonImmutable::parse($worstStart)->format('d M Y')));
            }
        }

        return $this->check('two_week_hours', $title, self::HIGH, $why, 'Review the schedule and the overtime approved.', $rows->sortBy('name'), 'The last 90 days of attendance records were looked at.');
    }

    private function helbCertificate(array $employed): array
    {
        if (!Schema::hasTable('employee_documents') || !Schema::hasTable('document_types')) {
            return $this->needsData('helb_certificate', 'HELB compliance certificate missing', self::MEDIUM, 'The certificate is required for every staff member.', 'Documents are not set up.');
        }
        $typeId = DB::table('document_types')->where('name', 'HELB Compliance Certificate')->value('id');
        $with = $typeId ? DB::table('employee_documents')->where('document_type_id', $typeId)->pluck('employee_id')->filter()->unique()->values()->all() : [];
        $rows = DB::table('sys_staff')->whereIn('current_status_id', $employed)->whereNotIn('id', $with)->whereNull('helb_certificate_exception_at')->orderBy('full_names')
            ->get(['id', 'full_names', 'staff_number'])->map(fn ($s) => $this->row($s, 'No HELB compliance certificate and no exception recorded'));

        return $this->check('helb_certificate', 'HELB compliance certificate missing', self::MEDIUM, 'The certificate is required for every staff member, whether or not they ever had a HELB loan.',
            'Attach the certificate, or have the HR Manager record an exception with a reason.', $rows);
    }

    private function probation(CarbonImmutable $today): array
    {
        if (!Schema::hasTable('hr_probation_reviews')) {
            return $this->needsData('probation', 'Probation decision overdue or review not scheduled', self::HIGH, 'Probation must be confirmed, extended or ended before it runs out.', 'The probation tables are not set up.');
        }
        $rows = app(ProbationReviews::class)->openRows(null, $today)->filter(fn ($r) => in_array($r['state']['stage'], [ProbationReviews::STAGE_OVERDUE, ProbationReviews::STAGE_NEEDS_MEETING, ProbationReviews::STAGE_MEETING_DUE, ProbationReviews::STAGE_MEETING_HELD], true))
            ->map(fn ($r) => $this->row($r['staff'], $r['state']['label'] . ': probation ends ' . $r['state']['end']->format('d M Y')));

        return $this->check('probation', 'Probation decision overdue or review not scheduled', self::HIGH, 'Probation must be confirmed, extended or ended before it runs out.', 'Open Probation Reviews and schedule the meeting or record the decision.', $rows);
    }

    private function leftWithNoExitDate(): array
    {
        $unknown = $this->workforce->unknownExits();
        $estimated = $this->workforce->all()->filter(fn ($p) => $p['left'] && $p['end'] !== null && $p['end_source'] !== Workforce::SOURCE_RECORDED)->count();
        $rows = $unknown->map(fn ($p) => $this->row($p, 'Marked Terminated: no exit date, payslip or contract end to estimate from'));

        return $this->check('left_no_exit_date', 'Left with no exit date', self::LOW, 'Turnover, retention and probation figures cannot place them in any period.', 'Record a past exit for them in Employee Termination.', $rows,
            $estimated > 0 ? "{$estimated} more have only an estimated exit date (from the last payslip or contract end): recording a past exit in Employee Termination replaces it." : null);
    }
}
