<?php

namespace Tests\Feature;

use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\ExitDues;
use App\Models\ExitDuesLine;
use App\Models\ScheduledDeduction;
use App\Models\User;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\FinalDues;
use App\Services\Exits\StaffExits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\TestCase;

/**
 * The final dues of a staff exit: what the system works out, HR's changes (each with a reason), sending to the accountant, approval, the payment, and
 * what the exit needs from them. Person 10 earns 30,000 a month (1,000 a day), was hired on 1 Mar 2020 and has a login; today is 11 Dec 2026.
 */
class FinalDuesTest extends TestCase
{
    use BuildsStaffExitTables;

    private const HR = 1060;

    private const ACCOUNTANT = 1070;

    private const DIRECTOR = 1080;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $this->buildStaffExitTables();
        // The accountant and the Directors may approve final dues
        DB::table('cb_permissions')->insert(['id' => 1, 'name' => 'approve_final_dues']);
        DB::table('cb_permission_role')->insert([['permission_id' => 1, 'role_id' => 2], ['permission_id' => 1, 'role_id' => 3]]);
    }

    private function service(): FinalDues
    {
        return app(FinalDues::class);
    }

    /** A redundancy: notice given on 25 May, last working day 15 June, so 10 days short of a month. */
    private function exit(array $overrides = [], int $staffId = 10): EmployeeTermination
    {
        return app(StaffExits::class)->start(array_merge([
            'staff_id' => $staffId, 'way' => ExitTypes::REDUNDANCY, 'notice_date' => '2026-05-25', 'last_working_day' => '2026-06-15', 'reason' => 'The position was closed',
        ], $overrides), [], self::HR);
    }

    private function user(int $id): User
    {
        return User::findOrFail($id);
    }

    private function line(ExitDues $dues, string $key): ExitDuesLine
    {
        return $dues->fresh('lines')->lines->firstWhere('line_key', $key);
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

    /** What HR types into the page: every line as it stands, with changes on top. */
    private function typed(ExitDues $dues, array $changes = []): array
    {
        $lines = [];
        foreach ($dues->fresh('lines')->lines as $line) {
            $lines[$line->id] = ['amount' => (string) $line->amount, 'reason' => $line->reason, 'note' => $line->note] + [];
        }
        foreach ($changes as $key => $values) {
            $id = $dues->fresh('lines')->lines->firstWhere('line_key', $key)->id;
            $lines[$id] = array_merge($lines[$id], $values);
        }

        return ['lines' => $lines];
    }

    /* ----------------------------------------------------------- the figures */

    public function test_the_system_works_out_every_line_it_knows(): void
    {
        $type = DB::table('sys_hr_deduction_types')->value('id');
        DB::table('sys_hr_scheduled_deductions')->insert(['staff_id' => 10, 'type_id' => $type, 'description' => 'Company loan', 'total_amount' => 12000, 'monthly_amount' => 2000,
            'months' => 6, 'start_month' => '2026-01-01', 'balance' => 6000, 'status' => 'active']);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 10, 'period_id' => self::DECEMBER, 'period' => '2026-07-01 00:00:00', 'net_pay' => 30000]);

        $dues = $this->service()->prepare($this->exit(), self::HR);

        $this->assertSame(ExitDues::DRAFT, $dues->status);
        $this->assertEquals([30000.0, 30, 1000.0], [(float) $dues->basic_salary, (int) $dues->days_divisor, (float) $dues->daily_rate]);
        // 21 days for 2026 spread over 365: 166 days by 15 June = 9.55 days × 1,000
        $this->assertEquals(9550.0, (float) $this->line($dues, 'leave_pay')->amount);
        $this->assertStringContainsString('9.55 days left', $this->line($dues, 'leave_pay')->basis);
        // The company ended employment with a month's notice expected until 25 June: 10 days short × 1,000
        $this->assertEquals(10000.0, (float) $this->line($dues, 'notice_pay')->amount);
        $this->assertStringContainsString("10 days short of 1 month' notice (until 25 Jun 2026)", $this->line($dues, 'notice_pay')->basis);
        $this->assertEquals(0.0, (float) $this->line($dues, 'notice_owed')->amount);
        // Redundancy: 15 days' pay × 6 full years
        $this->assertEquals(90000.0, (float) $this->line($dues, 'severance')->amount);
        $this->assertStringContainsString("15 days' pay × 6 full years", $this->line($dues, 'severance')->basis);
        $this->assertEquals(6000.0, (float) $this->line($dues, 'loans')->amount);
        $this->assertStringContainsString('Company loan KES 6,000', $this->line($dues, 'loans')->basis);
        $this->assertEquals(30000.0, (float) $this->line($dues, 'paid_after')->amount);
        $this->assertStringContainsString('July 2026 KES 30,000', $this->line($dues, 'paid_after')->basis);
        // The lines only HR can fill in start at nothing, without a system figure
        foreach (['gratuity', 'other_earnings', 'assets', 'other_deductions'] as $key) {
            $this->assertEquals(0.0, (float) $this->line($dues, $key)->amount);
            $this->assertNull($this->line($dues, $key)->system_amount);
        }
        // 9,550 + 10,000 + 90,000 owed to them; 6,000 + 30,000 owed by them
        $this->assertEquals([109550.0, 36000.0, 73550.0], [(float) $dues->total_earnings, (float) $dues->total_deductions, (float) $dues->net_amount]);
        $this->assertSame(EmployeeTerminationEvent::DUES_PREPARED, $dues->termination->events()->first()->type);
    }

    public function test_a_resignation_with_short_notice_owes_it_and_leave_taken_beyond_what_was_earned_is_deducted(): void
    {
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 10, 'leave_type_id' => 1, 'start_date' => '2026-03-02', 'end_date' => '2026-03-17', 'days' => 12, 'current_status_id' => 5]);

        $dues = $this->service()->prepare($this->exit(['way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-06-01']), self::HR);

        $this->assertEquals(0.0, (float) $this->line($dues, 'notice_pay')->amount, 'the company did not end employment');
        $this->assertEquals(16000.0, (float) $this->line($dues, 'notice_owed')->amount, 'notice until 1 July, 16 days short');
        $this->assertEquals(0.0, (float) $this->line($dues, 'leave_pay')->amount);
        $this->assertEquals(2450.0, (float) $this->line($dues, 'leave_advance')->amount, '12 days taken, 9.55 earned: 2.45 days');
        $this->assertEquals(0.0, (float) $this->line($dues, 'severance')->amount, 'severance is due by law only on redundancy');
        $this->assertEquals(-18450.0, (float) $dues->net_amount, 'they owe the company');
    }

    public function test_notice_is_not_charged_for_a_dismissal_and_a_probation_needs_only_seven_days(): void
    {
        $dismissed = $this->service()->prepare($this->exit(['way' => ExitTypes::SUMMARY_DISMISSAL, 'notice_date' => '']), self::HR);
        $this->assertEquals(0.0, (float) $this->line($dismissed, 'notice_pay')->amount);
        $this->assertStringContainsString('Notice does not apply to summary dismissal', $this->line($dismissed, 'notice_pay')->basis);

        $probation = $this->service()->prepare($this->exit(['way' => ExitTypes::PROBATION, 'notice_date' => '2026-06-10', 'last_working_day' => '2026-06-12'], 11), self::HR);
        $this->assertEquals(4666.67, (float) $this->line($probation, 'notice_pay')->amount, '5 days short of 7 days, at 28,000 ÷ 30 a day');
    }

    public function test_someone_with_no_contract_salary_gets_no_worked_out_figures_and_is_told_why(): void
    {
        $exit = $this->exit(['way' => ExitTypes::REDUNDANCY], 80);

        $dues = $this->service()->prepare($exit, self::HR);

        $this->assertNull($dues->daily_rate);
        $this->assertEquals(0.0, (float) $this->line($dues, 'severance')->amount);
        $this->assertStringContainsString('no contract salary on record', $this->line($dues, 'severance')->basis);
    }

    public function test_for_a_death_the_payee_note_starts_with_the_next_of_kin(): void
    {
        DB::table('sys_staff')->where('id', 10)->update(['kins_names' => 'Jane Wanjiru', 'kins_relationship' => 'Spouse', 'kins_mobile_number' => '0712345678']);

        $dues = $this->service()->prepare($this->exit(['way' => ExitTypes::DEATH, 'notice_date' => '', 'reason' => 'Passed away']), self::HR);

        $this->assertSame('Paid to the next of kin: Jane Wanjiru (Spouse) 0712345678', $dues->payee_note);
    }

    public function test_only_an_open_exit_with_a_last_working_day_gets_final_dues_and_only_once(): void
    {
        $exit = $this->exit();
        $this->service()->prepare($exit, self::HR);
        $this->assertSame(['The final dues of this exit are already prepared.'], $this->errorsOf(fn () => $this->service()->prepare($exit, self::HR))['dues']);

        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $past = app(StaffExits::class)->recordPast(['staff_id' => 11, 'way' => ExitTypes::RESIGNATION, 'last_working_day' => '2026-04-15', 'reason' => 'Left for studies'], [], self::HR);
        $this->assertSame(['A past exit has no final dues.'], $this->errorsOf(fn () => $this->service()->prepare($past, self::HR))['dues']);
    }

    /* ---------------------------------------------------------- HR's changes */

    public function test_a_changed_figure_needs_a_reason_and_keeps_the_figure_the_system_worked_out(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);

        $errors = $this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues, ['severance' => ['amount' => '60,000']]), self::HR));
        $this->assertSame(['Say why you changed the figure the system worked out.'], array_values($errors)[0]);
        $this->assertEquals(90000.0, (float) $this->line($dues, 'severance')->amount, 'nothing was saved');

        $saved = $this->service()->saveLines($dues, $this->typed($dues, ['severance' => ['amount' => '60,000', 'reason' => 'Agreed with the employee']]), self::HR);

        $line = $saved->lines->firstWhere('line_key', 'severance');
        $this->assertEquals([60000.0, 90000.0, 'Agreed with the employee', true], [(float) $line->amount, (float) $line->system_amount, $line->reason, $line->isChanged()]);
        $this->assertEquals(79550.0, (float) $saved->total_earnings, '9,550 + 10,000 + 60,000');

        // Putting it back clears the reason
        $back = $this->service()->saveLines($saved, $this->typed($saved, ['severance' => ['amount' => '90000']]), self::HR);
        $this->assertNull($back->lines->firstWhere('line_key', 'severance')->reason);
        $this->assertFalse($back->lines->firstWhere('line_key', 'severance')->isChanged());
    }

    public function test_a_line_only_hr_can_fill_in_needs_a_description_and_amounts_must_make_sense(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);

        $this->assertNotEmpty($this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues, ['gratuity' => ['amount' => '25000']]), self::HR)));
        $this->assertNotEmpty($this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues, ['assets' => ['amount' => '-5', 'note' => 'Laptop']]), self::HR)));
        $this->assertNotEmpty($this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues, ['assets' => ['amount' => 'a lot', 'note' => 'Laptop']]), self::HR)));

        $saved = $this->service()->saveLines($dues, $this->typed($dues, ['gratuity' => ['amount' => '25,000', 'note' => 'Contract gratuity'], 'assets' => ['amount' => '8000', 'note' => 'Laptop not returned']]) + ['payee_note' => 'Pay to the bank on file'], self::HR);

        $this->assertEquals([25000.0, 'Contract gratuity'], [(float) $saved->lines->firstWhere('line_key', 'gratuity')->amount, $saved->lines->firstWhere('line_key', 'gratuity')->note]);
        $this->assertEquals([134550.0, 8000.0, 126550.0], [(float) $saved->total_earnings, (float) $saved->total_deductions, (float) $saved->net_amount]);
        $this->assertSame('Pay to the bank on file', $saved->payee_note);
    }

    public function test_working_them_out_again_resets_what_the_system_knows_and_keeps_what_hr_typed(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);
        $dues = $this->service()->saveLines($dues, $this->typed($dues, ['severance' => ['amount' => '1', 'reason' => 'A test change'], 'gratuity' => ['amount' => '5000', 'note' => 'Contract gratuity']]), self::HR);

        $again = $this->service()->recalculate($dues, self::HR);

        $this->assertEquals(90000.0, (float) $again->lines->firstWhere('line_key', 'severance')->amount);
        $this->assertNull($again->lines->firstWhere('line_key', 'severance')->reason);
        $this->assertEquals(5000.0, (float) $again->lines->firstWhere('line_key', 'gratuity')->amount, 'a line HR typed is left alone');
    }

    /* ----------------------------------------------------------------- workflow */

    public function test_hr_sends_the_accountant_approves_and_the_person_who_prepared_them_cannot(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);
        $dues = $this->service()->submit($dues, self::HR);

        $this->assertSame(ExitDues::WITH_ACCOUNTANT, $dues->status);
        $this->assertStringContainsString('You prepared or sent these final dues', $this->errorsOf(fn () => $this->service()->approve($dues, $this->user(self::HR), null))['dues'][0]);
        $this->assertSame(ExitDues::WITH_ACCOUNTANT, $dues->fresh()->status);
        // HR cannot change them while they are with the accountant
        $this->assertStringContainsString('with the accountant', $this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues), self::HR))['dues'][0]);

        $approved = $this->service()->approve($dues, $this->user(self::ACCOUNTANT), 'Checked against the payslips');

        $this->assertSame(ExitDues::APPROVED, $approved->status);
        $this->assertEquals([self::ACCOUNTANT, 'Checked against the payslips'], [(int) $approved->approved_by, $approved->approval_note]);
        $this->assertTrue($approved->isCleared());
    }

    public function test_the_accountant_can_send_them_back_with_a_reason_and_hr_sends_them_again(): void
    {
        $dues = $this->service()->submit($this->service()->prepare($this->exit(), self::HR), self::HR);

        $this->assertSame(['Say what HR must change.'], $this->errorsOf(fn () => $this->service()->sendBack($dues, $this->user(self::ACCOUNTANT), 'no'))['reason']);
        $back = $this->service()->sendBack($dues, $this->user(self::ACCOUNTANT), 'The severance does not match the contract');

        $this->assertSame(ExitDues::DRAFT, $back->status);
        $this->assertSame('The severance does not match the contract', $back->returned_reason);
        $check = $this->service()->checkFor($back->termination);
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('Sent back by the accountant: The severance does not match the contract', $check['detail']);

        $again = $this->service()->submit($back, self::HR);
        $this->assertNull($again->returned_reason, 'the reason clears once it is sent again');
    }

    public function test_hr_can_take_approved_dues_back_before_they_are_paid_and_the_approval_is_withdrawn(): void
    {
        $dues = $this->approvedDues();

        $this->assertArrayHasKey('reason', $this->errorsOf(fn () => $this->service()->reopen($dues, $this->user(self::HR), 'no')));
        $back = $this->service()->reopen($dues, $this->user(self::HR), 'The loan balance changed');

        $this->assertSame(ExitDues::DRAFT, $back->status);
        $this->assertNull($back->approved_by);
        $this->assertFalse($this->service()->checkFor($back->termination)['ok']);
    }

    public function test_the_accountant_records_the_payment_with_a_date_and_reference_but_not_the_preparer(): void
    {
        $dues = $this->approvedDues();

        $this->assertStringContainsString('someone else must record the payment', $this->errorsOf(fn () => $this->service()->settle($dues, $this->user(self::HR), '2026-12-10', 'MPESA123'))['dues'][0]);
        $this->assertArrayHasKey('payment_reference', $this->errorsOf(fn () => $this->service()->settle($dues, $this->user(self::ACCOUNTANT), '2026-12-10', 'x')));
        $this->assertSame(['The date cannot be in the future.'], $this->errorsOf(fn () => $this->service()->settle($dues, $this->user(self::ACCOUNTANT), '2026-12-20', 'MPESA123'))['payment_date']);
        $this->assertArrayHasKey('payment_date', $this->errorsOf(fn () => $this->service()->settle($dues, $this->user(self::ACCOUNTANT), '10/12/2026', 'MPESA123')));

        $paid = $this->service()->settle($dues, $this->user(self::ACCOUNTANT), '2026-12-10', 'MPESA123');

        $this->assertSame(ExitDues::PAID, $paid->status);
        $this->assertEquals(['2026-12-10', 'MPESA123', self::ACCOUNTANT], [$paid->payment_date->toDateString(), $paid->payment_reference, (int) $paid->paid_by]);
        $this->assertTrue($paid->isCleared());
        $this->assertSame('Approved by ' . $this->user(self::ACCOUNTANT)->name . ' on 11 Dec 2026, and paid.', $this->service()->checkFor($paid->termination)['detail']);
        $this->assertArrayHasKey('dues', $this->errorsOf(fn () => $this->service()->settle($paid, $this->user(self::ACCOUNTANT), '2026-12-10', 'MPESA124')), 'only once');
        $this->assertArrayHasKey('dues', $this->errorsOf(fn () => $this->service()->reopen($paid, $this->user(self::HR), 'Change it after all')), 'not after it is paid');
    }

    private function approvedDues(array $exitOverrides = []): ExitDues
    {
        $dues = $this->service()->submit($this->service()->prepare($this->exit($exitOverrides), self::HR), self::HR);

        return $this->service()->approve($dues, $this->user(self::ACCOUNTANT), null);
    }

    /* --------------------------------------------------------- bell alerts */

    public function test_the_right_people_are_told_at_each_step_and_never_the_person_who_did_it(): void
    {
        $bells = fn (string $type) => DB::table('notifications')->where('type', $type)->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $dues = $this->service()->prepare($this->exit(), self::HR);
        $dues = $this->service()->submit($dues, self::HR);
        $this->assertSame([self::ACCOUNTANT, self::DIRECTOR], $bells('FinalDuesSubmitted'), 'those who can approve');

        $dues = $this->service()->sendBack($dues, $this->user(self::ACCOUNTANT), 'The loan balance is wrong');
        $this->assertSame([self::HR, self::DIRECTOR], $bells('FinalDuesReturned'), 'HR, the Directors and the preparer; not the accountant');

        $dues = $this->service()->approve($this->service()->submit($dues, self::HR), $this->user(self::ACCOUNTANT), null);
        $this->assertSame([self::HR, self::DIRECTOR], $bells('FinalDuesApproved'));

        $this->service()->settle($dues, $this->user(self::ACCOUNTANT), '2026-12-10', 'MPESA123');
        $this->assertSame([self::HR, self::DIRECTOR], $bells('FinalDuesPaid'));
        $url = DB::table('notifications')->where('type', 'FinalDuesPaid')->value('action_url');
        $this->assertStringStartsWith('/payroll/final-dues/', $url);
    }

    /* ---------------------------------------------------- the exit needs them */

    public function test_the_exit_cannot_be_completed_until_the_dues_are_approved_and_a_past_exit_needs_none(): void
    {
        $exit = $this->exit(['notice_date' => '2026-05-05', 'last_working_day' => '2026-12-05']);
        app(StaffExits::class)->saveClearance($exit, ['assets_status' => 'none', 'handover_status' => 'not_needed'], self::HR);
        app(StaffExits::class)->skipInterview($exit, 'Declined the interview', self::HR);
        $this->approvePayroll(self::DECEMBER);

        $state = app(StaffExits::class)->state($exit->fresh());
        $this->assertSame(StaffExits::STAGE_DUES, $state['stage']);
        $this->assertFalse($state['checks']['final_dues']['ok']);
        $this->assertStringContainsString('Prepare the final dues', $this->errorsOf(fn () => app(StaffExits::class)->complete($exit->fresh(), self::HR))['complete'][0]);

        $dues = $this->service()->submit($this->service()->prepare($exit->fresh(), self::HR), self::HR);
        $this->assertStringContainsString('Waiting for the accountant', $this->errorsOf(fn () => app(StaffExits::class)->complete($exit->fresh(), self::HR))['complete'][0]);

        $this->service()->approve($dues, $this->user(self::ACCOUNTANT), null);
        $this->assertTrue(app(StaffExits::class)->complete($exit->fresh(), self::HR)->isCompleted());

        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $past = app(StaffExits::class)->recordPast(['staff_id' => 11, 'way' => ExitTypes::RESIGNATION, 'last_working_day' => '2026-04-15', 'reason' => 'Left for studies'], [], self::HR);
        $this->assertTrue($this->service()->checkFor($past)['ok']);
    }

    public function test_completing_closes_loans_only_when_the_final_dues_recover_all_of_them(): void
    {
        $type = DB::table('sys_hr_deduction_types')->value('id');
        $loan = fn (int $staff, float $balance) => DB::table('sys_hr_scheduled_deductions')->insertGetId(['staff_id' => $staff, 'type_id' => $type, 'description' => 'Loan', 'total_amount' => 20000,
            'monthly_amount' => 2000, 'months' => 10, 'start_month' => '2026-01-01', 'balance' => $balance, 'status' => 'active']);
        $recovered = $loan(10, 6000);
        $partly = $loan(11, 9000);
        $this->approvePayroll(self::DECEMBER);

        foreach ([10 => $this->exit(['notice_date' => '2026-05-05', 'last_working_day' => '2026-12-05']), 11 => $this->exit(['notice_date' => '2026-05-05', 'last_working_day' => '2026-12-05'], 11)] as $staffId => $exit) {
            app(StaffExits::class)->saveClearance($exit, ['assets_status' => 'none', 'handover_status' => 'not_needed'], self::HR);
            app(StaffExits::class)->skipInterview($exit, 'Declined the interview', self::HR);
            $dues = $this->service()->prepare($exit->fresh(), self::HR);
            if ($staffId === 11) { // HR lowers the loan recovery below what is owed
                $dues = $this->service()->saveLines($dues, $this->typed($dues, ['loans' => ['amount' => '4000', 'reason' => 'Only part can be recovered']]), self::HR);
            }
            $this->service()->approve($this->service()->submit($dues, self::HR), $this->user(self::ACCOUNTANT), null);
            $done = app(StaffExits::class)->complete($exit->fresh(), self::HR);
            if ($staffId === 10) {
                $this->assertStringContainsString('1 loan(s) or advance(s) were closed', $done->events()->first()->summary);
            }
        }

        $this->assertSame(ScheduledDeduction::CLOSED, DB::table('sys_hr_scheduled_deductions')->where('id', $recovered)->value('status'));
        $this->assertSame(ScheduledDeduction::ACTIVE, DB::table('sys_hr_scheduled_deductions')->where('id', $partly)->value('status'), 'what is not covered stays open, still owed');
    }

    public function test_changing_the_exit_after_the_dues_were_worked_out_sends_them_back_and_they_must_be_worked_out_again(): void
    {
        $exit = $this->exit();
        $dues = $this->service()->approve($this->service()->submit($this->service()->prepare($exit, self::HR), self::HR), $this->user(self::ACCOUNTANT), null);

        app(StaffExits::class)->updateDetails($exit->fresh(), ['way' => ExitTypes::REDUNDANCY, 'notice_date' => '2026-05-25', 'last_working_day' => '2026-06-20', 'reason' => 'The position was closed'], [], self::HR);

        $dues = $dues->fresh('lines');
        $this->assertSame(ExitDues::DRAFT, $dues->status, 'the approval is withdrawn');
        $this->assertTrue($this->service()->isStale($dues, $exit->fresh()));
        $this->assertStringContainsString('changed after they were worked out', EmployeeTerminationEvent::where('type', EmployeeTerminationEvent::DUES_REOPENED)->latest('id')->value('summary'));
        $this->assertStringContainsString('Work them out again', $this->errorsOf(fn () => $this->service()->submit($dues, self::HR))['dues'][0]);

        $again = $this->service()->recalculate($dues, self::HR);
        $this->assertFalse($this->service()->isStale($again, $exit->fresh()));
        $this->assertSame(ExitDues::WITH_ACCOUNTANT, $this->service()->submit($again, self::HR)->status);
    }

    public function test_once_paid_the_dues_pin_the_exit_and_cancelling_the_exit_cancels_unpaid_dues(): void
    {
        $paidExit = $this->exit();
        $dues = $this->service()->settle($this->service()->approve($this->service()->submit($this->service()->prepare($paidExit, self::HR), self::HR), $this->user(self::ACCOUNTANT), null),
            $this->user(self::ACCOUNTANT), '2026-12-10', 'MPESA123');

        $this->assertStringContainsString('already paid', $this->errorsOf(fn () => app(StaffExits::class)->updateDetails($paidExit->fresh(), ['way' => ExitTypes::REDUNDANCY, 'notice_date' => '2026-05-25',
            'last_working_day' => '2026-06-20', 'reason' => 'The position was closed'], [], self::HR))['last_working_day'][0]);
        $this->assertStringContainsString('already paid', $this->errorsOf(fn () => app(StaffExits::class)->cancel($paidExit->fresh(), 'Resignation withdrawn', self::HR))['cancel_reason'][0]);

        $other = $this->exit([], 11);
        $draft = $this->service()->prepare($other, self::HR);
        app(StaffExits::class)->cancel($other->fresh(), 'Resignation withdrawn', self::HR);
        $this->assertSame(ExitDues::CANCELLED, $draft->fresh()->status);
        $this->assertNull($this->service()->forExit($other->fresh()), 'a cancelled exit has no live final dues');
        $this->assertSame(ExitDues::PAID, $dues->fresh()->status);
    }

    public function test_the_list_filters_by_where_they_stand(): void
    {
        $this->service()->prepare($this->exit(), self::HR);
        $this->service()->submit($this->service()->prepare($this->exit([], 11), self::HR), self::HR);

        $this->assertCount(2, $this->service()->rows('open'));
        $this->assertCount(1, $this->service()->rows(ExitDues::DRAFT));
        $this->assertCount(1, $this->service()->rows(ExitDues::WITH_ACCOUNTANT));
        $this->assertCount(0, $this->service()->rows(ExitDues::PAID));
        $this->assertSame([ExitDues::DRAFT => 1, ExitDues::WITH_ACCOUNTANT => 1, ExitDues::APPROVED => 0, ExitDues::PAID => 0], $this->service()->counts());
    }

    public function test_the_page_address_does_not_show_the_id_and_a_wrong_one_finds_nothing(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);

        $this->assertNotSame((string) $dues->id, $dues->token);
        $this->assertSame($dues->id, ExitDues::fromToken($dues->token)->id);
        $this->assertNull(ExitDues::fromToken('not-a-real-link'));
    }


    /* ---------------------------------------------------------------- gratuity */

    /** Person 10's contract (KES 30,000 basic) now starts on 1 January 2026 and earns a gratuity; the exit's last working day is 15 June 2026, 5.5 months in. */
    private function gratuityContract(string $basis = 'percent', float $rate = 25): void
    {
        (require database_path('migrations/2026_12_18_120000_add_gratuity_to_contracts_and_bonus_requests.php'))->up();
        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['date_start' => '2026-01-01 00:00:00', 'gratuity_enabled' => 1, 'gratuity_basis' => $basis, 'gratuity_rate' => $rate]);
    }

    public function test_gratuity_is_filled_in_from_the_contract_and_can_still_be_changed_with_a_reason(): void
    {
        $this->gratuityContract();

        $dues = $this->service()->prepare($this->exit(), self::HR);

        // 30,000 × 5.5 months × 25%
        $line = $this->line($dues, 'gratuity');
        $this->assertEquals([41250.0, 41250.0], [(float) $line->amount, (float) $line->system_amount]);
        $this->assertFalse($line->isManual());
        $this->assertStringContainsString('Contract from 01 Jan 2026 to 15 Jun 2026', $line->basis);
        $this->assertStringContainsString('25% of the basic pay earned', $line->basis);
        $this->assertStringContainsString('KES 41,250.00', $line->basis);

        // HR can still change it, but says why
        $this->assertNotEmpty($this->errorsOf(fn () => $this->service()->saveLines($dues, $this->typed($dues, ['gratuity' => ['amount' => '40000']]), self::HR)));
        $saved = $this->service()->saveLines($dues, $this->typed($dues, ['gratuity' => ['amount' => '40000', 'reason' => 'Agreed with the director']]), self::HR);
        $changed = $this->line($saved, 'gratuity');
        $this->assertEquals(40000.0, (float) $changed->amount);
        $this->assertTrue($changed->isChanged());
        $this->assertEquals(41250.0, (float) $changed->system_amount, 'the system figure is kept beside it');
    }

    public function test_a_days_a_year_gratuity_is_filled_in_too(): void
    {
        $this->gratuityContract('days', 15);

        // 15 days × 1,000 a day × (5.5 ÷ 12) years
        $this->assertEquals(6875.0, (float) $this->line($this->service()->prepare($this->exit(), self::HR), 'gratuity')->amount);
    }

    public function test_gratuity_already_asked_for_or_paid_through_a_bonus_request_is_taken_off(): void
    {
        $this->gratuityContract();
        (require database_path('migrations/2026_12_18_100000_create_bonus_request_tables.php'))->up();
        (require database_path('migrations/2026_12_18_120000_add_gratuity_to_contracts_and_bonus_requests.php'))->up();
        DB::table('sys_hr_bonus_requests')->insert([
            'staff_id' => 10, 'period_id' => 1, 'payroll_month' => '2026-05-01', 'element_id' => 1, 'basis' => 'gratuity', 'contract_id' => 100, 'amount' => 20000, 'reason' => 'Gratuity so far',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sys_hr_bonus_requests')->insert([
            'staff_id' => 10, 'period_id' => 1, 'payroll_month' => '2026-05-01', 'element_id' => 1, 'basis' => 'gratuity', 'contract_id' => 100, 'amount' => 9999, 'reason' => 'Cancelled one',
            'status' => 'cancelled', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $line = $this->line($this->service()->prepare($this->exit(), self::HR), 'gratuity');

        // 41,250 earned less the 20,000 already paid; the cancelled request is ignored
        $this->assertEquals(21250.0, (float) $line->amount);
        $this->assertStringContainsString('Less KES 20,000.00 already asked for or paid = KES 21,250.00 owed', $line->basis);
    }

    public function test_without_gratuity_terms_on_any_contract_the_line_is_left_for_hr_to_fill_in(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);

        $line = $this->line($dues, 'gratuity');
        $this->assertTrue($line->isManual());
        $this->assertNull($line->system_amount);
        $this->assertStringContainsString('no contract has gratuity/service pay terms', $line->basis);
        // HR types the figure and says what it is
        $saved = $this->service()->saveLines($dues, $this->typed($dues, ['gratuity' => ['amount' => '25,000', 'note' => 'Agreed in the offer letter']]), self::HR);
        $this->assertEquals([25000.0, 'Agreed in the offer letter'], [(float) $this->line($saved, 'gratuity')->amount, $this->line($saved, 'gratuity')->note]);
    }

    public function test_working_the_dues_out_again_follows_a_contract_that_gained_or_lost_gratuity(): void
    {
        $dues = $this->service()->prepare($this->exit(), self::HR);
        $this->assertTrue($this->line($dues, 'gratuity')->isManual());

        $this->gratuityContract();
        $this->service()->recalculate($dues, self::HR);
        $this->assertEquals([41250.0, 41250.0], [(float) $this->line($dues, 'gratuity')->amount, (float) $this->line($dues, 'gratuity')->system_amount]);

        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['gratuity_enabled' => 0]);
        $this->service()->recalculate($dues, self::HR);
        $this->assertTrue($this->line($dues, 'gratuity')->isManual());
        $this->assertEquals(0.0, (float) $this->line($dues, 'gratuity')->amount);
    }

    public function test_a_database_without_the_gratuity_columns_still_prepares_the_dues(): void
    {
        $this->assertTrue($this->line($this->service()->prepare($this->exit(), self::HR), 'gratuity')->isManual());
    }
}
