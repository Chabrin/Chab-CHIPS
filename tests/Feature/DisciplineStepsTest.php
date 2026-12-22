<?php

namespace Tests\Feature;

use App\Http\Controllers\DisciplineTrackerController;
use App\Http\Middleware\DisciplineGate;
use App\Models\DisciplineCase;
use App\Models\Notification;
use App\Models\User;
use App\Services\Discipline\DisciplineCalendar;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * HR's disciplinary process from the complaint to the closed file, done by the people who do it: HR (staff 10), a Director (11), the employee
 * (1), the investigator (2), the committee (3 chairs, 4 and 5), a witness (6) and someone with nothing to do with it (7).
 */
class DisciplineStepsTest extends TestCase
{
    private const HR = ['create_discipline_records', 'read_discipline_records', 'update_discipline_records', 'extend_discipline_response_deadline'];

    private const DIRECTOR = ['read_discipline_records', 'decide_discipline_appeals'];

    private int $caseId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.foreign_key_constraints' => false, 'discipline.response_hours' => 48, 'discipline.appeal_working_days' => 7, 'discipline.min_committee' => 3]);
        DB::purge('sqlite');
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo('2026-12-14 09:00:00'); // a Monday

        $this->tables();
        $this->caseId = DisciplineCase::create([
            'case_number' => 'DSC-2026-001', 'staff_id' => 1, 'current_step' => 2, 'current_status_id' => 5, 'severity_level' => 'Serious', 'created_by' => 112, 'date_time' => now(),
        ])->id;
        DB::table('discipline_incident_reports')->insert(['case_id' => $this->caseId, 'incident_date_time' => now(), 'incident_description' => 'Late three times.', 'reported_by' => 12]);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    private function tables(): void
    {
        foreach (['2025_11_26_130418_create_incidents_table', '2025_11_26_130434_create_action_takens_table', '2026_01_23_115917_create_notifications_table'] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        foreach (glob(database_path('migrations/2025_12_*discipline_*.php')) as $file) {
            (require $file)->up();
        }
        foreach (['2026_07_24_000002_add_source_refs_to_discipline_show_cause_documents', '2026_07_24_000004_add_recommendation_and_signature_to_discipline_hearing_minutes',
            '2026_07_24_000005_create_discipline_suspensions_table', '2026_07_24_000006_add_decision_to_discipline_case_registrations', '2026_07_24_000007_create_discipline_appeals_table',
            '2026_12_16_100000_complete_the_disciplinary_process'] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }
        Schema::disableForeignKeyConstraints();
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            foreach (['full_names', 'staff_number', 'email_address'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('current_status_id')->default(1);
            $t->integer('position_id')->nullable();
        });
        Schema::create('sys_set_staff_positions', function (Blueprint $t) { $t->id(); $t->string('position_name')->nullable(); });
        Schema::create('josya_users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->integer('block')->default(0); $t->integer('staff_id')->nullable(); });
        Schema::create('sys_user_staff_links', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->integer('staff_id'); });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        if (!Schema::hasTable('cb_role_user')) {
            Schema::create('cb_role_user', function (Blueprint $t) { $t->integer('user_id'); $t->integer('role_id'); $t->string('user_type')->nullable(); });
        }
        Schema::create('hr_employment_termination', function (Blueprint $t) {
            $t->id(); $t->integer('staff_id'); $t->integer('discipline_case_id')->nullable(); $t->string('exit_status')->nullable(); $t->string('completed_at')->nullable();
        });
        Schema::create('hr_exit_dues', function (Blueprint $t) { $t->id(); $t->integer('termination_id'); $t->string('status')->nullable(); });
        Schema::create('sys_hr_public_holidays', function (Blueprint $t) {
            $t->id(); $t->string('title')->nullable(); $t->date('start_date'); $t->date('end_date')->nullable(); $t->string('recurrent')->nullable();
        });

        DB::table('sys_set_staff_positions')->insert(['id' => 1, 'position_name' => 'Officer']);
        foreach ([1 => 'EVE EMPLOYEE', 2 => 'IAN INVESTIGATOR', 3 => 'CARL CHAIR', 4 => 'MEMBER ONE', 5 => 'MEMBER TWO', 6 => 'WILL WITNESS', 7 => 'SAM STRANGER', 10 => 'HANNAH HR', 11 => 'DORA DIRECTOR', 12 => 'RITA REPORTER'] as $id => $name) {
            DB::table('sys_staff')->insert(['id' => $id, 'full_names' => $name, 'staff_number' => 'S' . $id, 'position_id' => 1]);
            DB::table('josya_users')->insert(['id' => 100 + $id, 'name' => $name, 'staff_id' => $id]);
        }
        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'directors']]);
        DB::table('cb_role_user')->insert([['user_id' => 110, 'role_id' => 1, 'user_type' => User::class], ['user_id' => 111, 'role_id' => 2, 'user_type' => User::class]]);
    }

    /** Sign in as the person with this staff id. */
    private function as(int $staffId, array $permissions = []): static
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = 100 + $staffId;
        $user->staff_id = $staffId;
        $user->name = (string) DB::table('sys_staff')->where('id', $staffId)->value('full_names');
        $this->actingAs($user);

        return $this;
    }

    private function hr(): static
    {
        return $this->as(10, self::HR);
    }

    private function to(string $route, array $data = [], mixed $case = null)
    {
        return $this->postJson(route("discipline.tracker.{$route}", $case ?? $this->caseId), $data);
    }

    private function step(): int
    {
        return (int) DB::table('discipline_cases')->where('id', $this->caseId)->value('current_step');
    }

    private function atStep(int $step): void
    {
        DB::table('discipline_cases')->where('id', $this->caseId)->update(['current_step' => $step]);
    }

    private function bells(int $staffId): int
    {
        return Notification::where('type', 'Discipline')->where('notifiable_id', 100 + $staffId)->count();
    }

    private function findings(bool $grounds = true): array
    {
        return ['records_reviewed' => 'Attendance register.', 'policy_breached' => 'Code of conduct 4.2.', 'law_reference' => null, 'summary' => 'Late on three days.', 'grounds' => $grounds ? 1 : 0];
    }

    private function showCause(array $over = [])
    {
        return $this->to('issue.show.cause', $over + [
            'notice_number' => null, 'issue_date' => now()->toDateString(), 'response_deadline' => now()->addDays(3)->format('Y-m-d\TH:i'), 'delivered_method' => 'Hand Delivery',
            'allegations' => 'Late three times in one week.', 'potential_consequences' => null,
        ]);
    }

    private function response(): array
    {
        return ['response_date' => now()->toDateString(), 'admits_allegations' => null, 'response_text' => 'The bus was late.', 'mitigating_circumstances' => null];
    }

    private function hearing(array $over = []): array
    {
        return $over + [
            'hearing_date' => now()->addDays(2)->format('Y-m-d\TH:i'), 'hearing_location' => 'Board room', 'hearing_type' => 'Full Hearing', 'chairperson_id' => 3,
            'panel_members' => [4, 5], 'employee_representative' => null, 'review_notes' => 'The explanation does not cover two of the days.',
        ];
    }

    private function minutes(array $over = []): array
    {
        return $over + [
            'start_time' => '09:00', 'end_time' => '10:00', 'employee_attended' => '1', 'evidence_presented' => '1', 'employee_heard' => '1', 'adjourned_at' => '10:00',
            'proceedings_summary' => 'Evidence read and answered.', 'attendees' => ['Panel'],
        ];
    }

    private function decision(string $decision = 'Written Warning'): array
    {
        return [
            'decision_date' => now()->toDateString(), 'decision' => $decision, 'suspension_days' => null, 'effective_date' => now()->toDateString(), 'action_taken_id' => null,
            'findings' => 'Late without a good reason.', 'reasoning' => 'Repeated, so a written warning.', 'sanctions' => null, 'decided_by_id' => 3, 'approved_by' => null,
        ];
    }

    /** Take the case from registration to the signed minutes. */
    private function toSignedMinutes(): void
    {
        $this->hr()->to('register.case', ['decision' => 'Proceed', 'priority' => 'High'], encrypt($this->caseId))->assertOk();
        $this->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        $this->as(2)->to('upload.evidence', ['evidence_type' => 'Document', 'evidence_source' => null, 'evidence_description' => 'Register', 'chain_of_custody' => null])->assertOk();
        $this->to('add.witness', ['witness_name' => 'Will', 'witness_staff_id' => 6, 'witness_contact' => null, 'witness_role' => null, 'statement_date' => now()->toDateString(), 'sworn_before' => null, 'statement_text' => 'Saw it.'])->assertOk();
        $this->to('add.note', ['note_type' => 'General', 'note_date' => now()->toDateString(), 'note_text' => 'Checked the gate log.'])->assertOk();
        $this->to('investigation.report', $this->findings())->assertOk();
        $this->hr()->showCause()->assertOk();
        $this->as(1)->to('submit.response', $this->response())->assertOk();
        $this->hr()->to('schedule.hearing', $this->hearing())->assertOk();
        $this->as(3)->to('record.minutes', $this->minutes())->assertOk();
        $this->to('approve.minutes', ['signature_attestation' => 'Carl Chair'])->assertOk();
    }

    // ── the whole process ───────────────────────────────────────────────

    public function test_a_case_goes_from_the_complaint_to_a_closed_file_and_nobody_is_emailed(): void
    {
        $this->toSignedMinutes();
        $this->assertSame(11, $this->step());
        $this->assertNull(DB::table('discipline_employee_responses')->value('received_by'), 'the employee replied themselves');
        $this->assertSame('The explanation does not cover two of the days.', DB::table('discipline_employee_responses')->value('review_notes'));

        $this->hr()->to('save.outcome', $this->decision())->assertOk();

        $outcome = DB::table('discipline_outcomes')->first();
        $this->assertSame(['2026-12-23', 110], [substr($outcome->appeal_deadline, 0, 10), (int) $outcome->recorded_by], 'seven working days from Monday 14 December');
        $this->assertSame(0, DB::table('hr_employment_termination')->count(), 'a warning starts no exit');

        $this->to('assign.training', ['training_type' => 'Time keeping'])->assertOk();
        $this->to('update.history', ['update_type' => 'Warning Added', 'details' => 'Written warning', 'expiry_date' => null])->assertOk();
        $this->to('close.case', ['closure_date' => now()->toDateString(), 'closure_reason' => 'Resolved', 'closure_notes' => null])->assertOk();

        $this->assertSame(42, (int) DB::table('discipline_cases')->value('current_status_id'));
        $this->assertGreaterThanOrEqual(5, $this->bells(1), 'the employee is told at each stage');
        $this->assertGreaterThan(0, $this->bells(10), 'HR is told too');
        $this->assertGreaterThan(0, $this->bells(3), 'the committee is told of the hearing');
        Mail::assertNothingSent();
    }

    // ── who may do what ─────────────────────────────────────────────────

    public function test_only_the_right_person_can_act_and_nobody_acts_on_their_own_case(): void
    {
        $register = ['decision' => 'Proceed', 'priority' => 'High'];
        $this->as(7)->to('register.case', $register, encrypt($this->caseId))->assertForbidden();
        $this->to('save.outcome', $this->decision())->assertForbidden();
        $this->as(1, self::HR)->to('register.case', $register, encrypt($this->caseId))->assertForbidden()->assertJsonFragment(['error' => 'This case is about you, so you cannot act on it. You can reply, ask for more time and appeal under My Disciplinary Cases.']);
        $this->assertSame(2, $this->step());

        $this->hr()->to('register.case', $register, encrypt($this->caseId))->assertOk();
        $this->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        $this->as(7)->to('add.note', ['note_type' => 'General', 'note_date' => now()->toDateString(), 'note_text' => 'x'])->assertForbidden();
        $this->atStep(7);
        $this->as(2)->to('investigation.report', $this->findings())->assertOk();
        $this->showCause()->assertForbidden();
    }

    public function test_the_list_and_the_files_show_each_person_only_what_is_theirs(): void
    {
        Storage::disk('local')->put('discipline/witness/1/statement.pdf', 'secret');
        $statement = DB::table('discipline_witness_statements')->insertGetId(['case_id' => $this->caseId, 'witness_name' => 'W', 'statement_text' => 't', 'statement_date' => now(), 'recorded_by' => 110]);
        $file = DB::table('discipline_witness_documents')->insertGetId(['witness_statement_id' => $statement, 'document_name' => 'statement.pdf', 'document_path' => 'discipline/witness/1/statement.pdf']);
        $listed = fn () => count($this->getJson(route('discipline.tracker.cases.list'))->json('cases'));
        $open = fn () => $this->getJson(route('discipline.tracker.document', ['witness', $file]));

        $this->assertSame(1, $this->hr()->listed_count($listed));
        $this->assertSame(0, $this->as(7)->listed_count($listed), 'no permission and no part in it');
        $this->assertSame(0, $this->as(1, self::HR)->listed_count($listed), 'never your own case');

        $this->hr();
        $open()->assertOk();
        $this->as(7);
        $open()->assertForbidden();
        $this->as(1);
        $open()->assertForbidden();
    }

    private function listed_count(callable $listed): int
    {
        return $listed();
    }

    public function test_an_appeal_is_decided_by_a_director_and_changes_the_decision_in_force(): void
    {
        $this->toSignedMinutes();
        $this->hr()->to('save.outcome', $this->decision())->assertOk();
        $this->as(1)->to('file.appeal', ['grounds' => 'The penalty is too heavy.'])->assertOk();
        $appeal = DB::table('discipline_appeals')->value('id');
        $decide = ['decision_action' => 'Modify Decision', 'review_notes' => 'A verbal warning is enough.', 'new_decision' => 'Verbal Warning'];

        $this->hr()->to('appeals.decide', $decide, $appeal)->assertForbidden();
        $this->as(11, self::DIRECTOR)->to('appeals.decide', ['new_decision' => null] + $decide, $appeal)->assertStatus(422);
        $this->to('appeals.decide', $decide, $appeal)->assertOk();

        $outcome = DB::table('discipline_outcomes')->first();
        $this->assertSame(['Written Warning', 'Verbal Warning', 'Modified'], [$outcome->decision, $outcome->final_decision, $outcome->appeal_result], 'the original stays on file');
    }

    // ── the order of a fair process ─────────────────────────────────────

    public function test_the_steps_that_protect_the_employee_cannot_be_skipped_or_jumped(): void
    {
        $this->hr();
        $this->to('save.outcome', $this->decision())->assertStatus(422)->assertJson(['error' => 'Hold the hearing and record its minutes before the decision.']);
        foreach ([7, 9, 10, 11] as $step) {
            $this->atStep($step);
            $this->to('skip.step', ['step_number' => $step, 'reason' => 'in a hurry'])->assertStatus(422);
        }
        $this->atStep(4);
        $this->to('skip.step', ['step_number' => 6, 'reason' => 'ahead'])->assertStatus(422);
        $this->to('skip.step', ['step_number' => 4, 'reason' => 'no evidence'])->assertOk();
        $this->assertSame(5, $this->step());
    }

    public function test_the_show_cause_letter_needs_findings_and_gives_the_full_time_to_answer(): void
    {
        $this->atStep(7);
        $this->hr();

        $this->showCause()->assertStatus(422)->assertJson(['error' => 'Record the investigation findings first.']);
        $this->to('investigation.report', $this->findings(false))->assertOk();
        $this->showCause()->assertStatus(422)->assertJson(['error' => 'The findings say there are no grounds. Close the case instead.']);
        $this->to('investigation.report', $this->findings())->assertOk();
        $this->showCause(['response_deadline' => now()->addHours(5)->format('Y-m-d\TH:i')])->assertStatus(422);
        $this->showCause(['issue_date' => now()->subDays(5)->toDateString()])->assertStatus(422)->assertJson(['error' => 'The issue date cannot be in the past.']);
        $this->showCause()->assertOk();
        $this->assertSame(8, $this->step());
    }

    public function test_no_response_is_recorded_only_after_the_deadline(): void
    {
        $this->atStep(7);
        $this->hr()->to('investigation.report', $this->findings())->assertOk();
        $this->showCause()->assertOk();

        $this->to('no.response')->assertStatus(422)->assertJson(['error' => 'The deadline for the response has not passed yet.']);
        $this->travel(4)->days();
        $this->to('no.response')->assertOk();

        $this->assertSame(9, $this->step());
        $this->assertSame(1, (int) DB::table('discipline_employee_responses')->value('no_response'));
    }

    public function test_the_committee_is_big_enough_and_has_nobody_who_took_part(): void
    {
        $this->hr()->to('register.case', ['decision' => 'Proceed', 'priority' => 'High'], encrypt($this->caseId))->assertOk();
        $this->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        DB::table('discipline_witness_statements')->insert(['case_id' => $this->caseId, 'witness_name' => 'W', 'witness_staff_id' => 6, 'statement_text' => 't', 'statement_date' => now(), 'recorded_by' => 110]);
        $this->atStep(7);
        $this->to('investigation.report', $this->findings())->assertOk();
        $this->showCause()->assertOk();
        $this->to('submit.response', $this->response())->assertOk();

        $refused = [
            'needs at least 3' => ['panel_members' => [4]], 'the investigator' => ['panel_members' => [2, 4]], 'a witness' => ['panel_members' => [6, 4]],
            'the employee the case is about' => ['chairperson_id' => 1], 'the person who reported it' => ['panel_members' => [12, 4]],
        ];
        foreach ($refused as $words => $change) {
            $error = $this->to('schedule.hearing', $this->hearing($change))->assertStatus(422)->json('error');
            $this->assertStringContainsStringIgnoringCase($words, $error);
        }
        $this->to('schedule.hearing', $this->hearing(['hearing_date' => now()->subDay()->format('Y-m-d\TH:i')]))->assertStatus(422);
        $this->to('schedule.hearing', $this->hearing(['review_notes' => '']))->assertStatus(422);
        $this->to('schedule.hearing', $this->hearing())->assertOk();
    }

    public function test_the_minutes_show_a_fair_hearing_and_must_be_signed_before_the_decision(): void
    {
        $this->atStep(10);
        DB::table('discipline_hearings')->insert(['case_id' => $this->caseId, 'hearing_date' => now(), 'hearing_type' => 'Full Hearing', 'chairperson_id' => 3, 'panel_members' => json_encode([4, 5]), 'scheduled_by' => 110]);
        $this->hr();

        $this->to('record.minutes', $this->minutes(['employee_heard' => null]))->assertStatus(422);
        $this->to('record.minutes', $this->minutes(['employee_attended' => null, 'employee_heard' => null]))->assertStatus(422)->assertJson(['error' => 'The employee did not attend: write why the hearing went ahead.']);
        $this->to('record.minutes', $this->minutes(['employee_attended' => null, 'employee_heard' => null, 'absence_reason' => 'Called twice, did not come.']))->assertOk();
        $this->to('save.outcome', $this->decision())->assertStatus(422)->assertJson(['error' => 'The hearing minutes must be signed before the decision.']);
    }

    // ── after the decision ──────────────────────────────────────────────

    public function test_a_dismissal_starts_the_exit_only_after_the_appeal_window_and_the_file_stays_open_until_it_is_complete(): void
    {
        $this->toSignedMinutes();
        $this->hr()->to('save.outcome', $this->decision('Summary Dismissal'))->assertOk();
        $start = fn () => $this->get(route('discipline.tracker.start.exit', $this->caseId));

        $start()->assertSessionHas('error');
        $this->assertStringContainsString('can still appeal until 23 Dec 2026', session('error'));

        $this->travelTo('2026-12-24 09:00:00');
        $start()->assertRedirect(route('employee.termination.create', ['staff' => 1, 'way' => 4, 'discipline_case' => $this->caseId]));

        $this->atStep(14);
        $error = $this->to('close.case', ['closure_date' => now()->toDateString(), 'closure_reason' => 'Resolved', 'closure_notes' => null])->assertStatus(422)->json('error');
        $this->assertStringContainsString('the separation record, the final dues payment, the certificate of service', $error);
    }

    public function test_the_letters_print_and_the_employee_can_read_their_own(): void
    {
        $this->toSignedMinutes();
        $this->hr()->to('save.outcome', $this->decision())->assertOk();

        $this->as(1);
        foreach (['show.cause.letter', 'hearing.notice', 'decision.letter'] as $letter) {
            $response = $this->get(route("discipline.tracker.{$letter}", $this->caseId))->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'), $letter);
        }
        $this->get(route('discipline.tracker.implementation.letter', $this->caseId))->assertStatus(422);
        $this->travelTo('2026-12-24 09:00:00');
        $this->get(route('discipline.tracker.implementation.letter', $this->caseId))->assertOk();
    }

    // ── the small rules ─────────────────────────────────────────────────

    public function test_working_days_leave_out_weekends_and_public_holidays(): void
    {
        DB::table('sys_hr_public_holidays')->insert(['title' => 'A holiday', 'start_date' => '2025-12-11', 'end_date' => '2025-12-11', 'recurrent' => 'yes']);

        $this->assertSame('2026-12-15', app(DisciplineCalendar::class)->addWorkingDays(CarbonImmutable::parse('2026-12-10'), 2)->toDateString(), 'Friday 11 is a yearly holiday, then a weekend, so the 14th and 15th');
    }

    public function test_every_action_of_the_module_has_a_rule_and_the_old_duplicates_are_gone(): void
    {
        $actions = collect(Route::getRoutes())->filter(fn ($route) => str_starts_with((string) $route->getActionName(), DisciplineTrackerController::class . '@'))->map(fn ($route) => $route->getActionMethod())->unique();

        $this->assertGreaterThan(30, $actions->count());
        foreach ($actions as $action) {
            $this->assertArrayHasKey($action, DisciplineGate::RULES, "{$action} needs a rule about who may use it");
        }
        foreach (['discipline.tracker.final.dues', 'discipline.tracker.exit.interview', 'discipline.tracker.certificate.of.service'] as $gone) {
            $this->assertFalse(Route::has($gone), $gone);
        }
    }
}
