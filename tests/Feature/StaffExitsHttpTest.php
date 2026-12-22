<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\EmployeeTermination;
use App\Models\User;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\StaffExits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Employee Termination pages: the list, the start form, the exit page with its steps, and the separations report. Today is 11 Dec 2026.
 */
class StaffExitsHttpTest extends TestCase
{
    use BuildsStaffExitTables;
    use RendersPagesWithPlainLayout;

    private const EVERYTHING = ['read_employee_terminations', 'create_employee_terminations', 'update_employee_terminations'];

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher();
        $this->usePlainLayout(true);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $this->buildStaffExitTables(false);
        DB::table('cb_role_user')->insert([['role_id' => 1, 'user_id' => 1060], ['role_id' => 2, 'user_id' => 1070], ['role_id' => 3, 'user_id' => 1080]]);
        Schema::table('cb_role_user', fn (Blueprint $t) => $t->string('user_type')->default(User::class));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function person(array $permissions, int $id = 1060): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $has = fn ($permission) => in_array($permission, $permissions, true);
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has);
        $user->forceFill(['id' => $id, 'name' => 'HR Person']);

        return $user;
    }

    private function hr(): User
    {
        return $this->person(self::EVERYTHING);
    }

    private function startExit(array $overrides = [], int $staffId = 10): EmployeeTermination
    {
        return app(StaffExits::class)->start(array_merge([
            'staff_id' => $staffId, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05', 'reason' => 'Joining another company',
        ], $overrides), [], 1060);
    }

    private function page(EmployeeTermination $exit): string
    {
        return route('employee.termination.show', Crypt::encrypt($exit->id));
    }

    /** The address of an exit page is encrypted afresh each time, so the exit it opens is checked instead of the exact address. */
    private function assertGoesToExit(TestResponse $response, EmployeeTermination $exit): TestResponse
    {
        $response->assertRedirect();
        $path = (string) parse_url($response->headers->get('Location'), PHP_URL_PATH);
        $this->assertStringStartsWith('/hr/employees/termination/', $path);
        $this->assertSame($exit->id, (int) Crypt::decrypt(substr($path, strlen('/hr/employees/termination/'))));

        return $response;
    }

    /* ------------------------------------------------------------- the list */

    public function test_the_list_shows_the_open_exits_with_their_stage(): void
    {
        $this->startExit();
        $cancelled = $this->startExit([], 11);
        app(StaffExits::class)->cancel($cancelled, 'Resignation withdrawn', 1060);

        $this->actingAs($this->hr())->get(route('employee.termination.index'))->assertOk()
            ->assertSee('Start an exit')->assertSee('All open exits (1)')->assertSee('Clearance (1)')->assertSee('Cancelled (1)')->assertSee('Everything (2)')
            ->assertDontSee('id="clearFilters"', false);

        $rows = $this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list'))->assertOk()->json('records');
        $this->assertCount(1, $rows);
        $this->assertSame('Person 10', $rows[0]['staff']);
        $this->assertSame('Resignation', $rows[0]['way']);
        $this->assertSame('05 Dec 2026', $rows[0]['last_working_day']);
        $this->assertSame('Clearance', $rows[0]['stage']);
        $this->assertTrue($rows[0]['can_update']);

        $this->assertCount(1, $this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list', ['show' => 'cancelled']))->json('records'));
        $this->assertCount(2, $this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list', ['show' => 'all']))->json('records'));
        $this->assertFalse($this->actingAs($this->person(['read_employee_terminations']))->getJson(route('ajax.employee.termination.list'))->json('records.0.can_update'));
    }

    public function test_the_list_filters_by_stage_way_of_leaving_and_last_working_day(): void
    {
        $this->startExit();                                                                                      // resignation, 5 Dec, at clearance
        $this->startExit(['way' => ExitTypes::RETIREMENT, 'notice_date' => '2026-11-01', 'last_working_day' => '2026-12-31'], 11); // working notice
        $names = fn (array $query) => collect($this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list', $query))->assertOk()->json('records'))->pluck('staff')->all();

        $this->assertSame(['Person 10'], $names(['show' => 'clearance']));
        $this->assertSame(['Person 11'], $names(['show' => 'notice']));
        $this->assertSame([], $names(['show' => 'ready']));
        $this->assertSame(['Person 11'], $names(['way' => ExitTypes::RETIREMENT]));
        $this->assertSame(['Person 10'], $names(['from' => '2026-12-01', 'to' => '2026-12-10']));
        $this->assertSame(['Person 11', 'Person 10'], $names(['show' => 'nonsense', 'from' => 'not a date']), 'anything unknown is ignored');

        // The page keeps the choices and offers to clear them
        $this->actingAs($this->hr())->get(route('employee.termination.index', ['show' => 'clearance', 'way' => ExitTypes::RESIGNATION]))->assertOk()
            ->assertSee('<option value="clearance" selected>', false)->assertSee('<option value="' . ExitTypes::RESIGNATION . '" selected>', false)
            ->assertSee('id="clearFilters"', false);
    }

    /* -------------------------------------------------------------- the form */

    public function test_the_start_form_offers_only_staff_who_can_leave_and_all_the_ways_of_leaving(): void
    {
        $this->startExit([], 11);

        $response = $this->actingAs($this->hr())->get(route('employee.termination.create'))->assertOk();
        $response->assertSee('Person 10 (E-10)')->assertDontSee('Person 11 (E-11)');
        foreach (ExitTypes::options() as $label) {
            $response->assertSee($label);
        }
        $response->assertSee('1 month of notice is expected (7 days for probation)');
    }

    public function test_coming_from_an_expired_contract_fills_in_contract_ended_and_its_end(): void
    {
        DB::table('sys_hr_employee_contracts')->where('id', 100)->update(['date_end' => '2026-11-30 00:00:00']);

        $this->actingAs($this->hr())->get(route('employee.termination.create', ['staff' => 10, 'way' => ExitTypes::CONTRACT_ENDED]))->assertOk()
            ->assertSee('The last working day is the end of their latest contract')
            ->assertSee('value="2026-11-30"', false)
            ->assertSee('<option value="' . ExitTypes::CONTRACT_ENDED . '" selected', false);
    }

    public function test_someone_with_an_open_exit_is_taken_to_it_instead_of_a_new_form(): void
    {
        $exit = $this->startExit();

        $this->assertGoesToExit($this->actingAs($this->hr())->get(route('employee.termination.create', ['staff' => 10])), $exit);
    }

    public function test_starting_an_exit_from_the_form_and_a_mistake_comes_back_with_the_message(): void
    {
        $this->actingAs($this->hr())->from(route('employee.termination.create'))->post(route('employee.termination.store'), [
            'staff_id' => 10, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '', 'last_working_day' => '2026-12-20', 'reason' => 'Joining another company',
        ])->assertRedirect(route('employee.termination.create'))->assertSessionHasErrors(['notice_date' => 'Enter the date notice was given.']);
        $this->assertSame(0, EmployeeTermination::count());

        $response = $this->actingAs($this->hr())->post(route('employee.termination.store'), [
            'staff_id' => 10, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-20', 'last_working_day' => '2026-12-20', 'reason' => 'Joining another company',
        ]);
        $exit = EmployeeTermination::firstOrFail();
        $this->assertGoesToExit($response, $exit)->assertSessionHas('success');
        $this->assertSame('2026-12-20', $exit->last_working_day->toDateString());
    }

    public function test_changing_the_details_uses_the_same_form_and_a_completed_exit_cannot_be_changed(): void
    {
        $exit = $this->startExit();
        $this->actingAs($this->hr())->get(route('employee.termination.edit', $exit->id))->assertOk()
            ->assertSee('Change the exit details: Person 10')->assertSee('value="2026-12-05"', false)->assertDontSee('id="staff_id"', false);

        $updated = $this->actingAs($this->hr())->post(route('employee.termination.update', $exit->id), [
            'way' => ExitTypes::TERMINATION, 'notice_date' => '2026-11-05', 'last_working_day' => '2026-12-06', 'reason' => 'Poor performance after warnings',
        ]);
        $this->assertGoesToExit($updated, $exit);
        $this->assertSame((string) ExitTypes::TERMINATION, (string) $exit->fresh()->termination_reason_id);

        $exit->forceFill(['exit_status' => EmployeeTermination::COMPLETED])->save();
        $this->assertGoesToExit($this->actingAs($this->hr())->get(route('employee.termination.edit', $exit->id)), $exit)->assertSessionHas('error');
    }

    /* ---------------------------------------------------------- the exit page */

    public function test_the_exit_page_shows_the_steps_what_is_still_needed_and_what_the_system_knows(): void
    {
        DB::table('sys_helb_deductions')->insert(['staff_id' => 10, 'loan_balance' => 45000, 'monthly_deduction' => 1500]);
        $exit = $this->startExit(['notice_date' => '2026-11-25']);

        $response = $this->actingAs($this->hr())->get($this->page($exit))->assertOk();
        $response->assertSee('Exit: Person 10')->assertSee('Clearance')
            // The progress bar: started and the last working day are done, clearance is the step now, with the one thing to do next
            ->assertSee('<li class="done" data-step="last_day">', false)->assertSee('<li class="current" data-step="clearance">', false)
            ->assertSee('<strong>Next:</strong> Record the company assets and the handover.', false)
            ->assertSee('KES 45,000')->assertSee('Tell HELB they have left')
            ->assertSee('Notice was given on 25 Nov 2026')
            ->assertSee('id="clearanceForm"', false)->assertSee('id="interviewForm"', false)->assertSee('id="skipForm"', false)->assertSee('id="cancelForm"', false)
            ->assertSee('Waiting for the December 2026 payroll to be approved')
            ->assertSee('id="completeButton" disabled', false)
            ->assertDontSee('id="certificateLink"', false);

        // Someone who may only look sees no forms
        $this->actingAs($this->person(['read_employee_terminations']))->get($this->page($exit))->assertOk()
            ->assertDontSee('id="clearanceForm"', false)->assertDontSee('id="completeForm"', false)->assertDontSee('id="changeDetails"', false);
    }

    public function test_the_steps_are_done_from_the_page_and_completing_it_shows_the_certificate(): void
    {
        $exit = $this->startExit();
        $page = $this->page($exit);

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.clearance', $exit->id), ['assets_notes' => 'x']), $exit)
            ->assertSessionHasErrors('assets_status');
        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.clearance', $exit->id), ['assets_status' => 'returned', 'handover_status' => 'done', 'handover_staff_id' => 11]), $exit)
            ->assertSessionHas('success');
        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.interview.skip', $exit->id), ['skip_reason' => 'Declined the interview']), $exit);
        DB::table('payroll_runs')->insert(['period_id' => self::DECEMBER, 'status' => 'approved']);
        $this->approveDues($exit);

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.complete', $exit->id), []), $exit)->assertSessionHasErrors('complete');
        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.complete', $exit->id), ['confirmed' => '1']), $exit)->assertSessionHas('success');

        $this->assertTrue($exit->fresh()->isCompleted());
        $this->actingAs($this->hr())->get($page)->assertOk()
            ->assertSee('id="certificateLink"', false)->assertSee('id="completedNotice"', false)->assertSee('id="reopenForm"', false)
            ->assertDontSee('id="clearanceForm"', false)
            ->assertSee('Exit completed. Person 10 is now marked Terminated');
    }

    public function test_a_step_that_breaks_a_rule_comes_back_to_the_page_with_its_form_open(): void
    {
        $exit = $this->startExit();

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.cancel', $exit->id), ['cancel_reason' => 'no']), $exit)
            ->assertSessionHasErrors('cancel_reason')->assertSessionHasInput('pane', 'cancel');
    }

    public function test_the_certificate_waits_for_the_exit_to_be_completed(): void
    {
        $exit = $this->startExit();

        $this->assertGoesToExit($this->actingAs($this->hr())->get(route('employee.termination.certificate', $exit->id)), $exit)->assertSessionHas('error');
    }

    public function test_the_certificate_of_service_downloads_once_completed_without_needing_a_company_table(): void
    {
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        $exit = app(StaffExits::class)->recordPast(['staff_id' => 11, 'way' => ExitTypes::RESIGNATION, 'last_working_day' => '2026-04-15', 'reason' => 'Left for further studies'], [], 1060);
        $this->assertFalse(Schema::hasTable('companies'), 'there is no company table, as on the real database');

        $response = $this->actingAs($this->hr())->get(route('employee.termination.certificate', $exit->id))->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Certificate_of_Service_Person_11.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_an_address_that_is_not_an_exit_goes_back_to_the_list(): void
    {
        $this->actingAs($this->hr())->get(route('employee.termination.show', 'not-a-real-link'))->assertRedirect(route('employee.termination.index'));
    }

    /* ----------------------------------------------------------- a past exit */

    public function test_a_past_exit_is_recorded_from_its_own_form_and_its_page_offers_removal_not_reopening(): void
    {
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 11, 'period_id' => self::NOVEMBER, 'period' => '2026-04-01 00:00:00']);

        $this->actingAs($this->hr())->get(route('employee.termination.index'))->assertSee('id="recordPastExit"', false);
        $this->actingAs($this->hr())->get(route('employee.termination.create', ['past' => 1]))->assertOk()
            ->assertSee('Record a past exit')->assertSee('id="pastNotice"', false)->assertSee('name="past" value="1"', false)
            ->assertSee('Person 11 (E-11) · 30 Apr 2026, estimated from the last payslip')->assertSee('data-estimate="2026-04-30"', false)
            ->assertDontSee('Person 10 (E-10)')->assertSee('Record the past exit');

        $response = $this->actingAs($this->hr())->post(route('employee.termination.store'), [
            'past' => '1', 'staff_id' => 11, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '', 'last_working_day' => '2026-04-15', 'reason' => 'Left for further studies',
        ]);
        $exit = EmployeeTermination::firstOrFail();
        $this->assertGoesToExit($response, $exit)->assertSessionHas('success');
        $this->assertTrue($exit->past_record);

        $this->actingAs($this->hr())->get($this->page($exit))->assertOk()
            ->assertSee('id="pastNotice"', false)->assertSee('id="removeForm"', false)->assertSee('id="certificateLink"', false)
            ->assertDontSee('id="reopenForm"', false)->assertDontSee('id="exitProgress"', false);

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.remove', $exit->id), ['remove_reason' => 'Wrong date entered']), $exit)
            ->assertSessionHas('success');
        $this->assertTrue($exit->fresh()->isCancelled());
    }

    /* ------------------------------------------------------------- the report */

    public function test_the_separations_report_shows_the_last_working_day_and_the_way_of_leaving_without_cancelled_exits(): void
    {
        Schema::create('sys_set_departments', fn (Blueprint $t) => [$t->id(), $t->string('department_name')]);
        $this->startExit();
        $cancelled = $this->startExit(['way' => ExitTypes::RETIREMENT], 11);
        app(StaffExits::class)->cancel($cancelled, 'Retirement postponed', 1060);

        $data = $this->actingAs($this->person(['read_employee_terminations']))->postJson(route('ajax.reports.hr.terminations'))->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame('Person 10', $data[0]['full_names']);
        $this->assertSame('05-12-2026', $data[0]['termination_date']);
        $this->assertSame('Resignation', $data[0]['reason']);
        $this->assertSame('01-03-2020', $data[0]['hire_date']);
    }
}
