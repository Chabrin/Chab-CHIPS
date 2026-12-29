<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Mail\StaffExitClearanceNoticeMail;
use App\Models\EmployeeTermination;
use App\Models\EmployeeTerminationEvent;
use App\Models\ExitWay;
use App\Models\Staff;
use App\Models\User;
use App\Services\Exits\ExitClearanceNotice;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\StaffExits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The notice to clear: an exit with Absconded (or any way HR sets to send one) emails the person to come and clear within 14 days, HR can record
 * that it was given another way, and only after those days can the assets be recorded as Not returned and the handover as Not done.
 *
 * Nothing here can send a real email: the mailer is forced to "array" and every test fakes the mail. Today is 11 Dec 2026. Staff 10 is the person
 * who absconds; users 1060 (HR manager), 1070 (accountant) and 1080 (a director) are the people with roles.
 */
class ExitClearanceNoticeTest extends TestCase
{
    use BuildsStaffExitTables;
    use RendersPagesWithPlainLayout;

    private const EVERYTHING = ['read_employee_terminations', 'create_employee_terminations', 'update_employee_terminations'];

    protected function setUp(): void
    {
        parent::setUp();
        // No test may send a real email, whatever the local .env says
        config(['mail.default' => 'array', 'exits.clearance_notice_contact' => null]);
        Mail::fake();

        Model::unsetEventDispatcher();
        $this->usePlainLayout(true);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $this->buildStaffExitTables(false);
        (require database_path('migrations/2026_12_28_110000_create_hr_exit_ways.php'))->up();
        (require database_path('migrations/2026_12_29_100000_add_clearance_notice_to_exits.php'))->up();
        DB::table('cb_role_user')->insert([['role_id' => 1, 'user_id' => 1060], ['role_id' => 2, 'user_id' => 1070], ['role_id' => 3, 'user_id' => 1080]]);
        Schema::table('cb_role_user', fn (Blueprint $t) => $t->string('user_type')->default(User::class));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
        Storage::fake('public');
        $this->emails(10, 'amos.personal@example.test', 'amos.work@example.test');
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function emails(int $staffId, ?string $personal, ?string $official): void
    {
        DB::table('sys_staff')->where('id', $staffId)->update(['personal_email' => $personal, 'email_address' => $official]);
    }

    private function person(array $permissions, int $id = 1060): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $has = fn ($permission) => in_array($permission, $permissions, true);
        $roles = [1060 => ['hr_manager'], 1070 => ['accountant'], 1080 => ['directors']][$id] ?? [];
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has);
        $user->shouldReceive('hasRole')->andReturnUsing(fn ($wanted) => count(array_intersect((array) $wanted, $roles)) > 0);
        $user->forceFill(['id' => $id, 'name' => 'HR Person']);

        return $user;
    }

    private function hr(): User
    {
        return $this->person(self::EVERYTHING, 1060);
    }

    private function exits(): StaffExits
    {
        return app(StaffExits::class);
    }

    private function notices(): ExitClearanceNotice
    {
        return app(ExitClearanceNotice::class);
    }

    private function details(array $overrides = []): array
    {
        return array_merge(['staff_id' => 10, 'way' => ExitTypes::ABSCONDED, 'notice_date' => null, 'last_working_day' => '2026-12-05', 'reason' => 'Has not reported to work since 5 December.'], $overrides);
    }

    private function absconded(array $overrides = []): EmployeeTermination
    {
        return $this->exits()->start($this->details($overrides), [], 1060);
    }

    private function refusal(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Expected the save to be refused.');
    }

    /** The bell alerts of a type, as user ids. */
    private function bells(string $type): array
    {
        return DB::table('notifications')->where('type', $type)->orderBy('notifiable_id')->pluck('notifiable_id')->map(fn ($id) => (int) $id)->all();
    }

    private function events(EmployeeTermination $exit, string $type): array
    {
        return EmployeeTerminationEvent::where('termination_id', $exit->id)->where('type', $type)->orderBy('id')->pluck('summary')->all();
    }

    // ── the switch on the ways ───────────────────────────────────────────

    public function test_only_absconded_sends_a_notice_to_clear_to_begin_with(): void
    {
        $ways = ExitWay::orderBy('id')->get();

        $this->assertSame([ExitTypes::ABSCONDED], $ways->where('sends_clearance_notice', true)->pluck('id')->all());
        $this->assertTrue(ExitTypes::sendsClearanceNotice(ExitTypes::ABSCONDED));
        $this->assertFalse(ExitTypes::sendsClearanceNotice(ExitTypes::RESIGNATION));
        $this->assertSame([ExitTypes::ABSCONDED], ExitTypes::withClearanceNotice());
    }

    public function test_running_the_migration_again_does_not_undo_what_hr_chose(): void
    {
        ExitTypes::ways()->update(ExitWay::findOrFail(ExitTypes::ABSCONDED), ['name' => 'Absconded', 'sends_clearance_notice' => '0']);

        (require database_path('migrations/2026_12_29_100000_add_clearance_notice_to_exits.php'))->up();

        $this->assertFalse(ExitWay::findOrFail(ExitTypes::ABSCONDED)->sends_clearance_notice);
        $this->assertFalse(ExitTypes::sendsClearanceNotice(ExitTypes::ABSCONDED));
    }

    public function test_hr_can_make_another_way_send_the_notice_and_the_exit_follows_it(): void
    {
        $way = ExitTypes::ways()->create(['name' => 'Dismissal for absence', 'sends_clearance_notice' => '1', 'is_active' => '1']);

        $exit = $this->exits()->start($this->details(['way' => $way->id]), [], 1060);

        $this->assertSame('sent', $exit->clearance_notice_status);
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
    }

    public function test_nothing_is_sent_and_no_way_sends_a_notice_until_the_exit_fields_are_there(): void
    {
        Schema::table('hr_employment_termination', fn (Blueprint $t) => $t->dropColumn([
            'clearance_notice_via', 'clearance_notice_status', 'clearance_notice_to', 'clearance_notice_note', 'clearance_notice_sent_at',
            'clearance_notice_due', 'clearance_notice_by', 'clearance_notice_reminded_at', 'clearance_notice_lapsed_at',
        ]));
        ExitTypes::ways()->flush();

        $this->assertFalse(ExitTypes::sendsClearanceNotice(ExitTypes::ABSCONDED));
        $exit = $this->absconded();

        Mail::assertNothingSent();
        $this->assertNull($this->notices()->summary($exit));
        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind());
    }

    // ── sending it ───────────────────────────────────────────────────────

    public function test_starting_an_absconded_exit_emails_the_notice_and_the_days_start_when_it_goes_out(): void
    {
        $exit = $this->absconded();

        Mail::assertSent(StaffExitClearanceNoticeMail::class, function (StaffExitClearanceNoticeMail $mail) {
            return $mail->hasTo('amos.personal@example.test') && $mail->hasTo('amos.work@example.test')
                && $mail->name === 'Person 10' && $mail->days === 14 && $mail->due->toDateString() === '2026-12-25';
        });
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
        $this->assertSame('sent', $exit->clearance_notice_status);
        $this->assertSame('email', $exit->clearance_notice_via);
        $this->assertSame(['amos.personal@example.test', 'amos.work@example.test'], $exit->clearance_notice_to);
        $this->assertSame('2026-12-25', $exit->clearance_notice_due->toDateString());
        $this->assertSame('2026-12-11', $exit->clearance_notice_sent_at->toDateString());
        $this->assertSame(1060, (int) $exit->clearance_notice_by);
        $this->assertSame(['The notice to clear was emailed to amos.personal@example.test, amos.work@example.test. Person 10 has until 25 Dec 2026 to clear.'], $this->events($exit, 'notice_sent'));
    }

    public function test_the_email_on_the_wire_names_the_person_the_date_and_both_parts(): void
    {
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['exits.clearance_notice_contact' => 'HR office, 3rd floor, Chabrin House']);
        $this->absconded();

        $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $email = $sent->first()->getOriginalMessage();
        $this->assertSame('Notice to clear with Chabrin Agencies Limited by Friday, 25 December 2026', $email->getSubject());
        $this->assertSame(['amos.personal@example.test', 'amos.work@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame('Chabrin Agencies Limited', $email->getFrom()[0]->getName());
        foreach ([$email->getHtmlBody(), $email->getTextBody()] as $body) {
            $this->assertStringContainsString('Dear Person 10', $body);
            $this->assertStringContainsString('Friday, 25 December 2026', $body);
            $this->assertStringContainsString('14 days', $body);
            $this->assertStringContainsString('last recorded working day is 5 December 2026', $body);
            $this->assertStringContainsString('HR office, 3rd floor, Chabrin House', $body);
            $this->assertStringContainsString('without your clearance', $body);
        }
    }

    public function test_a_name_stored_in_capitals_opens_the_letter_in_title_case_and_a_typed_name_is_left_alone(): void
    {
        $due = CarbonImmutable::parse('2026-12-25');

        $caps = new StaffExitClearanceNoticeMail('CYNTHIA BITUTU', null, $due, 14, null);
        $this->assertStringContainsString('Dear Cynthia Bitutu,', $caps->render());
        $this->assertStringNotContainsString('CYNTHIA BITUTU', $caps->render());
        $this->assertSame('CYNTHIA BITUTU', $caps->name, 'the stored name itself is not changed');

        $this->assertSame('Mc Donald-Otieno', (new StaffExitClearanceNoticeMail('MC DONALD-OTIENO', null, $due, 14))->displayName());
        $this->assertSame('Jane van der Berg', (new StaffExitClearanceNoticeMail('Jane van der Berg', null, $due, 14))->displayName());
        $this->assertSame('Person 10', (new StaffExitClearanceNoticeMail('Person 10', null, $due, 14))->displayName());
    }

    public function test_the_contact_line_is_left_out_when_none_is_set_and_a_future_last_day_is_not_quoted(): void
    {
        $exit = $this->absconded(['last_working_day' => '2026-12-20']);

        Mail::assertSent(StaffExitClearanceNoticeMail::class, fn (StaffExitClearanceNoticeMail $mail) => $mail->lastDay === null && $mail->contact === null);
        $html = (new StaffExitClearanceNoticeMail('Person 10', null, CarbonImmutable::parse('2026-12-25'), 14, null))->render();
        $this->assertStringNotContainsString('You can reach HR at', $html);
        $this->assertStringNotContainsString('last recorded working day', $html);
        $this->assertSame('sent', $exit->clearance_notice_status);
    }

    public function test_the_personal_address_comes_first_a_bad_address_is_dropped_and_the_same_address_is_used_once(): void
    {
        $staff = fn (?string $personal, ?string $official) => (new Staff())->forceFill(['personal_email' => $personal, 'email_address' => $official]);

        $this->assertSame(['p@example.test', 'w@example.test'], $this->notices()->addresses($staff('p@example.test', 'w@example.test')));
        $this->assertSame(['w@example.test'], $this->notices()->addresses($staff('not an address', ' w@example.test ')));
        $this->assertSame(['Same@example.test'], $this->notices()->addresses($staff('Same@example.test', 'same@example.test')));
        $this->assertSame([], $this->notices()->addresses($staff('', null)));
        $this->assertSame([], $this->notices()->addresses(null));
    }

    public function test_with_only_the_official_address_the_notice_goes_there(): void
    {
        $this->emails(10, null, 'amos.work@example.test');

        $exit = $this->absconded();

        Mail::assertSent(StaffExitClearanceNoticeMail::class, fn ($mail) => $mail->hasTo('amos.work@example.test') && !$mail->hasTo('amos.personal@example.test'));
        $this->assertSame(['amos.work@example.test'], $exit->clearance_notice_to);
    }

    public function test_with_no_address_nothing_is_sent_and_hr_is_told_to_record_how_it_was_given(): void
    {
        $this->emails(10, null, null);

        $exit = $this->absconded();

        Mail::assertNothingSent();
        $this->assertNull($exit->clearance_notice_status);
        $summary = $this->notices()->summary($exit);
        $this->assertSame('none', $summary['status']);
        $this->assertFalse($summary['can_email']);
        $this->assertStringContainsString('no email address on their staff record', $this->notices()->startedNote($exit));
        $this->assertStringContainsString('Give Person 10 the notice to clear (14 days)', $this->notices()->nextStep($exit));
    }

    public function test_a_way_that_sends_no_notice_sends_nothing_and_has_no_notice_block(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);

        Mail::assertNothingSent();
        $this->assertNull($exit->clearance_notice_status);
        $this->assertNull($this->notices()->summary($exit));
        $this->assertNull($this->notices()->nextStep($exit));
        $this->assertSame('', $this->notices()->startedNote($exit));
    }

    public function test_changing_an_exit_to_absconded_sends_it_once_and_changing_it_again_does_not_send_it_twice(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);
        Mail::assertNothingSent();

        $exit = $this->exits()->updateDetails($exit, $this->details(['way' => ExitTypes::ABSCONDED]), [], 1060);
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
        $this->assertSame('sent', $exit->clearance_notice_status);

        $this->exits()->updateDetails($exit, $this->details(['way' => ExitTypes::ABSCONDED, 'reason' => 'Still absent, reason changed.']), [], 1060);
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
    }

    public function test_a_past_exit_sends_no_notice(): void
    {
        DB::table('sys_staff')->where('id', 10)->update(['current_status_id' => 3]);

        $this->exits()->recordPast($this->details(['last_working_day' => '2026-10-05']), [], 1060);

        Mail::assertNothingSent();
    }

    public function test_when_the_mail_server_fails_the_exit_is_still_saved_no_days_start_and_hr_is_told(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $exit = $this->absconded();

        $exit = $exit->fresh();
        $this->assertTrue($exit->isOpen());
        $this->assertSame('failed', $exit->clearance_notice_status);
        $this->assertNull($exit->clearance_notice_due);
        $this->assertNull($exit->clearance_notice_sent_at);
        $this->assertSame([1060, 1080], $this->bells('StaffExitNoticeFailed'));
        $this->assertCount(1, $this->events($exit, 'notice_failed'));
        $summary = $this->notices()->summary($exit);
        $this->assertSame('failed', $summary['status']);
        $this->assertFalse($summary['lapsed']);
        $this->assertStringContainsString('could not be emailed', $this->notices()->nextStep($exit));
    }

    public function test_after_a_failure_hr_sends_it_again_and_the_days_start_then(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));
        $exit = $this->absconded();
        $this->assertSame('failed', $exit->fresh()->clearance_notice_status);
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        Mail::fake();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 09:00:00'));
        $exit = $this->notices()->send($exit->fresh(), 1060);

        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
        $this->assertSame('sent', $exit->clearance_notice_status);
        $this->assertSame('2026-12-26', $exit->clearance_notice_due->toDateString());
    }

    public function test_sending_it_again_keeps_the_first_day_and_the_deadline(): void
    {
        $exit = $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00'));
        $this->emails(10, 'new.address@example.test', 'amos.work@example.test');

        $exit = $this->notices()->send($exit->fresh(), 1060);

        Mail::assertSent(StaffExitClearanceNoticeMail::class, 2);
        Mail::assertSent(StaffExitClearanceNoticeMail::class, fn ($mail) => $mail->hasTo('new.address@example.test') && $mail->due->toDateString() === '2026-12-25');
        $this->assertSame('2026-12-25', $exit->clearance_notice_due->toDateString());
        $this->assertSame('2026-12-11', $exit->clearance_notice_sent_at->toDateString());
        $this->assertStringContainsString('emailed again', $this->events($exit, 'notice_sent')[1]);
        $this->assertStringContainsString('The deadline stays 25 Dec 2026', $this->events($exit, 'notice_sent')[1]);
    }

    public function test_a_second_email_that_fails_leaves_the_first_notice_and_its_deadline_standing(): void
    {
        $exit = $this->absconded();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp is down'));

        $exit = $this->notices()->send($exit->fresh(), 1060)->fresh();

        $this->assertSame('sent', $exit->clearance_notice_status);
        $this->assertSame('2026-12-25', $exit->clearance_notice_due->toDateString());
        $this->assertStringContainsString('The earlier notice and its deadline stand', $this->events($exit, 'notice_failed')[0]);
    }

    public function test_a_notice_for_an_exit_that_was_cancelled_while_it_waited_is_not_sent(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);
        $exit->forceFill(['termination_reason_id' => (string) ExitTypes::ABSCONDED, 'clearance_notice_status' => 'sending', 'clearance_notice_via' => 'email',
            'clearance_notice_to' => ['amos.work@example.test']])->save();
        $this->exits()->cancel($exit->fresh(), 'Started by mistake', 1060);

        $this->notices()->deliver($exit->id);

        Mail::assertNothingSent();
        $this->assertSame('sending', $exit->fresh()->clearance_notice_status);
    }

    // ── giving it another way ────────────────────────────────────────────

    public function test_hr_records_that_the_notice_was_given_another_way_and_the_days_count_from_that_day(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();

        $exit = $this->notices()->recordGiven($exit, ['given_on' => '2026-12-08', 'how' => 'Phoned his personal number and told his brother'], 1060);

        $this->assertSame('sent', $exit->clearance_notice_status);
        $this->assertSame('other', $exit->clearance_notice_via);
        $this->assertSame('Phoned his personal number and told his brother', $exit->clearance_notice_note);
        $this->assertSame('2026-12-08', $exit->clearance_notice_sent_at->toDateString());
        $this->assertSame('2026-12-22', $exit->clearance_notice_due->toDateString());
        $this->assertSame(1060, (int) $exit->clearance_notice_by);
        $this->assertSame(['The notice to clear was given another way on 08 Dec 2026: Phoned his personal number and told his brother. Person 10 has until 22 Dec 2026 to clear.'], $this->events($exit, 'notice_given'));
        Mail::assertNothingSent();
    }

    public function test_the_history_line_does_not_double_the_full_stop_when_hr_ends_with_one(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();

        $exit = $this->notices()->recordGiven($exit, ['given_on' => '2026-12-10', 'how' => 'Told his brother, who promised to pass it on.  '], 1060);

        $this->assertSame(['The notice to clear was given another way on 10 Dec 2026: Told his brother, who promised to pass it on. Person 10 has until 24 Dec 2026 to clear.'], $this->events($exit, 'notice_given'));
        $this->assertSame('Told his brother, who promised to pass it on.', $exit->clearance_notice_note, 'the note itself is kept as typed, without the spaces round it');
    }

    public function test_recording_a_new_notice_replaces_the_one_that_was_emailed_and_restarts_the_days(): void
    {
        $exit = $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00'));

        $exit = $this->notices()->recordGiven($exit->fresh(), ['given_on' => '2026-12-14', 'how' => 'Delivered to his home address'], 1060);

        $this->assertSame('2026-12-28', $exit->clearance_notice_due->toDateString());
        $this->assertStringContainsString('This replaces the notice emailed on 11 Dec 2026.', $this->events($exit, 'notice_given')[0]);
    }

    public function test_the_day_and_the_how_are_checked(): void
    {
        $exit = $this->absconded();

        $errors = $this->refusal(fn () => $this->notices()->recordGiven($exit, ['given_on' => '', 'how' => ''], 1060));
        $this->assertSame(['given_on', 'how'], array_keys($errors));
        $this->assertArrayHasKey('given_on', $this->refusal(fn () => $this->notices()->recordGiven($exit, ['given_on' => '2026-12-12', 'how' => 'Phoned him on his number'], 1060)));
        $this->assertArrayHasKey('given_on', $this->refusal(fn () => $this->notices()->recordGiven($exit, ['given_on' => '11/12/2026', 'how' => 'Phoned him on his number'], 1060)));
        $this->assertArrayHasKey('how', $this->refusal(fn () => $this->notices()->recordGiven($exit, ['given_on' => '2026-12-10', 'how' => 'ok'], 1060)));
        $this->assertSame('sent', $exit->fresh()->clearance_notice_status, 'the emailed notice is untouched by refused saves');
        $this->assertSame('email', $exit->fresh()->clearance_notice_via);
    }

    public function test_the_notice_cannot_be_given_for_a_way_that_sends_none_or_an_exit_that_is_closed(): void
    {
        $other = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);
        $this->assertStringContainsString('does not send a notice to clear', $this->refusal(fn () => $this->notices()->recordGiven($other, ['given_on' => '2026-12-10', 'how' => 'Phoned him'], 1060))['notice'][0]);
        $this->assertStringContainsString('does not send a notice to clear', $this->refusal(fn () => $this->notices()->send($other, 1060))['notice'][0]);

        $exit = $this->absconded(['staff_id' => 11]);
        $this->exits()->cancel($exit, 'Started by mistake', 1060);
        $this->assertStringContainsString('was cancelled', $this->refusal(fn () => $this->notices()->recordGiven($exit->fresh(), ['given_on' => '2026-12-10', 'how' => 'Phoned him'], 1060))['notice'][0]);
    }

    public function test_emailing_is_refused_without_an_address_and_after_the_notice_was_given_another_way(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();
        $this->assertStringContainsString('no valid email address', $this->refusal(fn () => $this->notices()->send($exit, 1060))['notice'][0]);

        $this->emails(10, 'amos.personal@example.test', null);
        $exit = $this->notices()->recordGiven($exit->fresh(), ['given_on' => '2026-12-10', 'how' => 'Phoned him on his number'], 1060);
        $this->assertFalse($this->notices()->summary($exit)['can_email']);
        $this->assertStringContainsString('already given another way', $this->refusal(fn () => $this->notices()->send($exit, 1060))['notice'][0]);
    }

    // ── what the days allow ──────────────────────────────────────────────

    public function test_not_returned_and_not_done_are_refused_until_the_days_are_over(): void
    {
        $exit = $this->absconded();

        // On the last day it is still refused; the day after, it is allowed
        $this->travelTo(CarbonImmutable::parse('2026-12-25 09:00:00'));
        $errors = $this->refusal(fn () => $this->exits()->saveClearance($exit->fresh(), ['assets_status' => 'not_returned', 'handover_status' => 'not_done'], 1060));
        $this->assertSame(['assets_status', 'handover_status'], array_keys($errors));
        $this->assertStringContainsString('has until 25 Dec 2026 to clear', $errors['assets_status'][0]);

        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00'));
        $saved = $this->exits()->saveClearance($exit->fresh(), ['assets_status' => 'not_returned', 'assets_notes' => 'Laptop and ID card', 'handover_status' => 'not_done'], 1060);

        $this->assertTrue($saved->clearanceDone());
        $this->assertSame('not_returned', $saved->assets_status);
        $this->assertSame('not_done', $saved->handover_status);
        $check = $this->exits()->state($saved)['checks']['clearance'];
        $this->assertTrue($check['ok']);
        $this->assertSame('Assets: not returned. Handover: not done.', $check['detail']);
        $this->assertSame(['Clearance saved. Assets: not returned. Handover: not done.'], $this->events($saved, 'clearance'));
    }

    public function test_a_person_who_does_clear_is_recorded_as_always_even_while_the_days_run(): void
    {
        $exit = $this->absconded();

        $saved = $this->exits()->saveClearance($exit, ['assets_status' => 'returned', 'handover_status' => 'done', 'handover_staff_id' => 11], 1060);

        $this->assertTrue($saved->clearanceDone());
    }

    public function test_the_two_answers_are_refused_without_a_notice_or_for_a_way_that_sends_none(): void
    {
        $this->emails(10, null, null);
        $noNotice = $this->absconded();
        $errors = $this->refusal(fn () => $this->exits()->saveClearance($noNotice, ['assets_status' => 'not_returned'], 1060));
        $this->assertStringContainsString("Give Person 10 the notice to clear first. 'Not returned' can be recorded once its 14 days have ended.", $errors['assets_status'][0]);

        $other = $this->exits()->start($this->details(['staff_id' => 11, 'way' => ExitTypes::OTHER]), [], 1060);
        $errors = $this->refusal(fn () => $this->exits()->saveClearance($other, ['handover_status' => 'not_done'], 1060));
        $this->assertStringContainsString("'Not done' can only be recorded for a way of leaving that sends a notice to clear", $errors['handover_status'][0]);
    }

    public function test_an_answer_already_saved_can_stay_when_the_clearance_is_saved_again(): void
    {
        $exit = $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 09:00:00'));
        $exit = $this->exits()->saveClearance($exit->fresh(), ['assets_status' => 'not_returned', 'handover_status' => 'not_done'], 1060);

        // The way is changed to one that sends no notice: the saved answers are kept, and saving a note on them does not trip over them
        $exit = $this->exits()->updateDetails($exit, $this->details(['way' => ExitTypes::OTHER]), [], 1060);
        $saved = $this->exits()->saveClearance($exit, ['assets_status' => 'not_returned', 'assets_notes' => 'Phone also missing', 'handover_status' => 'not_done'], 1060);
        $this->assertSame('Phone also missing', $saved->assets_notes);

        // ... but once the answer is changed it cannot be put back for a way that sends no notice
        $saved = $this->exits()->saveClearance($saved, ['assets_status' => 'returned', 'handover_status' => 'done'], 1060);
        $errors = $this->refusal(fn () => $this->exits()->saveClearance($saved, ['assets_status' => 'not_returned'], 1060));
        $this->assertStringContainsString("'Not returned' can only be recorded for a way of leaving that sends a notice to clear", $errors['assets_status'][0]);
    }

    public function test_the_clearance_check_says_what_to_do_at_each_point(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();
        $detail = fn (EmployeeTermination $e) => $this->exits()->state($e->fresh())['checks']['clearance']['detail'];

        $this->assertStringContainsString('Give Person 10 the notice to clear (14 days)', $detail($exit));

        $exit = $this->notices()->recordGiven($exit, ['given_on' => '2026-12-11', 'how' => 'Phoned him on his number'], 1060);
        $this->assertSame('Person 10 has until 25 Dec 2026 to clear. Record the clearance when they do, or after that date if they do not.', $detail($exit));

        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00'));
        $this->assertStringContainsString('The 14 days ended on 25 Dec 2026. Record the clearance: if Person 10 did not clear, the assets can now be marked Not returned and the handover Not done.', $detail($exit));
    }

    // ── the daily reminders ──────────────────────────────────────────────

    public function test_hr_is_told_three_days_before_the_days_end_and_again_when_they_are_over_each_once(): void
    {
        $exit = $this->absconded();   // 11 Dec: until 25 Dec

        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-21')));

        $this->assertSame(['soon' => 1, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-22'), true), 'a preview changes nothing');
        $this->assertSame([], $this->bells('StaffExitNoticeEnding'));

        $this->assertSame(['soon' => 1, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-22')));
        $this->assertSame([1060, 1080], $this->bells('StaffExitNoticeEnding'));
        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-23')), 'only once');

        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-25')), 'the last day is not over yet');
        $this->assertSame(['soon' => 0, 'over' => 1], $this->notices()->remind(CarbonImmutable::parse('2026-12-26')));
        $this->assertSame([1060, 1080], $this->bells('StaffExitNoticeEnded'));
        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-27')), 'only once');
        $this->assertNotNull($exit->fresh()->clearance_notice_reminded_at);
        $this->assertNotNull($exit->fresh()->clearance_notice_lapsed_at);
        $message = DB::table('notifications')->where('type', 'StaffExitNoticeEnded')->value('message');
        $this->assertStringContainsString('record the company assets as Not returned and the handover as Not done', $message);
    }

    public function test_no_reminder_once_the_person_has_cleared_or_for_the_exit_of_a_way_without_a_notice(): void
    {
        $cleared = $this->absconded();
        $this->exits()->saveClearance($cleared, ['assets_status' => 'returned', 'handover_status' => 'done'], 1060);
        $other = $this->exits()->start($this->details(['staff_id' => 11, 'way' => ExitTypes::OTHER]), [], 1060);

        $this->assertSame(['soon' => 0, 'over' => 0], $this->notices()->remind(CarbonImmutable::parse('2026-12-27')));
        $this->assertSame([], DB::table('notifications')->where('type', 'like', 'StaffExitNotice%')->pluck('id')->all());
        $this->assertNotNull($other);
    }

    public function test_a_notice_that_is_already_late_when_it_is_recorded_tells_hr_it_is_over_at_the_next_check(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();
        $this->notices()->recordGiven($exit, ['given_on' => '2026-11-20', 'how' => 'Delivered to his home address'], 1060);

        $this->assertSame(['soon' => 0, 'over' => 1], $this->notices()->remind());
    }

    public function test_the_daily_command_reports_the_reminders_and_a_preview_changes_nothing(): void
    {
        $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 00:30:00'));

        Artisan::call('hr:check-staff-exits', ['--dry-run' => true]);
        $this->assertStringContainsString('Notice to clear: 0 ending soon, 1 with the days over (HR told).', Artisan::output());
        $this->assertSame([], $this->bells('StaffExitNoticeEnded'));

        Artisan::call('hr:check-staff-exits');
        $this->assertSame([1060, 1080], $this->bells('StaffExitNoticeEnded'));
    }

    // ── the pages ────────────────────────────────────────────────────────

    /** The redirect goes to this exit's page (its address holds the number encrypted, so it differs every time). */
    private function assertGoesToExit(\Illuminate\Testing\TestResponse $response, EmployeeTermination $exit): \Illuminate\Testing\TestResponse
    {
        $response->assertRedirect();
        $path = (string) parse_url($response->headers->get('Location'), PHP_URL_PATH);
        $this->assertStringStartsWith('/hr/employees/termination/', $path);
        $this->assertSame($exit->id, (int) \Illuminate\Support\Facades\Crypt::decrypt(substr($path, strlen('/hr/employees/termination/'))));

        return $response;
    }

    private function showUrl(EmployeeTermination $exit): string
    {
        return route('employee.termination.show', \Illuminate\Support\Facades\Crypt::encrypt($exit->id));
    }

    public function test_the_exit_page_shows_the_notice_with_the_address_and_the_button_before_it_is_given(): void
    {
        $this->emails(10, 'amos.personal@example.test', null);
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);
        $exit->forceFill(['termination_reason_id' => (string) ExitTypes::ABSCONDED])->save();

        $page = $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk();

        $page->assertSee('id="clearanceNotice"', false)->assertSee('Not given yet')->assertSee('It will be emailed to amos.personal@example.test.')
            ->assertSee('id="sendNotice"', false)->assertSee('Send the notice by email')->assertSee('Record that it was given another way')
            ->assertDontSee('id="assets_not_returned"', false)->assertSee('id="assetsNoticeHint"', false);
    }

    public function test_the_exit_page_without_an_address_asks_hr_to_give_it_another_way(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();

        $page = $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk();

        $page->assertSee('There is no email address on their staff record')->assertDontSee('id="sendNotice"', false)->assertSee('id="noticeGivenForm"', false);
    }

    public function test_the_exit_page_shows_the_days_left_then_opens_the_two_answers_when_they_are_over(): void
    {
        $exit = $this->absconded();

        $page = $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk();
        $page->assertSee('Emailed to amos.personal@example.test, amos.work@example.test on 11 Dec 2026.')->assertSee('14 days left')->assertSee('Send the email again')
            ->assertDontSee('id="assets_not_returned"', false)->assertDontSee('id="handover_not_done"', false)
            ->assertSee('"Not returned" can be recorded after the days to clear end on 25 Dec 2026.', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00:00'));
        $page = $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk();
        $page->assertSee('Days are over')->assertSee('id="assets_not_returned"', false)->assertSee('id="handover_not_done"', false)
            ->assertDontSee('id="assetsNoticeHint"', false)->assertSee('record the company assets as Not returned and the handover as Not done below');
    }

    public function test_the_exit_page_names_the_last_day_when_there_is_no_time_left(): void
    {
        $exit = $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-25 09:00:00'));

        $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk()->assertSee('today is the last day');
    }

    public function test_a_not_cleared_answer_is_shown_in_the_summary_once_saved(): void
    {
        $exit = $this->absconded();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 09:00:00'));
        $this->exits()->saveClearance($exit->fresh(), ['assets_status' => 'not_returned', 'assets_notes' => 'Laptop', 'handover_status' => 'not_done'], 1060);

        $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk()->assertSee('Not returned')->assertSee('Not done')->assertSee('(Laptop)')
            ->assertSee('id="assets_not_returned"', false);
    }

    public function test_an_exit_of_another_way_has_no_notice_block(): void
    {
        $exit = $this->exits()->start($this->details(['way' => ExitTypes::OTHER]), [], 1060);

        $this->actingAs($this->hr())->get($this->showUrl($exit))->assertOk()->assertDontSee('id="clearanceNotice"', false)->assertDontSee('Not returned');
    }

    public function test_the_buttons_post_to_the_routes_and_the_messages_come_back(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();

        // No address: the email button is refused with the reason, shown on the exit page
        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.notice', $exit->id)), $exit)->assertSessionHasErrors('notice');

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.notice.given', $exit->id), ['given_on' => '', 'how' => '']), $exit)
            ->assertSessionHasErrors(['given_on', 'how']);

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.notice.given', $exit->id), ['given_on' => '2026-12-10', 'how' => 'Phoned him on his number']), $exit)
            ->assertSessionHas('success');
        $this->assertSame('2026-12-24', $exit->fresh()->clearance_notice_due->toDateString());

        $this->emails(10, 'amos.personal@example.test', null);
        $this->actingAs($this->hr())->post(route('employee.termination.notice', $exit->id))->assertSessionHasErrors('notice');   // already given another way
        Mail::assertNothingSent();
    }

    public function test_the_email_button_sends_it_and_the_error_form_reopens_with_what_was_typed(): void
    {
        $this->emails(10, null, null);
        $exit = $this->absconded();
        $this->emails(10, 'amos.personal@example.test', null);

        $this->assertGoesToExit($this->actingAs($this->hr())->post(route('employee.termination.notice', $exit->id)), $exit)->assertSessionHas('success');
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);

        $page = $this->actingAs($this->hr())->followingRedirects()->from($this->showUrl($exit))
            ->post(route('employee.termination.notice.given', $exit->id), ['given_on' => '2026-12-10', 'how' => 'no'])->assertOk();
        $page->assertSee('Say how the notice was given')->assertSee('id="noticeGivenWrap"', false)->assertSee('collapse show', false);
    }

    public function test_only_people_who_may_update_exits_can_give_the_notice(): void
    {
        $exit = $this->absconded();

        $this->actingAs($this->person(['read_employee_terminations'], 1070))->post(route('employee.termination.notice', $exit->id))->assertRedirect('/dashboard');
        $this->actingAs($this->person(['read_employee_terminations'], 1070))->post(route('employee.termination.notice.given', $exit->id), ['given_on' => '2026-12-10', 'how' => 'Phoned him'])
            ->assertRedirect('/dashboard');
        $this->assertSame('2026-12-25', $exit->fresh()->clearance_notice_due->toDateString(), 'unchanged');

        $page = $this->actingAs($this->person(['read_employee_terminations'], 1070))->get($this->showUrl($exit))->assertOk();
        $page->assertSee('id="clearanceNotice"', false)->assertDontSee('id="sendNotice"', false)->assertDontSee('id="noticeGivenForm"', false);
    }

    public function test_starting_from_the_form_says_where_the_notice_was_sent(): void
    {
        $response = $this->actingAs($this->hr())->post(route('employee.termination.store'), $this->details());

        $response->assertSessionHas('success', fn ($message) => str_contains($message, 'A notice to clear was emailed to amos.personal@example.test, amos.work@example.test. Person 10 has until 25 Dec 2026 to clear.'));
        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
    }

    public function test_starting_for_someone_with_no_address_tells_hr_to_record_how_it_was_given(): void
    {
        $this->emails(10, null, null);

        $response = $this->actingAs($this->hr())->post(route('employee.termination.store'), $this->details());

        $response->assertSessionHas('success', fn ($message) => str_contains($message, 'has no email address on their staff record, so no notice was emailed'));
        Mail::assertNothingSent();
    }

    public function test_the_start_form_says_before_it_is_sent_which_ways_send_a_notice_and_where_it_would_go(): void
    {
        $page = $this->actingAs($this->hr())->get(route('employee.termination.create'))->assertOk();

        $page->assertSee('id="noticeToClearNote"', false)->assertSee('const noticeWays = [8];', false)->assertSee('const noticeDays = 14;', false)
            ->assertSee('"amos.personal@example.test"', false)->assertSee('"10":["amos.personal@example.test","amos.work@example.test"]', false);
    }

    public function test_the_edit_form_of_an_exit_that_already_has_a_notice_does_not_warn_again(): void
    {
        $exit = $this->absconded();

        $this->actingAs($this->hr())->get(route('employee.termination.edit', $exit->id))->assertOk()->assertSee('const noticeWays = [];', false)->assertDontSee('id="noticeToClearNote"', false);
    }

    public function test_the_ways_page_has_the_switch_and_saves_it(): void
    {
        $page = $this->actingAs($this->hr())->get(route('employee.termination.ways'))->assertOk();
        $page->assertSee('id="wayClear"', false)->assertSee('<th>Notice to clear</th>', false)->assertSee('data-clear="1"', false);

        $way = ExitTypes::ways()->create(['name' => 'Dismissal for absence']);
        $this->assertFalse(ExitTypes::sendsClearanceNotice($way->id));

        $this->actingAs($this->hr())->post(route('employee.termination.ways.update', $way->id), ['name' => 'Dismissal for absence', 'sends_clearance_notice' => '1', 'is_active' => '1'])
            ->assertRedirect(route('employee.termination.ways'));
        $this->assertTrue($way->fresh()->sends_clearance_notice);

        $this->actingAs($this->hr())->post(route('employee.termination.ways.update', $way->id), ['name' => 'Dismissal for absence', 'sends_clearance_notice' => '0', 'is_active' => '1']);
        $this->assertFalse($way->fresh()->sends_clearance_notice);
    }

    public function test_switching_absconded_off_stops_the_notice_for_new_exits_only(): void
    {
        $first = $this->absconded();
        ExitTypes::ways()->update(ExitWay::findOrFail(ExitTypes::ABSCONDED), ['name' => 'Absconded', 'sends_clearance_notice' => '0']);

        $second = $this->absconded(['staff_id' => 11]);

        Mail::assertSent(StaffExitClearanceNoticeMail::class, 1);
        $this->assertNull($second->clearance_notice_status);
        $this->assertNull($this->notices()->summary($first), 'an exit of a way that no longer sends a notice shows no notice block');
        $this->assertSame('2026-12-25', $first->fresh()->clearance_notice_due->toDateString(), 'what was recorded is kept');
    }
}
