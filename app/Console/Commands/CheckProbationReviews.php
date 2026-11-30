<?php

namespace App\Console\Commands;

use App\Services\ProbationReviews;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The daily probation reminders (UAT A4): a month before probation ends, then weekly and at 14 and 7 days, until a review meeting date is
 * entered; and an alert once an end date has passed with no decision. The bell only: nothing is emailed.
 */
class CheckProbationReviews extends Command
{
    protected $signature = 'hr:check-probation-reviews {--dry-run : Show how many reminders are due without sending any}';

    protected $description = 'Remind HR, the Directors and line managers about probation reviews that are due or overdue';

    public function handle(ProbationReviews $probation): int
    {
        if (!Schema::hasTable('hr_probation_reviews')) {
            $this->warn('The probation tables are not there yet. Run the migrations first.');

            return self::SUCCESS;
        }

        $result = $probation->sendReminders(null, (bool) $this->option('dry-run'));

        $this->info(($this->option('dry-run') ? 'Preview, nothing sent. ' : '')
            . "Reminders due today: {$result['due']} review(s) coming up, {$result['overdue']} overdue. Bell alerts sent: {$result['alerts']}.");

        return self::SUCCESS;
    }
}
