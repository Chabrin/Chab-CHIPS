<?php

namespace App\Console\Commands;

use App\Services\StaffDisabilityExpiry;

/**
 * Tell the HR Manager and the Directors, in the bell, about tax exemption certificates (for staff with a disability) that are about to
 * run out or already have, and about staff marked as having a disability whose certificate date is not recorded. Same behaviour as the
 * work permit reminder: one summary each, updated while unread, cleared when nothing needs attention.
 */
class CheckExpiringDisabilityCertificates extends ExpiryReminderCommand
{
    protected $signature = 'hr:check-expiring-disability-certificates {--dry-run : Show the summary without saving notifications}';

    protected $description = 'Remind HR Managers and Directors about tax exemption certificates that expire soon, have expired or are missing';

    protected function summary(): array
    {
        return app(StaffDisabilityExpiry::class)->summary();
    }

    protected function message(array $summary): ?string
    {
        return app(StaffDisabilityExpiry::class)->message($summary);
    }

    protected function notificationType(): string
    {
        return 'DisabilityCertificateExpirySummary';
    }

    protected function notificationTitle(): string
    {
        return 'Tax exemption certificates';
    }

    protected function resolvedMessage(): string
    {
        return 'No tax exemption certificates need attention now.';
    }

    protected function summaryLine(array $summary): string
    {
        return "Tax exemption certificates: {$summary['expired']} expired; {$summary['due_14']} within 14 days; {$summary['due_30']} within 30 days; {$summary['due_60']} within " . StaffDisabilityExpiry::WINDOW_DAYS . " days; {$summary['missing']} with no date recorded.";
    }
}
