<?php

namespace Tests\Feature;

use App\Http\Controllers\UnitsController;
use App\Http\Controllers\ClientsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientUnitPayableTest extends TestCase
{
    private bool $mayEdit = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'unit_payable_test', 'database.connections.unit_payable_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::purge('unit_payable_test');
        $actor = \Mockery::mock();
        $actor->shouldReceive('hasPermission')->with('update_units')->andReturnUsing(fn () => $this->mayEdit);
        $actor->shouldReceive('hasPermission')->with('create_lease_escalations')->andReturn(true);
        Auth::shouldReceive('user')->andReturn($actor);
        Auth::shouldReceive('check')->andReturn(true);
        Auth::shouldReceive('id')->andReturn(99);
        DB::statement('CREATE TABLE sys_pm_properties (id integer primary key, active integer, property_name text, client_id integer)');
        DB::statement('CREATE TABLE sys_pm_units (id integer primary key, property_id integer, unit_type_id integer, rent_amount numeric, description text,
            unit_code text, unit_name text, unit_number text, zone_id integer, occupancy_status_id integer, usage_type_id integer,
            unit_condition_id integer, topology_id integer, category_id integer, vat_able text, initial_water_meter_reading numeric)');
        DB::statement('CREATE TABLE sys_pm_lease_agreements (id integer primary key, unit_id integer, current_status_id integer, lease_status text, date_start text, date_end text, tenant_id integer, ref_number text)');
        DB::statement('CREATE TABLE sys_set_zones (id integer primary key, zone_name text)');
        DB::statement('CREATE TABLE sys_pm_clients (id integer primary key, names text)');
        DB::statement('CREATE TABLE cb_lease_escalations (id integer primary key, unit_id integer, status text)');
        DB::statement('CREATE TABLE sys_pm_movement_requests (id integer primary key, unit_from_id integer, unit_to_id integer, current_status_id integer)');
        DB::statement('CREATE TABLE unit_changes (id integer primary key, unit_id integer, destination_id integer, kind text, state text)');
        DB::statement('CREATE TABLE cb_roles (id integer primary key, is_global integer)');
        DB::statement('CREATE TABLE cb_role_user (role_id integer, user_id integer)');
        DB::statement('CREATE TABLE sys_user_staff_links (user_id integer, staff_id integer)');
        DB::statement('CREATE TABLE cb_audit_logs (id integer primary key, table_name text, record_id integer, operation text, old_data text, new_data text, user_id integer, created_at text, updated_at text)');
        DB::insert("INSERT INTO sys_pm_properties (id, active, property_name, client_id) VALUES (1, 1, 'Property One', 10)");
        DB::insert("INSERT INTO sys_pm_units (id, property_id, unit_type_id, rent_amount, description, unit_code, unit_number) VALUES (1, 1, 1, 26500, 'Unchanged description', 'P1-1', '1')");
        DB::insert('INSERT INTO cb_roles VALUES (1, 1)');
        DB::insert('INSERT INTO cb_role_user VALUES (1, 99)');
    }

    private function updatePayable(array $extra = [])
    {
        $request = Request::create('/property/units/1', 'PUT', array_replace([
            'payable_only' => 1, 'rent_amount' => '28000.50', 'original_rent_amount' => '26500.00',
        ], $extra));
        return app(UnitsController::class)->update($request, Crypt::encrypt(1));
    }

    public function test_onboarding_payable_edit_updates_only_rent_and_records_audit(): void
    {
        $response = $this->updatePayable(['description' => 'Do not overwrite', 'property_id' => 987]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('28,000.50', $response->getData(true)['rent_amount']);
        $unit = DB::table('sys_pm_units')->first();
        $this->assertEquals(28000.50, $unit->rent_amount);
        $this->assertEquals(1, $unit->property_id);
        $this->assertSame('Unchanged description', $unit->description);
        $audit = DB::table('cb_audit_logs')->sole();
        $this->assertEquals(99, $audit->user_id);
        $this->assertEquals(26500, json_decode($audit->old_data, true)['rent_amount']);
        $this->assertEquals(28000.50, json_decode($audit->new_data, true)['rent_amount']);
    }

    public static function protectedLeases(): array
    {
        return ['pending' => [1, 'Active'], 'approved' => [5, 'Active'], 'vacating' => [5, 'Vacating']];
    }

    #[DataProvider('protectedLeases')]
    public function test_current_or_vacating_lease_cannot_be_changed_directly(int $status, string $leaseStatus): void
    {
        DB::table('sys_pm_lease_agreements')->insert(['id' => 1, 'unit_id' => 1, 'current_status_id' => $status, 'lease_status' => $leaseStatus]);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        $this->assertEquals(26500, DB::table('sys_pm_units')->value('rent_amount'));
        $this->assertSame(0, DB::table('cb_audit_logs')->count());
    }

    public function test_vacated_unit_with_only_a_terminated_lease_can_be_edited(): void
    {
        DB::table('sys_pm_lease_agreements')->insert(['id' => 1, 'unit_id' => 1, 'current_status_id' => 28, 'lease_status' => 'Terminated']);
        $this->assertSame(200, $this->updatePayable()->getStatusCode());
    }

    public function test_reserved_unit_and_open_rent_review_are_protected(): void
    {
        DB::table('sys_pm_units')->update(['unit_type_id' => 2]);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        DB::table('sys_pm_units')->update(['unit_type_id' => 3]);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        DB::table('sys_pm_units')->update(['unit_type_id' => 1]);
        DB::table('unit_changes')->insert(['unit_id' => 1, 'kind' => 'rent', 'state' => 'scheduled']);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        DB::table('unit_changes')->delete();
        DB::table('cb_lease_escalations')->insert(['unit_id' => 1, 'status' => 'approved_pending_effective']);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        DB::table('cb_lease_escalations')->delete();
        DB::table('sys_pm_movement_requests')->insert(['unit_to_id' => 1, 'current_status_id' => 1]);
        $this->assertSame(422, $this->updatePayable()->getStatusCode());
        $this->assertEquals(26500, DB::table('sys_pm_units')->value('rent_amount'));
    }

    public function test_stale_or_invalid_payable_and_unauthorised_staff_are_rejected(): void
    {
        $this->assertSame(409, $this->updatePayable(['original_rent_amount' => 1])->getStatusCode());
        $this->assertSame(422, $this->updatePayable(['rent_amount' => -1])->getStatusCode());
        $this->assertSame(422, $this->updatePayable(['rent_amount' => '100.001'])->getStatusCode());
        $this->mayEdit = false;
        $this->assertSame(403, $this->updatePayable()->getStatusCode());
        $this->mayEdit = true;
        DB::table('cb_role_user')->delete();
        $this->assertSame(403, $this->updatePayable()->getStatusCode());
        $this->assertEquals(26500, DB::table('sys_pm_units')->value('rent_amount'));
    }

    public function test_client_unit_listing_offers_the_correct_action_for_each_occupancy(): void
    {
        $listing = fn () => app(ClientsController::class)->getUnits(Request::create('/property/units', 'GET', ['client_id' => 10]))->getData(true)['data'][0];
        $unit = $listing();
        $this->assertSame('edit', $unit['payable_action']);
        $this->assertTrue($unit['can_edit']);
        $this->assertSame('26,500.00', $unit['rent_amount']);
        $this->assertSame('Vacant', $unit['occupancy_status']);
        DB::table('sys_pm_lease_agreements')->insert(['id' => 1, 'unit_id' => 1, 'current_status_id' => 5, 'lease_status' => 'Active']);
        $unit = $listing();
        $this->assertSame('rent_review', $unit['payable_action']);
        $this->assertTrue($unit['can_review_rent']);
        DB::table('sys_pm_lease_agreements')->update(['lease_status' => 'Vacating']);
        $this->assertSame('vacating', $listing()['payable_action']);
        DB::table('sys_pm_lease_agreements')->update(['lease_status' => 'Terminated', 'current_status_id' => 28]);
        DB::table('sys_pm_units')->update(['unit_type_id' => 3]);
        $unit = $listing();
        $this->assertSame('reserved', $unit['payable_action']);
        $this->assertSame('Caretaker', $unit['occupancy_status']);
    }
}
