<?php

namespace Tests\Feature;

use App\Http\Controllers\TenantExitController;
use App\Http\Middleware\EnsureTenantExitAccess;
use App\Models\User;
use App\Services\TenantExitReviewService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tenant Exit: only the landing page is a menu entry, so every /tenant-exit/... address must apply that page's grant
 * itself (the downloads and look-ups have no check of their own); deposit-as-rent cannot change once the exit is
 * closed or a settlement is waiting.
 */
class TenantExitAccessTest extends TestCase
{
    private const WITH_GRANT = 10;
    private const WITHOUT_GRANT = 11;

    protected function setUp(): void
    {
        parent::setUp();

        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables

        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id();
            $t->string('sub_module_name')->nullable();
            $t->string('sub_module_url')->nullable();
            $t->integer('module_id')->nullable();
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->id();
            $t->integer('role_id');
            $t->integer('sub_module_id');
        });
        Schema::create('cb_role_user', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('user_id');
            $t->string('user_type')->nullable();
        });

        DB::table('cb_sub_modules')->insert(['id' => 1, 'sub_module_name' => 'Tenant Exit', 'sub_module_url' => '/tenant-exit', 'module_id' => 9]);
        DB::table('cb_sub_module_permissions')->insert(['role_id' => self::WITH_GRANT, 'sub_module_id' => 1]);
        DB::table('cb_role_user')->insert([['role_id' => self::WITH_GRANT, 'user_id' => 1], ['role_id' => self::WITHOUT_GRANT, 'user_id' => 2]]);
    }

    private function userWithId(int $id, bool $blocked = false): User
    {
        return (new User())->forceFill(['id' => $id, 'block' => $blocked ? 1 : 0]);
    }

    private function passThrough(User $user, bool $json): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/tenant-exit/pdf/statement/1', 'GET', [], [], [], $json ? ['HTTP_ACCEPT' => 'application/json'] : []);
        $request->setUserResolver(fn () => $user);

        return (new EnsureTenantExitAccess())->handle($request, fn () => response('reached'));
    }

    // ── the grant, applied to every /tenant-exit address ─────────────────

    public function test_every_tenant_exit_route_carries_the_access_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'tenant-exit'));

        $this->assertGreaterThan(20, $routes->count());
        foreach ($routes as $route) {
            $this->assertContains(EnsureTenantExitAccess::class, $route->gatherMiddleware(), $route->methods()[0] . ' ' . $route->uri() . ' is open to every signed-in user');
        }
    }

    public function test_a_role_with_the_page_grant_gets_through(): void
    {
        $response = $this->passThrough($this->userWithId(1), true);

        $this->assertSame('reached', $response->getContent());
    }

    public function test_a_role_without_the_grant_gets_a_403_on_ajax_calls(): void
    {
        $response = $this->passThrough($this->userWithId(2), true);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getContent(), true)['success']);
    }

    public function test_a_role_without_the_grant_is_sent_to_the_dashboard_on_page_loads_and_downloads(): void
    {
        $response = $this->passThrough($this->userWithId(2), false);

        $this->assertTrue($response->isRedirect());
        $this->assertStringEndsWith('/dashboard', $response->headers->get('Location'));
    }

    public function test_a_user_with_no_role_or_a_blocked_account_is_refused_even_on_a_granted_role(): void
    {
        $this->assertSame(403, $this->passThrough($this->userWithId(99), true)->getStatusCode());
        $this->assertSame(403, $this->passThrough($this->userWithId(1, true), true)->getStatusCode());
    }

    // ── deposit-as-rent ──────────────────────────────────────────────────

    private function exitTables(): void
    {
        Schema::create('cb_tenant_exits', function (Blueprint $t) {
            $t->id();
            $t->integer('tenant_id');
            $t->integer('property_id')->nullable();
            $t->integer('unit_id')->nullable();
            $t->string('vacate_type')->nullable();
            $t->integer('current_status_id')->default(1);
            $t->integer('updated_by')->nullable();
            $t->boolean('deposit_as_rent')->default(false);
            $t->boolean('deposit_as_rent_approved')->default(false);
            $t->integer('deposit_as_rent_approved_by')->nullable();
            $t->decimal('deposit_as_rent_amount', 12, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('cb_tenant_exit_settlements', function (Blueprint $t) {
            $t->id();
            $t->integer('exit_id');
            $t->integer('current_status_id')->default(1);
            $t->timestamps();
        });
        Schema::create('cb_deposit_applications', function (Blueprint $t) {
            $t->id();
            $t->integer('exit_id');
            $t->string('type');
            $t->integer('tenant_id')->nullable();
            $t->decimal('amount', 12, 2)->nullable();
            $t->boolean('approved_by_landlord')->default(false);
            $t->integer('approved_by_agent')->nullable();
            $t->string('notes')->nullable();
            $t->timestamps();
        });

        DB::table('cb_tenant_exits')->insert(['id' => 1, 'tenant_id' => 100, 'property_id' => 5, 'unit_id' => 1, 'vacate_type' => 'With Notice',
            'current_status_id' => 1, 'deposit_as_rent' => true, 'deposit_as_rent_amount' => 5000]);

        // Who may edit the preparation is decided by the review service and tested with it; here the caller is allowed.
        $this->mock(TenantExitReviewService::class, fn ($mock) => $mock->shouldReceive('canEditPreparation')->andReturn(true));
    }

    private function removeDepositAsRent(): array
    {
        $request = Request::create('/x', 'POST', ['exit_id' => 1, 'deposit_as_rent' => false]);
        $request->setUserResolver(fn () => $this->userWithId(1));

        return app(TenantExitController::class)->saveDepositAsRent($request)->getData(true);
    }

    public function test_deposit_as_rent_cannot_change_while_a_settlement_is_pending(): void
    {
        $this->exitTables();
        DB::table('cb_tenant_exit_settlements')->insert(['exit_id' => 1, 'current_status_id' => 1]);

        $result = $this->removeDepositAsRent();

        $this->assertFalse($result['success']);
        $this->assertSame(1, (int) DB::table('cb_tenant_exits')->where('id', 1)->value('deposit_as_rent'));
        $this->assertSame(5000.0, (float) DB::table('cb_tenant_exits')->where('id', 1)->value('deposit_as_rent_amount'));
    }

    public function test_deposit_as_rent_cannot_change_once_a_settlement_is_approved_or_the_exit_is_finalised(): void
    {
        $this->exitTables();
        DB::table('cb_tenant_exit_settlements')->insert(['exit_id' => 1, 'current_status_id' => 5]);
        $approved = $this->removeDepositAsRent();
        DB::table('cb_tenant_exit_settlements')->delete();
        DB::table('cb_tenant_exits')->where('id', 1)->update(['current_status_id' => 2]);
        $finalised = $this->removeDepositAsRent();

        $this->assertFalse($approved['success']);
        $this->assertFalse($finalised['success']);
        $this->assertSame(1, (int) DB::table('cb_tenant_exits')->where('id', 1)->value('deposit_as_rent'));
    }

    public function test_deposit_as_rent_can_still_be_removed_after_a_rejected_settlement(): void
    {
        $this->exitTables();
        DB::table('cb_tenant_exit_settlements')->insert(['exit_id' => 1, 'current_status_id' => 6]); // rejected

        $result = $this->removeDepositAsRent();

        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(0, (int) DB::table('cb_tenant_exits')->where('id', 1)->value('deposit_as_rent'));
    }
}
