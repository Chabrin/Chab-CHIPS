<?php

namespace Tests\Feature;

use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use App\Services\Risk\RiskRank;
use App\Services\Risk\RiskTargets;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRiskTables;
use Tests\TestCase;

/**
 * The four ranks of a risk (HR's note): Low, Medium, High and Critical. On target is Low, past the red line is Critical, and the space between
 * them is split at the halfway point: Medium in the half nearer the target, High in the half nearer the red line.
 */
class RiskRankTest extends TestCase
{
    use BuildsRiskTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRiskTables();
        $this->clock('2026-11-25 09:00:00');
        config(['risk.team_minimum_headcount' => 1]);
        $this->fakePerformanceFigures([]);
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        parent::tearDown();
    }

    private function targets(array $over): array
    {
        return $over + ['green_low' => null, 'green_high' => null, 'red_low' => null, 'red_high' => null];
    }

    // ── the halfway rule ────────────────────────────────────────────────

    #[DataProvider('ranks')]
    public function test_the_space_between_the_target_and_the_red_line_is_split_at_the_halfway_point(string $shape, array $targets, string $status, float $value, ?string $expected): void
    {
        $this->assertSame($expected, RiskRank::of($shape, $status, $value, $this->targets($targets)), "{$shape} {$status} at {$value}");
    }

    public static function ranks(): array
    {
        $lower = ['green_high' => 10, 'red_high' => 20];
        $higher = ['green_low' => 80, 'red_low' => 60];
        $band = ['green_low' => 40, 'green_high' => 60, 'red_low' => 20, 'red_high' => 80];
        $season = ['green_low' => 95, 'red_low' => 50];

        return [
            'on target is low' => ['lower', $lower, 'green', 9.0, 'low'],
            'past the red line is critical' => ['lower', $lower, 'red', 20.5, 'critical'],
            'lower, just over the target' => ['lower', $lower, 'amber', 10.5, 'medium'],
            'lower, just under halfway' => ['lower', $lower, 'amber', 14.9, 'medium'],
            'lower, exactly halfway is high' => ['lower', $lower, 'amber', 15.0, 'high'],
            'lower, on the red line is high, not critical' => ['lower', $lower, 'amber', 20.0, 'high'],
            'higher, just under the target' => ['higher', $higher, 'amber', 79.0, 'medium'],
            'higher, halfway is high' => ['higher', $higher, 'amber', 70.0, 'high'],
            'higher, nearer the line is high' => ['higher', $higher, 'amber', 61.0, 'high'],
            'band, a little under the band' => ['band', $band, 'amber', 35.0, 'medium'],
            'band, well under the band' => ['band', $band, 'amber', 25.0, 'high'],
            'band, a little over the band' => ['band', $band, 'amber', 65.0, 'medium'],
            'band, well over the band' => ['band', $band, 'amber', 75.0, 'high'],
            'season, a little under' => ['season', $season, 'amber', 90.0, 'medium'],
            'season, far under' => ['season', $season, 'amber', 60.0, 'high'],
            'no red line to measure against falls to medium' => ['lower', ['green_high' => 10], 'amber', 14.0, 'medium'],
            'for information has no rank' => ['lower', $lower, 'info', 12.0, null],
            'needs data has no rank' => ['lower', $lower, 'grey', 12.0, null],
        ];
    }

    public function test_each_rank_has_its_words_its_standard_colour_and_the_traffic_light_it_is_saved_as(): void
    {
        $this->assertSame(['critical', 'high', 'medium', 'low'], RiskRank::ORDER);
        $this->assertSame(['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'critical' => 'Critical'], RiskRank::LABELS);
        $this->assertSame(['low' => '#2e9d5b', 'medium' => '#f2c200', 'high' => '#f08a24', 'critical' => '#d32f2f'], RiskRank::COLOURS, 'green, yellow, orange, red');
        $this->assertSame('Accept and monitor.', RiskRank::ACTIONS['low']);
        $this->assertSame('Put safeguards in place and track regularly.', RiskRank::ACTIONS['medium']);
        $this->assertSame('Assign an owner (the head of department) and a mitigation plan.', RiskRank::ACTIONS['high']);
        $this->assertSame('Escalate to the Risk Committee.', RiskRank::ACTIONS['critical']);
        // The saved months are still kept as traffic lights, so what was saved before the ranks is read the same way
        $this->assertSame(['low' => 'green', 'medium' => 'amber', 'high' => 'amber', 'critical' => 'red'], RiskRank::STATUS);
    }

    // ── the target and the red line, in a few words ─────────────────────

    public function test_the_target_and_the_red_line_are_written_on_one_line(): void
    {
        $targets = app(RiskTargets::class);

        $this->assertSame('over 20%', $targets->redLine('turnover'));
        $this->assertSame('Target under 15% · red line over 20% (any team over 25%)', $targets->line('turnover'));
        $this->assertSame('under 80%', $targets->redLine('retention'));
        $this->assertSame('Target over 85% · red line under 80%', $targets->line('retention'));
        $this->assertSame('Target over 3 years · red line under 2 years', $targets->line('tenure'));
    }

    public function test_a_measure_with_no_target_number_has_no_line(): void
    {
        $targets = app(RiskTargets::class);

        $this->assertNull($targets->redLine('revenue_per_employee'));
        $this->assertNull($targets->line('revenue_per_employee'));
    }

    public function test_a_changed_target_changes_the_line_and_the_red_line(): void
    {
        app(RiskTargets::class)->save('turnover', ['green_high' => '10', 'red_high' => '12', 'team_red_high' => '30'], 101);

        $this->assertSame('Target under 10% · red line over 12% (any team over 30%)', app(RiskTargets::class)->line('turnover'));
    }

    // ── on the scorecard ────────────────────────────────────────────────

    private function company(): void
    {
        foreach ([[1, '2020-01-01'], [2, '2021-06-01'], [3, '2019-03-01'], [4, '2018-01-01']] as [$id, $hired]) {
            $this->addStaff(['id' => $id, 'full_names' => "STAFF {$id}", 'hire_date' => $hired, 'department_id' => 1]);
            $this->addContract($id, 80000);
        }
        // Two leave in the year, so turnover is far over its red line
        $this->addStaff(['id' => 5, 'full_names' => 'LEFT ONE', 'hire_date' => '2020-01-01', 'current_status_id' => 3, 'department_id' => 1]);
        $this->addStaff(['id' => 6, 'full_names' => 'LEFT TWO', 'hire_date' => '2020-01-01', 'current_status_id' => 3, 'department_id' => 1]);
        DB::table('sys_staff')->where('id', 5)->update(['exit_date' => '2026-05-15']);
        DB::table('sys_staff')->where('id', 6)->update(['exit_date' => '2026-07-31']);
    }

    private function card(): array
    {
        return app(RiskMetrics::class)->scorecard(RiskPeriod::yearToDate())['metrics'];
    }

    public function test_every_metric_has_a_rank_that_follows_its_status(): void
    {
        $this->company();

        foreach ($this->card() as $key => $metric) {
            $expected = match ($metric['status']) {
                'green' => 'low',
                'red' => 'critical',
                'amber' => null, // medium or high, below
                default => null,
            };
            if ($metric['status'] === 'amber') {
                $this->assertContains($metric['rank'], ['medium', 'high'], $key);

                continue;
            }
            $this->assertSame($expected, $metric['rank'], "{$key} is {$metric['status']}");
        }
    }

    public function test_the_rank_counts_add_up_to_the_metrics(): void
    {
        $this->company();
        $card = $this->card();

        $counts = RiskMetrics::rankCounts($card);

        $this->assertSame(count($card), array_sum($counts));
        $this->assertSame(['critical', 'high', 'medium', 'low', 'info', 'grey'], array_keys($counts));
        $this->assertSame(collect($card)->where('status', 'red')->count(), $counts['critical']);
        $this->assertSame(collect($card)->where('status', 'amber')->count(), $counts['high'] + $counts['medium']);
    }

    public function test_the_formula_is_shown_with_the_real_figures(): void
    {
        $this->company();
        $card = $this->card();

        $this->assertMatchesRegularExpression('~^2 ÷ [\d.]+ × 100 = [\d.]+%, × 1\.11 for a whole year = [\d.]+%$~u', $card['turnover']['working']);
        $this->assertMatchesRegularExpression('~^\(\d+ − 2\) ÷ \d+ × 100 = [\d.]+%$~u', $card['retention']['working']);
        $this->assertSame('Target under 15% · red line over 20% (any team over 25%)', $card['turnover']['target_line']);
        $this->assertSame('over 20%', $card['turnover']['red_line']);
        $this->assertSame('critical', $card['turnover']['rank'], 'two of six staff left in the year: past the red line');
    }

    public function test_a_measure_that_cannot_be_worked_out_has_no_rank_and_no_working(): void
    {
        $this->company();
        $card = $this->card();

        $this->assertSame('grey', $card['hc_roi']['status']);
        $this->assertNull($card['hc_roi']['rank']);
        $this->assertNull($card['hc_roi']['working']);
    }

    public function test_every_working_that_is_given_shows_its_sum(): void
    {
        $this->company();

        foreach ($this->card() as $key => $metric) {
            if ($metric['working'] === null) {
                continue;
            }
            $this->assertStringContainsString('=', $metric['working'], "{$key} shows how the figure comes about");
        }
    }
}
