<?php

/*
 * Staff exits (Human Resource > Employee Termination): the settings HR agreed on 11 Dec 2026.
 */
return [
    // The notice expected before the last working day. Shorter notice is shown to HR (it can be paid in lieu); it does not stop the exit.
    'notice_months' => 1,

    // Ending employment during or at the end of probation needs less notice
    'probation_notice_days' => 7,

    // How far ahead a last working day can be set (a retirement can be planned months ahead)
    'max_days_ahead' => 366,

    // Final dues: the monthly basic is divided by this to get the daily rate for leave, notice and severance
    'dues_days_divisor' => 30,

    // The name on the Certificate of Service
    'company_name' => env('EXITS_COMPANY_NAME', 'Chabrin Agencies Ltd'),

    // The notice to clear, for a way of leaving that sends one (Absconded): the person is emailed to come and clear. They have this many days,
    // counted from the day the notice goes out, and HR is told by bell this many days before they end.
    'clearance_notice_days' => 14,
    'clearance_notice_remind_days' => 3,
    // Where the person should go, added to the end of the notice email (the HR office address or number). Left empty, the line is left out.
    'clearance_notice_contact' => env('EXITS_NOTICE_CONTACT'),

    // Told when an exit needs attention (bell only; the only email is the notice to clear, sent to the person leaving)
    'hr_roles' => ['hr_manager', 'directors'],

    // Also told when an exit is completed, for the final pay
    'accounts_roles' => ['accountant', 'chief_accountant'],
];
