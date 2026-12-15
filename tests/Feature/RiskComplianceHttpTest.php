<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Risk\RiskMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRiskTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Risk and Compliance pages: the scorecard, the drill-down, the checklist, the targets, the finance figures, the exit dates and the
 * downloads; who may see and who may change.
 */
class RiskComplianceHttpTest extends TestCase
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
        $this->clock('2026-11-25 09:00:00');
        $this->fakePerformanceFigures([]);

        $this->addStaff(['id' => 1, 'full_names' => 'ALICE A', 'staff_number' => '001', 'hire_date' => '2020-01-01', 'position_id' => 5]);
        $this->addStaff(['id' => 2, 'full_names' => 'BOB B', 'staff_number' => '002', 'hire_date' => '2021-06-01', 'pin_number' => null]);
        $this->addStaff(['id' => 3, 'full_names' => 'CAROL LEFT', 'staff_number' => '003', 'hire_date' => '2019-03-01', 'current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 3, 'period' => '2026-05-01', 'total_earnings' => 1]);
        $this->addContract(1, 100000);
        $this->addContract(2, 60000);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function actingWith(array $permissions): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = 101;
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    // ── who may do what ─────────────────────────────────────────────────

    #[DataProvider('pages')]
    public function test_without_the_read_permission_no_page_opens(string $route, array $parameters = []): void
    {
        $this->actingWith(['update_risk_compliance']);

        $this->get(route($route, $parameters))->assertForbidden();
    }

    public static function pages(): array
    {
        return [
            'scorecard' => ['risk.scorecard'], 'metric' => ['risk.metric', ['key' => 'tenure']], 'checklist' => ['risk.checklist'], 'targets' => ['risk.targets'],
            'finance' => ['risk.finance'], 'pdf' => ['risk.export.pdf'], 'excel' => ['risk.export.excel'],
            'metric pdf' => ['risk.metric.pdf', ['key' => 'tenure']], 'metric excel' => ['risk.metric.excel', ['key' => 'tenure']],
        ];
    }

    public function test_someone_who_can_only_read_sees_every_page_but_cannot_change_anything(): void
    {
        $this->actingWith(self::READ);

        foreach (['risk.scorecard', 'risk.checklist', 'risk.targets', 'risk.finance'] as $route) {
            $this->get(route($route))->assertOk();
        }
        $this->assertStringNotContainsString('>Save<', $this->get(route('risk.targets'))->getContent());
        $this->assertStringContainsString('look at these figures but not change them', $this->get(route('risk.finance'))->getContent());

        $this->post(route('risk.targets.save'), ['metric' => 'turnover', 'green_high' => 10])->assertForbidden();
        $this->post(route('risk.targets.reset', 'turnover'))->assertForbidden();
        $this->post(route('risk.finance.save'), ['month' => '2026-10', 'gross_revenue' => 5])->assertForbidden();
        $this->assertSame(0, DB::table('risk_metric_targets')->count() + DB::table('risk_finance_inputs')->count());
    }

    // ── the scorecard ───────────────────────────────────────────────────

    public function test_the_scorecard_shows_every_metric_grouped_with_its_status_target_and_formula(): void
    {
        $this->actingWith(self::EVERYTHING);

        $html = $this->get(route('risk.scorecard'))->assertOk()->getContent();

        foreach (['Talent acquisition and recruitment', 'Retention and turnover', 'Workforce operations and health', 'Learning and financial impact', 'Leave management'] as $group) {
            $this->assertStringContainsString($group, $html, $group);
        }
        foreach (['Employee Turnover Rate', 'Employee Retention Rate', 'Human Capital ROI (HC-ROI)', 'Leave Liability (Accrual)', 'Cost per Hire'] as $name) {
            $this->assertStringContainsString($name, $html, $name);
        }
        $this->assertStringContainsString('01 Jan 2026 to 25 Nov 2026', $html);
        $this->assertStringContainsString('as at 25 Nov 2026', $html);
        $this->assertStringContainsString('Total number of departures during the period ÷ Average headcount during the period × 100', $html);
        $this->assertStringContainsString('green under 15%, red over 20%, red when any team is over 25%', $html);
        $this->assertStringContainsString('Needs data', $html);
        $this->assertStringContainsString('How ready the data is', $html);
        $this->assertStringContainsString(route('risk.export.pdf', ['period' => 'ytd']), $html);
        $this->assertStringContainsString(route('risk.export.excel', ['period' => 'ytd']), $html);
        $this->assertStringContainsString('Formula note:', $html, 'retention carries its note');
    }

    public function test_the_scorecard_leads_with_plain_questions_and_keeps_the_working_behind_details(): void
    {
        $this->actingWith(self::READ);
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate())['metrics'];

        $html = $this->get(route('risk.scorecard'))->assertOk()->getContent();

        foreach ($card as $metric) {
            $this->assertStringContainsString(e($metric['question']), $html, $metric['key'] . ' is asked as a question');
        }
        $this->assertStringContainsString('Of every 100 staff, how many left in a year.', $html);
        $this->assertStringContainsString('How to read this page', $html);
        $this->assertStringNotContainsString('Warning lights for our people', $html, 'the long introduction is gone');
        // The most serious comes first and what cannot be measured comes last
        $this->assertLessThan(strpos($html, 'id="section-not-measured"'), strpos($html, 'id="section-critical"'));
        // Each measure on the page has its working one click away, not on show
        $this->assertSame(count($card), substr_count($html, '<summary>Details</summary>'));
        // Only a critical card spells out what to do
        $critical = collect($card)->where('rank', 'critical')->filter(fn ($m) => $m['action'])->count();
        $this->assertGreaterThan(0, $critical);
        $this->assertSame($critical, substr_count($html, '<strong>To do:</strong>'));
    }

    public function test_each_card_is_titled_with_the_hr_metric_name_and_asks_its_question_underneath(): void
    {
        $this->actingWith(self::READ);
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate())['metrics'];

        $html = $this->get(route('risk.scorecard'))->assertOk()->getContent();

        foreach ($card as $metric) {
            $listed = in_array($metric['rank'] ?? $metric['status'], ['low', 'info'], true); // these are one line each, the question is in their details
            $titleThenQuestion = $listed
                ? '~metric-name"[^>]*>' . preg_quote(e($metric['name']), '~') . '</div>~'
                : '~metric-name">' . preg_quote(e($metric['name']), '~') . '</div>\s*<div>' . preg_quote(e($metric['question']), '~') . '</div>~';
            $this->assertMatchesRegularExpression($titleThenQuestion, $html, $metric['key']);
        }
        // One title for every metric, on the cards, the one-line rows and the list of what needs data
        $this->assertSame(count($card), substr_count($html, 'metric-name"'));
    }

    public function test_each_rank_count_jumps_to_what_it_counts_and_an_empty_one_is_not_a_link(): void
    {
        $this->actingWith(self::READ);
        $words = ['critical' => 'Critical', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'info' => 'For information', 'grey' => 'Needs data'];

        // This year, and a year long ago so that some counts are zero
        foreach ([['period' => 'ytd'], ['period' => 'custom', 'from' => '2020-01-01', 'to' => '2020-12-31']] as $query) {
            $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::fromInput($query))['metrics'];
            $counts = RiskMetrics::rankCounts($card);
            $html = $this->get(route('risk.scorecard', $query))->assertOk()->getContent();

            foreach ($words as $rank => $text) {
                $found = preg_match('~<a href="#([a-z0-9_\-]+)" class="badge risk-count ' . $rank . ' [^"]*"[^>]*>\s*' . $counts[$rank] . ' ' . $text . ' ~', $html, $link);
                if ($counts[$rank] === 0) {
                    $this->assertSame(0, $found, "{$rank}: there is nothing to jump to");
                    $this->assertMatchesRegularExpression('~<span class="badge risk-count ' . $rank . ' [^"]*">\s*0 ' . $text . '~', $html, $rank);

                    continue;
                }
                $this->assertSame(1, $found, "{$rank} is a link");
                $this->assertSame(1, substr_count($html, 'id="' . $link[1] . '"'), "{$rank} jumps to a place that is on the page");
            }

            // The low ones come first and the "for information" ones follow them, and the count lands on the first of those
            $places = fn (string $field, string $value) => collect($card)->where($field, $value)->keys()->map(fn ($key) => strpos($html, 'id="metric-' . $key . '"'));
            if ($counts['info'] > 0) {
                $this->assertStringContainsString('<a href="#metric-' . collect($card)->where('status', 'info')->keys()->first() . '"', $html);
                if ($counts['low'] > 0) {
                    $this->assertLessThan($places('status', 'info')->min(), $places('rank', 'low')->max());
                }
            }
        }
        $this->assertStringContainsString('scroll-margin-top', $html, 'a jump does not hide its target under the top bar');
        $this->assertStringContainsString('No target number means', $html, 'the page says what "for information" means');
    }

    public function test_what_has_no_data_looks_grey_and_not_the_themes_terracotta_secondary_colour(): void
    {
        $this->actingWith(self::READ);

        $scorecard = $this->get(route('risk.scorecard'))->assertOk()->getContent();
        $checklist = $this->get(route('risk.checklist'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('~class="badge risk-count grey [^"]*"[^>]*>\s*\d+ Needs data~', $scorecard);
        $this->assertStringContainsString('<span class="badge bg-risk-grey">Needs data</span>', $checklist);
        foreach (['scorecard' => $scorecard, 'checklist' => $checklist] as $page => $html) {
            $this->assertStringContainsString('.badge.bg-risk-grey { background-color: #6c757d', $html, "the {$page} defines the grey it uses");
            $this->assertDoesNotMatchRegularExpression('~class="badge bg-secondary~', $html, $page);
        }
    }

    /** A measure as the scorecard builds it, for rendering one card on its own. */
    private function cardHtml(array $over): string
    {
        $metric = $over + [
            'key' => 'turnover', 'name' => 'Employee Turnover Rate', 'question' => 'Of every 100 staff, how many left in a year.', 'group' => 'retention', 'status' => 'red', 'rank' => 'critical',
            'display' => '28.6% (10 departures, average headcount 35)', 'value' => 28.6, 'working' => '10 ÷ 35 × 100 = 28.6%', 'target_line' => 'Target under 10% · red line over 15%',
            'action' => 'Hold exit interviews. Fix the cause. Report to the directors.', 'note' => null, 'formula' => 'Departures ÷ headcount × 100', 'judged_on' => 'the annual rate',
            'target_now' => 'green under 10%, red over 15%', 'custom_target' => false, 'formula_note' => null, 'drill' => true, 'plain' => null,
        ];

        return view('risk.partials.card', [
            'metric' => $metric, 'period' => \App\Services\Risk\RiskPeriod::yearToDate(), 'saved' => collect(), 'savedMonth' => 'October 2026', 'groupNames' => \App\Services\Risk\RiskMetricDefinitions::GROUPS,
        ])->render();
    }

    public function test_a_critical_card_is_an_alert_box_with_the_figure_the_working_the_red_line_and_the_whole_action(): void
    {
        $html = $this->cardHtml([]);

        $this->assertStringContainsString('risk-alert-card', $html);
        $this->assertStringContainsString('CRITICAL: ESCALATE TO THE RISK COMMITTEE', $html);
        $this->assertStringContainsString('<div class="risk-figure">28.6%</div>', $html);
        $this->assertStringContainsString('10 ÷ 35 × 100 = 28.6%', $html, 'the formula is shown with the real numbers');
        $this->assertStringContainsString('Target under 10% · red line over 15%', $html);
        $this->assertStringContainsString('<strong>To do:</strong> Hold exit interviews. Fix the cause. Report to the directors.', $html);
        $this->assertStringContainsString('<strong>This figure:</strong> 28.6% (10 departures', $html, 'the long explanation is behind Details');
    }

    public function test_a_high_card_gives_the_first_sentence_of_the_action_and_a_medium_card_only_the_rule(): void
    {
        $high = $this->cardHtml(['status' => 'amber', 'rank' => 'high']);
        $medium = $this->cardHtml(['status' => 'amber', 'rank' => 'medium']);

        $this->assertStringContainsString('risk-card high', $high);
        $this->assertStringNotContainsString('risk-alert-card', $high);
        $this->assertStringContainsString('<strong>Assign an owner (the head of department) and a mitigation plan.</strong> Hold exit interviews.', $high);
        $this->assertStringNotContainsString('Fix the cause.</div>', $high, 'only the first sentence is on the face');
        $this->assertStringContainsString('risk-card medium', $medium);
        $this->assertStringContainsString('<strong>Put safeguards in place and track regularly.</strong>', $medium);
        $this->assertStringNotContainsString('Hold exit interviews.</div>', $medium);
    }

    public function test_a_critical_card_with_a_fine_looking_figure_says_why_on_its_face_but_a_high_one_does_not(): void
    {
        $note = 'Teams over the team limit: Finance (2 of 6). Some leavers are estimated.';

        $critical = $this->cardHtml(['note' => $note]);
        $high = $this->cardHtml(['status' => 'amber', 'rank' => 'high', 'note' => $note]);

        $this->assertStringContainsString('<strong>Why:</strong> Teams over the team limit: Finance (2 of 6).', $critical);
        $this->assertStringNotContainsString('<strong>Why:</strong>', $high);
        $this->assertStringContainsString($note, $high, 'the whole note is still in the details');
    }

    public function test_the_alert_pulses_slowly_and_stands_still_for_people_who_ask_for_less_motion(): void
    {
        $this->actingWith(self::READ);

        $html = $this->get(route('risk.scorecard'))->getContent();

        $this->assertMatchesRegularExpression('~\.risk-alert-card \{[^}]*animation: risk-pulse 1\.5s ease-in-out infinite~', $html);
        $this->assertMatchesRegularExpression('~@media \(prefers-reduced-motion: reduce\) \{ \.risk-alert-card, \.risk-dot \{ animation: none; \} \}~', $html);
        foreach (['low' => '#2e9d5b', 'medium' => '#f2c200', 'high' => '#f08a24', 'critical' => '#d32f2f'] as $rank => $colour) {
            $this->assertStringContainsString('.risk-chip.' . $rank . ' { background: ' . $colour, $html, "{$rank} has its standard colour");
        }
    }

    public function test_the_alert_box_names_the_committee_or_says_none_is_chosen_yet(): void
    {
        $this->actingWith(self::READ);
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate())['metrics'];
        $this->assertGreaterThan(0, collect($card)->where('rank', 'critical')->count(), 'the test data has a critical risk');

        $none = $this->get(route('risk.scorecard'))->getContent();
        $this->assertStringContainsString('No Risk Committee has been chosen yet', $none);
        $this->assertStringContainsString('escalate to the Risk Committee', $none);

        (require database_path('migrations/2026_12_15_100000_create_risk_committee_members_table.php'))->up();
        \App\Models\RiskCommitteeMember::create(['staff_id' => 1]);
        $named = $this->get(route('risk.scorecard'))->getContent();

        $this->assertStringContainsString('<strong>Risk Committee:</strong> ALICE A', $named);
        $this->assertStringNotContainsString('No Risk Committee has been chosen yet', $named);
    }

    public function test_the_headline_figure_is_short_and_the_explanation_in_brackets_goes_to_the_details(): void
    {
        $this->actingWith(self::READ);
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate())['metrics'];
        $metric = collect($card)->first(fn ($m) => $m['status'] !== 'grey' && str_contains((string) $m['display'], ' ('));
        $this->assertNotNull($metric);

        $html = $this->get(route('risk.scorecard'))->getContent();

        [$headline] = explode(' (', $metric['display'], 2);
        $this->assertStringContainsString('<div class="risk-figure">' . e($headline) . '</div>', $html);
        $this->assertStringNotContainsString('<div class="risk-figure">' . e($metric['display']) . '</div>', $html);
        $this->assertStringContainsString('<strong>This figure:</strong> ' . e($headline) . ' (', $html);
    }

    public function test_what_cannot_be_measured_yet_is_listed_together_with_what_is_missing(): void
    {
        $this->actingWith(self::READ);
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate())['metrics'];
        $grey = collect($card)->where('status', 'grey');
        $this->assertGreaterThan(0, $grey->count());

        $html = $this->get(route('risk.scorecard'))->getContent();
        $list = substr($html, strpos($html, 'id="section-not-measured"'));

        foreach ($grey as $metric) {
            $this->assertStringContainsString(e($metric['question']), $list, $metric['key']);
            $this->assertStringContainsString(e($metric['note'] ?: $metric['needs']), $list, $metric['key'] . ' says what is missing');
        }
        $this->assertStringContainsString('Needs data', $list);
    }

    public function test_the_from_and_to_dates_are_hidden_unless_choose_dates_is_picked(): void
    {
        $this->actingWith(self::READ);

        $html = $this->get(route('risk.scorecard'))->getContent();

        $this->assertSame(2, substr_count($html, 'risk-dates"'), 'both date boxes are marked');
        $this->assertStringContainsString("period.value === 'custom'", $html);
    }

    public function test_the_scorecard_follows_the_period_chosen(): void
    {
        $this->actingWith(self::READ);

        $month = $this->get(route('risk.scorecard', ['period' => 'last_month']))->assertOk()->getContent();
        $custom = $this->get(route('risk.scorecard', ['period' => 'custom', 'from' => '2025-01-01', 'to' => '2025-12-31']))->assertOk()->getContent();
        $odd = $this->get(route('risk.scorecard', ['period' => 'custom', 'from' => 'x', 'to' => 'y']))->assertOk()->getContent();

        $this->assertStringContainsString('01 Oct 2026 to 31 Oct 2026', $month);
        $this->assertStringContainsString('01 Jan 2025 to 31 Dec 2025', $custom);
        $this->assertStringContainsString('01 Jan 2026 to 25 Nov 2026', $odd, 'unreadable dates fall back to the year to date');
    }

    public function test_the_saved_figures_of_last_month_are_shown_beside_the_current_ones(): void
    {
        $this->actingWith(self::READ);
        $before = $this->get(route('risk.scorecard'))->getContent();
        $this->assertStringContainsString('October 2026 (saved)', $before);
        $this->assertStringContainsString('not saved yet', $before);

        app(RiskMetrics::class)->snapshot('2026-10');
        $after = $this->get(route('risk.scorecard'))->getContent();

        $this->assertStringNotContainsString('not saved yet', $after);
    }

    public function test_the_drill_down_lists_the_people_and_only_exists_for_figures_that_have_a_list(): void
    {
        $this->actingWith(self::READ);

        $html = $this->get(route('risk.metric', ['key' => 'tenure']))->assertOk()->getContent();

        $this->assertStringContainsString('Length of Service (Tenure): who is behind the figure', $html);
        $this->assertStringContainsString('ALICE A', $html);
        $this->assertStringContainsString('BOB B', $html);
        $this->assertStringNotContainsString('CAROL LEFT', $html);
        $this->assertStringContainsString('Back to the scorecard', $html);
        $this->get(route('risk.metric', ['key' => 'hc_roi']))->assertNotFound();
        $this->get(route('risk.metric', ['key' => 'nope']))->assertNotFound();
        $leavers = $this->get(route('risk.metric', ['key' => 'turnover', 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']))->assertOk()->getContent();
        $this->assertStringContainsString('CAROL LEFT', $leavers);
        $this->assertStringContainsString('estimate: last payslip', $leavers);
    }

    // ── the checklist ───────────────────────────────────────────────────

    public function test_the_checklist_lists_the_people_behind_each_check_with_a_link_to_the_record(): void
    {
        $this->actingWith(self::READ);

        $html = $this->get(route('risk.checklist'))->assertOk()->getContent();

        $this->assertStringContainsString('Compliance checklist', $html);
        $this->assertStringContainsString('No KRA PIN', $html);
        $this->assertStringContainsString('BOB B', $html);
        $this->assertStringContainsString('No KRA PIN recorded', $html);
        $this->assertStringContainsString('Open the record', $html);
        $this->assertStringContainsString('Nothing to fix', $html);
        $this->assertStringContainsString('Needs data', $html, 'the sick leave check says it cannot be made');
        $this->assertStringContainsString('Left with no exit date', $html);
    }

    public function test_the_checklist_is_an_overview_that_opens_one_list_at_a_time_with_counts_that_jump(): void
    {
        $this->actingWith(self::READ);
        $checks = app(\App\Services\Risk\ComplianceChecklist::class)->run();
        $counts = \App\Services\Risk\ComplianceChecklist::counts($checks);

        $html = $this->get(route('risk.checklist'))->assertOk()->getContent();

        // Every list starts closed, so the page is short
        $this->assertDoesNotMatchRegularExpression('~<details class="risk-check[^>]*\sopen[\s>]~', $html);
        // The theme fades any text in a card header, so the check titles are not in one
        $this->assertStringNotContainsString('<summary class="card-header', $html);

        foreach (['high' => 'priority-high', 'medium' => 'priority-medium', 'low' => 'priority-low', 'total' => 'to-fix'] as $key => $place) {
            if ($counts[$key] > 0) {
                $this->assertStringContainsString('<a href="#' . $place . '"', $html, $key);
                $this->assertSame(1, substr_count($html, 'id="' . $place . '"'), "{$key} jumps to a place that is on the page");
            } else {
                $this->assertStringNotContainsString('<a href="#' . $place . '"', $html, "{$key}: there is nothing to jump to");
            }
        }

        $attention = collect($checks)->where('state', 'attention');
        $this->assertGreaterThan(0, $attention->count());
        $this->assertSame($attention->count(), substr_count($html, '<details class="risk-check'), 'one list for each check with something to fix');
        foreach ($attention as $check) {
            $this->assertSame(1, substr_count($html, 'id="check-' . $check['key'] . '"'), $check['key']);
            // Nothing is lost when a repeated line is said once: every different line is still on the page
            foreach (collect($check['rows'])->pluck('detail')->unique() as $detail) {
                $this->assertStringContainsString(e($detail), $html, $check['key']);
            }
        }
    }

    public function test_the_pages_use_our_own_words_and_never_quote_or_mention_the_hr_document(): void
    {
        $this->actingWith(self::EVERYTHING);
        $quoting = '~the document|document says|document\'s|HR wrote|Document: ~i';

        foreach (['risk.scorecard', 'risk.targets', 'risk.checklist', 'risk.finance'] as $route) {
            $html = html_entity_decode($this->get(route($route))->assertOk()->getContent(), ENT_QUOTES);
            $this->assertDoesNotMatchRegularExpression($quoting, $html, $route);
        }
        $targets = app(\App\Services\Risk\RiskTargets::class);
        foreach (\App\Services\Risk\RiskMetricDefinitions::all() as $key => $definition) {
            // What a page or a download shows about a metric, whether or not it has a figure today
            foreach ([$definition['judged_on'], $definition['formula_note'] ?? '', $definition['needs'] ?? '', $definition['action'], $targets->describe($key)] as $shown) {
                $this->assertStringNotContainsStringIgnoringCase('document', $shown, $key);
            }
        }
        // What a target is measured against is still said, now that the quoted line is gone
        $this->assertStringContainsString('Measured as:', $this->get(route('risk.targets'))->getContent());
    }

    // ── the targets ─────────────────────────────────────────────────────

    public function test_the_targets_page_shows_each_metric_with_the_documents_numbers_and_what_can_be_changed(): void
    {
        $this->actingWith(self::EVERYTHING);

        $html = $this->get(route('risk.targets'))->assertOk()->getContent();

        $this->assertStringContainsString('Targets and definitions', $html);
        $this->assertStringContainsString('name="green_high"', $html);
        $this->assertStringContainsString('Default: 15', $html);
        $this->assertStringContainsString('Red when any team is over', $html);
        $this->assertStringContainsString('No target to set', $html, 'the metrics with no target number');
        $this->assertStringContainsString('Nothing has been changed', $html);
    }

    public function test_changing_a_target_saves_it_marks_it_and_shows_it_in_the_history(): void
    {
        $this->actingWith(self::EVERYTHING);

        $response = $this->post(route('risk.targets.save'), ['metric' => 'turnover', 'green_high' => '12', 'red_high' => '18', 'team_red_high' => '30']);

        $response->assertRedirect();
        $this->assertStringContainsString('The numbers for Employee Turnover Rate were saved.', session('success'));
        $html = $this->get(route('risk.targets'))->getContent();
        $this->assertStringContainsString('changed from default', $html);
        $this->assertStringContainsString('green under 12%, red over 18%, red when any team is over 30%', $html);
        $this->assertStringContainsString('Recent changes to the numbers', $html);
        $this->assertStringContainsString('green high', $html);
        $this->assertStringContainsString('Go back to the default numbers', $html);
    }

    public function test_numbers_that_make_no_sense_are_refused_with_the_reason_shown(): void
    {
        $this->actingWith(self::EVERYTHING);
        $targets = route('risk.targets');

        $html = $this->from($targets)->followingRedirects()->post(route('risk.targets.save'), ['metric' => 'turnover', 'green_high' => '30', 'red_high' => '20'])->getContent();

        $this->assertStringContainsString('The red limit cannot be lower than the green one.', $html);
        $this->assertSame(0, DB::table('risk_metric_targets')->count());
        $this->post(route('risk.targets.save'), ['metric' => 'nonsense'])->assertNotFound();
    }

    public function test_going_back_to_the_documents_numbers(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->post(route('risk.targets.save'), ['metric' => 'absenteeism', 'green_high' => '2', 'red_high' => '4']);

        $this->post(route('risk.targets.reset', 'absenteeism'))->assertRedirect();

        $this->assertStringContainsString('is back to the default numbers', session('success'));
        $this->assertSame(0, DB::table('risk_metric_targets')->count());
        $this->post(route('risk.targets.reset', 'absenteeism'))->assertRedirect();
        $this->assertStringContainsString('already uses the default numbers', session('success'));
        $this->post(route('risk.targets.reset', 'nonsense'))->assertNotFound();
    }

    // ── the finance figures ─────────────────────────────────────────────

    public function test_the_finance_page_saves_a_month_and_shows_it_in_the_list(): void
    {
        $this->actingWith(self::EVERYTHING);
        $first = $this->get(route('risk.finance', ['month' => '2026-10']))->assertOk()->getContent();
        $this->assertStringContainsString('Typed in: October 2026', $first);
        $this->assertStringContainsString('Taken from the system: October 2026', $first);

        $this->post(route('risk.finance.save'), ['month' => '2026-10', 'gross_revenue' => '12,500,000', 'training_costs' => '150000', 'employees_covered' => '80'])->assertRedirect();

        $this->assertStringContainsString('The figures for October 2026 were saved.', session('success'));
        $html = $this->get(route('risk.finance', ['month' => '2026-10']))->getContent();
        $this->assertStringContainsString('value="12500000"', $html);
        $this->assertStringContainsString('3 figures typed', $html, 'in the list of months with typed figures');
    }

    public function test_the_finance_page_shows_what_the_system_supplies_and_why_the_rest_is_typed_in(): void
    {
        $this->actingWith(self::EVERYTHING);
        DB::table('cb_returns_summary')->insert([
            ['return_type' => 'MAINRETURN', 'year' => 2026, 'month' => 10, 'commission_amount' => 4000000, 'paid_status' => 1, 'approved_status' => 1],
            ['return_type' => 'MASTERRETURN', 'year' => 2026, 'month' => 10, 'commission_amount' => 9000000, 'paid_status' => 1, 'approved_status' => 1],
        ]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => 1, 'period' => '2026-10-01', 'total_earnings' => 100000, 'nssf' => 2160, 'housing_levy' => 1500]);

        $html = html_entity_decode($this->get(route('risk.finance', ['month' => '2026-10']))->assertOk()->getContent(), ENT_QUOTES);

        // What the system supplies, with where it comes from
        $this->assertStringContainsString('Income: commission on returns', $html);
        $this->assertStringContainsString('KES 4,000,000', $html);
        $this->assertStringNotContainsString('KES 13,000,000', $html, 'master returns are left out');
        $this->assertStringContainsString('KES 100,000', $html);
        $this->assertStringContainsString('KES 2,160', $html);
        $this->assertStringContainsString('KES 1,500', $html);
        $this->assertStringContainsString('KES 50 for each payslip (1 this month)', $html);
        $this->assertStringContainsString('The system has KES 4,000,000 from returns for this month. Leave this box empty to use it.', $html);
        // Why each typed figure is typed
        $this->assertStringContainsString('The system does not record the company\'s expenses', $html);
        $this->assertStringContainsString('No insurance policy or premium is recorded anywhere in the system.', $html);
        $this->assertStringContainsString('Training sessions are recorded under Learning and Development, but what each one cost is not.', $html);
        $this->assertStringContainsString('The benefit of training is a judgement', $html);
        $this->assertStringContainsString('There is no recruitment record in the system', $html);
        $this->assertSame(11, substr_count($html, 'Why it is typed in:'), 'every typed figure says why');
    }

    public function test_finance_figures_that_are_not_amounts_are_refused_with_the_reason_shown(): void
    {
        $this->actingWith(self::EVERYTHING);
        $page = route('risk.finance', ['month' => '2026-10']);

        $html = $this->from($page)->followingRedirects()->post(route('risk.finance.save'), ['month' => '2026-10', 'gross_revenue' => 'lots'])->getContent();

        $this->assertStringContainsString('Enter an amount, zero or more.', $html);
        $this->assertSame(0, DB::table('risk_finance_inputs')->count());
        $this->assertStringContainsString('Typed in: ', $this->get(route('risk.finance', ['month' => 'garbage']))->assertOk()->getContent(), 'an unreadable month falls back to last month');
    }

    // ── the exit dates ──────────────────────────────────────────────────

    public function test_the_exit_dates_page_is_gone_exit_dates_come_from_employee_termination(): void
    {
        $this->actingWith(self::EVERYTHING);

        $this->assertFalse(\Illuminate\Support\Facades\Route::has('risk.exits'));
        $this->get('/hr/risk-compliance/exits')->assertNotFound();
        $this->assertStringNotContainsString('risk-compliance/exits', $this->get(route('risk.scorecard'))->assertOk()->getContent());
    }

    // ── the downloads ───────────────────────────────────────────────────

    public function test_the_pdf_and_the_excel_download_for_the_period_asked(): void
    {
        $this->actingWith(self::READ);

        $pdf = $this->get(route('risk.export.pdf', ['period' => 'last_month']))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringContainsString('risk-and-compliance-2026-10-31.pdf', $pdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $excel = $this->get(route('risk.export.excel'))->assertOk();
        $this->assertStringContainsString('spreadsheetml', $excel->headers->get('Content-Type'));
        $this->assertStringContainsString('risk-and-compliance-2026-11-25.xlsx', $excel->headers->get('Content-Disposition'));
    }

    public function test_every_see_who_list_downloads_as_a_pdf_and_as_excel_for_the_period_on_screen(): void
    {
        $this->actingWith(self::READ);
        $listed = 0;

        foreach (array_keys(\App\Services\Risk\RiskMetricDefinitions::all()) as $key) {
            if (!app(RiskMetrics::class)->detail($key, \App\Services\Risk\RiskPeriod::yearToDate())) {
                continue;
            }
            $listed++;
            $name = \Illuminate\Support\Str::slug(\App\Services\Risk\RiskMetricDefinitions::get($key)['name']);

            $page = $this->get(route('risk.metric', ['key' => $key, 'period' => 'last_month']))->assertOk()->getContent();
            $this->assertStringContainsString(e(route('risk.metric.pdf', ['key' => $key, 'period' => 'last_month'])), $page, "{$key}: the PDF button keeps the period");
            $this->assertStringContainsString(e(route('risk.metric.excel', ['key' => $key, 'period' => 'last_month'])), $page, "{$key}: the Excel button keeps the period");

            $pdf = $this->get(route('risk.metric.pdf', ['key' => $key, 'period' => 'last_month']))->assertOk();
            $this->assertStringContainsString("{$name}-2026-10-31.pdf", $pdf->headers->get('Content-Disposition'), $key);
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), $key);

            $excel = $this->get(route('risk.metric.excel', ['key' => $key]))->assertOk();
            $this->assertStringContainsString('spreadsheetml', $excel->headers->get('Content-Type'), $key);
            $this->assertStringContainsString("{$name}-2026-11-25.xlsx", $excel->headers->get('Content-Disposition'), $key);
        }
        $this->assertSame(13, $listed, 'every metric with a See who button');
    }

    public function test_the_excel_of_a_see_who_list_holds_that_list_with_amounts_as_numbers_and_no_formulas(): void
    {
        $this->actingWith(self::READ);
        $detail = app(RiskMetrics::class)->detail('tenure', \App\Services\Risk\RiskPeriod::yearToDate());
        $this->assertNotEmpty($detail['rows']);
        \Maatwebsite\Excel\Facades\Excel::fake();

        $this->get(route('risk.metric.excel', ['key' => 'tenure']))->assertOk();

        \Maatwebsite\Excel\Facades\Excel::assertDownloaded('length-of-service-tenure-2026-11-25.xlsx', function (\App\Exports\GenericReportExport $export) use ($detail) {
            $rows = $export->array();
            $this->assertSame('Length of Service (Tenure): who is behind the figure', $rows[0][0]);
            $this->assertStringStartsWith('Figure: ', $rows[2][0]);
            $this->assertStringContainsString('Confidential', $rows[4][0]);
            $this->assertSame($detail['columns'], $rows[6]);
            $this->assertCount(count($detail['rows']), array_slice($rows, 7), 'one line for each person on the page, and nothing from other metrics');

            return true;
        });

        $cell = new \ReflectionMethod(\App\Http\Controllers\RiskComplianceController::class, 'excelCell');
        $this->assertSame(30000.0, $cell->invoke(null, '30,000'));
        $this->assertSame(1711910.5, $cell->invoke(null, '1,711,910.5'));
        $this->assertSame('001', $cell->invoke(null, '001'), 'a staff number keeps its zeros');
        $this->assertSame(' =1+1', $cell->invoke(null, '=1+1'), 'text from a record never becomes a formula');
    }

    public function test_a_metric_without_a_list_has_nothing_to_download(): void
    {
        $this->actingWith(self::READ);

        foreach (['hc_roi', 'employee_normal_hours', 'nope'] as $key) {
            $this->get(route('risk.metric.pdf', ['key' => $key]))->assertNotFound();
            $this->get(route('risk.metric.excel', ['key' => $key]))->assertNotFound();
        }
    }

    public function test_the_pdf_page_carries_the_scorecard_the_readiness_and_the_checklist(): void
    {
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate());
        $checks = (new \App\Services\Risk\ComplianceChecklist(app(\App\Services\Risk\Workforce::class)))->run();

        $html = view('risk.pdf', [
            'card' => $card, 'counts' => RiskMetrics::counts($card['metrics']), 'rankCounts' => RiskMetrics::rankCounts($card['metrics']), 'committeeNames' => ['ALICE A', 'BOB B'],
            'groups' => \App\Services\Risk\RiskMetricDefinitions::GROUPS, 'checks' => $checks,
            'checkCounts' => \App\Services\Risk\ComplianceChecklist::counts($checks), 'generatedBy' => 'Hannah HR', 'generatedAt' => now(),
        ])->render();

        foreach (['Risk and Compliance scorecard', 'printed by Hannah HR', 'Employee Turnover Rate', 'Data readiness', 'Compliance checklist:', 'No KRA PIN', 'BOB B'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
    }

    public function test_the_pdf_page_has_a_still_red_box_for_the_critical_risks_with_the_committee_and_what_to_do(): void
    {
        $card = app(RiskMetrics::class)->scorecard(\App\Services\Risk\RiskPeriod::yearToDate());
        $critical = collect($card['metrics'])->where('rank', 'critical');
        $this->assertGreaterThan(0, $critical->count());
        $checks = (new \App\Services\Risk\ComplianceChecklist(app(\App\Services\Risk\Workforce::class)))->run();
        $data = [
            'card' => $card, 'counts' => RiskMetrics::counts($card['metrics']), 'rankCounts' => RiskMetrics::rankCounts($card['metrics']), 'groups' => \App\Services\Risk\RiskMetricDefinitions::GROUPS,
            'checks' => $checks, 'checkCounts' => \App\Services\Risk\ComplianceChecklist::counts($checks), 'generatedBy' => 'Hannah HR', 'generatedAt' => now(),
        ];

        $html = view('risk.pdf', $data + ['committeeNames' => ['ALICE A', 'BOB B']])->render();

        $this->assertStringContainsString('CRITICAL: escalate to the Risk Committee (' . $critical->count() . ')', $html);
        $this->assertStringContainsString('Risk Committee: ALICE A, BOB B', $html);
        $this->assertSame($critical->filter(fn ($m) => $m['action'])->count(), substr_count($html, '<strong>To do:</strong>'));
        $this->assertStringNotContainsString('animation', $html, 'a printed page does not blink');
        foreach ($critical->filter(fn ($m) => $m['working']) as $metric) {
            $this->assertStringContainsString(e($metric['working']), $html, $metric['key'] . ' shows its working');
        }
        $this->assertStringContainsString('Rank', $html);
        $this->assertStringContainsString('not chosen yet', view('risk.pdf', $data + ['committeeNames' => []])->render());
    }

    public function test_the_excel_has_a_rank_and_a_working_column_instead_of_a_traffic_light(): void
    {
        $this->actingWith(self::READ);
        \Maatwebsite\Excel\Facades\Excel::fake();

        $this->get(route('risk.export.excel'))->assertOk();

        \Maatwebsite\Excel\Facades\Excel::assertDownloaded('risk-and-compliance-2026-11-25.xlsx', function (\App\Exports\GenericReportExport $export) {
            $rows = $export->array();
            $this->assertSame(['Group', 'Metric', 'Figure', 'Rank', 'Working', 'Target and red line', 'Formula'], $rows[4]);
            $critical = collect($rows)->first(fn ($row) => ($row[3] ?? null) === 'CRITICAL');
            $this->assertNotNull($critical, 'a critical risk is listed as CRITICAL');
            $this->assertStringContainsString('red line', $critical[5]);
            $this->assertStringContainsString('÷', collect($rows)->first(fn ($row) => ($row[1] ?? null) === 'Employee Turnover Rate')[4], 'the working carries the sum');
            $this->assertNotContains('RED', array_column($rows, 3), 'the old traffic-light word is gone');

            return true;
        });
    }

    // ── before the migration has been run ───────────────────────────────

    public function test_until_the_tables_exist_the_pages_say_so_instead_of_failing(): void
    {
        $this->actingWith(self::EVERYTHING);
        Schema::drop('risk_metric_snapshots');

        foreach (['risk.scorecard', 'risk.checklist', 'risk.targets', 'risk.finance'] as $route) {
            $response = $this->get(route($route))->assertStatus(503);
            $this->assertStringContainsString('not set up on this database yet', $response->getContent(), $route);
        }
    }

    // ── the views ───────────────────────────────────────────────────────

    #[DataProvider('views')]
    public function test_the_views_compile_to_valid_php(string $view): void
    {
        $compiled = app('blade.compiler')->compileString(str_replace("\r", '', file_get_contents(resource_path("views/$view.blade.php"))));

        try {
            token_get_all($compiled, TOKEN_PARSE);
        } catch (\ParseError $error) {
            $this->fail("$view does not compile to valid PHP: " . $error->getMessage() . ' (line ' . $error->getLine() . ')');
        }
        $this->assertTrue(true);
    }

    public static function views(): array
    {
        return array_map(fn ($view) => [$view], ['risk/scorecard', 'risk/metric', 'risk/metric-pdf', 'risk/checklist', 'risk/targets', 'risk/finance', 'risk/pdf', 'risk/not-ready', 'risk/partials/nav', 'risk/partials/card', 'risk/committee']);
    }
}
