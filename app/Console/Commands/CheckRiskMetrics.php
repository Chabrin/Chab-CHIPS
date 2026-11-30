<?php

namespace App\Console\Commands;

use App\Services\Risk\RiskMetrics;
use App\Services\Risk\RiskPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * The daily Risk and Compliance check: the year-to-date scorecard is worked out, and HR and the Directors get one bell alert naming the metrics
 * that are red (updated while unread, once a day at most, cleared when none is red). It also saves last month's figures when they have not
 * been saved yet, so a past month does not change when records are edited later. The bell only: nothing is emailed.
 */
class CheckRiskMetrics extends ExpiryReminderCommand
{
    protected $signature = 'risk:check-metrics {--dry-run : Show what would be said without saving any alert or snapshot}';

    protected $description = 'Alert HR and the Directors in the bell when Risk and Compliance metrics are red, and save last month\'s figures';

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

    protected function summary(): array
    {
        $card = app(RiskMetrics::class)->scorecard(RiskPeriod::yearToDate());
        $counts = RiskMetrics::counts($card['metrics']);
        $red = collect($card['metrics'])->where('status', RiskMetrics::RED)->pluck('name')->values()->all();

        return ['as_of' => $card['as_of']->toDateString(), 'red' => count($red), 'amber' => $counts['amber'], 'names' => $red];
    }

    protected function message(array $summary): ?string
    {
        if ($summary['red'] === 0) {
            return null;
        }
        $shown = array_slice($summary['names'], 0, 4);
        $more = $summary['red'] - count($shown);

        return $summary['red'] . ($summary['red'] === 1 ? ' metric is' : ' metrics are') . ' red on the Risk and Compliance scorecard (year to date): '
            . implode(', ', $shown) . ($more > 0 ? " and {$more} more" : '') . '. Open the scorecard to see what is behind them.';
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
        return 'No Risk and Compliance metric is red now.';
    }

    protected function summaryLine(array $summary): string
    {
        return "Scorecard year to date: {$summary['red']} red, {$summary['amber']} amber.";
    }

    protected function actionUrl(): string
    {
        return route('risk.scorecard', [], false);
    }
}
