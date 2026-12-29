<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\PerformanceCycle;
use App\Models\PerformanceKpi;
use App\Services\Performance\PerformanceMeasures;
use App\Services\Performance\PerformanceWeights;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsMeasureSourceTables;
use Tests\Concerns\BuildsPerformanceOrg;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The criteria library with its preview, and sharing the weights out when a criterion is added: HR picks a criterion the system
 * already knows how to measure, sees the figures for the people in the position, and sets the weight; the others give way so the
 * position still totals 100%. Staff 10, 11 and 12 are field officers (position 3) in BuildsPerformanceOrg; staff 50 has left.
 */
class PerformanceKpiLibraryTest extends TestCase
{
    use BuildsMeasureSourceTables;
    use BuildsPerformanceOrg;
    use RendersPagesWithPlainLayout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        $this->buildPerformanceSchema();
        $this->seedPerformanceOrg();
        $this->buildMeasureSourceTables();
        $this->actingAs($this->userFor(60, ['hr_manager']));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
        Carbon::setTestNow('2027-06-01 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function add(array $extra = []): TestResponse
    {
        return $this->postJson(route('ajax.performance.kpis.store'), array_merge(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'New one', 'weight' => 10], $extra));
    }

    /** Switched-on criteria for the field officers: [name => weight]. */
    private function setUpWeights(array $weights): void
    {
        $order = 1;
        foreach ($weights as $name => $weight) {
            PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => $name, 'weight' => $weight, 'sort_order' => $order++, 'is_active' => true]);
        }
    }

    private function weights(): array
    {
        return PerformanceKpi::where('position_id', self::POS_FIELD_OFFICER)->orderBy('sort_order')->pluck('weight', 'name')->map(fn ($weight) => (float) $weight)->all();
    }

    // ── sharing weights out ───────────────────────────────────────────────

    public function test_weights_are_shared_in_proportion_and_always_add_up_exactly(): void
    {
        $this->assertSame([1 => 27.0, 2 => 18.0, 3 => 9.0, 4 => 13.5, 5 => 9.0, 6 => 9.0, 7 => 4.5], PerformanceWeights::share([1 => 30, 2 => 20, 3 => 10, 4 => 15, 5 => 10, 6 => 10, 7 => 5], 90));
        $this->assertEqualsWithDelta(100.0, array_sum(PerformanceWeights::share([1, 1, 1], 100)), 0.0001);
        $this->assertSame([33.34, 33.33, 33.33], array_values(PerformanceWeights::share([1, 1, 1], 100)), 'the leftover hundredth goes to the first of equals');
        $this->assertSame([36.0, 27.0, 18.0, 9.0], array_values(PerformanceWeights::share([40, 30, 20, 10], 90)));
        $this->assertSame([50.0, 50.0], array_values(PerformanceWeights::share([10, 10], 100)));
        $this->assertSame([50.0, 50.0], array_values(PerformanceWeights::share([0, 0], 100)));
        $this->assertSame([], PerformanceWeights::share([], 100));
    }

    public function test_nobody_is_shrunk_to_nothing_and_every_total_is_exact(): void
    {
        $tiny = PerformanceWeights::share([1000, 1, 1], 100);
        $this->assertEqualsWithDelta(100.0, array_sum($tiny), 0.0001);
        foreach ($tiny as $weight) {
            $this->assertGreaterThanOrEqual(0.01, $weight);
        }
        // A spread of awkward sets, in the same hundredths the database keeps
        mt_srand(7);
        for ($i = 0; $i < 200; $i++) {
            $set = array_map(fn () => mt_rand(1, 5000) / 100, range(1, mt_rand(1, 12)));
            $total = mt_rand(1, 9999) / 100;
            $shared = PerformanceWeights::share($set, $total);
            $this->assertEqualsWithDelta($total, array_sum($shared), 0.0001, json_encode([$set, $total]));
            $this->assertCount(count($set), $shared);
        }
    }

    public function test_the_php_and_browser_rules_give_the_same_answer(): void
    {
        // The same cases are in tests/Frontend/performance-weights.test.mjs
        $this->assertSame([27.0, 18.0, 9.0, 13.5, 9.0, 9.0, 4.5], array_values(PerformanceWeights::share([30, 20, 10, 15, 10, 10, 5], 90)));
        $this->assertSame([36.0, 27.0, 18.0, 9.0], array_values(PerformanceWeights::share([40, 30, 20, 10], 90)));
        $thirds = array_values(PerformanceWeights::share([1, 1, 1], 100));
        sort($thirds);
        $this->assertSame([33.33, 33.33, 33.34], $thirds);
    }

    // ── adding a criterion and sharing the rest out ───────────────────────

    public function test_adding_with_sharing_shrinks_the_others_so_the_total_stays_a_hundred(): void
    {
        $this->setUpWeights(['A' => 40, 'B' => 30, 'C' => 20, 'D' => 10]);

        $res = $this->add(['name' => 'Rent collection', 'weight' => 10, 'rebalance' => 1])->assertOk();

        $this->assertSame(['A' => 36.0, 'B' => 27.0, 'C' => 18.0, 'D' => 9.0, 'Rent collection' => 10.0], $this->weights());
        $this->assertEqualsWithDelta(100.0, array_sum($this->weights()), 0.0001);
        $this->assertStringContainsString('shared out', $res->json('message'));
    }

    public function test_adding_without_sharing_leaves_the_others_alone(): void
    {
        $this->setUpWeights(['A' => 60, 'B' => 40]);

        $this->add(['weight' => 10, 'rebalance' => 0])->assertOk();

        $this->assertSame(['A' => 60.0, 'B' => 40.0, 'New one' => 10.0], $this->weights());
    }

    public function test_sharing_only_touches_switched_on_criteria_of_that_position(): void
    {
        $this->setUpWeights(['A' => 50, 'B' => 50]);
        $off = PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Off one', 'weight' => 25, 'sort_order' => 9, 'is_active' => false]);
        $other = PerformanceKpi::create(['position_id' => self::POS_ACCOUNTANT, 'name' => 'Elsewhere', 'weight' => 80, 'sort_order' => 1, 'is_active' => true]);

        $this->add(['weight' => 20, 'rebalance' => 1])->assertOk();

        $this->assertSame(25.0, (float) $off->refresh()->weight, 'a switched-off criterion keeps its weight');
        $this->assertSame(80.0, (float) $other->refresh()->weight, 'another position is untouched');
        $this->assertSame(40.0, $this->weights()['A']);
        $this->assertSame(40.0, $this->weights()['B']);
    }

    public function test_sharing_with_nothing_switched_on_just_adds_it(): void
    {
        $this->add(['weight' => 100, 'rebalance' => 1])->assertStatus(422)->assertJsonValidationErrors('weight');
        $this->assertSame(0, PerformanceKpi::count());

        $this->add(['weight' => 40, 'rebalance' => 1])->assertOk();
        $this->assertSame(['New one' => 40.0], $this->weights());
    }

    public function test_a_weight_that_takes_everything_is_refused_when_sharing(): void
    {
        $this->setUpWeights(['A' => 100]);

        $this->add(['weight' => 100, 'rebalance' => 1])->assertStatus(422)->assertJsonValidationErrors('weight');

        $this->assertSame(['A' => 100.0], $this->weights(), 'nothing changed');
    }

    public function test_a_failed_add_does_not_leave_the_others_changed(): void
    {
        $this->setUpWeights(['A' => 60, 'B' => 40]);
        $this->add(['name' => '', 'weight' => 10, 'rebalance' => 1])->assertStatus(422);
        $this->add(['weight' => 10, 'measure_key' => 'made_up', 'rebalance' => 1])->assertStatus(422);

        $this->assertSame(['A' => 60.0, 'B' => 40.0], $this->weights());
    }

    // ── Balance to 100 ────────────────────────────────────────────────────

    public function test_balance_shares_the_switched_on_weights_out_to_a_hundred(): void
    {
        $this->setUpWeights(['A' => 30, 'B' => 30, 'C' => 60]);   // totals 120

        $res = $this->postJson(route('ajax.performance.kpis.balance'), ['position_id' => self::POS_FIELD_OFFICER])->assertOk();

        $this->assertSame(['A' => 25.0, 'B' => 25.0, 'C' => 50.0], $this->weights());
        $this->assertSame(3, $res->json('changed'));
    }

    public function test_balance_brings_a_light_set_up_too(): void
    {
        $this->setUpWeights(['A' => 10, 'B' => 20]);

        $this->postJson(route('ajax.performance.kpis.balance'), ['position_id' => self::POS_FIELD_OFFICER])->assertOk();

        $this->assertEqualsWithDelta(100.0, array_sum($this->weights()), 0.0001);
        $this->assertEqualsWithDelta(33.33, $this->weights()['A'], 0.01);
    }

    public function test_balance_says_so_when_it_already_totals_a_hundred_and_refuses_when_nothing_is_on(): void
    {
        $this->setUpWeights(['A' => 60, 'B' => 40]);
        $this->postJson(route('ajax.performance.kpis.balance'), ['position_id' => self::POS_FIELD_OFFICER])
            ->assertOk()->assertJsonPath('changed', 0)->assertJsonPath('message', 'The switched-on weights already total 100%.');

        $this->postJson(route('ajax.performance.kpis.balance'), ['position_id' => self::POS_ACCOUNTANT])->assertStatus(422)->assertJsonPath('success', false);
        $this->postJson(route('ajax.performance.kpis.balance'), [])->assertStatus(422)->assertJsonValidationErrors('position_id');
    }

    // ── the library ───────────────────────────────────────────────────────

    public function test_the_library_offers_every_measure_with_where_its_data_comes_from(): void
    {
        $res = $this->getJson(route('ajax.performance.kpis.library', ['position_id' => self::POS_FIELD_OFFICER]))->assertOk();

        $this->assertEqualsCanonicalizing(array_keys(PerformanceMeasures::catalogue()), array_column($res->json('entries'), 'key'));
        foreach ($res->json('entries') as $entry) {
            foreach (['name', 'description', 'pulls_from', 'label', 'unit'] as $field) {
                $this->assertNotEmpty($entry[$field] ?? null, $entry['key'].' needs '.$field);
            }
            $this->assertNotNull($entry['target'], $entry['key'].' needs a usual target (0 is one)');
            $this->assertIsBool($entry['already_added']);
        }
        $rent = collect($res->json('entries'))->firstWhere('key', 'rent_collection_rate');
        $this->assertSame('Rent collection', $rent['name']);
        $this->assertStringContainsString('Management', $rent['pulls_from']);
    }

    public function test_the_ones_that_suit_the_position_come_first(): void
    {
        // "Field Officer" is a field officer set: collection, occupancy, leases, returns ready on time and attendance (everyone) suit it
        $entries = $this->getJson(route('ajax.performance.kpis.library', ['position_id' => self::POS_FIELD_OFFICER]))->json('entries');
        $suggested = array_column(array_filter($entries, fn ($entry) => $entry['suggested']), 'key');
        $this->assertEqualsCanonicalizing(['rent_collection_rate', 'occupancy_rate', 'expired_lease_share', 'return_prepared_on_time', 'absenteeism_rate'], $suggested);
        $this->assertSame(array_fill(0, count($suggested), true), array_column(array_slice($entries, 0, count($suggested)), 'suggested'));

        // An accountant is not suggested the property measures, only the ones for everyone and the one for the Accounts team (returns paid on time)
        $accountant = $this->getJson(route('ajax.performance.kpis.library', ['position_id' => self::POS_ACCOUNTANT]))->json('entries');
        $this->assertSame(['absenteeism_rate', 'return_paid_on_time'], array_column(array_filter($accountant, fn ($entry) => $entry['suggested']), 'key'));
    }

    public function test_the_library_says_what_the_position_already_has(): void
    {
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 100, 'sort_order' => 1, 'is_active' => false, 'measure_key' => 'rent_collection_rate']);

        $entries = collect($this->getJson(route('ajax.performance.kpis.library', ['position_id' => self::POS_FIELD_OFFICER]))->json('entries'))->keyBy('key');

        $this->assertTrue($entries['rent_collection_rate']['already_added']);
        $this->assertFalse($entries['occupancy_rate']['already_added']);
    }

    public function test_the_library_needs_a_real_position_and_is_for_hr_only(): void
    {
        $this->getJson(route('ajax.performance.kpis.library'))->assertStatus(422);
        $this->getJson(route('ajax.performance.kpis.library', ['position_id' => 999]))->assertStatus(422);

        $this->actingAs($this->userFor(10, []));
        $this->getJson(route('ajax.performance.kpis.library', ['position_id' => 3]))->assertForbidden();
        $this->getJson(route('ajax.performance.kpis.preview', ['position_id' => 3, 'measure_key' => 'occupancy_rate']))->assertForbidden();
        $this->postJson(route('ajax.performance.kpis.balance'), ['position_id' => 3])->assertForbidden();
    }

    // ── the preview ───────────────────────────────────────────────────────

    private function preview(array $query = []): TestResponse
    {
        return $this->getJson(route('ajax.performance.kpis.preview', array_merge(['position_id' => self::POS_FIELD_OFFICER, 'measure_key' => 'rent_collection_rate'], $query)));
    }

    public function test_the_preview_shows_each_current_holders_figure_and_suggested_rating(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10, 'zone_manager_id' => null, 'zone_supervisor_id' => null]);
        DB::table('sys_pm_debtors_invoices')->insert(['property_id' => 1, 'date_time' => '2027-02-10', 'total_amount' => 1000, 'current_balance' => 100]);
        PerformanceCycle::create(['name' => 'Q1 2027', 'period_start' => '2027-01-01', 'period_end' => '2027-03-31', 'status' => PerformanceCycle::STATUS_CLOSED]);

        $res = $this->preview(['target_value' => 98])->assertOk();

        $this->assertStringContainsString('Q1 2027', $res->json('period'));
        $this->assertSame(3, $res->json('total'), 'the three field officers, not the one who left');
        $this->assertSame(1, $res->json('with_data'));
        $first = $res->json('rows.0');
        $this->assertSame(10, $first['staff_id'], 'the person who has properties comes first');
        $this->assertEqualsWithDelta(90.0, $first['value'], 0.001);
        $this->assertSame('at least 98%', $first['target_display']);
        $this->assertSame(PerformanceMeasures::suggest('rent_collection_rate', 90, 98), $first['suggested']);
        $this->assertNull($res->json('rows.1.value'));
        $this->assertSame('No data', $res->json('rows.1.display'));
    }

    public function test_the_preview_uses_the_usual_target_when_none_is_given_and_the_last_90_days_without_a_cycle(): void
    {
        $res = $this->preview()->assertOk();

        $this->assertSame('the last 90 days', $res->json('period'));
        $this->assertSame('at least 98%', $res->json('rows.0.target_display'));
    }

    public function test_the_preview_stops_at_the_limit_and_says_how_many_there_were(): void
    {
        foreach (range(100, 112) as $id) {
            DB::table('sys_staff')->insert(['id' => $id, 'full_names' => 'Officer '.$id, 'position_id' => self::POS_FIELD_OFFICER, 'current_status_id' => 1, 'staff_number' => 'S'.$id]);
        }

        $res = $this->preview()->assertOk();

        $this->assertSame(16, $res->json('total'));
        $this->assertSame(8, $res->json('shown'));
        $this->assertCount(8, $res->json('rows'));
    }

    public function test_a_position_nobody_holds_has_nothing_to_show_and_a_bad_measure_is_refused(): void
    {
        $res = $this->preview(['position_id' => self::POS_LONE])->assertOk();
        $this->assertSame(1, $res->json('total'));
        $this->assertSame(0, $res->json('with_data'), 'the one person in that position has no properties, so no data');

        DB::table('sys_set_staff_positions')->insert(['id' => 80, 'position_name' => 'Empty Post']);
        $empty = $this->preview(['position_id' => 80])->assertOk();
        $this->assertSame([], $empty->json('rows'));
        $this->assertSame(0, $empty->json('total'));

        $this->preview(['measure_key' => 'made_up'])->assertStatus(422)->assertJsonValidationErrors('measure_key');
        $this->preview(['measure_key' => ''])->assertStatus(422)->assertJsonValidationErrors('measure_key');
        $this->preview(['position_id' => 999])->assertStatus(422)->assertJsonValidationErrors('position_id');
        $this->preview(['target_value' => -5])->assertStatus(422)->assertJsonValidationErrors('target_value');
    }

    public function test_the_preview_never_writes_anything(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10, 'zone_manager_id' => null, 'zone_supervisor_id' => null]);
        $before = [PerformanceKpi::count(), DB::table('performance_review_items')->count(), DB::table('performance_reviews')->count()];

        $this->preview()->assertOk();

        $this->assertSame($before, [PerformanceKpi::count(), DB::table('performance_review_items')->count(), DB::table('performance_reviews')->count()]);
    }

    // ── the page ──────────────────────────────────────────────────────────

    public function test_the_page_has_the_library_the_rebalance_box_and_the_balance_button(): void
    {
        $this->get(route('performance.kpis'))->assertOk()
            ->assertSee('pkLibraryModal', false)->assertSee('pkRebalance', false)->assertSee('pkBalance', false)
            ->assertSee('pkPreviewBtn', false)->assertSee('Write my own criterion', false)
            ->assertSee(route('ajax.performance.kpis.library'), false)->assertSee(route('ajax.performance.kpis.preview'), false);
    }
}
