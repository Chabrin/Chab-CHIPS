<?php

return [
    // Staff who hold one of these positions are the HR staff for the HR-to-employee ratio and the HR cost per employee (each counted as one
    // full-time equivalent). HR said the HR Manager is the only one.
    'hr_positions' => ['Operations & HR Manager'],

    // The compliance checklist looks this many days ahead for contracts and work permits that are about to run out.
    'expiry_window_days' => (int) env('RISK_EXPIRY_WINDOW_DAYS', 60),

    // A team (department) smaller than this many people on average does not turn the turnover metric red by itself. 1 means every team counts,
    // exactly as the document words it. Raise it if one person leaving a very small team keeps raising the alarm.
    'team_minimum_headcount' => (float) env('RISK_TEAM_MINIMUM_HEADCOUNT', 1),

    // Staff statuses counted as employed (Active, Suspended, On Leave). Terminated (3) staff have left.
    'employed_statuses' => [1, 2, 4],
];
