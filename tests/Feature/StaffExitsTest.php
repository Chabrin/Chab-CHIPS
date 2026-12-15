<?php

namespace Tests\Feature;

use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\ExitInterview;
use App\Models\SalaryAdvance;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\StaffExits;
use App\Services\Risk\ExitDates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\TestCase;

/**
 * The staff exit process: start (the contract ends on the last working day), clearance, the exit interview, then complete once the last working
 * day has passed and that month's payroll is approved; cancel and reopen; and the daily check that switches off the login. Today is 11 Dec 2026.
 */
class StaffExitsTest extends TestCase
{
    use BuildsStaffExitTables;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $this->buildStaffExitTables();
    }

    private function exits(): StaffExits
    {
        return app(StaffExits::class);
    }

    private function start(array $overrides = [], int $staffId = 10): EmployeeTermination
    {
        return $this->exits()->start(array_merge([
            'staff_id' => $staffId, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-20', 'last_working_day' => '2026-12-20', 'reason' => 'Joining another company',
        ], $overrides), [], 1060);
    }

    /** An exit that has everything but the final payroll: the last working day was 5 December. */
    private function nearlyDone(): EmployeeTermination
    {
        $exit = $this->start(['notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05']);
        $this->exits()->saveClearance($exit, ['assets_status' => 'returned', 'handover_status' => 'done', 'handover_staff_id' => 11], 1060);
        $this->exits()->skipInterview($exit, 'Declined the interview', 1060);
        $this->approveDues($exit);

        return $exit->fresh();
    }

    private function errorsOf(callable $work): array
    {
        try {
            $work();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Expected the rules to refuse it.');
    }

    private function contractEnd(int $id): ?string
    {
        $end = DB::table('sys_hr_employee_contracts')->where('id', $id)->value('date_end');

        return $end ? substr($end, 0, 10) : null;
    }

    /* ------------------------------------------------------------------- start */

    public function test_starting_an_exit_ends_the_contract_on_the_last_working_day_and_keeps_the_person_employed(): void
    {
        $exit = $this->start();

        $this->assertTrue($exit->isOpen());
        $this->assertSame('2026-12-20', $exit->last_working_day->toDateString());
        $this->assertSame('2026-12-20', $this->contractEnd(100), 'payroll pays the contract up to its end, so the final month stops on the last day');
        $this->assertSame(['100' => null], array_map(fn ($v) => $v, $exit->contract_ends_before + []), 'the original end is kept so a cancel can put it back');
        $this->assertSame(100, (int) $exit->contract_id);
        $this->assertSame(6, (int) $exit->years_served, 'hired 1 Mar 2020, leaving 20 Dec 2026');
        $this->assertSame(360000.0, (float) $exit->pay_per_year);
        $this->assertSame(1, (int) DB::table('sys_staff')->where('id', 10)->value('current_status_id'), 'still Active until the exit is completed');
        $this->assertSame(EmployeeTerminationEvent::STARTED, $exit->events()->first()->type);
        $this->assertStringContainsString('contract end date was set to 20 Dec 2026', $exit->events()->first()->summary);
    }

    public function test_the_start_form_rules(): void
    {
        $this->assertArrayHasKey('staff_id', $this->errorsOf(fn () => $this->start(['staff_id' => 999])));
        $this->assertArrayHasKey('way', $this->errorsOf(fn () => $this->start(['way' => 99])));
        $this->assertArrayHasKey('last_working_day', $this->errorsOf(fn () => $this->start(['last_working_day' => ''])));
        $this->assertSame(['The last working day is before Person 10 started (01 Mar 2020).'], $this->errorsOf(fn () => $this->start(['notice_date' => '2019-12-01', 'last_working_day' => '2020-01-31']))['last_working_day']);
        $this->assertArrayHasKey('last_working_day', $this->errorsOf(fn () => $this->start(['last_working_day' => '2028-01-31'])));
        $this->assertSame(['Enter the date notice was given.'], $this->errorsOf(fn () => $this->start(['notice_date' => '']))['notice_date']);
        $this->assertSame(['The notice date cannot be in the future.'], $this->errorsOf(fn () => $this->start(['notice_date' => '2026-12-12']))['notice_date']);
        $this->assertSame(['Notice cannot be given after the last working day.'], $this->errorsOf(fn () => $this->start(['notice_date' => '2026-12-10', 'last_working_day' => '2026-12-09']))['notice_date']);
        $this->assertArrayHasKey('reason', $this->errorsOf(fn () => $this->start(['reason' => 'no'])));
        $this->assertSame(0, EmployeeTermination::count(), 'nothing was saved');
        $this->assertNull($this->contractEnd(100), 'and the contract was not touched');

        // A death or a summary dismissal needs no notice date
        $exit = $this->start(['way' => ExitTypes::DEATH, 'notice_date' => '', 'last_working_day' => '2026-12-09', 'reason' => 'Passed away']);
        $this->assertNull($exit->notice_date);

        // One open exit per person, and not for someone already marked Terminated
        $this->assertSame(['Person 10 already has an open exit. Open it from the list to change it.'], $this->errorsOf(fn () => $this->start())['staff_id']);
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $this->assertSame(['Person 11 is already marked as Terminated.'], $this->errorsOf(fn () => $this->start([], 11))['staff_id']);
    }

    public function test_a_contract_that_starts_after_the_last_working_day_stops_the_exit(): void
    {
        DB::table('sys_hr_employee_contracts')->insert(['id' => 101, 'staff_id' => 10, 'date_start' => '2027-01-01 00:00:00', 'current_status_id' => 5, 'basic_salary' => 32000]);

        $errors = $this->errorsOf(fn () => $this->start());

        $this->assertStringContainsString('starts on 01 Jan 2027, after the last working day', $errors['last_working_day'][0]);
        $this->assertNull($this->contractEnd(100), 'the whole start was undone');
    }

    public function test_short_notice_is_shown_but_does_not_stop_the_exit(): void
    {
        $exit = $this->start(['notice_date' => '2026-12-05', 'last_working_day' => '2026-12-20']);

        $warning = collect($this->exits()->warnings($exit))->first(fn ($w) => str_contains($w, 'Notice was given'));
        $this->assertNotNull($warning);
        $this->assertStringContainsString("1 month' notice is expected (until 05 Jan 2027)", $warning);
        $this->assertStringContainsString('16 days short', $warning);

        // Probation needs only 7 days
        $probation = $this->start(['way' => ExitTypes::PROBATION, 'notice_date' => '2026-12-05', 'last_working_day' => '2026-12-12'], 11);
        $this->assertFalse(collect($this->exits()->warnings($probation))->contains(fn ($w) => str_contains($w, 'Notice was given')));
    }

    public function test_moving_the_last_working_day_moves_the_contract_end_but_never_past_its_original_end(): void
    {
        DB::table('sys_hr_employee_contracts')->where('id', 110)->update(['date_end' => '2027-06-30 00:00:00']);
        $exit = $this->start(['last_working_day' => '2026-12-31'], 11);
        $this->assertSame('2026-12-31', $this->contractEnd(110));

        $this->exits()->updateDetails($exit->fresh(), ['way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-20', 'last_working_day' => '2027-01-15', 'reason' => 'Joining another company'], [], 1060);
        $this->assertSame('2027-01-15', $this->contractEnd(110));

        $exit = $this->exits()->updateDetails($exit->fresh(), ['way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-20', 'last_working_day' => '2027-08-01', 'reason' => 'Joining another company'], [], 1060);
        $this->assertSame('2027-06-30', $this->contractEnd(110), 'back to the original end, not stretched past it');
        $this->assertTrue(collect($this->exits()->warnings($exit))->contains(fn ($w) => str_contains($w, 'contract ended on 30 Jun 2027, before the last working day')));
        $this->assertStringContainsString('last working day 15 Jan 2027 to 01 Aug 2027', $exit->events()->first()->summary);
    }

    /* ------------------------------------------------------------------ stages */

    public function test_the_exit_moves_through_its_stages_and_can_be_completed_only_when_everything_is_done(): void
    {
        $exit = $this->start();
        $this->assertSame(StaffExits::STAGE_NOTICE, $this->exits()->state($exit)['stage']);
        $this->assertFalse($this->exits()->state($exit)['can_complete']);

        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:00:00'));
        $this->assertSame(StaffExits::STAGE_CLEARANCE, $this->exits()->state($exit->fresh())['stage']);

        $this->exits()->saveClearance($exit, ['assets_status' => 'returned'], 1060);
        $this->assertSame(StaffExits::STAGE_CLEARANCE, $this->exits()->state($exit->fresh())['stage'], 'both questions are needed');
        $this->exits()->saveClearance($exit, ['assets_status' => 'returned', 'handover_status' => 'not_needed'], 1060);
        $this->assertNotNull($exit->fresh()->clearance_done_at);
        $this->assertSame(StaffExits::STAGE_INTERVIEW, $this->exits()->state($exit->fresh())['stage']);

        $this->exits()->recordInterview($exit, ['feedback' => 'Good team, low pay.', 'would_recommend_rating' => 4], 1060);
        $state = $this->exits()->state($exit->fresh());
        $this->assertSame(StaffExits::STAGE_DUES, $state['stage']);
        $this->assertSame('Prepare the final dues, then the accountant approves them.', $state['next']);

        $this->approveDues($exit);
        $state = $this->exits()->state($exit->fresh());
        $this->assertSame(StaffExits::STAGE_PAYROLL, $state['stage']);
        $this->assertStringContainsString('Waiting for the December 2026 payroll to be approved', $state['next']);

        $this->approvePayroll(self::DECEMBER, 'draft');
        $this->assertSame(StaffExits::STAGE_PAYROLL, $this->exits()->state($exit->fresh())['stage'], 'a draft run can still be reversed and run again');
        $this->approvePayroll(self::DECEMBER);
        $state = $this->exits()->state($exit->fresh());
        $this->assertSame(StaffExits::STAGE_READY, $state['stage']);
        $this->assertTrue($state['can_complete']);
    }

    public function test_it_cannot_be_completed_before_the_last_working_day_has_passed_or_the_payroll_is_approved(): void
    {
        $exit = $this->start(['last_working_day' => '2026-12-11']);
        $this->exits()->saveClearance($exit, ['assets_status' => 'none', 'handover_status' => 'not_needed'], 1060);
        $this->exits()->skipInterview($exit, 'Declined the interview', 1060);
        $this->approvePayroll(self::DECEMBER);

        $errors = $this->errorsOf(fn () => $this->exits()->complete($exit->fresh(), 1060));
        $this->assertStringContainsString('Their last working day is today. The exit can be completed from tomorrow.', $errors['complete'][0]);

        $this->exits()->cancel($exit->fresh(), 'Started with the wrong day', 1060);
        $other = $this->nearlyDone();
        DB::table('payroll_runs')->delete();
        $this->assertStringContainsString('Waiting for the December 2026 payroll', $this->errorsOf(fn () => $this->exits()->complete($other, 1060))['complete'][0]);
        $this->assertSame(1, (int) DB::table('sys_staff')->where('id', 10)->value('current_status_id'));
    }

    public function test_the_final_payroll_has_nothing_to_wait_for_when_no_contract_runs_or_the_month_was_before_payroll(): void
    {
        $exits = $this->exits();
        $this->assertTrue($exits->finalPayroll(10, CarbonImmutable::parse('2026-10-15'))['done'], 'October has no period but later months do');
        $this->assertFalse($exits->finalPayroll(10, CarbonImmutable::parse('2027-01-10'))['done'], 'January is not opened yet');
        $this->assertStringContainsString('has not been opened yet', $exits->finalPayroll(10, CarbonImmutable::parse('2027-01-10'))['detail']);

        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['date_end' => '2026-10-31 00:00:00']);
        $this->assertTrue($exits->finalPayroll(10, CarbonImmutable::parse('2026-12-05'))['done'], 'no contract runs in December');
    }

    /* ---------------------------------------------------------------- complete */

    public function test_completing_marks_them_terminated_records_the_exit_switches_off_the_login_and_cancels_waiting_advances(): void
    {
        $exit = $this->nearlyDone();
        $this->approvePayroll(self::DECEMBER, 'paid');
        DB::table('sys_hr_salary_advances')->insert([
            'id' => 5, 'staff_id' => 10, 'payroll_month' => '2026-12-01', 'period_id' => self::DECEMBER, 'amount' => 5000, 'reason' => 'School fees', 'status' => SalaryAdvance::WITH_HR,
        ]);
        Cache::forever('onelogin_user_1010', 'their-session');

        $done = $this->exits()->complete($exit, 1060);

        $this->assertTrue($done->isCompleted());
        $this->assertSame(5, (int) $done->current_status_id);
        $this->assertSame(1, (int) $done->staff_status_before);
        $staff = DB::table('sys_staff')->where('id', 10)->first();
        $this->assertSame(3, (int) $staff->current_status_id);
        $this->assertSame('2026-12-05', substr($staff->exit_date, 0, 10));
        $this->assertSame('resigned', $staff->exit_type, 'the key Risk and Compliance uses');
        $this->assertSame('Joining another company', $staff->exit_reason);
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1010)->value('block'));
        $this->assertNotSame('their-session', Cache::get('onelogin_user_1010'), 'their open session is ended at the next click');
        $this->assertSame([1010], $done->blocked_user_ids);
        $this->assertSame(SalaryAdvance::CANCELLED, DB::table('sys_hr_salary_advances')->where('id', 5)->value('status'));
        $this->assertSame('2026-12-05', $this->contractEnd(100));

        // HR, the Directors and the accountant are told; the person who left is not
        $told = DB::table('notifications')->where('type', 'StaffExitCompleted')->pluck('notifiable_id')->sort()->values()->all();
        $this->assertSame([1060, 1070, 1080], $told);
        $this->assertStringContainsString('1 salary advance request(s) still waiting were cancelled', $done->events()->first()->summary);

        // A completed exit is locked
        $this->assertStringContainsString('Reopen it first', $this->errorsOf(fn () => $this->exits()->saveClearance($done, ['assets_status' => 'none'], 1060))['assets_status'][0]);
        $this->assertArrayHasKey('cancel_reason', $this->errorsOf(fn () => $this->exits()->cancel($done, 'Changed our mind', 1060)));
    }

    public function test_reopening_puts_the_staff_record_back_and_leaves_the_login_off(): void
    {
        $exit = $this->nearlyDone();
        $this->approvePayroll(self::DECEMBER);
        $done = $this->exits()->complete($exit, 1060);

        $this->assertArrayHasKey('reopen_reason', $this->errorsOf(fn () => $this->exits()->reopen($done, 'x', 1060)));
        $open = $this->exits()->reopen($done, 'Wrong last working day', 1060);

        $this->assertTrue($open->isOpen());
        $this->assertSame(1, (int) $open->current_status_id);
        $staff = DB::table('sys_staff')->where('id', 10)->first();
        $this->assertSame(1, (int) $staff->current_status_id);
        $this->assertNull($staff->exit_date);
        $this->assertNull($staff->exit_type);
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1010)->value('block'), 'the login stays off');
        $this->assertTrue($this->exits()->state($open)['can_complete'], 'and it can be completed again');
    }

    /* ------------------------------------------------------------------ cancel */

    public function test_cancelling_puts_back_the_contract_end_and_the_login(): void
    {
        $exit = $this->start(['notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05']);
        $this->exits()->runDaily();
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1010)->value('block'));

        $this->assertArrayHasKey('cancel_reason', $this->errorsOf(fn () => $this->exits()->cancel($exit->fresh(), '', 1060)));
        $cancelled = $this->exits()->cancel($exit->fresh(), 'Resignation withdrawn', 1060);

        $this->assertTrue($cancelled->isCancelled());
        $this->assertNull($this->contractEnd(100), 'open-ended again');
        $this->assertSame(0, (int) DB::table('josya_users')->where('id', 1010)->value('block'));
        $this->assertNull(Cache::get('onelogin_user_1010'));
        $this->assertNull($this->exits()->openExitFor(10), 'a new exit can be started later');
    }

    public function test_cancelling_leaves_alone_a_contract_end_someone_changed_since(): void
    {
        $exit = $this->start();
        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['date_end' => '2026-12-24 00:00:00']);

        $cancelled = $this->exits()->cancel($exit->fresh(), 'Resignation withdrawn', 1060);

        $this->assertSame('2026-12-24', $this->contractEnd(100));
        $this->assertStringContainsString('changed since the exit started was left as it is', $cancelled->events()->first()->summary);
    }

    /* ---------------------------------------------------------- the daily check */

    public function test_the_daily_check_switches_off_the_login_the_day_after_the_last_working_day_and_tells_hr_once(): void
    {
        $today = $this->start(['last_working_day' => '2026-12-11']);
        $yesterday = $this->start(['notice_date' => '2026-11-10', 'last_working_day' => '2026-12-10'], 11);

        $this->assertSame(['blocked' => 1, 'ready' => 0], $this->exits()->runDaily(null, true));
        $this->assertSame(0, (int) DB::table('josya_users')->where('id', 1011)->value('block'), 'a dry run changes nothing');

        $this->assertSame(['blocked' => 1, 'ready' => 0], $this->exits()->runDaily());
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1011)->value('block'));
        $this->assertSame(0, (int) DB::table('josya_users')->where('id', 1010)->value('block'), 'their last working day is today: still at work');
        $this->assertNotNull($yesterday->fresh()->login_blocked_at);
        $this->assertNull($today->fresh()->login_blocked_at);
        $this->assertSame([1060, 1080], DB::table('notifications')->where('type', 'StaffExitLoginOff')->pluck('notifiable_id')->sort()->values()->all(), 'HR and the Directors');

        $this->assertSame(['blocked' => 0, 'ready' => 0], $this->exits()->runDaily(), 'nothing twice');
        $this->assertSame(2, DB::table('notifications')->where('type', 'StaffExitLoginOff')->count());
    }

    public function test_the_daily_check_tells_hr_once_when_an_exit_is_ready_to_complete(): void
    {
        $exit = $this->nearlyDone();
        $this->exits()->runDaily();
        $this->assertSame(0, DB::table('notifications')->where('type', 'StaffExitReady')->count());

        $this->approvePayroll(self::DECEMBER);
        $this->assertSame(['blocked' => 0, 'ready' => 1], $this->exits()->runDaily());
        $this->assertSame(['blocked' => 0, 'ready' => 0], $this->exits()->runDaily());
        $this->assertSame(2, DB::table('notifications')->where('type', 'StaffExitReady')->count(), 'one bell each for HR and the Directors');
        $this->assertNotNull($exit->fresh()->ready_notified_at);
    }

    public function test_moving_the_last_working_day_to_the_future_switches_the_login_back_on(): void
    {
        $exit = $this->start(['notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05']);
        $this->exits()->runDaily();

        $this->exits()->updateDetails($exit->fresh(), ['way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-05', 'last_working_day' => '2026-12-31', 'reason' => 'Agreed to stay to the end of the month'], [], 1060);

        $this->assertSame(0, (int) DB::table('josya_users')->where('id', 1010)->value('block'));
        $this->assertNull($exit->fresh()->login_blocked_at);
        $this->assertSame('2026-12-31', $this->contractEnd(100));
    }

    /* ------------------------------------------------------- interview, clearance */

    public function test_the_interview_and_clearance_rules(): void
    {
        $exit = $this->start();
        $this->assertArrayHasKey('feedback', $this->errorsOf(fn () => $this->exits()->recordInterview($exit, ['feedback' => 'ok'], 1060)));
        $this->assertArrayHasKey('skip_reason', $this->errorsOf(fn () => $this->exits()->skipInterview($exit, 'no', 1060)));
        $this->assertArrayHasKey('assets_status', $this->errorsOf(fn () => $this->exits()->saveClearance($exit, [], 1060)));
        $this->assertArrayHasKey('handover_staff_id', $this->errorsOf(fn () => $this->exits()->saveClearance($exit, ['handover_status' => 'done', 'handover_staff_id' => 10], 1060)));

        $this->exits()->skipInterview($exit, 'Declined the interview', 1060);
        $this->exits()->recordInterview($exit->fresh(), ['reason_confirmation' => 'Better offer elsewhere'], 1060);
        $exit = $exit->fresh();
        $this->assertNull($exit->interview_skipped_at, 'recording it replaces the skip');
        $this->assertSame(1, ExitInterview::where('termination_id', $exit->id)->count());
        $this->assertStringContainsString('already recorded', $this->errorsOf(fn () => $this->exits()->skipInterview($exit, 'Declined after all', 1060))['skip_reason'][0]);
    }

    /* ------------------------------------------------------------ what is known */

    public function test_clearance_shows_money_owed_helb_leave_and_months_paid_after_leaving(): void
    {
        $type = DB::table('sys_hr_deduction_types')->value('id');
        DB::table('sys_hr_scheduled_deductions')->insert(['staff_id' => 10, 'type_id' => $type, 'description' => 'Company loan', 'total_amount' => 12000, 'monthly_amount' => 2000,
            'months' => 6, 'start_month' => '2026-09-01', 'balance' => 6000, 'status' => 'active']);
        DB::table('sys_helb_deductions')->insert(['staff_id' => 10, 'loan_balance' => 45000, 'monthly_deduction' => 1500]);
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 10, 'leave_type_id' => 1, 'start_date' => '2026-04-06', 'end_date' => '2026-04-10', 'days' => 5, 'current_status_id' => 5]);
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 10, 'leave_type_id' => 2, 'start_date' => '2026-05-04', 'end_date' => '2026-05-05', 'days' => 2, 'current_status_id' => 5]);
        DB::table('sys_hr_payroll_summary')->insert([['staff_id' => 10, 'period_id' => self::NOVEMBER, 'period' => '2026-11-01 00:00:00'], ['staff_id' => 10, 'period_id' => self::DECEMBER, 'period' => '2026-12-01 00:00:00']]);

        $exit = $this->start(['way' => ExitTypes::ABSCONDED, 'notice_date' => '', 'last_working_day' => '2026-10-31', 'reason' => 'Stopped reporting to work']);
        $facts = $this->exits()->facts($exit);

        $this->assertSame([['what' => 'Company loan', 'balance' => 6000.0, 'monthly' => 2000.0, 'status' => 'Active']], $facts['deductions']);
        $this->assertSame(45000.0, $facts['helb'][0]['balance']);
        // 21 days for 2026, spread over the year: 304 of 365 days by 31 October, minus the 5 annual days taken (sick leave does not count)
        $this->assertSame(['year' => 2026, 'allowed' => 21.0, 'earned' => 17.49, 'taken' => 5.0, 'left' => 12.49], $facts['leave']);
        $this->assertSame(['November 2026', 'December 2026'], $facts['paid_after']);
        $this->assertTrue(collect($this->exits()->warnings($exit))->contains(fn ($w) => str_contains($w, 'Payroll paid them for November 2026, December 2026')));
    }

    public function test_a_month_already_approved_when_the_exit_is_recorded_is_flagged(): void
    {
        $this->approvePayroll(self::DECEMBER);
        $exit = $this->start(['notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05']);

        $this->assertTrue(collect($this->exits()->warnings($exit))->contains(fn ($w) => str_contains($w, 'The December 2026 payroll was already approved when the last working day was recorded')));
    }

    /* ----------------------------------------------------------- prefill, lists */

    public function test_the_form_is_filled_in_from_a_probation_termination_or_an_expired_contract(): void
    {
        Schema::create('hr_probation_reviews', function (Blueprint $t) {
            $t->id();
            $t->integer('contract_id');
            $t->integer('staff_id');
            $t->string('outcome')->nullable();
            $t->date('termination_notice_date')->nullable();
            $t->text('termination_reasons')->nullable();
        });
        DB::table('hr_probation_reviews')->insert(['contract_id' => 110, 'staff_id' => 11, 'outcome' => 'terminated', 'termination_notice_date' => '2026-12-01', 'termination_reasons' => 'Targets not met']);

        $probation = $this->exits()->prefill(11, 110, null);
        $this->assertSame(['staff_id' => 11, 'way' => ExitTypes::PROBATION, 'notice_date' => '2026-12-01', 'last_working_day' => '2026-12-08', 'reason' => 'Targets not met', 'from' => 'probation'], $probation);

        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['date_end' => '2026-11-30 00:00:00']);
        $contract = $this->exits()->prefill(10, null, ExitTypes::CONTRACT_ENDED);
        $this->assertSame('2026-11-30', $contract['last_working_day']);
        $this->assertSame('contract', $contract['from']);
    }

    public function test_only_employed_staff_without_an_open_exit_can_be_chosen(): void
    {
        $this->start();
        DB::table('sys_staff')->where('id', 80)->update(['current_status_id' => 3]);

        $this->assertSame([11, 60, 70], $this->exits()->staffWhoCanLeave()->pluck('id')->sort()->values()->all());
    }

    public function test_the_certificate_of_service_uses_the_hire_date_and_the_last_working_day(): void
    {
        $exit = $this->nearlyDone();
        $this->assertNull($this->exits()->certificate($exit), 'not before the exit is completed');
        $this->approvePayroll(self::DECEMBER);
        $done = $this->exits()->complete($exit, 1060);

        $certificate = $this->exits()->certificate($done->load('staff'));

        $this->assertSame('2020-03-01', $certificate['start']->toDateString());
        $this->assertSame('2026-12-05', $certificate['last']->toDateString());
        $this->assertSame(['Field Officer'], $certificate['positions']);
        $this->assertSame('6 years 9 months', $certificate['service']);
    }

    /* -------------------------------------------------------------- past exits */

    private function pastExit(array $overrides = []): EmployeeTermination
    {
        return $this->exits()->recordPast(array_merge([
            'staff_id' => 11, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '', 'last_working_day' => '2026-04-15', 'reason' => 'Left for further studies',
        ], $overrides), [], 1060);
    }

    public function test_staff_already_marked_terminated_with_no_exit_are_offered_for_a_past_exit_with_what_the_system_estimates(): void
    {
        DB::table('sys_staff')->whereIn('id', [11, 80])->update(['current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 11, 'period_id' => self::NOVEMBER, 'period' => '2026-04-01 00:00:00']);

        $options = $this->exits()->staffWhoLeftWithoutExit()->keyBy('id');

        $this->assertSame([11, 80], $options->keys()->sort()->values()->all(), 'not the staff still employed');
        $this->assertSame(['2026-04-30', 'last payslip'], [$options[11]['estimate'], $options[11]['source']]);
        $this->assertNull($options[80]['estimate'], 'no payslip and no contract: nothing to estimate from');

        $this->pastExit();
        $this->assertSame([80], $this->exits()->staffWhoLeftWithoutExit()->pluck('id')->all(), 'once recorded they are not offered again');
    }

    public function test_recording_a_past_exit_completes_it_at_once_and_replaces_the_estimated_date(): void
    {
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3, 'exit_date' => '2026-04-30', 'exit_date_estimated' => true]);

        $exit = $this->pastExit();

        $this->assertTrue($exit->isCompleted());
        $this->assertTrue($exit->past_record);
        $staff = DB::table('sys_staff')->where('id', 11)->first();
        $this->assertSame([3, '2026-04-15', 'resigned', 'Left for further studies', 0],
            [(int) $staff->current_status_id, substr($staff->exit_date, 0, 10), $staff->exit_type, $staff->exit_reason, (int) $staff->exit_date_estimated]);
        $this->assertSame('2026-04-15', $this->contractEnd(110), 'the contract still running ends on the day they left');
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1011)->value('block'), 'they had left: the login goes off');
        $this->assertSame(0, DB::table('notifications')->count(), 'nobody is told about a record made after the fact');
        $this->assertStringContainsString('Past exit recorded: Resignation. Last working day 15 Apr 2026. It replaces the date the system had (30 Apr 2026).',
            $exit->events()->where('type', EmployeeTerminationEvent::RECORDED_PAST)->first()->summary);
        $this->assertSame(StaffExits::STAGE_COMPLETED, $this->exits()->state($exit)['stage']);
        $this->assertSame('2026-04-15', $this->exits()->certificate($exit->load('staff'))['last']->toDateString());
    }

    public function test_the_past_exit_rules(): void
    {
        $this->assertStringContainsString('is not marked Terminated', $this->errorsOf(fn () => $this->pastExit(['staff_id' => 10]))['staff_id'][0]);
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $this->assertStringContainsString('must be before today', $this->errorsOf(fn () => $this->pastExit(['last_working_day' => '2026-12-11']))['last_working_day'][0]);
        $this->assertArrayHasKey('way', $this->errorsOf(fn () => $this->pastExit(['way' => ''])));
        $this->assertArrayHasKey('reason', $this->errorsOf(fn () => $this->pastExit(['reason' => ''])));

        $this->pastExit(); // no notice date is fine for someone who left long ago
        $this->assertStringContainsString('already has an exit recorded', $this->errorsOf(fn () => $this->pastExit())['staff_id'][0]);
    }

    public function test_a_past_exit_cannot_be_reopened_but_can_be_removed_and_recorded_again(): void
    {
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $exit = $this->pastExit();

        $this->assertStringContainsString('cannot be reopened', $this->errorsOf(fn () => $this->exits()->reopen($exit, 'Wrong date entered', 1060))['reopen_reason'][0]);
        $this->assertArrayHasKey('remove_reason', $this->errorsOf(fn () => $this->exits()->removePast($exit, 'no', 1060)));

        $removed = $this->exits()->removePast($exit, 'Wrong date entered', 1060);

        $this->assertTrue($removed->isCancelled());
        $staff = DB::table('sys_staff')->where('id', 11)->first();
        $this->assertSame([3, null], [(int) $staff->current_status_id, $staff->exit_date], 'still Terminated, the date is off');
        $this->assertNull($this->contractEnd(110), 'the contract end it set is put back');
        $this->assertSame(1, (int) DB::table('josya_users')->where('id', 1011)->value('block'), 'the login stays off');

        $again = $this->pastExit(['last_working_day' => '2026-04-20']);
        $this->assertSame('2026-04-20', substr(DB::table('sys_staff')->where('id', 11)->value('exit_date'), 0, 10));
        $this->assertTrue($again->isCompleted());
        $this->assertArrayHasKey('remove_reason', $this->errorsOf(fn () => $this->exits()->removePast($this->start([], 10), 'Started by mistake', 1060)), 'only past exits are removed this way');
    }

    public function test_an_estimate_before_a_later_contract_is_flagged_and_a_past_exit_on_that_date_is_refused(): void
    {
        // Paid until April 2026, but a contract started in June: the payslip estimate cannot be right
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 11, 'period_id' => self::NOVEMBER, 'period' => '2026-04-01 00:00:00']);
        DB::table('sys_hr_employee_contracts')->insert(['id' => 111, 'staff_id' => 11, 'date_start' => '2026-06-01 00:00:00', 'current_status_id' => 5, 'basic_salary' => 28000]);

        $option = $this->exits()->staffWhoLeftWithoutExit()->firstWhere('id', 11);
        $this->assertSame(['2026-04-30', '2026-06-01'], [$option['estimate'], $option['clash']]);

        $errors = $this->errorsOf(fn () => $this->pastExit(['last_working_day' => '2026-04-30']));
        $this->assertStringContainsString('starts on 01 Jun 2026, after this last working day, so they were still under contract then. Check the date', $errors['last_working_day'][0]);

        $this->assertTrue($this->pastExit(['last_working_day' => '2026-08-31'])->isCompleted(), 'a date after the later contract started is fine');
        $this->assertSame('2026-08-31', $this->contractEnd(111));
    }

    public function test_the_estimates_command_leaves_out_an_estimate_a_later_contract_shows_to_be_wrong(): void
    {
        DB::table('sys_staff')->whereIn('id', [11, 80])->update(['current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert([
            ['staff_id' => 11, 'period_id' => self::NOVEMBER, 'period' => '2026-04-01 00:00:00'],
            ['staff_id' => 80, 'period_id' => self::NOVEMBER, 'period' => '2026-03-01 00:00:00'],
        ]);
        DB::table('sys_hr_employee_contracts')->insert(['id' => 111, 'staff_id' => 11, 'date_start' => '2026-06-01 00:00:00', 'current_status_id' => 5, 'basic_salary' => 28000]);

        $this->artisan('risk:backfill-exit-dates')->expectsOutputToContain('with an estimated exit date: 1')
            ->expectsOutputToContain('comes before a later contract, so it cannot be right: 1')->assertSuccessful();
        $this->artisan('risk:backfill-exit-dates --apply')->expectsOutputToContain('Recorded 1 estimated exit dates')->assertSuccessful();

        $this->assertSame('2026-03-31', substr(DB::table('sys_staff')->where('id', 80)->value('exit_date'), 0, 10));
        $this->assertNull(DB::table('sys_staff')->where('id', 11)->value('exit_date'), 'left for HR to record as a past exit');
    }

    public function test_the_migration_removes_the_exit_dates_menu_entry_and_its_access_and_nothing_else(): void
    {
        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id();
            $t->string('sub_module_name');
            $t->string('sub_module_url');
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->id();
            $t->integer('sub_module_id');
            $t->integer('role_id');
        });
        DB::table('cb_sub_modules')->insert([
            ['id' => 221, 'sub_module_name' => 'Finance Inputs', 'sub_module_url' => '/hr/risk-compliance/finance'],
            ['id' => 222, 'sub_module_name' => 'Exit Dates', 'sub_module_url' => '/hr/risk-compliance/exits'],
        ]);
        DB::table('cb_sub_module_permissions')->insert([['sub_module_id' => 221, 'role_id' => 1], ['sub_module_id' => 222, 'role_id' => 1], ['sub_module_id' => 222, 'role_id' => 3]]);

        $migration = require database_path('migrations/2026_12_11_120000_add_past_exits_and_remove_exit_dates_page.php');
        $migration->up();
        $migration->up(); // safe to run twice

        $this->assertSame([221], DB::table('cb_sub_modules')->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame([221], DB::table('cb_sub_module_permissions')->pluck('sub_module_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue(Schema::hasColumn('hr_employment_termination', 'past_record'));
    }

    public function test_the_ways_of_leaving_keep_the_old_numbers_and_one_list_serves_risk_and_compliance(): void
    {
        $this->assertSame('Retirement', ExitTypes::label(1));
        $this->assertSame('Resignation', ExitTypes::label('2'));
        $this->assertSame('Termination', ExitTypes::label(3));
        $this->assertSame(array_combine(array_map(fn ($n) => ExitTypes::key($n), array_keys(ExitTypes::options())), array_values(ExitTypes::options())), ExitTypes::BY_KEY);
        $this->assertSame(ExitTypes::BY_KEY, ExitDates::TYPES);
        foreach (['resigned', 'terminated', 'contract_end', 'retired', 'died', 'other'] as $key) {
            $this->assertArrayHasKey($key, ExitTypes::BY_KEY, 'a key the Exit Dates page has saved before');
        }
        $this->assertFalse(ExitTypes::expectsNotice(ExitTypes::SUMMARY_DISMISSAL));
        $this->assertTrue(ExitTypes::expectsNotice(ExitTypes::TERMINATION));
    }
}
