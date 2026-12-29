<?php

namespace Tests\Feature;

use App\Http\Controllers\PaymentsAllocationController;
use App\Services\PaymentAllocationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

/** Allocating the payments of one lease: the lease is looked up among the lease agreements, not their billing lines. */
class LeasePaymentAllocationTest extends TestCase
{
    public function test_the_payments_of_an_existing_lease_are_allocated(): void
    {
        config(['database.default' => 'lease_allocation', 'database.connections.lease_allocation' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('lease_allocation');
        foreach (['sys_pm_lease_agreements', 'sys_pm_lease_agreements_27_repeat'] as $table) {
            Schema::create($table, fn (Blueprint $t) => $t->id());
        }
        DB::table('sys_pm_lease_agreements')->insert(['id' => 7]);
        $this->mock(PaymentAllocationService::class)->shouldReceive('processPayments')->once()->with(null, null, 7)->andReturn(['payments_processed' => 1, 'errors' => []]);

        $response = app(PaymentsAllocationController::class)->processLeasePayments(Request::create('/', 'POST', ['lease_id' => 7]));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertTrue($response->getData()->success);
    }
}
