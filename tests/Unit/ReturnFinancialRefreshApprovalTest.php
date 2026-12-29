<?php

namespace Tests\Unit;

use App\Services\ReturnApprovalInbox;
use App\Services\ReturnApprovalWorkflowService;
use App\Services\ReturnFinancialRefreshService;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/** Exercises the real checker reset and shared totals independently of the native PostgreSQL invoice queries. */
class ReturnFinancialRefreshApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.sqlite.prefix' => '']);
        DB::purge('sqlite');
        DB::statement('CREATE TABLE cb_returns_summary (id integer PRIMARY KEY, return_code text, approved_status integer, paid_status integer, prepared_by text, checked_by text, checked_status integer, checked_date text, net_amount numeric, net_balance numeric, total_credit numeric, commission_total numeric, vatable_total numeric, commission_amount numeric, total_debit numeric, payable_amount numeric, non_payable_amount numeric, payable_units integer, total_units integer)');
        DB::statement('CREATE TABLE cb_returns_clients (return_code text, dr_cr text, net_amount numeric, commission_amount numeric, vat_amount numeric, entry_type text, payable_status integer, amount_payable_landlord numeric, unit_id integer, is_commissionable text, is_vatable text)');
        foreach (['2026_02_04_100001_create_item_approvers_table.php', '2026_02_04_100002_create_approval_actions_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        DB::statement('CREATE TABLE cb_approval_items (id integer PRIMARY KEY, item_type text, item_id integer, item_reference text, status text, current_level integer, total_levels integer, initiated_by integer, updated_at text)');
        DB::table('cb_returns_summary')->insert(['id'=>1, 'return_code'=>'R1', 'approved_status'=>2, 'paid_status'=>0, 'prepared_by'=>'Preparer', 'checked_by'=>'Checker', 'checked_status'=>1, 'net_amount'=>100]);
        DB::table('cb_returns_clients')->insert(['return_code'=>'R1', 'dr_cr'=>'CR', 'net_amount'=>100, 'commission_amount'=>10, 'vat_amount'=>1.6, 'entry_type'=>'RENT CURRENT', 'payable_status'=>1, 'amount_payable_landlord'=>100, 'unit_id'=>1, 'is_commissionable'=>'Yes', 'is_vatable'=>'No']);
        DB::table('cb_approval_items')->insert(['id'=>1,'item_type'=>'return_summary','item_id'=>1,'item_reference'=>'R1','status'=>'InProgress','current_level'=>3,'total_levels'=>3,'initiated_by'=>11]);
        $workflow = Mockery::mock(ReturnApprovalWorkflowService::class)->makePartial();
        $workflow->shouldReceive('levels')->andReturn([1=>['field_officer'],2=>['role:20'],3=>['role:30']]);
        $this->app->instance(ReturnApprovalWorkflowService::class, $workflow);
        $workflow->recordActor(1, 1, 11, 'Approved');
        $workflow->recordActor(1, 2, 22, 'Approved');
        $workflow->recordActor(1, 3, 33, 'Approved');
        DB::table('cb_approval_actions')->insert(['item_approver_id'=>1,'approval_item_id'=>1,'actor_id'=>11,'from_level'=>1,'to_level'=>2,'action'=>'Forwarded','action_timestamp'=>now(),'sequence_number'=>1,'is_current'=>1]);
    }

    public function test_financial_change_preserves_original_forward_and_reopens_the_configured_checker(): void
    {
        $inbox = Mockery::mock(ReturnApprovalInbox::class);
        $inbox->shouldReceive('transition')->once()->withArgs(fn ($item, $action, $level, $actor, $returned, $reason) => $level === 2 && $actor === 41 && $returned && $reason === 'Recovery posted');
        $this->app->instance(ReturnApprovalInbox::class, $inbox);
        $return = DB::table('cb_returns_summary')->find(1);
        app(ReturnFinancialRefreshService::class)->lineDecisionChanged($return, 'Recovery posted', 41);
        $this->assertEquals(88.4, DB::table('cb_returns_summary')->find(1)->net_amount);
        $this->assertEquals('Preparer', DB::table('cb_returns_summary')->find(1)->prepared_by);
        $this->assertNull(DB::table('cb_returns_summary')->find(1)->checked_by);
        $this->assertEquals(2, DB::table('cb_approval_items')->find(1)->current_level);
        $this->assertEquals(['Approved', 'Pending', 'Pending'], DB::table('cb_item_approvers')->where('approver_level','>',0)->orderBy('approver_level')->pluck('approval_status')->all());
        $this->assertEquals(['Forwarded', 'Returned'], DB::table('cb_approval_actions')->orderBy('sequence_number')->pluck('action')->all());
        $this->assertEquals([0,1], DB::table('cb_approval_actions')->orderBy('sequence_number')->pluck('is_current')->all());
    }

    public function test_already_returned_preparer_is_not_automatically_forwarded(): void
    {
        DB::table('cb_approval_items')->where('id',1)->update(['current_level'=>1]);
        $inbox = Mockery::mock(ReturnApprovalInbox::class);
        $inbox->shouldNotReceive('transition');
        $this->app->instance(ReturnApprovalInbox::class, $inbox);
        app(ReturnFinancialRefreshService::class)->lineDecisionChanged(DB::table('cb_returns_summary')->find(1), 'Recovery posted', 41);
        $this->assertEquals(1, DB::table('cb_approval_items')->find(1)->current_level);
        $this->assertEquals(1, DB::table('cb_approval_actions')->count());
    }

    public function test_approved_return_is_not_changed(): void
    {
        DB::table('cb_returns_summary')->where('id',1)->update(['approved_status'=>1]);
        app(ReturnFinancialRefreshService::class)->lineDecisionChanged(DB::table('cb_returns_summary')->find(1), 'Recovery posted', 41);
        $this->assertEquals(100, DB::table('cb_returns_summary')->find(1)->net_amount);
        $this->assertEquals(3, DB::table('cb_approval_items')->find(1)->current_level);
        $this->assertEquals(1, DB::table('cb_approval_actions')->count());
    }
}
