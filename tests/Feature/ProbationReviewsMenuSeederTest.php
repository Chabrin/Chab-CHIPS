<?php

namespace Tests\Feature;

use Database\Seeders\ProbationReviewsMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Human Resource menu gets "Probation Reviews" after its other entries, for the HR Manager and Directors only.
 */
class ProbationReviewsMenuSeederTest extends TestCase
{
    private const HR_MODULE = 3;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cb_modules', function (Blueprint $t) { $t->id(); $t->string('module_name')->nullable(); });
        Schema::create('cb_sub_modules', function (Blueprint $t) {
            $t->id();
            $t->string('sub_module_name');
            $t->string('sub_module_url');
            $t->string('icon')->nullable();
            $t->integer('order')->nullable();
            $t->string('added_by')->nullable();
            $t->dateTime('added_on')->nullable();
            $t->integer('module_id')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_sub_module_permissions', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('sub_module_id');
            $t->string('added_by')->nullable();
            $t->dateTime('added_on')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_roles', function (Blueprint $t) { $t->id(); $t->string('name'); });
        Schema::create('cb_permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->string('display_name')->nullable();
            $t->string('description')->nullable();
            $t->integer('module_id')->nullable();
            $t->timestamps();
        });
        Schema::create('cb_permission_role', function (Blueprint $t) {
            $t->integer('permission_id');
            $t->integer('role_id');
            $t->timestamps();
        });

        DB::table('cb_modules')->insert([['id' => self::HR_MODULE, 'module_name' => 'Human Resource'], ['id' => 6, 'module_name' => 'Payroll Mgt']]);
        foreach ([['Employees', '/hr/employees', 1], ['Contracts', '/hr/contracts', 3], ['Learning and Development', '/hr/training-materials', 17]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::HR_MODULE]);
        }
        DB::table('cb_sub_modules')->insert(['sub_module_name' => 'Payslips', 'sub_module_url' => '/payroll/payslips', 'order' => 40, 'module_id' => 6]);
        foreach (['hr_manager', 'directors', 'accountant'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    private function entry()
    {
        return DB::table('cb_sub_modules')->where('sub_module_url', '/hr/probation-reviews')->first();
    }

    public function test_the_entry_goes_to_the_end_of_the_human_resource_menu(): void
    {
        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertSame('Probation Reviews', $this->entry()->sub_module_name);
        $this->assertSame(self::HR_MODULE, (int) $this->entry()->module_id);
        $this->assertSame(18, (int) $this->entry()->order, 'after Learning and Development (17), not after the other modules\' entries');
    }

    public function test_the_entry_and_both_permissions_go_to_the_hr_manager_and_directors_only(): void
    {
        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors')],
            DB::table('cb_sub_module_permissions')->where('sub_module_id', $this->entry()->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all()
        );
        $names = ['read_probation_reviews', 'update_probation_reviews'];
        $this->assertEqualsCanonicalizing($names, array_keys(ProbationReviewsMenuSeeder::PERMISSIONS));
        foreach (['hr_manager', 'directors'] as $role) {
            $granted = DB::table('cb_permission_role')->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
                ->where('cb_permission_role.role_id', $this->roleId($role))->pluck('cb_permissions.name')->all();
            $this->assertEqualsCanonicalizing($names, $granted, $role);
        }
        $this->assertSame(0, DB::table('cb_permission_role')->where('role_id', $this->roleId('accountant'))->count());
        $this->assertSame(0, DB::table('cb_sub_module_permissions')->where('role_id', $this->roleId('accountant'))->count());
        $this->assertSame(2, DB::table('cb_permissions')->whereIn('name', $names)->where('module_id', self::HR_MODULE)->count());
    }

    public function test_running_it_again_adds_nothing(): void
    {
        $this->seed(ProbationReviewsMenuSeeder::class);
        $entries = DB::table('cb_sub_modules')->count();
        $grants = DB::table('cb_permission_role')->count();

        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertSame($entries, DB::table('cb_sub_modules')->count());
        $this->assertSame($grants, DB::table('cb_permission_role')->count());
        $this->assertSame(2, DB::table('cb_permissions')->count());
        $this->assertSame(2, DB::table('cb_sub_module_permissions')->count());
    }

    public function test_a_missing_role_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'hr_manager')->delete();

        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertSame([$this->roleId('directors')], DB::table('cb_sub_module_permissions')->where('sub_module_id', $this->entry()->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_human_resource_module_is_found_by_name_when_the_employees_entry_is_missing(): void
    {
        DB::table('cb_sub_modules')->where('sub_module_url', '/hr/employees')->delete();

        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertSame(self::HR_MODULE, (int) $this->entry()->module_id);
    }

    public function test_without_a_human_resource_module_nothing_is_added(): void
    {
        DB::table('cb_sub_modules')->where('module_id', self::HR_MODULE)->delete();
        DB::table('cb_modules')->where('id', self::HR_MODULE)->delete();

        $this->seed(ProbationReviewsMenuSeeder::class);

        $this->assertNull($this->entry());
        $this->assertSame(0, DB::table('cb_permissions')->count());
    }

    public function test_the_menu_address_is_the_page_the_route_serves(): void
    {
        $this->assertSame('/hr/probation-reviews', route('probation.index', [], false));
    }
}
