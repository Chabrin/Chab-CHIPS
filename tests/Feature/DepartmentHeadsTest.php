<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\Department;
use App\Models\User;
use App\Services\Discipline\DepartmentHeads;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * HR Settings > Departments: HR picks the head of each department and an alternate. A disciplinary case about someone in the department goes
 * to the head first, so the head has to be someone still employed in that department; with none, the case goes to HR.
 *
 * Departments: 1 Property Management, 2 Finance. Staff: 10 Alice and 11 Brian work in Property Management, 12 Carol was in it but has been
 * terminated, 14 Eve is inactive, 13 Dan works in Finance.
 */
class DepartmentHeadsTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher();
        $this->usePlainLayout(true);
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);

        Schema::create('sys_set_departments', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->string('department_name');
        });
        (require database_path('migrations/2026_12_29_120000_add_head_and_alternate_to_departments.php'))->up();
        Schema::create('sys_set_staff_positions', function (Blueprint $t) {
            $t->id();
            $t->string('position_name')->nullable();
        });
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            $t->string('full_names')->nullable();
            $t->integer('department_id')->nullable();
            $t->integer('position_id')->nullable();
            $t->integer('current_status_id')->nullable();
        });

        DB::table('sys_set_departments')->insert([['id' => 1, 'department_name' => 'Property Management'], ['id' => 2, 'department_name' => 'Finance']]);
        DB::table('sys_set_staff_positions')->insert(['id' => 1, 'position_name' => 'Zone Manager']);
        DB::table('sys_staff')->insert([
            ['id' => 10, 'full_names' => 'Alice', 'department_id' => 1, 'position_id' => 1, 'current_status_id' => 1],
            ['id' => 11, 'full_names' => 'Brian', 'department_id' => 1, 'position_id' => null, 'current_status_id' => 1],
            ['id' => 12, 'full_names' => 'Carol', 'department_id' => 1, 'position_id' => null, 'current_status_id' => 3],
            ['id' => 13, 'full_names' => 'Dan', 'department_id' => 2, 'position_id' => null, 'current_status_id' => 1],
            ['id' => 14, 'full_names' => 'Eve', 'department_id' => 1, 'position_id' => null, 'current_status_id' => 2],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function person(array $permissions): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $has = fn ($permission) => in_array($permission, $permissions, true);
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has);
        $user->forceFill(['id' => 1060, 'name' => 'HR Person']);

        return $user;
    }

    private function hr(): User
    {
        return $this->person(['read_departments', 'create_departments', 'update_departments', 'delete_departments']);
    }

    private function heads(int $head = null, int $alternate = null, int $department = 1): void
    {
        DB::table('sys_set_departments')->where('id', $department)->update(['head_staff_id' => $head, 'alternate_staff_id' => $alternate]);
    }

    private function saved(int $department = 1): array
    {
        $row = DB::table('sys_set_departments')->where('id', $department)->first();

        return [$row->head_staff_id, $row->alternate_staff_id];
    }

    private function listed(User $user): array
    {
        $rows = $this->actingAs($user)->getJson('/ajax/hr/department/list')->assertOk()->json('departments');

        return collect($rows)->keyBy('id')->all();
    }

    public function test_the_list_names_the_head_and_says_which_departments_have_none(): void
    {
        $this->heads(10, 11);

        $rows = $this->listed($this->hr());

        $this->assertSame('Alice', $rows[1]['head_name']);
        $this->assertSame('Brian', $rows[1]['alternate_name']);
        $this->assertNull($rows[1]['head_problem']);
        $this->assertNull($rows[2]['head_name']);
        $this->assertSame('No head selected', $rows[2]['head_problem']);
    }

    public function test_only_employed_staff_of_the_department_are_offered_and_only_to_people_who_can_choose(): void
    {
        $offered = $this->listed($this->hr())[1]['staff_options'];

        $this->assertSame(['Alice', 'Brian'], array_column($offered, 'name'), 'not Carol (terminated), Eve (inactive) or Dan (another department)');
        $this->assertSame('Zone Manager', $offered[0]['position']);
        $this->assertSame(['Dan'], array_column($this->listed($this->hr())[2]['staff_options'], 'name'));

        $reader = $this->listed($this->person(['read_departments']));
        $this->assertSame([], $reader[1]['staff_options']);
    }

    public function test_hr_chooses_a_head_and_an_alternate(): void
    {
        $this->actingAs($this->hr())->postJson('/ajax/hr/department/1', ['department_name' => 'Property Management', 'head_staff_id' => 10, 'alternate_staff_id' => 11])
            ->assertOk()->assertJson(['success' => true]);

        $this->assertSame([10, 11], $this->saved());
    }

    public function test_a_head_has_to_be_employed_in_that_department(): void
    {
        $cases = [
            'another department' => [['head_staff_id' => 13], 'head_staff_id', 'Dan is not an active member of Property Management'],
            'terminated' => [['head_staff_id' => 12], 'head_staff_id', 'Carol is not an active member'],
            'inactive' => [['head_staff_id' => 10, 'alternate_staff_id' => 14], 'alternate_staff_id', 'Eve is not an active member'],
            'same person twice' => [['head_staff_id' => 10, 'alternate_staff_id' => 10], 'alternate_staff_id', 'two different people'],
            'an alternate with no head' => [['head_staff_id' => null, 'alternate_staff_id' => 11], 'head_staff_id', 'Choose a head of department before choosing an alternate'],
        ];

        foreach ($cases as $label => [$input, $field, $message]) {
            $response = $this->actingAs($this->hr())->postJson('/ajax/hr/department/1', ['department_name' => 'Property Management'] + $input);

            $response->assertStatus(422);
            $this->assertStringContainsString($message, $response->json("errors.$field.0"), $label);
            $this->assertSame([null, null], $this->saved(), "$label: nothing was saved");
        }
    }

    public function test_choosing_a_head_needs_permission_to_update_departments(): void
    {
        $this->actingAs($this->person(['read_departments']))
            ->postJson('/ajax/hr/department/1', ['department_name' => 'Property Management', 'head_staff_id' => 10])
            ->assertStatus(403);

        $this->assertSame([null, null], $this->saved());
    }

    public function test_saving_only_the_name_leaves_the_head_alone(): void
    {
        $this->heads(10, 11);

        $this->actingAs($this->hr())->postJson('/ajax/hr/department/1', ['department_name' => 'Property Management and Zones'])->assertOk();

        $this->assertSame([10, 11], $this->saved());
        $this->assertSame('Property Management and Zones', DB::table('sys_set_departments')->where('id', 1)->value('department_name'));
    }

    public function test_sending_nothing_clears_the_head_and_the_alternate(): void
    {
        $this->heads(10, 11);

        $this->actingAs($this->hr())->postJson('/ajax/hr/department/1', ['department_name' => 'Property Management', 'head_staff_id' => null, 'alternate_staff_id' => null])->assertOk();

        $this->assertSame([null, null], $this->saved());
    }

    public function test_a_head_who_has_left_or_moved_counts_as_no_head(): void
    {
        $service = app(DepartmentHeads::class);

        $this->heads(12, 11);   // Carol was terminated
        $this->assertNull($service->headOf(Department::find(1)));
        $this->assertSame('Brian', $service->alternateOf(Department::find(1))->full_names, 'the alternate still holds');
        $this->assertSame('The head is no longer an active member of this department', $this->listed($this->hr())[1]['head_problem']);

        $this->heads(13);       // Dan works in Finance, not here
        $this->assertNull($service->headOf(Department::find(1)));

        $this->heads(10);
        $this->assertSame('Alice', $service->headOf(Department::find(1))->full_names);
        $this->assertNull($service->problem(Department::find(1)));
    }

    public function test_the_page_has_the_head_and_alternate_fields_and_the_warning(): void
    {
        $this->actingAs($this->hr())->get('/hrsettings/departments')->assertOk()
            ->assertSee('Head of department')
            ->assertSee('id="head_staff_id"', false)
            ->assertSee('id="alternate_staff_id"', false)
            ->assertSee('id="noHeadAlert"', false);
    }
}
