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

    // Told when an exit needs attention (bell only, nothing is emailed)
    'hr_roles' => ['hr_manager', 'directors'],

    // Also told when an exit is completed, for the final pay
    'accounts_roles' => ['accountant', 'chief_accountant'],
];
