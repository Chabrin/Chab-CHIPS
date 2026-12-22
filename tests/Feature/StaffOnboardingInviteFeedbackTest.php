<?php

namespace Tests\Feature;

use App\Jobs\SendStaffOnboardingInvitation;
use App\Mail\StaffOnboardingInvitationMail;
use App\Models\Notification;
use App\Models\StaffOnboardingInvitation;
use App\Models\User;
use App\Services\StaffOnboardingTracker;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Invite staff form must always say what happened: what was wrong with what was typed, that the email is on its way, that it
 * went out, or that it could not be sent. The email is sent in the background, so the page answers at once and the person who
 * sent it is told in the bell when the work finishes somewhere they cannot see.
 */
class StaffOnboardingInviteFeedbackTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    private const ME = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout();
        Storage::fake('local');

        (require database_path('migrations/2026_10_30_120000_create_staff_onboarding_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_03_000001_make_onboarding_employment_type_nullable.php'))->up();
        (require database_path('migrations/2026_11_10_100000_create_employment_categories_table.php'))->up();
        (require database_path('migrations/2026_11_11_100000_create_staff_drafts_table.php'))->up();
        (require database_path('migrations/2026_11_13_100000_add_onboarding_tracking_to_staff_drafts.php'))->up();
        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            $t->string('full_names')->nullable();
            $t->string('staff_number')->nullable();
            $t->string('employment_type')->nullable();
            $t->integer('position_id')->nullable();
            $t->string('email_address')->nullable();
            $t->string('personal_email')->nullable();
        });
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) { $t->id(); $t->integer('staff_id'); });
        Schema::create('sys_set_banks', function (Blueprint $t) { $t->id(); $t->string('bank_name'); });
        Schema::create('josya_users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); });
        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->string('notifiable_type');
            $t->integer('notifiable_id');
            $t->text('data')->nullable();
            $t->string('title');
            $t->text('message')->nullable();
            $t->string('action_url')->nullable();
            $t->dateTime('read_at')->nullable();
            $t->string('action_subject')->nullable();
            $t->string('assignment_key')->nullable();
            $t->dateTime('resolved_at')->nullable();
            $t->timestamps();
        });
        DB::table('josya_users')->insert(['id' => self::ME, 'name' => 'Hannah HR']);

        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasPermission')->andReturn(true);
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->id = self::ME;
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function send(string $email, ?string $confirmation = null)
    {
        return $this->from(route('staff.onboarding.create'))
            ->post(route('staff.onboarding.send'), ['recipient_email' => $email, 'recipient_email_confirmation' => $confirmation ?? $email]);
    }

    private function invitation(string $status, array $extra = []): StaffOnboardingInvitation
    {
        static $n = 0;
        $n++;

        return StaffOnboardingInvitation::create($extra + [
            'recipient_email' => "someone{$n}@example.test", 'token_hash' => hash('sha256', 'token' . $n), 'invited_by' => self::ME,
            'status' => $status, 'expires_at' => now()->addDays(3),
        ]);
    }

    /** A queue job as a worker would hand it over, so the job knows it is not running inside the page request. */
    private function inTheBackground(SendStaffOnboardingInvitation $job): SendStaffOnboardingInvitation
    {
        $queued = \Mockery::mock(QueueJob::class);
        $queued->shouldReceive('getConnectionName')->andReturn('database');
        $job->setJob($queued);

        return $job;
    }

    // ── sending ───────────────────────────────────────────────────────────

    public function test_on_a_sync_queue_the_email_goes_out_at_once_and_the_page_says_it_was_sent(): void
    {
        Mail::fake();

        $this->send('New.Person@Example.test')->assertRedirect(route('staff.onboarding.index'))
            ->assertSessionHas('success', 'A private onboarding link was sent to new.person@example.test.');

        $invitation = StaffOnboardingInvitation::sole();
        $this->assertSame('sent', $invitation->status);
        $this->assertSame(self::ME, (int) $invitation->invited_by);
        Mail::assertSent(StaffOnboardingInvitationMail::class, fn ($mail) => $mail->hasTo('new.person@example.test'));
    }

    public function test_the_link_in_the_email_opens_the_form_for_that_invitation_only(): void
    {
        Mail::fake();
        $this->send('link.person@example.test');

        $url = null;
        Mail::assertSent(StaffOnboardingInvitationMail::class, function ($mail) use (&$url) { $url = $mail->onboardingUrl; return true; });
        $token = basename(parse_url($url, PHP_URL_PATH));

        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), StaffOnboardingInvitation::sole()->token_hash);
        $this->get(route('staff.onboarding.complete', $token))->assertOk();
    }

    public function test_with_a_background_queue_the_page_answers_at_once_and_says_it_is_being_sent(): void
    {
        Queue::fake();
        Mail::fake();

        $this->send('later@example.test')->assertRedirect(route('staff.onboarding.index'));

        $this->assertStringContainsString('is being sent', session('success'));
        $this->assertStringContainsString('later@example.test', session('success'));
        $this->assertSame('sending', StaffOnboardingInvitation::sole()->status, 'not "sent" until the email really has gone');
        Queue::assertPushed(SendStaffOnboardingInvitation::class, 1);
        Mail::assertNothingSent();
    }

    public function test_the_job_sends_the_email_marks_it_sent_and_tells_the_sender_in_the_bell(): void
    {
        Mail::fake();
        $invitation = $this->invitation('sending', ['recipient_email' => 'queued@example.test']);

        $this->inTheBackground(new SendStaffOnboardingInvitation($invitation->id, 'https://example.test/staff/onboarding/abc'))->handle();

        $this->assertSame('sent', $invitation->fresh()->status);
        Mail::assertSent(StaffOnboardingInvitationMail::class, fn ($mail) => $mail->hasTo('queued@example.test') && $mail->onboardingUrl === 'https://example.test/staff/onboarding/abc');
        $note = Notification::sole();
        $this->assertSame(self::ME, (int) $note->notifiable_id);
        $this->assertSame('Onboarding link sent', $note->title);
        $this->assertStringContainsString('queued@example.test', $note->message);
        $this->assertSame(route('staff.onboarding.index', [], false), $note->action_url);
    }

    public function test_when_it_cannot_be_delivered_the_job_marks_it_failed_and_tells_the_sender_where_to_look(): void
    {
        $invitation = $this->invitation('sending', ['recipient_email' => 'broken@example.test']);

        $this->inTheBackground(new SendStaffOnboardingInvitation($invitation->id, 'https://example.test/x'))
            ->failed(new TransportException('Failed to authenticate'));

        $this->assertSame('mail_failed', $invitation->fresh()->status);
        $note = Notification::sole();
        $this->assertSame('Onboarding link not sent', $note->title);
        $this->assertStringContainsString('broken@example.test', $note->message);
        $this->assertStringContainsString('Email failed', $note->message);
        $this->assertSame(route('staff.onboarding.index', ['show' => 'closed'], false), $note->action_url);
        $this->assertStringNotContainsString('Failed to authenticate', $note->message, 'the mail server\'s own wording is for the log, not the bell');
    }

    public function test_on_a_sync_queue_the_bell_is_left_alone_because_the_page_already_says_it(): void
    {
        Mail::fake();
        $this->send('quiet@example.test');

        $this->assertSame(0, Notification::count());
    }

    public function test_an_invitation_cancelled_while_it_waited_sends_nothing(): void
    {
        Mail::fake();
        $invitation = $this->invitation('revoked');

        (new SendStaffOnboardingInvitation($invitation->id, 'https://example.test/x'))->handle();

        Mail::assertNothingSent();
        $this->assertSame('revoked', $invitation->fresh()->status);
    }

    public function test_a_missing_invitation_is_ignored_by_the_job(): void
    {
        Mail::fake();

        (new SendStaffOnboardingInvitation(9999, 'https://example.test/x'))->handle();

        Mail::assertNothingSent();
    }

    public function test_the_job_is_queued_encrypted_and_retried_because_it_carries_the_private_link(): void
    {
        $job = new SendStaffOnboardingInvitation(1, 'https://example.test/x');

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $job, 'the link must not sit readable in the jobs table');
        $this->assertSame(3, $job->tries);
        $this->assertSame([30, 120], $job->backoff());
    }

    public function test_when_the_mail_server_refuses_on_a_sync_queue_the_form_says_so_and_the_attempt_is_recorded(): void
    {
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->andThrow(new TransportException('Failed to authenticate on SMTP server'));

        $this->send('refused@example.test')->assertRedirect(route('staff.onboarding.create'))->assertSessionHas('error');

        $message = session('error');
        $this->assertStringContainsString('refused@example.test could not be sent', $message);
        $this->assertStringContainsString('Email failed', $message, 'it says where the failed attempt is listed');
        $this->assertStringNotContainsString('authenticate', $message, 'no mail server detail for the user');
        $this->assertSame('mail_failed', StaffOnboardingInvitation::sole()->status);
    }

    public function test_a_failed_send_can_be_tried_again_for_the_same_address(): void
    {
        $this->invitation('mail_failed', ['recipient_email' => 'again@example.test']);
        Mail::fake();

        $this->send('again@example.test')->assertRedirect(route('staff.onboarding.index'));

        $this->assertSame(['mail_failed', 'sent'], StaffOnboardingInvitation::orderBy('id')->pluck('status')->all());
    }

    public function test_a_mailer_that_writes_to_the_log_is_refused_before_anything_is_created(): void
    {
        config(['mail.default' => 'log']);
        Mail::fake();

        $this->send('logged@example.test')->assertRedirect(route('staff.onboarding.create'))->assertSessionHas('error');

        $this->assertStringContainsString('log file', session('error'));
        $this->assertSame(0, StaffOnboardingInvitation::count(), 'no leftover failed row for a setting problem');
        Mail::assertNothingSent();
    }

    // ── what was typed ────────────────────────────────────────────────────

    public function test_each_mistake_in_the_form_has_its_own_plain_message(): void
    {
        $this->send('a.one@example.test', 'a.two@example.test')->assertSessionHasErrors(['recipient_email' => 'The two email addresses do not match. Check the spelling and try again.']);
        $this->send('not-an-email', 'not-an-email')->assertSessionHasErrors(['recipient_email' => 'Enter a valid email address, for example name@example.com.']);
        $this->send('', '')->assertSessionHasErrors(['recipient_email' => 'Enter the email address to send the link to.', 'recipient_email_confirmation' => 'Type the email address again to confirm it.']);
        $this->assertSame(0, StaffOnboardingInvitation::count());
    }

    public function test_an_address_already_on_a_staff_record_says_why_it_cannot_be_invited(): void
    {
        DB::table('sys_staff')->insert(['full_names' => 'Existing Person', 'personal_email' => 'Taken@Example.test']);

        $this->send('taken@example.test')->assertSessionHasErrors(['recipient_email' => 'This email is already attached to a staff record, so it cannot be invited again.']);
    }

    public function test_an_address_that_is_still_being_sent_to_counts_as_an_active_invitation(): void
    {
        $this->invitation('sending', ['recipient_email' => 'busy@example.test']);

        $this->send('busy@example.test')->assertSessionHasErrors('recipient_email');
        $this->assertStringContainsString('cancel it there', session('errors')->first('recipient_email'));
        $this->assertSame(1, StaffOnboardingInvitation::count());
    }

    public function test_the_form_lists_every_problem_in_a_banner_and_under_the_fields(): void
    {
        $page = $this->followingRedirects()->send('a.one@example.test', 'a.two@example.test')->getContent();

        $this->assertStringContainsString('The invitation was not sent.', $page);
        $this->assertSame(1, substr_count($page, '<li>The two email addresses do not match. Check the spelling and try again.</li>'), 'in the banner');
        $this->assertSame(1, substr_count($page, '<div class="text-danger small mt-1">The two email addresses do not match. Check the spelling and try again.</div>'), 'and again under the field');
        $this->assertStringContainsString('is-invalid', $page);
        $this->assertStringContainsString('value="a.one@example.test"', $page, 'what was typed is kept');
    }

    public function test_a_failed_send_shows_its_message_on_the_form(): void
    {
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->andThrow(new TransportException('down'));

        $page = $this->followingRedirects()->send('refused@example.test')->getContent();

        $this->assertStringContainsString('refused@example.test could not be sent', $page);
        $this->assertStringContainsString('value="refused@example.test"', $page);
    }

    public function test_the_form_has_a_sending_state_and_checks_the_addresses_before_it_leaves_the_page(): void
    {
        $page = $this->get(route('staff.onboarding.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="onboardingInviteForm"', $page);
        $this->assertStringContainsString('data-sending', $page);
        $this->assertStringContainsString('Sending...', $page);
        $this->assertStringContainsString('The two email addresses do not match. Check the spelling and try again.', $page, 'the browser checks it too, without a round trip');
        $this->assertStringContainsString('please keep this page open', $page);
        $this->assertStringNotContainsString('The invitation was not sent.', $page, 'no banner on a fresh form');
    }

    // ── the list ──────────────────────────────────────────────────────────

    public function test_an_invitation_that_is_still_being_sent_shows_as_sending_in_progress(): void
    {
        $invitation = $this->invitation('sending');

        $row = app(StaffOnboardingTracker::class)->rows()->firstWhere('key', 'invitation-' . $invitation->id);

        $this->assertSame('in_progress', $row['group']);
        $this->assertSame('sending', $row['status_key']);
        $this->assertSame('Sending the email', $row['status_label']);
        $this->assertSame('The email is being sent', $row['now_at']);
        $this->assertSame('Revoke', $row['actions'][0]['label'], 'it can still be cancelled');
    }

    public function test_one_that_never_went_out_is_called_out_instead_of_staying_sending_for_ever(): void
    {
        $invitation = $this->invitation('sending');
        $invitation->forceFill(['created_at' => now()->subMinutes(30)])->save();

        $row = app(StaffOnboardingTracker::class)->rows()->firstWhere('key', 'invitation-' . $invitation->id);

        $this->assertSame('not_sent', $row['status_key']);
        $this->assertSame('in_progress', $row['group']);
        $this->assertStringContainsString('queue worker', $row['now_at']);

        $page = $this->get(route('staff.onboarding.index'))->assertOk()->getContent();
        $this->assertStringContainsString('class="ob-badge danger"', $page);
        $this->assertStringContainsString('Not sent yet', $page);
    }

    public function test_the_list_shows_the_sending_badge_and_the_sending_chip(): void
    {
        $this->invitation('sending');

        $page = preg_replace('/\s+/', ' ', $this->get(route('staff.onboarding.index'))->assertOk()->getContent());

        $this->assertStringContainsString('Sending <span class="ob-chip-count">1</span>', $page);
        $this->assertStringContainsString('class="ob-badge info" title="Sending the email">Sending</span>', $page);
    }

    public function test_an_invitation_that_has_not_gone_out_can_be_cancelled(): void
    {
        $invitation = $this->invitation('sending');

        $this->delete(route('staff.onboarding.revoke', $invitation))->assertRedirect(route('staff.onboarding.index'));

        $this->assertSame('revoked', $invitation->fresh()->status);
    }

    public function test_the_page_you_land_on_shows_the_sending_message(): void
    {
        Queue::fake();

        $page = $this->followingRedirects()->send('landing@example.test')->getContent();

        $this->assertStringContainsString('landing@example.test is being sent', $page);
        $this->assertStringContainsString('class="ob-badge info"', $page);
    }
}
