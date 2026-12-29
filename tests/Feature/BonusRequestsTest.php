<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\BonusRequest;
use App\Models\BonusSetting;
use App\Models\BonusWay;
use App\Models\PayrollPeriodItem;
use App\Models\Staff;
use App\Models\User;
use App\Services\Bonuses\BonusRequests;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsSalaryAdvanceTables;
use Tests\TestCase;

/**
 * Bonus requests: HR asks, a second person approves, and the amount becomes a one-time item on the payroll month.
 *
 * People (from BuildsSalaryAdvanceTables): staff 10 and 11 are field officers, 60 and 90 HR managers, 70 the accountant and 80 a director,
 * each with a login of 1000 plus the staff id. Staff 10 has a contract of KES 30,000 basic pay; staff 11 has none. December 2026 (period 1)
 * and January 2027 (period 2) are open; November 2026 (period 3) has been processed.
 */
class BonusRequestsTest extends TestCase
{
    use BuildsSalaryAdvanceTables;

    private const DEC = 1;
    private const JAN = 2;
    private const NOV = 3;

    private const BONUS = 1;      // a one-time earning
    private const MONTHLY = 2;    // an earning that repeats every month, so not usable
    private const ABSENCE = 3;    // a one-time deduction, so not usable

    private string $layoutFolder;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00:00'));
        $this->buildSalaryAdvanceTables();
        $this->buildBonusTables();

        // The page layout is replaced by a plain one that also prints the modals and scripts; its menu tables are left empty
        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->integer('module_order')->nullable(); });
        Schema::create('cb_super_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); });
        Schema::create('cb_sub_modules', function (Blueprint $t) { $t->id(); $t->integer('order')->nullable(); $t->integer('module_id')->nullable(); });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) { $t->unsignedBigInteger('sub_module_id'); $t->unsignedBigInteger('role_id'); });
        $this->layoutFolder = sys_get_temp_dir() . '/bonus-layout-' . uniqid();
        File::ensureDirectoryExists($this->layoutFolder . '/layouts');
        File::put($this->layoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('modals')@yield('scripts')");
        View::getFinder()->prependLocation($this->layoutFolder);

        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->layoutFolder);
        parent::tearDown();
    }

    private function buildBonusTables(): void
    {
        Schema::create('sys_hr_payroll_elements', function (Blueprint $t) {
            $t->id();
            $t->string('element_name');
            $t->string('element_key')->nullable();
            $t->string('element_type')->default('1');
            $t->string('formula_id')->nullable();
            $t->decimal('amount', 15, 4)->default(0);
            $t->integer('current_status_id')->default(5);
            $t->integer('payslip_position')->nullable();
        });
        (require database_path('migrations/2026_11_05_000001_add_payroll_element_settings_and_monthly_items.php'))->up(); // recurrence, and the one-time items
        Schema::create('sys_hr_payroll_summary', function (Blueprint $t) {
            $t->id();
            $t->integer('period_id')->nullable();
            $t->integer('staff_id')->nullable();
        });
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->dateTime('date_start')->nullable();
            $t->dateTime('date_end')->nullable();
            $t->integer('current_status_id')->default(5);
            $t->decimal('basic_salary', 15, 2)->default(0);
        });
        (require database_path('migrations/2026_11_12_100000_create_performance_review_tables.php'))->up();
        (require database_path('migrations/2026_11_16_100000_create_performance_meeting_and_appeal_tables.php'))->up();
        (require database_path('migrations/2026_12_18_100000_create_bonus_request_tables.php'))->up();
        (require database_path('migrations/2026_12_18_120000_add_gratuity_to_contracts_and_bonus_requests.php'))->up(); // gratuity terms on contracts, and on requests

        DB::table('sys_hr_payroll_periods')->insert([
            ['id' => self::JAN, 'calendar_id' => 1, 'period_number' => 2, 'start_date' => '2027-01-01', 'end_date' => '2027-01-31', 'period_month' => 'January', 'current_status_id' => 5],
            ['id' => self::NOV, 'calendar_id' => 1, 'period_number' => 0, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'period_month' => 'November', 'current_status_id' => 5],
        ]);
        DB::table('sys_hr_payroll_summary')->insert(['period_id' => self::NOV, 'staff_id' => 10]);
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 10, 'date_start' => '2026-01-01 00:00:00', 'date_end' => '2027-12-31 00:00:00', 'basic_salary' => 30000]);

        foreach ([
            [self::BONUS, 'Performance Bonus', '2', 'one_time'],
            [self::MONTHLY, 'Monthly Allowance', '2', 'recurring'],
            [self::ABSENCE, 'Absenteeism', '1', 'one_time'],
        ] as [$id, $name, $type, $recurrence]) {
            DB::table('sys_hr_payroll_elements')->insert(['id' => $id, 'element_name' => $name, 'element_type' => $type, 'recurrence' => $recurrence, 'applies_to' => 'specific', 'formula_id' => '1']);
        }

        $names = ['read_bonus_requests', 'create_bonus_requests', 'approve_bonus_requests', 'manage_bonus_settings'];
        foreach ($names as $i => $name) {
            DB::table('cb_permissions')->insert(['id' => 100 + $i, 'name' => $name]);
        }
        $grant = function (int $role, array $given) use ($names) {
            foreach ($given as $name) {
                DB::table('cb_permission_role')->insert(['permission_id' => 100 + array_search($name, $names), 'role_id' => $role]);
            }
        };
        $grant(self::ROLE_HR, ['read_bonus_requests', 'create_bonus_requests', 'manage_bonus_settings']);
        $grant(self::ROLE_DIRECTORS, ['read_bonus_requests', 'create_bonus_requests', 'approve_bonus_requests', 'manage_bonus_settings']);
        $grant(self::ROLE_ACCOUNTANT, ['read_bonus_requests']);
    }

    private function service(): BonusRequests
    {
        return app(BonusRequests::class);
    }

    /** A fixed bonus of KES 5,000 for staff 10 in December, as HR manager 60 unless said otherwise. */
    private function ask(array $data = [], int $by = 60, int $staffId = 10): BonusRequest
    {
        return $this->service()->create(Staff::findOrFail($staffId), array_merge([
            'period_id' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'fixed', 'amount' => 5000, 'reason' => 'Good year end',
        ], $data), $this->login($by));
    }

    private function problems(array $data, int $staffId = 10, int $period = self::DEC): array
    {
        return $this->service()->quote(Staff::findOrFail($staffId), \App\Models\PayrollPeriod::find($period), array_merge(['element_id' => self::BONUS, 'basis' => 'fixed', 'amount' => 5000], $data))['problems'];
    }

    private function review(int $staffId = 10, float $score = 7.4, string $status = 'finalised'): int
    {
        $cycle = DB::table('performance_cycles')->insertGetId(['name' => 'Half year 2026', 'period_start' => '2026-07-01', 'period_end' => '2026-12-31', 'status' => 'closed']);

        return DB::table('performance_reviews')->insertGetId([
            'cycle_id' => $cycle, 'staff_id' => $staffId, 'status' => $status, 'final_score' => $score, 'finalised_at' => '2026-12-10 09:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function denied(callable $step): string
    {
        try {
            $step();
        } catch (ValidationException $e) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }
        $this->fail('Expected the step to be refused.');
    }

    /* ----------------------------------------------------------------- asking */

    public function test_a_request_waits_for_approval_and_tells_the_approvers_but_not_the_staff_member(): void
    {
        $bonus = $this->ask();

        $this->assertSame(BonusRequest::WITH_APPROVER, $bonus->status);
        $this->assertSame('5000.00', $bonus->amount);
        $this->assertSame('2026-12-01', $bonus->payroll_month->toDateString());
        $this->assertSame(0, PayrollPeriodItem::count(), 'nothing is on the payroll until it is approved');
        $this->assertSame(['requested'], $bonus->events->pluck('event')->all());

        // The director is told; the person who asked, and the staff member the bonus is for, are not
        $told = DB::table('notifications')->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([1080], $told);
    }

    public function test_a_share_of_basic_pay_is_worked_out_from_the_contract(): void
    {
        $bonus = $this->ask(['basis' => 'percent', 'percent' => 10, 'amount' => null]);

        $this->assertSame('3000.00', $bonus->amount);
        $this->assertSame('10.00', $bonus->percent);
        $this->assertSame('30000.00', $bonus->basic_salary);
    }

    public function test_a_bonus_from_a_review_uses_the_share_set_for_its_level(): void
    {
        $review = $this->review(10, 7.4); // Good: 7 and above, under 9
        BonusSetting::putLevelPercent('good', 15);

        $bonus = $this->ask(['basis' => 'review', 'review_id' => $review, 'amount' => null]);

        $this->assertSame('4500.00', $bonus->amount);
        $this->assertSame('good', $bonus->level_key);
        $this->assertSame($review, (int) $bonus->review_id);
    }

    public function test_a_level_with_no_share_set_cannot_be_used_and_a_review_is_used_once(): void
    {
        $review = $this->review(10, 7.4);
        $data = ['basis' => 'review', 'review_id' => $review, 'amount' => null];

        $this->assertStringContainsString('No bonus share is set for Good', implode(' ', $this->problems($data)));

        BonusSetting::putLevelPercent('good', 15);
        $this->assertSame([], $this->problems($data));
        $this->ask($data);
        $this->assertStringContainsString('already been asked for on this review', implode(' ', $this->problems($data)));
    }

    public function test_only_a_finalised_review_without_a_pending_appeal_can_be_used(): void
    {
        BonusSetting::putLevelPercent('good', 15);
        $open = $this->review(10, 7.4, 'awaiting_hr');
        $this->assertStringContainsString('Choose a finalised performance review', implode(' ', $this->problems(['basis' => 'review', 'review_id' => $open, 'amount' => null])));

        $appealed = $this->review(10, 7.4);
        DB::table('performance_appeals')->insert(['review_id' => $appealed, 'status' => 'filed', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertStringContainsString('appeal against this review has not been decided', implode(' ', $this->problems(['basis' => 'review', 'review_id' => $appealed, 'amount' => null])));

        DB::table('performance_appeals')->where('review_id', $appealed)->update(['status' => 'decided']);
        $this->assertSame([], $this->problems(['basis' => 'review', 'review_id' => $appealed, 'amount' => null]));
    }

    public function test_the_company_cap_stops_a_bonus_that_is_too_big(): void
    {
        BonusSetting::put(BonusSetting::MAX_PERCENT, 10);

        $this->assertStringContainsString('at most 10% of basic pay (KES 3,000.00)', implode(' ', $this->problems(['amount' => 3500])));
        $this->assertSame([], $this->problems(['amount' => 3000]));
        $this->assertStringContainsString('at most 10%', implode(' ', $this->problems(['basis' => 'percent', 'percent' => 12, 'amount' => null])));
    }

    public function test_only_current_staff_with_a_contract_in_an_open_unprocessed_month_can_be_given_one(): void
    {
        $this->assertStringContainsString('No contract covers December 2026', implode(' ', $this->problems([], 11)));
        $this->assertStringContainsString('already been processed', implode(' ', $this->problems([], 10, self::NOV)));
        DB::table('sys_hr_payroll_periods')->where('id', self::JAN)->update(['current_status_id' => 1]);
        $this->assertStringContainsString('not open yet', implode(' ', $this->problems([], 10, self::JAN)));

        DB::table('sys_staff')->where('id', 10)->update(['current_status_id' => 3]);
        $this->assertStringContainsString('Only current staff', implode(' ', $this->problems([])));
    }

    public function test_the_open_months_leave_out_the_one_already_processed(): void
    {
        $this->assertSame([self::DEC, self::JAN], $this->service()->openPeriods()->pluck('id')->all());
    }

    public function test_only_a_one_time_earning_can_be_used(): void
    {
        $this->assertSame([self::BONUS], $this->service()->earnings()->pluck('id')->all());
        $this->assertStringContainsString('cannot be used for a bonus', implode(' ', $this->problems(['element_id' => self::MONTHLY])));
        $this->assertStringContainsString('cannot be used for a bonus', implode(' ', $this->problems(['element_id' => self::ABSENCE])));
    }

    public function test_the_amount_and_reason_are_needed(): void
    {
        $this->assertStringContainsString('Enter an amount of more than zero', implode(' ', $this->problems(['amount' => 0])));
        $this->assertStringContainsString('Enter the amount', implode(' ', $this->problems(['amount' => ''])));
        $this->assertStringContainsString('Say what the bonus is for', $this->denied(fn () => $this->ask(['reason' => 'ok'])));
    }

    public function test_the_same_bonus_cannot_be_asked_for_twice_or_clash_with_an_item_already_entered(): void
    {
        $first = $this->ask();
        $this->assertStringContainsString('There is already a bonus request', $this->denied(fn () => $this->ask()));

        // Another month is fine; and once the first is cancelled the same month is free again
        $january = $this->ask(['period_id' => self::JAN]);
        $this->service()->cancel($first, $this->login(60));
        $this->ask();

        $this->service()->cancel($january, $this->login(60));
        PayrollPeriodItem::create(['period_id' => self::JAN, 'staff_id' => 10, 'element_id' => self::BONUS, 'amount' => 100]);
        $this->assertStringContainsString('already entered for this staff member in January 2027 on the Monthly Items page', implode(' ', $this->problems([], 10, self::JAN)));
    }

    public function test_nobody_asks_for_a_bonus_for_themselves(): void
    {
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 60, 'date_start' => '2026-01-01 00:00:00', 'date_end' => '2027-12-31 00:00:00', 'basic_salary' => 90000]);

        $this->assertStringContainsString('cannot ask for a bonus for yourself', $this->denied(fn () => $this->ask([], 60, 60)));
        $this->assertSame(0, BonusRequest::count());
    }

    /* ------------------------------------------------------------ approving etc. */

    public function test_a_director_approves_and_the_amount_becomes_a_one_time_item(): void
    {
        $bonus = $this->ask();

        $this->service()->approve($bonus, $this->login(80), 'Agreed');

        $bonus->refresh();
        $this->assertSame(BonusRequest::APPROVED, $bonus->status);
        $this->assertSame(1080, (int) $bonus->approved_by);
        $item = PayrollPeriodItem::first();
        $this->assertSame($item->id, (int) $bonus->period_item_id);
        $this->assertSame([self::DEC, 10, self::BONUS, '5000.00'], [(int) $item->period_id, (int) $item->staff_id, (int) $item->element_id, $item->amount]);
        $this->assertSame('Bonus request: Good year end', $item->note);
        $this->assertTrue(BonusRequest::fixesItem($item->id));
        $this->assertSame(['requested', 'approved'], $bonus->events()->pluck('event')->all());

        // The person who asked is told, and so is nobody else
        $this->assertSame([1080, 1060], DB::table('notifications')->orderBy('id')->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all());
        $this->assertStringContainsString('On the December 2026 payroll', $this->service()->payrollState($bonus));
    }

    public function test_the_person_who_asked_and_the_staff_member_cannot_approve(): void
    {
        // A second director, who asks for a bonus for staff 10, and a third who is the staff member the bonus is for
        DB::table('cb_role_user')->insert([
            ['role_id' => self::ROLE_DIRECTORS, 'user_id' => 1090, 'user_type' => User::class],
            ['role_id' => self::ROLE_DIRECTORS, 'user_id' => 1010, 'user_type' => User::class],
        ]);
        $bonus = $this->ask([], 90);

        $this->assertStringContainsString('cannot also approve it', $this->denied(fn () => $this->service()->approve($bonus, $this->login(90))));
        $this->assertStringContainsString('cannot decide a bonus for yourself', $this->denied(fn () => $this->service()->approve($bonus, $this->login(10))));
        $this->assertSame(BonusRequest::WITH_APPROVER, $bonus->fresh()->status);

        $this->service()->approve($bonus, $this->login(80));
        $this->assertSame(BonusRequest::APPROVED, $bonus->fresh()->status);
    }

    public function test_hr_and_the_accountant_without_the_permission_cannot_approve(): void
    {
        $bonus = $this->ask();

        $this->assertStringContainsString('do not have permission', $this->denied(fn () => $this->service()->approve($bonus, $this->login(60))));
        $this->assertStringContainsString('do not have permission', $this->denied(fn () => $this->service()->approve($bonus, $this->login(70))));
    }

    public function test_a_request_cannot_be_approved_twice_or_after_it_was_dealt_with(): void
    {
        $bonus = $this->ask();
        $this->service()->approve($bonus, $this->login(80));

        $this->assertStringContainsString('not waiting for approval', $this->denied(fn () => $this->service()->approve($bonus->fresh(), $this->login(80))));
        $this->assertSame(1, PayrollPeriodItem::count());
    }

    public function test_approval_is_checked_again_when_it_happens(): void
    {
        $bonus = $this->ask();

        // Payroll was processed for December while the request waited
        DB::table('sys_hr_payroll_summary')->insert(['period_id' => self::DEC, 'staff_id' => 10]);
        $this->assertStringContainsString('already been processed', $this->denied(fn () => $this->service()->approve($bonus, $this->login(80))));
        $this->assertSame(0, PayrollPeriodItem::count());
        DB::table('sys_hr_payroll_summary')->where('period_id', self::DEC)->delete();

        // Someone put the same item in by hand in the meantime
        PayrollPeriodItem::create(['period_id' => self::DEC, 'staff_id' => 10, 'element_id' => self::BONUS, 'amount' => 100]);
        $this->assertStringContainsString('already entered', $this->denied(fn () => $this->service()->approve($bonus, $this->login(80))));
        $this->assertSame(BonusRequest::WITH_APPROVER, $bonus->fresh()->status);
    }

    public function test_an_appeal_filed_while_the_request_waits_stops_the_approval(): void
    {
        BonusSetting::putLevelPercent('good', 15);
        $review = $this->review();
        $bonus = $this->ask(['basis' => 'review', 'review_id' => $review, 'amount' => null]);

        DB::table('performance_appeals')->insert(['review_id' => $review, 'status' => 'filed', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertStringContainsString('appeal against this review has not been decided', $this->denied(fn () => $this->service()->approve($bonus, $this->login(80))));
    }

    public function test_rejecting_needs_a_reason_and_tells_the_person_who_asked(): void
    {
        $bonus = $this->ask();

        $this->assertStringContainsString('Write the reason', $this->denied(fn () => $this->service()->reject($bonus, $this->login(80), 'no')));
        $this->service()->reject($bonus, $this->login(80), 'Not this year');

        $bonus->refresh();
        $this->assertSame(BonusRequest::REJECTED, $bonus->status);
        $this->assertSame('Not this year', $bonus->rejected_reason);
        $this->assertSame(0, PayrollPeriodItem::count());
        $this->assertSame(1060, (int) DB::table('notifications')->orderByDesc('id')->value('notifiable_id'));
    }

    public function test_cancelling_before_approval_and_after_it_takes_the_item_off_the_payroll(): void
    {
        $waiting = $this->ask();
        $this->service()->cancel($waiting, $this->login(60));
        $this->assertSame(BonusRequest::CANCELLED, $waiting->fresh()->status);

        $approved = $this->ask(['period_id' => self::JAN]);
        $this->service()->approve($approved, $this->login(80));
        $this->assertSame(1, PayrollPeriodItem::count());

        $this->service()->cancel($approved->fresh(), $this->login(80));
        $this->assertSame(0, PayrollPeriodItem::count());
        $this->assertSame(BonusRequest::CANCELLED, $approved->fresh()->status);
        $this->assertFalse(BonusRequest::fixesItem((int) $approved->period_item_id));
    }

    public function test_an_approved_bonus_cannot_be_cancelled_once_payroll_has_been_processed(): void
    {
        $bonus = $this->ask();
        $this->service()->approve($bonus, $this->login(80));
        DB::table('sys_hr_payroll_summary')->insert(['period_id' => self::DEC, 'staff_id' => 10]);

        $this->assertStringContainsString('can no longer be cancelled', $this->denied(fn () => $this->service()->cancel($bonus->fresh(), $this->login(80))));
        $this->assertSame(1, PayrollPeriodItem::count());
        $this->assertStringContainsString('Paid with the December 2026 payroll', $this->service()->payrollState($bonus->fresh()));
    }

    public function test_only_the_person_who_asked_or_an_approver_can_cancel(): void
    {
        $bonus = $this->ask();

        $this->assertStringContainsString('cannot cancel', $this->denied(fn () => $this->service()->cancel($bonus, $this->login(90))));
        $this->service()->cancel($bonus, $this->login(80)); // an approver may
        $this->assertSame(BonusRequest::CANCELLED, $bonus->fresh()->status);
    }

    public function test_the_monthly_items_page_cannot_change_or_remove_an_approved_bonus(): void
    {
        $bonus = $this->ask();
        $this->service()->approve($bonus, $this->login(80));
        $itemId = (int) $bonus->fresh()->period_item_id;

        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->shouldReceive('hasPermission')->andReturn(true);
        $user->id = 1060;
        $this->actingAs($user);

        $this->postJson("/ajax/payroll/monthly/items/{$itemId}", ['amount' => 1])->assertStatus(422)->assertJsonPath('error', fn ($error) => str_contains($error, 'bonus request'));
        $this->deleteJson("/ajax/payroll/monthly/items/{$itemId}")->assertStatus(422);
        $this->assertSame('5000.00', PayrollPeriodItem::find($itemId)->amount);
    }

    /* --------------------------------------------------------------------- pages */

    public function test_the_list_shows_for_those_who_may_read_it_and_not_for_anyone_else(): void
    {
        $this->ask();

        $this->actingAs($this->login(60))->get(route('bonus-requests.index'))
            ->assertOk()->assertSee('Bonus Requests')->assertSee('Person 10')->assertSee('5,000.00')->assertSee('Ask for a bonus')->assertSee('id="bonusForm"', false);
        $this->actingAs($this->login(80))->get(route('bonus-requests.index'))->assertOk()->assertSee('1 waiting for you');
        $this->actingAs($this->login(70))->get(route('bonus-requests.index'))->assertOk()->assertDontSee('Ask for a bonus');
        $this->actingAs($this->login(10))->get(route('bonus-requests.index'))->assertForbidden();
        $this->actingAs($this->login(10))->get(route('bonus-requests.check'))->assertForbidden();
    }

    public function test_the_settings_tab_saves_the_shares_and_the_cap_only_for_those_who_may_manage_them(): void
    {
        $this->actingAs($this->login(60))->post(route('bonus-requests.settings'), ['level_percent' => ['good' => '12.5', 'outstanding' => '20', 'meets' => ''], 'max_percent' => '25'])
            ->assertRedirect(route('bonus-requests.index', ['tab' => 'settings']));

        $this->assertSame(12.5, BonusSetting::levelPercent('good'));
        $this->assertSame(20.0, BonusSetting::levelPercent('outstanding'));
        $this->assertNull(BonusSetting::levelPercent('meets'));
        $this->assertSame(25.0, BonusSetting::maxPercent());
        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()->assertSee('12.5')->assertSee('What each performance level earns');

        $this->actingAs($this->login(70))->post(route('bonus-requests.settings'), ['max_percent' => '5'])->assertForbidden();
        $this->assertSame(25.0, BonusSetting::maxPercent());
    }

    public function test_asking_over_the_web_creates_the_request_and_the_page_for_it_shows_the_right_buttons(): void
    {
        $response = $this->actingAs($this->login(60))->post(route('bonus-requests.store'), [
            'staff_id' => 10, 'period_id' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'fixed', 'amount' => '5000', 'reason' => 'Good year end',
        ]);
        $bonus = BonusRequest::firstOrFail();
        $response->assertRedirectContains('/payroll/bonus-requests/')->assertSessionHas('success');
        $this->assertSame($bonus->id, BonusRequest::fromToken(basename((string) $response->headers->get('Location')))?->id);

        // The person who asked sees no approve button, and is told why they cannot approve
        $this->actingAs($this->login(60))->get(route('bonus-requests.show', $bonus->token))
            ->assertOk()->assertSee('Bonus for Person 10')->assertSee('Waiting for approval')->assertSee('Cancel the request')->assertDontSee('id="approveForm"', false);
        // The director sees it
        $this->actingAs($this->login(80))->get(route('bonus-requests.show', $bonus->token))
            ->assertOk()->assertSee('id="approveForm"', false)->assertSee('Reject');
        // The accountant can only look
        $this->actingAs($this->login(70))->get(route('bonus-requests.show', $bonus->token))
            ->assertOk()->assertDontSee('id="approveForm"', false)->assertSee('nothing for you to do');
    }

    public function test_a_refused_request_comes_back_with_the_reason_and_creates_nothing(): void
    {
        $this->actingAs($this->login(60))->from('/x')->post(route('bonus-requests.store'), [
            'staff_id' => 11, 'period_id' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'fixed', 'amount' => '5000', 'reason' => 'Good year end',
        ])->assertRedirect('/x')->assertSessionHasErrors('bonus');

        $this->assertSame(0, BonusRequest::count());
    }

    public function test_approving_and_rejecting_over_the_web(): void
    {
        $first = $this->ask();
        $this->actingAs($this->login(80))->post(route('bonus-requests.approve', $first->token), ['note' => 'Fine'])
            ->assertRedirectContains('/payroll/bonus-requests/')->assertSessionHas('success');
        $this->assertSame(BonusRequest::APPROVED, $first->fresh()->status);

        $second = $this->ask(['period_id' => self::JAN]);
        $this->actingAs($this->login(80))->post(route('bonus-requests.reject', $second->token), ['reason' => 'Not this year'])->assertSessionHas('success');
        $this->assertSame(BonusRequest::REJECTED, $second->fresh()->status);

        // HR cannot approve over the web either
        $third = $this->ask(['period_id' => self::JAN]);
        $this->actingAs($this->login(60))->from('/x')->post(route('bonus-requests.approve', $third->token))->assertSessionHasErrors('request');
        $this->assertSame(BonusRequest::WITH_APPROVER, $third->fresh()->status);
    }

    public function test_the_check_answers_the_form_before_it_is_sent(): void
    {
        BonusSetting::putLevelPercent('good', 15);
        $review = $this->review();

        $this->actingAs($this->login(60))->getJson(route('bonus-requests.check', ['staff' => 10, 'period' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'percent', 'percent' => 10]))
            ->assertOk()->assertJsonPath('amount', 3000)->assertJsonPath('basic', 30000)->assertJsonPath('problems', []);

        $this->actingAs($this->login(60))->getJson(route('bonus-requests.check', ['staff' => 10, 'period' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'review', 'review_id' => $review]))
            ->assertOk()->assertJsonPath('amount', 4500)->assertJsonPath('reviews.0.usable', true)->assertJsonPath('reviews.0.percent', 15);

        // Half-filled: no complaints about what has not been typed yet
        $this->actingAs($this->login(60))->getJson(route('bonus-requests.check', ['staff' => 10, 'period' => self::DEC]))
            ->assertOk()->assertJsonPath('problems', [])->assertJsonPath('amount', null);
    }

    public function test_the_review_page_link_is_shown_to_those_who_decide_and_the_appeal_window_is_mentioned(): void
    {
        BonusSetting::putLevelPercent('good', 15);
        $review = $this->review();
        DB::table('performance_reviews')->where('id', $review)->update(['finalised_at' => now()->subDays(2)]);
        $bonus = $this->ask(['basis' => 'review', 'review_id' => $review, 'amount' => null]);

        $page = $this->actingAs($this->login(80))->get(route('bonus-requests.show', $bonus->token))->assertOk();
        $page->assertSee('Good')->assertSee('Half year 2026')->assertSee('7.40')->assertSee('can still appeal this review until')->assertSee('4,500.00');
        $this->actingAs($this->login(70))->get(route('bonus-requests.show', $bonus->token))->assertOk()->assertDontSee('see the analysis');
    }

    public function test_the_form_has_everything_it_needs_and_its_script_is_there(): void
    {
        $page = $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk();

        $page->assertSee('Performance Bonus')->assertSee('December 2026')->assertSee('January 2027')->assertDontSee('November 2026')->assertSee('Person 10')
            ->assertSee('From a performance review')->assertSee('A share of basic pay')->assertSee('A fixed amount')->assertSee('id="bonusPreview"', false)
            ->assertDontSee('Monthly Allowance')->assertDontSee('Absenteeism');
    }


    /* ---------------------------------------------------------------- gratuity */

    /** Staff 10's contract (KES 30,000 basic, 1 Jan 2026 to 31 Dec 2027) earns a gratuity of 25% of the basic pay earned. */
    private function gratuityOn(string $basis = 'percent', float $rate = 25, array $more = []): void
    {
        DB::table('sys_hr_employee_contracts')->where('staff_id', 10)->update(array_merge(['gratuity_enabled' => 1, 'gratuity_basis' => $basis, 'gratuity_rate' => $rate], $more));
    }

    private function gratuity(): \App\Services\Gratuity\Gratuity
    {
        return app(\App\Services\Gratuity\Gratuity::class);
    }

    private function earnedOn(string $day): ?array
    {
        return $this->gratuity()->earned(\App\Models\Contract::where('staff_id', 10)->firstOrFail(), CarbonImmutable::parse($day));
    }

    public function test_a_percentage_gratuity_is_the_basic_pay_earned_times_the_rate(): void
    {
        $this->gratuityOn();

        // Six whole months, 1 Jan to 30 Jun: 30,000 × 6 × 25%
        $this->assertSame(45000.0, $this->earnedOn('2026-06-30')['amount']);
        // A part month counts by the day, 30 to a month: 2 months and 15 days = 2.5
        $this->assertSame(18750.0, $this->earnedOn('2026-03-15')['amount']);
        $this->assertSame(2.5, $this->earnedOn('2026-03-15')['months']);
        // Today is 16 Dec 2026: 11 months and 16 days
        $this->assertSame(86500.0, $this->earnedOn('2026-12-16')['amount']);
        // A whole year
        $this->assertSame(90000.0, $this->earnedOn('2026-12-31')['amount']);
        $this->assertStringContainsString('25% of the basic pay earned', $this->earnedOn('2026-06-30')['text']);
    }

    public function test_a_days_a_year_gratuity_is_the_rate_times_the_daily_rate_times_the_years(): void
    {
        $this->gratuityOn('days', 15);

        // 15 days × 1,000 a day (30,000 ÷ 30) × 1 year
        $this->assertSame(15000.0, $this->earnedOn('2026-12-31')['amount']);
        $this->assertSame(7500.0, $this->earnedOn('2026-06-30')['amount']);
        $this->assertStringContainsString("15 days' basic pay for each year served", $this->earnedOn('2026-06-30')['text']);
    }

    public function test_nothing_more_is_earned_after_the_contract_ends_or_before_it_starts(): void
    {
        $this->gratuityOn('percent', 25, ['date_end' => '2026-12-31 00:00:00']);

        $this->assertSame(90000.0, $this->earnedOn('2027-06-01')['amount'], 'stops at the end date');
        $this->assertSame('31 Dec 2026', $this->earnedOn('2027-06-01')['to']->format('d M Y'));
        $this->assertSame(0.0, $this->earnedOn('2025-12-01')['amount'], 'before it started');
    }

    public function test_a_contract_without_gratuity_terms_earns_none(): void
    {
        $this->assertNull($this->earnedOn('2026-12-16'));
        $this->gratuityOn('percent', 25, ['gratuity_enabled' => 0]);
        $this->assertNull($this->earnedOn('2026-12-16'));
        $this->gratuityOn('percent', 0);
        $this->assertNull($this->earnedOn('2026-12-16'), 'no rate, no gratuity');
        $this->gratuityOn('weeks', 10);
        $this->assertNull($this->earnedOn('2026-12-16'), 'an unknown way of working it out');
    }

    public function test_months_are_whole_calendar_months_and_the_days_left_over(): void
    {
        $months = fn (string $from, string $to) => $this->gratuity()->months(CarbonImmutable::parse($from), CarbonImmutable::parse($to));

        $this->assertSame(6.0, $months('2026-01-01', '2026-06-30'));
        $this->assertSame(12.0, $months('2026-01-01', '2026-12-31'));
        // The last day counts: from the 31st of January a month ends on the 28th of February, and the 28th itself is one more day
        $this->assertEqualsWithDelta(1.0333, $months('2026-01-31', '2026-02-28'), 0.0001);
        $this->assertEqualsWithDelta(0.0333, $months('2026-03-01', '2026-03-01'), 0.0001);
        $this->assertSame(0.0, $months('2026-03-02', '2026-03-01'));
    }

    public function test_a_bonus_request_can_pay_the_gratuity_owed_on_the_contract(): void
    {
        $this->gratuityOn();

        $bonus = $this->ask(['basis' => 'gratuity', 'amount' => null, 'reason' => 'Gratuity for the year']);

        $this->assertSame('86500.00', $bonus->amount);
        $this->assertSame('gratuity', $bonus->basis);
        $this->assertSame(\App\Models\Contract::where('staff_id', 10)->value('id'), (int) $bonus->contract_id);
        $this->assertStringContainsString('= KES 86,500.00', $bonus->basis_note);

        $this->service()->approve($bonus, $this->login(80));
        $this->assertSame('86500.00', PayrollPeriodItem::first()->amount);
    }

    public function test_gratuity_already_asked_for_or_paid_is_not_owed_again_until_it_is_cancelled(): void
    {
        $this->gratuityOn();
        $first = $this->ask(['basis' => 'gratuity', 'amount' => null, 'reason' => 'Gratuity for the year']);

        // Waiting counts, and so does approved
        $this->assertStringContainsString('Nothing is owed on that contract', implode(' ', $this->problems(['basis' => 'gratuity', 'amount' => null, 'element_id' => self::BONUS], 10, self::JAN)));
        $this->service()->approve($first, $this->login(80));
        $this->assertSame(86500.0, $this->gratuity()->forStaff(10, CarbonImmutable::parse('2026-12-16'))->first()['requested']);
        $this->assertSame(0.0, $this->gratuity()->forStaff(10, CarbonImmutable::parse('2026-12-16'))->first()['owed']);

        // By the end of the year the contract has earned 90,000, so only the 3,500 more is owed
        $this->assertSame(3500.0, $this->gratuity()->forStaff(10, CarbonImmutable::parse('2026-12-31'))->first()['owed']);

        // Cancelling it makes it owed again
        $this->service()->cancel($first->fresh(), $this->login(80));
        $this->assertSame(86500.0, $this->gratuity()->forStaff(10, CarbonImmutable::parse('2026-12-16'))->first()['owed']);
    }

    public function test_a_gratuity_request_needs_gratuity_on_the_contract_and_something_owed(): void
    {
        $this->assertStringContainsString('has no gratuity/service pay on a contract', implode(' ', $this->problems(['basis' => 'gratuity', 'amount' => null])));

        $this->gratuityOn('percent', 25, ['date_start' => '2026-12-15 00:00:00']);
        // Two days into it (the 15th and the 16th): 30,000 × (2 ÷ 30) × 25% = 500 is owed, so it can be asked for
        $this->assertSame([], $this->problems(['basis' => 'gratuity', 'amount' => null]));
        DB::table('sys_hr_employee_contracts')->where('staff_id', 10)->update(['date_start' => '2027-06-01 00:00:00']);
        $this->assertStringContainsString('Nothing is owed on that contract', implode(' ', $this->problems(['basis' => 'gratuity', 'amount' => null])));
    }

    public function test_the_company_cap_does_not_apply_to_gratuity_and_the_request_page_explains_it(): void
    {
        $this->gratuityOn();
        BonusSetting::put(BonusSetting::MAX_PERCENT, 10);

        $bonus = $this->ask(['basis' => 'gratuity', 'amount' => null, 'reason' => 'Gratuity for the year']);
        $this->assertSame('86500.00', $bonus->amount);

        $this->actingAs($this->login(80))->get(route('bonus-requests.show', $bonus->token))
            ->assertOk()->assertSee('The gratuity/service pay owed on the contract when it was asked for')->assertSee('25% of the basic pay earned')->assertSee('86,500.00');
    }

    public function test_approval_is_refused_when_less_gratuity_is_owed_than_was_asked_for(): void
    {
        $this->gratuityOn();
        $bonus = $this->ask(['basis' => 'gratuity', 'amount' => null, 'reason' => 'Gratuity for the year']);

        // The rate on the contract was lowered while the request waited
        $this->gratuityOn('percent', 10);

        $this->assertStringContainsString('Only KES 34,600.00 of gratuity/service pay is owed on that contract now', $this->denied(fn () => $this->service()->approve($bonus, $this->login(80))));
        $this->assertSame(0, PayrollPeriodItem::count());
    }

    public function test_the_check_lists_the_contracts_that_earn_gratuity_for_the_form(): void
    {
        $this->gratuityOn();

        $this->actingAs($this->login(60))->getJson(route('bonus-requests.check', ['staff' => 10, 'period' => self::DEC, 'element_id' => self::BONUS, 'basis' => 'gratuity']))
            ->assertOk()->assertJsonPath('amount', 86500)->assertJsonPath('contracts.0.owed', 86500)->assertJsonPath('contracts.0.usable', true)
            ->assertJsonPath('problems', []);
    }

    public function test_the_gratuity_tab_lists_who_earns_gratuity_and_what_is_owed(): void
    {
        $this->gratuityOn();
        $this->ask(['basis' => 'gratuity', 'amount' => null, 'reason' => 'Gratuity for the year']);

        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'gratuity']))
            ->assertOk()->assertSee('Staff who earn gratuity/service pay on a current contract')->assertSee('Person 10')->assertSee('25% of the basic pay earned')
            ->assertSee('86,500.00')->assertSee('id="gratuityDefaultsForm"', false)->assertSee('Save the defaults');
        // The accountant can see it but not change the defaults
        $this->actingAs($this->login(70))->get(route('bonus-requests.index', ['tab' => 'gratuity']))
            ->assertOk()->assertSee('Person 10')->assertDontSee('Save the defaults');
    }

    public function test_the_gratuity_tab_says_so_when_nobody_earns_one(): void
    {
        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'gratuity']))->assertOk()->assertSee('No current contract has gratuity/service pay yet');
    }

    public function test_the_defaults_for_new_contracts_can_be_changed_by_those_who_manage_the_settings(): void
    {
        $this->assertSame(['basis' => 'percent', 'rate' => 25.0], BonusSetting::gratuityDefaults(), 'until HR changes them');

        $this->actingAs($this->login(60))->post(route('bonus-requests.gratuity-defaults'), ['gratuity_basis' => 'days', 'gratuity_rate' => '15'])
            ->assertRedirect(route('bonus-requests.index', ['tab' => 'gratuity']))->assertSessionHas('success');
        $this->assertSame(['basis' => 'days', 'rate' => 15.0], BonusSetting::gratuityDefaults());

        $this->actingAs($this->login(60))->from('/x')->post(route('bonus-requests.gratuity-defaults'), ['gratuity_basis' => 'weeks', 'gratuity_rate' => '0'])
            ->assertSessionHasErrors(['gratuity_basis', 'gratuity_rate']);
        $this->actingAs($this->login(70))->post(route('bonus-requests.gratuity-defaults'), ['gratuity_basis' => 'percent', 'gratuity_rate' => '5'])->assertForbidden();
        $this->assertSame(['basis' => 'days', 'rate' => 15.0], BonusSetting::gratuityDefaults());
    }

    public function test_the_request_form_offers_gratuity_as_a_way_to_set_the_amount(): void
    {
        $page = $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk();

        $page->assertSee('Gratuity/service pay owed on the contract')->assertSee('id="gratuityBox"', false)->assertSee('id="contract_id"', false);
    }
    /* ---------------------------------------------------- ways to set the amount (the Settings tab) */

    /** Make the list of ways, as the migration does: the four built-in ways in it. */
    private function withWays(): void
    {
        (require database_path('migrations/2026_12_29_170000_create_bonus_ways_table.php'))->up();
    }

    private function addWay(string $label, string $method, string|int|null $value = null, string $help = ''): BonusWay
    {
        $this->actingAs($this->login(60))->post(route('bonus-requests.ways.store'), ['label' => $label, 'method' => $method, 'value' => $value, 'help' => $help])->assertSessionHasNoErrors();

        return BonusWay::where('label', $label)->firstOrFail();
    }

    /** What the Save button of the list posts: every way as it is now, with these changes (by key). */
    private function saveWays(array $changes = [], int $by = 60)
    {
        $ways = BonusWay::catalog()->mapWithKeys(fn (BonusWay $way) => [$way->id => array_merge([
            'label' => $way->label, 'value' => $way->value, 'help' => $way->help, 'active' => $way->active ? 1 : 0,
        ], $changes[$way->key] ?? [])])->all();

        return $this->actingAs($this->login($by))->post(route('bonus-requests.ways.save'), ['ways' => $ways]);
    }

    private function quoted(string $key, int $period = self::DEC): array
    {
        return $this->service()->quote(Staff::findOrFail(10), \App\Models\PayrollPeriod::find($period), ['element_id' => self::BONUS, 'basis' => $key]);
    }

    public function test_without_the_list_of_ways_the_four_built_in_ways_are_offered_as_before(): void
    {
        $this->assertSame(['fixed', 'percent', 'review', 'gratuity'], BonusWay::catalog()->pluck('key')->all());
        $this->assertSame('Gratuity/service pay owed on the contract', BonusWay::labelOf('gratuity'));
        $this->assertSame('fixed', $this->ask()->basis);

        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()->assertSee('The list of ways is not available yet')->assertDontSee('id="waysForm"', false);
        $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk()->assertSee('id="basis_fixed"', false)->assertSee('data-method="typed_amount"', false);
        $this->actingAs($this->login(60))->post(route('bonus-requests.ways.store'), ['label' => 'Christmas', 'method' => 'set_amount', 'value' => 5000])->assertStatus(409);
    }

    public function test_the_migration_puts_the_built_in_ways_in_the_list_once(): void
    {
        $this->withWays();
        $this->withWays();

        $this->assertSame([['fixed', 'typed_amount', 1], ['percent', 'typed_percent', 1], ['review', 'review', 1], ['gratuity', 'gratuity', 1]],
            BonusWay::catalog()->map(fn (BonusWay $way) => [$way->key, $way->method, (int) $way->is_builtin])->all());
        $this->assertSame('fixed', $this->ask()->basis, 'asking works with the list in place');
    }

    public function test_hr_can_rename_and_hide_the_ways_and_the_form_follows(): void
    {
        $this->withWays();
        $old = $this->ask(['basis' => 'percent', 'amount' => null, 'percent' => 10]);

        $this->saveWays(['fixed' => ['label' => 'Typed amount'], 'percent' => ['label' => 'Share of basic'], 'review' => ['active' => 0]])
            ->assertSessionHasNoErrors()->assertRedirect(route('bonus-requests.index', ['tab' => 'settings']));

        $this->assertSame(['Typed amount', 'Share of basic', 'From a performance review', 'Gratuity/service pay owed on the contract'], BonusWay::catalog()->pluck('label')->all());
        $this->assertSame('Share of basic', $old->fresh()->basis_label, 'a request shows the way by its name now');
        $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk()
            ->assertSee('Typed amount')->assertSee('id="basis_percent"', false)->assertDontSee('id="basis_review"', false);
        $this->assertStringContainsString('is not in use any more', implode(' ', $this->problems(['basis' => 'review'])));

        // A request made before its way was hidden can still be approved; a new one cannot be made
        $this->saveWays(['percent' => ['active' => 0]])->assertSessionHasNoErrors();
        $this->service()->approve($old, $this->login(80));
        $this->assertSame(1, PayrollPeriodItem::count());
        $this->assertStringContainsString('is not in use any more', implode(' ', $this->problems(['basis' => 'percent', 'percent' => 10], 10, self::JAN)));
    }

    public function test_the_order_of_the_ways_is_only_shown_and_cannot_be_typed(): void
    {
        $this->withWays();
        $order = fn () => BonusWay::catalog()->pluck('key')->all();
        $this->assertSame([1, 2, 3, 4], BonusWay::catalog()->pluck('sort_order')->all(), 'they start at 1, 2, 3, 4');

        $html = $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()->assertSee('Order')->getContent();
        $this->assertStringNotContainsString('][order]', $html, 'no box to type the order in');
        $this->assertStringNotContainsString('Move up', $html);
        preg_match_all('/<td class="text-center fw-semibold">(\d)<\/td>/', $html, $shown);
        $this->assertSame(['1', '2', '3', '4'], $shown[1], 'the number is shown as plain text');

        // Posting an order does nothing: the place of a way is not changed from this page
        $this->saveWays(['gratuity' => ['order' => 0, 'label' => 'Service pay']])->assertSessionHasNoErrors();
        $this->assertSame(['fixed', 'percent', 'review', 'gratuity'], $order());
        $this->assertSame([1, 2, 3, 4], BonusWay::catalog()->pluck('sort_order')->all());
        $this->assertSame('Service pay', BonusWay::where('key', 'gratuity')->value('label'));
        $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk()->assertSeeInOrder(['id="basis_fixed"', 'id="basis_percent"', 'id="basis_review"', 'id="basis_gratuity"'], false);
    }

    public function test_a_way_that_is_added_goes_to_the_next_number_and_never_past_9(): void
    {
        $this->withWays();
        $first = $this->addWay('One', 'set_amount', 100);
        $this->assertSame(5, $first->sort_order, 'after the four built in');
        foreach (['Two', 'Three', 'Four', 'Five', 'Six', 'Seven'] as $name) {
            $this->addWay($name, 'set_amount', 100);
        }
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 9, 9], BonusWay::catalog()->pluck('sort_order')->all(), 'the ninth way and the ones after it share the 9');
        $this->assertSame('Seven', BonusWay::catalog()->last()->label);
    }

    public function test_deleting_a_way_closes_the_gap_in_the_numbers(): void
    {
        $this->withWays();
        $this->addWay('One', 'set_amount', 100);
        $two = $this->addWay('Two', 'set_amount', 100);
        $this->addWay('Three', 'set_amount', 100);
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], BonusWay::catalog()->pluck('sort_order')->all());

        $this->actingAs($this->login(60))->post(route('bonus-requests.ways.delete', $two->id))->assertSessionHas('success');

        $this->assertSame(['One', 'Three'], BonusWay::catalog()->slice(4)->pluck('label')->values()->all());
        $this->assertSame([1, 2, 3, 4, 5, 6], BonusWay::catalog()->pluck('sort_order')->all());
    }

    public function test_the_names_must_differ_and_one_way_has_to_stay_in_use(): void
    {
        $this->withWays();
        $percent = BonusWay::where('key', 'percent')->value('id');

        $this->saveWays(['percent' => ['label' => 'a FIXED amount']])->assertSessionHasErrors("ways.{$percent}.label");
        $this->saveWays(['percent' => ['label' => 'Same'], 'review' => ['label' => 'same']])->assertSessionHasErrors('ways');
        $this->saveWays(['percent' => ['label' => '   ']])->assertSessionHasErrors();
        $this->saveWays(['fixed' => ['active' => 0], 'percent' => ['active' => 0], 'review' => ['active' => 0], 'gratuity' => ['active' => 0]])->assertSessionHasErrors('ways');

        $this->assertSame(['A fixed amount', 'A share of basic pay', 'From a performance review', 'Gratuity/service pay owed on the contract'], BonusWay::catalog()->pluck('label')->all(), 'nothing was saved');
        $this->assertSame(4, BonusWay::active()->count());
    }

    public function test_only_those_who_manage_the_settings_can_change_the_ways(): void
    {
        $this->withWays();
        $id = BonusWay::where('key', 'fixed')->value('id');

        $this->actingAs($this->login(70))->post(route('bonus-requests.ways.store'), ['label' => 'Christmas', 'method' => 'set_amount', 'value' => 5000])->assertForbidden();
        $this->saveWays(['fixed' => ['label' => 'Renamed']], 70)->assertForbidden();
        $this->actingAs($this->login(70))->post(route('bonus-requests.ways.delete', $id))->assertForbidden();
        $this->assertSame('A fixed amount', BonusWay::find($id)->label);

        $this->actingAs($this->login(70))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()
            ->assertSee('id="waysForm"', false)->assertDontSee('Add this way')->assertDontSee('Save the ways');
        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()
            ->assertSee('id="waysForm"', false)->assertSee('Add this way')->assertSee('Save the ways')->assertSee('Built in');
    }

    public function test_a_way_added_by_hr_sets_the_amount_without_anything_typed(): void
    {
        $this->withWays();
        $amount = $this->addWay('Christmas bonus', 'set_amount', 5000, 'Paid to everyone in December');
        $share = $this->addWay('Half month', 'set_percent', 50);
        $days = $this->addWay('Long service', 'set_days', '15');

        $this->assertSame(['way_' . $amount->id, 0, 'KES 5,000', '50% of basic pay', '15 days of basic pay'], [$amount->key, (int) $amount->is_builtin, $amount->valueText(), $share->valueText(), $days->valueText()]);
        $this->assertSame(['gratuity', $amount->key, $share->key, $days->key], BonusWay::catalog()->pluck('key')->slice(3)->values()->all(), 'new ways go at the end');

        // Basic pay is 30,000, so a day is 1,000 (30 days a month, as in the final dues)
        $set = $this->quoted($amount->key);
        $this->assertSame([5000.0, null, 'A set amount of KES 5,000.00', []], [$set['amount'], $set['percent'], $set['note'], $set['problems']]);
        $half = $this->quoted($share->key);
        $this->assertSame([15000.0, 50.0, '50% of basic pay'], [$half['amount'], $half['percent'], $half['note']]);
        $long = $this->quoted($days->key);
        $this->assertSame([15000.0, null, '15 days of basic pay at KES 1,000.00 a day', []], [$long['amount'], $long['percent'], $long['note'], $long['problems']]);

        // Asking: nothing is typed, the way supplies the figure
        $first = $this->ask(['basis' => $amount->key, 'amount' => null]);
        $this->assertSame(['5000.00', null, null, 'Christmas bonus'], [$first->amount, $first->basic_salary, $first->percent, $first->basis_label]);
        $second = $this->ask(['basis' => $days->key, 'amount' => null, 'period_id' => self::JAN]);
        $this->assertSame(['15000.00', '30000.00', null, '15 days of basic pay at KES 1,000.00 a day'], [$second->amount, $second->basic_salary, $second->percent, $second->basis_note]);
        $this->assertStringContainsString('Long service, 15 days of basic pay', $second->events->first()->details);

        // The list and the request page say how it was set, and approving pays it like any other
        $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['status' => 'all']))->assertOk()->assertSee('Christmas bonus')->assertSee('15 days of basic pay at KES 1,000.00 a day');
        $this->actingAs($this->login(60))->get(route('bonus-requests.show', $second->token))->assertOk()->assertSee('Long service')->assertSee('Basic pay KES 30,000.00');
        $this->service()->approve($first, $this->login(80));
        $this->assertSame([5000.0], PayrollPeriodItem::pluck('amount')->map(fn ($value) => (float) $value)->all());
    }

    public function test_the_form_and_the_check_know_the_ways_hr_added(): void
    {
        $this->withWays();
        $way = $this->addWay('Christmas bonus', 'set_amount', 5000, 'Paid to everyone in December');

        $this->actingAs($this->login(60))->get(route('bonus-requests.index'))->assertOk()
            ->assertSee('id="basis_' . $way->key . '"', false)->assertSee('data-method="set_amount"', false)
            ->assertSee('data-hint="KES 5,000. Paid to everyone in December"', false)->assertSee('id="wayHint"', false);
        $this->actingAs($this->login(60))->getJson(route('bonus-requests.check', ['staff' => 10, 'period' => self::DEC, 'element_id' => self::BONUS, 'basis' => $way->key]))
            ->assertOk()->assertJsonPath('amount', 5000)->assertJsonPath('problems', []);

        // Over the web, as the form posts it
        $this->actingAs($this->login(60))->post(route('bonus-requests.store'), ['staff_id' => 10, 'period_id' => self::DEC, 'element_id' => self::BONUS, 'basis' => $way->key, 'reason' => 'Year end'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([$way->key, '5000.00'], [BonusRequest::firstOrFail()->basis, BonusRequest::firstOrFail()->amount]);
        $this->actingAs($this->login(60))->post(route('bonus-requests.store'), ['staff_id' => 10, 'period_id' => self::JAN, 'element_id' => self::BONUS, 'basis' => 'way_999', 'reason' => 'Year end'])
            ->assertSessionHasErrors('bonus');
    }

    public function test_a_way_needs_a_sensible_figure_and_a_name(): void
    {
        $this->withWays();
        $store = fn (array $data) => $this->actingAs($this->login(60))->post(route('bonus-requests.ways.store'), $data);

        $store(['label' => 'No figure', 'method' => 'set_amount'])->assertSessionHasErrors('value');
        $store(['label' => 'Zero', 'method' => 'set_amount', 'value' => 0])->assertSessionHasErrors('value');
        $store(['label' => 'Too much', 'method' => 'set_percent', 'value' => 501])->assertSessionHasErrors('value');
        $store(['label' => 'A year and a day', 'method' => 'set_days', 'value' => 366])->assertSessionHasErrors('value');
        $store(['label' => 'Not a way', 'method' => 'review', 'value' => 5])->assertSessionHasErrors('method');
        $store(['label' => '', 'method' => 'set_days', 'value' => 5])->assertSessionHasErrors('label');
        $store(['label' => 'A FIXED AMOUNT', 'method' => 'set_days', 'value' => 5])->assertSessionHasErrors('label');
        $this->assertSame(4, BonusWay::count(), 'nothing was added');

        // A way whose amount is typed each time needs no figure, and any figure sent with it is ignored
        $typed = $this->addWay('Referral bonus', 'typed_amount', 999);
        $this->assertNull($typed->value);
        $this->assertSame([5000.0], [$this->service()->quote(Staff::findOrFail(10), \App\Models\PayrollPeriod::find(self::DEC), ['element_id' => self::BONUS, 'basis' => $typed->key, 'amount' => 5000])['amount']]);
        $this->assertSame(['Enter the amount.'], $this->service()->quote(Staff::findOrFail(10), \App\Models\PayrollPeriod::find(self::DEC), ['element_id' => self::BONUS, 'basis' => $typed->key])['problems']);

        // The figure of a way can be changed later, and the company limit still applies to it
        $way = $this->addWay('Big one', 'set_percent', 200);
        BonusSetting::put(BonusSetting::MAX_PERCENT, 100);
        $this->assertStringContainsString('More than the company limit', implode(' ', $this->quoted($way->key)['problems']));
        $this->saveWays([$way->key => ['value' => 80]])->assertSessionHasNoErrors();
        $this->assertSame([24000.0, []], [$this->quoted($way->key)['amount'], $this->quoted($way->key)['problems']], '80% of 30,000, within the limit');
        $this->saveWays([$way->key => ['value' => 0]])->assertSessionHasErrors();
    }

    public function test_a_way_that_was_used_can_be_hidden_but_not_deleted(): void
    {
        $this->withWays();
        $unused = $this->addWay('Never used', 'set_amount', 100);
        $used = $this->addWay('Christmas bonus', 'set_amount', 5000);
        $this->ask(['basis' => $used->key, 'amount' => null]);
        $delete = fn (BonusWay $way) => $this->actingAs($this->login(60))->post(route('bonus-requests.ways.delete', $way->id));

        $delete($unused)->assertSessionHas('success');
        $this->assertNull(BonusWay::find($unused->id));
        $delete($used)->assertSessionHas('error');
        $this->assertNotNull(BonusWay::find($used->id), 'it stays on record');
        $delete(BonusWay::where('key', 'fixed')->first())->assertSessionHas('error');
        $this->assertNotNull(BonusWay::where('key', 'fixed')->first(), 'a built-in way is only hidden');
        $this->actingAs($this->login(60))->post(route('bonus-requests.ways.delete', 99999))->assertNotFound();

        $this->saveWays([$used->key => ['active' => 0]])->assertSessionHasNoErrors();
        $this->assertSame('Christmas bonus', BonusRequest::firstOrFail()->basis_label, 'a hidden way still names the requests made with it');
    }

    public function test_the_settings_tab_lists_the_ways_with_a_script_that_works(): void
    {
        $this->withWays();
        $this->addWay('Christmas bonus', 'set_amount', 5000, 'Paid to everyone in December');

        $html = $this->actingAs($this->login(60))->get(route('bonus-requests.index', ['tab' => 'settings']))->assertOk()
            ->assertSee('Ways to set the amount')->assertSee('A set amount')->assertSee('Christmas bonus')->assertSee('KES')->assertSee('id="addWayForm"', false)
            ->assertSee('Gratuity/service pay owed on the contract')->getContent();
        file_put_contents(getenv('BONUS_PAGE_DUMP') ?: sys_get_temp_dir() . '/bonus-settings-page.html', $html);
    }
}
