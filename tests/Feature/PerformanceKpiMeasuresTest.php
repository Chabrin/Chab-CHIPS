<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\PerformanceKpi;
use App\Models\PerformanceReview;
use App\Models\Position;
use App\Services\Performance\PerformanceCycleService;
use App\Services\Performance\PerformanceMeasures;
use Database\Seeders\PerformanceStarterKpisSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPerformanceOrg;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * HR's KPIs page with measures: choosing what a criterion is measured by and its target, the starter criteria that are loaded
 * switched off for HR to check, and that loading them changes nothing in a cycle until HR switches them on.
 */
class PerformanceKpiMeasuresTest extends TestCase
{
    use BuildsPerformanceOrg;
    use RendersPagesWithPlainLayout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        $this->buildPerformanceSchema();
        $this->seedPerformanceOrg();
        $this->actingAs($this->userFor(60, ['hr_manager']));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function add(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('ajax.performance.kpis.store'), array_merge(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 30], $extra));
    }

    // ── choosing a measure and a target ───────────────────────────────────

    public function test_a_criterion_can_be_measured_with_a_target(): void
    {
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 97.5])->assertOk();

        $kpi = PerformanceKpi::firstOrFail();
        $this->assertSame('rent_collection_rate', $kpi->measure_key);
        $this->assertSame(97.5, $kpi->target_value);
        $this->assertFalse($kpi->is_starter, 'one HR wrote is not a starter');
    }

    public function test_an_empty_target_takes_the_measures_usual_one(): void
    {
        $this->add(['measure_key' => 'occupancy_rate', 'target_value' => ''])->assertOk();

        $this->assertSame(95.0, PerformanceKpi::firstOrFail()->target_value);
    }

    public function test_a_plain_rating_has_no_measure_and_no_target(): void
    {
        $this->add(['measure_key' => '', 'target_value' => 90])->assertOk();

        $kpi = PerformanceKpi::firstOrFail();
        $this->assertNull($kpi->measure_key);
        $this->assertNull($kpi->target_value, 'a target with no measure is dropped');
    }

    public function test_an_unknown_measure_and_a_target_over_a_hundred_percent_are_refused(): void
    {
        $this->add(['measure_key' => 'made_up'])->assertStatus(422)->assertJsonValidationErrors('measure_key');
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 101])->assertStatus(422)->assertJsonValidationErrors('target_value');
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => -1])->assertStatus(422)->assertJsonValidationErrors('target_value');
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('target_value');
        $this->assertSame(0, PerformanceKpi::count());
    }

    public function test_the_measure_can_be_changed_or_removed_later(): void
    {
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 98])->assertOk();
        $kpi = PerformanceKpi::firstOrFail();

        $this->postJson(route('ajax.performance.kpis.update', $kpi->id), ['name' => 'Collection', 'weight' => 30, 'measure_key' => 'occupancy_rate', 'target_value' => 90])->assertOk();
        $this->assertSame('occupancy_rate', $kpi->refresh()->measure_key);
        $this->assertSame(90.0, $kpi->target_value);

        $this->postJson(route('ajax.performance.kpis.update', $kpi->id), ['name' => 'Collection', 'weight' => 30, 'measure_key' => ''])->assertOk();
        $this->assertNull($kpi->refresh()->measure_key);
        $this->assertNull($kpi->target_value);
    }

    public function test_the_list_shows_the_measure_and_offers_the_built_in_ones(): void
    {
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 98])->assertOk();
        $this->add(['name' => 'Teamwork'])->assertOk();

        $res = $this->getJson(route('ajax.performance.kpis.list', ['position_id' => self::POS_FIELD_OFFICER]))->assertOk();

        $this->assertSame(['rent_collection_rate', null], array_column($res->json('kpis'), 'measure_key'));
        $this->assertSame('Rent collection rate', $res->json('kpis.0.measure_label'));
        $this->assertSame(98.0, (float) $res->json('kpis.0.target_value'));
        $keys = array_column($res->json('measures'), 'key');
        $this->assertSame(array_keys(PerformanceMeasures::catalogue()), $keys);
    }

    public function test_copying_criteria_carries_the_measure_and_target(): void
    {
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 96])->assertOk();

        $this->postJson(route('ajax.performance.kpis.copy'), ['from_position_id' => self::POS_FIELD_OFFICER, 'to_position_id' => self::POS_ZONE_MANAGER])->assertOk()->assertJsonPath('copied', 1);

        $copy = PerformanceKpi::where('position_id', self::POS_ZONE_MANAGER)->firstOrFail();
        $this->assertSame('rent_collection_rate', $copy->measure_key);
        $this->assertSame(96.0, $copy->target_value);
    }

    public function test_the_page_still_opens_and_only_for_hr(): void
    {
        $this->get(route('performance.kpis'))->assertOk()->assertSee('Measured by', false)->assertSee('pkStarters', false);

        $this->actingAs($this->userFor(10, []));
        $this->postJson(route('ajax.performance.kpis.store'), ['position_id' => 3, 'name' => 'X', 'measure_key' => 'rent_collection_rate'])->assertForbidden();
        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => 3])->assertForbidden();
    }

    // ── a published cycle keeps them ──────────────────────────────────────

    public function test_a_cycle_copies_the_measure_and_target_into_each_review(): void
    {
        $this->add(['measure_key' => 'rent_collection_rate', 'target_value' => 96, 'weight' => 100])->assertOk();
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);

        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());

        $item = PerformanceReview::where('staff_id', 10)->firstOrFail()->items()->firstOrFail();
        $this->assertSame('rent_collection_rate', $item->measure_key);
        $this->assertSame(96.0, $item->target_value);
    }

    // ── starter criteria ──────────────────────────────────────────────────

    private function loadStarters(): void
    {
        (new PerformanceStarterKpisSeeder)->run();
    }

    public function test_starters_are_loaded_switched_off_and_marked(): void
    {
        $this->loadStarters();

        $this->assertGreaterThan(0, PerformanceKpi::count());
        $this->assertSame(0, PerformanceKpi::where('is_active', true)->count(), 'nothing is on until HR switches it on');
        $this->assertSame(PerformanceKpi::count(), PerformanceKpi::where('is_starter', true)->count());
        $this->assertSame(0, PerformanceKpi::whereNotNull('created_by')->count());
    }

    public function test_every_position_gets_a_set_that_totals_one_hundred_with_real_measures(): void
    {
        $this->loadStarters();

        foreach (Position::all() as $position) {
            $total = (float) PerformanceKpi::where('position_id', $position->id)->sum('weight');
            $this->assertEqualsWithDelta(100.0, $total, 0.001, $position->position_name.' totals '.$total);
        }
        foreach (PerformanceKpi::whereNotNull('measure_key')->get() as $kpi) {
            $this->assertTrue(PerformanceMeasures::exists($kpi->measure_key), $kpi->name);
            $this->assertNotNull($kpi->target_value, $kpi->name.' has a measure and needs a target');
            $this->assertLessThanOrEqual(100, $kpi->target_value);
        }
        foreach (PerformanceKpi::whereNull('measure_key')->get() as $kpi) {
            $this->assertNull($kpi->target_value, $kpi->name);
        }
    }

    public function test_every_set_in_the_seeder_totals_one_hundred_and_has_no_repeated_names(): void
    {
        foreach (PerformanceStarterKpisSeeder::templates() as $key => $rows) {
            $this->assertEqualsWithDelta(100.0, array_sum(array_column($rows, 2)), 0.001, $key);
            $names = array_map(fn ($row) => mb_strtolower($row[0]), $rows);
            $this->assertSame($names, array_values(array_unique($names)), $key.' repeats a name');
            foreach ($rows as $row) {
                $this->assertNotSame('', $row[1], $row[0].' needs a description');
                $this->assertTrue($row[3] === null || PerformanceMeasures::exists($row[3]), $row[0]);
            }
        }
    }

    public function test_each_real_position_gets_the_right_set(): void
    {
        $for = fn (string $name) => PerformanceStarterKpisSeeder::templateKeyFor($name);

        $this->assertSame('field_officer', $for('Field Officers'));
        $this->assertSame('field_officer', $for('Senior Field Officers'));
        foreach (['Zone Managers', 'ZONE SUPERVISOR', 'FIELD MANAGER', 'TRAINEE FIELD MANAGER'] as $name) {
            $this->assertSame('zone_lead', $for($name), $name);
        }
        $this->assertSame('property_management', $for('PROPERTY MANAGER'));
        $this->assertSame('property_management', $for('ASSISTANT PROPERTY MANAGER'));
        foreach (['Accountant', 'CHIEF ACCOUNTANT', 'ACCOUNTS ASSISTANT', 'ACCOUNTS TECHNICIAN'] as $name) {
            $this->assertSame('accounts', $for($name), $name);
        }
        $this->assertSame('hr_operations', $for('Operations & HR Manager'));
        $this->assertSame('audit', $for('Audit Assistant'));
        $this->assertSame('audit', $for('Internal Auditor'));
        $this->assertSame('qa_valuation', $for('QA & Valuation Manager'));
        $this->assertSame('it_support', $for('IT Support Officer'));
        $this->assertSame('management', $for('MANAGING DIRECTOR'));
        $this->assertSame('management', $for('Board Members'));
        foreach (['Caretaker & General Duties Officer', 'Cleaner & General Duties Officer', 'Security Guard'] as $name) {
            $this->assertSame('support_staff', $for($name), $name);
        }
        foreach (['SECRETARY', 'CLERICAL OFFICER', 'OFFICE ASSISTANT', 'Admin Assistant', 'Senior Admin Assistant', 'Something New'] as $name) {
            $this->assertSame('office_support', $for($name), $name);
        }
    }

    public function test_field_officers_are_measured_by_collection_and_occupancy(): void
    {
        $this->loadStarters();

        $kpis = PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->orderBy('sort_order')->get();
        $this->assertSame(['rent_collection_rate' => 98.0, 'occupancy_rate' => 95.0, 'expired_lease_share' => 0.0, 'absenteeism_rate' => 3.0],
            $kpis->whereNotNull('measure_key')->pluck('target_value', 'measure_key')->all());
        $this->assertSame(range(1, $kpis->count()), $kpis->pluck('sort_order')->all());
    }

    public function test_a_position_that_already_has_criteria_is_left_alone_and_running_again_adds_nothing(): void
    {
        $this->criteria(self::POS_ACCOUNTANT, [['Quality of work', 100]]);

        $this->loadStarters();
        $count = PerformanceKpi::count();

        $this->assertSame(1, PerformanceKpi::where('position_id', self::POS_ACCOUNTANT)->count(), 'what HR wrote is untouched');
        $this->assertTrue(PerformanceKpi::where('position_id', self::POS_ACCOUNTANT)->firstOrFail()->is_active);

        $this->loadStarters();
        $this->assertSame($count, PerformanceKpi::count());
    }

    public function test_an_inactive_position_and_the_test_position_get_nothing(): void
    {
        DB::table('sys_set_staff_positions')->insert([['id' => 90, 'position_name' => 'test', 'is_active' => 1], ['id' => 91, 'position_name' => 'Retired Post', 'is_active' => 0]]);

        $this->loadStarters();

        $this->assertSame(0, PerformanceKpi::whereIn('position_id', [90, 91])->count());
    }

    public function test_loading_starters_does_not_put_anyone_into_a_cycle(): void
    {
        $this->loadStarters();

        $preview = app(PerformanceCycleService::class)->preview($this->draftCycle());

        $this->assertSame([], $preview['include']);
        $this->assertNotEmpty($preview['exclude']);
        $this->assertSame(['No criteria set up for this position'], array_values(array_unique(array_filter(array_column($preview['exclude'], 'reason'), fn ($reason) => $reason !== 'No position'))));
    }

    public function test_positions_list_counts_the_starters_waiting(): void
    {
        $this->loadStarters();

        $rows = collect($this->getJson(route('ajax.performance.positions'))->assertOk()->json('positions'))->keyBy('id');

        $this->assertSame(PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->count(), $rows[self::POS_FIELD_OFFICER]['starter_off']);
        $this->assertSame(0, $rows[self::POS_FIELD_OFFICER]['kpi_count']);
    }

    public function test_switching_on_a_positions_starters_puts_its_staff_into_the_next_cycle(): void
    {
        $this->loadStarters();
        $count = PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->count();

        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => self::POS_FIELD_OFFICER])
            ->assertOk()->assertJsonPath('count', $count);

        $this->assertSame($count, PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->where('is_active', true)->count());
        $this->assertSame(0, PerformanceKpi::where('position_id', self::POS_ACCOUNTANT)->where('is_active', true)->count(), 'other positions stay off');

        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        $preview = app(PerformanceCycleService::class)->preview($this->draftCycle());
        $this->assertSame([], $preview['weight_problems'], 'a starter set is ready to publish');
        $this->assertSame([10, 11, 12], array_column($preview['include'], 'staff_id'));
    }

    public function test_starters_are_not_switched_on_over_criteria_that_are_already_on(): void
    {
        $this->loadStarters();
        $kpi = PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->firstOrFail();
        $kpi->update(['is_active' => true]);

        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => self::POS_FIELD_OFFICER])
            ->assertStatus(422)->assertJsonPath('success', false);

        $this->assertSame(1, PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->where('is_active', true)->count());
    }

    public function test_switching_on_needs_a_real_position_with_starters_waiting(): void
    {
        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), [])->assertStatus(422)->assertJsonValidationErrors('position_id');
        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => 999])->assertStatus(422)->assertJsonValidationErrors('position_id');
        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => self::POS_FIELD_OFFICER])->assertStatus(422)
            ->assertJsonPath('error', 'This position has no starter criteria waiting.');
    }

    public function test_a_switched_on_starter_can_be_edited_like_any_other(): void
    {
        $this->loadStarters();
        $this->postJson(route('ajax.performance.kpis.switch_on_starters'), ['position_id' => self::POS_FIELD_OFFICER])->assertOk();
        $kpi = PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->where('measure_key', 'rent_collection_rate')->firstOrFail();

        $this->postJson(route('ajax.performance.kpis.update', $kpi->id), ['name' => $kpi->name, 'weight' => 30, 'measure_key' => 'rent_collection_rate', 'target_value' => 95])->assertOk();

        $kpi->refresh();
        $this->assertSame(95.0, $kpi->target_value);
        $this->assertTrue($kpi->is_starter, 'it stays marked as a starter');
    }
}
