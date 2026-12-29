<?php

namespace App\Console\Commands;

use App\Services\Discipline\DisciplineHandling;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The daily check on disciplinary cases at a department: one that has not moved for the working days allowed (7 by default) goes to HR. Time
 * spent waiting for the employee's answer, for the hearing date or for the appeal window to close does not count. The bell only.
 */
class EscalateStalledDisciplineCases extends Command
{
    protected $signature = 'discipline:escalate-stalled {--dry-run : Show which cases would go to HR without moving them}';

    protected $description = 'Pass disciplinary cases that have not moved at the department for too long to HR';

    public function handle(DisciplineHandling $handling): int
    {
        if (!Schema::hasColumn('discipline_cases', 'handling_level')) {
            $this->warn('The handling fields are not there yet. Run the migrations first.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $cases = $handling->escalateStalled($dryRun);
        $this->info(($dryRun ? 'Preview, nothing moved. ' : '') . count($cases) . ' case(s) ' . ($dryRun ? 'would go' : 'went') . ' to HR' . ($cases ? ': ' . implode(', ', $cases) : '') . '.');

        return self::SUCCESS;
    }
}
