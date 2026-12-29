<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\EmployeeTermination;
use App\Models\ExitDues;
use App\Models\User;
use App\Services\Exits\ExitTypes;
use App\Services\Exits\FinalDues;
use App\Services\Exits\StaffExits;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Concerns\BuildsStaffExitTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The Final Dues pages: the list, the page where HR works the lines and the accountant decides, and the summary on the exit page. Today is 11 Dec 2026.
 */
class FinalDuesHttpTest extends TestCase
{
    use BuildsStaffExitTables;
    use RendersPagesWithPlainLayout;

    private const HR = 1060;

    private const ACCOUNTANT = 1070;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unsetEventDispatcher();
        $this->usePlainLayout(true);
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        $this->buildStaffExitTables(false);
        DB::table('cb_role_user')->insert([['role_id' => 1, 'user_id' => 1060], ['role_id' => 2, 'user_id' => 1070], ['role_id' => 3, 'user_id' => 1080]]);
        Schema::table('cb_role_user', fn (Blueprint $t) => $t->string('user_type')->default(User::class));
        DB::table('cb_permissions')->insert(['id' => 1, 'name' => 'approve_final_dues']);
        DB::table('cb_permission_role')->insert([['permission_id' => 1, 'role_id' => 2], ['permission_id' => 1, 'role_id' => 3]]);
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function person(array $permissions, int $id): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $has = fn ($permission) => in_array($permission, $permissions, true);
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has);
        $user->forceFill(['id' => $id, 'name' => $id === self::HR ? 'HR Person' : 'Accountant Person']);

        return $user;
    }

    /** HR: prepares, changes and sends final dues, and can see them and the exit. */
    private function hr(): User
    {
        return $this->person(['read_final_dues', 'update_employee_terminations', 'read_employee_terminations', 'create_employee_terminations'], self::HR);
    }

    /** The accountant: sees and decides on final dues, and nothing of the exit itself. */
    private function accountant(): User
    {
        return $this->person(['read_final_dues', 'approve_final_dues'], self::ACCOUNTANT);
    }

    private function exit(array $overrides = [], int $staffId = 10): EmployeeTermination
    {
        return app(StaffExits::class)->start(array_merge([
            'staff_id' => $staffId, 'way' => ExitTypes::REDUNDANCY, 'notice_date' => '2026-05-25', 'last_working_day' => '2026-06-15', 'reason' => 'The position was closed',
        ], $overrides), [], self::HR);
    }

    private function dues(array $exitOverrides = []): ExitDues
    {
        return app(FinalDues::class)->prepare($this->exit($exitOverrides), self::HR);
    }

    private function sent(): ExitDues
    {
        return app(FinalDues::class)->submit($this->dues(), self::HR);
    }

    private function page(ExitDues $dues): string
    {
        return route('final-dues.show', $dues->token);
    }

    /** An address with an encrypted part differs each time, so the final dues it opens are checked instead. */
    private function assertGoesToDues(TestResponse $response, ExitDues $dues): TestResponse
    {
        $response->assertRedirect();
        $path = (string) parse_url($response->headers->get('Location'), PHP_URL_PATH);
        $this->assertStringStartsWith('/payroll/final-dues/', $path);
        $token = urldecode(substr($path, strlen('/payroll/final-dues/')));
        $this->assertSame($dues->id, ExitDues::fromToken($token)?->id);

        return $response;
    }

    private function lineId(ExitDues $dues, string $key): int
    {
        return (int) $dues->fresh('lines')->lines->firstWhere('line_key', $key)->id;
    }

    /** What the page posts: every line as it stands, with changes on top. */
    private function posted(ExitDues $dues, array $changes = []): array
    {
        $lines = [];
        foreach ($dues->fresh('lines')->lines as $line) {
            $lines[$line->id] = ['amount' => (string) $line->amount, 'reason' => $line->reason, 'note' => $line->note];
        }
        foreach ($changes as $key => $values) {
            $lines[$this->lineId($dues, $key)] = array_merge($lines[$this->lineId($dues, $key)], $values);
        }

        return ['lines' => $lines];
    }

    /* ------------------------------------------------------------- the list */

    public function test_the_list_shows_each_final_dues_with_where_it_stands_and_can_be_filtered(): void
    {
        $draft = $this->dues();
        app(FinalDues::class)->submit(app(FinalDues::class)->prepare($this->exit([], 11), self::HR), self::HR);

        $html = $this->actingAs($this->accountant())->get(route('final-dues.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Not paid yet (2)', $html);
        $this->assertStringContainsString('With HR (1)', $html);
        $this->assertStringContainsString('With the accountant (1)', $html);
        $this->assertStringContainsString('Person 10', $html);
        $this->assertStringContainsString('Redundancy', $html);
        $this->assertStringContainsString('KES 109,550.00', $html, 'what is payable to Person 10: 9,550 leave + 10,000 notice + 90,000 severance');

        $only = $this->actingAs($this->accountant())->get(route('final-dues.index', ['show' => 'with_accountant']))->assertOk()->getContent();
        $this->assertStringContainsString('Person 11', $only);
        $this->assertStringNotContainsString('Person 10', $only);
        $this->assertStringContainsString('No final dues to show.', $this->actingAs($this->accountant())->get(route('final-dues.index', ['show' => 'paid']))->getContent());
        $this->assertNotNull($draft);
    }

    /* ---------------------------------------------------- from the exit page */

    public function test_the_exit_page_offers_to_prepare_the_final_dues_then_shows_where_they_stand(): void
    {
        $exit = $this->exit();
        $exitPage = route('employee.termination.show', Crypt::encrypt($exit->id));

        $this->actingAs($this->hr())->get($exitPage)->assertOk()
            ->assertSee('id="prepareDues"', false)->assertSee('Prepare the final dues')->assertSee('data-step="final_dues"', false)->assertDontSee('id="finalDuesForm"', false);

        $response = $this->actingAs($this->hr())->post(route('final-dues.prepare', $exit->id));
        $dues = ExitDues::firstOrFail();
        $this->assertGoesToDues($response, $dues)->assertSessionHas('success');

        $html = $this->actingAs($this->hr())->get($exitPage)->assertOk()->getContent();
        $this->assertStringContainsString('id="duesStatusBadge"', $html);
        $this->assertStringContainsString('With HR', $html);
        $this->assertStringContainsString('id="openFinalDues"', $html);
        $this->assertStringContainsString('KES 109,550.00', $html);
        $this->assertStringNotContainsString('id="prepareDues"', $html);
    }

    public function test_preparing_twice_comes_back_with_the_reason(): void
    {
        $exit = $this->exit();
        app(FinalDues::class)->prepare($exit, self::HR);

        $this->actingAs($this->hr())->post(route('final-dues.prepare', $exit->id))->assertSessionHasErrors(['dues' => 'The final dues of this exit are already prepared.']);
        $this->assertSame(1, ExitDues::count());
    }

    /* ------------------------------------------------------ HR's working page */

    public function test_hr_sees_every_line_how_it_was_worked_out_and_can_edit_a_draft(): void
    {
        $dues = $this->dues();

        $html = html_entity_decode($this->actingAs($this->hr())->get($this->page($dues))->assertOk()->getContent(), ENT_QUOTES);

        foreach (['Leave not taken', 'Pay in lieu of notice', 'Severance pay', 'Gratuity/service pay', 'Loans and salary advances still owed', 'Pay for months after they left', 'Company assets not returned'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringContainsString("15 days' pay × 6 full years served", $html);
        $this->assertStringContainsString('Basic KES 30,000.00 ÷ 30', $html);
        $this->assertStringContainsString('id="linesForm"', $html);
        $this->assertStringContainsString('id="sendToAccountant"', $html);
        $this->assertStringContainsString('id="recalculateForm"', $html);
        $this->assertStringContainsString('id="openExit"', $html, 'HR may open the exit');
        $this->assertStringNotContainsString('id="decisionCard"', $html);
    }

    public function test_a_changed_figure_without_a_reason_comes_back_with_the_message_and_with_one_is_saved(): void
    {
        $dues = $this->dues();

        $this->actingAs($this->hr())->post(route('final-dues.save', $dues->token), $this->posted($dues, ['severance' => ['amount' => '60000']]))
            ->assertSessionHasErrors('lines.' . $this->lineId($dues, 'severance') . '.reason');
        $this->assertEquals(90000.0, (float) $dues->fresh('lines')->lines->firstWhere('line_key', 'severance')->amount);

        $this->assertGoesToDues($this->actingAs($this->hr())->post(route('final-dues.save', $dues->token), $this->posted($dues, ['severance' => ['amount' => '60000', 'reason' => 'Agreed with the employee']])), $dues)
            ->assertSessionHas('success');
        $html = $this->actingAs($this->hr())->get($this->page($dues))->getContent();
        $this->assertStringContainsString('>Changed<', $html);
        $this->assertStringContainsString('Agreed with the employee', $html);
        $this->assertStringContainsString('The system worked out KES 90,000.00', $html);
    }

    public function test_saving_and_sending_in_one_step_puts_them_with_the_accountant(): void
    {
        $dues = $this->dues();

        $this->assertGoesToDues($this->actingAs($this->hr())->post(route('final-dues.submit', $dues->token), $this->posted($dues, ['gratuity' => ['amount' => '5000', 'note' => 'Contract gratuity']])), $dues)
            ->assertSessionHas('success');

        $fresh = $dues->fresh('lines');
        $this->assertSame(ExitDues::WITH_ACCOUNTANT, $fresh->status);
        $this->assertEquals(5000.0, (float) $fresh->lines->firstWhere('line_key', 'gratuity')->amount, 'what was typed was saved first');
        $html = $this->actingAs($this->hr())->get($this->page($dues))->getContent();
        $this->assertStringNotContainsString('id="linesForm"', $html, 'locked while with the accountant');
        $this->assertStringContainsString('id="withAccountantNotice"', $html);
        $this->assertStringContainsString('you prepared or sent them', strtolower(html_entity_decode($html)), 'and HR cannot approve their own');
    }

    /* ------------------------------------------------- the accountant's page */

    public function test_the_accountant_decides_and_sees_none_of_the_exit_itself(): void
    {
        $dues = $this->sent();
        $exit = $dues->termination;
        app(StaffExits::class)->recordInterview($exit, ['feedback' => 'CONFIDENTIAL INTERVIEW FEEDBACK', 'would_recommend_rating' => 2], self::HR);
        $exit->update(['reason_details' => 'CONFIDENTIAL EXIT REASON']);

        $html = $this->actingAs($this->accountant())->get($this->page($dues))->assertOk()->getContent();

        $this->assertStringContainsString('id="decisionCard"', $html);
        $this->assertStringContainsString('id="approveForm"', $html);
        $this->assertStringContainsString('id="sendBackForm"', $html);
        $this->assertStringNotContainsString('CONFIDENTIAL', $html);
        $this->assertStringNotContainsString('id="openExit"', $html, 'no link to the exit without permission to read exits');
        $this->assertStringNotContainsString('id="linesForm"', $html);
        $this->assertStringNotContainsString('name="lines[', $html, 'the accountant cannot change a figure');
    }

    public function test_approving_sending_back_and_recording_the_payment_from_the_page(): void
    {
        $dues = $this->sent();

        // Sent back needs the reason, and goes back with it
        $this->actingAs($this->accountant())->post(route('final-dues.send-back', $dues->token), ['reason' => 'no'])->assertSessionHasErrors('reason')->assertSessionHasInput('pane', 'return');
        $this->assertGoesToDues($this->actingAs($this->accountant())->post(route('final-dues.send-back', $dues->token), ['reason' => 'The loan balance is wrong']), $dues);
        $this->assertSame(ExitDues::DRAFT, $dues->fresh()->status);
        $this->assertStringContainsString('The loan balance is wrong', $this->actingAs($this->hr())->get($this->page($dues))->getContent());

        app(FinalDues::class)->submit($dues->fresh('lines'), self::HR);
        $this->assertGoesToDues($this->actingAs($this->accountant())->post(route('final-dues.approve', $dues->token), ['note' => 'Checked']), $dues)->assertSessionHas('success');
        $this->assertSame(ExitDues::APPROVED, $dues->fresh()->status);

        $html = $this->actingAs($this->accountant())->get($this->page($dues))->getContent();
        $this->assertStringContainsString('id="approvedNotice"', $html);
        $this->assertStringContainsString('id="settleForm"', $html);
        $this->assertStringContainsString('Mark as paid', $html);

        $this->actingAs($this->accountant())->post(route('final-dues.settle', $dues->token), ['payment_date' => '2026-12-10', 'payment_reference' => ''])->assertSessionHasErrors('payment_reference');
        $this->assertGoesToDues($this->actingAs($this->accountant())->post(route('final-dues.settle', $dues->token), ['payment_date' => '2026-12-10', 'payment_reference' => 'MPESA123']), $dues)
            ->assertSessionHas('success');
        $paid = $this->actingAs($this->accountant())->get($this->page($dues))->getContent();
        $this->assertStringContainsString('id="paidNotice"', $paid);
        $this->assertStringContainsString('MPESA123', $paid);
        $this->assertStringNotContainsString('id="settleForm"', $paid);
    }

    public function test_when_the_person_owes_the_company_the_page_says_so_and_the_payment_is_a_recovery(): void
    {
        DB::table('sys_hr_leave_requests')->insert(['staff_id' => 10, 'leave_type_id' => 1, 'start_date' => '2026-03-02', 'end_date' => '2026-03-17', 'days' => 12, 'current_status_id' => 5]);
        $dues = app(FinalDues::class)->submit(app(FinalDues::class)->prepare($this->exit(['way' => ExitTypes::RESIGNATION, 'notice_date' => '2026-06-01']), self::HR), self::HR);
        app(FinalDues::class)->approve($dues, User::findOrFail(self::ACCOUNTANT), null);

        $html = $this->actingAs($this->accountant())->get($this->page($dues))->getContent();
        $this->assertStringContainsString('id="duesNet"', $html);
        $this->assertStringContainsString('They owe the company', $html);
        $this->assertStringContainsString('KES 18,450.00', $html);
        $this->assertStringContainsString('Mark as recovered', $html);
    }

    public function test_hr_can_take_back_approved_dues_from_the_page(): void
    {
        $dues = app(FinalDues::class)->approve($this->sent(), User::findOrFail(self::ACCOUNTANT), null);

        $html = $this->actingAs($this->hr())->get($this->page($dues))->getContent();
        $this->assertStringContainsString('id="reopenForm"', $html);

        $this->actingAs($this->hr())->post(route('final-dues.reopen', $dues->token), ['reason' => 'no'])->assertSessionHasErrors('reason')->assertSessionHasInput('pane', 'reopen');
        $this->assertGoesToDues($this->actingAs($this->hr())->post(route('final-dues.reopen', $dues->token), ['reason' => 'The loan balance changed']), $dues);
        $this->assertSame(ExitDues::DRAFT, $dues->fresh()->status);
    }

    public function test_an_address_that_is_not_final_dues_goes_back_to_the_list(): void
    {
        $this->actingAs($this->hr())->get(route('final-dues.show', 'not-a-real-link'))->assertRedirect(route('final-dues.index'))->assertSessionHas('error');
        $this->actingAs($this->hr())->post(route('final-dues.save', 'not-a-real-link'), [])->assertRedirect(route('final-dues.index'));
    }

    public function test_the_page_script_and_views_are_valid(): void
    {
        foreach (['payroll/final-dues/index', 'payroll/final-dues/show', 'staff/employee_termination/show'] as $view) {
            $compiled = app('blade.compiler')->compileString(str_replace("\r", '', file_get_contents(resource_path("views/{$view}.blade.php"))));
            try {
                token_get_all($compiled, TOKEN_PARSE);
            } catch (\ParseError $error) {
                $this->fail("$view does not compile to valid PHP: " . $error->getMessage());
            }
        }
        $this->assertTrue(true);
    }
}
