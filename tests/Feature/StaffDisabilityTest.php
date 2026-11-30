<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\StaffOnboardingInvitation;
use App\Models\User;
use App\Services\StaffDisability;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * Disability on a staff record: when the answer is YES the staff member gives the day their tax exemption certificate expires and the
 * certificate is uploaded, on Add Staff, Edit Staff and the onboarding form they fill in themselves. NO asks for nothing.
 * Records that were already YES before this was asked for can still be saved until HR adds the details.
 */
class StaffDisabilityTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    private const TYPE = 'Disability Tax Exemption Certificate';

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        $this->clock('2026-11-24 09:00:00');

        (require database_path('migrations/2026_10_30_120000_create_staff_onboarding_invitations_table.php'))->up();
        (require database_path('migrations/2026_11_03_000001_make_onboarding_employment_type_nullable.php'))->up();
        (require database_path('migrations/2026_11_10_100000_create_employment_categories_table.php'))->up();
        Schema::create('sys_set_banks', function (Blueprint $table) { $table->id(); $table->string('bank_name'); });
        Schema::create('sys_set_zones', function (Blueprint $table) { $table->id(); $table->integer('zone_manager_id')->nullable(); $table->integer('zone_supervisor_id')->nullable(); });
        // Every column the Edit Staff form saves. The two new ones come from the migration under test.
        Schema::create('sys_staff', function (Blueprint $table) {
            $table->id();
            foreach (['staff_number', 'full_names', 'mobile_number', 'email_address', 'national_id', 'gender', 'passport', 'account_name', 'account_number',
                'pin_number', 'nhif_number', 'nssf_number', 'marital', 'spouse_name', 'kins_names', 'kins_relationship', 'kins_mobile_number', 'district',
                'location', 'sub_location', 'birth_place', 'citizenship', 'personal_email', 'disability', 'nationality', 'residency_status',
                'work_permit_number', 'signature', 'photo'] as $column) {
                $table->string($column)->nullable();
            }
            foreach (['birth_date', 'hire_date', 'work_permit_expiry'] as $column) {
                $table->date($column)->nullable();
            }
            foreach (['department_id', 'position_id', 'zone_id', 'bank_name'] as $column) {
                $table->integer($column)->nullable();
            }
            $table->text('address')->nullable();
            $table->boolean('is_helb_beneficiary')->nullable();
            $table->integer('current_status_id')->default(1);
        });
        (require database_path('migrations/2026_10_11_092215_create_employee_documents_tables.php'))->up();
        (require database_path('migrations/2026_10_17_100100_add_contract_id_to_employee_documents.php'))->up();
        (require database_path('migrations/2026_11_18_110000_create_employee_document_removals_table.php'))->up();
        (require database_path('migrations/2026_11_24_200000_add_disability_exemption_to_staff.php'))->up();
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function clock(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'Africa/Nairobi'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($date, 'Africa/Nairobi'));
    }

    private function actingAsHr(): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('hasPermission')->andReturn(true);
        $user->shouldReceive('isAbleTo')->andReturn(true);
        $user->id = 7;
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    private function cert(string $name = 'certificate.pdf', string $body = 'tax exemption certificate'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $body);
    }

    private function staff(array $attributes = []): int
    {
        return DB::table('sys_staff')->insertGetId($attributes + ['staff_number' => 'E-100', 'full_names' => 'EXAMPLE STAFF', 'national_id' => '12345678', 'disability' => 'NO']);
    }

    private function certificateRows(int $staffId)
    {
        return DB::table('employee_documents')->where('employee_id', $staffId)->where('document_type_id', DB::table('document_types')->where('name', self::TYPE)->value('id'))->get();
    }

    /** What Edit Staff posts for the staff member made by staff(). */
    private function editForm(array $over = []): array
    {
        return $over + [
            'staff_number' => 'E-100', 'full_names' => 'Example Staff', 'email_address' => 'example.staff@chabrinagencies.co.ke', 'national_id' => '12345678',
            'gender' => 'Female', 'birth_date' => '1995-02-03', 'bank_name' => 1, 'account_name' => 'Example Staff', 'account_number' => '001',
            'pin_number' => 'A001', 'nhif_number' => 'SHA1', 'nssf_number' => 'NSSF1', 'marital' => 'Single',
            'citizenship' => 'RESIDENT', 'nationality' => 'Kenya', 'residency_status' => 'RESIDENT', 'disability' => 'NO',
        ];
    }

    private function update(int $id, array $over = [])
    {
        return $this->put(route('staff.update', $id), $this->editForm($over), ['Accept' => 'application/json']);
    }

    // ── the rules ───────────────────────────────────────────────────────

    private function check(array $input, bool $newStaff = true, bool $wasYes = false, bool $hadDate = false, bool $certificateOnHand = false)
    {
        return Validator::make($input, app(StaffDisability::class)->rules($input['disability'] ?? null, $newStaff, $wasYes, $hadDate, $certificateOnHand));
    }

    public function test_the_answer_is_read_without_regard_to_capitals_or_spaces(): void
    {
        foreach (['YES', 'yes', 'Yes', ' YES '] as $answer) {
            $this->assertTrue(StaffDisability::isYes($answer), "'$answer'");
        }
        foreach (['NO', 'no', '', null, 'maybe'] as $answer) {
            $this->assertFalse(StaffDisability::isYes($answer), var_export($answer, true));
        }
    }

    public function test_no_disability_asks_for_nothing_and_a_leftover_date_is_dropped(): void
    {
        $this->assertTrue($this->check(['disability' => 'NO'])->passes());
        $this->assertNull(app(StaffDisability::class)->clearIfNotYes(['disability' => 'NO', 'disability_exemption_expiry' => '2027-01-01'])['disability_exemption_expiry']);
        $this->assertSame('2027-01-01', app(StaffDisability::class)->clearIfNotYes(['disability' => 'YES', 'disability_exemption_expiry' => '2027-01-01'])['disability_exemption_expiry']);
    }

    public function test_a_new_staff_member_with_a_disability_must_give_the_date_and_the_certificate(): void
    {
        $errors = $this->check(['disability' => 'YES'])->errors();

        $this->assertTrue($errors->has('disability_exemption_expiry'));
        $this->assertTrue($errors->has('documents.disability'));
        $this->assertTrue($this->check(['disability' => 'YES', 'disability_exemption_expiry' => '2027-01-01', 'documents' => ['disability' => $this->cert()]])->passes());
    }

    public function test_the_date_of_a_new_staff_member_cannot_be_in_the_past_but_today_is_fine(): void
    {
        $with = fn (string $date) => $this->check(['disability' => 'YES', 'disability_exemption_expiry' => $date, 'documents' => ['disability' => $this->cert()]]);

        $this->assertTrue($with('2026-11-23')->errors()->has('disability_exemption_expiry'));
        $this->assertTrue($with('2026-11-24')->passes());
        $this->assertTrue($with('not a date')->errors()->has('disability_exemption_expiry'));
    }

    public function test_a_certificate_already_held_for_the_form_counts_as_the_upload(): void
    {
        $validator = $this->check(['disability' => 'YES', 'disability_exemption_expiry' => '2027-01-01'], true, false, false, true);

        $this->assertTrue($validator->passes());
    }

    public function test_the_certificate_must_be_a_pdf_or_an_image_of_up_to_5_mb(): void
    {
        $base = ['disability' => 'YES', 'disability_exemption_expiry' => '2027-01-01'];

        $this->assertTrue($this->check($base + ['documents' => ['disability' => UploadedFile::fake()->image('scan.png')]])->passes());
        $this->assertTrue($this->check($base + ['documents' => ['disability' => UploadedFile::fake()->create('scan.exe', 10)]])->errors()->has('documents.disability'));
        $this->assertTrue($this->check($base + ['documents' => ['disability' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf')]])->errors()->has('documents.disability'));
    }

    public function test_a_record_that_is_already_yes_without_the_details_can_still_be_saved(): void
    {
        $validator = $this->check(['disability' => 'YES'], false, true, false);

        $this->assertTrue($validator->passes(), 'made before the date was asked for');
    }

    public function test_once_a_date_is_on_file_it_cannot_be_emptied_while_the_answer_stays_yes(): void
    {
        $this->assertTrue($this->check(['disability' => 'YES'], false, true, true)->errors()->has('disability_exemption_expiry'));
        // and a date that has since passed may stay as it is on the record
        $this->assertTrue($this->check(['disability' => 'YES', 'disability_exemption_expiry' => '2026-01-01'], false, true, true)->passes());
    }

    public function test_changing_an_existing_record_to_yes_asks_for_both_like_a_new_one(): void
    {
        $errors = $this->check(['disability' => 'YES'], false, false)->errors();
        $this->assertTrue($errors->has('disability_exemption_expiry'));
        $this->assertTrue($errors->has('documents.disability'));

        $past = $this->check(['disability' => 'YES', 'disability_exemption_expiry' => '2026-01-01', 'documents' => ['disability' => $this->cert()]], false, false);
        $this->assertTrue($past->errors()->has('disability_exemption_expiry'), 'an expired certificate gives no exemption');
    }

    // ── the onboarding form the staff member fills in ───────────────────

    private function invitation(string $status = 'sent', ?array $submission = null): StaffOnboardingInvitation
    {
        return StaffOnboardingInvitation::create([
            'recipient_email' => 'new.staff@example.test', 'token_hash' => hash('sha256', str_repeat('s', 64)),
            'invited_by' => 7, 'status' => $status, 'submission' => $submission, 'expires_at' => now()->addDay(),
        ]);
    }

    private function submit(array $overrides = [])
    {
        DB::table('sys_set_banks')->insertOrIgnore(['id' => 1, 'bank_name' => 'Test Bank']);

        return $this->post(route('staff.onboarding.submit', str_repeat('s', 64)), $overrides + [
            'full_names' => 'Example Staff', 'gender' => 'Female', 'birth_date' => '1995-02-03',
            'national_id' => '12345678', 'marital' => 'Single', 'citizenship' => 'RESIDENT', 'disability' => 'NO',
            'mobile_number' => '0700 000 000', 'personal_email' => 'me@example.test',
            'bank_name' => 1, 'account_name' => 'Example Staff', 'account_number' => '001', 'pin_number' => 'A001',
            'nhif_number' => 'SHA1', 'nssf_number' => 'NSSF1', 'data_notice_agreed' => '1', 'is_helb_beneficiary' => 'NO',
            'documents' => [
                'national_id' => UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\nid"),
                'kra_pin' => UploadedFile::fake()->createWithContent('pin.pdf', "%PDF-1.4\npin"),
            ],
        ]);
    }

    private function documents(array $extra): array
    {
        return ['national_id' => UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\nid"), 'kra_pin' => UploadedFile::fake()->createWithContent('pin.pdf', "%PDF-1.4\npin")] + $extra;
    }

    public function test_the_onboarding_form_asks_for_the_date_and_the_certificate_beside_the_disability_answer(): void
    {
        $this->invitation();

        $page = $this->get(route('staff.onboarding.complete', str_repeat('s', 64)))->assertOk()->getContent();

        $this->assertStringContainsString('<select id="disability" name="disability"', $page, 'the script finds the answer by its id');
        $this->assertStringContainsString('Tax exemption certificate expiry date', $page);
        $this->assertStringContainsString('name="disability_exemption_expiry"', $page);
        $this->assertStringContainsString('name="documents[disability]"', $page);
        $this->assertMatchesRegularExpression('#<div class="col-12 d-none" id="disabilityFields"#', $page, 'hidden until YES is chosen');
        $this->assertMatchesRegularExpression('#assets/js/staff-disability\.js\?v=\d+#', $page);
    }

    public function test_the_onboarding_form_sends_back_a_yes_without_the_date_and_the_certificate(): void
    {
        $this->invitation();

        $this->submit(['disability' => 'YES'])->assertSessionHasErrors(['disability_exemption_expiry', 'documents.disability']);
        $this->assertSame('sent', StaffOnboardingInvitation::sole()->status, 'nothing was submitted');
    }

    public function test_the_onboarding_form_keeps_the_date_and_the_certificate_for_a_yes(): void
    {
        $this->invitation();

        $this->submit(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31', 'documents' => $this->documents(['disability' => $this->cert()])])
            ->assertOk()->assertSee('Thank you');

        $submission = StaffOnboardingInvitation::sole()->submission;
        $this->assertSame('YES', $submission['disability']);
        $this->assertSame('2027-03-31', $submission['disability_exemption_expiry']);
        $certificate = collect($submission['onboarding_documents'])->firstWhere('type_name', self::TYPE);
        $this->assertNotNull($certificate, 'the certificate is kept with the submission');
        Storage::disk('local')->assertExists($certificate['path']);
        $this->assertSame('certificate.pdf', $certificate['name']);
    }

    public function test_the_onboarding_form_ignores_a_date_and_a_certificate_sent_with_a_no(): void
    {
        $this->invitation();

        $this->submit(['disability' => 'NO', 'disability_exemption_expiry' => '2027-03-31', 'documents' => $this->documents(['disability' => $this->cert()])])->assertOk();

        $submission = StaffOnboardingInvitation::sole()->submission;
        $this->assertNull($submission['disability_exemption_expiry']);
        $this->assertNull(collect($submission['onboarding_documents'])->firstWhere('type_name', self::TYPE), 'no certificate is kept for a NO');
    }

    public function test_the_onboarding_form_refuses_a_certificate_that_has_already_expired(): void
    {
        $this->invitation();

        $this->submit(['disability' => 'YES', 'disability_exemption_expiry' => '2026-11-01', 'documents' => $this->documents(['disability' => $this->cert()])])
            ->assertSessionHasErrors(['disability_exemption_expiry']);
    }

    public function test_hr_sees_the_date_and_the_certificate_when_reviewing_the_submission(): void
    {
        $this->actingAsHr();
        $this->invitation();
        $this->submit(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31', 'documents' => $this->documents(['disability' => $this->cert()])])->assertOk();
        $invitation = StaffOnboardingInvitation::sole();

        $page = $this->get(route('staff.onboarding.review', $invitation))->assertOk()->getContent();

        $this->assertStringContainsString('Tax exemption certificate expires', $page);
        $this->assertStringContainsString('2027-03-31', $page);
        $this->assertStringContainsString(self::TYPE . ' — certificate.pdf', $page);
    }

    public function test_the_review_page_has_no_tax_exemption_line_for_a_no(): void
    {
        $this->actingAsHr();
        $this->invitation();
        $this->submit()->assertOk();

        $page = $this->get(route('staff.onboarding.review', StaffOnboardingInvitation::sole()))->assertOk()->getContent();

        $this->assertStringNotContainsString('Tax exemption certificate expires', $page);
    }

    // ── Add Staff ───────────────────────────────────────────────────────

    private function errors($response): array
    {
        return $response->assertUnprocessable()->json('errors');
    }

    public function test_add_staff_asks_for_the_date_and_the_certificate_when_the_answer_is_yes(): void
    {
        $this->actingAsHr();

        $errors = $this->errors($this->postJson(route('staff.store'), ['disability' => 'YES']));

        $this->assertArrayHasKey('disability_exemption_expiry', $errors);
        $this->assertArrayHasKey('documents.disability', $errors);
        $this->assertStringContainsString('Enter the day the tax exemption certificate expires', $errors['disability_exemption_expiry'][0]);
        $this->assertStringContainsString('Upload the tax exemption certificate', $errors['documents.disability'][0]);
    }

    public function test_add_staff_asks_for_nothing_extra_when_the_answer_is_no(): void
    {
        $this->actingAsHr();

        $errors = $this->errors($this->postJson(route('staff.store'), ['disability' => 'NO']));

        $this->assertArrayNotHasKey('disability_exemption_expiry', $errors);
        $this->assertArrayNotHasKey('documents.disability', $errors);
    }

    public function test_add_staff_refuses_a_certificate_that_has_already_expired(): void
    {
        $this->actingAsHr();

        $errors = $this->errors($this->post(route('staff.store'), ['disability' => 'YES', 'disability_exemption_expiry' => '2026-11-01', 'documents' => ['disability' => $this->cert()]], ['Accept' => 'application/json']));

        $this->assertArrayHasKey('disability_exemption_expiry', $errors);
        $this->assertStringContainsString('already expired', $errors['disability_exemption_expiry'][0]);
        $this->assertArrayNotHasKey('documents.disability', $errors);
    }

    public function test_add_staff_counts_the_certificate_that_came_with_onboarding_as_the_upload(): void
    {
        $this->actingAsHr();
        Storage::disk('local')->put('staff_onboarding/1/certificate.pdf', "%PDF-1.4\ncertificate");
        $this->invitation('reviewed', ['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31', 'onboarding_documents' => [
            ['type_name' => self::TYPE, 'path' => 'staff_onboarding/1/certificate.pdf', 'name' => 'certificate.pdf', 'size' => 1, 'mime' => 'application/pdf'],
        ]]);

        $errors = $this->errors($this->postJson(route('staff.store'), ['onboarding_invitation_id' => 1, 'disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']));

        $this->assertArrayNotHasKey('documents.disability', $errors, 'the staff member already uploaded it');
        $this->assertArrayNotHasKey('disability_exemption_expiry', $errors);
    }

    public function test_add_staff_still_needs_the_certificate_when_onboarding_sent_none(): void
    {
        $this->actingAsHr();
        $this->invitation('reviewed', ['disability' => 'NO', 'onboarding_documents' => []]);

        $errors = $this->errors($this->postJson(route('staff.store'), ['onboarding_invitation_id' => 1, 'disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']));

        $this->assertArrayHasKey('documents.disability', $errors, 'HR changed the answer to YES, so the certificate is needed');
    }

    private function addStaffPage(array $prefill = [], array $files = []): string
    {
        $this->actingAsHr();

        return view('staff.create', [
            'departments' => collect(), 'banks' => collect(), 'positions' => collect(), 'zones' => collect(),
            'zoneAreas' => collect(), 'roles' => collect(), 'nextStaffNumber' => 'E-001',
            'onboarding' => null, 'prefill' => $prefill, 'onboardingFiles' => $files,
            'categories' => \App\Models\EmploymentCategory::active()->ordered()->get(), 'defaultCategory' => 'Permanent',
        ])->render();
    }

    public function test_the_add_staff_page_has_the_date_and_the_certificate_hidden_until_yes(): void
    {
        $page = $this->addStaffPage();

        $this->assertMatchesRegularExpression('#<div class="col-12 d-none" id="disabilityFields"#', $page);
        $this->assertStringContainsString('name="disability_exemption_expiry"', $page);
        $this->assertSame(1, substr_count($page, 'name="documents[disability]"'));
        $this->assertStringContainsString('min="' . now()->toDateString() . '"', $page, 'a new staff member cannot be given a past date');
        $this->assertMatchesRegularExpression('#assets/js/staff-disability\.js\?v=\d+#', $page);
    }

    public function test_the_add_staff_page_shows_the_fields_when_a_draft_or_onboarding_already_says_yes(): void
    {
        $page = $this->addStaffPage(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']);

        $this->assertMatchesRegularExpression('#<div class="col-12 " id="disabilityFields"#', $page);
        $this->assertStringContainsString('value="2027-03-31"', $page);
    }

    public function test_the_add_staff_page_names_the_certificate_that_came_with_onboarding(): void
    {
        $invitation = $this->invitation('reviewed');
        $this->actingAsHr();

        $page = view('staff.create', [
            'departments' => collect(), 'banks' => collect(), 'positions' => collect(), 'zones' => collect(), 'zoneAreas' => collect(), 'roles' => collect(),
            'nextStaffNumber' => 'E-001', 'onboarding' => $invitation, 'prefill' => ['disability' => 'YES'],
            'onboardingFiles' => ['documents.disability' => ['path' => 'staff_onboarding/1/certificate.pdf', 'name' => 'certificate.pdf', 'source' => 'onboarding']],
            'categories' => \App\Models\EmploymentCategory::active()->ordered()->get(), 'defaultCategory' => 'Permanent',
        ])->render();

        $this->assertStringContainsString('Received from onboarding: certificate.pdf', $page);
        $this->assertStringContainsString('data-has-file="1"', $page, 'so the script does not ask for it again');
    }

    // ── Edit Staff ──────────────────────────────────────────────────────

    public function test_edit_staff_saves_the_date_and_keeps_the_certificate_with_the_staff_documents(): void
    {
        $this->actingAsHr();
        $id = $this->staff();

        $this->update($id, ['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31', 'documents' => ['disability' => $this->cert()]])->assertOk();

        $staff = Staff::find($id);
        $this->assertSame('YES', $staff->disability);
        $this->assertSame('2027-03-31', $staff->disability_exemption_expiry->toDateString());
        $rows = $this->certificateRows($id);
        $this->assertCount(1, $rows);
        $this->assertSame('certificate.pdf', $rows->first()->file_name);
        Storage::disk('local')->assertExists($rows->first()->file_path);
    }

    public function test_edit_staff_asks_for_both_when_the_answer_is_changed_to_yes(): void
    {
        $this->actingAsHr();
        $id = $this->staff();

        $errors = $this->errors($this->update($id, ['disability' => 'YES']));

        $this->assertArrayHasKey('disability_exemption_expiry', $errors);
        $this->assertArrayHasKey('documents.disability', $errors);
        $this->assertSame('NO', Staff::find($id)->disability, 'nothing was saved');
    }

    public function test_edit_staff_clears_the_date_when_the_answer_is_changed_to_no_and_ignores_a_new_certificate(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']);

        $this->update($id, ['disability' => 'NO', 'disability_exemption_expiry' => '2027-03-31', 'documents' => ['disability' => $this->cert()]])->assertOk();

        $this->assertNull(Staff::find($id)->disability_exemption_expiry);
        $this->assertCount(0, $this->certificateRows($id), 'a certificate is only kept for a YES');
    }

    public function test_edit_staff_leaves_an_older_yes_record_alone_until_hr_adds_the_details(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'YES']);

        $this->update($id, ['disability' => 'YES', 'full_names' => 'Renamed Staff'])->assertOk();

        $staff = Staff::find($id);
        $this->assertSame('RENAMED STAFF', $staff->full_names, 'the record is saved');
        $this->assertSame('YES', $staff->disability);
        $this->assertNull($staff->disability_exemption_expiry);
    }

    public function test_edit_staff_does_not_let_a_date_that_is_on_file_be_emptied_while_the_answer_is_yes(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']);

        $errors = $this->errors($this->update($id, ['disability' => 'YES']));

        $this->assertArrayHasKey('disability_exemption_expiry', $errors);
        $this->assertSame('2027-03-31', Staff::find($id)->disability_exemption_expiry->toDateString());
    }

    public function test_edit_staff_keeps_a_date_that_has_since_passed_when_nothing_about_it_is_changed(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'YES', 'disability_exemption_expiry' => '2026-01-01']);

        $this->update($id, ['disability' => 'YES', 'disability_exemption_expiry' => '2026-01-01'])->assertOk();

        $this->assertSame('2026-01-01', Staff::find($id)->disability_exemption_expiry->toDateString());
    }

    public function test_edit_staff_replaces_the_certificate_and_keeps_the_old_one_in_the_removal_history(): void
    {
        $this->actingAsHr();
        $id = $this->staff();
        $this->update($id, ['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31', 'documents' => ['disability' => $this->cert('old.pdf', 'first')]])->assertOk();
        $old = $this->certificateRows($id)->first();

        $this->update($id, ['disability' => 'YES', 'disability_exemption_expiry' => '2028-03-31', 'documents' => ['disability' => $this->cert('new.pdf', 'second')]])->assertOk();

        $rows = $this->certificateRows($id);
        $this->assertCount(1, $rows, 'one current copy');
        $this->assertSame('new.pdf', $rows->first()->file_name);
        $this->assertSame('2028-03-31', Staff::find($id)->disability_exemption_expiry->toDateString());
        $this->assertSame(1, DB::table('employee_document_removals')->where('original_id', $old->id)->count());
        Storage::disk('local')->assertExists($old->file_path);
    }

    public function test_edit_staff_does_not_ask_for_a_second_certificate_when_one_is_on_file_for_a_change_to_yes(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'NO']);
        $typeId = DB::table('document_types')->where('name', self::TYPE)->value('id');
        DB::table('employee_documents')->insert(['employee_id' => $id, 'document_type_id' => $typeId, 'title' => self::TYPE, 'file_path' => 'employee_documents/' . $id . '/old.pdf', 'file_name' => 'old.pdf', 'file_size' => 1, 'mime_type' => 'application/pdf']);

        $this->update($id, ['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31'])->assertOk();

        $this->assertCount(1, $this->certificateRows($id), 'the earlier one is kept and nothing new was needed');
    }

    private function editStaffPage(Staff $staff, $document = null): string
    {
        $this->actingAsHr();

        return view('staff.edit', [
            'staff' => $staff, 'departments' => collect(), 'banks' => collect(), 'positions' => collect(),
            'zones' => collect(), 'zoneAreas' => collect(), 'documentSlots' => collect(), 'disabilityDocument' => $document,
        ])->render();
    }

    public function test_the_edit_staff_page_shows_the_current_date_and_certificate(): void
    {
        $this->actingAsHr();
        $id = $this->staff(['disability' => 'YES', 'disability_exemption_expiry' => '2027-03-31']);
        $typeId = DB::table('document_types')->where('name', self::TYPE)->value('id');
        $document = \App\Models\EmployeeDocument::create(['employee_id' => $id, 'document_type_id' => $typeId, 'title' => self::TYPE, 'file_path' => 'x.pdf', 'file_name' => 'my-certificate.pdf', 'file_size' => 1, 'mime_type' => 'application/pdf']);

        $page = $this->editStaffPage(Staff::find($id), $document);

        $this->assertMatchesRegularExpression('#<div class="col-12 " id="disabilityFields"#', $page, 'shown because the answer is YES');
        $this->assertStringContainsString('value="2027-03-31"', $page);
        $this->assertStringContainsString('my-certificate.pdf', $page);
        $this->assertStringContainsString('Choose a file only if you want to replace the current one.', $page);
        $this->assertStringContainsString('data-required-attribute="data-required"', $page);
        $this->assertStringContainsString('data-stored-yes="1"', $page);
        $this->assertStringContainsString('data-had-date="1"', $page);
        $this->assertMatchesRegularExpression('#assets/js/staff-disability\.js\?v=\d+#', $page);
    }

    public function test_the_edit_staff_page_for_someone_with_no_disability_hides_the_fields(): void
    {
        $id = $this->staff(['disability' => 'NO']);

        $page = $this->editStaffPage(Staff::find($id));

        $this->assertMatchesRegularExpression('#<div class="col-12 d-none" id="disabilityFields"#', $page);
        $this->assertStringContainsString('data-stored-yes="0"', $page);
        $this->assertSame(1, substr_count($page, 'name="documents[disability]"'));
    }

    public function test_the_certificate_is_not_one_of_the_slots_on_the_documents_tab(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/StaffController.php'));

        $this->assertStringContainsString("collect(self::DOCUMENT_MAP)->except('disability')", $source, 'it is beside the Disability answer, so it is not offered twice');
        $this->assertSame(StaffDisability::DOCUMENT_TYPE, (new \ReflectionClassConstant(\App\Http\Controllers\StaffController::class, 'DOCUMENT_MAP'))->getValue()['disability']);
        $this->assertSame(StaffDisability::DOCUMENT_TYPE, StaffOnboardingInvitation::DOCUMENT_TYPES['disability']);
    }

    // ── the migration and the staff list ────────────────────────────────

    public function test_the_migration_adds_the_date_column_and_the_document_type_once(): void
    {
        $this->assertTrue(Schema::hasColumn('sys_staff', 'disability_exemption_expiry'));
        $this->assertSame(1, DB::table('document_types')->where('name', self::TYPE)->count());

        (require database_path('migrations/2026_11_24_200000_add_disability_exemption_to_staff.php'))->up();

        $this->assertSame(1, DB::table('document_types')->where('name', self::TYPE)->count(), 'running it again adds nothing');
        $this->assertSame(0, (int) DB::table('document_types')->where('name', self::TYPE)->value('is_mandatory'));
    }

    public function test_the_staff_list_button_says_self_onboarding(): void
    {
        $this->actingAsHr();

        $page = view('staff.index', ['staff' => collect()])->render();

        $this->assertStringContainsString('<span class="fw-semibold">Self onboarding</span>', $page);
        $this->assertStringNotContainsString('<span class="fw-semibold">Onboarding</span>', $page);
        $this->assertStringContainsString(route('staff.onboarding.index'), $page, 'it still opens the same page');
    }

    /**
     * The staff profile page has no page test of its own, and a Blade slip in it (an inline @php(...) in a file that also has @php blocks
     * swallows everything up to the next @endphp) only shows when someone opens the page. So every view touched here is compiled and parsed.
     *
     * @dataProvider touchedViews
     */
    public function test_the_staff_views_compile_to_valid_php(string $view): void
    {
        $compiled = app('blade.compiler')->compileString(str_replace("\r", '', file_get_contents(resource_path("views/$view.blade.php"))));

        try {
            token_get_all($compiled, TOKEN_PARSE);
        } catch (\ParseError $error) {
            $this->fail("$view does not compile to valid PHP: " . $error->getMessage() . ' (line ' . $error->getLine() . ')');
        }
        $this->assertTrue(true);
    }

    public static function touchedViews(): array
    {
        return array_map(fn ($view) => [$view], ['staff/details', 'staff/create', 'staff/edit', 'staff/index', 'staff/partials/disability-fields', 'staff/onboarding/complete', 'staff/onboarding/review']);
    }

    public function test_the_history_names_and_formats_the_new_field(): void
    {
        $source = file_get_contents(app_path('Services/StaffHistory.php'));

        $this->assertStringContainsString("'disability_exemption_expiry' => 'Tax exemption certificate expiry'", $source);
        $this->assertStringContainsString("case 'disability_exemption_expiry':", $source);
    }
}
