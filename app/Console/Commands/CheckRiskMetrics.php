<?php

namespace App\Console\Commands;

use App\Services\Risk\RiskCommittee;
use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use App\Services\Risk\RiskRank;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The daily Risk and Compliance check: the year-to-date scorecard is worked out, and HR, the Directors and the Risk Committee get one bell alert
 * naming the Critical risks (past the red line) with the figure, the red line and what to do, so a member who cannot open the scorecard still has
 * what they need (updated while unread, once a day at most, cleared when none is Critical). It also saves last month's figures when they have not
 * been saved yet, so a past month does not change when records are edited later. The bell only: nothing is emailed.
 */
class CheckRiskMetrics extends ExpiryReminderCommand
{
    protected $signature = 'risk:check-metrics {--dry-run : Show what would be said without saving any alert or snapshot}';

    protected $description = 'Alert HR, the Directors and the Risk Committee in the bell when a Risk and Compliance metric is Critical, and save last month\'s figures';

    public function handle(): int
    {
        if (!Schema::hasTable('risk_metric_snapshots')) {
            $this->warn('The Risk and Compliance tables are not there yet. Run the migrations first.');

            return self::SUCCESS;
        }
        if (!$this->option('dry-run')) {
            $this->saveLastMonth();
        }

        return parent::handle();
    }

    private function saveLastMonth(): void
    {
        $metrics = app(RiskMetrics::class);
        $last = CarbonImmutable::today()->subMonthNoOverflow()->format('Y-m');
        if (!$metrics->hasSnapshot($last)) {
            $count = $metrics->snapshot($last);
            $this->info("Saved the figures of {$last} ({$count} metrics).");
        }
    }

    /** HR and the Directors, and the members of the Risk Committee who have a working login. */
    protected function recipients(): Collection
    {
        return parent::recipients()->merge(app(RiskCommittee::class)->users())->unique('id')->values();
    }

    protected function summary(): array
    {
        $card = app(RiskMetrics::class)->scorecard(RiskPeriod::yearToDate());
        $counts = RiskMetrics::counts($card['metrics']);
        $critical = collect($card['metrics'])->where('rank', RiskRank::CRITICAL)->values();
        $first = fn (?string $text) => trim((string) (preg_split('/(?<=[.!?])\s/', trim((string) $text))[0] ?? ''), " .");

        return [
            'as_of' => $card['as_of']->toDateString(), 'red' => $critical->count(), 'amber' => $counts['amber'], 'names' => $critical->pluck('name')->all(),
            // What a committee member needs without opening the scorecard: the measure, its figure, the red line and what to do
            'items' => $critical->map(fn (array $metric) => [
                'name' => $metric['name'], 'figure' => trim(explode(' (', (string) $metric['display'], 2)[0]), 'red_line' => $metric['red_line'], 'todo' => $first($metric['action']),
            ])->all(),
        ];
    }

    protected function message(array $summary): ?string
    {
        if ($summary['red'] === 0) {
            return null;
        }
        $shown = array_slice($summary['items'], 0, 3);
        $more = $summary['red'] - count($shown);
        $lines = array_map(fn (array $item) => $item['name'] . ' ' . $item['figure'] . ($item['red_line'] ? ' (red line ' . $item['red_line'] . ')' : '') . ($item['todo'] ? '. To do: ' . $item['todo'] : ''), $shown);

        return $summary['red'] . ($summary['red'] === 1 ? ' critical risk' : ' critical risks') . ' on the Risk and Compliance scorecard (year to date). Escalate to the Risk Committee. '
            . implode(' | ', $lines) . ($more > 0 ? " | and {$more} more" : '') . '.';
    }

    protected function notificationType(): string
    {
        return 'RiskComplianceSummary';
    }

    protected function notificationTitle(): string
    {
        return 'Risk and Compliance';
    }

    protected function resolvedMessage(): string
    {
        return 'No Risk and Compliance metric is Critical now.';
    }

    protected function summaryLine(array $summary): string
    {
        return "Scorecard year to date: {$summary['red']} critical, {$summary['amber']} amber.";
    }

    protected function actionUrl(): string
    {
        return route('risk.scorecard', [], false);
    }
}
