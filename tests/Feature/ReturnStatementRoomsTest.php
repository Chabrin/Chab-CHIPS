<?php

namespace Tests\Feature;

use App\Exports\ReturnStatementExport;
use App\Models\ReturnClient;
use App\Models\ReturnSummary;
use App\Services\ReturnStatementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReturnStatementRoomsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'return_rooms_test', 'database.connections.return_rooms_test' =>
            ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('return_rooms_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('sys_pm_properties', function (Blueprint $t) { $t->id(); $t->string('reference_number'); });
        Schema::create('sys_pm_units', function (Blueprint $t) {
            $t->id(); $t->integer('property_id'); $t->string('unit_number')->nullable(); $t->string('unit_code'); $t->timestamp('date_time')->nullable(); $t->decimal('rent_amount')->default(0);
        });
        Schema::create('sys_pm_clients', function (Blueprint $t) { $t->id(); $t->string('names'); });
        Schema::create('sys_pm_lease_agreements', function (Blueprint $t) {
            $t->id(); $t->integer('unit_id'); $t->integer('tenant_id'); $t->integer('current_status_id');
            $t->date('date_start')->nullable(); $t->date('date_end')->nullable();
        });
        DB::table('sys_pm_properties')->insert([['id' => 1, 'reference_number' => '442F'], ['id' => 2, 'reference_number' => 'OTHER']]);
        foreach ([4, 5, 6, 10] as $number) {
            DB::table('sys_pm_units')->insert(['id' => $number, 'property_id' => 1, 'unit_number' => (string) $number,
                'unit_code' => '442F-'.$number, 'date_time' => '2026-11-01', 'rent_amount' => 26500]);
        }
        DB::table('sys_pm_units')->insert([
            ['id' => 7, 'property_id' => 1, 'unit_number' => '7', 'unit_code' => '442F-7', 'date_time' => '2026-12-01'],
            ['id' => 8, 'property_id' => 2, 'unit_number' => '8', 'unit_code' => 'OTHER-8', 'date_time' => null],
        ]);
        DB::table('sys_pm_clients')->insert(['id' => 1, 'names' => 'Recorded tenant']);
        DB::table('sys_pm_lease_agreements')->insert(['unit_id' => 10, 'tenant_id' => 1, 'current_status_id' => 5,
            'date_start' => '2026-11-01', 'date_end' => null]);
    }

    private function statement(array $overrides = []): array
    {
        $return = new ReturnSummary(array_merge(['id' => 1, 'return_code' => 'R1TEST', 'property_code' => '442F',
            'return_type' => 'MAINRETURN', 'year' => 2026, 'month' => 11, 'approved_status' => 0, 'paid_status' => 0], $overrides));
        $lines = collect([
            (new ReturnClient)->forceFill(['id' => 1, 'property_code' => '442F', 'unit_code' => '442F-4', 'unit_id' => 4,
                'entry_type' => 'RENT CURRENT', 'tenant_name' => 'Tenant 4', 'net_amount' => 17000, 'amount_payable_landlord' => 17000, 'is_vatable' => 'No']),
            (new ReturnClient)->forceFill(['id' => 2, 'property_code' => '442F', 'unit_code' => '6', 'unit_id' => 6,
                'entry_type' => 'RENT CURRENT', 'tenant_name' => 'Tenant 6', 'net_amount' => 17000, 'amount_payable_landlord' => 17000, 'is_vatable' => 'No']),
        ]);
        return [$return, app(ReturnStatementService::class)->statement($return, $lines, collect()), $lines];
    }

    public function test_draft_main_return_includes_vacant_and_unbilled_rooms_without_changing_financials(): void
    {
        [$return, $data, $lines] = $this->statement();
        $this->assertSame(['4', '5', '6', '10'], array_column($data['tenantRows'], 'unit_code'));
        $vacant = collect($data['tenantRows'])->firstWhere('unit_code', '5');
        $this->assertSame('[VACANT]', $vacant['tenant_name']);
        $this->assertSame(0.0, $vacant['monthly_rent']);
        $this->assertSame(26500.0, $vacant['payable']);
        $this->assertSame(60500.0, $data['totals']['payable']);
        $this->assertNull($vacant['remarks_line_id']);
        $this->assertSame('Recorded tenant', collect($data['tenantRows'])->firstWhere('unit_code', '10')['tenant_name']);
        [, $historical] = $this->statement(['approved_status' => 1]);
        foreach (['summary', 'settlementRows', 'arrears'] as $key) $this->assertSame($historical[$key], $data[$key]);
        $this->assertSame(34000.0, $data['totals']['monthly_rent']);
        $this->assertSame(2, $lines->count());
    }

    public function test_approved_paid_mini_and_master_returns_keep_only_recorded_rooms(): void
    {
        foreach ([['approved_status' => 1], ['paid_status' => 1], ['return_type' => 'MINIRETURN'], ['return_type' => 'MASTERRETURN']] as $state) {
            [, $data] = $this->statement($state);
            $this->assertSame(['4', '6'], array_column($data['tenantRows'], 'unit_code'));
        }
    }

    public function test_ended_and_future_leases_do_not_mislabel_a_vacant_room(): void
    {
        foreach ([['date_start' => '2026-10-01', 'date_end' => '2026-10-31'], ['date_start' => '2026-12-01', 'date_end' => null]] as $dates) {
            DB::table('sys_pm_lease_agreements')->update($dates);
            [, $data] = $this->statement();
            $this->assertSame('[VACANT]', collect($data['tenantRows'])->firstWhere('unit_code', '10')['tenant_name']);
        }
    }

    public function test_lease_terminated_by_a_later_move_still_identifies_the_previous_months_tenant(): void
    {
        DB::table('sys_pm_lease_agreements')->update(['current_status_id'=>28,'date_end'=>'2026-12-01']);
        [, $data]=$this->statement();
        $this->assertSame('Recorded tenant',collect($data['tenantRows'])->sole('unit_code','10')['tenant_name']);
        [, $next]=$this->statement(['month'=>12]);
        $this->assertSame('[VACANT]',collect($next['tenantRows'])->sole('unit_code','10')['tenant_name']);
    }

    private function statusHistory(): void
    {
        Schema::create('unit_changes', function (Blueprint $t) {
            $t->id(); $t->integer('unit_id'); $t->integer('property_id'); $t->string('kind');
            $t->string('state'); $t->date('effective_on'); $t->text('details');
        });
        foreach ([['2026-11-01',2,'completed'], ['2026-11-10',3,'rejected'], ['2026-11-24',1,'scheduled'],
            ['2026-12-01',3,'completed'], ['2027-01-01',1,'completed']] as [$date,$type,$state]) {
            DB::table('unit_changes')->insert(['kind'=>'status','unit_id'=>5,'property_id'=>1,'state'=>$state,
                'effective_on'=>$date,'details'=>json_encode(['type'=>$type])]);
        }
    }

    public function test_reserved_rooms_follow_the_return_month_and_do_not_change_totals(): void
    {
        [, $original]=$this->statement();
        $this->statusHistory();
        foreach ([[2026,11,"OWNER'S ACCOUNT"],[2026,12,'CARETAKER'],[2027,1,'[VACANT]']] as [$year,$month,$name]) {
            [, $data]=$this->statement(compact('year','month'));
            $room=collect($data['tenantRows'])->sole('unit_code','5');
            $this->assertSame($name,$room['tenant_name']);
            $this->assertEquals($name === '[VACANT]' ? 26500 : 0,$room['payable']);
            $this->assertEquals(0,$room['monthly_rent']);
            $this->assertSame($original['summary'],$data['summary']);
            $this->assertSame($original['settlementRows'],$data['settlementRows']);
        }
    }

    public function test_approved_room_snapshot_beats_exit_fallback_and_survives_status_changes(): void
    {
        $this->statusHistory();
        [$return]=$this->statement();
        $status=app(\App\Services\ReturnUnitStatusService::class)->capture($return);
        DB::table('unit_changes')->delete();
        $snapshot=['rooms'=>[5=>['room'=>'5','occupant'=>'[VACANT]']], 'unit_status'=>$status];
        [$return,$data]=$this->statement(['tenant_exit_snapshot'=>$snapshot,'approved_status'=>1,'paid_status'=>1]);
        $room=collect($data['tenantRows'])->sole('unit_code','5');
        $this->assertSame("OWNER'S ACCOUNT",$room['tenant_name']);
        $this->assertEquals(0,$room['payable']);
        $html=view('property.processed-returns.partials.statement',$data+['return'=>$return])->render();
        $this->assertStringContainsString("OWNER'S ACCOUNT",html_entity_decode($html, ENT_QUOTES));
        $pdf=view('property.processed-returns.pdf',$data+['return'=>$return,
            'exportInfo'=>['title'=>'November 2026','type'=>'MAINRETURN'],'signoff'=>[]])->render();
        $this->assertStringContainsString("OWNER'S ACCOUNT",html_entity_decode($pdf, ENT_QUOTES));
        $book=app(ReturnStatementExport::class)->build($return,$data,[
            'title'=>'Return','property_label'=>'442F','landlord_label'=>'Test','period'=>'11/2026'],[]);
        $this->assertSame("OWNER'S ACCOUNT",$book->getActiveSheet()->getCell('B10')->getValue());
    }

    public function test_issued_return_without_a_recorded_classification_is_unchanged(): void
    {
        $this->statusHistory();
        [, $data]=$this->statement(['approved_status'=>1]);
        $this->assertSame(['4','6'],array_column($data['tenantRows'],'unit_code'));
    }

    public function test_screen_pdf_and_excel_include_the_same_missing_room(): void
    {
        [$return, $data] = $this->statement();
        $html = view('property.processed-returns.partials.statement', $data + ['return' => $return])->render();
        $this->assertStringContainsString('[VACANT]', $html);
        $this->assertSame(2, substr_count($html, 'class="statement-remarks-form"'));
        $pdfHtml = view('property.processed-returns.pdf', $data + ['return' => $return,
            'exportInfo' => ['title' => 'November 2026', 'type' => 'MAINRETURN'], 'signoff' => []])->render();
        $this->assertStringContainsString('[VACANT]', $pdfHtml);
        $header = ['title' => 'Return', 'property_label' => '442F', 'landlord_label' => 'Test landlord', 'period' => '11/2026'];
        $book = app(ReturnStatementExport::class)->build($return, $data, $header, []);
        $this->assertSame('5', $book->getActiveSheet()->getCell('A10')->getValue());
        $this->assertSame('[VACANT]', $book->getActiveSheet()->getCell('B10')->getValue());
        $this->assertEquals(26500, $book->getActiveSheet()->getCell('C10')->getValue());
        $this->assertStringContainsString('26,500.00', $html);
        $this->assertStringContainsString('26,500.00', $pdfHtml);
    }

    public function test_approved_roster_preserves_its_vacant_rate_after_a_later_rent_change(): void
    {
        [$return] = $this->statement();
        $roster = app(ReturnStatementService::class)->captureRoomRoster($return);
        DB::table('sys_pm_units')->where('id', 5)->update(['rent_amount' => 30000]);
        [, $data] = $this->statement(['approved_status' => 1, 'paid_status' => 1,
            'tenant_exit_snapshot' => ['room_roster' => $roster, 'rooms' => [5 => ['room' => '5', 'occupant' => '[VACANT]']]]]);
        $room = collect($data['tenantRows'])->sole('unit_code', '5');
        $this->assertSame(26500.0, $room['payable']);
        $this->assertSame(0.0, $room['monthly_rent']);
        $this->assertSame(34000.0, $data['summary']['rent_current']);
    }

    public function test_recoveries_show_original_invoice_period_and_payment_date_without_changing_the_deduction(): void
    {
        Schema::create('cb_money_recoveries', function (Blueprint $t) {
            $t->id(); $t->integer('property_id'); $t->integer('unit_id'); $t->integer('tenant_id');
            $t->string('transaction_class'); $t->string('transaction_number'); $t->string('transaction_ref'); $t->string('transaction_date');
        });
        Schema::create('sys_pm_tenants_payments_allocated', function (Blueprint $t) {
            $t->id(); $t->integer('property_id'); $t->integer('unit_id'); $t->integer('tenant_id');
            $t->string('receipt_number'); $t->string('reference_number'); $t->string('payment_mode');
            $t->string('narration'); $t->date('payment_date'); $t->decimal('amount');
        });
        DB::table('cb_money_recoveries')->insert(['property_id' => 1, 'unit_id' => 5, 'tenant_id' => 10,
            'transaction_class' => 'DR', 'transaction_number' => 'REC-1', 'transaction_ref' => 'RENT FOR November 2026', 'transaction_date' => '05-Dec-2026']);
        DB::table('sys_pm_tenants_payments_allocated')->insert(['property_id' => 1, 'unit_id' => 5, 'tenant_id' => 10,
            'receipt_number' => 'REC-1', 'reference_number' => 'REC-1', 'payment_mode' => 'PO', 'narration' => 'RENT FOR November 2026',
            'payment_date' => '2026-12-01', 'amount' => 26500]);
        [$return, , $lines] = $this->statement(['month' => 12, 'net_amount' => 7500]);
        $lines->push((new ReturnClient)->forceFill(['id' => 3, 'property_id' => 1, 'property_code' => '442F', 'unit_id' => 5,
            'unit_code' => '442F-5', 'tenant_id' => 10, 'entry_type' => 'Recoveries', 'entry_description' => 'PAID OWNER',
            'narration' => 'PAID OWNER', 'dr_cr' => 'DR', 'transaction_number' => 'REC-1', 'net_amount' => 26500, 'is_vatable' => 'No']));
        $data = app(ReturnStatementService::class)->statement($return, $lines, collect());
        $this->assertSame(['kind'=>'item', 'label'=>'PAID OWNER - Room 5 - RENT FOR November 2026', 'ref'=>'REC-1',
            'date'=>'01-Dec-2026', 'amount'=>26500.0], $data['settlementRows'][0]);
        $this->assertSame(7500.0, collect($data['settlementRows'])->firstWhere('key', 'payable')['amount']);
        $this->assertNull(collect($data['settlementRows'])->firstWhere('kind', 'gap'));
        $html = view('property.processed-returns.partials.statement', $data + ['return' => $return])->render();
        $this->assertStringContainsString('PAID OWNER - Room 5 - RENT FOR November 2026', $html);
        $pdf = view('property.processed-returns.pdf', $data + ['return' => $return,
            'exportInfo' => ['title' => 'December 2026', 'type' => 'MAINRETURN'], 'signoff' => []])->render();
        $this->assertStringContainsString('PAID OWNER - Room 5 - RENT FOR November 2026', $pdf);
        $book = app(ReturnStatementExport::class)->build($return, $data, [
            'title' => 'Return', 'property_label' => '442F', 'landlord_label' => 'Landlord', 'period' => '12/2026'], []);
        $this->assertStringContainsString('PAID OWNER - Room 5 - RENT FOR November 2026', json_encode($book->getActiveSheet()->toArray()));

        // A legacy receipt spanning two months is itemised only if all the allocations reconcile to the recovered amount.
        DB::table('cb_money_recoveries')->update(['transaction_ref' => '']);
        DB::table('sys_pm_tenants_payments_allocated')->update(['amount' => 20000]);
        DB::table('sys_pm_tenants_payments_allocated')->insert(['property_id' => 1, 'unit_id' => 5, 'tenant_id' => 10,
            'receipt_number' => 'REC-1', 'reference_number' => 'REC-1', 'payment_mode' => 'PO', 'narration' => 'RENT FOR October 2026',
            'payment_date' => '2026-12-01', 'amount' => 6500]);
        $data = app(ReturnStatementService::class)->statement($return, $lines, collect());
        $this->assertSame([20000.0, 6500.0], array_column(array_slice($data['settlementRows'], 0, 2), 'amount'));
        $this->assertSame(7500.0, collect($data['settlementRows'])->firstWhere('key', 'payable')['amount']);
        $this->assertStringContainsString('October 2026', $data['settlementRows'][1]['label']);
        DB::table('sys_pm_tenants_payments_allocated')->where('narration', 'RENT FOR October 2026')->update(['amount' => 7500]);
        $data = app(ReturnStatementService::class)->statement($return, $lines, collect());
        $this->assertSame(26500.0, $data['settlementRows'][0]['amount']);
        $this->assertStringContainsString('Invoice period not recorded', $data['settlementRows'][0]['label']);
    }
}
