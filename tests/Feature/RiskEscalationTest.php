<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\RiskCommitteeMember;
use App\Models\RiskEscalation;
use App\Models\User;
use App\Services\Risk\RiskEscalations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Concerns\BuildsRiskTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * Escalating a Critical risk to the Risk Committee from its card, and writing down the committee's decision.
 *
 * The company has two of six staff leaving in the year, so turnover is far past its red line (Critical) and tenure is Low.
 * Users: 101 the HR Manager (who presses the button and is the committee secretary, staff 4), 102 a Director, 140 a committee member with a login.
 * Only the secretary writes down the decision.
 */
class RiskEscalationTest extends TestCase
{
    use BuildsRiskTables;
    use RendersPagesWithPlainLayout;

    private const READ = ['read_risk_compliance'];
    private const EVERYTHING = ['read_risk_compliance', 'update_risk_compliance'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        File::put($this->plainLayoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('scripts')");
        $this->buildRiskTables(true);
        (require database_path('migrations/2026_12_15_100000_create_risk_committee_members_table.php'))->up();
        (require database_path('migrations/2026_12_15_110000_create_risk_escalations_table.php'))->up();
        (require database_path('migrations/2026_12_15_120000_add_secretary_and_amendments_to_risk_committee_tables.php'))->up();
        $this->clock('2026-11-25 09:00:00');
        config(['risk.team_minimum_headcount' => 1]);
        $this->fakePerformanceFigures([]);

        foreach ([[1, '2020-01-01'], [2, '2021-06-01'], [3, '2019-03-01'], [4, '2018-01-01']] as [$id, $hired]) {
            $this->addStaff(['id' => $id, 'full_names' => "STAFF {$id}", 'hire_date' => $hired, 'department_id' => 1]);
            $this->addContract($id, 80000);
        }
        $this->addStaff(['id' => 5, 'full_names' => 'LEFT ONE', 'hire_date' => '2020-01-01', 'current_status_id' => 3, 'department_id' => 1]);
        $this->addStaff(['id' => 6, 'full_names' => 'LEFT TWO', 'hire_date' => '2020-01-01', 'current_status_id' => 3, 'department_id' => 1]);
        DB::table('sys_staff')->where('id', 5)->update(['exit_date' => '2026-05-15']);
        DB::table('sys_staff')->where('id', 6)->update(['exit_date' => '2026-07-31']);

        DB::table('josya_users')->insert(['id' => 140, 'name' => 'Committee Member', 'staff_id' => 1, 'block' => 0]);
        RiskCommitteeMember::create(['staff_id' => 1]);
        RiskCommitteeMember::create(['staff_id' => 4, 'is_secretary' => true]);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        $this->removePlainLayout();
        parent::tearDown();
    }

    /** The staff member behind the login decides whether it is the secretary: staff 4 is, unless a test says otherwise. */
    private function actingWith(array $permissions, ?int $staffId = 4): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = 101;
        $user->name = 'Hannah HR';
        $user->staff_id = $staffId ?? 9999; // somebody who is not on the committee
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    private function escalate(string $metric = 'turnover', array $period = ['period' => 'ytd'])
    {
        return $this->post(route('risk.escalate'), ['metric' => $metric] + $period);
    }

    // ── escalating ──────────────────────────────────────────────────────

    public function test_escalating_keeps_the_risk_as_it_was_and_tells_the_committee_hr_and_the_directors_but_not_who_pressed_it(): void
    {
        $this->actingWith(self::EVERYTHING);

        $response = $this->escalate();

        $response->assertRedirect(route('risk.scorecard', ['period' => 'ytd']) . '#metric-turnover')->assertSessionHas('success');
        $row = RiskEscalation::firstOrFail();
        $this->assertSame(['turnover', 'Employee Turnover Rate', 'over 20%'], [$row->metric_key, $row->metric_name, $row->red_line]);
        $this->assertStringContainsString('%', $row->figure);
        $this->assertStringNotContainsString('(', $row->figure, 'the headline figure, not the long explanation');
        $this->assertStringContainsString('÷', $row->working);
        $this->assertNotEmpty($row->action);
        $this->assertSame([101, 'Hannah HR'], [(int) $row->escalated_by, $row->escalated_by_name]);
        $this->assertSame(['2026-01-01', '2026-11-25'], [$row->period_from->toDateString(), $row->period_to->toDateString()]);
        $this->assertTrue($row->isOpen());

        $bells = Notification::where('type', 'RiskEscalation')->get();
        $this->assertSame([102, 140], $bells->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all(), 'the Director and the committee member, not the HR Manager who pressed it');
        $this->assertSame(2, $row->notified_count);
        $this->assertSame('Risk escalated to the Risk Committee', $bells[0]->title);
        $this->assertStringContainsString('Hannah HR escalated a critical risk to the Risk Committee: Employee Turnover Rate is', $bells[0]->message);
        $this->assertStringContainsString('(red line over 20%)', $bells[0]->message);
        $this->assertStringContainsString('To do:', $bells[0]->message);
        $this->assertSame('/hr/risk-compliance/committee#escalation-' . $row->id, $bells[0]->action_url);
    }

    public function test_the_period_on_the_screen_is_the_period_recorded(): void
    {
        $this->actingWith(self::EVERYTHING);
        $period = ['period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-09-30'];

        $this->escalate('turnover', $period)->assertRedirect(route('risk.scorecard', $period) . '#metric-turnover');

        $row = RiskEscalation::firstOrFail();
        $this->assertSame(['2026-01-01', '2026-09-30'], [$row->period_from->toDateString(), $row->period_to->toDateString()]);
    }

    public function test_a_measure_has_one_open_escalation_at_a_time(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();

        $again = $this->escalate();

        $again->assertSessionHas('error');
        $this->assertStringContainsString('was already escalated on 25 Nov 2026', session('error'));
        $this->assertSame(1, RiskEscalation::count());
        $this->assertSame(2, Notification::where('type', 'RiskEscalation')->count(), 'nobody is told twice');
    }

    public function test_only_a_critical_measure_can_be_escalated_and_an_unknown_one_is_not_found(): void
    {
        $this->actingWith(self::EVERYTHING);

        $this->escalate('tenure')->assertSessionHas('error');
        $this->assertStringContainsString('is not Critical in this period', session('error'));
        $this->escalate('no_such_measure')->assertNotFound();

        $this->assertSame(0, RiskEscalation::count());
        $this->assertSame(0, Notification::where('type', 'RiskEscalation')->count());
    }

    public function test_the_card_shows_the_button_with_the_period_and_then_says_it_was_escalated(): void
    {
        $this->actingWith(self::EVERYTHING);
        $period = ['period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-09-30'];

        $before = $this->get(route('risk.scorecard', $period))->assertOk()->getContent();

        $this->assertStringContainsString('Escalate to the Risk Committee</button>', $before);
        $this->assertStringContainsString('action="' . route('risk.escalate') . '"', $before);
        $this->assertStringContainsString('<input type="hidden" name="metric" value="turnover">', $before);
        foreach ($period as $field => $value) {
            $this->assertStringContainsString('<input type="hidden" name="' . $field . '" value="' . $value . '">', $before, $field);
        }

        $this->escalate('turnover', $period);
        $after = $this->get(route('risk.scorecard', $period))->getContent();

        $this->assertStringContainsString('Escalated</strong> to the Risk Committee on 25 Nov 2026 by Hannah HR', $after);
        $this->assertStringContainsString('Waiting for the committee\'s decision', $after);
        $this->assertStringContainsString('Write down the decision', $after);
        $this->assertStringNotContainsString('<input type="hidden" name="metric" value="turnover">', $after, 'one open escalation: this card has no second button');
    }

    // ── the decision ────────────────────────────────────────────────────

    public function test_the_decision_is_written_down_and_shown_on_the_card_and_on_the_committee_page(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();

        $this->from(route('risk.scorecard'))->post(route('risk.escalation.decide', $row->id), ['decision_note' => "Approved a retention audit.\nOwner: the Operations Manager."])
            ->assertRedirect(route('risk.scorecard') . '#escalation-' . $row->id)->assertSessionHas('success');

        $row->refresh();
        $this->assertFalse($row->isOpen());
        $this->assertSame(['Hannah HR', 101, '2026-11-25'], [$row->decided_by_name, (int) $row->decided_by, $row->decided_at->toDateString()]);
        $card = $this->get(route('risk.scorecard'))->getContent();
        $this->assertStringContainsString('Committee decision</strong> (25 Nov 2026, written down by Hannah HR)', $card);
        $this->assertStringContainsString('Owner: the Operations Manager.', $card);
        $this->assertStringContainsString('Escalate again</button>', $card, 'still critical: it can go back to the committee');
        $this->assertStringContainsString('Amend the decision', $card);
        $page = $this->get(route('risk.committee'))->assertOk()->getContent();
        $this->assertStringContainsString('Escalated risks', $page);
        $this->assertStringContainsString('Approved a retention audit.', $page);
        $this->assertStringContainsString('id="escalation-' . $row->id . '"', $page);
    }

    public function test_the_committee_page_shows_an_open_escalation_as_waiting_with_a_form_for_the_decision(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();

        $page = $this->get(route('risk.committee'))->assertOk()->getContent();

        $this->assertStringContainsString('Employee Turnover Rate', $page);
        $this->assertStringContainsString('Waiting for the decision', $page);
        $this->assertStringContainsString('2 told on the bell', $page);
        $this->assertStringContainsString('action="' . route('risk.escalation.decide', $row->id) . '"', $page);
    }

    public function test_a_decision_needs_real_words_and_a_limit_on_length(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();

        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => '  ok '])->assertSessionHas('error');
        $this->assertStringContainsString('Write what the committee decided', session('error'));
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => str_repeat('a', RiskEscalations::NOTE_MAX + 1)])->assertSessionHas('error');
        $this->post(route('risk.escalation.decide', 9999), ['decision_note' => 'A decision that is long enough.'])->assertNotFound();

        $this->assertTrue($row->fresh()->isOpen());
    }

    public function test_a_decision_can_only_be_amended_with_a_reason_and_the_earlier_version_is_kept(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'First decision, to be reviewed.']);

        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'Second decision, after review.'])->assertSessionHas('error');
        $this->assertStringContainsString('Say why the decision is being changed', session('error'));
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'First decision, to be reviewed.', 'reason' => 'No real change here'])->assertSessionHas('error');
        $this->assertStringContainsString('same as the one on record', session('error'));
        $this->assertSame('First decision, to be reviewed.', $row->fresh()->decision_note, 'nothing was replaced quietly');

        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'Second decision, after review.', 'reason' => 'The committee met again on Friday'])->assertSessionHas('success');
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'Third decision, final.', 'reason' => 'Owner changed to the Finance Manager'])->assertSessionHas('success');

        $row->refresh();
        $this->assertSame('Third decision, final.', $row->decision_note);
        $this->assertSame('Owner changed to the Finance Manager', $row->amendment_reason);
        $this->assertSame(['First decision, to be reviewed.', 'Second decision, after review.'], array_column($row->decision_history, 'note'));
        $this->assertSame(['The committee met again on Friday', 'Owner changed to the Finance Manager'], array_column($row->decision_history, 'reason'));
        $card = $this->get(route('risk.scorecard'))->getContent();
        $this->assertStringContainsString('<strong>Amended:</strong> Owner changed to the Finance Manager', $card);
        $this->assertStringContainsString('Earlier versions (2)', $card);
        $this->assertStringContainsString('First decision, to be reviewed.', $card, 'the original is still readable');
        $this->assertStringContainsString('Why is it being changed?', $card);
    }

    // ── one person writes the decision ──────────────────────────────────

    public function test_only_the_committee_secretary_writes_down_the_decision_even_for_someone_who_can_change_everything(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();
        $this->actingWith(self::EVERYTHING, 2);

        $card = $this->get(route('risk.scorecard'))->getContent();
        $page = $this->get(route('risk.committee'))->getContent();

        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'Someone else\'s conclusion.'])->assertForbidden();
        $this->assertTrue($row->fresh()->isOpen());
        $this->assertStringContainsString('Only STAFF 4, the committee secretary, writes down the decision.', $card);
        $this->assertStringNotContainsString('action="' . route('risk.escalation.decide', $row->id) . '"', $card);
        $this->assertStringNotContainsString('action="' . route('risk.escalation.decide', $row->id) . '"', $page);
        $this->assertStringContainsString('Only STAFF 4, the committee secretary, writes it down.', $page);
        $this->assertStringContainsString('action="' . route('risk.escalate') . '"', $card, 'escalating is not the secretary\'s alone');
    }

    public function test_the_secretary_needs_no_more_than_the_read_permission_to_write_the_decision(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();
        $this->actingWith(self::READ, 4);

        $card = $this->get(route('risk.scorecard'))->getContent();
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'The committee decided to audit exits.'])->assertSessionHas('success');

        $this->assertStringContainsString('Write down the decision', $card);
        $this->assertStringNotContainsString('action="' . route('risk.escalate') . '"', $card, 'but no escalate button without the change permission');
        $this->assertSame('The committee decided to audit exits.', $row->fresh()->decision_note);
    }

    public function test_with_no_secretary_chosen_nobody_can_write_down_the_decision(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();
        RiskCommitteeMember::query()->update(['is_secretary' => false]);

        $card = $this->get(route('risk.scorecard'))->getContent();

        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'A decision that is long enough.'])->assertForbidden();
        $this->assertStringContainsString('No committee secretary has been chosen yet', $card);
        $this->assertTrue($row->fresh()->isOpen());
    }

    public function test_after_a_decision_the_same_risk_can_be_escalated_again_and_the_card_shows_the_newest(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $first = RiskEscalation::firstOrFail();
        $this->post(route('risk.escalation.decide', $first->id), ['decision_note' => 'Watch it for a month.']);

        $this->escalate()->assertSessionHas('success');

        $this->assertSame(2, RiskEscalation::count());
        $latest = app(RiskEscalations::class)->latestByMetric()->get('turnover');
        $this->assertTrue($latest->isOpen());
        $this->assertNotSame($first->id, $latest->id);
    }

    public function test_the_open_one_is_what_the_card_shows_even_if_an_older_one_was_decided_later(): void
    {
        RiskEscalation::create(['metric_key' => 'turnover', 'metric_name' => 'Employee Turnover Rate', 'figure' => '30%', 'period_from' => '2026-01-01', 'period_to' => '2026-06-30', 'escalated_at' => '2026-07-01 09:00:00']);
        RiskEscalation::create(['metric_key' => 'turnover', 'metric_name' => 'Employee Turnover Rate', 'figure' => '31%', 'period_from' => '2026-01-01', 'period_to' => '2026-09-30', 'escalated_at' => '2026-10-01 09:00:00', 'decision_note' => 'Decided.']);

        $shown = app(RiskEscalations::class)->latestByMetric()->get('turnover');

        $this->assertSame('30%', $shown->figure, 'the one still waiting for a decision comes first');
    }

    // ── who may ─────────────────────────────────────────────────────────

    public function test_someone_who_can_only_read_sees_no_button_and_cannot_escalate_or_decide(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->escalate();
        $row = RiskEscalation::firstOrFail();
        $this->actingWith(self::READ, null);

        $card = $this->get(route('risk.scorecard'))->assertOk()->getContent();
        $page = $this->get(route('risk.committee'))->assertOk()->getContent();

        $this->assertStringContainsString('Escalated</strong> to the Risk Committee on 25 Nov 2026', $card, 'they can see that it was escalated');
        $this->assertStringNotContainsString('action="' . route('risk.escalate') . '"', $card);
        $this->assertStringNotContainsString('Write down the decision', $card);
        $this->assertStringNotContainsString('action="' . route('risk.escalation.decide', $row->id) . '"', $page);
        $this->escalate()->assertForbidden();
        $this->post(route('risk.escalation.decide', $row->id), ['decision_note' => 'A decision that is long enough.'])->assertForbidden();
        $this->assertTrue($row->fresh()->isOpen());
        $this->assertStringContainsString('Only STAFF 4, the committee secretary, writes down the decision.', $card);
    }

    public function test_before_the_table_exists_escalating_says_so_instead_of_failing(): void
    {
        $this->actingWith(self::EVERYTHING);
        \Illuminate\Support\Facades\Schema::drop('risk_escalations');

        $this->escalate()->assertStatus(503);
        $this->get(route('risk.scorecard'))->assertOk();
        $this->get(route('risk.committee'))->assertOk();
    }

    public function test_the_card_compiles_and_the_confirmation_has_no_apostrophe_that_would_break_the_script(): void
    {
        $card = file_get_contents(resource_path('views/risk/partials/card.blade.php'));

        preg_match("~onsubmit=\"return confirm\\('([^']*)'\\);\"~", $card, $found);

        $this->assertNotEmpty($found, 'the confirmation is a complete string');
        $this->assertStringContainsString('Risk Committee', $found[1]);
    }
}
