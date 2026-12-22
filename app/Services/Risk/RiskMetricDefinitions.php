<?php

namespace App\Services\Risk;

/**
 * The metrics of HR's "HR METRICS" document, each with its formula as the document writes it, the numbers it is judged against, and what the
 * document says to do when it is off target. The formulas are kept exactly as written: where one looks odd (retention, the repeated overtime rate)
 * it carries a "formula note" and is not changed.
 *
 * How a figure is judged ("shape"):
 *   lower    green when under green_high, red when over red_high, amber between   (turnover: also red when any team is over team_red_high)
 *   higher   green when over green_low, red when under red_low, amber between
 *   band     green from green_low to green_high, red below red_low or above red_high (a null red limit never turns it red), amber otherwise
 *   change   green while the month-over-month change stays within green_high percent, red beyond it
 *   season   annual leave: red over red_high; from 30 Sep red under red_low (and for the rest of the year); from 30 Nov amber until green_low
 *   info     shown, not judged (the document gives no number)
 */
class RiskMetricDefinitions
{
    public const GROUPS = [
        'recruitment' => 'Talent acquisition and recruitment',
        'retention' => 'Retention and turnover',
        'operations' => 'Workforce operations and health',
        'financial' => 'Learning and financial impact',
        'leave' => 'Leave management',
    ];

    public const SHAPE_FIELDS = [
        'lower' => ['green_high' => 'Green when under', 'red_high' => 'Red when over'],
        'higher' => ['green_low' => 'Green when over', 'red_low' => 'Red when under'],
        'band' => ['green_low' => 'Green from', 'green_high' => 'Green up to', 'red_low' => 'Red when under', 'red_high' => 'Red when over'],
        'change' => ['green_high' => 'Green while the monthly change is within'],
        'season' => ['green_low' => 'Green by 30 Nov at', 'red_low' => 'Red by 30 Sep under', 'red_high' => 'Red when over'],
        'info' => [],
    ];

    /**
     * Each metric in everyday words, for people who do not know the HR terms: the question it answers and what it counts.
     * This is only for reading the scorecard; the formulas above stay exactly as HR wrote them.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PLAIN = [
        'cost_per_hire' => ['What does each new hire cost us?', 'What we spend on recruiting, compared with the new person\'s yearly pay.'],
        'probation_failure' => ['Are new hires leaving too soon?', 'Of the people we hired in this period, how many left within their first 6 months.'],
        'time_to_hire' => ['How fast do we fill a job?', 'The days from a candidate applying to accepting our offer.'],
        'offer_acceptance' => ['Do people say yes to our job offers?', 'Of the offers we make, how many are accepted.'],
        'turnover' => ['Are people leaving too fast?', 'Of every 100 staff, how many left in a year.'],
        'average_headcount' => ['Is the size of the team changing fast?', 'The average number of staff, and whether it moved by more than 10% in a month.'],
        'tenure' => ['How long do people stay with us?', 'The average years of service of the staff we have now.'],
        'job_satisfaction' => ['Are staff happy at work?', 'The share of staff who score us 4 or 5 out of 5 in a survey.'],
        'retention' => ['Are we keeping our people?', 'The staff we have at the end of the period, after those who left, compared with the start.'],
        'early_turnover' => ['Are new people leaving in their first year?', 'Of the people we hired, how many left before completing one year.'],
        'absenteeism' => ['How much work time is lost to absence?', 'The days staff were absent, out of all the days they were meant to work.'],
        'hr_ratio' => ['Do we have enough HR staff?', 'How many HR staff there are for every 100 employees.'],
        'employee_normal_hours' => ['How many hours should one employee work?', 'HR\'s standard: 52 hours a week over 6 days, 226 a month over 4 weeks, 2,711 a year over 52 weeks.'],
        'normal_hours' => ['How many hours is the team expected to work?', 'The total normal working hours of all staff. It is the base for the overtime figures.'],
        'overtime_hours_pct' => ['Is overtime getting too high?', 'Overtime hours as a share of normal working hours.'],
        'capacity' => ['Are staff over- or under-used?', 'The hours actually worked, compared with the most they are allowed to work.'],
        'overtime_pay_pct' => ['Is overtime costing too much?', 'Overtime pay as a share of the whole payroll.'],
        'hr_cost_per_employee' => ['What does HR cost for each person?', 'The total cost of the HR department divided by the number of staff.'],
        'revenue_per_employee' => ['How much income does each person bring in?', 'Our total income divided by the average number of staff.'],
        'hc_roi' => ['Do our people costs pay off?', 'Roughly what we get back for each shilling spent on our people.'],
        'health_cost' => ['What does staff health cover cost?', 'Medical insurance and work-injury cover, for each person covered.'],
        'training_spend' => ['How much do we spend on training?', 'The total training cost divided by the average number of staff.'],
        'training_roi' => ['Is training worth the money?', 'What we gained from training, compared with what it cost.'],
        'leave_utilisation' => ['Are staff taking their leave?', 'The leave days taken, out of the days staff are allowed this year.'],
        'leave_liability' => ['How much unused leave do we owe?', 'The money value of the leave days staff have not yet taken.'],
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'cost_per_hire' => [
                'group' => 'recruitment', 'name' => 'Cost per Hire', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => '(Internal recruitment costs + External recruitment costs) ÷ Total number of new hires in the period',
                'judged_on' => 'Cost per hire as a percentage of the new hires\' average gross annual salary.',
                'targets' => ['green_high' => 15, 'red_high' => 20],
                'target_text' => 'The investment should not exceed 15 to 20% of the target role\'s gross annual salary.',
                'action' => 'Audit sourcing channels and pivot from external recruitment agencies to direct talent pipelines or local professional networks.',
                'needs' => 'Recruitment costs, typed in Finance Inputs because the system has no recruitment record, and at least one new hire in the period.',
            ],
            'probation_failure' => [
                'group' => 'recruitment', 'name' => 'New Hire Probationary Failure Rate', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Number of new hires terminated or resigned during probation ÷ Total new hires onboarded in the period × 100',
                'judged_on' => 'Hires in the period who left within 180 days of starting.',
                'targets' => ['green_high' => 10, 'red_high' => 15],
                'target_text' => 'Target is under 10%. A rate over 15% indicates poor job preview accuracy or misaligned screening criteria.',
                'action' => 'Standardise job descriptions, cross-verify credentials and implement formal week-one orientation checkpoints.',
                'needs' => 'Hire dates and exit dates, and at least one new hire in the period.',
            ],
            'time_to_hire' => [
                'group' => 'recruitment', 'name' => 'Time to Hire', 'unit' => 'days', 'shape' => 'lower',
                'formula' => 'Date of offer acceptance − Date candidate applied',
                'judged_on' => 'Average days from application to accepted offer.',
                'targets' => ['green_high' => 25, 'red_high' => null],
                'target_text' => 'Target under 25 days for specialised office roles and under 14 days for vital roles such as field officers and zone managers; over 21 days for vital roles needs action.',
                'action' => 'Implement an active pre-vetted local talent pool to prevent properties being neglected or rental collections lost.',
                'needs' => 'Application and offer dates (a recruitment log, not built yet).',            ],
            'offer_acceptance' => [
                'group' => 'recruitment', 'name' => 'Offer Acceptance Rate', 'unit' => 'percent', 'shape' => 'higher',
                'formula' => 'Accepted job offers ÷ Total job offers extended × 100',
                'judged_on' => 'Offers accepted out of offers made.',
                'targets' => ['green_low' => 85, 'red_low' => 75],
                'target_text' => 'Target is over 85%. Below 75% indicates uncompetitive compensation or unfavourable working conditions.',
                'action' => 'Conduct compensation and benefits benchmarking and review basic-to-allowance structures to ensure market parity.',
                'needs' => 'Offers made and accepted (a recruitment log, not built yet).',
            ],
            'turnover' => [
                'group' => 'retention', 'name' => 'Employee Turnover Rate', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Total number of departures during the period ÷ Average headcount during the period × 100',
                'judged_on' => 'The annualised rate (a part-year figure is scaled up to a year).',
                'targets' => ['green_high' => 15, 'red_high' => 20, 'team_red_high' => 25],
                'target_text' => 'Target is under 15% annualised. Over 20% overall, or 25% within a team, triggers an immediate retention audit.',
                'action' => 'Run a retention audit. High turnover in vital property management roles destabilises tenant-landlord relationships and drives up vendor costs.',
                'needs' => 'Exit dates for staff who left (from Employee Termination) and hire dates.',
            ],
            'average_headcount' => [
                'group' => 'retention', 'name' => 'Average Headcount', 'unit' => 'count', 'shape' => 'change',
                'formula' => '(Total headcount at start + Total headcount at end) ÷ 2',
                'judged_on' => 'The month-over-month change in headcount.',
                'targets' => ['green_high' => 10],
                'target_text' => 'Serves as a scaling denominator. A change of more than 10% month over month needs checking with finance against the approved portfolio management budgets.',
                'action' => 'Synchronise with finance to check the variance against approved budgets.',
                'needs' => 'Hire dates and exit dates.',
            ],
            'tenure' => [
                'group' => 'retention', 'name' => 'Length of Service (Tenure)', 'unit' => 'years', 'shape' => 'higher',
                'formula' => '(Current assessment date − Employee\'s hire date) ÷ 365, averaged over the staff employed',
                'judged_on' => 'Average years of service of the staff employed at the end of the period.',
                'targets' => ['green_low' => 3, 'red_low' => 2],
                'target_text' => 'A healthy benchmark is over 3 years for core functions. A downward trend below 2 years implies limited internal growth pathways or localised management friction.',
                'action' => 'Structural career mapping and leadership training.',
                'needs' => 'Hire dates.',
            ],
            'job_satisfaction' => [
                'group' => 'retention', 'name' => 'Job Satisfaction Rate', 'unit' => 'percent', 'shape' => 'higher',
                'formula' => 'Number of employees who rate ≥ 4 on a 5-point Likert scale ÷ Total number of survey respondents × 100',
                'judged_on' => 'Respondents rating 4 or 5.',
                'targets' => ['green_low' => 80, 'red_low' => 70],
                'target_text' => 'Target is over 80% satisfaction. Below 70% in any department or overall schedules focus groups.',
                'action' => 'Schedule focus groups to separate systemic issues from localised leadership or workload bottlenecks.',
                'needs' => 'Survey responses (a survey tool, not built yet).',            ],
            'retention' => [
                'group' => 'retention', 'name' => 'Employee Retention Rate', 'unit' => 'percent', 'shape' => 'higher',
                'formula' => '(Headcount at end of the period − Number of departures in the period) ÷ Headcount at start of period × 100',
                'judged_on' => 'The figure for the period, against the annual target.',
                'targets' => ['green_low' => 85, 'red_low' => 80],
                'target_text' => 'Target is over 85% annually. A drop below 80% requires an extensive review of the organisational culture, incentive structures and workplace tools.',
                'action' => 'Review organisational culture, incentive structures and the workplace tools given to frontline employees.',
                'needs' => 'Exit dates and hire dates.',
                'formula_note' => 'The end headcount still includes people hired during the period, so the figure can go over 100%.',
            ],
            'early_turnover' => [
                'group' => 'retention', 'name' => 'Early Turnover Rate', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Leavers with < 1 year of service ÷ Total hires during the period × 100',
                'judged_on' => 'Leavers in the period with under a year of service, over hires in the period.',
                'targets' => ['green_high' => 12, 'red_high' => 15],
                'target_text' => 'Target is under 12%. Over 15% means overhaul the onboarding workflow.',
                'action' => 'Overhaul the onboarding workflow, introduce structured peer mentorship and re-verify candidate job previews during recruitment.',
                'needs' => 'Exit dates, hire dates, and at least one hire in the period.',
            ],
            'absenteeism' => [
                'group' => 'operations', 'name' => 'Employee Absenteeism Rate', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Total absent days ÷ (Average headcount × Total workdays scheduled) × 100',
                'judged_on' => 'Scheduled workdays with no attendance and no approved leave, for staff with attendance records.',
                'targets' => ['green_high' => 3, 'red_high' => 5],
                'target_text' => 'Target is under 3%. Over 5% needs wellness evaluations and strict compliance with Section 30 of the Employment Act 2007 (medical certificates for sick leave).',
                'action' => 'Conduct wellness evaluations and enforce Section 30 of the Employment Act 2007. Address burnout risks in high-pressure field roles.',
                'needs' => 'Daily attendance records.',
            ],
            'hr_ratio' => [
                'group' => 'operations', 'name' => 'HR-to-Employee Ratio', 'unit' => 'ratio', 'shape' => 'band',
                'formula' => 'Total number of HR full-time equivalents ÷ Total number of corporate full-time equivalents × 100',
                'judged_on' => 'HR staff per 100 employees (each person counted as one full-time equivalent).',
                'targets' => ['green_low' => 1.0, 'green_high' => 1.5, 'red_low' => 0.8, 'red_high' => null],
                'target_text' => 'The standard corporate benchmark is 1.0 to 1.5. Below 0.8 indicates an overstretched HR team.',
                'action' => 'Implement self-service HR software modules for site staff.',
                'needs' => 'Staff holding an HR position (set in config/risk.php).',
            ],
            'employee_normal_hours' => [
                'group' => 'operations', 'name' => 'Employee Normal Work Hours', 'unit' => 'hours', 'shape' => 'info',
                'formula' => '52 hours per week spread across 6 working days; 226 hours per month spread across 4 weeks; 2,711 hours per year spread across 52 weeks',
                'judged_on' => 'Not judged. These are the standard hours for one employee.',
                'targets' => [],
                'target_text' => 'No target: this is the standard for one employee\'s working hours.',
                'action' => '',
                'needs' => 'Nothing: these are fixed standard hours.',
                'formula_note' => '226 hours a month and 2,711 hours a year do not match 52 hours a week exactly (4 weeks give 208; 52 weeks give 2,704). The other hours figures use the working calendar (weekdays 8 to 5, Saturday 9 to 4, public holidays not counted), where a full week is 52 hours.',
            ],
            'normal_hours' => [
                'group' => 'operations', 'name' => 'Organizational Normal Work Hours', 'unit' => 'hours', 'shape' => 'info',
                'formula' => 'Σ (Individual employee normal work hours)',
                'judged_on' => 'Normal hours of the staff in the period (weekdays 8 to 5, Saturday 9 to 4, public holidays not counted).',
                'targets' => [],
                'target_text' => 'No threshold: this is the base for overtime and capacity.',
                'action' => '',
                'needs' => 'Staff employed in the period.',
            ],
            'overtime_hours_pct' => [
                'group' => 'operations', 'name' => 'Overtime Utilization Rate', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Total overtime hours ÷ Organizational normal work hours × 100 (overtime hours = total hours worked − normal working hours)',
                'judged_on' => 'Overtime hours over normal hours, for staff with attendance records.',
                'targets' => ['green_high' => 5, 'red_high' => 10],
                'target_text' => 'Under 5% is optimal. Over 5% to 10% is a warning range. Over 10% triggers a hiring review or process audit.',
                'action' => 'Trigger a hiring review or process audit: this much overtime raises labour costs (1.5x / 2.0x premium pay) and signals burnout and turnover risk.',
                'needs' => 'Daily attendance records.',
            ],
            'capacity' => [
                'group' => 'operations', 'name' => 'Labour / Capacity Utilization Rate', 'unit' => 'percent', 'shape' => 'band',
                'formula' => 'Actual hours worked ÷ Contractual maximum work hours × 100',
                'judged_on' => 'Hours worked over maximum hours (taken as the normal hours until HR sets another maximum), for staff with attendance records.',
                'targets' => ['green_low' => 80, 'green_high' => 95, 'red_low' => 80, 'red_high' => 95],
                'target_text' => 'Over 80% is maximum efficiency. Under 80% is under-utilisation. Over 95% is over-utilisation; sustained use over 100% flags the 116-hour bi-weekly cap.',
                'action' => 'Under 80%: a hiring freeze or reduced temporary shifts. Over 95%: a capacity review or open immediate headcount.',
                'needs' => 'Daily attendance records.',
            ],
            'overtime_pay_pct' => [
                'group' => 'operations', 'name' => 'Overtime Percentage (pay)', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Total overtime pay ÷ Total payroll expense × 100',
                'judged_on' => 'Overtime pay as a share of gross payroll.',
                'targets' => ['green_high' => 8, 'red_high' => 12],
                'target_text' => 'Target is under 8% of total payroll. Over 12% is financially inefficient compared with additional part-time or shift-based staff.',
                'action' => 'Consider part-time or shift-based personnel instead of overtime.',
                'needs' => 'An overtime pay line in payroll (payroll has none yet).',
                'formula_note' => 'This one is about overtime pay. Overtime hours are shown as Overtime Utilization Rate.',
            ],
            'hr_cost_per_employee' => [
                'group' => 'financial', 'name' => 'Average Cost of HR per Employee', 'unit' => 'kes', 'shape' => 'info',
                'formula' => 'Total HR department salaries, benefits and operating expenses ÷ Total number of employees organisation-wide',
                'judged_on' => 'Annualised HR spend per head: HR staff gross pay from payroll plus HR operating expenses from Finance Inputs.',
                'targets' => [],
                'target_text' => 'No number: evaluate against annual revenue growth. If cost rises while headcount is stagnant, audit HR software efficiencies.',
                'action' => 'Audit HR software efficiencies and reduce manual administrative overhead.',
                'needs' => 'Staff holding an HR position and their payroll.',
            ],
            'revenue_per_employee' => [
                'group' => 'financial', 'name' => 'Revenue per Employee', 'unit' => 'kes', 'shape' => 'info',
                'formula' => 'Gross corporate revenue ÷ Average headcount',
                'judged_on' => 'Income over the average headcount. Income is the commission the Returns module records on approved and paid returns (master returns left out); a figure typed in Finance Inputs replaces it for that month.',
                'targets' => [],
                'target_text' => 'No number: should show positive growth year over year. A dip while headcount expands means lower productivity.',
                'action' => 'An asset-to-staff optimisation review.',
                'needs' => 'Commission recorded by the Returns module, or income typed in Finance Inputs.',
            ],
            'hc_roi' => [
                'group' => 'financial', 'name' => 'Human Capital ROI (HC-ROI)', 'unit' => 'ratio', 'shape' => 'higher',
                'formula' => '(Gross revenue − (Total operating expenses − Total human capital expenses)) ÷ Total human capital expenses',
                'judged_on' => 'Income is the commission from the Returns module. Human capital expenses are the gross payroll plus the employer\'s NSSF, Housing Levy and NITA (worked out from payroll), plus the health and WIBA premiums and training costs typed in Finance Inputs, unless a total is typed there.',
                'targets' => ['green_low' => 1.4, 'red_low' => 1.2],
                'target_text' => 'Target benchmark is over 1.4. Below 1.2 means labour expenditure is outpacing company profit margins.',
                'action' => 'Immediate structural reviews of commission rates or headcount structures.',
                'needs' => 'Total operating expenses, typed in Finance Inputs because the system does not record company expenses; income from the Returns module; and payroll for the period.',
            ],
            'health_cost' => [
                'group' => 'financial', 'name' => 'Health Care Costs per Employee', 'unit' => 'kes', 'shape' => 'info',
                'formula' => '(Total private health insurance costs + WIBA cover premiums) ÷ Total number of employees signed up for health care',
                'judged_on' => 'Annualised premiums per covered employee, from Finance Inputs.',
                'targets' => [],
                'target_text' => 'No number: budget against industry averages. Significant increases need restructured insurance tiers or a workplace safety review.',
                'action' => 'Restructure insurance tiers or review workplace safety compliance to lower WIBA claims and premiums.',
                'needs' => 'Premiums and the number of employees covered, typed in Finance Inputs because no insurance records exist in the system.',
            ],
            'training_spend' => [
                'group' => 'financial', 'name' => 'Training Spend per Employee', 'unit' => 'kes', 'shape' => 'info',
                'formula' => 'Total training costs ÷ Average number of employees',
                'judged_on' => 'Annualised training costs from Finance Inputs over the average headcount.',
                'targets' => [],
                'target_text' => 'No number: optimise by claiming NITA levy reimbursements and completing the mandatory compliance filings.',
                'action' => 'Use NITA levy reimbursements to offset training costs.',
                'needs' => 'Training costs, typed in Finance Inputs because training sessions are recorded without what they cost.',
            ],
            'training_roi' => [
                'group' => 'financial', 'name' => 'Training Return on Investment (ROI)', 'unit' => 'percent', 'shape' => 'higher',
                'formula' => '(Financial benefits from training − Total training cost) ÷ Total training cost × 100',
                'judged_on' => 'Training benefits and costs from Finance Inputs.',
                'targets' => ['green_low' => 20, 'red_low' => 0],
                'target_text' => 'Target is over a 20% positive return within 12 months after training. A negative or negligible return needs training aligned to business pain points.',
                'action' => 'Realign training modules with direct business pain points such as customer service, accounting systems or property management skills.',
                'needs' => 'Training costs and the financial benefits of training, typed in Finance Inputs. The benefit is a judgement the system cannot record, so this stays "Needs data" until it is typed.',
            ],
            'leave_utilisation' => [
                'group' => 'leave', 'name' => 'Annual Leave Utilization Rate', 'unit' => 'percent', 'shape' => 'season',
                'formula' => 'Total leave days taken ÷ Total leave days allocated × 100',
                'judged_on' => 'Annual leave taken since 1 January over the year\'s allocation, for the staff employed.',
                'targets' => ['green_low' => 95, 'red_low' => 50, 'red_high' => 100],
                'target_text' => 'Over 95% by the end of November each year. Under 50% by the end of quarter 3 needs mandatory leave scheduling. Over 100% needs an urgent audit of the leave policy.',
                'action' => 'Mandatory leave scheduling to prevent burnout and financial rollover; over 100%, an urgent audit of the leave policy.',
                'needs' => 'Leave records and hire dates.',
            ],
            'leave_liability' => [
                'group' => 'leave', 'name' => 'Leave Liability (Accrual)', 'unit' => 'percent', 'shape' => 'lower',
                'formula' => 'Sum of unutilised leave days per employee × Daily salary rate',
                'judged_on' => 'The liability as a percentage of annual payroll (basic pay of the staff employed × 12). Daily rate = monthly basic ÷ days in the month, as payroll works out a day. Annual payroll is the base until HR confirms.',
                'targets' => ['green_high' => 5, 'red_high' => 12],
                'target_text' => 'The document says under 5% of monthly payroll, and 12% accrued leave for "use it or lose it". Annual payroll is used as the base until HR confirms.',
                'action' => 'Enforce a "use it or lose it" policy to encourage 100% leave utilisation.',
                'needs' => 'Leave records and contract salaries.',
            ],
        ];
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
