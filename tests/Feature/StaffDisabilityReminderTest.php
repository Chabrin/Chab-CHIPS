<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use App\Services\StaffDisabilityExpiry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * HR is reminded, in the bell, about tax exemption certificates that are about to run out or already have, and about staff marked as
 * having a disability whose expiry date is not recorded. It works like the work permit reminder.
 */
class StaffDisabilityReminderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        Model::unsetEventDispatcher();
        $this->clock('2026-11-24 09:00:00');
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            foreach (['full_names', 'staff_number', 'disability'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('current_status_id')->default(1);
            $t->date('disability_exemption_expiry')->nullable();
        });
        Schema::create('josya_users', function (Blueprint $t) { $t->id(); $t->string('name'); $t->integer('block')->default(0); });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_role_user', function (Blueprint $t) { $t->integer('user_id'); $t->integer('role_id'); $t->string('user_type'); });
        (require database_path('migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        DB::table('josya_users')->insert([['id' => 1, 'name' => 'Hannah HR'], ['id' => 2, 'name' => 'Daniel Director'], ['id' => 3, 'name' => 'Peter Other']]);
        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'directors'], ['id' => 3, 'name' => 'accountant']]);
        DB::table('cb_role_user')->insert([
            ['user_id' => 1, 'role_id' => 1, 'user_type' => User::class],
            ['user_id' => 2, 'role_id' => 2, 'user_type' => User::class],
            ['user_id' => 3, 'role_id' => 3, 'user_type' => User::class],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function clock(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'Africa/Nairobi'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($date, 'Africa/Nairobi'));
    }

    private function person(string $name, ?string $expiry, string $disability = 'YES', int $status = 1): int
    {
        return DB::table('sys_staff')->insertGetId(['full_names' => $name, 'staff_number' => 'E-' . uniqid(), 'disability' => $disability, 'disability_exemption_expiry' => $expiry, 'current_status_id' => $status]);
    }

    public function test_the_summary_counts_expired_soon_and_missing_and_skips_the_rest(): void
    {
        $this->person('Expired', '2026-11-01');
        $this->person('Tomorrow', '2026-11-25');
        $this->person('In a month', '2026-12-20');
        $this->person('In two months', '2027-01-20');
        $this->person('Far away', '2028-01-01');
        $this->person('No date', null);
        $this->person('Not disabled', '2026-11-25', 'NO');
        $this->person('Left', '2026-11-25', 'YES', 3);
        $this->person('Left and no date', null, 'YES', 3);
        $this->person('Lower case answer', '2026-11-26', 'yes');

        $summary = app(StaffDisabilityExpiry::class)->summary();

        $this->assertSame(1, $summary['expired']);
        $this->assertSame(2, $summary['due_14'], 'tomorrow and the lower-case answer');
        $this->assertSame(3, $summary['due_30']);
        $this->assertSame(4, $summary['due_60'], 'the one two months away is just inside 60 days');
        $this->assertSame(1, $summary['missing'], 'only the one who has not left');
        $this->assertSame(['Expired', 'Tomorrow', 'Lower case answer', 'In a month', 'In two months'], array_column($summary['staff'], 'name'), 'soonest first');
        $this->assertSame(-23, $summary['staff'][0]['days']);
    }

    public function test_the_message_says_what_needs_attention_or_nothing(): void
    {
        $service = app(StaffDisabilityExpiry::class);
        $this->assertNull($service->message($service->summary()));

        $this->person('Expired', '2026-11-01');
        $this->person('Tomorrow', '2026-11-25');
        $this->person('No date', null);
        $this->person('No date either', null);
        $message = $service->message($service->summary());

        $this->assertStringContainsString('1 tax exemption certificate has already expired', $message);
        $this->assertStringContainsString('1 expires within 60 days (1 within 14 days)', $message);
        $this->assertStringContainsString('2 staff members are marked as having a disability with no certificate expiry date recorded', $message);
    }

    public function test_a_single_missing_date_is_worded_in_the_singular(): void
    {
        $this->person('No date', null);
        $service = app(StaffDisabilityExpiry::class);

        $this->assertStringContainsString('1 staff member is marked as having a disability with no certificate expiry date recorded', $service->message($service->summary()));
    }

    public function test_the_command_tells_the_hr_manager_and_directors_and_nobody_else(): void
    {
        $this->person('Tomorrow', '2026-11-25');

        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        $recipients = Notification::where('type', 'DisabilityCertificateExpirySummary')->pluck('notifiable_id')->sort()->values()->all();
        $this->assertSame([1, 2], $recipients, 'HR Manager and Directors, not the accountant');
        $notification = Notification::first();
        $this->assertSame('Tax exemption certificates', $notification->title);
        $this->assertStringContainsString('expires within 60 days', $notification->message);
    }

    public function test_it_reminds_about_a_missing_date_even_when_nothing_is_due(): void
    {
        $this->person('No date', null);

        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        $this->assertSame(2, Notification::count());
        $this->assertStringContainsString('no certificate expiry date recorded', Notification::first()->message);
    }

    public function test_running_it_again_updates_the_unread_one_instead_of_adding_another(): void
    {
        $this->person('Tomorrow', '2026-11-25');
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();
        $this->person('Next week', '2026-12-01');

        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        $this->assertSame(2, Notification::count(), 'one each, updated');
        $this->assertSame(2, Notification::first()->data['due_14']);
    }

    public function test_once_read_it_is_not_repeated_the_same_day_but_is_the_next_day(): void
    {
        $this->person('Tomorrow', '2026-11-25');
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();
        Notification::query()->update(['read_at' => now()]);

        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();
        $this->assertSame(2, Notification::count(), 'nothing new the same day');

        $this->clock('2026-11-25 09:00:00');
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();
        $this->assertSame(4, Notification::count(), 'a fresh reminder the next day');
    }

    public function test_it_is_cleared_when_nothing_needs_attention_any_more(): void
    {
        $id = $this->person('Tomorrow', '2026-11-25');
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        DB::table('sys_staff')->where('id', $id)->update(['disability_exemption_expiry' => '2028-01-01']);
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        $this->assertSame(0, Notification::whereNull('read_at')->count());
        $this->assertSame('No tax exemption certificates need attention now.', Notification::first()->message);
    }

    public function test_it_is_cleared_when_a_missing_date_is_filled_in(): void
    {
        $id = $this->person('No date', null);
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        DB::table('sys_staff')->where('id', $id)->update(['disability_exemption_expiry' => '2028-01-01']);
        $this->artisan('hr:check-expiring-disability-certificates')->assertSuccessful();

        $this->assertSame(0, Notification::whereNull('read_at')->count());
    }

    public function test_a_dry_run_saves_nothing_and_the_command_is_scheduled_daily(): void
    {
        $this->person('Tomorrow', '2026-11-25');

        $this->artisan('hr:check-expiring-disability-certificates --dry-run')->assertSuccessful();

        $this->assertSame(0, Notification::count());
        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($event) => str_contains($event->command, 'hr:check-expiring-disability-certificates'));
        $this->assertTrue($scheduled);
    }

    public function test_the_work_permit_reminder_still_works_the_same_way(): void
    {
        Schema::table('sys_staff', function (Blueprint $t) { $t->date('work_permit_expiry')->nullable(); $t->string('work_permit_number')->nullable(); });
        DB::table('sys_staff')->insert(['full_names' => 'Permit', 'staff_number' => 'E-9', 'work_permit_number' => 'WP1', 'work_permit_expiry' => '2026-11-25']);

        $this->artisan('hr:check-expiring-permits')->assertSuccessful();

        $this->assertSame([1, 2], Notification::where('type', 'WorkPermitExpirySummary')->pluck('notifiable_id')->sort()->values()->all());
        $this->assertSame('Work permits', Notification::first()->title);
        $this->assertSame(0, Notification::where('type', 'DisabilityCertificateExpirySummary')->count(), 'the two reminders are kept apart');
    }
}
