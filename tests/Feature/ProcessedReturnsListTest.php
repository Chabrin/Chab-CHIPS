<?php

namespace Tests\Feature;

use App\Http\Controllers\ClientReturnsController;
use App\Jobs\ErrorDispatchJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProcessedReturnsListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake([ErrorDispatchJob::class]);
        config(['database.default' => 'processed_returns_test', 'database.connections.processed_returns_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::statement('CREATE TABLE cb_returns_summary (
            id integer primary key, return_code text, return_type text, landlord_code text, property_code text,
            year integer, month integer, transaction_ref text, parent_return_code text, is_merged integer default 0,
            paid_status integer, net_amount numeric, amount_paid numeric, voucher_number text
        )');
        DB::statement('CREATE TABLE sys_pm_properties (id integer, client_id integer, reference_number text, property_name text)');
        DB::statement('CREATE TABLE sys_pm_clients (id integer, reference_number text, names text)');
        DB::statement('CREATE TABLE sys_user_staff_links (user_id integer, staff_id integer)');
        DB::statement('CREATE TABLE sys_pm_zones_assignments (property_id integer, staff_id integer, current_status_id integer)');
        DB::insert("INSERT INTO sys_pm_clients VALUES (1, 'LAN-1', 'Test Landlord')");
        DB::insert("INSERT INTO sys_pm_properties VALUES (1, 1, 'P1', 'First Property'), (2, 1, 'P2', 'Second Property')");
        DB::insert('INSERT INTO sys_user_staff_links VALUES (99, 7)');
        DB::insert('INSERT INTO sys_pm_zones_assignments VALUES (1, 7, 1)');

        DB::insert("INSERT INTO cb_returns_summary VALUES
            (1, 'MASTER-1', 'MASTERRETURN', 'LAN-1', NULL, 2026, 11, 'CHILD-1, CHILD-2', NULL, 0, 1, 275, 250, 'PV1'),
            (2, 'CHILD-1', 'MAINRETURN', 'LAN-1', 'P1', 2026, 11, NULL, 'MASTER-1', 1, 1, 100, 100, 'PV1'),
            (3, 'CHILD-2', 'MAINRETURN', 'LAN-1', 'P2', 2026, 11, NULL, NULL, 0, 1, 200, 200, 'PV1'),
            (4, 'MINI-1', 'MINIRETURN', 'LAN-1', 'P1', 2026, 11, NULL, NULL, 0, 1, 50, 50, 'PV2'),
            (5, 'UNPAID-1', 'MINIRETURN', 'LAN-1', 'P1', 2026, 11, NULL, NULL, 0, 0, 75, 0, NULL),
            (6, 'OTHER-PERIOD', 'MINIRETURN', 'LAN-1', 'P1', 2026, 10, NULL, NULL, 0, 1, 25, 25, 'PV3')");
    }

    public function test_paid_list_nests_components_and_keeps_the_master_payment_amount(): void
    {
        $list = $this->processedList(true);
        $this->assertSame(2, $list['count']);
        $individual = collect($list['data'])->firstWhere('group', 'individual');
        $this->assertSame('MINI-1', $individual['return_code']);
        $merged = collect($list['data'])->firstWhere('group', 'merged');
        $this->assertSame('250.00', $merged['amount_paid']);
        $this->assertSame('275.00', $merged['net_amount']);
        $this->assertSame(['CHILD-1', 'CHILD-2'], array_column($merged['children'], 'return_code'));
        $this->assertSame(['P1', 'P2'], array_column($list['properties'], 'code'));
    }

    public function test_restricted_staff_only_get_assigned_properties_in_a_merged_return(): void
    {
        $list = $this->processedList(false);
        $merged = collect($list['data'])->firstWhere('group', 'merged');
        $this->assertSame(['P1'], $merged['property_codes']);
        $this->assertSame(['CHILD-1'], array_column($merged['children'], 'return_code'));
        $this->assertSame(['P1'], array_column($list['properties'], 'code'));
        $this->assertStringNotContainsString('Second Property', json_encode($list));
    }

    public function test_legacy_fallback_keeps_a_separately_vouchered_return_individual(): void
    {
        DB::table('cb_returns_summary')->where('id', 1)->update(['transaction_ref' => null]);
        DB::table('cb_returns_summary')->where('id', 3)->update(['voucher_number' => 'PV4']);

        $returns = collect($this->processedList(true)['data'])->keyBy('return_code');
        $this->assertSame(['CHILD-1'], array_column($returns['MASTER-1']['children'], 'return_code'));
        $this->assertSame('individual', $returns['CHILD-2']['group']);
    }

    private function processedList(bool $global): array
    {
        Auth::shouldReceive('id')->andReturn(99);
        $controller = $this->partialMock(ClientReturnsController::class, function ($mock) use ($global) {
            $mock->shouldAllowMockingProtectedMethods()->shouldReceive('checkGlobalRole')->with(99)->andReturn($global);
        });

        $response = $controller->getProcessedReturnsData(Request::create('/ajax/processed/returns/data', 'GET', ['year' => 2026, 'month' => 11]));
        $this->assertSame(200, $response->getStatusCode());
        return $response->getData(true);
    }
}
