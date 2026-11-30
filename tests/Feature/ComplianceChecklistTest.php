<?php

namespace Tests\Feature;

use App\Services\Risk\ComplianceChecklist;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRiskTables;
use Tests\TestCase;

/**
 * The compliance checklist: each check lists the staff behind its count, a clean company has nothing to fix, a check that cannot be made says so,
 * and one that fails does not stop the others. Today is 25 November 2026.
 */
class ComplianceChecklistTest extends TestCase
{
    use BuildsRiskTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRiskTables();
        $this->clock('2026-11-25 09:00:00');
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        parent::tearDown();
    }

    private function checks(): array
    {
        return collect((new ComplianceChecklist(app(\App\Services\Risk\Workforce::class)))->run())->keyBy('key')->all();
    }

    private function names(string $key): array
    {
        return array_column($this->checks()[$key]['rows'], 'name');
    }

    /** A staff member with a current contract, so only the thing a test is about is wrong. */
    private function sound(array $attributes = []): int
    {
        $id = $this->addStaff($attributes);
        $this->addContract($id, 80000);

        return $id;
    }

    public function test_a_company_with_complete_records_has_nothing_to_fix(): void
    {
        $this->sound();
        $this->sound();

        $checks = $this->checks();
        $counts = ComplianceChecklist::counts(array_values($checks));

        $this->assertSame(0, $counts['total']);
        foreach (['contract_expired', 'no_contract', 'no_hire_date', 'no_kra_pin', 'no_nssf', 'no_sha', 'no_id', 'helb_certificate', 'login_terminated', 'work_permit', 'probation'] as $key) {
            $this->assertSame('clear', $checks[$key]['state'], $key);
        }
    }

    public function test_missing_record_fields_are_listed_by_person_and_only_for_staff_still_employed(): void
    {
        $this->sound(['full_names' => 'NO PIN', 'pin_number' => null]);
        $this->sound(['full_names' => 'EMPTY PIN', 'pin_number' => '']);
        $this->sound(['full_names' => 'NO NSSF', 'nssf_number' => null]);
        $this->sound(['full_names' => 'NO SHA', 'nhif_number' => '']);
        $this->sound(['full_names' => 'NO HIRE', 'hire_date' => null]);
        $this->sound(['full_names' => 'LEFT NO PIN', 'pin_number' => null, 'current_status_id' => 3]);
        $this->sound(['full_names' => 'FOREIGNER', 'national_id' => null, 'passport' => 'A1234567']);

        $this->assertSame(['EMPTY PIN', 'NO PIN'], $this->names('no_kra_pin'));
        $this->assertSame(['NO NSSF'], $this->names('no_nssf'));
        $this->assertSame(['NO SHA'], $this->names('no_sha'));
        $this->assertSame(['NO HIRE'], $this->names('no_hire_date'));
        $this->assertSame([], $this->names('no_id'), 'a passport is enough');
        $this->sound(['full_names' => 'NO IDENTITY', 'national_id' => '', 'passport' => null]);
        $this->assertSame(['NO IDENTITY'], $this->names('no_id'));
    }

    public function test_contracts_that_ended_or_end_soon_and_staff_with_no_contract(): void
    {
        $expired = $this->addStaff(['full_names' => 'EXPIRED']);
        $this->addContract($expired, 50000, ['date_end' => '2026-10-31 00:00:00']);
        $soon = $this->addStaff(['full_names' => 'ENDING SOON']);
        $this->addContract($soon, 50000, ['date_end' => '2026-12-15 00:00:00']);
        $far = $this->addStaff(['full_names' => 'FAR AWAY']);
        $this->addContract($far, 50000, ['date_end' => '2027-12-31 00:00:00']);
        $this->addStaff(['full_names' => 'NO CONTRACT']);
        $renewed = $this->addStaff(['full_names' => 'RENEWED']);
        $this->addContract($renewed, 50000, ['date_start' => '2025-01-01 00:00:00', 'date_end' => '2025-12-31 00:00:00']);
        $this->addContract($renewed, 55000, ['date_start' => '2026-01-01 00:00:00', 'date_end' => '2027-12-31 00:00:00']);

        $this->assertSame(['EXPIRED'], $this->names('contract_expired'), 'a renewed contract is judged by the newest one');
        $this->assertSame(['ENDING SOON'], $this->names('contract_expiring'));
        $this->assertSame(['NO CONTRACT'], $this->names('no_contract'));
        $this->assertStringContainsString('Contract ended on 31 Oct 2026', $this->checks()['contract_expired']['rows'][0]['detail']);
    }

    public function test_a_contract_with_no_staff_member_does_not_hide_everyone_with_no_contract(): void
    {
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => null, 'current_status_id' => 5, 'basic_salary' => 1]);
        $this->addStaff(['full_names' => 'NO CONTRACT']);

        $this->assertSame(['NO CONTRACT'], $this->names('no_contract'), 'a blank in the list of staff with contracts must not make the check find nobody');
    }

    public function test_work_permits_that_expired_or_expire_within_the_window(): void
    {
        $this->sound(['full_names' => 'EXPIRED PERMIT', 'work_permit_number' => 'WP1', 'work_permit_expiry' => '2026-10-01']);
        $this->sound(['full_names' => 'SOON PERMIT', 'work_permit_number' => 'WP2', 'work_permit_expiry' => '2027-01-10']);
        $this->sound(['full_names' => 'LATER PERMIT', 'work_permit_number' => 'WP3', 'work_permit_expiry' => '2027-09-01']);

        $this->assertSame(['EXPIRED PERMIT', 'SOON PERMIT'], $this->names('work_permit'));
        $this->assertStringContainsString('Permit expired on 01 Oct 2026', $this->checks()['work_permit']['rows'][0]['detail']);
    }

    public function test_tax_exemption_certificates_that_expire_or_have_no_date(): void
    {
        $this->sound(['full_names' => 'CERT EXPIRED', 'disability' => 'YES', 'disability_exemption_expiry' => '2026-09-30']);
        $this->sound(['full_names' => 'CERT SOON', 'disability' => 'YES', 'disability_exemption_expiry' => '2026-12-20']);
        $this->sound(['full_names' => 'CERT NO DATE', 'disability' => 'yes']);
        $this->sound(['full_names' => 'CERT FINE', 'disability' => 'YES', 'disability_exemption_expiry' => '2028-01-01']);
        $this->sound(['full_names' => 'NOT DISABLED', 'disability' => 'NO']);

        $names = $this->names('disability_certificate');

        $this->assertEqualsCanonicalizing(['CERT EXPIRED', 'CERT SOON', 'CERT NO DATE'], $names);
    }

    public function test_the_helb_certificate_is_missing_unless_attached_or_an_exception_was_recorded(): void
    {
        $this->sound(['full_names' => 'NO CERT', 'helb_certificate_exception_at' => null]);
        $with = $this->sound(['full_names' => 'HAS CERT', 'helb_certificate_exception_at' => null]);
        DB::table('employee_documents')->insert(['employee_id' => $with, 'document_type_id' => 99, 'file_path' => 'x.pdf']);
        $this->sound(['full_names' => 'EXCEPTION', 'helb_certificate_exception_at' => '2026-05-01 10:00:00']);

        $this->assertSame(['NO CERT'], $this->names('helb_certificate'));
    }

    public function test_a_login_that_still_works_for_someone_who_left_is_listed(): void
    {
        $left = $this->sound(['full_names' => 'LEFT WITH LOGIN', 'current_status_id' => 3]);
        $leftBlocked = $this->sound(['full_names' => 'LEFT BLOCKED', 'current_status_id' => 3]);
        $leftLinked = $this->sound(['full_names' => 'LEFT LINKED', 'current_status_id' => 3]);
        $stays = $this->sound(['full_names' => 'STAYS']);
        DB::table('josya_users')->insert([
            ['id' => 201, 'name' => 'left.login', 'staff_id' => $left, 'block' => 0], ['id' => 202, 'name' => 'blocked.login', 'staff_id' => $leftBlocked, 'block' => 1],
            ['id' => 203, 'name' => 'linked.login', 'staff_id' => null, 'block' => 0], ['id' => 204, 'name' => 'stays.login', 'staff_id' => $stays, 'block' => 0],
        ]);
        DB::table('sys_user_staff_links')->insert(['user_id' => 203, 'staff_id' => $leftLinked]);

        $this->assertEqualsCanonicalizing(['LEFT LINKED', 'LEFT WITH LOGIN'], $this->names('login_terminated'));
        $this->assertSame('high', $this->checks()['login_terminated']['severity']);
    }

    public function test_probation_decisions_overdue_and_reviews_not_scheduled_are_listed(): void
    {
        $due = $this->sound(['full_names' => 'PROBATION OVERDUE']);
        DB::table('sys_hr_employee_contracts')->where('staff_id', $due)->update(['date_start' => '2026-01-01 00:00:00', 'probation_months' => 6, 'probation_end' => '2026-06-30']);
        $soon = $this->sound(['full_names' => 'PROBATION SOON']);
        DB::table('sys_hr_employee_contracts')->where('staff_id', $soon)->update(['date_start' => '2026-06-21 00:00:00', 'probation_months' => 6, 'probation_end' => '2026-12-20']);
        $later = $this->sound(['full_names' => 'PROBATION LATER']);
        DB::table('sys_hr_employee_contracts')->where('staff_id', $later)->update(['date_start' => '2026-11-01 00:00:00', 'probation_months' => 6, 'probation_end' => '2027-04-30']);

        $this->assertEqualsCanonicalizing(['PROBATION OVERDUE', 'PROBATION SOON'], $this->names('probation'));
        $details = collect($this->checks()['probation']['rows'])->keyBy('name');
        $this->assertStringContainsString('Overdue: no decision', $details['PROBATION OVERDUE']['detail']);
    }

    public function test_someone_over_116_hours_in_two_consecutive_weeks_is_listed_and_the_check_needs_attendance(): void
    {
        $this->assertSame('needs_data', $this->checks()['two_week_hours']['state'], 'there are no attendance records to look at');

        $busy = $this->sound(['full_names' => 'OVERWORKED', 'staff_number' => '501']);
        $fine = $this->sound(['full_names' => 'FINE', 'staff_number' => '502']);
        DB::table('sys_hr_employees_attendance')->insert([['id' => 1, 'employee_id' => '501'], ['id' => 2, 'employee_id' => '502']]);
        for ($day = 10; $day <= 23; $day++) {
            $date = '2026-11-' . $day . ' 00:00:00';
            DB::table('sys_hr_employees_attendance_255_repeat')->insert([
                ['parent_id' => 1, 'date' => $date, 'hours' => 9.0],  // 14 days of 9 hours = 126
                ['parent_id' => 2, 'date' => $date, 'hours' => 7.0],  // 98
            ]);
        }

        $check = $this->checks()['two_week_hours'];

        $this->assertSame('attention', $check['state']);
        $this->assertSame(['OVERWORKED'], array_column($check['rows'], 'name'));
        $this->assertStringContainsString('126 hours in the two weeks from 10 Nov 2026', $check['rows'][0]['detail']);
    }

    public function test_people_who_left_with_no_exit_date_are_listed_and_those_with_an_estimate_are_counted_in_the_note(): void
    {
        $this->sound(['full_names' => 'LEFT NO DATE', 'current_status_id' => 3]);
        DB::table('sys_hr_employee_contracts')->where('staff_id', '>', 0)->delete();
        $paid = $this->addStaff(['full_names' => 'LEFT WITH PAYSLIP', 'current_status_id' => 3]);
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => $paid, 'period' => '2026-03-01', 'total_earnings' => 1]);

        $check = $this->checks()['left_no_exit_date'];

        $this->assertSame(['LEFT NO DATE'], array_column($check['rows'], 'name'));
        $this->assertStringContainsString('1 more have only an estimated exit date', $check['note']);
        $this->assertSame('low', $check['severity']);
    }

    public function test_the_sick_leave_certificate_check_says_it_cannot_be_made(): void
    {
        $check = $this->checks()['sick_leave_certificate'];

        $this->assertSame('needs_data', $check['state']);
        $this->assertStringContainsString('do not record whether a certificate was attached', $check['note']);
        $this->assertStringContainsString('Section 30', $check['why']);
    }

    public function test_the_counts_add_up_the_people_by_severity_and_skip_checks_that_need_data(): void
    {
        $this->sound(['full_names' => 'A', 'pin_number' => null]);                                  // medium
        $this->sound(['full_names' => 'B', 'national_id' => null, 'passport' => null]);               // high
        $this->sound(['full_names' => 'C', 'current_status_id' => 3]);                                // low (left, no date)

        $counts = ComplianceChecklist::counts(array_values($this->checks()));

        $this->assertSame(['high' => 1, 'medium' => 1, 'low' => 1, 'total' => 3], $counts);
    }

    public function test_a_check_that_fails_is_reported_and_the_others_still_run(): void
    {
        $this->sound(['full_names' => 'NO PIN', 'pin_number' => null]);
        DB::statement('drop table employee_documents');

        $checks = collect((new ComplianceChecklist(app(\App\Services\Risk\Workforce::class)))->run());

        $this->assertSame(['NO PIN'], array_column($checks->firstWhere('key', 'no_kra_pin')['rows'], 'name'));
        $this->assertSame('needs_data', $checks->firstWhere('key', 'helb_certificate')['state'], 'documents are not set up, so it says so');
    }
}
