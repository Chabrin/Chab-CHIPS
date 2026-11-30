<?php

namespace Tests\Feature;

use App\Models\AkibaUpload;
use App\Models\AkibaUploadRow;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\AkibaDeductions;
use App\Services\AkibaLimitEstimate;
use App\Services\AkibaUploads;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The monthly Akiba deductions upload (UAT A11): the template, reading the sheet, the row checks and preview, confirming, replacing a
 * month's upload until its payroll is approved, the lock after that, who may do what, and the report for Akiba.
 */
class AkibaUploadsTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    private const ME = 7;
    private const NOVEMBER = 1;   // open
    private const OCTOBER = 2;    // payroll approved: locked

    private const ALICE = 1;      // active, contract, Akiba consent on file
    private const BOB = 2;        // active, contract, no consent
    private const CAROL = 3;      // terminated
    private const DAN = 4;        // active, no contract
    private const EVE = 5;        // active, contract; staff number is just digits

    private const EVERYTHING = ['read_akiba_uploads', 'create_akiba_uploads'];

    private $estimator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        File::put($this->plainLayoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('scripts')");

        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables
        Storage::fake('local');
        $this->travelTo(Carbon::parse('2026-11-20 09:00:00'));

        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            $t->string('staff_number')->nullable();
            $t->string('full_names')->nullable();
            $t->integer('current_status_id')->default(1);
            $t->string('photo')->nullable();
        });
        Schema::create('josya_users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); });
        Schema::create('document_types', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('employee_documents', function (Blueprint $t) {
            $t->id();
            $t->integer('employee_id');
            $t->integer('contract_id')->nullable();
            $t->integer('document_type_id');
            $t->string('title')->nullable();
            $t->string('file_path')->nullable();
            $t->string('file_name')->nullable();
            $t->integer('file_size')->nullable();
            $t->string('mime_type')->nullable();
            $t->integer('uploaded_by')->nullable();
            $t->timestamps();
        });
        // Who is signed in decides whether the consent can be attached from the preview (the HR role and Directors only)
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); });
        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'accountant'], ['id' => 3, 'name' => 'directors']]);
        DB::table('cb_role_user')->insert(['user_id' => self::ME, 'role_id' => 1]);
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id');
            $t->date('date_start')->nullable();
            $t->date('date_end')->nullable();
            $t->integer('current_status_id')->default(5);
        });
        Schema::create('sys_hr_payroll_periods', function (Blueprint $t) {
            $t->id();
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->integer('current_status_id')->default(5);
        });
        Schema::create('sys_hr_payroll_summary', function (Blueprint $t) {
            $t->id();
            $t->integer('staff_id')->nullable();
            $t->date('period')->nullable();
            $t->integer('period_id')->nullable();
            $t->integer('current_status_id')->default(1);
            $t->integer('processed_by')->nullable();
            $t->integer('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->text('loan_deductions')->nullable();
        });
        (require base_path('database/migrations/2026_11_04_000001_create_payroll_runs_tables.php'))->up();
        (require database_path('migrations/2026_11_24_100000_create_akiba_upload_tables.php'))->up();

        DB::table('sys_staff')->insert([
            ['id' => self::ALICE, 'staff_number' => 'C-001', 'full_names' => 'ALICE WANJIRU', 'current_status_id' => 1],
            ['id' => self::BOB, 'staff_number' => 'C-002', 'full_names' => 'BOB OTIENO MWANGI', 'current_status_id' => 1],
            ['id' => self::CAROL, 'staff_number' => 'C-003', 'full_names' => 'CAROL NJERI', 'current_status_id' => 3],
            ['id' => self::DAN, 'staff_number' => 'C-004', 'full_names' => 'DAN KAMAU', 'current_status_id' => 1],
            ['id' => self::EVE, 'staff_number' => '219', 'full_names' => 'EVE WAMBUI', 'current_status_id' => 1],
        ]);
        foreach ([self::ALICE, self::BOB, self::CAROL, self::EVE] as $staff) {
            DB::table('sys_hr_employee_contracts')->insert(['staff_id' => $staff, 'date_start' => '2026-01-01', 'date_end' => null, 'current_status_id' => 5]);
        }
        DB::table('sys_hr_payroll_periods')->insert([
            ['id' => self::NOVEMBER, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30'],
            ['id' => self::OCTOBER, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'],
        ]);
        DB::table('payroll_runs')->insert(['period_id' => self::OCTOBER, 'status' => PayrollRun::STATUS_APPROVED, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('josya_users')->insert(['id' => self::ME, 'name' => 'Hannah HR']);
        DB::table('employee_documents')->insert(['employee_id' => self::ALICE, 'document_type_id' => (int) DB::table('document_types')->where('name', 'Akiba Consent')->value('id'), 'file_path' => 'consent.pdf']);

        // What the legal limit check reads for a person: 100,000 of wages and 20,000 of other deductions, unless a test says otherwise
        $this->estimator = new class extends AkibaLimitEstimate {
            public array $answers = [];

            public function forStaff(int $staffId, PayrollPeriod $period): ?array
            {
                return array_key_exists($staffId, $this->answers) ? $this->answers[$staffId] : ['gross' => 100000.0, 'other_total' => 20000.0];
            }
        };
        $this->app->instance(AkibaLimitEstimate::class, $this->estimator);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function actingWith(array $permissions): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = self::ME;
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    private function actingAsHr(): void
    {
        $this->actingWith(self::EVERYTHING);
    }

    /** An .xlsx file like the one Akiba sends: the headings, then one array per row. */
    private function sheet(array $rows, string $name = 'akiba.xlsx', ?array $headings = null): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray(array_merge([$headings ?? AkibaUploads::HEADINGS], $rows), null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'akiba') . '.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($path);

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function send(array $rows, int $period = self::NOVEMBER, ?UploadedFile $file = null)
    {
        return $this->post(route('akiba.store'), ['period_id' => $period, 'file' => $file ?? $this->sheet($rows)]);
    }

    private function goodRows(): array
    {
        return [
            ['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500],
            ['C-001', 'ALICE WANJIRU', 'Contribution', 1000],
            ['C-002', 'BOB OTIENO MWANGI', 'Loan repayment', '1,500.50'],
        ];
    }

    private function latest(): AkibaUpload
    {
        return AkibaUpload::latest('id')->firstOrFail();
    }

    private function id(AkibaUpload $upload): string
    {
        return Crypt::encrypt($upload->id);
    }

    private function problemsOf(AkibaUpload $upload): array
    {
        return $upload->rows()->get()->mapWithKeys(fn ($row) => [$row->row_number => $row->problems ?? []])->all();
    }

    // ── the template ────────────────────────────────────────────────────

    public function test_the_template_is_an_excel_file_with_the_four_headings_and_a_sheet_that_says_how_to_fill_it_in(): void
    {
        $this->actingAsHr();

        $response = $this->get(route('akiba.template'))->assertOk();

        $this->assertStringContainsString('akiba-deductions-template.xlsx', $response->headers->get('content-disposition'));
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $this->assertSame(['Staff Number', 'Staff Name', 'Type', 'Amount for the month'], $book->getSheet(0)->toArray()[0]);
        $this->assertSame('Akiba deductions', $book->getSheet(0)->getTitle());
        $this->assertSame('How to fill it in', $book->getSheet(1)->getTitle());
        $this->assertStringContainsString('Loan repayment', $book->getSheet(1)->getCell('A6')->getValue());
    }

    // ── reading the sheet ───────────────────────────────────────────────

    public function test_the_headings_can_come_in_any_order_and_any_capitals_and_blank_rows_are_skipped(): void
    {
        $rows = app(AkibaUploads::class)->parse(
            $this->sheet([['Loan repayment', 2500, 'ALICE WANJIRU', 'C-001'], [null, null, null, null], ['Contribution', 1000, 'BOB OTIENO MWANGI', 'C-002']], 'x.xlsx', ['TYPE', 'amount', 'staff NAME', 'Staff number'])->getRealPath(),
            'xlsx'
        );

        $this->assertCount(2, $rows);
        $this->assertSame(['row_number' => 2, 'staff_number' => 'C-001', 'staff_name' => 'ALICE WANJIRU', 'type_text' => 'Loan repayment', 'amount_text' => '2500'], $rows[0]);
        $this->assertSame(4, $rows[1]['row_number'], 'the row number is the one Excel shows');
    }

    public function test_a_staff_number_that_is_only_digits_and_amounts_with_commas_are_read_as_written(): void
    {
        $rows = app(AkibaUploads::class)->parse($this->sheet([[219, 'EVE WAMBUI', 'Loan repayment', 1250.5], ['C-001', 'ALICE WANJIRU', 'Contribution', 'KES 2,000.00']])->getRealPath(), 'xlsx');

        $this->assertSame('219', $rows[0]['staff_number']);
        $this->assertSame('1250.5', $rows[0]['amount_text']);
        $this->assertSame('KES 2,000.00', $rows[1]['amount_text']);
    }

    public function test_hidden_characters_and_odd_spaces_from_copying_are_cleaned_out(): void
    {
        $text = AkibaUploads::cleanText("\u{202A}ALICE\u{00A0}\u{00A0}WANJIRU\u{200E} \u{FEFF}");

        $this->assertSame('ALICE WANJIRU', $text);
        $this->assertSame('1500', AkibaUploads::cleanText(1500.0));
        $this->assertSame('', AkibaUploads::cleanText(null));
    }

    public function test_a_csv_with_the_same_columns_is_read_too(): void
    {
        $this->actingAsHr();
        $csv = UploadedFile::fake()->createWithContent('akiba.csv', "Staff Number,Staff Name,Type,Amount for the month\nC-001,ALICE WANJIRU,Loan repayment,2500\n");

        $this->send([], self::NOVEMBER, $csv)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->latest()->rows_count);
        $this->assertSame(0, $this->latest()->problems_count);
    }

    public function test_a_file_without_the_headings_a_file_with_no_rows_and_a_file_that_is_not_a_sheet_are_refused_with_the_reason(): void
    {
        $this->actingAsHr();

        $this->send([], self::NOVEMBER, $this->sheet([['C-001', 'ALICE', 'Loan repayment', 2500]], 'x.xlsx', ['One', 'Two', 'Three', 'Four']))->assertSessionHasErrors('file');
        $this->send([], self::NOVEMBER, $this->sheet([]))->assertSessionHasErrors('file');
        $this->send([], self::NOVEMBER, UploadedFile::fake()->create('akiba.xlsx', 5, 'application/pdf'))->assertSessionHasErrors('file');
        $this->send([], self::NOVEMBER, UploadedFile::fake()->create('akiba.pdf', 5, 'application/pdf'))->assertSessionHasErrors('file');
        $this->assertSame(0, AkibaUpload::count(), 'nothing is kept when the sheet cannot be read');
    }

    // ── a good upload ───────────────────────────────────────────────────

    public function test_a_good_sheet_is_kept_as_a_pending_upload_with_its_totals_and_nothing_is_applied(): void
    {
        $this->actingAsHr();

        $this->send($this->goodRows())->assertSessionHasNoErrors()->assertRedirect();

        $upload = $this->latest();
        $this->assertSame(AkibaUpload::PENDING, $upload->status);
        $this->assertSame(self::NOVEMBER, (int) $upload->period_id);
        $this->assertSame(3, $upload->rows_count);
        $this->assertSame(2, $upload->staff_count);
        $this->assertEquals(5000.50, $upload->total_amount);
        $this->assertEquals(4000.50, $upload->loan_total);
        $this->assertEquals(1000, $upload->contribution_total);
        $this->assertSame(0, $upload->problems_count);
        $this->assertSame(self::ME, (int) $upload->uploaded_by);
        $this->assertSame('akiba.xlsx', $upload->original_name);
        Storage::disk('local')->assertExists($upload->file_path);
        $this->assertSame(['loan', 'contribution', 'loan'], $upload->rows()->pluck('type')->all());
        $this->assertEquals(1500.50, $upload->rows()->get()[2]->amount);
        $this->assertEquals(0, app(AkibaDeductions::class)->forStaff(self::ALICE, self::NOVEMBER)['loan'], 'nothing is applied until HR confirms');
    }

    public function test_staff_with_no_akiba_consent_are_flagged_with_a_note_but_the_upload_can_still_be_confirmed(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());

        $upload = $this->latest();
        $notes = $upload->rows()->get()->mapWithKeys(fn ($row) => [$row->staff_number . '/' . $row->type => $row->warnings ?? []])->all();

        $this->assertSame([], $notes['C-001/loan'], 'Alice has a consent on file');
        $this->assertStringContainsString('No Akiba consent on file', $notes['C-002/loan'][0]);
        $this->assertSame(1, $upload->warnings_count);
        $this->assertSame(0, $upload->problems_count);
        $this->post(route('akiba.confirm', $this->id($upload)))->assertSessionHasNoErrors();
    }

    // ── the row checks ──────────────────────────────────────────────────

    public function test_one_wrong_staff_number_is_an_error_on_its_own_row_and_nothing_is_applied(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500],
            ['C-999', 'NOBODY KNOWN', 'Loan repayment', 800],
        ]);
        $upload = $this->latest();

        $this->assertSame(1, $upload->problems_count);
        $this->assertSame([], $this->problemsOf($upload)[2]);
        $this->assertSame(['Staff number C-999 was not found.'], $this->problemsOf($upload)[3], 'row 3 in Excel: the heading is row 1');

        $this->post(route('akiba.confirm', $this->id($upload)))->assertSessionHasErrors('file');
        $this->assertSame(AkibaUpload::PENDING, $upload->fresh()->status);
        $this->assertSame(0, AkibaUpload::confirmed()->count());
        $this->assertEquals(0, app(AkibaDeductions::class)->forStaff(self::ALICE, self::NOVEMBER)['loan']);
    }

    public function test_a_name_that_does_not_match_the_record_is_flagged_but_word_order_and_a_shorter_name_are_fine(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-001', 'WANJIRU ALICE', 'Loan repayment', 100],             // any order
            ['C-002', 'BOB OTIENO', 'Loan repayment', 100],                // fewer names
            ['C-001', 'SOMEONE ELSE ENTIRELY', 'Contribution', 100],       // a different person
        ]);

        $problems = $this->problemsOf($this->latest());

        $this->assertSame([], $problems[2]);
        $this->assertSame([], $problems[3]);
        $this->assertStringContainsString('The name does not match the staff record, which has ALICE WANJIRU.', $problems[4][0]);
    }

    public function test_staff_who_have_left_or_have_no_contract_that_month_are_flagged_with_the_reason(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-003', 'CAROL NJERI', 'Loan repayment', 500],  // terminated
            ['C-004', 'DAN KAMAU', 'Loan repayment', 500],    // no contract
        ]);

        $problems = $this->problemsOf($this->latest());

        $this->assertStringContainsString('has left or is not active (Terminated)', $problems[2][0]);
        $this->assertStringContainsString('no current contract in November 2026', $problems[3][0]);
    }

    public function test_the_same_staff_number_and_type_twice_is_a_duplicate_on_both_rows_but_two_types_for_one_person_are_fine(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-001', 'ALICE WANJIRU', 'Loan repayment', 100],
            ['C-001', 'ALICE WANJIRU', 'Contribution', 100],      // another type: fine
            ['c-001', 'ALICE WANJIRU', 'loan', 200],              // the same number and type again, in other capitals
        ]);

        $problems = $this->problemsOf($this->latest());

        $this->assertSame(['Duplicate: the same staff number and type is also on row 4.'], $problems[2]);
        $this->assertSame([], $problems[3]);
        $this->assertSame(['Duplicate: the same staff number and type is also on row 2.'], $problems[4]);
    }

    public static function amountsThatAreRefused(): array
    {
        return [
            'blank' => [null, 'The amount is blank.'],
            'text' => ['to be advised', 'The amount is not a number.'],
            'negative' => [-500, 'The amount is negative.'],
            'zero' => [0, 'The amount is zero.'],
            'too large' => [1000000000, 'The amount is too large.'],
        ];
    }

    #[DataProvider('amountsThatAreRefused')]
    public function test_a_blank_negative_zero_or_unreadable_amount_is_a_problem_on_its_row(mixed $amount, string $message): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', $amount]]);

        $this->assertSame([$message], $this->problemsOf($this->latest())[2]);
        $this->assertSame(1, $this->latest()->problems_count);
    }

    public function test_a_type_that_is_neither_a_loan_repayment_nor_a_contribution_is_a_problem_and_the_usual_wordings_are_understood(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-001', 'ALICE WANJIRU', 'Savings', 100],
            ['C-002', 'BOB OTIENO MWANGI', 'Share contribution', 100],
            ['C-001', 'ALICE WANJIRU', 'Loan Repayment', 100],
            ['C-002', 'BOB OTIENO MWANGI', 'Bonus', 100],
            ['C-001', 'ALICE WANJIRU', '', 100],
        ]);

        $upload = $this->latest();

        $this->assertSame(['contribution', 'contribution', 'loan', null, null], $upload->rows()->pluck('type')->all());
        $this->assertSame(['The type must be "Loan repayment" or "Contribution".'], $this->problemsOf($upload)[5]);
        $this->assertSame(2, $upload->problems_count);
    }

    public function test_an_amount_that_takes_a_person_over_the_legal_limit_is_a_problem_that_says_by_how_much_to_come_down(): void
    {
        $this->actingAsHr();
        $this->estimator->answers[self::BOB] = ['gross' => 30000.0, 'other_total' => 3900.0]; // two-thirds of 30,000 is 20,000
        $this->send([
            ['C-002', 'BOB OTIENO MWANGI', 'Loan repayment', 12000],
            ['C-002', 'BOB OTIENO MWANGI', 'Contribution', 5000],  // 3,900 + 17,000 = 20,900
            ['C-001', 'ALICE WANJIRU', 'Loan repayment', 5000],    // plenty of room
        ]);

        $problems = $this->problemsOf($this->latest());

        $this->assertStringContainsString('Over the legal limit on deductions', $problems[2][0]);
        $this->assertStringContainsString('two-thirds', $problems[2][0]);
        $this->assertStringContainsString('come down by KES 900.00', $problems[2][0]);
        $this->assertSame($problems[2], $problems[3], 'both of his rows carry it');
        $this->assertSame([], $problems[4]);
    }

    public function test_a_person_with_no_pay_to_measure_is_not_held_up_by_the_limit_check(): void
    {
        $this->actingAsHr();
        $this->estimator->answers[self::BOB] = null;
        $this->send([['C-002', 'BOB OTIENO MWANGI', 'Loan repayment', 5000]]);

        $this->assertSame(0, $this->latest()->problems_count);
    }

    // ── confirming, replacing, the lock ─────────────────────────────────

    public function test_confirming_makes_the_upload_what_payroll_takes_for_that_month(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();

        $this->post(route('akiba.confirm', $this->id($upload)))->assertSessionHasNoErrors();

        $upload->refresh();
        $this->assertSame(AkibaUpload::CONFIRMED, $upload->status);
        $this->assertSame(self::ME, (int) $upload->confirmed_by);
        $this->assertNotNull($upload->confirmed_at);
        $alice = app(AkibaDeductions::class)->forStaff(self::ALICE, self::NOVEMBER);
        $this->assertEquals(2500, $alice['loan']);
        $this->assertEquals(1000, $alice['contribution']);
        $this->assertEquals(1500.50, app(AkibaDeductions::class)->forStaff(self::BOB, self::NOVEMBER)['loan']);
        $this->assertEquals(0, app(AkibaDeductions::class)->forStaff(self::EVE, self::NOVEMBER)['loan'], 'someone who is not on the sheet');
        $this->assertEquals(0, app(AkibaDeductions::class)->forStaff(self::ALICE, 99)['loan'], 'another month');
    }

    public function test_a_second_confirmed_upload_for_the_same_month_replaces_the_first_which_stays_in_the_history(): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500]]);
        $first = $this->latest();
        $this->post(route('akiba.confirm', $this->id($first)));

        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 3000]]);
        $second = $this->latest();
        $page = $this->get(route('akiba.show', $this->id($second)))->assertOk()->getContent();
        $this->assertStringContainsString('This month already has an upload', $page);
        $this->assertStringContainsString('replaces the upload confirmed on 20 Nov 2026', $page);

        $this->post(route('akiba.confirm', $this->id($second)))->assertSessionHasNoErrors();

        $this->assertSame(AkibaUpload::REPLACED, $first->fresh()->status);
        $this->assertNotNull($first->fresh()->replaced_at);
        $this->assertSame(AkibaUpload::CONFIRMED, $second->fresh()->status);
        $this->assertSame(1, AkibaUpload::confirmed()->where('period_id', self::NOVEMBER)->count());
        $this->assertEquals(3000, app(AkibaDeductions::class)->forStaff(self::ALICE, self::NOVEMBER)['loan']);
        Storage::disk('local')->assertExists($first->file_path);
    }

    public function test_only_the_newest_upload_waits_for_confirmation(): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 100]]);
        $older = $this->latest();

        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 200]]);

        $this->assertSame(AkibaUpload::ABANDONED, $older->fresh()->status);
        $this->post(route('akiba.confirm', $this->id($older)))->assertSessionHasErrors('file');
    }

    public function test_a_month_whose_payroll_is_approved_refuses_an_upload(): void
    {
        $this->actingAsHr();

        $this->send($this->goodRows(), self::OCTOBER)->assertSessionHasErrors('period_id');

        $this->assertSame(0, AkibaUpload::count());
    }

    public function test_an_upload_waiting_for_confirmation_cannot_be_confirmed_once_its_payroll_is_approved(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        DB::table('payroll_runs')->insert(['period_id' => self::NOVEMBER, 'status' => PayrollRun::STATUS_APPROVED, 'created_at' => now(), 'updated_at' => now()]);

        $this->post(route('akiba.confirm', $this->id($upload)))->assertSessionHasErrors('file');

        $this->assertSame(AkibaUpload::PENDING, $upload->fresh()->status);
        $this->assertStringContainsString('is approved, so its Akiba upload is locked', $this->get(route('akiba.show', $this->id($upload)))->getContent());
    }

    public function test_a_month_processed_but_not_approved_still_takes_an_upload_with_a_warning(): void
    {
        $this->actingAsHr();
        DB::table('payroll_runs')->insert(['period_id' => self::NOVEMBER, 'status' => PayrollRun::STATUS_DRAFT, 'created_at' => now(), 'updated_at' => now()]);

        $this->send($this->goodRows())->assertSessionHasNoErrors();
        $page = $this->get(route('akiba.show', $this->id($this->latest())))->assertOk()->getContent();

        $this->assertStringContainsString('was already processed (Draft)', $page);
        $this->assertStringContainsString('discarded and processed again', $page);
    }

    public function test_things_are_checked_again_at_confirmation_in_case_they_changed_since_the_upload(): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500]]);
        $upload = $this->latest();
        $this->assertSame(0, $upload->problems_count);

        DB::table('sys_staff')->where('id', self::ALICE)->update(['current_status_id' => 3]); // she leaves in the meantime
        $this->post(route('akiba.confirm', $this->id($upload)))->assertSessionHasErrors('file');

        $this->assertSame(1, $upload->fresh()->problems_count);
        $this->assertSame(AkibaUpload::PENDING, $upload->fresh()->status);
    }

    public function test_an_upload_can_be_dropped_while_it_waits_and_not_after_it_is_confirmed(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $waiting = $this->latest();
        $this->post(route('akiba.discard', $this->id($waiting)))->assertRedirect(route('akiba.index'));
        $this->assertSame(AkibaUpload::ABANDONED, $waiting->fresh()->status);

        $this->send($this->goodRows());
        $confirmed = $this->latest();
        $this->post(route('akiba.confirm', $this->id($confirmed)));
        $this->post(route('akiba.discard', $this->id($confirmed)))->assertSessionHasErrors('file');
        $this->assertSame(AkibaUpload::CONFIRMED, $confirmed->fresh()->status);
    }

    // ── the pages, the file and the report ──────────────────────────────

    public function test_the_upload_page_offers_the_months_and_locks_the_approved_one_and_lists_the_history(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $this->post(route('akiba.confirm', $this->id($this->latest())));

        $page = $this->get(route('akiba.index'))->assertOk()->getContent();

        $this->assertStringContainsString('November 2026 (has an upload: a new one replaces it)', $page);
        $this->assertStringContainsString('October 2026 (payroll approved, locked)', $page);
        $this->assertMatchesRegularExpression('/<option value="2"[^>]*disabled/', $page);
        $this->assertStringContainsString('Download the Excel template', $page);
        $this->assertStringContainsString('Hannah HR', $page);
        $this->assertStringContainsString('Current', $page);
    }

    public function test_the_preview_shows_each_row_with_its_result_and_can_be_narrowed_to_the_rows_with_a_problem(): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500], ['C-999', 'NOBODY', 'Loan repayment', 800]]);
        $upload = $this->latest();

        $all = $this->get(route('akiba.show', $this->id($upload)))->assertOk()->getContent();
        $this->assertStringContainsString('Staff number C-999 was not found.', $all);
        $this->assertStringContainsString('<span class="badge bg-success">OK</span>', $all);
        $this->assertStringContainsString('1 row(s) have a problem', $all);
        $this->assertMatchesRegularExpression('/<button type="submit" class="btn btn-primary" disabled>/', $all, 'Confirm is not available');

        $only = $this->get(route('akiba.show', [$this->id($upload), 'show' => 'problems']))->getContent();
        $this->assertStringContainsString('Staff number C-999 was not found.', $only);
        $this->assertStringNotContainsString('ALICE WANJIRU', $only);
    }

    public function test_confirm_is_available_when_every_row_is_fine(): void
    {
        $this->actingAsHr();
        $this->send([['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500]]);

        $page = $this->get(route('akiba.show', $this->id($this->latest())))->assertOk()->getContent();

        $this->assertStringContainsString('Every row is fine', $page);
        $this->assertDoesNotMatchRegularExpression('/<button type="submit" class="btn btn-primary" disabled>/', $page);
        $this->assertStringContainsString('Confirm and apply to November 2026', $page);
    }

    public function test_the_sheet_is_kept_as_uploaded_and_can_be_downloaded(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());

        $response = $this->get(route('akiba.file', $this->id($this->latest())))->assertOk();

        $this->assertStringContainsString('akiba.xlsx', $response->headers->get('content-disposition'));
        $copy = tempnam(sys_get_temp_dir(), 'akibadl') . '.xlsx';
        file_put_contents($copy, $response->streamedContent());
        $this->assertEquals(['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500], IOFactory::load($copy)->getActiveSheet()->toArray()[1]);
    }

    public function test_the_report_for_akiba_lists_the_confirmed_rows_with_a_total_and_says_the_payroll_has_not_taken_them_yet(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $this->get(route('akiba.report', $this->id($upload)))->assertNotFound(); // a pending upload has no report
        $this->post(route('akiba.confirm', $this->id($upload)));

        $response = $this->get(route('akiba.report', $this->id($upload)))->assertOk();

        $this->assertStringContainsString('akiba-deductions-November-2026.xlsx', $response->headers->get('content-disposition'));
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $this->assertSame('Akiba deductions: November 2026', $sheet[0][0]);
        $this->assertSame(['Staff Number', 'Staff Name', 'Type', 'Amount (KES)', 'Payroll'], $sheet[4]);
        $this->assertEquals(['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500, 'Waiting for payroll'], $sheet[5]);
        $this->assertEquals(['', '', 'Total', 5000.5, ''], array_map(fn ($cell) => $cell ?? '', $sheet[8]));
    }

    public function test_after_payroll_is_approved_the_report_says_who_was_deducted_and_who_was_not(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $this->post(route('akiba.confirm', $this->id($upload)));
        DB::table('payroll_runs')->insert(['period_id' => self::NOVEMBER, 'status' => PayrollRun::STATUS_APPROVED, 'created_at' => now(), 'updated_at' => now()]);
        // Payroll took Alice's loan repayment and contribution, and nothing for Bob (no contract line that month, say)
        DB::table('sys_hr_payroll_summary')->insert(['staff_id' => self::ALICE, 'period_id' => self::NOVEMBER, 'loan_deductions' => json_encode(['akiba' => [
            ['type' => 'loan', 'amount' => 2500], ['type' => 'contribution', 'amount' => 1000],
        ]])]);

        $rows = app(AkibaUploads::class)->reportRows($upload->fresh());

        $this->assertSame(['Deducted', 'Deducted', 'Not deducted'], array_column($rows, 'payroll'));
        $this->assertSame(['Loan repayment', 'Contribution', 'Loan repayment'], array_column($rows, 'type'));
    }

    // ── who may do what ─────────────────────────────────────────────────

    public function test_someone_who_can_only_read_sees_the_uploads_and_the_files_but_cannot_upload_confirm_or_drop(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $this->actingWith(['read_akiba_uploads']);

        $this->get(route('akiba.index'))->assertOk();
        $this->get(route('akiba.show', $this->id($upload)))->assertOk();
        $this->get(route('akiba.file', $this->id($upload)))->assertOk();
        $this->get(route('akiba.template'))->assertOk();
        $this->assertStringNotContainsString('Check the file', $this->get(route('akiba.index'))->getContent());
        $this->assertStringNotContainsString('Confirm and apply', $this->get(route('akiba.show', $this->id($upload)))->getContent());

        $this->send($this->goodRows())->assertForbidden();
        $this->post(route('akiba.confirm', $this->id($upload)))->assertForbidden();
        $this->post(route('akiba.discard', $this->id($upload)))->assertForbidden();
        $this->assertSame(AkibaUpload::PENDING, $upload->fresh()->status);
    }

    public function test_without_the_read_permission_nothing_can_be_opened(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $this->actingWith(['create_akiba_uploads']);

        $this->get(route('akiba.index'))->assertForbidden();
        $this->get(route('akiba.show', $this->id($upload)))->assertForbidden();
        $this->get(route('akiba.file', $this->id($upload)))->assertForbidden();
        $this->get(route('akiba.report', $this->id($upload)))->assertForbidden();
        $this->get(route('akiba.template'))->assertForbidden();
    }

    public function test_a_changed_link_is_not_found(): void
    {
        $this->actingAsHr();

        $this->get(route('akiba.show', 'not-a-real-id'))->assertNotFound();
        $this->get(route('akiba.file', 'not-a-real-id'))->assertNotFound();
    }

    // ── the small rules ─────────────────────────────────────────────────

    public static function namePairs(): array
    {
        return [
            'same' => ['ALICE WANJIRU', 'ALICE WANJIRU', true],
            'other order and capitals' => ['wanjiru alice', 'ALICE WANJIRU', true],
            'fewer names' => ['Bob Otieno', 'BOB OTIENO MWANGI', true],
            'more names' => ['Bob Otieno Mwangi Junior', 'BOB OTIENO MWANGI', true],
            'dots and commas' => ['Wanjiru, A. Alice', 'ALICE WANJIRU', true],
            'one name given and in the record' => ['WANJIRU', 'ALICE WANJIRU', true],
            'only one word in common of two' => ['ALICE SMITH', 'ALICE WANJIRU', false],
            'nobody alike' => ['SOMEONE ELSE', 'ALICE WANJIRU', false],
            'blank in the sheet' => ['', 'ALICE WANJIRU', false],
        ];
    }

    #[DataProvider('namePairs')]
    public function test_names_are_matched_loosely_on_their_words(string $sheet, string $record, bool $expected): void
    {
        $this->assertSame($expected, AkibaUploads::namesMatch($sheet, $record));
    }

    public function test_the_hold_back_setting_leaves_out_the_amount_of_a_staff_member_with_no_consent_and_is_off_by_default(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $this->post(route('akiba.confirm', $this->id($this->latest())));

        $this->assertFalse(config('akiba.require_consent'));
        $this->assertEquals(1500.50, app(AkibaDeductions::class)->forStaff(self::BOB, self::NOVEMBER)['loan'], 'flagged only');

        config(['akiba.require_consent' => true]);
        $bob = app(AkibaDeductions::class)->forStaff(self::BOB, self::NOVEMBER);
        $this->assertEquals(0, $bob['loan']);
        $this->assertTrue($bob['held']);
        $this->assertEquals(2500, app(AkibaDeductions::class)->forStaff(self::ALICE, self::NOVEMBER)['loan'], 'Alice has a consent on file');
    }

    public function test_the_migration_adds_the_consent_document_type_and_renames_the_sacco_type_once(): void
    {
        $this->assertSame(1, DB::table('document_types')->where('name', 'Akiba Consent')->count());

        (require database_path('migrations/2026_11_20_100000_create_scheduled_deduction_tables.php'))->up();
        $this->assertTrue(DB::table('sys_hr_deduction_types')->where('name', 'Sacco / Akiba loan')->exists());

        $migration = require database_path('migrations/2026_11_24_100000_create_akiba_upload_tables.php');
        $migration->up();
        $migration->up(); // safe to run twice

        $this->assertFalse(DB::table('sys_hr_deduction_types')->where('name', 'Sacco / Akiba loan')->exists());
        $this->assertSame(1, DB::table('sys_hr_deduction_types')->where('name', 'Sacco loan (not Akiba)')->count());
        $this->assertSame(1, DB::table('document_types')->where('name', 'Akiba Consent')->count());
    }

    // ── attaching the consent from the preview ──────────────────────────

    private function consentFile(string $name = 'consent.pdf', string $body = 'signed consent'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $body);
    }

    private function consentType(): int
    {
        return (int) DB::table('document_types')->where('name', 'Akiba Consent')->value('id');
    }

    private function consentsOf(int $staffId)
    {
        return DB::table('employee_documents')->where('employee_id', $staffId)->where('document_type_id', $this->consentType())->get();
    }

    private function rowOf(AkibaUpload $upload, int $staffId): AkibaUploadRow
    {
        return $upload->rows()->where('staff_id', $staffId)->firstOrFail();
    }

    private function attach(string $encryptedId, int $rowId, ?UploadedFile $file = null, array $extra = [])
    {
        return $this->post(route('akiba.consent', $encryptedId), $extra + ['row_id' => $rowId, 'documents' => ['akiba' => $file ?? $this->consentFile()]]);
    }

    public function test_the_preview_offers_attach_consent_only_beside_rows_for_staff_who_have_none(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $id = $this->id($upload);

        $html = $this->get(route('akiba.show', $id))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-bs-target="#akibaConsentModal"'), 'Bob has none, Alice has one');
        $this->assertStringContainsString('data-staff="BOB OTIENO MWANGI"', $html);
        $this->assertStringContainsString('data-row-id="' . $this->rowOf($upload, self::BOB)->id . '"', $html);
        $this->assertStringContainsString('action="' . route('akiba.consent', $id) . '"', $html);
        $this->assertStringContainsString('name="documents[akiba]"', $html);
        $this->assertStringContainsString('Use <strong>Attach consent</strong> beside a row below', $html);
    }

    public function test_attaching_saves_the_consent_with_the_staff_documents_and_clears_the_flag_on_every_row_of_that_person(): void
    {
        $this->actingAsHr();
        $this->send([
            ['C-002', 'BOB OTIENO MWANGI', 'Loan repayment', 1500],
            ['C-002', 'BOB OTIENO MWANGI', 'Contribution', 500],
            ['C-001', 'ALICE WANJIRU', 'Loan repayment', 2500],
        ]);
        $upload = $this->latest();
        $this->assertSame(2, $upload->warnings_count);
        $id = $this->id($upload);

        $response = $this->attach($id, $this->rowOf($upload, self::BOB)->id, $this->consentFile('bob-consent.pdf'));

        $response->assertRedirect(route('akiba.show', $id));
        $this->assertStringContainsString('attached to BOB OTIENO MWANGI', session('success'));
        $documents = $this->consentsOf(self::BOB);
        $this->assertCount(1, $documents);
        $this->assertSame('Akiba Consent', $documents[0]->title);
        $this->assertSame('bob-consent.pdf', $documents[0]->file_name);
        $this->assertSame(self::ME, (int) $documents[0]->uploaded_by);
        $this->assertStringStartsWith('employee_documents/' . self::BOB . '/', $documents[0]->file_path);
        Storage::disk('local')->assertExists($documents[0]->file_path);
        foreach ($upload->rows()->where('staff_id', self::BOB)->get() as $row) {
            $this->assertTrue($row->has_consent);
            $this->assertEmpty($row->warnings, 'the note about the missing consent is gone');
        }
        $this->assertSame(0, $upload->fresh()->warnings_count);
        $this->assertTrue(app(AkibaDeductions::class)->hasConsent(self::BOB));
        $this->assertStringNotContainsString('data-bs-target="#akibaConsentModal"', $this->get(route('akiba.show', $id))->getContent());
    }

    public function test_attaching_changes_nothing_else_about_the_upload(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $before = $upload->only(['status', 'rows_count', 'staff_count', 'total_amount', 'loan_total', 'contribution_total', 'problems_count']);

        $this->attach($this->id($upload), $this->rowOf($upload, self::BOB)->id);

        $this->assertSame($before, $upload->fresh()->only(array_keys($before)));
        $this->assertSame(['2500.00', '1000.00', '1500.50'], $upload->rows()->pluck('amount')->all());
        $this->assertSame(AkibaUpload::PENDING, $upload->fresh()->status);
    }

    public function test_a_person_who_already_has_a_consent_is_not_given_a_second_and_the_page_catches_up(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        // The consent was attached on the Edit Staff page after the sheet was read, so the preview still says there is none
        DB::table('employee_documents')->insert(['employee_id' => self::BOB, 'document_type_id' => $this->consentType(), 'file_path' => 'bob-on-edit-page.pdf']);
        $this->assertFalse($this->rowOf($upload, self::BOB)->has_consent);

        $this->attach($this->id($upload), $this->rowOf($upload, self::BOB)->id)->assertRedirect();

        $this->assertStringContainsString('already had an Akiba consent', session('success'));
        $this->assertCount(1, $this->consentsOf(self::BOB), 'nothing was added');
        $this->assertTrue($this->rowOf($upload, self::BOB)->has_consent);
        $this->assertSame(0, $upload->fresh()->warnings_count);
    }

    public function test_a_file_that_is_missing_the_wrong_kind_or_too_big_is_refused_and_nothing_is_saved(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $row = $this->rowOf($upload, self::BOB)->id;
        $id = $this->id($upload);

        $this->post(route('akiba.consent', $id), ['row_id' => $row])->assertSessionHasErrors('documents');
        $this->attach($id, $row, UploadedFile::fake()->create('consent.exe', 10, 'application/x-msdownload'))->assertSessionHasErrors('documents.akiba');
        $this->attach($id, $row, UploadedFile::fake()->create('consent.txt', 10, 'text/plain'))->assertSessionHasErrors('documents.akiba');
        $this->attach($id, $row, UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'))->assertSessionHasErrors('documents.akiba');

        $this->assertCount(0, $this->consentsOf(self::BOB));
        $this->assertFalse($this->rowOf($upload, self::BOB)->has_consent);
        $this->assertSame([], Storage::disk('local')->files('employee_documents/' . self::BOB));
    }

    public function test_a_pdf_png_or_jpg_is_accepted(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();

        foreach ([['scan.png', 'image/png'], ['scan.jpg', 'image/jpeg'], ['scan.jpeg', 'image/jpeg']] as [$name, $mime]) {
            DB::table('employee_documents')->where('employee_id', self::BOB)->delete();
            $this->attach($this->id($upload), $this->rowOf($upload, self::BOB)->id, UploadedFile::fake()->create($name, 10, $mime))->assertSessionHasNoErrors();
            $this->assertCount(1, $this->consentsOf(self::BOB), $name);
        }
    }

    public function test_the_same_file_already_saved_for_someone_else_is_refused_like_on_the_documents_tab(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        Storage::disk('local')->put('consent.pdf', "%PDF-1.4\nalice's consent"); // Alice's, already on file
        $same = UploadedFile::fake()->createWithContent('copy-of-alices.pdf', "%PDF-1.4\nalice's consent");

        $response = $this->attach($this->id($upload), $this->rowOf($upload, self::BOB)->id, $same);

        $response->assertSessionHasErrors('documents.akiba');
        $this->assertStringContainsString('already saved for another employee', session('errors')->first('documents.akiba'));
        $this->assertCount(0, $this->consentsOf(self::BOB));
    }

    public function test_a_row_that_is_not_matched_to_a_staff_record_cannot_take_a_consent(): void
    {
        $this->actingAsHr();
        $this->send([['C-999', 'NOBODY KNOWN', 'Loan repayment', 100], ['C-002', 'BOB OTIENO MWANGI', 'Loan repayment', 100]]);
        $upload = $this->latest();
        $unmatched = $upload->rows()->whereNull('staff_id')->firstOrFail();

        $this->attach($this->id($upload), $unmatched->id)->assertSessionHasErrors('documents.akiba');

        $this->assertStringContainsString('not matched to a staff record', session('errors')->first('documents.akiba'));
        $this->assertSame(0, DB::table('employee_documents')->where('document_type_id', $this->consentType())->where('employee_id', '!=', self::ALICE)->count());
        $this->assertStringNotContainsString('data-row-id="' . $unmatched->id . '"', $this->get(route('akiba.show', $this->id($upload)))->getContent(), 'no button on that row');
    }

    public function test_a_row_from_another_upload_is_not_accepted(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $first = $this->latest();
        DB::table('sys_hr_payroll_periods')->insert(['id' => 3, 'start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
        $this->send($this->goodRows(), 3);
        $second = $this->latest();
        $this->assertNotSame($first->id, $second->id);

        $this->attach($this->id($first), $this->rowOf($second, self::BOB)->id)->assertSessionHasErrors('documents.akiba');

        $this->assertCount(0, $this->consentsOf(self::BOB));
        $this->assertFalse($this->rowOf($second, self::BOB)->has_consent);
    }

    public function test_a_dropped_upload_neither_offers_nor_takes_a_consent(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $row = $this->rowOf($upload, self::BOB)->id;
        $id = $this->id($upload);
        $this->post(route('akiba.discard', $id));

        $this->assertStringNotContainsString('data-bs-target="#akibaConsentModal"', $this->get(route('akiba.show', $id))->getContent());
        $this->attach($id, $row)->assertSessionHasErrors('documents.akiba');
        $this->assertStringContainsString('cannot be attached', session('errors')->first('documents.akiba'));
        $this->assertCount(0, $this->consentsOf(self::BOB));
    }

    public function test_a_confirmed_upload_can_take_one_and_the_hold_back_setting_then_lets_the_amount_through(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $this->post(route('akiba.confirm', $this->id($upload)));
        config(['akiba.require_consent' => true]);
        $this->assertTrue(app(AkibaDeductions::class)->forStaff(self::BOB, self::NOVEMBER)['held']);

        $this->assertStringContainsString('data-bs-target="#akibaConsentModal"', $this->get(route('akiba.show', $this->id($upload)))->getContent());
        $this->attach($this->id($upload), $this->rowOf($upload, self::BOB)->id)->assertSessionHasNoErrors();

        $bob = app(AkibaDeductions::class)->forStaff(self::BOB, self::NOVEMBER);
        $this->assertFalse($bob['held']);
        $this->assertEquals(1500.50, $bob['loan']);
        $this->assertSame(AkibaUpload::CONFIRMED, $upload->fresh()->status, 'it is still the current upload');
    }

    public function test_the_page_after_a_refused_file_says_why(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $id = $this->id($upload);

        $html = $this->from(route('akiba.show', $id))->followingRedirects()
            ->post(route('akiba.consent', $id), ['row_id' => $this->rowOf($upload, self::BOB)->id, 'documents' => ['akiba' => UploadedFile::fake()->create('consent.txt', 10, 'text/plain')]])
            ->getContent();

        $this->assertStringContainsString('The consent must be a PDF or an image (PNG or JPG).', $html);
        $this->assertStringContainsString('data-bs-target="#akibaConsentModal"', $html, 'and Bob can still be given one');
    }

    public function test_only_the_hr_roles_with_the_akiba_permission_can_attach_one(): void
    {
        $this->actingAsHr();
        $this->send($this->goodRows());
        $upload = $this->latest();
        $row = $this->rowOf($upload, self::BOB)->id;
        $id = $this->id($upload);

        // The Directors can, like the HR Manager
        DB::table('cb_role_user')->where('user_id', self::ME)->update(['role_id' => 3]);
        $this->attach($id, $row)->assertSessionHasNoErrors();
        $this->assertCount(1, $this->consentsOf(self::BOB));
        DB::table('employee_documents')->where('employee_id', self::BOB)->delete();
        DB::table('sys_hr_akiba_upload_rows')->where('staff_id', self::BOB)->update(['has_consent' => false]);

        // The Accountant can be given the Akiba screens without being able to attach staff documents
        DB::table('cb_role_user')->where('user_id', self::ME)->update(['role_id' => 2]);
        $html = $this->get(route('akiba.show', $id))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-bs-target="#akibaConsentModal"', $html);
        $this->assertStringContainsString("Attach the consent under Documents on the staff member's Edit page.", $html);
        $this->attach($id, $row)->assertForbidden();

        // And someone who may only read cannot, whatever their role
        DB::table('cb_role_user')->where('user_id', self::ME)->update(['role_id' => 1]);
        $this->actingWith(['read_akiba_uploads']);
        $this->assertStringNotContainsString('data-bs-target="#akibaConsentModal"', $this->get(route('akiba.show', $id))->getContent());
        $this->attach($id, $row)->assertForbidden();

        $this->assertCount(0, $this->consentsOf(self::BOB));
    }

    public function test_a_changed_link_on_the_consent_route_is_not_found(): void
    {
        $this->actingAsHr();

        $this->attach('not-a-real-id', 1)->assertNotFound();
    }
}
