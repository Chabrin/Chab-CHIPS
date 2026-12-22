<?php

namespace Tests\Feature;

use Database\Seeders\RiskComplianceMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Risk and Compliance is a module in the HR menu just below Performance Review, with five pages, for the HR Manager and Directors only.
 */
class RiskComplianceMenuSeederTest extends TestCase
{
    private const HR_SUPER_MODULE = 3;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cb_modules', function (Blueprint $t) {
            $t->id();
            $t->string('module_name')->nullable();
            $t->string('module_url')->nullable();
            $t->string('icon')->nullable();
            $t->integer('module_order')->nullable();
            $t->string('added_by')->nullable();
            $t->dateTime('added_on')->nullable();
            $t->timestamps();
            $t->integer('deleted')->default(0);
            $t->integer('super_module_id')->nullable();
        });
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
        Schema::create('cb_permission_role', function (Blueprint $t) { $t->integer('permission_id'); $t->integer('role_id'); $t->timestamps(); });

        DB::table('cb_modules')->insert([
            ['id' => 3, 'module_name' => 'Human Resource', 'module_order' => 1, 'super_module_id' => self::HR_SUPER_MODULE],
            ['id' => 23, 'module_name' => 'Performance Review', 'module_order' => 5, 'super_module_id' => self::HR_SUPER_MODULE],
            ['id' => 17, 'module_name' => 'Self Service', 'module_order' => 13, 'super_module_id' => self::HR_SUPER_MODULE],
        ]);
        foreach (['hr_manager', 'directors', 'accountant'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    private function module()
    {
        return DB::table('cb_modules')->where('module_name', 'Risk and Compliance')->first();
    }

    public function test_the_module_goes_just_below_performance_review_in_the_hr_menu(): void
    {
        $this->seed(RiskComplianceMenuSeeder::class);

        $this->assertSame(self::HR_SUPER_MODULE, (int) $this->module()->super_module_id);
        $this->assertSame(6, (int) $this->module()->module_order, 'Performance Review is 5; Self Service stays further down');
        $this->assertSame(1, DB::table('cb_modules')->where('module_name', 'Risk and Compliance')->count());
    }

    public function test_it_has_five_pages_in_order_each_for_the_hr_manager_and_directors_only(): void
    {
        $this->seed(RiskComplianceMenuSeeder::class);

        $pages = DB::table('cb_sub_modules')->where('module_id', $this->module()->id)->orderBy('order')->get();
        $this->assertSame(['Risk Scorecard', 'Compliance Checklist', 'Targets and Definitions', 'Finance Inputs', 'Risk Committee'], $pages->pluck('sub_module_name')->all());
        $this->assertSame(['/hr/risk-compliance', '/hr/risk-compliance/checklist', '/hr/risk-compliance/targets', '/hr/risk-compliance/finance', '/hr/risk-compliance/committee'], $pages->pluck('sub_module_url')->all());
        foreach ($pages as $page) {
            $this->assertEqualsCanonicalizing(
                [$this->roleId('hr_manager'), $this->roleId('directors')],
                DB::table('cb_sub_module_permissions')->where('sub_module_id', $page->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all(),
                $page->sub_module_name
            );
        }
        $this->assertSame(0, DB::table('cb_sub_module_permissions')->where('role_id', $this->roleId('accountant'))->count());
    }

    public function test_both_permissions_go_to_the_hr_manager_and_directors_and_nobody_else(): void
    {
        $this->seed(RiskComplianceMenuSeeder::class);

        $names = ['read_risk_compliance', 'update_risk_compliance'];
        $this->assertEqualsCanonicalizing($names, array_keys(RiskComplianceMenuSeeder::PERMISSIONS));
        foreach (['hr_manager', 'directors'] as $role) {
            $granted = DB::table('cb_permission_role')->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
                ->where('cb_permission_role.role_id', $this->roleId($role))->pluck('cb_permissions.name')->all();
            $this->assertEqualsCanonicalizing($names, $granted, $role);
        }
        $this->assertSame(0, DB::table('cb_permission_role')->where('role_id', $this->roleId('accountant'))->count());
        $this->assertSame(2, DB::table('cb_permissions')->whereIn('name', $names)->where('module_id', $this->module()->id)->count());
    }

    public function test_running_it_again_adds_nothing(): void
    {
        $this->seed(RiskComplianceMenuSeeder::class);
        $counts = [DB::table('cb_modules')->count(), DB::table('cb_sub_modules')->count(), DB::table('cb_sub_module_permissions')->count(), DB::table('cb_permission_role')->count(), DB::table('cb_permissions')->count()];

        $this->seed(RiskComplianceMenuSeeder::class);

        $this->assertSame($counts, [DB::table('cb_modules')->count(), DB::table('cb_sub_modules')->count(), DB::table('cb_sub_module_permissions')->count(), DB::table('cb_permission_role')->count(), DB::table('cb_permissions')->count()]);
    }

    public function test_a_missing_role_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'hr_manager')->delete();

        $this->seed(RiskComplianceMenuSeeder::class);

        $this->assertSame(5, DB::table('cb_sub_modules')->where('module_id', $this->module()->id)->count());
        $this->assertSame([$this->roleId('directors')], DB::table('cb_sub_module_permissions')->pluck('role_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
    }

    public function test_without_performance_review_the_module_still_lands_in_the_hr_menu(): void
    {
        DB::table('cb_modules')->where('module_name', 'Performance Review')->delete();

        $this->seed(RiskComplianceMenuSeeder::class);

        $this->assertSame(self::HR_SUPER_MODULE, (int) $this->module()->super_module_id);
        $this->assertSame(6, (int) $this->module()->module_order);
    }

    public function test_the_menu_addresses_are_the_pages_the_routes_serve(): void
    {
        $this->assertSame(
            collect(RiskComplianceMenuSeeder::PAGES)->pluck(1)->all(),
            [route('risk.scorecard', [], false), route('risk.checklist', [], false), route('risk.targets', [], false), route('risk.finance', [], false), route('risk.committee', [], false)]
        );
    }
}
