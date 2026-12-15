<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\Staff;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The pages that show or change pay, bank details, contracts and severance pay ask for their own permission. The menu settings only
 * protect pages listed in the menu, so before this any signed-in account could open them by typing the address.
 *
 * The guards are run on their own, exactly as the router builds them for each address, so no page has to be loaded to prove one is
 * refused or let through.
 */
class HrPageAccessTest extends TestCase
{
    use RendersPagesWithPlainLayout;

    /** Routes in these controllers that are deliberately not guarded by a permission, and why. A new route has to be added to a group below, or guarded. */
    private const OPEN_ON_PURPOSE = [
        // Leave, attendance, headcount, overtime and discipline reports: not about pay
        'HrReportsController@attendance', 'HrReportsController@getAttendance', 'HrReportsController@exportAttendance',
        'HrReportsController@headcount', 'HrReportsController@getHeadcount',
        'HrReportsController@leaveAdjustments', 'HrReportsController@getLeaveAdjustments', 'HrReportsController@exportLeaveAdjustments',
        'HrReportsController@leaveCalendar', 'HrReportsController@getLeaveCalendar',
        'HrReportsController@leaveSummary', 'HrReportsController@getLeaveSummary', 'HrReportsController@exportLeaveSummary',
        'HrReportsController@overtime', 'HrReportsController@getOvertime', 'HrReportsController@exportOvertime',
        'HrReportsController@disciplineAudit', 'HrReportsController@getDisciplineAudit', 'HrReportsController@exportDisciplineAudit',
        'HrReportsController@disciplineSummary', 'HrReportsController@getDisciplineSummary', 'HrReportsController@exportDisciplineSummary',
        // Attendance, the discipline pieces and communication: not pay
        'StaffController@attendanceIndex', 'StaffController@attendanceList', 'StaffController@attendanceUpload', 'StaffController@attendanceUploadResult',
        'StaffController@attendanceSampleDownload', 'StaffController@attendanceExport',
        'StaffController@incidentsStore', 'StaffController@actionTakenStore', 'StaffController@disciplineIncidentsList',
        'StaffController@disciplineActionsTakenList', 'StaffController@disciplineDocumentDelete',
        'StaffController@communicationIndex', 'StaffController@communicationSend',
        // They check the permission themselves, inside the method
        'StaffController@store', 'StaffController@updateStatus', 'StaffController@convertToUser', 'StaffController@signature',
        'StaffController@bulkEditContractsIndex', 'StaffController@bulkUpdateContracts', 'StaffController@bulkUpdateContractElements',
        // Open because they show no pay: the staff list (a menu page; ID numbers are masked), the add staff form and its helpers, the NSSF tiers
        'StaffController@index', 'StaffController@create', 'StaffController@getStaffNumber', 'StaffController@suggestEmail',
        'StaffController@getZoneAreas', 'StaffController@elementBreakdown',
        // The route points at a method that does not exist, so it can do nothing
        'StaffController@contractDelete',
    ];

    protected function setUp(): void
    {
        parent::setUp();
    }

    /* ---------------------------------------------------------------- helpers */

    private function person(array $permissions, ?int $ownStaffId = null): User
    {
        $user = Mockery::mock(User::class)->makePartial();
        $has = fn ($permission) => in_array($permission, $permissions, true);
        $user->shouldReceive('isAbleTo')->andReturnUsing($has);
        $user->shouldReceive('hasPermission')->andReturnUsing($has); // the @permission tags in a page ask this way
        $user->shouldReceive('linkedStaff')->andReturn($ownStaffId ? (new Staff)->forceFill(['id' => $ownStaffId]) : null);
        $user->forceFill(['id' => 7]);

        return $user;
    }

    /** The result of running a request through the guards the router builds for its address: passed, redirected to a page, or a status code. */
    private function outcome(string $method, string $uri, ?User $user, bool $ajax = false): string
    {
        $router = app('router');
        $request = Request::create($uri, $method, [], [], [], $ajax ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        $route = $router->getRoutes()->match($request);
        $route->setContainer(app());
        $route->setRouter($router);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);

        $guards = array_values(array_filter($router->gatherRouteMiddleware($route), fn ($middleware) => $middleware instanceof Closure));
        $this->assertNotEmpty($guards, "{$method} {$uri} has no permission guard");

        try {
            $response = (new Pipeline(app()))->send($request)->through($guards)->then(fn () => new Response('passed'));
        } catch (HttpException $e) {
            return (string) $e->getStatusCode();
        }

        return $response->getContent() === 'passed' ? 'passed' : ($response->isRedirect() ? 'redirected to ' . parse_url($response->headers->get('Location'), PHP_URL_PATH) : 'other');
    }

    /** @return array<int, array{0: string, 1: string, 2: string[]}> method, address, the permissions of which any one is enough */
    private function guardedRoutes(): array
    {
        $enc = Crypt::encrypt(5);
        $routes = [];
        $report = function (string $name, string $permission) use (&$routes) {
            $routes[] = ['GET', "/reports/hr/{$name}", [$permission]];
            $routes[] = ['POST', "/ajax/reports/hr/{$name}", [$permission]];
            $routes[] = ['POST', "/reports/hr/{$name}/export", [$permission]];
        };
        foreach (['payroll-register', 'payroll-summary', 'helb-schedule', 'loan-schedule', 'payroll-elements', 'bank-accounts', 'payroll-periods'] as $name) {
            $report($name, 'read_payroll_processing');
        }
        $routes[] = ['GET', '/statutory/deductions', ['read_payroll_processing']];
        $routes[] = ['POST', '/ajax/statutory-deductions/data', ['read_payroll_processing']];
        $routes[] = ['POST', '/statutory-deductions/download', ['read_payroll_processing']];
        $report('staff-directory', 'read_staff');
        $report('contracts', 'read_contracts');
        $report('terminations', 'read_employee_terminations');

        return array_merge($routes, [
            // Staff records
            ['GET', '/hr/employees/export', ['read_staff']],
            ['GET', "/hr/employees/{$enc}/edit", ['update_staff']],
            ['PUT', '/hr/employees/5', ['update_staff']],
            ['DELETE', "/hr/employees/{$enc}", ['delete_staff']],
            // Contracts
            ['GET', '/hr/contracts', ['read_contracts']],
            ['GET', '/ajax/hr/contracts/list', ['read_contracts']],
            ['GET', '/hr/contracts/create', ['create_contracts']],
            ['POST', '/hr/contracts/store', ['create_contracts']],
            ['GET', "/hr/contracts/{$enc}/edit", ['update_contracts']],
            ['PUT', '/hr/contracts/5', ['update_contracts']],
            ['POST', '/ajax/hr/contracts/5', ['update_contracts']],
            // Terminations
            ['GET', '/hr/employee/termination', ['read_employee_terminations']],
            ['GET', '/ajax/hr/employee/termination/list', ['read_employee_terminations']],
            ['GET', "/hr/employees/termination/{$enc}", ['read_employee_terminations']],
            ['GET', '/hr/employee/termination/create', ['create_employee_terminations']],
            ['POST', '/hr/employee/termination', ['create_employee_terminations']],
            ['GET', '/hr/employee/termination/edit/5', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5', ['update_employee_terminations']],
            ['DELETE', '/ajax/hr/employee/termination/document/5/delete', ['update_employee_terminations']],
            ['GET', '/ajax/hr/employee/termination/contracts/list/5', ['create_employee_terminations', 'update_employee_terminations']],
            // The steps of a staff exit and its Certificate of Service
            ['POST', '/hr/employee/termination/5/clearance', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/interview', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/interview/skip', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/complete', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/cancel', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/reopen', ['update_employee_terminations']],
            ['POST', '/hr/employee/termination/5/remove', ['update_employee_terminations']],
            // The Final Dues page: anyone who may see it, HR who prepare and send, and those who approve and record the payment
            ['GET', '/payroll/final-dues', ['read_final_dues']],
            ['GET', '/payroll/final-dues/some-token', ['read_final_dues']],
            ['POST', '/payroll/final-dues/prepare/5', ['update_employee_terminations']],
            ['POST', '/payroll/final-dues/some-token/save', ['update_employee_terminations']],
            ['POST', '/payroll/final-dues/some-token/recalculate', ['update_employee_terminations']],
            ['POST', '/payroll/final-dues/some-token/submit', ['update_employee_terminations']],
            ['POST', '/payroll/final-dues/some-token/reopen', ['update_employee_terminations']],
            ['POST', '/payroll/final-dues/some-token/approve', ['approve_final_dues']],
            ['POST', '/payroll/final-dues/some-token/send-back', ['approve_final_dues']],
            ['POST', '/payroll/final-dues/some-token/settle', ['approve_final_dues']],
            ['GET', '/hr/employee/termination/5/certificate', ['read_employee_terminations']],
        ]);
    }

    /* -------------------------------------------------------------------- tests */

    public function test_every_guarded_address_opens_with_its_permission_and_not_without_it(): void
    {
        $routes = $this->guardedRoutes();
        $this->assertGreaterThan(50, count($routes));

        foreach ($routes as [$method, $uri, $permissions]) {
            $ajax = str_contains($uri, '/ajax/');
            $refused = $ajax ? '403' : 'redirected to /dashboard';

            foreach ($permissions as $permission) {
                $this->assertSame('passed', $this->outcome($method, $uri, $this->person([$permission]), $ajax), "{$method} {$uri} should open with {$permission}");
            }
            $this->assertSame($refused, $this->outcome($method, $uri, $this->person([]), $ajax), "{$method} {$uri} should refuse someone with no permission");
            // Holding other pay permissions is no help: a payroll person does not get contracts, an HR person does not get the payroll reports
            $others = array_values(array_diff(
                ['read_payroll_processing', 'read_staff', 'read_contracts', 'update_contracts', 'read_all_payslips', 'read_employee_terminations', 'read_final_dues', 'approve_final_dues', 'update_employee_terminations'],
                $permissions
            ));
            $this->assertSame($refused, $this->outcome($method, $uri, $this->person($others), $ajax), "{$method} {$uri} should refuse someone holding only " . implode(', ', $others));
        }
    }

    public function test_someone_who_is_not_signed_in_is_refused_too(): void
    {
        $this->assertSame('redirected to /dashboard', $this->outcome('GET', '/reports/hr/payroll-register', null));
        $this->assertSame('403', $this->outcome('POST', '/ajax/reports/hr/payroll-register', null, true));
    }

    public function test_a_person_who_is_refused_is_told_why_and_a_table_loading_its_rows_gets_a_403(): void
    {
        $this->assertSame('redirected to /dashboard', $this->outcome('GET', '/reports/hr/contracts', $this->person([])));
        $this->assertSame('You do not have permission to open that page.', app('session.store')->get('error'));

        $this->assertSame('403', $this->outcome('GET', '/ajax/hr/contracts/list', $this->person([]), true));
    }

    public function test_a_staff_member_can_always_open_their_own_profile_and_no_one_elses_without_the_permission(): void
    {
        $own = '/hr/employees/' . Crypt::encrypt(5);
        $other = '/hr/employees/' . Crypt::encrypt(6);

        $this->assertSame('passed', $this->outcome('GET', $own, $this->person([], 5)), 'their own');
        $this->assertSame('redirected to /dashboard', $this->outcome('GET', $other, $this->person([], 5)), "someone else's");
        $this->assertSame('redirected to /dashboard', $this->outcome('GET', $own, $this->person([])), 'a login with no staff record');
        $this->assertSame('redirected to /dashboard', $this->outcome('GET', '/hr/employees/not-a-real-link', $this->person([], 5)), 'a link that is not ours');
        $this->assertSame('passed', $this->outcome('GET', $other, $this->person(['read_staff'], 5)), 'with the permission');
    }

    public function test_opening_your_own_profile_does_not_open_the_edit_form_or_the_deletion(): void
    {
        $enc = Crypt::encrypt(5);

        $this->assertSame('redirected to /dashboard', $this->outcome('GET', "/hr/employees/{$enc}/edit", $this->person([], 5)));
        $this->assertSame('redirected to /dashboard', $this->outcome('PUT', '/hr/employees/5', $this->person([], 5)));
        $this->assertSame('redirected to /dashboard', $this->outcome('DELETE', "/hr/employees/{$enc}", $this->person([], 5)));
    }

    public function test_every_route_in_these_controllers_is_guarded_or_listed_as_open_on_purpose(): void
    {
        $router = app('router');
        $unlisted = [];
        foreach ($router->getRoutes() as $route) {
            $controller = $route->getAction('controller');
            if (!is_string($controller) || !preg_match('/\\\\(StaffController|HrReportsController|StaffExitsController|FinalDuesController)@(\w+)$/', $controller, $match)) {
                continue;
            }
            $route->setContainer(app());
            $route->setRouter($router);
            $guarded = array_filter($router->gatherRouteMiddleware($route), fn ($middleware) => $middleware instanceof Closure) !== [];
            $name = $match[1] . '@' . $match[2];
            if (!$guarded && !in_array($name, self::OPEN_ON_PURPOSE, true)) {
                $unlisted[] = $name . '  (' . implode('|', $route->methods()) . ' ' . $route->uri() . ')';
            }
        }

        $this->assertSame([], $unlisted, 'These routes ask for no permission. Guard them in the controller\'s middleware(), or add them to OPEN_ON_PURPOSE with the reason.');
    }

    /* ---------------------------------------------------------------- the report hub */

    public function test_the_reports_hub_shows_only_the_hr_reports_the_person_can_open(): void
    {
        $this->usePlainLayout();
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
        $cards = [
            'Payroll Register' => 'read_payroll_processing', 'Payroll Summary' => 'read_payroll_processing', 'Statutory Deductions' => 'read_payroll_processing',
            'HELB Schedule' => 'read_payroll_processing', 'Loan / Advance Schedule' => 'read_payroll_processing', 'Payroll Elements Register' => 'read_payroll_processing',
            'Staff Bank Account Register' => 'read_payroll_processing', 'Payroll Period Status' => 'read_payroll_processing',
            'Staff Directory' => 'read_staff', 'Employee Contracts' => 'read_contracts', 'Separations / Terminations' => 'read_employee_terminations',
        ];
        $page = fn (array $permissions) => $this->actingAs($this->person($permissions))->get('/reports')->assertOk();

        // Nobody with a pay permission sees a pay card; a non-pay report is still there for everyone
        $none = $page([]);
        foreach (array_keys($cards) as $title) {
            $none->assertDontSee('rc-title">' . $title . '<', false);
        }
        $none->assertSee('Headcount');

        // Each permission brings in only its own cards
        foreach (['read_payroll_processing', 'read_staff', 'read_contracts', 'read_employee_terminations'] as $permission) {
            $response = $page([$permission]);
            foreach ($cards as $title => $needs) {
                $needs === $permission
                    ? $response->assertSee('rc-title">' . $title . '<', false)
                    : $response->assertDontSee('rc-title">' . $title . '<', false);
            }
        }
    }
}
