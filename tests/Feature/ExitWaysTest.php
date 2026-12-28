<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationDocumentTracker;
use App\Models\ExitWay;
use App\Models\User;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\ExitWays;
use App\Services\Exits\StaffExits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * Employee Termination > Ways of leaving: the list is kept in the database so HR can add its own, rename them and switch them off, and say which
 * need notice or supporting documents (a resignation needs its letter). Today is 11 Dec 2026. Staff 10 to 13 are employed (BuildsStaffExitTables);
 * users 1060 (HR manager), 1070 (accountant) and 1080 (a director) are the people with roles.
 */
class ExitWaysTest extends TestCase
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
        (require database_path('migrations/2026_12_28_110000_create_hr_exit_ways.php'))->up();
        DB::table('cb_role_user')->insert([['role_id' => 1, 'user_id' => 1060], ['role_id' => 2, 'user_id' => 1070], ['role_id' => 3, 'user_id' => 1080]]);
        Schema::table('cb_role_user', fn (Blueprint $t) => $t->string('user_type')->default(User::class));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
        Storage::fake('public');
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
        $roles = [1060 => ['hr_manager'], 1070 => ['accountant'], 1080 => ['directors']][$id] ?? [];
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has);
        $user->shouldReceive('hasRole')->andReturnUsing(fn ($wanted) => count(array_intersect((array) $wanted, $roles)) > 0);
        $user->forceFill(['id' => $id, 'name' => 'HR Person']);

        return $user;
    }

    private function hr(): User
    {
        return $this->person(self::EVERYTHING, 1060);
    }

    private function letter(string $name = 'resignation-letter.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 40, 'application/pdf');
    }

    private function details(array $overrides = []): array
    {
        return array_merge(['staff_id' => 10, 'way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-11-05', 'last_working_day' => '2026-12-05', 'reason' => 'Joining another company'], $overrides);
    }

    private function exits(): StaffExits
    {
        return app(StaffExits::class);
    }

    /** The messages a refused save gives, by field. */
    private function refusal(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Expected the save to be refused.');
    }

    // ── the list itself ───────────────────────────────────────────────────

    public function test_the_eleven_built_in_ways_keep_their_numbers_and_only_resignation_needs_documents(): void
    {
        $ways = ExitWay::orderBy('id')->get();

        $this->assertSame(range(1, 11), $ways->pluck('id')->all());
        $this->assertSame(array_keys(ExitTypes::BY_KEY), $ways->pluck('key')->all());
        $this->assertSame(array_values(ExitTypes::BY_KEY), $ways->pluck('name')->all());
        $this->assertSame([ExitTypes::RESIGNATION], $ways->where('requires_documents', true)->pluck('id')->all());
        $this->assertSame([ExitTypes::TERMINATION, ExitTypes::PROBATION], $ways->where('is_core', true)->pluck('id')->values()->all());
        $this->assertTrue($ways->every(fn ($way) => $way->is_builtin && $way->is_active));
        foreach (ExitTypes::BUILT_IN as $id => [$key, $name, $hint, $notice]) {
            $this->assertSame($notice, ExitTypes::expectsNotice($id), $name);
            $this->assertSame($name, ExitTypes::label($id));
            $this->assertSame($key, ExitTypes::key($id));
        }
        $this->assertSame([ExitTypes::RESIGNATION], ExitTypes::withDocuments());
    }

    public function test_the_order_is_one_to_eleven_and_the_next_way_is_twelve(): void
    {
        $this->assertSame(range(1, 11), ExitWay::orderBy('id')->pluck('sort_order')->all());

        $way = ExitTypes::ways()->create(['name' => 'Added later']);
        $this->assertSame(12, $way->sort_order);
        $this->assertSame(13, ExitTypes::ways()->create(['name' => 'Added after that'])->sort_order);
        $this->assertSame([12, 13], array_slice(array_keys(ExitTypes::options()), -2));
    }

    public function test_the_migration_tidies_the_first_numbering_of_10_20_30(): void
    {
        foreach (range(1, 11) as $id) {
            ExitWay::where('id', $id)->update(['sort_order' => $id * 10]);
        }
        ExitWay::where('id', 4)->update(['sort_order' => 7]);   // moved by hand: left alone

        (require database_path('migrations/2026_12_28_110000_create_hr_exit_ways.php'))->up();

        $this->assertSame([1, 2, 3, 7, 5, 6, 7, 8, 9, 10, 11], ExitWay::orderBy('id')->pluck('sort_order')->all());
    }

    public function test_running_the_migration_again_adds_nothing_and_changes_nothing(): void
    {
        ExitWay::where('id', 2)->update(['name' => 'Resigned by letter']);

        (require database_path('migrations/2026_12_28_110000_create_hr_exit_ways.php'))->up();

        $this->assertSame(11, ExitWay::count());
        $this->assertSame('Resigned by letter', ExitWay::find(2)->name);
    }

    public function test_a_way_hr_adds_is_chosen_like_the_others_and_has_the_plain_rules(): void
    {
        $way = ExitTypes::ways()->create(['name' => '  Dismissal   for absence ', 'hint' => 'Absent without leave for a long time.', 'expects_notice' => '1', 'requires_documents' => '0']);

        $this->assertSame(12, $way->id, 'HR\'s own start after the built-in eleven');
        $this->assertSame('dismissal_for_absence', $way->key);
        $this->assertSame('Dismissal for absence', $way->name);
        $this->assertFalse($way->is_builtin);
        $this->assertSame('Dismissal for absence', ExitTypes::options()[12]);
        $this->assertSame('Dismissal for absence', ExitTypes::byKey()['dismissal_for_absence']);
        $this->assertTrue(ExitTypes::expectsNotice(12));
        $this->assertFalse(ExitTypes::requiresDocuments(12));
        $this->assertTrue(ExitTypes::isSelectable(12));
        $this->assertSame(array_key_last(ExitTypes::options()), 12, 'a new one goes last');
    }

    public function test_a_new_way_can_be_used_to_start_an_exit_and_the_exit_keeps_its_name(): void
    {
        $way = ExitTypes::ways()->create(['name' => 'Dismissal for absence', 'expects_notice' => '0']);

        $exit = $this->exits()->start($this->details(['way' => $way->id, 'notice_date' => null]), [], 1060);

        $this->assertSame((string) $way->id, (string) $exit->termination_reason_id);
        $this->assertSame('Dismissal for absence', $exit->way_label ?? ExitTypes::label($exit->termination_reason_id));
    }

    public function test_names_must_be_real_and_unique_and_keys_never_clash(): void
    {
        $ways = ExitTypes::ways();
        $this->assertArrayHasKey('name', $this->refusal(fn () => $ways->create(['name' => ''])));
        $this->assertArrayHasKey('name', $this->refusal(fn () => $ways->create(['name' => 'x'])));
        $this->assertArrayHasKey('name', $this->refusal(fn () => $ways->create(['name' => str_repeat('a', 81)])));
        $this->assertArrayHasKey('name', $this->refusal(fn () => $ways->create(['name' => 'resignation'])), 'the same as a built-in, whatever the case');
        $this->assertArrayHasKey('hint', $this->refusal(fn () => $ways->create(['name' => 'Fine', 'hint' => str_repeat('a', 256)])));
        $this->assertArrayHasKey('sort_order', $this->refusal(fn () => $ways->create(['name' => 'Fine', 'sort_order' => 'abc'])));
        $this->assertArrayHasKey('sort_order', $this->refusal(fn () => $ways->create(['name' => 'Fine', 'sort_order' => 70000])));

        $first = $ways->create(['name' => 'Left early']);
        $second = $ways->create(['name' => 'Left-early']);   // the same key once simplified
        $this->assertSame('left_early', $first->key);
        $this->assertSame('left_early_2', $second->key);
        $this->assertArrayHasKey('name', $this->refusal(fn () => $ways->create(['name' => 'LEFT EARLY'])));
    }

    public function test_a_built_in_way_can_be_renamed_and_its_settings_changed_but_keeps_its_number_and_key(): void
    {
        $way = ExitWay::find(ExitTypes::RETIREMENT);

        ExitTypes::ways()->update($way, ['name' => 'Retirement (age 60)', 'hint' => 'Normal retirement.', 'expects_notice' => '0', 'requires_documents' => '1', 'is_active' => '1']);

        $this->assertSame('Retirement (age 60)', ExitTypes::label(1));
        $this->assertSame('retired', ExitTypes::key(1), 'the staff record keeps the same key');
        $this->assertFalse(ExitTypes::expectsNotice(1));
        $this->assertTrue(ExitTypes::requiresDocuments(1));
        $this->assertSame('Retirement (age 60)', ExitTypes::byKey()['retired']);
    }

    public function test_the_order_decides_where_a_way_appears(): void
    {
        $way = ExitTypes::ways()->create(['name' => 'Early release', 'sort_order' => 0]);   // 0 is before the built-in 1 to 11

        $this->assertSame($way->id, array_key_first(ExitTypes::options()));

        // The same number as a built-in way (5, Redundancy): the older one stays first, so it comes straight after it
        ExitTypes::ways()->update($way, ['name' => 'Early release', 'sort_order' => 5, 'is_active' => '1']);
        $this->assertSame(5, array_search($way->id, array_keys(ExitTypes::options()), true), 'after the built-in ways numbered 1 to 5');

        ExitTypes::ways()->update($way, ['name' => 'Early release', 'sort_order' => 9999, 'is_active' => '1']);
        $this->assertSame($way->id, array_key_last(ExitTypes::options()));
        // Leaving the order empty on an edit keeps it
        ExitTypes::ways()->update($way->refresh(), ['name' => 'Early release', 'sort_order' => '', 'is_active' => '1']);
        $this->assertSame(9999, $way->refresh()->sort_order);
    }

    // ── switching off and deleting ────────────────────────────────────────

    public function test_a_way_that_is_switched_off_cannot_start_an_exit_but_old_records_keep_it(): void
    {
        $old = $this->exits()->start($this->details(['way' => ExitTypes::RETIREMENT]), [], 1060);

        ExitTypes::ways()->update(ExitWay::find(ExitTypes::RETIREMENT), ['name' => 'Retirement', 'expects_notice' => '1', 'is_active' => '0']);

        $this->assertArrayNotHasKey(ExitTypes::RETIREMENT, ExitTypes::options());
        $this->assertArrayHasKey(ExitTypes::RETIREMENT, ExitTypes::allOptions());
        $this->assertTrue(ExitTypes::exists(ExitTypes::RETIREMENT));
        $this->assertFalse(ExitTypes::isSelectable(ExitTypes::RETIREMENT));
        $this->assertSame('Retirement', ExitTypes::label($old->termination_reason_id), 'the old exit still shows its way');

        $errors = $this->refusal(fn () => $this->exits()->start($this->details(['way' => ExitTypes::RETIREMENT, 'staff_id' => 11]), [], 1060));
        $this->assertSame(['Retirement is switched off. Choose another way of leaving.'], $errors['way']);

        // The exit that already has it can still be saved, with the same way
        $this->exits()->updateDetails($old, ['way' => ExitTypes::RETIREMENT, 'notice_date' => '2026-11-05', 'last_working_day' => '2026-12-06', 'reason' => 'Retiring after many years'], [], 1060);
        $this->assertSame('2026-12-06', $old->refresh()->last_working_day->toDateString());
        // ...but cannot be changed to another switched-off way
        ExitTypes::ways()->update(ExitWay::find(ExitTypes::OTHER), ['name' => 'Other', 'is_active' => '0']);
        $this->assertArrayHasKey('way', $this->refusal(fn () => $this->exits()->updateDetails($old->refresh(), ['way' => ExitTypes::OTHER, 'notice_date' => null, 'last_working_day' => '2026-12-06', 'reason' => 'Another reason'], [], 1060)));
    }

    public function test_the_two_ways_other_pages_use_cannot_be_switched_off(): void
    {
        foreach ([ExitTypes::TERMINATION, ExitTypes::PROBATION] as $id) {
            $way = ExitWay::find($id);
            $errors = $this->refusal(fn () => ExitTypes::ways()->update($way, ['name' => $way->name, 'is_active' => '0']));
            $this->assertArrayHasKey('is_active', $errors);
            $this->assertTrue(ExitTypes::isSelectable($id));
        }
    }

    public function test_only_a_way_hr_added_and_nobody_has_used_can_be_deleted(): void
    {
        $this->assertArrayHasKey('way', $this->refusal(fn () => ExitTypes::ways()->delete(ExitWay::find(ExitTypes::OTHER))), 'built in');

        $used = ExitTypes::ways()->create(['name' => 'Used once']);
        $this->exits()->start($this->details(['way' => $used->id, 'notice_date' => null]), [], 1060);
        $this->assertArrayHasKey('way', $this->refusal(fn () => ExitTypes::ways()->delete($used)), 'an exit was made with it');
        $this->assertTrue(ExitWay::whereKey($used->id)->exists());

        $unused = ExitTypes::ways()->create(['name' => 'Never used']);
        ExitTypes::ways()->delete($unused);
        $this->assertFalse(ExitWay::whereKey($unused->id)->exists());
        $this->assertArrayNotHasKey($unused->id, ExitTypes::allOptions());
    }

    public function test_without_the_table_the_built_in_ways_are_used_and_no_document_is_compulsory(): void
    {
        Schema::drop('hr_exit_ways');
        ExitTypes::ways()->flush();

        $this->assertSame(array_column(ExitTypes::BUILT_IN, 1), array_values(ExitTypes::options()));
        $this->assertSame([], ExitTypes::withDocuments());
        $this->assertTrue(ExitTypes::isSelectable(ExitTypes::RESIGNATION));
        $this->exits()->start($this->details(), [], 1060);   // a resignation without documents, as before the migration
    }

    // ── supporting documents ──────────────────────────────────────────────

    public function test_a_resignation_cannot_be_started_without_a_supporting_document(): void
    {
        $errors = $this->refusal(fn () => $this->exits()->start($this->details(), [], 1060));

        $this->assertStringContainsString('Resignation needs at least one supporting document', $errors['documents'][0]);
        $this->assertSame(0, EmployeeTermination::count(), 'nothing was saved');
    }

    public function test_a_resignation_starts_with_its_letter_and_the_document_is_kept(): void
    {
        $exit = $this->exits()->start($this->details(), [$this->letter()], 1060);

        $this->assertSame(1, EmployeeTerminationDocumentTracker::where('parent_id', $exit->id)->count());
        $this->assertSame('YES', $exit->documents);
    }

    public function test_a_way_without_the_rule_starts_without_documents(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::SUMMARY_DISMISSAL, 'notice_date' => null]), [], 1060);

        $this->assertSame('NO', $exit->documents);
    }

    public function test_changing_an_exit_to_a_way_that_needs_documents_needs_one(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::SUMMARY_DISMISSAL, 'notice_date' => null]), [], 1060);

        $errors = $this->refusal(fn () => $this->exits()->updateDetails($exit, $this->details(['way' => ExitTypes::RESIGNATION]), [], 1060));
        $this->assertArrayHasKey('documents', $errors);
        $this->assertSame((string) ExitTypes::SUMMARY_DISMISSAL, (string) $exit->refresh()->termination_reason_id, 'unchanged');

        $this->exits()->updateDetails($exit, $this->details(['way' => ExitTypes::RESIGNATION]), [$this->letter()], 1060);
        $this->assertSame((string) ExitTypes::RESIGNATION, (string) $exit->refresh()->termination_reason_id);
    }

    public function test_an_exit_that_already_has_its_document_can_be_changed_without_uploading_another(): void
    {
        $exit = $this->exits()->start($this->details(), [$this->letter()], 1060);

        $this->exits()->updateDetails($exit, $this->details(['last_working_day' => '2026-12-08']), [], 1060);

        $this->assertSame('2026-12-08', $exit->refresh()->last_working_day->toDateString());
    }

    public function test_a_past_resignation_needs_its_document_too(): void
    {
        DB::table('sys_staff')->where('id', 11)->update(['current_status_id' => 3, 'exit_date' => '2026-04-30', 'exit_date_estimated' => true]);
        $input = $this->details(['staff_id' => 11, 'notice_date' => null, 'last_working_day' => '2026-04-15']);

        $this->assertArrayHasKey('documents', $this->refusal(fn () => $this->exits()->recordPast($input, [], 1060)));

        $exit = $this->exits()->recordPast($input, [$this->letter()], 1060);
        $this->assertTrue($exit->isCompleted());
    }

    public function test_hr_can_make_another_way_need_documents_and_can_turn_it_off_for_resignation(): void
    {
        ExitTypes::ways()->update(ExitWay::find(ExitTypes::SUMMARY_DISMISSAL), ['name' => 'Summary dismissal', 'requires_documents' => '1', 'is_active' => '1']);
        $this->assertArrayHasKey('documents', $this->refusal(fn () => $this->exits()->start($this->details(['way' => ExitTypes::SUMMARY_DISMISSAL, 'notice_date' => null]), [], 1060)));

        ExitTypes::ways()->update(ExitWay::find(ExitTypes::RESIGNATION), ['name' => 'Resignation', 'expects_notice' => '1', 'requires_documents' => '0', 'is_active' => '1']);
        $exit = $this->exits()->start($this->details(), [], 1060);
        $this->assertSame('NO', $exit->documents);
    }

    public function test_an_open_resignation_without_a_document_cannot_be_completed_until_one_is_added(): void
    {
        // An exit made before the rule existed: a resignation with nothing attached
        ExitTypes::ways()->update(ExitWay::find(ExitTypes::RESIGNATION), ['name' => 'Resignation', 'expects_notice' => '1', 'requires_documents' => '0', 'is_active' => '1']);
        $exit = $this->exits()->start($this->details(), [], 1060);
        ExitTypes::ways()->update(ExitWay::find(ExitTypes::RESIGNATION), ['name' => 'Resignation', 'expects_notice' => '1', 'requires_documents' => '1', 'is_active' => '1']);

        $state = $this->exits()->state($exit->refresh());

        $this->assertFalse($state['checks']['documents']['ok']);
        $this->assertFalse($state['can_complete']);
        $this->assertSame(StaffExits::STAGE_DETAILS, $state['stage']);
        $this->assertStringContainsString('needs at least one supporting document', $state['checks']['documents']['detail']);

        EmployeeTerminationDocumentTracker::create(['parent_id' => $exit->id, 'documents' => 'letter.pdf', 'params' => 'termination_documents/letter.pdf']);
        $after = $this->exits()->state($exit->refresh());
        $this->assertTrue($after['checks']['documents']['ok']);
        $this->assertNotSame(StaffExits::STAGE_DETAILS, $after['stage']);
    }

    public function test_a_way_that_does_not_need_documents_adds_no_document_check(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::SUMMARY_DISMISSAL, 'notice_date' => null]), [], 1060);

        $this->assertArrayNotHasKey('documents', $this->exits()->state($exit)['checks']);
    }

    public function test_the_last_document_of_a_resignation_cannot_be_removed(): void
    {
        $exit = $this->exits()->start($this->details(), [$this->letter('one.pdf')], 1060);
        $only = EmployeeTerminationDocumentTracker::where('parent_id', $exit->id)->firstOrFail();

        $this->actingAs($this->hr())->deleteJson(url('/ajax/hr/employee/termination/document/'.$only->id.'/delete'))
            ->assertStatus(422)->assertJsonPath('error', 'Resignation needs at least one supporting document. Add another before removing this one.');
        $this->assertTrue(EmployeeTerminationDocumentTracker::whereKey($only->id)->exists());

        EmployeeTerminationDocumentTracker::create(['parent_id' => $exit->id, 'documents' => 'two.pdf', 'params' => 'termination_documents/two.pdf']);
        $this->actingAs($this->hr())->deleteJson(url('/ajax/hr/employee/termination/document/'.$only->id.'/delete'))->assertOk();
        $this->assertSame(1, EmployeeTerminationDocumentTracker::where('parent_id', $exit->id)->count());
    }

    // ── the start form ────────────────────────────────────────────────────

    public function test_the_start_form_marks_documents_required_for_the_ways_that_need_them(): void
    {
        $page = $this->actingAs($this->hr())->get(route('employee.termination.create'))->assertOk();

        $page->assertSee('id="documentsRequired"', false)->assertSee('id="documentsNote"', false)->assertSee('const withDocuments = [2];', false);
        $this->assertStringContainsString('Resignation', $page->getContent());

        ExitTypes::ways()->create(['name' => 'Dismissal for absence', 'requires_documents' => '1']);
        $this->actingAs($this->hr())->get(route('employee.termination.create'))->assertSee('Dismissal for absence')->assertSee('const withDocuments = [2,12];', false);
    }

    public function test_a_resignation_posted_from_the_form_without_a_document_shows_the_message(): void
    {
        $response = $this->actingAs($this->hr())->from(route('employee.termination.create'))->post(route('employee.termination.store'), $this->details());

        $response->assertRedirect(route('employee.termination.create'))->assertSessionHasErrors('documents');
        $this->assertSame(0, EmployeeTermination::count());

        $ok = $this->actingAs($this->hr())->post(route('employee.termination.store'), $this->details() + ['documents' => [$this->letter()]]);
        $ok->assertSessionHasNoErrors();
        $this->assertSame(1, EmployeeTermination::count());
    }

    public function test_the_edit_form_offers_the_way_the_exit_has_even_if_it_is_switched_off(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::RETIREMENT]), [], 1060);
        ExitTypes::ways()->update(ExitWay::find(ExitTypes::RETIREMENT), ['name' => 'Retirement', 'expects_notice' => '1', 'is_active' => '0']);

        $this->actingAs($this->hr())->get(route('employee.termination.edit', $exit->id))->assertOk()->assertSee('Retirement (switched off)');
        $this->actingAs($this->hr())->get(route('employee.termination.create'))->assertOk()->assertDontSee('Retirement (switched off)')->assertDontSee('>Retirement<', false);
    }

    // ── the settings page ─────────────────────────────────────────────────

    public function test_the_hr_manager_and_a_director_open_the_ways_of_leaving_and_nobody_else(): void
    {
        $this->actingAs($this->hr())->get(route('employee.termination.ways'))->assertOk()
            ->assertSee('Ways of leaving')->assertSee('Resignation')->assertSee('Compulsory')->assertSee('Built in')->assertSee('Probation not confirmed');
        $this->actingAs($this->person(self::EVERYTHING, 1080))->get(route('employee.termination.ways'))->assertOk();

        // The accountant has the exit permission here but is not HR policy-maker
        $this->actingAs($this->person(self::EVERYTHING, 1070))->get(route('employee.termination.ways'))->assertForbidden();
        $this->actingAs($this->person(self::EVERYTHING, 1070))->post(route('employee.termination.ways.store'), ['name' => 'Sneaky'])->assertForbidden();
        $this->assertSame(0, ExitWay::where('name', 'Sneaky')->count());

        // Without the exit permission the page is not opened either
        $this->actingAs($this->person([], 1060))->get(route('employee.termination.ways'))->assertRedirect('/dashboard');
    }

    public function test_the_exits_list_has_the_button_only_for_those_who_may_use_it(): void
    {
        $this->actingAs($this->hr())->get(route('employee.termination.index'))->assertOk()->assertSee('id="waysOfLeaving"', false);
        $this->actingAs($this->person(self::EVERYTHING, 1070))->get(route('employee.termination.index'))->assertOk()->assertDontSee('id="waysOfLeaving"', false);
    }

    public function test_hr_adds_edits_and_deletes_a_way_from_the_page(): void
    {
        $this->actingAs($this->hr())->post(route('employee.termination.ways.store'), [
            'name' => 'Dismissal for absence', 'hint' => 'Absent without leave.', 'expects_notice' => '0', 'requires_documents' => '1', 'is_active' => '1', 'sort_order' => '',
        ])->assertRedirect(route('employee.termination.ways'))->assertSessionHas('success');
        $way = ExitWay::where('name', 'Dismissal for absence')->firstOrFail();
        $this->assertTrue($way->requires_documents);
        $this->assertFalse($way->expects_notice);
        $this->assertSame(12, $way->id);

        $this->actingAs($this->hr())->post(route('employee.termination.ways.update', $way->id), [
            'name' => 'Dismissal for absence (AWOL)', 'hint' => '', 'expects_notice' => '1', 'requires_documents' => '0', 'is_active' => '0', 'sort_order' => '5',
        ])->assertRedirect(route('employee.termination.ways'))->assertSessionHas('success');
        $way->refresh();
        $this->assertSame('Dismissal for absence (AWOL)', $way->name);
        $this->assertNull($way->hint);
        $this->assertTrue($way->expects_notice);
        $this->assertFalse($way->requires_documents);
        $this->assertFalse($way->is_active);
        $this->assertSame(5, $way->sort_order);

        $this->actingAs($this->hr())->delete(route('employee.termination.ways.destroy', $way->id))->assertRedirect(route('employee.termination.ways'))->assertSessionHas('success');
        $this->assertFalse(ExitWay::whereKey($way->id)->exists());
    }

    public function test_a_refused_save_returns_to_the_page_with_the_message_and_what_was_typed(): void
    {
        $response = $this->actingAs($this->hr())->from(route('employee.termination.ways'))->post(route('employee.termination.ways.store'), ['name' => 'Resignation', 'hint' => 'Typed hint', 'requires_documents' => '1']);

        $response->assertRedirect(route('employee.termination.ways'))->assertSessionHasErrors('name');
        $this->assertSame(11, ExitWay::count());
        $this->assertSame('Typed hint', session()->getOldInput('hint'));
        $this->assertSame('add', session()->getOldInput('form_mode'));

        $this->actingAs($this->hr())->followingRedirects()->post(route('employee.termination.ways.store'), ['name' => 'Resignation', 'hint' => 'Typed hint'])
            ->assertSee('There is already a way of leaving called Resignation.');
    }

    public function test_the_page_refuses_to_delete_or_switch_off_what_it_must_not_and_says_why(): void
    {
        $this->actingAs($this->hr())->delete(route('employee.termination.ways.destroy', ExitTypes::OTHER))->assertRedirect(route('employee.termination.ways'))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'built-in'));
        $this->assertTrue(ExitWay::whereKey(ExitTypes::OTHER)->exists());

        $this->actingAs($this->hr())->post(route('employee.termination.ways.update', ExitTypes::TERMINATION), ['name' => 'Termination', 'expects_notice' => '1', 'is_active' => '0'])
            ->assertSessionHasErrors('is_active');
        $this->assertTrue(ExitWay::find(ExitTypes::TERMINATION)->is_active);
    }

    public function test_a_built_in_way_gets_no_delete_button_and_a_used_custom_one_neither(): void
    {
        $used = ExitTypes::ways()->create(['name' => 'Used once']);
        $this->exits()->start($this->details(['way' => $used->id, 'notice_date' => null]), [], 1060);
        $free = ExitTypes::ways()->create(['name' => 'Never used']);

        $page = $this->actingAs($this->hr())->get(route('employee.termination.ways'))->assertOk()->getContent();

        $this->assertStringContainsString(route('employee.termination.ways.destroy', $free->id), $page);
        $this->assertStringNotContainsString(route('employee.termination.ways.destroy', $used->id), $page);
        $this->assertStringNotContainsString(route('employee.termination.ways.destroy', ExitTypes::OTHER), $page);
        $this->assertStringContainsString('1 exit', $page);
    }

    public function test_the_ways_address_is_not_mistaken_for_an_exit_number(): void
    {
        // POST /hr/employee/termination/ways is the add form, not "update exit ways"
        $this->actingAs($this->hr())->post('/hr/employee/termination/ways', ['name' => 'By address'])->assertRedirect(route('employee.termination.ways'));
        $this->assertTrue(ExitWay::where('name', 'By address')->exists());
    }

    public function test_the_separations_report_and_filters_know_a_new_way(): void
    {
        $way = ExitTypes::ways()->create(['name' => 'Dismissal for absence']);
        $this->exits()->start($this->details(['way' => $way->id, 'notice_date' => null]), [], 1060);

        $rows = $this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list'))->assertOk()->json('records');

        $this->assertSame('Dismissal for absence', $rows[0]['way']);
        $this->actingAs($this->hr())->get(route('employee.termination.index'))->assertOk()->assertSee('Dismissal for absence');
        $this->assertCount(1, $this->actingAs($this->hr())->getJson(route('ajax.employee.termination.list', ['way' => $way->id]))->json('records'));
    }

    public function test_the_list_is_read_once_per_request_and_refreshed_when_it_changes(): void
    {
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            if (str_contains($query->sql, 'hr_exit_ways') && str_starts_with(strtolower($query->sql), 'select')) {
                $reads++;
            }
        });

        ExitTypes::ways()->flush();
        ExitTypes::options();
        $afterFirst = $reads;
        $this->assertGreaterThan(0, $afterFirst);
        ExitTypes::label(2);
        ExitTypes::expectsNotice(2);
        ExitTypes::byKey();
        ExitTypes::withDocuments();
        $this->assertSame($afterFirst, $reads, 'the first read serves every later call');

        ExitTypes::ways()->create(['name' => 'Another way']);
        $this->assertContains('Another way', ExitTypes::options());
    }
}
