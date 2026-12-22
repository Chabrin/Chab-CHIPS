<?php

namespace Tests\Feature;

use App\Models\StaffOnboardingInvitation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The pages an invited staff member sees outside the app: the form, the thank-you and the page for a link that cannot be used. They
 * carry Chabrin's name and colours, show how far the person has got, and must keep every field and script hook the form had before.
 */
class StaffOnboardingPublicPagesTest extends TestCase
{
    private const TOKEN = 's';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_10_30_120000_create_staff_onboarding_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_03_000001_make_onboarding_employment_type_nullable.php'))->up();
        (require database_path('migrations/2026_11_10_100000_create_employment_categories_table.php'))->up();
        Schema::create('sys_set_banks', function (Blueprint $table) { $table->id(); $table->string('bank_name'); });
        Schema::create('sys_staff', function (Blueprint $table) { $table->id(); $table->string('email_address')->nullable(); $table->string('personal_email')->nullable(); });
        Storage::fake('local');
    }

    private function invitation(string $status = 'sent', array $extra = []): StaffOnboardingInvitation
    {
        return StaffOnboardingInvitation::create($extra + [
            'recipient_email' => 'new.starter@example.test', 'token_hash' => hash('sha256', str_repeat(self::TOKEN, 64)),
            'invited_by' => 7, 'status' => $status, 'expires_at' => now()->addHours(70),
        ]);
    }

    private function form(): string
    {
        $this->invitation();

        return $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertOk()->getContent();
    }

    // ── the form ──────────────────────────────────────────────────────────

    public function test_the_form_carries_chabrins_name_and_logo(): void
    {
        $page = $this->form();

        $this->assertStringContainsString('Welcome to Chabrin Agencies', $page);
        $this->assertStringContainsString('alt="Chabrin Agencies Limited"', $page);
        $this->assertStringContainsString('assets/images/logo/chabrin-logo-cropped.png', $page);
        $this->assertFileExists(public_path('assets/images/logo/chabrin-logo-cropped.png'), 'the logo the page points to is there');
        $this->assertStringContainsString('Chabrin Agencies Limited</strong> &middot; Human Resources', $page);
        $this->assertStringContainsString('Staff onboarding', $page);
        $this->assertStringContainsString('--navy: #10275c', $page, 'the same navy as the login page');
    }

    public function test_the_tab_shows_the_same_chabrin_icon_as_the_app(): void
    {
        $page = $this->form();
        $app = file_get_contents(resource_path('views/layouts/main.blade.php'));

        foreach (['favicon.ico', 'favicon-32x32.png', 'favicon-16x16.png', 'apple-touch-icon.png'] as $icon) {
            $this->assertStringContainsString('assets/images/' . $icon . '?v=2', $page, "{$icon} is the tab or home-screen icon");
            $this->assertFileExists(public_path('assets/images/' . $icon));
        }
        foreach (['favicon.ico', 'favicon-32x32.png', 'favicon-16x16.png'] as $icon) {
            $this->assertStringContainsString("assets/images/{$icon}", $app, 'and these are the files the signed-in app uses too');
        }
        $this->assertStringNotContainsString('assets/images/favicon.png', $page, 'not the old wide logo image');
    }

    public function test_the_form_says_who_it_is_for_when_the_link_ends_and_what_to_have_ready(): void
    {
        $this->invitation('sent', ['recipient_email' => 'someone.else@example.test', 'expires_at' => now()->setDate(2026, 12, 24)->setTime(14, 2)]);
        $this->invitation('revoked', ['token_hash' => hash('sha256', 'other'), 'recipient_email' => 'x@example.test']);
        StaffOnboardingInvitation::where('status', 'sent')->update(['expires_at' => '2026-12-24 14:02:00']);

        $page = $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertOk()->getContent();

        $this->assertStringContainsString('Invitation for <strong>someone.else@example.test</strong>', $page);
        $this->assertStringContainsString('Link expires <strong>Thu, 24 Dec 2026 at 14:02</strong>', $page);
        foreach (['National ID or passport', 'KRA PIN certificate', 'bank account details', 'SHA and NSSF numbers'] as $item) {
            $this->assertStringContainsString($item, $page);
        }
    }

    public function test_the_form_is_split_into_six_sections_with_a_progress_list(): void
    {
        $page = $this->form();

        foreach (['personal', 'contact', 'media', 'banking', 'documents', 'consent'] as $key) {
            $this->assertStringContainsString('id="sec-' . $key . '" data-section="' . $key . '"', $page);
            $this->assertStringContainsString('href="#sec-' . $key . '" data-step="' . $key . '"', $page);
        }
        $this->assertSame(6, substr_count($page, 'class="ob-card"'));
        $this->assertStringContainsString('id="obProgress"', $page);
        $this->assertStringContainsString('Photo and signature', $page);
        $this->assertSame(2, substr_count($page, 'Optional</span>'), 'photo and signature are marked optional in the list and on the section');
        $this->assertStringContainsString('id="onboardingForm"', $page);
        $this->assertStringContainsString('id="obSubmit"', $page);
        $this->assertStringContainsString('Submit to HR', $page);
    }

    public function test_the_form_still_asks_for_everything_it_did_before(): void
    {
        $page = $this->form();

        $names = ['full_names', 'gender', 'birth_date', 'birth_place', 'national_id', 'passport', 'marital', 'spouse_name', 'nationality', 'residency_status',
            'work_permit_number', 'work_permit_expiry', 'disability', 'disability_exemption_expiry', 'documents[disability]', 'mobile_number', 'personal_email',
            'address', 'district', 'location', 'sub_location', 'kins_names', 'kins_relationship', 'kins_mobile_number', 'staff_photo', 'signature_mode',
            'signature_data', 'signature_file', 'bank_name', 'account_name', 'account_number', 'pin_number', 'nhif_number', 'nssf_number',
            'documents[national_id]', 'documents[kra_pin]', 'documents[contract]', 'documents[cv]', 'documents[academic]', 'is_helb_beneficiary', 'documents[helb]', 'data_notice_agreed'];
        foreach ($names as $name) {
            $this->assertStringContainsString('name="' . $name . '"', $page, "the {$name} box is still on the form");
        }
        $this->assertStringContainsString('enctype="multipart/form-data"', $page);
        $this->assertStringContainsString('data-file-slots', $page, 'the file preview script still finds the form');
        $this->assertStringContainsString('name="_token"', $page);
        $this->assertStringContainsString('action="' . route('staff.onboarding.submit', ['token' => str_repeat(self::TOKEN, 64)]) . '"', $page);
    }

    public function test_the_boxes_the_scripts_hide_are_really_hidden(): void
    {
        $page = $this->form();

        // The disability and permit boxes are shown and hidden by toggling d-none, so the page has to define it
        $this->assertStringContainsString('.d-none { display: none !important; }', $page);
        $this->assertStringContainsString('[hidden] { display: none !important; }', $page, 'the signature upload box uses the hidden attribute');
        $this->assertMatchesRegularExpression('#<div class="col-12 d-none" id="disabilityFields"#', $page);
    }

    public function test_the_page_keeps_its_privacy_settings(): void
    {
        $this->invitation();

        $response = $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $page = $response->getContent();

        $this->assertStringContainsString('<meta name="referrer" content="no-referrer">', $page);
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $page);
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width, initial-scale=1">', $page, 'it fits a phone');
        $this->assertStringNotContainsString('fonts.googleapis', $page, 'nothing is fetched from another site while the private link is open');
        $this->assertStringNotContainsString('cdn.jsdelivr', $page);
    }

    public function test_the_form_shows_what_the_server_sent_back_and_where_to_look(): void
    {
        $this->invitation();
        $url = route('staff.onboarding.complete', str_repeat(self::TOKEN, 64));

        $page = $this->from($url)->followingRedirects()->post(route('staff.onboarding.submit', str_repeat(self::TOKEN, 64)), ['full_names' => 'Test Person'])->getContent();

        $this->assertStringContainsString('Please correct the errors shown below and resubmit. For security, any files you selected must be chosen again.', $page);
        $this->assertStringContainsString('id="obErrors"', $page);
        $this->assertStringContainsString('<small class="error">', $page);
        $this->assertStringContainsString('value="Test Person"', $page, 'what was typed is kept');
        $this->assertStringContainsString('showServerErrors', $page, 'the page takes the person to the first problem');
    }

    public function test_the_submit_button_cannot_be_pressed_twice_because_a_link_works_once(): void
    {
        $page = $this->form();

        $this->assertStringContainsString("form.getAttribute('data-submitting') === '1'", $page);
        $this->assertStringContainsString("buttonText.textContent = 'Submitting...'", $page);
        $this->assertStringContainsString('please keep this page open', $page);
        $this->assertStringContainsString("form[data-submitting='1'] .ob-spinner", $page);
    }

    // ── a link that cannot be used ────────────────────────────────────────

    public function test_an_expired_link_says_so_on_a_page_that_says_what_to_do(): void
    {
        $this->invitation('sent', ['expires_at' => now()->subMinute()]);

        $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertGone()
            ->assertSee('This link is no longer available')
            ->assertSee('ask your HR contact at Chabrin Agencies Limited to send you a new link')
            ->assertSee('alt="Chabrin Agencies Limited"', false)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_a_used_or_cancelled_link_gets_the_same_page_and_does_not_say_which(): void
    {
        $pages = [];
        foreach (['submitted', 'revoked', 'approved', 'mail_failed'] as $status) {
            StaffOnboardingInvitation::query()->delete();
            $this->invitation($status);

            $pages[$status] = $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertGone()->assertSee('This link is no longer available')->getContent();
        }
        StaffOnboardingInvitation::query()->delete();
        $this->invitation('sent', ['expires_at' => now()->subMinute()]);
        $pages['expired'] = $this->get(route('staff.onboarding.complete', str_repeat(self::TOKEN, 64)))->assertGone()->getContent();

        $this->assertCount(1, array_unique($pages), 'every reason gives the same page, so the link cannot be used to find out what happened to an invitation');
    }

    public function test_sending_the_form_to_a_link_that_has_been_used_is_refused_with_that_page(): void
    {
        $this->invitation('submitted');

        $this->post(route('staff.onboarding.submit', str_repeat(self::TOKEN, 64)), [])->assertGone()->assertSee('This link is no longer available');
        $this->assertSame('submitted', StaffOnboardingInvitation::sole()->status, 'nothing changed');
    }

    public function test_a_link_that_does_not_exist_is_still_a_plain_not_found(): void
    {
        $this->invitation();

        $this->get(route('staff.onboarding.complete', str_repeat('z', 64)))->assertNotFound()->assertDontSee('no longer available');
        $this->get(route('staff.onboarding.complete', 'short'))->assertNotFound();
    }

    // ── the thank-you ─────────────────────────────────────────────────────

    public function test_the_thank_you_page_is_branded_and_says_what_happens_next(): void
    {
        $page = view('staff.onboarding.received')->render();

        $this->assertStringContainsString('Thank you', $page);
        $this->assertStringContainsString('Your onboarding information has been submitted securely for HR review. This link can no longer be used.', $page);
        $this->assertStringContainsString('HR reviews your details', $page);
        $this->assertStringContainsString('HR completes your job details', $page);
        $this->assertStringContainsString('You hear from us', $page);
        $this->assertStringContainsString('alt="Chabrin Agencies Limited"', $page);
    }
}
