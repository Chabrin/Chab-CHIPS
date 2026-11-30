<?php

namespace Tests\Feature;

use Database\Seeders\LearningAndDevelopmentMenuSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Human Resource menu entry for the training pages is called "Learning and Development": renamed where it exists, added under
 * Human Resource where it does not, and nobody's access changes.
 */
class LearningAndDevelopmentMenuSeederTest extends TestCase
{
    private const HR_MODULE = 3;
    private const OTHER_MODULE = 6;
    private const URL = '/hr/training-materials';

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

        DB::table('cb_modules')->insert([['id' => self::HR_MODULE, 'module_name' => 'Human Resource'], ['id' => self::OTHER_MODULE, 'module_name' => 'Payroll Mgt']]);
        foreach ([['Employees', '/hr/employees', 1], ['Contracts', '/hr/contracts', 3], ['Leave Pending Approvals', '/hr/leave-management/pending-approvals', 16]] as [$name, $url, $order]) {
            DB::table('cb_sub_modules')->insert(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => self::HR_MODULE]);
        }
        foreach (['hr_manager', 'directors', 'accountant', 'field_officer'] as $role) {
            DB::table('cb_roles')->insert(['name' => $role]);
        }
    }

    private function entries()
    {
        return DB::table('cb_sub_modules')->get()->filter(fn ($row) => str_contains(strtolower($row->sub_module_url), 'training'))->values();
    }

    private function trainingEntry(string $name = 'Training Materials', string $url = self::URL, int $module = self::HR_MODULE, int $order = 17): int
    {
        return DB::table('cb_sub_modules')->insertGetId(['sub_module_name' => $name, 'sub_module_url' => $url, 'order' => $order, 'module_id' => $module, 'added_by' => 'amos.intutech']);
    }

    private function grant(string $role, int $entryId): void
    {
        DB::table('cb_sub_module_permissions')->insert(['role_id' => DB::table('cb_roles')->where('name', $role)->value('id'), 'sub_module_id' => $entryId]);
    }

    public function test_the_existing_entry_is_renamed_and_keeps_its_place_page_and_access(): void
    {
        $id = $this->trainingEntry();
        $this->grant('hr_manager', $id);
        $this->grant('directors', $id);
        $this->grant('accountant', $id);

        $this->seed(LearningAndDevelopmentMenuSeeder::class);

        $entry = DB::table('cb_sub_modules')->find($id);
        $this->assertSame('Learning and Development', $entry->sub_module_name);
        $this->assertSame(self::URL, $entry->sub_module_url, 'the page address does not change');
        $this->assertSame(self::HR_MODULE, (int) $entry->module_id);
        $this->assertSame(17, (int) $entry->order);
        $this->assertSame('amos.intutech', $entry->added_by, 'who first added it is left alone');
        $this->assertCount(1, $this->entries(), 'renamed, not duplicated');
        $this->assertEqualsCanonicalizing(
            [DB::table('cb_roles')->where('name', 'hr_manager')->value('id'), DB::table('cb_roles')->where('name', 'directors')->value('id'), DB::table('cb_roles')->where('name', 'accountant')->value('id')],
            DB::table('cb_sub_module_permissions')->where('sub_module_id', $id)->pluck('role_id')->all(),
            'nobody gains or loses the menu entry'
        );
    }

    public function test_when_there_is_no_entry_it_is_added_under_human_resource_after_the_others_for_the_usual_roles(): void
    {
        $this->seed(LearningAndDevelopmentMenuSeeder::class);

        $entry = $this->entries()->sole();
        $this->assertSame('Learning and Development', $entry->sub_module_name);
        $this->assertSame(self::URL, $entry->sub_module_url);
        $this->assertSame(self::HR_MODULE, (int) $entry->module_id);
        $this->assertSame(17, (int) $entry->order, 'after the last entry (16)');
        // The roles that exist among the ones the earlier menu migration gives it to; the accountant is one of them, a role that is not on that list is not
        $granted = DB::table('cb_sub_module_permissions')->join('cb_roles', 'cb_roles.id', '=', 'cb_sub_module_permissions.role_id')
            ->where('sub_module_id', $entry->id)->pluck('cb_roles.name')->all();
        $this->assertEqualsCanonicalizing(['directors', 'hr_manager', 'field_officer', 'accountant'], $granted);
    }

    public function test_an_entry_sitting_in_another_module_is_moved_into_human_resource(): void
    {
        $id = $this->trainingEntry('Training Materials', self::URL, self::OTHER_MODULE, 2);
        $this->grant('hr_manager', $id);

        $this->seed(LearningAndDevelopmentMenuSeeder::class);

        $entry = DB::table('cb_sub_modules')->find($id);
        $this->assertSame(self::HR_MODULE, (int) $entry->module_id);
        $this->assertSame('Learning and Development', $entry->sub_module_name);
        $this->assertCount(1, $this->entries());
        $this->assertSame(1, DB::table('cb_sub_module_permissions')->where('sub_module_id', $id)->count());
    }

    public function test_the_page_is_found_however_its_address_was_typed(): void
    {
        foreach (['/HR/Training-Materials/', 'hr/training-materials', 'https://chabrinagencies.casa/hr/training-materials?tab=1'] as $variant) {
            DB::table('cb_sub_modules')->where('sub_module_url', 'like', '%raining%')->delete();
            $id = $this->trainingEntry('Training Materials', $variant);

            $this->seed(LearningAndDevelopmentMenuSeeder::class);

            $this->assertCount(1, $this->entries(), $variant);
            $this->assertSame('Learning and Development', DB::table('cb_sub_modules')->find($id)->sub_module_name, $variant);
        }
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $id = $this->trainingEntry();
        $this->grant('hr_manager', $id);
        $this->seed(LearningAndDevelopmentMenuSeeder::class);
        $before = [DB::table('cb_sub_modules')->orderBy('id')->get()->toArray(), DB::table('cb_sub_module_permissions')->count()];

        $this->seed(LearningAndDevelopmentMenuSeeder::class);
        $this->assertCount(1, $this->entries());
        $this->assertSame($before[1], DB::table('cb_sub_module_permissions')->count());
        $this->assertSame(DB::table('cb_sub_modules')->count(), count($before[0]));
        $this->assertSame('Learning and Development', DB::table('cb_sub_modules')->find($id)->sub_module_name);

        // And when there was nothing to begin with, a second run does not add a second entry
        DB::table('cb_sub_modules')->where('id', $id)->delete();
        DB::table('cb_sub_module_permissions')->delete();
        $this->seed(LearningAndDevelopmentMenuSeeder::class);
        $this->seed(LearningAndDevelopmentMenuSeeder::class);
        $this->assertCount(1, $this->entries());
    }

    public function test_other_entries_are_left_alone(): void
    {
        $this->trainingEntry();
        $other = $this->trainingEntry('Training Reports', '/hr/training-reports', self::HR_MODULE, 18);

        $this->seed(LearningAndDevelopmentMenuSeeder::class);

        $this->assertSame('Training Reports', DB::table('cb_sub_modules')->find($other)->sub_module_name);
        $this->assertSame('Contracts', DB::table('cb_sub_modules')->where('sub_module_url', '/hr/contracts')->value('sub_module_name'));
    }

    public function test_without_a_human_resource_module_nothing_is_changed(): void
    {
        DB::table('cb_sub_modules')->where('module_id', self::HR_MODULE)->delete();
        DB::table('cb_modules')->where('id', self::HR_MODULE)->delete();

        $this->seed(LearningAndDevelopmentMenuSeeder::class);

        $this->assertCount(0, $this->entries());
        $this->assertSame(0, DB::table('cb_sub_modules')->count());
    }

    public function test_the_page_itself_carries_the_new_name(): void
    {
        $page = file_get_contents(resource_path('views/hr/training/index.blade.php'));

        $this->assertStringContainsString('<h5 class="mb-0">Learning and Development</h5>', $page);
        $this->assertStringNotContainsString('<h5 class="mb-0">Training Materials</h5>', $page);
        $this->assertSame('Learning and Development', LearningAndDevelopmentMenuSeeder::NAME);
    }
}
