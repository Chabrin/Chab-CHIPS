<?php

namespace Tests\Concerns;

use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The tables and people the probation review (UAT A4) tests need, built in the SQLite test database.
 *
 *   staff 1 MARY     Field Officer (position 10, reports to 11), has a login (user 104)
 *   staff 2 BOSS     the holder of position 11, has a login (user 103): Mary's line manager
 *   staff 3 NOLOGIN  position 10, no login
 *   users 101 HR manager, 102 Director, 105 Accountant, 104 Mary, 103 Boss
 */
trait BuildsProbationTables
{
    protected function buildProbationTables(bool $withPlainLayoutRoleTable = false): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        if (!$withPlainLayoutRoleTable) {
            DB::purge('sqlite');
        }
        Model::unsetEventDispatcher(); // skip the audit-log observers; they need their own tables

        Schema::create('sys_staff', function (Blueprint $t) {
            $t->id();
            foreach (['staff_number', 'full_names', 'photo'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('current_status_id')->default(1);
            $t->integer('position_id')->nullable();
        });
        Schema::create('sys_set_staff_positions', function (Blueprint $t) {
            $t->id();
            $t->string('position_name')->nullable();
            $t->integer('reports_to_id')->nullable();
        });
        Schema::create('sys_hr_employee_contracts', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->integer('staff_id');
            $t->dateTime('date_start')->nullable();
            $t->dateTime('date_end')->nullable();
            $t->integer('current_status_id')->default(5);
            $t->integer('position_id')->nullable();
            $t->integer('created_by')->nullable();
            $t->decimal('basic_salary', 12, 2)->default(0);
            $t->string('staff_number')->nullable();
            $t->integer('period_value')->nullable();
            $t->string('period_unit')->nullable();
            $t->integer('probation_months')->nullable();
            $t->date('probation_end')->nullable();
        });
        Schema::create('josya_users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->integer('block')->default(0);
            $t->integer('activation')->default(1);
            $t->integer('staff_id')->nullable();
        });
        Schema::create('sys_user_staff_links', function (Blueprint $t) { $t->id(); $t->integer('user_id'); $t->integer('staff_id'); });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        if (!Schema::hasTable('cb_role_user')) {
            Schema::create('cb_role_user', function (Blueprint $t) { $t->integer('user_id'); $t->integer('role_id'); $t->string('user_type')->nullable(); });
        } else {
            Schema::table('cb_role_user', function (Blueprint $t) { $t->string('user_type')->nullable(); });
        }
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
        (require database_path('migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require database_path('migrations/2026_11_25_100000_create_probation_review_tables.php'))->up();
        (require database_path('migrations/2026_12_10_110000_add_meeting_held_to_probation_reviews.php'))->up();

        DB::table('sys_set_staff_positions')->insert([['id' => 10, 'position_name' => 'Field Officer', 'reports_to_id' => 11], ['id' => 11, 'position_name' => 'Senior Field Officer', 'reports_to_id' => null]]);
        DB::table('sys_staff')->insert([
            ['id' => 1, 'staff_number' => 'E-001', 'full_names' => 'MARY WANJIKU', 'current_status_id' => 1, 'position_id' => 10],
            ['id' => 2, 'staff_number' => 'E-002', 'full_names' => 'PETER BOSS', 'current_status_id' => 1, 'position_id' => 11],
            ['id' => 3, 'staff_number' => 'E-003', 'full_names' => 'NO LOGIN PERSON', 'current_status_id' => 1, 'position_id' => 10],
        ]);
        DB::table('josya_users')->insert([
            ['id' => 101, 'name' => 'Hannah HR', 'staff_id' => null], ['id' => 102, 'name' => 'Daniel Director', 'staff_id' => null],
            ['id' => 103, 'name' => 'Peter Boss', 'staff_id' => 2], ['id' => 104, 'name' => 'Mary Login', 'staff_id' => 1], ['id' => 105, 'name' => 'Alice Accountant', 'staff_id' => null],
        ]);
        DB::table('cb_roles')->insert([['id' => 1, 'name' => 'hr_manager'], ['id' => 2, 'name' => 'directors'], ['id' => 3, 'name' => 'accountant'], ['id' => 4, 'name' => 'field_officer']]);
        DB::table('cb_role_user')->insert([
            ['user_id' => 101, 'role_id' => 1, 'user_type' => User::class], ['user_id' => 102, 'role_id' => 2, 'user_type' => User::class],
            ['user_id' => 105, 'role_id' => 3, 'user_type' => User::class], ['user_id' => 104, 'role_id' => 4, 'user_type' => User::class], ['user_id' => 103, 'role_id' => 4, 'user_type' => User::class],
        ]);
        foreach (['Probation Evaluation Form', 'Probation Extension Agreement', 'Probation Termination Letter'] as $name) {
            // the migration already added them; make sure the tests rely on that
            $this->assertTrue(DB::table('document_types')->where('name', $name)->exists(), $name);
        }
    }

    protected function clock(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'Africa/Nairobi'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($date, 'Africa/Nairobi'));
    }

    protected function clearClock(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    /** A contract with a probation period, the way the contract form saves it. */
    protected function contractWithProbation(int $staffId = 1, string $start = '2027-01-01', int $months = 6, array $over = []): int
    {
        $end = \App\Services\ContractPeriod::probationEnd($start, $months)->toDateString();

        return DB::table('sys_hr_employee_contracts')->insertGetId($over + [
            'staff_id' => $staffId, 'date_start' => $start . ' 00:00:00', 'current_status_id' => 5, 'position_id' => 10,
            'staff_number' => DB::table('sys_staff')->where('id', $staffId)->value('staff_number'), 'probation_months' => $months, 'probation_end' => $end,
        ]);
    }
}
