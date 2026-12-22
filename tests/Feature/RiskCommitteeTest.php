<?php

namespace Tests\Feature;

use App\Models\RiskCommitteeMember;
use App\Models\User;
use App\Services\Risk\RiskCommittee;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRiskTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Risk Committee: the people a Critical risk is escalated to. HR or the Directors choose them, the list can be started from the Performance
 * Review committee (a copy, so the two stay separate), and a member with no working login is shown as someone the bell cannot reach.
 */
class RiskCommitteeTest extends TestCase
{
    use BuildsRiskTables;
    use RendersPagesWithPlainLayout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        \Illuminate\Support\Facades\File::put($this->plainLayoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('scripts')");
        $this->buildRiskTables(true);
        (require database_path('migrations/2026_12_15_100000_create_risk_committee_members_table.php'))->up();
        Schema::create('performance_committee_members', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->unique();
            $t->unsignedBigInteger('added_by')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_12_15_120000_add_secretary_and_amendments_to_risk_committee_tables.php'))->up();
        // Which roles may open the Risk pages: the HR Manager (role 1) and the Directors (role 2), not the Accountant (role 3)
        Schema::create('cb_permissions', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_permission_role', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('role_id'); });
        DB::table('cb_permissions')->insert(['id' => 1, 'name' => 'read_risk_compliance']);
        DB::table('cb_permission_role')->insert([['permission_id' => 1, 'role_id' => 1], ['permission_id' => 1, 'role_id' => 2]]);
        $this->clock('2026-12-15 09:00:00');
        $this->fakePerformanceFigures([]);

        $this->addStaff(['id' => 1, 'full_names' => 'ALICE A', 'staff_number' => '001', 'position_id' => 5]);
        $this->addStaff(['id' => 2, 'full_names' => 'BOB B', 'staff_number' => '002']);
        $this->addStaff(['id' => 3, 'full_names' => 'CAROL LEFT', 'staff_number' => '003', 'current_status_id' => 3]);
        $this->addStaff(['id' => 4, 'full_names' => 'DAN D', 'staff_number' => '004']);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function committee(): RiskCommittee
    {
        return app(RiskCommittee::class);
    }

    private function actingWith(array $permissions): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = 101;
        $user->staff_id = 9999; // not on the committee, so never the secretary
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    // ── choosing the members ────────────────────────────────────────────

    public function test_a_member_is_added_once_and_only_while_employed(): void
    {
        $this->committee()->add(1, 101);

        $this->assertSame(['ALICE A'], $this->committee()->names());
        $this->assertSame(101, (int) RiskCommitteeMember::first()->added_by);

        foreach ([[1, 'already on the Risk Committee'], [3, 'still employed'], [99, 'still employed']] as [$staffId, $words]) {
            try {
                $this->committee()->add($staffId, 101);
                $this->fail("staff {$staffId} should be refused");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($words, $e->errors()['staff_id'][0]);
            }
        }
        $this->assertSame(1, RiskCommitteeMember::count());
    }

    public function test_candidates_are_the_employed_staff_who_are_not_on_the_committee_yet(): void
    {
        $this->committee()->add(1, 101);

        $this->assertSame([2, 4], $this->committee()->candidates()->pluck('id')->map(fn ($id) => (int) $id)->all(), 'not Alice (a member) and not Carol (left)');
    }

    public function test_a_member_is_taken_off_and_taking_off_someone_already_gone_is_quiet(): void
    {
        $member = $this->committee()->add(2, 101);

        $this->assertSame('BOB B', $this->committee()->remove($member->id));
        $this->assertSame([], $this->committee()->names());
        $this->assertNull($this->committee()->remove($member->id));
    }

    // ── copying the Performance Review committee ────────────────────────

    public function test_the_performance_review_committee_can_be_copied_and_then_the_two_lists_stay_apart(): void
    {
        foreach ([1, 2, 3] as $staffId) {
            DB::table('performance_committee_members')->insert(['staff_id' => $staffId]);
        }
        $this->committee()->add(1, 101);
        $this->assertSame(3, $this->committee()->performanceReviewCount());

        $added = $this->committee()->copyFromPerformanceReview(101);

        $this->assertSame(1, $added, 'Bob is copied; Alice is already here and Carol has left');
        $this->assertEqualsCanonicalizing(['ALICE A', 'BOB B'], $this->committee()->names());
        $this->assertSame(0, $this->committee()->copyFromPerformanceReview(101), 'copying again adds nothing');

        // A copy, not a link
        DB::table('performance_committee_members')->insert(['staff_id' => 4]);
        $this->committee()->remove(RiskCommitteeMember::where('staff_id', 2)->value('id'));
        $this->assertSame(['ALICE A'], $this->committee()->names());
        $this->assertSame(4, $this->committee()->performanceReviewCount(), 'the Performance Review committee is untouched');
    }

    public function test_copying_with_no_performance_review_committee_table_adds_nothing(): void
    {
        Schema::drop('performance_committee_members');

        $this->assertSame(0, $this->committee()->copyFromPerformanceReview(101));
        $this->assertSame(0, $this->committee()->performanceReviewCount());
    }

    // ── who can be told ─────────────────────────────────────────────────

    public function test_a_member_without_a_working_login_is_flagged_and_is_not_told(): void
    {
        DB::table('josya_users')->insert(['id' => 140, 'name' => 'Alice login', 'staff_id' => 1, 'block' => 0]);
        DB::table('josya_users')->insert(['id' => 141, 'name' => 'Bob blocked login', 'staff_id' => 2, 'block' => 1]);
        foreach ([1, 2, 4] as $staffId) {
            $this->committee()->add($staffId, 101);
        }

        $members = $this->committee()->members()->keyBy('name');

        $this->assertTrue($members['ALICE A']['reachable']);
        $this->assertFalse($members['BOB B']['reachable'], 'a blocked login cannot be told');
        $this->assertFalse($members['DAN D']['reachable'], 'no login at all');
        $this->assertSame([140], $this->committee()->users()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_login_linked_through_the_staff_link_table_counts_too(): void
    {
        DB::table('josya_users')->insert(['id' => 150, 'name' => 'Linked login']);
        DB::table('sys_user_staff_links')->insert(['user_id' => 150, 'staff_id' => 4]);
        $this->committee()->add(4, 101);

        $this->assertTrue($this->committee()->members()->first()['reachable']);
        $this->assertSame([150], $this->committee()->users()->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_before_the_table_exists_the_committee_is_simply_empty(): void
    {
        Schema::drop('risk_committee_members');

        $this->assertFalse($this->committee()->tableExists());
        $this->assertSame([], $this->committee()->names());
        $this->assertCount(0, $this->committee()->users());
    }

    // ── the secretary: the one who writes down decisions ────────────────

    public function test_the_hr_manager_becomes_the_secretary_by_default_and_a_later_member_does_not_take_it(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);

        $this->committee()->add(2, 101);
        $this->assertNull($this->committee()->secretary(), 'Bob has no login and is not the HR Manager');

        $this->committee()->add(1, 101);
        $this->committee()->add(4, 101);

        $this->assertSame('ALICE A', $this->committee()->secretary()->staff->full_names);
        $this->assertSame(1, RiskCommitteeMember::where('is_secretary', true)->count());
    }

    public function test_copying_the_performance_review_committee_also_picks_the_hr_manager(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);
        DB::table('performance_committee_members')->insert([['staff_id' => 2], ['staff_id' => 1]]);

        $this->committee()->copyFromPerformanceReview(101);

        $this->assertSame('ALICE A', $this->committee()->secretary()->staff->full_names);
    }

    public function test_there_is_only_one_secretary_at_a_time(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);
        DB::table('josya_users')->where('id', 102)->update(['staff_id' => 2]);
        $alice = $this->committee()->add(1, 101);
        $bob = $this->committee()->add(2, 101);
        $this->assertTrue($alice->fresh()->is_secretary, 'the HR Manager by default');

        $this->committee()->setSecretary($bob->id);

        $this->assertSame(['BOB B'], RiskCommitteeMember::where('is_secretary', true)->with('staff')->get()->pluck('staff.full_names')->all());
    }

    public function test_a_member_without_a_login_or_without_access_to_the_risk_pages_cannot_be_the_secretary(): void
    {
        DB::table('josya_users')->where('id', 105)->update(['staff_id' => 4]); // the Accountant: a login, but no Risk access
        $noLogin = $this->committee()->add(2, 101);
        $noAccess = $this->committee()->add(4, 101);

        foreach ([[$noLogin, 'no working login'], [$noAccess, 'cannot open the Risk and Compliance pages']] as [$member, $words]) {
            try {
                $this->committee()->setSecretary($member->id);
                $this->fail('should be refused');
            } catch (ValidationException $e) {
                $this->assertStringContainsString($words, $e->errors()['member'][0]);
            }
        }
        $this->assertSame(0, RiskCommitteeMember::where('is_secretary', true)->count());
        $rows = $this->committee()->members()->keyBy('name');
        $this->assertSame([false, false], [$rows['BOB B']['reachable'], $rows['BOB B']['can_open']]);
        $this->assertSame([true, false], [$rows['DAN D']['reachable'], $rows['DAN D']['can_open']]);
    }

    public function test_a_login_is_the_secretary_when_its_staff_member_is(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);
        $this->committee()->add(1, 101);
        $secretary = new User();
        $secretary->staff_id = 1;
        $other = new User();
        $other->staff_id = 2;

        $this->assertTrue($this->committee()->isSecretary($secretary));
        $this->assertFalse($this->committee()->isSecretary($other));
        $this->assertFalse($this->committee()->isSecretary(null));
    }

    public function test_the_page_shows_who_the_secretary_is_and_warns_when_there_is_none(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);
        DB::table('josya_users')->where('id', 102)->update(['staff_id' => 2]);
        $this->committee()->add(2, 101);
        $this->committee()->add(4, 101);
        $this->actingWith(['read_risk_compliance', 'update_risk_compliance']);

        $none = $this->get(route('risk.committee'))->assertOk()->getContent();
        $this->committee()->add(1, 101);
        $with = $this->get(route('risk.committee'))->assertOk()->getContent();

        $this->assertStringContainsString('id="noSecretary"', $none);
        $this->assertStringContainsString('Make one member the secretary', $none);
        $this->assertStringContainsString('Make secretary</button>', $none, 'Bob can be made secretary');
        $this->assertStringContainsString('Cannot be secretary', $none, 'Dan has no login');
        $this->assertStringNotContainsString('id="noSecretary"', $with);
        $this->assertStringContainsString('>Secretary</span>', $with);
        $this->assertSame(1, substr_count($with, '>Secretary</span>'));
        $this->assertStringContainsString('action="' . route('risk.committee.secretary', RiskCommitteeMember::where('staff_id', 2)->value('id')) . '"', $with);
    }

    public function test_the_secretary_is_chosen_through_the_page_and_only_by_someone_who_can_change(): void
    {
        DB::table('josya_users')->where('id', 101)->update(['staff_id' => 1]);
        DB::table('josya_users')->where('id', 102)->update(['staff_id' => 2]);
        $alice = $this->committee()->add(1, 101);
        $bob = $this->committee()->add(2, 101);
        $dan = $this->committee()->add(4, 101);

        $this->actingWith(['read_risk_compliance']);
        $this->post(route('risk.committee.secretary', $bob->id))->assertForbidden();

        $this->actingWith(['read_risk_compliance', 'update_risk_compliance']);
        $this->post(route('risk.committee.secretary', $bob->id))->assertRedirect(route('risk.committee'))->assertSessionHas('success');
        $this->assertSame([false, true], [$alice->fresh()->is_secretary, $bob->fresh()->is_secretary]);

        $this->post(route('risk.committee.secretary', $dan->id))->assertRedirect(route('risk.committee'))->assertSessionHas('error');
        $this->assertTrue($bob->fresh()->is_secretary, 'a refused choice changes nothing');
    }

    public function test_before_the_secretary_column_exists_nobody_is_the_secretary(): void
    {
        Schema::table('risk_committee_members', fn (Blueprint $t) => $t->dropColumn('is_secretary'));
        $user = new User();
        $user->staff_id = 1;

        $this->assertNull($this->committee()->secretary());
        $this->assertFalse($this->committee()->isSecretary($user));
        $this->assertCount(0, $this->committee()->members());
    }

    // ── the page ────────────────────────────────────────────────────────

    public function test_the_page_lists_the_members_the_candidates_and_the_copy_button_for_someone_who_can_change(): void
    {
        DB::table('josya_users')->insert(['id' => 140, 'name' => 'Alice login', 'staff_id' => 1, 'block' => 0]);
        $this->committee()->add(1, 101);
        $this->committee()->add(4, 101);
        DB::table('performance_committee_members')->insert([['staff_id' => 1], ['staff_id' => 2]]);
        $this->actingWith(['read_risk_compliance', 'update_risk_compliance']);

        $html = $this->get(route('risk.committee'))->assertOk()->getContent();

        $this->assertStringContainsString('ALICE A', $html);
        $this->assertStringContainsString('DAN D', $html);
        $this->assertStringContainsString('Will be told', $html);
        $this->assertStringContainsString('No working login', $html);
        $this->assertStringContainsString('id="copyForm"', $html);
        $this->assertStringContainsString('id="addMemberForm"', $html);
        $this->assertStringContainsString('BOB B', $html, 'a candidate who can be added');
    }

    public function test_someone_who_can_only_read_sees_the_committee_but_has_no_way_to_change_it(): void
    {
        $this->committee()->add(1, 101);
        $this->actingWith(['read_risk_compliance']);

        $html = $this->get(route('risk.committee'))->assertOk()->getContent();

        $this->assertStringContainsString('ALICE A', $html);
        $this->assertStringNotContainsString('id="copyForm"', $html);
        $this->assertStringNotContainsString('id="addMemberForm"', $html);
        $this->post(route('risk.committee.add'), ['staff_id' => 2])->assertForbidden();
        $this->post(route('risk.committee.copy'))->assertForbidden();
        $this->post(route('risk.committee.remove', RiskCommitteeMember::first()->id))->assertForbidden();
        $this->assertSame(1, RiskCommitteeMember::count());
    }

    public function test_without_the_read_permission_the_page_does_not_open(): void
    {
        $this->actingWith(['update_risk_compliance']);

        $this->get(route('risk.committee'))->assertForbidden();
    }

    public function test_adding_removing_and_copying_work_through_the_page(): void
    {
        DB::table('performance_committee_members')->insert([['staff_id' => 2], ['staff_id' => 4]]);
        $this->actingWith(['read_risk_compliance', 'update_risk_compliance']);

        $this->post(route('risk.committee.add'), ['staff_id' => 1])->assertRedirect(route('risk.committee'))->assertSessionHas('success');
        $this->post(route('risk.committee.copy'))->assertRedirect(route('risk.committee'))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing(['ALICE A', 'BOB B', 'DAN D'], $this->committee()->names());

        $this->post(route('risk.committee.remove', RiskCommitteeMember::where('staff_id', 2)->value('id')))->assertRedirect(route('risk.committee'))->assertSessionHas('success');
        $this->assertEqualsCanonicalizing(['ALICE A', 'DAN D'], $this->committee()->names());
        $this->post(route('risk.committee.add'), ['staff_id' => 3])->assertSessionHasErrors('staff_id');
    }
}
