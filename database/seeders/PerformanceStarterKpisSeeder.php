<?php

namespace Database\Seeders;

use App\Models\PerformanceKpi;
use App\Models\Position;
use Illuminate\Database\Seeder;

/**
 * Loads starter criteria for every position, for HR to check and switch on (Performance Review > KPIs).
 *
 * They are loaded SWITCHED OFF and marked as starters, so nothing changes in the next cycle until HR switches a position's set on
 * (otherwise every position with staff would suddenly get reviews). Each set has weights totalling 100. Where the system can
 * work a figure out, the criterion is measured by it with a usual target (see PerformanceMeasures); the rest are ratings.
 *
 * A position that already has any criteria is left alone, so nothing HR wrote is touched, and running it again adds nothing.
 * The sets are proposals; HR edits the names, weights and targets on the KPIs page.
 *
 * Run with:  php artisan db:seed --class=PerformanceStarterKpisSeeder --force
 */
class PerformanceStarterKpisSeeder extends Seeder
{
    private const ATTENDANCE = ['Attendance and punctuality', 'Days present against the days scheduled, and arriving on time.', 10, 'absenteeism_rate', 3];

    /**
     * The sets: name => rows of [criterion, what it covers, weight, measure key or null, target or null].
     *
     * @return array<string, array<int, array{0: string, 1: string, 2: int|float, 3: string|null, 4: int|float|null}>>
     */
    public static function templates(): array
    {
        $attendance = self::ATTENDANCE;

        return [
            'field_officer' => [
                ['Rent collection', 'Rent billed on the properties they look after that has been collected.', 30, 'rent_collection_rate', 98],
                ['Occupancy', 'Units on their properties that have an active lease.', 20, 'occupancy_rate', 95],
                ['Lease management', 'Leases renewed or closed when they end, so none stay open past their end date.', 10, 'expired_lease_share', 0],
                ['Tenant and landlord relations', 'How tenants and landlords are dealt with: responsiveness, courtesy and follow-up of requests and complaints.', 15, null, null],
                ['Accuracy of reports and records', 'Inspection reports, updates and records are complete, correct and on time.', 10, null, null],
                $attendance,
                ['Teamwork and communication', 'Works well with colleagues and keeps the right people informed.', 5, null, null],
            ],
            'zone_lead' => [
                ['Rent collection in the zone', 'Rent billed on the properties in their care that has been collected.', 30, 'rent_collection_rate', 98],
                ['Occupancy in the zone', 'Units on their properties that have an active lease.', 20, 'occupancy_rate', 95],
                ['Team leadership and supervision', 'Directs, supports and checks the work of the officers they lead.', 15, null, null],
                ['Lease management', 'Leases renewed or closed when they end, so none stay open past their end date.', 10, 'expired_lease_share', 0],
                ['Accuracy and timeliness of reports', 'Zone reports and records are correct and delivered on time.', 10, null, null],
                $attendance,
                ['Development of the team', 'Their people attend the training they are invited to.', 5, 'training_attendance_rate', 100],
            ],
            'property_management' => [
                ['Portfolio performance', 'Rent collection, occupancy and arrears across the properties they manage. No system figure yet: the property manager link is still to be settled.', 25, null, null],
                ['Landlord relations and returns', 'Landlords are kept informed and their returns are right and on time.', 20, null, null],
                ['Lease and compliance management', 'Leases, agreements and statutory requirements are kept up to date.', 15, null, null],
                ['Accuracy of reports and records', 'Reports and records are complete, correct and on time.', 15, null, null],
                ['Team coordination', 'Directs and supports the officers and staff they work with.', 15, null, null],
                $attendance,
            ],
            'accounts' => [
                ['Accuracy of entries and reconciliations', 'Postings, payments and reconciliations are correct, with no avoidable errors.', 30, null, null],
                ['Timeliness of payments, returns and month-end', 'Work is finished by the agreed dates.', 25, null, null],
                ['Compliance with procedures and statutory deadlines', 'Follows approval and control procedures and meets statutory dates.', 15, null, null],
                ['Reporting and records', 'Reports are clear and records are complete and well kept.', 10, null, null],
                ['Teamwork and communication', 'Works well with colleagues and other departments.', 10, null, null],
                $attendance,
            ],
            'hr_operations' => [
                ['Accuracy of HR processes', 'Payroll, contracts and staff records are correct.', 25, null, null],
                ['Timeliness of HR processes', 'Leave, onboarding, exits and payroll are handled on time.', 20, null, null],
                ['Compliance with labour and statutory requirements', 'Meets legal and policy requirements, and filings are on time.', 20, null, null],
                ['Employee relations and communication', 'Staff are treated fairly and kept informed.', 15, null, null],
                ['Reporting and analysis', 'HR reports are accurate and useful for decisions.', 10, null, null],
                $attendance,
            ],
            'audit' => [
                ['Audit coverage and timeliness', 'Planned audits are done on schedule.', 30, null, null],
                ['Accuracy and evidence of findings', 'Findings are correct and backed by evidence.', 25, null, null],
                ['Follow-up of recommendations', 'Recommendations are tracked until they are acted on.', 15, null, null],
                ['Quality of audit reports', 'Reports are clear, fair and complete.', 10, null, null],
                ['Teamwork and communication', 'Works well with colleagues and the people being audited.', 10, null, null],
                $attendance,
            ],
            'qa_valuation' => [
                ['Accuracy of valuations', 'Valuations are sound and hold up on review.', 30, null, null],
                ['Turnaround time', 'Valuations and reviews are delivered within the agreed time.', 25, null, null],
                ['Quality assurance reviews', 'Quality checks are carried out and their findings acted on.', 20, null, null],
                ['Reporting', 'Reports are clear, complete and on time.', 10, null, null],
                ['Teamwork and communication', 'Works well with colleagues and other departments.', 5, null, null],
                $attendance,
            ],
            'it_support' => [
                ['Help desk response', 'Support tickets are answered within the due time.', 15, 'ticket_response_rate', 95],
                ['Help desk resolution', 'Support tickets are resolved within the due time.', 15, 'ticket_resolution_rate', 95],
                ['System uptime and reliability', 'Systems are available and problems are prevented, not only fixed.', 20, null, null],
                ['Quality and accuracy of work', 'Work is done right the first time.', 15, null, null],
                ['Security and data backups', 'Access is controlled and backups are made and checked.', 15, null, null],
                ['Teamwork and communication', 'Works well with colleagues and explains things clearly.', 10, null, null],
                $attendance,
            ],
            'management' => [
                ['Strategic results', 'Progress against the company goals for the period.', 30, null, null],
                ['Financial performance', 'Income, costs and collections against plan.', 25, null, null],
                ['Leadership and governance', 'Direction of the team, decisions and control.', 20, null, null],
                ['Stakeholder relations', 'Relations with landlords, tenants, partners and regulators.', 15, null, null],
                $attendance,
            ],
            'support_staff' => [
                ['Quality of duties performed', 'The work given is done properly and to standard.', 35, null, null],
                ['Attendance and punctuality', 'Days present against the days scheduled, and arriving on time.', 20, 'absenteeism_rate', 3],
                ['Safety and security awareness', 'Follows safety and security rules and reports problems.', 15, null, null],
                ['Conduct and professionalism', 'Behaves and presents themselves as the company expects.', 15, null, null],
                ['Teamwork', 'Works well with colleagues.', 15, null, null],
            ],
            'office_support' => [
                ['Quality and accuracy of work', 'Work is correct, complete and neat.', 25, null, null],
                ['Timeliness and reliability', 'Tasks are done on time and can be relied on.', 20, null, null],
                ['Customer service and helpfulness', 'Callers, visitors and colleagues are dealt with well.', 15, null, null],
                ['Teamwork and communication', 'Works well with colleagues and passes on information.', 15, null, null],
                ['Initiative', 'Sees what needs doing and does it without being asked.', 15, null, null],
                $attendance,
            ],
        ];
    }

    /** Which set a position gets, from its name; any position that matches nothing gets the office support set. */
    public static function templateKeyFor(?string $positionName): string
    {
        $name = mb_strtolower(trim((string) $positionName));

        return match (true) {
            str_contains($name, 'field officer') => 'field_officer',
            str_contains($name, 'zone manager'), str_contains($name, 'zone supervisor'), str_contains($name, 'field manager') => 'zone_lead',
            str_contains($name, 'property manager') => 'property_management',
            str_contains($name, 'accountant'), str_contains($name, 'accounts') => 'accounts',
            str_contains($name, 'hr manager'), str_contains($name, 'human resource') => 'hr_operations',
            str_contains($name, 'audit') => 'audit',
            str_contains($name, 'valuation'), preg_match('/\bqa\b/', $name) === 1 => 'qa_valuation',
            str_contains($name, 'it support'), preg_match('/\bict\b/', $name) === 1 => 'it_support',
            str_contains($name, 'director'), str_contains($name, 'board') => 'management',
            str_contains($name, 'caretaker'), str_contains($name, 'cleaner'), str_contains($name, 'guard'), str_contains($name, 'security') => 'support_staff',
            default => 'office_support',
        };
    }

    public function run(): void
    {
        $made = 0;
        $positions = 0;
        $skipped = [];
        $templates = self::templates();

        // No model events: loading starters is not HR changing anything, so it is not written to the audit log
        PerformanceKpi::withoutEvents(function () use (&$made, &$positions, &$skipped, $templates) {
            foreach (Position::orderBy('position_name')->get() as $position) {
                $name = trim((string) $position->position_name);
                if (! $position->is_active || $name === '' || mb_strtolower($name) === 'test') {
                    continue;
                }
                if (PerformanceKpi::where('position_id', $position->id)->exists()) {
                    $skipped[] = $name;

                    continue;
                }

                foreach ($templates[self::templateKeyFor($name)] as $index => [$criterion, $covers, $weight, $measure, $target]) {
                    PerformanceKpi::create([
                        'position_id' => $position->id,
                        'name' => $criterion,
                        'description' => $covers,
                        'weight' => $weight,
                        'sort_order' => $index + 1,
                        'is_active' => false,
                        'is_starter' => true,
                        'measure_key' => $measure,
                        'target_value' => $measure ? $target : null,
                        'created_by' => null,
                    ]);
                    $made++;
                }
                $positions++;
            }
        });

        if ($this->command) {
            $this->command->info("Starter criteria loaded (switched off): {$made} for {$positions} positions.");
            if ($skipped) {
                $this->command->line('Left alone, they already have criteria: '.implode(', ', $skipped).'.');
            }
        }
    }
}
