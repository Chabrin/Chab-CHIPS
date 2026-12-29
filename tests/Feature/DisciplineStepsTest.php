<?php

namespace Tests\Feature;

use App\Http\Controllers\DisciplineTrackerController;
use App\Http\Middleware\DisciplineGate;
use App\Models\DisciplineCase;
use App\Models\Staff;
use App\Services\Discipline\DisciplineHandling;
use App\Models\Notification;
use App\Models\User;
use App\Services\Discipline\DisciplineCalendar;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;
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

    /** Who runs the steps in toSignedMinutes(): HR, or the head of department once the case is at the department. */
    private int $runnerStaff = 10;

    private array $runnerPermissions = self::HR;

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
            '2026_12_16_100000_complete_the_disciplinary_process', '2026_12_29_140000_add_handling_to_discipline_cases'] as $migration) {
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
            $t->integer('department_id')->nullable();
        });
        Schema::create('sys_set_departments', function (Blueprint $t) {
            $t->id(); $t->string('department_name')->nullable(); $t->integer('head_staff_id')->nullable(); $t->integer('alternate_staff_id')->nullable();
        });
        Schema::create('confirmation_logs', function (Blueprint $t) {
            $t->id(); $t->string('section')->nullable(); $t->string('model')->nullable(); $t->string('action')->nullable(); $t->text('ids')->nullable(); $t->integer('confirmed_by')->nullable();
            $t->dateTime('confirmed_at')->nullable(); $t->string('approval_stage')->nullable(); $t->text('metadata')->nullable(); $t->timestamps();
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

    private function runner(): static
    {
        return $this->as($this->runnerStaff, $this->runnerPermissions);
    }

    /** The case belongs to Operations (department 1), whose head is Carl (3) with Mark (4) as alternate, and Carl handles it. */
    private function atTheDepartment(): void
    {
        DB::table('sys_set_departments')->insert(['id' => 1, 'department_name' => 'Operations', 'head_staff_id' => 3, 'alternate_staff_id' => 4]);
        DB::table('sys_staff')->whereIn('id', [1, 2, 3, 4, 5, 6, 12])->update(['department_id' => 1]);
        DB::table('discipline_cases')->where('id', $this->caseId)->update(['handling_level' => 'department', 'department_id' => 1, 'head_staff_id' => 3, 'current_status_id' => 5]);
        $this->runnerStaff = 3;
        $this->runnerPermissions = [];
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
        $this->runner()->to('register.case', ['decision' => 'Proceed', 'priority' => 'High'], encrypt($this->caseId))->assertOk();
        $this->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        $this->as(2)->to('upload.evidence', ['evidence_type' => 'Document', 'evidence_source' => null, 'evidence_description' => 'Register', 'chain_of_custody' => null])->assertOk();
        $this->to('add.witness', ['witness_name' => 'Will', 'witness_staff_id' => 6, 'witness_contact' => null, 'witness_role' => null, 'statement_date' => now()->toDateString(), 'sworn_before' => null, 'statement_text' => 'Saw it.'])->assertOk();
        $this->to('add.note', ['note_type' => 'General', 'note_date' => now()->toDateString(), 'note_text' => 'Checked the gate log.'])->assertOk();
        $this->to('investigation.report', $this->findings())->assertOk();
        $this->runner()->showCause()->assertOk();
        $this->as(1)->to('submit.response', $this->response())->assertOk();
        $this->runner()->to('schedule.hearing', $this->hearing())->assertOk();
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

    // ── the hierarchy: the head of department first, HR when it is more than that ────

    public function test_a_new_case_goes_to_the_head_of_the_department_and_opens_at_once(): void
    {
        $this->atTheDepartment();
        $response = $this->as(12)->post(route('discipline.tracker.store.incident'), [
            'staff_id' => 1, 'position_id' => 1, 'incident_date_time' => now()->subDay()->format('Y-m-d H:i'), 'incident_description' => 'Left the shift early.',
            'severity_level' => 'Minor', 'reported_by' => 12,
            'location' => '', 'incident_type_id' => '', 'immediate_action_taken' => '', // the form always sends them
        ]);
        $this->assertSame(route('self-service.my-disciplinary-cases'), $response->headers->get('Location'), json_encode([session('errors')?->all(), session('error')]));

        $case = DisciplineCase::where('case_number', '!=', 'DSC-2026-001')->firstOrFail();
        $this->assertSame(['department', 1, 3, 5, 2], [$case->handling_level, (int) $case->department_id, (int) $case->head_staff_id, (int) $case->current_status_id, (int) $case->current_step], 'with Carl, open, ready to register');
        $this->assertStringContainsString('Sent to CARL CHAIR, head of Operations', DB::table('discipline_activity_log')->where('case_id', $case->id)->value('activity_description'));
        $this->assertGreaterThan(0, $this->bells(3), 'the head is told');
        $this->assertGreaterThan(0, $this->bells(10), 'HR is told it went to the head');
    }

    public function test_a_case_goes_to_hr_when_it_cannot_go_to_the_head(): void
    {
        $this->atTheDepartment();
        DB::table('sys_set_departments')->insert(['id' => 2, 'department_name' => 'Admin']);
        DB::table('sys_staff')->where('id', 10)->update(['department_id' => 2]);
        $route = fn (int $accused, string $severity = 'Minor', bool $police = false, ?int $reporter = 12) => app(DisciplineHandling::class)->route(Staff::find($accused), $severity, $police, $reporter);

        $this->assertSame([DisciplineHandling::DEPARTMENT, 3], [$route(1)['handling_level'], $route(1)['head_staff_id']]);
        $this->assertStringContainsString('no department', $route(7)['routed_reason'], 'Sam has no department');
        $this->assertStringContainsString('Serious', $route(1, 'Serious')['routed_reason']);
        $this->assertStringContainsString('Gross Misconduct', $route(1, 'Gross Misconduct')['routed_reason']);
        $this->assertStringContainsString('police', $route(1, 'Minor', true)['routed_reason']);
        $this->assertStringContainsString('No head selected for Admin', $route(10)['routed_reason']);
        $this->assertStringContainsString('is the employee the case is about', $route(3)['routed_reason'], 'the head is the accused: the alternate does not take it');

        $viaAlternate = $route(1, 'Minor', false, 3); // the head reported it
        $this->assertSame([DisciplineHandling::DEPARTMENT, 4], [$viaAlternate['handling_level'], $viaAlternate['head_staff_id']], 'the alternate takes it');
        $this->assertSame(DisciplineHandling::HR, $route(4, 'Minor', false, 3)['handling_level'], 'the head reported it and the alternate is the accused');

        DB::table('sys_staff')->where('id', 3)->update(['current_status_id' => 3]);
        $this->assertStringContainsString('no longer an active member', $route(1)['routed_reason'], 'a head who left counts as no head');
    }

    public function test_the_head_runs_the_case_and_hr_can_only_read_it(): void
    {
        $this->atTheDepartment();
        $register = ['decision' => 'Proceed', 'priority' => 'High'];

        $this->hr()->to('register.case', $register, encrypt($this->caseId))->assertForbidden()->assertJsonFragment(['error' => 'This case is with the head of department (CARL CHAIR). HR can read it and can take it over from the case page.']);
        $this->as(7)->to('register.case', $register, encrypt($this->caseId))->assertForbidden();
        $this->as(4)->to('register.case', $register, encrypt($this->caseId))->assertForbidden(); // the alternate does not run it while Carl has it

        $this->hr();
        $this->getJson(route('discipline.tracker.timeline', $this->caseId))->assertOk();
        $this->assertSame(1, count($this->getJson(route('discipline.tracker.cases.list'))->json('cases')), 'HR sees it in the list');
        $this->assertSame(['Head of department', 'CARL CHAIR'], [$this->getJson(route('discipline.tracker.cases.list'))->json('cases.0.handled_by'), $this->getJson(route('discipline.tracker.cases.list'))->json('cases.0.handler')]);

        $this->as(3)->to('register.case', $register, encrypt($this->caseId))->assertOk();
        $this->assertSame(3, $this->step());
        $this->as(3);
        $this->assertSame(1, count($this->getJson(route('discipline.tracker.cases.list'))->json('cases')), 'the head sees the case sent to them');

        $this->hr()->to('assign.investigator', ['investigator_id' => 2])->assertForbidden();
        $this->as(3)->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        $this->to('suspend.pending', ['reason' => 'To protect the evidence.'])->assertForbidden()->assertJsonFragment(['error' => 'Suspension and the exit are done by HR. Escalate the case to HR to use them.']);
        $this->hr()->to('suspend.pending', ['reason' => 'To protect the evidence.'])->assertForbidden();
    }

    public function test_the_head_decides_up_to_a_final_warning_and_hr_checks_the_file(): void
    {
        $this->atTheDepartment();
        $this->toSignedMinutes();
        $this->assertSame(11, $this->step());

        $this->hr()->to('save.outcome', $this->decision())->assertForbidden();
        $this->as(3)->to('save.outcome', $this->decision('Final Warning'))->assertOk();
        $this->assertSame(['Final Warning', 'department'], [DB::table('discipline_outcomes')->value('decision'), DisciplineCase::find($this->caseId)->handling_level], 'decided by the head, still at the department');
        $this->assertGreaterThan(0, $this->bells(10), 'HR is told a decision is waiting for its check');

        $this->to('assign.training', ['training_type' => 'Time keeping'])->assertOk();
        $this->assertSame(13, $this->step());
        $this->to('update.history', ['update_type' => 'Warning Added', 'details' => 'Final warning', 'expiry_date' => null])->assertForbidden()->assertJsonFragment(['error' => 'You ran this case, so HR checks it: someone else in HR has to do this step.']);
        $this->as(7)->to('update.history', ['update_type' => 'Warning Added', 'details' => 'x', 'expiry_date' => null])->assertForbidden();

        $this->hr()->to('update.history', ['update_type' => 'Warning Added', 'details' => 'Final warning', 'expiry_date' => null])->assertOk();
        $this->as(3)->to('close.case', ['closure_date' => now()->toDateString(), 'closure_reason' => 'Resolved', 'closure_notes' => null])->assertForbidden();
        $this->hr()->to('close.case', ['closure_date' => now()->toDateString(), 'closure_reason' => 'Resolved', 'closure_notes' => null])->assertOk();
        $this->assertSame(42, (int) DB::table('discipline_cases')->value('current_status_id'));
    }

    public function test_a_head_who_also_works_in_hr_cannot_check_their_own_case(): void
    {
        $this->atTheDepartment();
        $this->runnerPermissions = self::HR; // Carl is also an HR officer
        $this->toSignedMinutes();
        $this->as(3, self::HR)->to('save.outcome', $this->decision())->assertOk();
        $this->to('assign.training', ['training_type' => 'Time keeping'])->assertOk();

        $this->to('update.history', ['update_type' => 'Warning Added', 'details' => 'x', 'expiry_date' => null])->assertForbidden();
        $this->as(10, self::HR)->to('update.history', ['update_type' => 'Warning Added', 'details' => 'x', 'expiry_date' => null])->assertOk();
    }

    public function test_a_sanction_above_the_heads_limit_is_a_recommendation_and_the_case_goes_to_hr(): void
    {
        $this->atTheDepartment();
        $this->toSignedMinutes();

        $this->as(3)->to('save.outcome', $this->decision('Dismissal'))->assertOk()->assertJsonFragment(['success' => true]);

        $case = DisciplineCase::find($this->caseId);
        $this->assertSame(0, DB::table('discipline_outcomes')->count(), 'the head did not decide it');
        $this->assertSame(['hr', 'sanction', 'Dismissal', 11], [$case->handling_level, $case->escalation_kind, $case->recommended_decision, (int) $case->current_step]);
        $this->assertStringContainsString('Late without a good reason.', $case->recommendation_notes);
        $this->assertSame('Case Escalated', DB::table('discipline_activity_log')->where('case_id', $this->caseId)->orderByDesc('id')->value('activity_type'));
        $this->assertGreaterThan(0, $this->bells(10), 'HR is told it needs them');

        $this->as(3)->to('save.outcome', $this->decision('Written Warning'))->assertForbidden()->assertJsonFragment(['error' => 'This case was escalated to HR. You can still read it, but HR runs it now.']);
        $this->as(3);
        $this->getJson(route('discipline.tracker.timeline', $this->caseId))->assertOk();
        $this->assertSame(1, count($this->getJson(route('discipline.tracker.cases.list'))->json('cases')), 'the head still reads it');

        $this->hr()->to('save.outcome', $this->decision('Dismissal'))->assertOk();
        $this->assertSame('Dismissal', DB::table('discipline_outcomes')->value('decision'));
    }

    public function test_the_head_can_escalate_and_hr_can_take_over_and_neither_comes_back(): void
    {
        $this->atTheDepartment();
        $this->as(3)->to('register.case', ['decision' => 'Proceed', 'priority' => 'High'], encrypt($this->caseId))->assertOk();

        $this->hr()->to('escalate', ['reason' => 'It looks complicated, please step in.'])->assertForbidden();
        $this->as(3)->to('escalate', ['reason' => 'too short'])->assertStatus(422);
        $this->to('escalate', ['reason' => 'It involves people in two departments.'])->assertOk();

        $case = DisciplineCase::find($this->caseId);
        $this->assertSame(['hr', 'head', 'It involves people in two departments.', 103], [$case->handling_level, $case->escalation_kind, $case->escalation_reason, (int) $case->escalated_by]);
        $this->assertSame('Case Escalated', DB::table('discipline_activity_log')->where('case_id', $this->caseId)->orderByDesc('id')->value('activity_type'));
        $this->to('escalate', ['reason' => 'Trying to do it again.'])->assertStatus(403)->assertJsonFragment(['error' => 'This case is already with HR.']);
        $this->to('assign.investigator', ['investigator_id' => 2])->assertForbidden();
        $this->hr()->to('assign.investigator', ['investigator_id' => 2])->assertOk();
        $this->assertSame('hr', DisciplineCase::find($this->caseId)->handling_level, 'it does not go back');
    }

    public function test_hr_takes_a_case_over_with_a_reason_and_not_after_the_decision(): void
    {
        $this->atTheDepartment();
        $this->as(7, self::HR)->to('take.over', ['reason' => 'x'])->assertStatus(422);
        $this->as(3)->to('take.over', ['reason' => 'I am not HR so I should not be able to.'])->assertForbidden();
        $this->as(1, self::HR)->to('take.over', ['reason' => 'It is about me and I work in HR.'])->assertForbidden();

        $this->hr()->to('take.over', ['reason' => 'Two complaints from the same team, I will handle both.'])->assertOk();
        $case = DisciplineCase::find($this->caseId);
        $this->assertSame(['hr', 'hr_takeover', 110], [$case->handling_level, $case->escalation_kind, (int) $case->escalated_by]);
        $this->assertGreaterThan(0, $this->bells(3), 'the head is told');

        DB::table('discipline_cases')->where('id', $this->caseId)->update(['handling_level' => 'department', 'current_step' => 13]);
        $this->hr()->to('take.over', ['reason' => 'Nothing left to take over at the checker step.'])->assertStatus(422);
    }

    public function test_a_head_who_is_a_witness_hands_the_case_to_hr_by_itself(): void
    {
        $this->atTheDepartment();
        $this->atStep(5);
        $statement = ['witness_name' => 'CARL CHAIR', 'witness_staff_id' => 3, 'witness_contact' => null, 'witness_role' => null, 'statement_date' => now()->toDateString(), 'sworn_before' => null, 'statement_text' => 'I saw it.'];

        $this->as(3)->to('add.witness', ['witness_name' => 'Will', 'witness_staff_id' => 6] + $statement)->assertOk();
        $this->assertSame('department', DisciplineCase::find($this->caseId)->handling_level, 'another witness changes nothing');

        $this->to('add.witness', $statement)->assertOk()->assertJsonFragment(['message' => 'Witness statement added successfully. The head of department is a witness, so the case was passed to HR.']);
        $case = DisciplineCase::find($this->caseId);
        $this->assertSame(['hr', 'conflict', 0], [$case->handling_level, $case->escalation_kind, (int) $case->escalated_by], 'done by the system');
        $this->assertSame('The head of department is a witness.', $case->escalation_reason);
    }

    public function test_a_case_that_does_not_move_goes_to_hr_after_seven_working_days_but_waiting_does_not_count(): void
    {
        $this->atTheDepartment();
        $log = fn (int $case, string $when) => DB::table('discipline_activity_log')->insert(['case_id' => $case, 'step_number' => 2, 'step_name' => 'x', 'activity_type' => 'Step Completed', 'performed_by' => 103, 'performed_at' => $when]);
        $make = fn (array $over) => DisciplineCase::create($over + ['case_number' => 'DSC-2026-0' . random_int(10, 99), 'staff_id' => 1, 'current_step' => 4, 'current_status_id' => 5, 'severity_level' => 'Minor', 'created_by' => 112,
            'date_time' => '2026-12-01 09:00:00', 'handling_level' => 'department', 'department_id' => 1, 'head_staff_id' => 3]);

        $log($this->caseId, '2026-12-01 10:00:00'); // today is Monday 14 December: seven working days after Tuesday 1 December was Thursday 10
        $recent = $make([]);
        $log($recent->id, '2026-12-10 10:00:00');
        $waiting = $make(['current_step' => 8]); // the show cause letter is out and the employee has until tomorrow
        $log($waiting->id, '2026-12-01 10:00:00');
        DB::table('discipline_show_cause_notices')->insert(['case_id' => $waiting->id, 'issue_date' => '2026-12-01', 'response_deadline' => '2026-12-15', 'allegations' => 'x', 'issued_by' => 103, 'delivered_method' => 'Hand Delivery']);
        $atChecker = $make(['current_step' => 13]);
        $log($atChecker->id, '2026-12-01 10:00:00');
        $withHr = $make(['handling_level' => 'hr']);
        $log($withHr->id, '2026-12-01 10:00:00');

        $this->artisan('discipline:escalate-stalled', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame('department', DisciplineCase::find($this->caseId)->handling_level, 'a preview moves nothing');

        $this->artisan('discipline:escalate-stalled')->assertExitCode(0);
        $level = fn ($case) => DisciplineCase::find($case instanceof DisciplineCase ? $case->id : $case)->handling_level;
        $this->assertSame(['hr', 'department', 'department', 'department', 'hr'], [$level($this->caseId), $level($recent), $level($waiting), $level($atChecker), $level($withHr)]);

        $stalled = DisciplineCase::find($this->caseId);
        $this->assertSame(['stalled', 0], [$stalled->escalation_kind, (int) $stalled->escalated_by]);
        $this->assertStringContainsString('7 working days', $stalled->escalation_reason);

        $this->travelTo('2026-12-30 09:00:00'); // the employee's time to answer ran out on the 15th, then the head did nothing
        $this->artisan('discipline:escalate-stalled')->assertExitCode(0);
        $this->assertSame('hr', $level($waiting), 'the clock starts when the waiting ends');
    }

    public function test_the_maker_checker_confirms_and_turns_down_a_case_through_the_tracker(): void
    {
        $confirm = fn (int $case = null, string $action = 'approve') => $this->postJson(route("ajax.workflow.approval.{$action}", $case ?? $this->caseId), ['section' => 'Staff Discipline Tracker']);
        DB::table('discipline_cases')->where('id', $this->caseId)->update(['current_status_id' => 1]);
        $second = DisciplineCase::create(['case_number' => 'DSC-2026-002', 'staff_id' => 6, 'current_step' => 2, 'current_status_id' => 1, 'severity_level' => 'Serious', 'created_by' => 112, 'date_time' => now()]);
        $list = fn () => collect($this->getJson(route('ajax.workflow.approvals.list', ['section' => 'Staff Discipline Tracker']))->json('records'))->pluck('id')->all();

        $this->as(1, self::HR);
        $this->assertSame([$second->id], $list(), 'never the case about you');
        $confirm()->assertStatus(422)->assertJsonFragment(['error' => 'This case is about you, so you cannot act on it. You can reply, ask for more time and appeal under My Disciplinary Cases.']);
        $this->as(7);
        $confirm()->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->assertSame(1, (int) DisciplineCase::find($this->caseId)->current_status_id, 'nothing changed');

        $this->hr();
        $this->assertEqualsCanonicalizing([$this->caseId, $second->id], $list());
        $confirm()->assertOk();
        $this->assertSame(5, (int) DisciplineCase::find($this->caseId)->current_status_id);
        $this->assertSame('Case Confirmed', DB::table('discipline_activity_log')->where('case_id', $this->caseId)->value('activity_type'));
        $this->assertGreaterThan(0, $this->bells(12), 'the person who reported it is told');
        $confirm()->assertStatus(422); // no longer pending

        $confirm($second->id, 'reject')->assertOk();
        $closed = DisciplineCase::find($second->id);
        $this->assertSame([42, 14], [(int) $closed->current_status_id, (int) $closed->current_step], 'turned down means closed, not left in a state the tracker does not know');
        $this->assertSame('No Case to Answer', DB::table('discipline_case_closures')->where('case_id', $second->id)->value('closure_reason'));
        $this->assertSame('Case Rejected', DB::table('discipline_activity_log')->where('case_id', $second->id)->value('activity_type'));

        // A case at a department is not for the Maker-Checker to confirm
        $this->atTheDepartment();
        DB::table('discipline_cases')->where('id', $this->caseId)->update(['current_status_id' => 1]);
        $this->hr();
        $this->assertSame([], $list());
        $confirm()->assertStatus(422)->assertJsonFragment(['success' => false]);
    }

    public function test_the_case_page_says_who_handles_it_and_gives_each_person_only_their_buttons(): void
    {
        // The layout's composer still reads the signed-in user's menu, so give it empty menu tables
        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->integer('module_order')->nullable(); });
        Schema::create('cb_super_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); });
        Schema::create('cb_sub_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); $t->integer('module_id')->nullable(); $t->string('sub_module_url')->nullable(); });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) { $t->unsignedBigInteger('sub_module_id'); $t->unsignedBigInteger('role_id'); });
        $folder = sys_get_temp_dir() . '/plain-layout-' . uniqid();
        File::ensureDirectoryExists($folder . '/layouts');
        File::put($folder . '/layouts/main.blade.php', "@yield('content')");
        View::getFinder()->prependLocation($folder);
        View::share('errors', new ViewErrorBag());
        $page = fn () => $this->get(route('discipline.tracker.show', Crypt::encrypt($this->caseId)));

        $this->atTheDepartment();
        $this->as(3);
        $html = $page()->assertOk()->assertSee('Handled at the department')->assertSee('CARL CHAIR')->assertSee('Escalate to HR')->assertDontSee('case-read-only" ', false)->getContent();
        file_put_contents(getenv('DISCIPLINE_PAGE_DUMP') ?: sys_get_temp_dir() . '/discipline-head-page.html', $html);

        $this->hr();
        $page()->assertOk()->assertSee('Handled at the department')->assertSee('You can read this case but not act on it.')->assertSee('Take over this case')->assertDontSee('Escalate to HR')->assertSee('case-read-only', false);

        $this->as(3)->to('escalate', ['reason' => 'Needs HR, two departments are involved.'])->assertOk();
        $this->as(3);
        $page()->assertOk()->assertSee('Handled by HR.')->assertSee('Passed to HR on')->assertSee('Escalated by the head of department')->assertSee('can still read the case')->assertSee('case-read-only', false)->assertDontSee('Take over this case');
        $this->hr();
        $page()->assertOk()->assertSee('Handled by HR.')->assertDontSee('You can read this case but not act on it.');

        DB::table('discipline_cases')->where('id', $this->caseId)->update(['recommended_decision' => 'Dismissal', 'recommendation_notes' => 'Findings: late.']);
        $page()->assertOk()->assertSee('The head of department recommends: Dismissal.');

        // The head finds the cases sent to them under My Disciplinary Cases, which every role can open
        $mine = fn (int $staffId) => $this->as($staffId)->get(route('self-service.my-disciplinary-cases'));
        $mine(3)->assertOk()->assertSee('Cases sent to me as head of department')->assertSee('DSC-2026-001')->assertSee('HR (read only)');
        // (rendered once: the page declares a function of its own, so it cannot be rendered twice in one process)
        File::deleteDirectory($folder);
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
