<?php

namespace App\Console\Commands;

use App\Services\StaffPermitExpiry;

/**
 * Tell the HR Manager and the Directors, in the bell, about work permits and Alien IDs that are about to run out or already have.
 * One summary each: it is updated while it is unread, and cleared when nothing needs attention any more.
 */
class CheckExpiringWorkPermits extends ExpiryReminderCommand
{
    protected $signature = 'hr:check-expiring-permits {--dry-run : Show the summary without saving notifications}';

    protected $description = 'Remind HR Managers and Directors about work permits that expire soon or have expired';

    protected function summary(): array
    {
        return app(StaffPermitExpiry::class)->summary();
    }

    protected function message(array $summary): ?string
    {
        return app(StaffPermitExpiry::class)->message($summary);
    }

    protected function notificationType(): string
    {
        return 'WorkPermitExpirySummary';
    }

    protected function notificationTitle(): string
    {
        return 'Work permits';
    }

    protected function resolvedMessage(): string
    {
        return 'No work permits need attention now.';
    }

    protected function summaryLine(array $summary): string
    {
        return "Work permits: {$summary['expired']} expired; {$summary['due_14']} within 14 days; {$summary['due_30']} within 30 days; {$summary['due_60']} within " . StaffPermitExpiry::WINDOW_DAYS . ' days.';
    }
}
