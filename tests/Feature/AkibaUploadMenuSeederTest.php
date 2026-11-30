<?php

namespace Tests\Feature;

use Database\Seeders\AkibaUploadMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Payroll menu gets "Akiba Deductions Upload" just after Scheduled Deductions, for the HR Manager and Directors only.
 */
class AkibaUploadMenuSeederTest extends TestCase
{
    private const PAYROLL_MODULE = 6;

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

        DB::table('cb_modules')->insert(['id' => self::PAYROLL_MODULE, 'module_name' => 'Payroll Mgt']);
        foreach ([['Payslips', '/payroll/payslips', 1], ['HELB Loans', '/payroll/helbloans', 6], ['Scheduled Deductions', '/payroll/scheduled-deductions', 7], ['Prorated Deductions', '/payroll/prorated/deductions', 8], ['Tax Bands', '/tax/bands', 9], ['Monthly Payroll Items', '/payroll/monthly-items', 10]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::PAYROLL_MODULE]);
        }
        foreach (['hr_manager', 'directors', 'accountant'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function menuOrder(): array
    {
        return DB::table('cb_sub_modules')->where('module_id', self::PAYROLL_MODULE)->orderBy('order')->pluck('sub_module_name')->all();
    }

    private function roleId(string $name): int
    {
        return (int) DB::table('cb_roles')->where('name', $name)->value('id');
    }

    public function test_the_entry_goes_just_after_scheduled_deductions_in_the_payroll_module(): void
    {
        $this->seed(AkibaUploadMenuSeeder::class);

        $this->assertSame(['Payslips', 'HELB Loans', 'Scheduled Deductions', 'Akiba Deductions Upload', 'Prorated Deductions', 'Tax Bands', 'Monthly Payroll Items'], $this->menuOrder());
        $entry = DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/akiba-uploads')->first();
        $this->assertSame(self::PAYROLL_MODULE, (int) $entry->module_id);
        $this->assertSame(8, (int) $entry->order);
    }

    public function test_the_entry_and_both_permissions_go_to_the_hr_manager_and_directors_only(): void
    {
        $this->seed(AkibaUploadMenuSeeder::class);

        $entryId = DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/akiba-uploads')->value('id');
        $this->assertEqualsCanonicalizing(
            [$this->roleId('hr_manager'), $this->roleId('directors')],
            DB::table('cb_sub_module_permissions')->where('sub_module_id', $entryId)->pluck('role_id')->map(fn ($id) => (int) $id)->all()
        );

        $names = ['read_akiba_uploads', 'create_akiba_uploads'];
        $this->assertEqualsCanonicalizing($names, array_keys(AkibaUploadMenuSeeder::PERMISSIONS));
        foreach (['hr_manager', 'directors'] as $role) {
            $granted = DB::table('cb_permission_role')
                ->join('cb_permissions', 'cb_permissions.id', '=', 'cb_permission_role.permission_id')
                ->where('cb_permission_role.role_id', $this->roleId($role))->pluck('cb_permissions.name')->all();
            $this->assertEqualsCanonicalizing($names, $granted, $role);
        }
        $this->assertSame(0, DB::table('cb_permission_role')->where('role_id', $this->roleId('accountant'))->count());
        $this->assertSame(0, DB::table('cb_sub_module_permissions')->where('role_id', $this->roleId('accountant'))->count());
        $this->assertSame(2, DB::table('cb_permissions')->whereIn('name', $names)->where('module_id', self::PAYROLL_MODULE)->count());
    }

    public function test_running_it_again_adds_nothing_and_does_not_move_the_menu_again(): void
    {
        $this->seed(AkibaUploadMenuSeeder::class);
        $orders = DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all();
        $grants = DB::table('cb_permission_role')->count();

        $this->seed(AkibaUploadMenuSeeder::class);

        $this->assertSame($orders, DB::table('cb_sub_modules')->orderBy('id')->pluck('order', 'sub_module_name')->all());
        $this->assertSame(1, DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/akiba-uploads')->count());
        $this->assertSame($grants, DB::table('cb_permission_role')->count());
        $this->assertSame(2, DB::table('cb_permissions')->count());
    }

    public function test_a_role_that_does_not_exist_is_skipped_without_stopping_the_rest(): void
    {
        DB::table('cb_roles')->where('name', 'hr_manager')->delete();

        $this->seed(AkibaUploadMenuSeeder::class);

        $entryId = DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/akiba-uploads')->value('id');
        $this->assertSame([$this->roleId('directors')], DB::table('cb_sub_module_permissions')->where('sub_module_id', $entryId)->pluck('role_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_without_scheduled_deductions_in_the_menu_the_entry_still_lands_in_the_payroll_module(): void
    {
        DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/scheduled-deductions')->delete();

        $this->seed(AkibaUploadMenuSeeder::class);

        $this->assertSame(self::PAYROLL_MODULE, (int) DB::table('cb_sub_modules')->where('sub_module_url', '/payroll/akiba-uploads')->value('module_id'));
    }

    public function test_edit_staff_has_a_slot_for_the_akiba_consent_and_the_menu_names_match_the_screens(): void
    {
        $slots = (new \ReflectionClassConstant(\App\Http\Controllers\StaffController::class, 'DOCUMENT_MAP'))->getValue();

        $this->assertSame('Akiba Consent', $slots['akiba']);
        $this->assertSame('Akiba Consent', config('akiba.document_type'));
    }
}
