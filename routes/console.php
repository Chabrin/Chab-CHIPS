<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    if (\Illuminate\Support\Facades\Schema::hasTable('unit_changes')) {
        app(\App\Services\UnitChangeService::class)->runDue();
        if (\Illuminate\Support\Facades\Schema::hasTable('cb_lease_escalation_notification_settings')) {
            app(\App\Services\UnitChangeService::class)->remindRentReviewers();
        }
    }
})->name('unit-changes:apply')->everyFiveMinutes()->timezone('Africa/Nairobi')->withoutOverlapping();

Schedule::command('staff:password-reminders')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

Schedule::command('hr:check-expiring-contracts')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Work permits and Alien IDs that expire soon or already have (HR Manager and Directors, in the bell)
Schedule::command('hr:check-expiring-permits')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Also catches transfers approved after the start of their effective date.
Schedule::command('property-transfers:remind-due')
    ->everyFiveMinutes()->timezone('Africa/Nairobi')->withoutOverlapping();

// Tax exemption certificates (staff with a disability) that expire soon, have expired, or have no date recorded (HR Manager and Directors, in the bell)
Schedule::command('hr:check-expiring-disability-certificates')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Probation reviews: a month before probation ends (then weekly, and at 14 and 7 days) until a meeting date is entered, and when an end date passes with no decision (bell only)
Schedule::command('hr:check-probation-reviews')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Staff exits: switch off the login the day after the last working day, and tell HR once an exit is ready to complete (bell only)
Schedule::command('hr:check-staff-exits')
    ->dailyAt('00:30')->timezone('Africa/Nairobi')->withoutOverlapping();

// Disciplinary cases at a department that have not moved for 7 working days go to HR (bell only)
Schedule::command('discipline:escalate-stalled')
    ->dailyAt('07:00')->timezone('Africa/Nairobi')->withoutOverlapping();

// Risk and Compliance: a bell alert for red metrics (HR Manager and Directors), and last month's figures saved once (bell only)
Schedule::command('risk:check-metrics')
    ->dailyAt('07:30')->timezone('Africa/Nairobi')->withoutOverlapping();

// Landlord returns past their due date and not paid: whoever holds them, and the total for HR Managers and Directors (bell only)
Schedule::command('returns:alert-overdue')
    ->dailyAt('08:00')->timezone('Africa/Nairobi')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => \App\Services\SupportClock::scan())->name('support-escalation')->everyFiveMinutes()->withoutOverlapping();
