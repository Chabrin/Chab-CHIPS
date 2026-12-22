<?php

namespace Tests\Feature;

use App\Jobs\SendStaffOnboardingInvitation;
use App\Mail\StaffOnboardingInvitationMail;
use App\Models\StaffOnboardingInvitation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * The onboarding invitation email: it must look like it came from Chabrin (name, logo, colours, a button), carry the private link twice
 * (button and plain address), say when the link ends, and still read well as plain text and on a phone.
 */
class StaffOnboardingInvitationMailTest extends TestCase
{
    private const URL = 'https://chips.example.test/staff/onboarding/abc123';

    /** Sends through the real mailer on its in-memory transport (phpunit sets it) and returns the message that would have gone out. */
    private function sent(?StaffOnboardingInvitationMail $mail = null): Email
    {
        $this->assertSame('array', config('mail.default'), 'nothing here may reach a real mail server');
        Mail::to('new.starter@example.test')->send($mail ?? new StaffOnboardingInvitationMail(self::URL));

        return Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    }

    // ── who it is from and what it says ───────────────────────────────────

    public function test_it_comes_from_the_company_by_name_whatever_the_application_is_called(): void
    {
        config(['app.name' => 'Laravel', 'mail.from.name' => 'Laravel', 'mail.from.address' => 'hr@example.test']);

        $from = $this->sent()->getFrom()[0];

        $this->assertSame('Chabrin Agencies Limited', $from->getName());
        $this->assertSame('hr@example.test', $from->getAddress(), 'the address is still the one the mail settings give');
        $this->assertSame('new.starter@example.test', $this->sent()->getTo()[0]->getAddress());
    }

    public function test_the_subject_is_unchanged(): void
    {
        $this->assertSame('Complete your staff onboarding', $this->sent()->getSubject());
    }

    public function test_the_email_is_branded_and_says_what_it_is_for(): void
    {
        $html = $this->sent()->getHtmlBody();

        foreach (['Welcome to Chabrin Agencies', 'Staff onboarding', 'You have been invited to complete your staff onboarding.', 'Use the private link below within 72 hours',
            'Have these ready', 'National ID or passport', 'KRA PIN certificate', 'bank account details', 'SHA and NSSF numbers',
            'This link is personal. If you were not expecting this message, please contact your HR team.', 'Chabrin Agencies Limited</strong> &middot; Human Resources'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('#10275c', $html, 'the navy of the login page');
        $this->assertStringContainsString('#0798cc', $html, 'and its cyan');
    }

    // ── the logo ──────────────────────────────────────────────────────────

    public function test_the_logo_travels_inside_the_email(): void
    {
        $message = $this->sent();
        $html = $message->getHtmlBody();

        $this->assertCount(1, $message->getAttachments());
        $logo = $message->getAttachments()[0];
        $this->assertSame('image/png', $logo->getMediaType() . '/' . $logo->getMediaSubtype());
        $this->assertStringContainsString('inline', (string) $logo->getPreparedHeaders()->get('Content-Disposition')?->getBodyAsString());
        $this->assertSame(file_get_contents(public_path('assets/images/logo/chabrin-logo-cropped.png')), $logo->getBody(), 'the company logo itself');
        $this->assertSame('chabrin-logo@chabrin.mail', $logo->getContentId());
        $this->assertStringContainsString('<img src="cid:' . $logo->getContentId() . '"', $html, 'the picture in the email is the attached one');
        $this->assertStringContainsString('alt="Chabrin Agencies Limited"', $html);
    }

    public function test_the_logo_has_no_name_on_the_wire_so_gmail_does_not_also_list_it_as_an_attachment(): void
    {
        $this->assertSame('image/png', $this->sent()->getAttachments()[0]->getMediaType() . '/' . $this->sent()->getAttachments()[0]->getMediaSubtype());

        // What is actually sent: the headers of the picture part
        $raw = Mail::mailer()->getSymfonyTransport()->messages()->last()->toString();
        $this->assertSame(1, preg_match('/Content-ID: <chabrin-logo@chabrin\.mail>\r?\n((?:[A-Za-z-]+: .*\r?\n)+)/', $raw, $part), 'the picture part is there');
        $headers = $part[0];

        $this->assertStringContainsString('Content-Type: image/png', $headers);
        $this->assertStringContainsString("Content-Disposition: inline\r\n", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $headers)));
        $this->assertStringNotContainsString('name=', $headers, 'no name, so it is not a file in the list under the message');
        $this->assertStringNotContainsString('filename', $headers);
        $this->assertStringNotContainsString('attachment', strtolower($headers));
    }

    public function test_the_picture_sits_with_the_page_in_one_related_group_the_way_mail_apps_expect(): void
    {
        $body = $this->sent()->getBody();

        $this->assertInstanceOf(\Symfony\Component\Mime\Part\Multipart\RelatedPart::class, $body);
        $parts = $body->getParts();
        $this->assertCount(2, $parts, 'the text and html versions, and the picture');
        $this->assertInstanceOf(\Symfony\Component\Mime\Part\Multipart\AlternativePart::class, $parts[0]);
        $this->assertInstanceOf(\Symfony\Component\Mime\Part\DataPart::class, $parts[1]);
    }

    public function test_nothing_is_fetched_from_a_website_so_it_shows_even_when_this_site_cannot_be_reached(): void
    {
        $html = $this->sent()->getHtmlBody();

        $this->assertDoesNotMatchRegularExpression('/<img[^>]+src="https?:/i', $html);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]+stylesheet/i', $html);
        $this->assertStringNotContainsString('url(http', $html);
    }

    public function test_when_a_mail_app_blocks_pictures_the_header_still_reads_as_the_company_name_and_keeps_its_size(): void
    {
        $html = $this->sent()->getHtmlBody();

        preg_match('/<img [^>]*>/', $html, $img);
        $tag = $img[0] ?? '';

        $this->assertStringContainsString('alt="Chabrin Agencies Limited"', $tag);
        $this->assertStringContainsString('width="150"', $tag);
        $this->assertStringContainsString('height="57"', $tag, 'the header does not jump when the picture is blocked');
        $this->assertStringContainsString('font-weight:bold', $tag, 'the alt text is styled, which is what Gmail Spam and Outlook show');
        $this->assertStringContainsString('color:#10275c', $tag);
    }

    public function test_without_the_logo_file_the_company_name_is_shown_instead_and_the_email_still_sends(): void
    {
        $empty = sys_get_temp_dir() . '/no-logo-' . uniqid();
        mkdir($empty);
        app()->usePublicPath($empty);

        $message = $this->sent();

        $this->assertCount(0, $message->getAttachments());
        $this->assertStringContainsString('CHABRIN AGENCIES LIMITED', $message->getHtmlBody());
        $this->assertStringNotContainsString('<img', $message->getHtmlBody());
        rmdir($empty);
    }

    // ── the link and the button ───────────────────────────────────────────

    public function test_the_link_is_a_proper_button_and_is_also_written_out_in_case_it_does_not_work(): void
    {
        $html = $this->sent()->getHtmlBody();

        $this->assertMatchesRegularExpression('#<a href="' . preg_quote(self::URL, '#') . '"[^>]*>Continue onboarding</a>#', $html);
        $this->assertStringContainsString('bgcolor="#0798cc"', $html, 'the button colour is on the cell too, which is what Outlook reads');
        $this->assertSame(2, substr_count($html, 'href="' . self::URL . '"'), 'the button and the plain address');
        $this->assertStringContainsString('If the button does not work, copy this address into your browser:', $html);
        $this->assertStringContainsString('>' . self::URL . '</a>', $html);
    }

    public function test_the_link_is_escaped_in_the_page_and_left_as_it_is_in_plain_text(): void
    {
        $message = $this->sent(new StaffOnboardingInvitationMail('https://chips.example.test/go?a=1&b="2"'));

        $this->assertStringContainsString('href="https://chips.example.test/go?a=1&amp;b=&quot;2&quot;"', $message->getHtmlBody());
        $this->assertStringContainsString('https://chips.example.test/go?a=1&b="2"', $message->getTextBody());
        $this->assertStringNotContainsString('&amp;', $message->getTextBody());
    }

    // ── when it ends ──────────────────────────────────────────────────────

    public function test_it_says_the_day_and_time_the_link_ends_in_local_time(): void
    {
        $message = $this->sent(new StaffOnboardingInvitationMail(self::URL, CarbonImmutable::parse('2026-12-24 11:02:00', 'UTC')));

        $this->assertStringContainsString('expires on <strong style="color:#1b2b4b;">Thursday, 24 December 2026 at 14:02 EAT</strong>', $message->getHtmlBody());
        $this->assertStringContainsString('expires on Thursday, 24 December 2026 at 14:02 EAT.', $message->getTextBody());
        $this->assertStringContainsString('and expires on Thursday, 24 December 2026 at 14:02 EAT.', $message->getHtmlBody(), 'the inbox preview line says it too');
    }

    public function test_without_an_end_time_it_says_72_hours(): void
    {
        $message = $this->sent();

        $this->assertStringContainsString('works once, and expires in 72 hours.', $message->getHtmlBody());
        $this->assertStringContainsString('works once, and expires in 72 hours.', $message->getTextBody());
        $this->assertNull((new StaffOnboardingInvitationMail(self::URL))->expiryText());
    }

    // ── plain text and phones ─────────────────────────────────────────────

    public function test_there_is_a_plain_text_version_for_mail_apps_that_do_not_show_the_styled_one(): void
    {
        $text = $this->sent()->getTextBody();

        $this->assertNotEmpty($text);
        $this->assertStringContainsString('WELCOME TO CHABRIN AGENCIES', $text);
        $this->assertStringContainsString('Continue onboarding:' . "\n" . self::URL, $text);
        $this->assertStringContainsString('- Your KRA PIN certificate', $text);
        $this->assertStringContainsString('please contact your HR team.', $text);
        $this->assertSame($text, strip_tags($text), 'no markup in the plain version');
    }

    public function test_the_email_is_built_for_mail_apps_and_phones(): void
    {
        $html = $this->sent()->getHtmlBody();

        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $html);
        $this->assertStringContainsString('@media only screen and (max-width: 620px)', $html);
        $this->assertStringContainsString('role="presentation"', $html);
        $this->assertStringContainsString('max-width:600px', $html);
        $this->assertStringContainsString('<meta name="color-scheme" content="light">', $html, 'colours are not flipped by dark mode');
        $this->assertStringContainsString('display:none;max-height:0', $html, 'a hidden line for the inbox preview');
    }

    // ── the job passes the end time ───────────────────────────────────────

    public function test_the_job_puts_the_invitations_own_end_time_in_the_email(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_10_30_120000_create_staff_onboarding_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_03_000001_make_onboarding_employment_type_nullable.php'))->up();
        (require database_path('migrations/2026_11_10_100000_create_employment_categories_table.php'))->up();
        $invitation = StaffOnboardingInvitation::create([
            'recipient_email' => 'job.person@example.test', 'token_hash' => hash('sha256', 'job'), 'invited_by' => 7, 'status' => 'sending', 'expires_at' => now()->addHours(72),
        ]);
        Mail::fake();

        (new SendStaffOnboardingInvitation($invitation->id, self::URL))->handle();

        Mail::assertSent(StaffOnboardingInvitationMail::class, fn ($mail) => $mail->expiresAt && $mail->expiresAt->equalTo($invitation->expires_at) && $mail->onboardingUrl === self::URL);
    }
}
