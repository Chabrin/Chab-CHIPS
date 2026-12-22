<?php

namespace Tests\Feature;

use App\Models\AuditLogs;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PropertyMergeReversalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
        Auth::shouldReceive('id')->andReturn(7);
        Auth::shouldReceive('check')->andReturn(false);

        Schema::create('sys_pm_properties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->string('property_name');
            $table->unsignedBigInteger('bank_account_id')->nullable();
            $table->integer('current_status_id');
            $table->boolean('active')->default(true);
        });
        Schema::create('sys_pm_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('property_id');
        });
        Schema::create('sys_pm_clients_17_repeat', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id');
        });
        Schema::create('cb_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('table_name');
            $table->unsignedBigInteger('record_id');
            $table->string('operation');
            $table->json('old_data')->nullable();
            $table->json('new_data')->nullable();
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        (require database_path('migrations/2026_03_11_000001_create_cb_property_merges_tables.php'))->up();
        (require database_path('migrations/2026_12_21_140000_add_target_original_data_to_property_merges.php'))->up();

        DB::table('sys_pm_properties')->insert([
            ['id' => 1, 'client_id' => 10, 'current_status_id' => 5, 'property_name' => 'Target', 'bank_account_id' => null],
            ['id' => 2, 'client_id' => 10, 'current_status_id' => 5, 'property_name' => 'Approved source', 'bank_account_id' => 21],
            ['id' => 3, 'client_id' => 10, 'current_status_id' => 1, 'property_name' => 'Pending source', 'bank_account_id' => 22],
        ]);
        DB::table('sys_pm_units')->insert([
            ['id' => 11, 'client_id' => 10, 'property_id' => 1],
            ['id' => 12, 'client_id' => 10, 'property_id' => 2],
            ['id' => 13, 'client_id' => 10, 'property_id' => 3],
        ]);
        DB::table('sys_pm_clients_17_repeat')->insert(['id' => 20, 'parent_id' => 10]);
    }

    public function test_whole_property_reversal_restores_original_details_and_records_who_reversed_it(): void
    {
        $id = $this->merge();
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Combined property', 'bank_account_id' => 20]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 2, 'current_status_id' => 0]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 1]);

        $this->reverse($id)->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Target', 'bank_account_id' => null]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 2, 'current_status_id' => 5, 'bank_account_id' => 21]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 3, 'current_status_id' => 1, 'bank_account_id' => 22]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 11, 'property_id' => 1]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 2]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 13, 'property_id' => 3]);
        $this->assertDatabaseHas('cb_property_merges', ['current_status_id' => 3, 'reversed_by' => 7, 'reversal_reason' => 'Undo the merge']);
        $this->reverse($id)->assertStatus(422);
    }

    public function test_unit_only_reversal_restores_target_details_and_leaves_source_status_alone(): void
    {
        $id = $this->merge(['merge_type' => 'unit', 'source_items' => [12]]);

        $this->reverse($id)->assertOk();
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 2]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Target', 'bank_account_id' => null]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 2, 'current_status_id' => 5]);
    }

    public function test_older_merge_restores_the_target_from_the_audit_history(): void
    {
        $id = $this->merge();
        DB::table('cb_property_merges')->update(['target_original_data' => null]);

        $this->reverse($id)->assertOk();
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Target', 'bank_account_id' => null]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 2, 'current_status_id' => 5]);
    }

    public function test_older_merge_without_verifiable_history_keeps_the_merge_intact(): void
    {
        $id = $this->merge();
        DB::table('cb_property_merges')->update(['target_original_data' => null]);
        AuditLogs::where('table_name', 'cb_property_merges')->delete();

        $this->reverse($id)->assertStatus(409)->assertJson(['success' => false]);
        $this->assertDatabaseHas('cb_property_merges', ['current_status_id' => 2]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 1]);
    }

    public function test_older_merge_can_be_reversed_when_it_never_changed_the_target_details(): void
    {
        DB::table('sys_pm_properties')->where('id', 1)->update(['bank_account_id' => 20]);
        $id = $this->merge(['merged_property_name' => 'Target']);
        DB::table('cb_property_merges')->update(['target_original_data' => null]);

        $this->reverse($id)->assertOk();
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Target', 'bank_account_id' => 20]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 2]);
    }

    public function test_reversal_protects_later_target_bank_details(): void
    {
        $id = $this->merge();
        DB::table('sys_pm_properties')->where('id', 1)->update(['bank_account_id' => 21]);

        $this->reverse($id)->assertStatus(409);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'bank_account_id' => 21]);
        $this->assertDatabaseHas('cb_property_merges', ['current_status_id' => 2]);
    }

    public function test_reversal_rolls_back_all_updates_when_a_unit_has_moved_since_the_merge(): void
    {
        $id = $this->merge();
        DB::table('sys_pm_units')->where('id', 13)->update(['property_id' => 2]);

        $this->reverse($id)->assertStatus(409);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 12, 'property_id' => 1]);
        $this->assertDatabaseHas('sys_pm_units', ['id' => 13, 'property_id' => 2]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 2, 'current_status_id' => 0]);
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Combined property', 'bank_account_id' => 20]);
        $this->assertDatabaseHas('cb_property_merges', ['current_status_id' => 2]);
    }

    public function test_later_merge_must_be_reversed_first_even_if_target_details_match(): void
    {
        $first = $this->merge(['source_items' => [2]]);
        $second = $this->merge(['source_items' => [3]]);

        $this->reverse($first)->assertStatus(409);
        $this->reverse($second)->assertOk();
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Combined property', 'bank_account_id' => 20]);
        $this->reverse($first)->assertOk();
        $this->assertDatabaseHas('sys_pm_properties', ['id' => 1, 'property_name' => 'Target', 'bank_account_id' => null]);
    }

    private function merge(array $changes = []): string
    {
        return $this->postJson(route('property.merge.store'), $changes + [
            'client_id' => 10,
            'merge_type' => 'property',
            'target_property_id' => 1,
            'merged_property_name' => 'Combined property',
            'bank_account_id' => 20,
            'source_items' => [2, 3],
        ])->assertOk()->json('encrypted_id');
    }

    private function reverse(string $id): TestResponse
    {
        return $this->postJson(route('property.merge.reverse', $id), ['reversal_reason' => 'Undo the merge']);
    }
}
