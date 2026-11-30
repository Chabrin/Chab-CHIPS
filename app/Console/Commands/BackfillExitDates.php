<?php

namespace App\Console\Commands;

use App\Services\Risk\ExitDates;
use App\Services\Risk\Workforce;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Proposes an exit date for staff marked Terminated who have none: the end of the month of their last payslip, else the end of their last
 * contract. A preview by default; --apply records those dates so HR can confirm or correct them under Risk and Compliance > Exit Dates.
 * Nobody with a recorded exit date is touched, and a date found nowhere is never invented.
 */
class BackfillExitDates extends Command
{
    protected $signature = 'risk:backfill-exit-dates {--apply : Record the proposed dates (otherwise only a preview is shown)}';

    protected $description = 'Propose exit dates for Terminated staff from their last payslip or contract (preview unless --apply)';

    public function handle(ExitDates $exits): int
    {
        if (!Schema::hasColumn('sys_staff', 'exit_date')) {
            $this->error('The exit date column is not there yet. Run the migrations first.');

            return self::FAILURE;
        }

        $pending = $exits->rows('needs_confirming')->filter(fn ($p) => in_array($p['end_source'], [Workforce::SOURCE_PAYSLIP, Workforce::SOURCE_CONTRACT], true));
        $unknown = $exits->rows('unknown')->count();
        $bySource = $pending->groupBy('end_source')->map->count();

        $this->info("Terminated staff with an estimated exit date: {$pending->count()}"
            . ($bySource->isEmpty() ? '' : ' (' . $bySource->map(fn ($n, $source) => "{$n} from the {$source}")->implode(', ') . ')') . ".");
        $this->info("Terminated staff with nothing to estimate from: {$unknown}. They stay undated until HR enters a date.");

        if (!$this->option('apply')) {
            $this->line('Preview only. Run with --apply to record these dates.');
            foreach ($pending->take(10) as $person) {
                $this->line(sprintf('  %-8s %-32s %s (%s)', $person['number'], mb_substr($person['name'], 0, 32), $person['end']->format('Y-m-d'), $person['end_source']));
            }
            if ($pending->count() > 10) {
                $this->line('  ... and ' . ($pending->count() - 10) . ' more.');
            }

            return self::SUCCESS;
        }

        $written = $exits->acceptEstimates($pending->pluck('id')->all());
        $this->info("Recorded {$written} proposed exit dates. They stay marked as proposals until HR confirms or corrects them under Risk and Compliance > Exit Dates.");

        return self::SUCCESS;
    }
}
