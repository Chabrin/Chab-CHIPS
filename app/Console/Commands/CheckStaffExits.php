<?php

namespace App\Console\Commands;

use App\Services\Exits\ExitClearanceNotice;
use App\Services\Exits\StaffExits;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The daily staff exit check: the login of anyone whose last working day has passed is switched off (even if HR has not completed the exit
 * yet), and HR gets a bell once when an exit is ready to complete. It also tells HR when the days a person was given to clear (the notice to
 * clear, for Absconded) are nearly over and when they are over. The bell only: nothing is emailed.
 */
class CheckStaffExits extends Command
{
    protected $signature = 'hr:check-staff-exits {--dry-run : Show what would happen without changing anything}';

    protected $description = 'Switch off the logins of staff whose last working day has passed, and tell HR when an exit is ready to complete';

    public function handle(StaffExits $exits, ExitClearanceNotice $notices): int
    {
        if (!Schema::hasColumn('hr_employment_termination', 'exit_status')) {
            $this->warn('The staff exit fields are not there yet. Run the migrations first.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $result = $exits->runDaily(null, $dryRun);
        $reminders = $notices->remind(null, $dryRun);

        $this->info(($dryRun ? 'Preview, nothing changed. ' : '')
            . "Logins switched off: {$result['blocked']} exit(s) past the last working day. Ready to complete (HR told): {$result['ready']}."
            . " Notice to clear: {$reminders['soon']} ending soon, {$reminders['over']} with the days over (HR told).");

        return self::SUCCESS;
    }
}
