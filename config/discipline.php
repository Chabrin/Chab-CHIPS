<?php

/*
 * The disciplinary process (HR's "Employee Disciplinary Process"). The defaults are HR's numbers; the variables exist so that the waiting periods
 * can be shortened while testing on a developer's machine. Never shorten them on the live system: they are the employee's rights.
 */
return [
    // The least time the employee has to answer a show cause letter, counted from the moment it is issued
    'response_hours' => (int) env('DISCIPLINE_RESPONSE_HOURS', 48),

    // Working days the employee has to appeal, counted from the day the decision is recorded (weekends and public holidays are not counted)
    'appeal_working_days' => (int) env('DISCIPLINE_APPEAL_DAYS', 7),

    // The smallest disciplinary committee, the chairperson included
    'min_committee' => (int) env('DISCIPLINE_MIN_COMMITTEE', 3),

    // Working days a case at a department may go without moving before it goes to HR by itself. Time spent waiting for the employee's answer,
    // for the hearing date or for the appeal window to close does not count.
    'head_idle_working_days' => (int) env('DISCIPLINE_HEAD_IDLE_DAYS', 7),
];
