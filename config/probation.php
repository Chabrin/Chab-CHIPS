<?php

return [
    // The reminder starts this many months before the probation end date (UAT A4: one month before; for a 6-month probation that is the end of month 5).
    'reminder_lead_months' => (int) env('PROBATION_REMINDER_LEAD_MONTHS', 1),

    // Until a review meeting date is entered the reminder repeats every this many days, and again on each of the "final" days left.
    'repeat_days' => (int) env('PROBATION_REMINDER_REPEAT_DAYS', 7),
    'final_days_left' => [14, 7],

    // Probation can be extended only with the employee's signed agreement, by at most this many months at a time, and the total (the
    // first period plus every extension) can never be longer than the maximum. These follow the HR document (Employment Act, section 42).
    'max_extension_months' => (int) env('PROBATION_MAX_EXTENSION_MONTHS', 6),
    'max_total_months' => (int) env('PROBATION_MAX_TOTAL_MONTHS', 12),

    // A review meeting only counts as held when the employee was there. If they did not come, HR records that the meeting did not take place
    // and sets a new date. Set to false to allow a meeting without the employee to be recorded as held.
    'employee_must_attend' => (bool) env('PROBATION_EMPLOYEE_MUST_ATTEND', true),

    // Ending employment during probation needs at least this many days' written notice, or the same number of days' pay instead.
    'notice_days' => (int) env('PROBATION_NOTICE_DAYS', 7),

    // The "no probation recorded" list looks at contracts that began within this many months.
    'look_back_months' => (int) env('PROBATION_LOOK_BACK_MONTHS', 12),
];
