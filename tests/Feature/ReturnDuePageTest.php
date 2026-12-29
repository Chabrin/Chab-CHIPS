<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * The HR / Director drill-down page, drawn from a hand-made report so that the page itself is under test: the rules that produce
 * the figures are tested with the service. The page is drawn inside a bare layout, because the real one needs a signed-in user.
 */
class ReturnDuePageTest extends TestCase
{
    private string $layouts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->layouts = sys_get_temp_dir() . '/return-due-page-test-' . uniqid();
        mkdir($this->layouts . '/layouts', 0777, true);
        file_put_contents($this->layouts . '/layouts/main.blade.php', "@yield('content')");
        View::getFinder()->prependLocation($this->layouts);
        View::flushFinderCache();
    }

    protected function tearDown(): void
    {
        @unlink($this->layouts . '/layouts/main.blade.php');
        @rmdir($this->layouts . '/layouts');
        @rmdir($this->layouts);

        parent::tearDown();
    }

    /**
     * What the page is given: a month with the figures of each day, and anything else the caller overrides.
     */
    private function data(Carbon $month, array $days, array $tiles, array $override = []): array
    {
        $cells = [];
        foreach ($days as $number => $day) {
            $cells[$number] = $day + ['date' => $month->copy()->day($number), 'due' => 0, 'paid' => 0, 'paid_on_time' => 0, 'paid_late' => 0, 'paid_unknown' => 0, 'pending' => 0, 'overdue' => 0, 'approved_on_time' => 0, 'approved_late' => 0];
        }

        return $override + [
            'report' => [
                'tiles' => $tiles + ['due' => 0, 'paid' => 0, 'paid_on_time' => 0, 'paid_late' => 0, 'paid_unknown' => 0, 'pending' => 0, 'overdue' => 0, 'approved_on_time' => 0, 'approved_late' => 0, 'no_due_date' => 0],
                'days' => $cells, 'zones' => [], 'stages' => [], 'holders' => [], 'people' => [], 'rows' => [], 'stage_options' => [],
            ],
            'month' => $month, 'day' => null, 'filters' => [], 'listed' => [], 'listedTotal' => 0,
            'previous' => $month->copy()->subMonthNoOverflow()->format('Y-m'), 'next' => $month->copy()->addMonthNoOverflow()->format('Y-m'),
            'stages' => [],
        ];
    }

    /**
     * A month with nothing due, nothing waiting and nobody holding anything still draws, and says so in words.
     */
    public function test_a_month_with_nothing_due_still_draws_and_says_so(): void
    {
        $html = view('dashboards.returns-due', $this->data(Carbon::create(2030, 1, 1), [], []))->render();

        $this->assertStringContainsString('No returns fall due in January 2030', $html);
        $this->assertStringContainsString('Nothing falls due this month', $html);
        $this->assertSame(2, substr_count($html, 'Nothing is waiting.'), 'by stage and with whom');
        $this->assertStringContainsString('No hand-overs were recorded', $html);
        $this->assertStringContainsString('No returns to show', $html);
    }

    /**
     * The overdue bar is shown on this page only: the page draws it and the shared layout does not.
     */
    public function test_the_overdue_bar_is_on_this_page_and_not_in_the_shared_layout(): void
    {
        $html = view('dashboards.returns-due', $this->data(Carbon::create(2026, 6, 1), [], []))->render();

        $this->assertSame(1, substr_count($html, 'id="return-due-bar"'));
        $this->assertStringNotContainsString('return-due-bar', file_get_contents(resource_path('views/layouts/main.blade.php')));
    }

    /**
     * The day-by-day table has the six columns that matter, and lists only the days that have something due.
     */
    public function test_the_day_table_has_only_the_necessary_columns_and_leaves_out_days_with_nothing_due(): void
    {
        $month = Carbon::create(2026, 6, 1);
        $days = [3 => [], 6 => ['due' => 5, 'paid' => 3, 'paid_on_time' => 1, 'paid_late' => 1, 'paid_unknown' => 1, 'pending' => 2, 'overdue' => 2], 9 => ['due' => 1, 'paid' => 1, 'paid_on_time' => 1]];
        $tiles = ['due' => 6, 'paid' => 4, 'paid_on_time' => 2, 'paid_late' => 1, 'paid_unknown' => 1, 'pending' => 2, 'overdue' => 2, 'approved_on_time' => 4, 'approved_late' => 1];
        $html = view('dashboards.returns-due', $this->data($month, $days, $tiles, ['day' => 6]))->render();

        $table = $this->between($html, '<h5>Day by day</h5>', '</table>');
        preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $table, $headings);
        $this->assertSame(['Due on', 'Due', 'Paid', 'Not paid', 'Overdue', 'Outcome'], $headings[1]);
        $this->assertStringContainsString('Sat 6 Jun', $table);
        $this->assertStringContainsString('Tue 9 Jun', $table);
        $this->assertStringNotContainsString('Wed 3 Jun', $table, 'a day with nothing due is left out');
        $this->assertStringContainsString('1 day with nothing due is left out', $html, 'the note counts the days left out');
        $this->assertMatchesRegularExpression('/<tr class="rd-selected">\s*<td[^>]*><a href="[^"]*day=6#rd-list">/', $table, 'the chosen day is marked and its link jumps to the list');
        $this->assertSame(3, substr_count($table, 'class="rd-bar"'), 'one outcome bar for each of the two days and the whole month');
    }

    /**
     * Only the ten people who delayed most show at first; the rest are behind a fold, in the same columns.
     */
    public function test_only_the_ten_who_delayed_most_show_and_the_rest_are_folded_away(): void
    {
        $month = Carbon::create(2026, 6, 1);
        $people = [];
        foreach (range(1, 12) as $number) {
            $people[] = ['who' => 'Person ' . $number, 'role' => 'approver', 'returns' => 1, 'held_days' => 5, 'delay_days' => 13 - $number, 'late_returns' => 1];
        }
        $data = $this->data($month, [], []);
        $data['report']['people'] = $people;
        $html = view('dashboards.returns-due', $data)->render();

        $this->assertSame(12, substr_count($html, 'Person '), 'every person is on the page');
        $this->assertStringContainsString('Show the other 2 people', $html);
        $visible = $this->between($html, 'Who held the returns behind', '<details class="rd-more">');
        $this->assertSame(10, substr_count($visible, 'Person '));
        $this->assertStringContainsString('Person 1<', $visible);
        $this->assertStringNotContainsString('Person 11<', $visible);
    }

    /**
     * The text between two markers, to look at one part of the page.
     */
    private function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        $this->assertNotFalse($start, $from . ' is on the page');
        $end = strpos($html, $to, $start);

        return substr($html, $start, ($end === false ? strlen($html) : $end) - $start);
    }
}
