<?php

namespace Tests\Feature;

use App\Models\PerformanceKpi;
use App\Models\PerformanceReview;
use App\Services\Performance\PerformanceCycleService;
use App\Services\Performance\PerformanceMeasures;
use App\Services\Performance\PerformanceReviewPresenter;
use App\Services\Performance\PerformanceReviewService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsMeasureSourceTables;
use Tests\Concerns\BuildsPerformanceOrg;
use Tests\TestCase;

/**
 * Criteria measured by a figure the system works out (rent collection, occupancy, tickets and so on): what each figure is
 * worked out from, that it only counts the person's own records and the cycle's period, that no records mean "no data",
 * and the rating each figure suggests. See BuildsPerformanceOrg for the company; staff 10 and 11 are field officers with
 * a login (users 1010 and 1011), staff 12 has none. The cycle's period is 1 Jan to 31 Mar 2027 and "today" is 1 Jun 2027.
 */
class PerformanceMeasuresTest extends TestCase
{
    use BuildsPerformanceOrg;
    use BuildsMeasureSourceTables;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.prefix' => '', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->buildPerformanceSchema();
        $this->seedPerformanceOrg();
        $this->buildMeasureSourceTables();
        Carbon::setTestNow('2027-06-01 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function measures(): PerformanceMeasures
    {
        return app(PerformanceMeasures::class);
    }

    /** A published cycle in which the field officers have one criterion measured by $key, and the figure for staff $staffId. */
    private function figureFor(string $key, int $staffId, ?float $target = null): array
    {
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Measured', 'weight' => 100, 'sort_order' => 1, 'is_active' => true, 'measure_key' => $key, 'target_value' => $target]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());
        $review = PerformanceReview::where('staff_id', $staffId)->firstOrFail();
        $item = $review->items()->firstOrFail();
        $figures = $this->measures()->forReview($review);
        $this->assertArrayHasKey($item->id, $figures);

        return $figures[$item->id];
    }

    // ── the suggested rating ──────────────────────────────────────────────

    public function test_a_figure_at_the_target_suggests_ten_and_at_the_worst_suggests_one(): void
    {
        // More is better: collection, target 98, worst 80
        $this->assertSame(10, PerformanceMeasures::suggest('rent_collection_rate', 98, 98));
        $this->assertSame(10, PerformanceMeasures::suggest('rent_collection_rate', 100, 98));
        $this->assertSame(1, PerformanceMeasures::suggest('rent_collection_rate', 80, 98));
        $this->assertSame(1, PerformanceMeasures::suggest('rent_collection_rate', 40, 98));
        $this->assertSame(7, PerformanceMeasures::suggest('rent_collection_rate', 92, 98));

        // Less is better: absenteeism, target 3, worst 15
        $this->assertSame(10, PerformanceMeasures::suggest('absenteeism_rate', 0, 3));
        $this->assertSame(10, PerformanceMeasures::suggest('absenteeism_rate', 3, 3));
        $this->assertSame(1, PerformanceMeasures::suggest('absenteeism_rate', 15, 3));
        $this->assertSame(1, PerformanceMeasures::suggest('absenteeism_rate', 30, 3));
        $this->assertSame(8, PerformanceMeasures::suggest('absenteeism_rate', 6, 3));
    }

    public function test_a_target_set_beyond_the_usual_worst_still_gives_a_sensible_scale(): void
    {
        // HR sets a low target for collection (50): the scale moves down with it instead of everything scoring 10 or 1
        $this->assertSame(10, PerformanceMeasures::suggest('rent_collection_rate', 50, 50));
        $this->assertSame(1, PerformanceMeasures::suggest('rent_collection_rate', 25, 50));
        $this->assertGreaterThan(1, PerformanceMeasures::suggest('rent_collection_rate', 40, 50));
        $this->assertLessThan(10, PerformanceMeasures::suggest('rent_collection_rate', 40, 50));
        // A target of zero for a "less is better" figure: any leases past their end date lowers it
        $this->assertSame(10, PerformanceMeasures::suggest('expired_lease_share', 0, 0));
        $this->assertLessThan(10, PerformanceMeasures::suggest('expired_lease_share', 1, 0));
    }

    public function test_every_measure_has_what_the_kpis_page_needs(): void
    {
        foreach (PerformanceMeasures::options() as $option) {
            $this->assertNotSame('', $option['label']);
            $this->assertNotSame('', $option['help']);
            $this->assertContains($option['unit'], ['percent']);
            $this->assertIsBool($option['higher_is_better']);
            $this->assertNotEquals($option['target'], $option['worst'], $option['key'].' needs a scale');
            $this->assertTrue(PerformanceMeasures::exists($option['key']));
        }
        $this->assertFalse(PerformanceMeasures::exists('made_up'));
        $this->assertFalse(PerformanceMeasures::exists(''));
        $this->assertFalse(PerformanceMeasures::exists(null));
    }

    // ── rent collection ───────────────────────────────────────────────────

    public function test_rent_collection_counts_only_their_properties_and_the_period(): void
    {
        DB::table('sys_pm_properties')->insert([
            ['id' => 1, 'active' => 1, 'field_officer_id' => 10, 'zone_manager_id' => null],   // theirs, as the officer
            ['id' => 2, 'active' => 1, 'field_officer_id' => null, 'zone_manager_id' => 10],   // theirs, as the zone manager
            ['id' => 3, 'active' => 1, 'field_officer_id' => 11, 'zone_manager_id' => null],   // someone else's
            ['id' => 4, 'active' => 0, 'field_officer_id' => 10, 'zone_manager_id' => null],   // theirs but no longer active
        ]);
        DB::table('sys_pm_debtors_invoices')->insert([
            ['property_id' => 1, 'date_time' => '2027-02-10', 'total_amount' => 1000, 'current_balance' => 100],
            ['property_id' => 2, 'date_time' => '2027-03-31 15:00:00', 'total_amount' => 1000, 'current_balance' => 0],
            ['property_id' => 1, 'date_time' => '2026-12-31', 'total_amount' => 5000, 'current_balance' => 5000], // before the period
            ['property_id' => 1, 'date_time' => '2027-04-01', 'total_amount' => 5000, 'current_balance' => 5000], // after the period
            ['property_id' => 3, 'date_time' => '2027-02-10', 'total_amount' => 9000, 'current_balance' => 9000], // not theirs
            ['property_id' => 4, 'date_time' => '2027-02-10', 'total_amount' => 9000, 'current_balance' => 9000], // inactive
        ]);

        $figure = $this->figureFor('rent_collection_rate', 10, 98);

        $this->assertSame(95.0, $figure['value']);          // 2,000 invoiced, 100 owing
        $this->assertSame('95%', $figure['display']);
        $this->assertSame(98.0, $figure['target']);
        $this->assertSame('at least 98%', $figure['target_display']);
        $this->assertSame(PerformanceMeasures::suggest('rent_collection_rate', 95, 98), $figure['suggested']);
        $this->assertStringContainsString('2,000', $figure['note']);
        $this->assertStringContainsString('100', $figure['note']);
    }

    public function test_someone_with_no_properties_or_nothing_invoiced_has_no_data_never_zero(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 11]);

        // Staff 10 has no property at all
        $figure = $this->figureFor('rent_collection_rate', 10);
        $this->assertNull($figure['value']);
        $this->assertSame('No data', $figure['display']);
        $this->assertNull($figure['suggested']);
        $this->assertSame(PerformanceMeasures::FLAG_NONE, $figure['flag']);
        $this->assertStringContainsString('No properties', $figure['note']);
    }

    public function test_a_property_with_no_invoices_in_the_period_is_no_data(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        DB::table('sys_pm_debtors_invoices')->insert(['property_id' => 1, 'date_time' => '2026-06-01', 'total_amount' => 1000, 'current_balance' => 0]);

        $figure = $this->figureFor('rent_collection_rate', 10);

        $this->assertNull($figure['value']);
        $this->assertStringContainsString('Nothing was invoiced', $figure['note']);
    }

    public function test_a_credit_balance_never_pushes_collection_over_a_hundred(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        DB::table('sys_pm_debtors_invoices')->insert(['property_id' => 1, 'date_time' => '2027-02-10', 'total_amount' => 1000, 'current_balance' => -250]);

        $this->assertSame(100.0, $this->figureFor('rent_collection_rate', 10)['value']);
    }

    // ── occupancy and leases ──────────────────────────────────────────────

    public function test_occupancy_counts_a_unit_with_an_active_lease_once(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        DB::table('sys_pm_units')->insert([['id' => 1, 'property_id' => 1], ['id' => 2, 'property_id' => 1], ['id' => 3, 'property_id' => 1], ['id' => 4, 'property_id' => 1], ['id' => 5, 'property_id' => 1], ['id' => 6, 'property_id' => 99]]);
        DB::table('sys_pm_lease_agreements')->insert([
            ['unit_id' => 1, 'property_id' => 1, 'current_status_id' => 1, 'lease_status' => 'Active'],
            ['unit_id' => 1, 'property_id' => 1, 'current_status_id' => 5, 'lease_status' => 'Active'],        // the same unit again: counted once
            ['unit_id' => 2, 'property_id' => 1, 'current_status_id' => 5, 'lease_status' => 'Vacating'],     // on its way out
            ['unit_id' => 3, 'property_id' => 1, 'current_status_id' => 2, 'lease_status' => 'Terminated'],   // ended
            ['unit_id' => 5, 'property_id' => 1, 'current_status_id' => 1, 'lease_status' => null],           // no lease status: still occupied
        ]);

        $figure = $this->figureFor('occupancy_rate', 10);

        $this->assertSame(40.0, $figure['value']);          // units 1 and 5 of 5 (unit 6 is on another property)
        $this->assertStringContainsString('2 of 5', $figure['note']);
    }

    public function test_leases_past_their_end_date_are_counted_unless_open_ended(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'zone_supervisor_id' => 10]);
        DB::table('sys_pm_lease_agreements')->insert([
            ['property_id' => 1, 'current_status_id' => 1, 'lease_status' => 'Active', 'date_end' => '2027-01-31', 'open_ended' => false],  // past its end: counted
            ['property_id' => 1, 'current_status_id' => 1, 'lease_status' => 'Active', 'date_end' => '2027-12-31', 'open_ended' => false],  // still running
            ['property_id' => 1, 'current_status_id' => 1, 'lease_status' => 'Active', 'date_end' => '2027-01-31', 'open_ended' => true],   // open-ended
            ['property_id' => 1, 'current_status_id' => 2, 'lease_status' => 'Terminated', 'date_end' => '2027-01-31', 'open_ended' => false], // not active: left out of both
        ]);

        $figure = $this->figureFor('expired_lease_share', 10, 0);

        $this->assertEqualsWithDelta(33.33, $figure['value'], 0.01);   // 1 of 3 active leases
        $this->assertSame('at most 0%', $figure['target_display']);
        $this->assertLessThan(10, $figure['suggested']);
    }

    // ── tickets ───────────────────────────────────────────────────────────

    public function test_tickets_are_counted_once_their_time_is_up_or_they_are_done(): void
    {
        DB::table('cb_tickets')->insert([
            ['assigned_to' => 1010, 'created_at' => '2027-02-01', 'resolution_due' => '2027-02-03', 'resolved_at' => '2027-02-02'],   // on time
            ['assigned_to' => 1010, 'created_at' => '2027-02-02', 'resolution_due' => '2027-02-05', 'resolved_at' => '2027-02-08'],   // late
            ['assigned_to' => 1010, 'created_at' => '2027-02-03', 'resolution_due' => '2027-02-10', 'resolved_at' => null],           // open and overdue: a miss
            ['assigned_to' => 1010, 'created_at' => '2027-03-30', 'resolution_due' => '2027-12-01', 'resolved_at' => null],           // still within its time: not counted
            ['assigned_to' => 1010, 'created_at' => '2027-02-04', 'resolution_due' => null, 'resolved_at' => null],                    // no due time (a feature request): not counted
            ['assigned_to' => 1010, 'created_at' => '2026-11-04', 'resolution_due' => '2026-11-06', 'resolved_at' => '2026-11-05'],   // before the period
            ['assigned_to' => 1011, 'created_at' => '2027-02-01', 'resolution_due' => '2027-02-03', 'resolved_at' => '2027-02-02'],   // someone else's
        ]);

        $figure = $this->figureFor('ticket_resolution_rate', 10, 95);

        $this->assertEqualsWithDelta(33.33, $figure['value'], 0.01);   // 1 of 3 counted
        $this->assertStringContainsString('1 of 3', $figure['note']);
    }

    public function test_the_response_figure_uses_the_answered_time(): void
    {
        DB::table('cb_tickets')->insert([
            ['assigned_to' => 1010, 'created_at' => '2027-02-01', 'response_due' => '2027-02-01 12:00:00', 'answered_at' => '2027-02-01 10:00:00'],
            ['assigned_to' => 1010, 'created_at' => '2027-02-02', 'response_due' => '2027-02-02 12:00:00', 'answered_at' => '2027-02-02 15:00:00'],
        ]);

        $this->assertSame(50.0, $this->figureFor('ticket_response_rate', 10)['value']);
    }

    public function test_someone_without_a_login_has_no_tickets_to_measure(): void
    {
        DB::table('cb_tickets')->insert(['assigned_to' => 1010, 'created_at' => '2027-02-01', 'resolution_due' => '2027-02-03', 'resolved_at' => '2027-02-02']);

        $figure = $this->figureFor('ticket_resolution_rate', 12);   // staff 12 has no login

        $this->assertNull($figure['value']);
        $this->assertStringContainsString('no login', $figure['note']);
    }

    // ── training ──────────────────────────────────────────────────────────

    public function test_training_attendance_is_attended_over_invited_in_the_period(): void
    {
        DB::table('training_sessions')->insert([['id' => 1, 'scheduled_at' => '2027-01-15 09:00:00'], ['id' => 2, 'scheduled_at' => '2027-02-15 09:00:00'], ['id' => 3, 'scheduled_at' => '2027-05-01 09:00:00']]);
        DB::table('training_session_attendees')->insert([
            ['training_session_id' => 1, 'staff_id' => 10, 'attended_at' => '2027-01-15 09:05:00'],
            ['training_session_id' => 2, 'staff_id' => 10, 'attended_at' => null],
            ['training_session_id' => 3, 'staff_id' => 10, 'attended_at' => null],                      // outside the period
            ['training_session_id' => 1, 'staff_id' => 11, 'attended_at' => '2027-01-15 09:05:00'],     // someone else
        ]);

        $figure = $this->figureFor('training_attendance_rate', 10);

        $this->assertSame(50.0, $figure['value']);
        $this->assertStringContainsString('1 of 2', $figure['note']);
    }

    public function test_nobody_invited_to_training_is_no_data(): void
    {
        $figure = $this->figureFor('training_attendance_rate', 11);

        $this->assertNull($figure['value']);
        $this->assertStringContainsString('Not invited', $figure['note']);
    }

    // ── attendance ────────────────────────────────────────────────────────

    public function test_absenteeism_without_attendance_records_is_no_data_never_fully_absent(): void
    {
        $figure = $this->figureFor('absenteeism_rate', 10);

        $this->assertNull($figure['value']);
        $this->assertStringContainsString('No attendance records', $figure['note']);
    }

    // ── what reaches a review ─────────────────────────────────────────────

    public function test_only_measured_criteria_are_returned_and_an_empty_target_uses_the_usual_one(): void
    {
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Plain rating', 'weight' => 50, 'sort_order' => 1, 'is_active' => true]);
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 50, 'sort_order' => 2, 'is_active' => true, 'measure_key' => 'rent_collection_rate']);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());
        $review = PerformanceReview::where('staff_id', 10)->firstOrFail();

        $figures = $this->measures()->forReview($review);

        $this->assertCount(1, $figures);
        $plain = $review->items()->where('name', 'Plain rating')->firstOrFail();
        $measured = $review->items()->where('name', 'Collection')->firstOrFail();
        $this->assertArrayNotHasKey($plain->id, $figures);
        $this->assertSame(98.0, $figures[$measured->id]['target']);   // the measure's usual target
    }

    public function test_a_published_review_keeps_the_measure_and_target_it_was_made_with(): void
    {
        $kpi = PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 100, 'sort_order' => 1, 'is_active' => true, 'measure_key' => 'rent_collection_rate', 'target_value' => 90]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());

        // HR changes the criterion afterwards: the published review is not affected
        $kpi->update(['measure_key' => 'occupancy_rate', 'target_value' => 70]);

        $item = PerformanceReview::where('staff_id', 10)->firstOrFail()->items()->firstOrFail();
        $this->assertSame('rent_collection_rate', $item->measure_key);
        $this->assertSame(90.0, $item->target_value);
    }

    public function test_a_plain_criterion_has_no_measure_or_target_on_the_review(): void
    {
        $this->criteria(self::POS_FIELD_OFFICER);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());

        $item = PerformanceReview::where('staff_id', 10)->firstOrFail()->items()->firstOrFail();
        $this->assertNull($item->measure_key);
        $this->assertNull($item->target_value);
    }

    public function test_the_figures_are_kept_with_the_records_when_the_supervisor_rates(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        DB::table('sys_pm_debtors_invoices')->insert(['property_id' => 1, 'date_time' => '2027-02-10', 'total_amount' => 1000, 'current_balance' => 200]);
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 100, 'sort_order' => 1, 'is_active' => true, 'measure_key' => 'rent_collection_rate', 'target_value' => 98]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());
        $review = PerformanceReview::where('staff_id', 10)->firstOrFail();
        $item = $review->items()->firstOrFail();

        $service = app(PerformanceReviewService::class);
        $review = $service->saveSelf($review, $this->userFor(10), [$item->id => ['rating' => 8, 'comment' => null]], null, true);
        $review = $this->holdMeeting($review);
        $review = $service->saveSupervisor($review, $this->userFor(2), [$item->id => ['rating' => 7, 'comment' => null]], null, true);

        $kept = $review->metrics['measures'][$item->id];
        $this->assertEqualsWithDelta(80.0, $kept['value'], 0.001);   // kept as JSON, so a whole number may come back without its decimal
        $this->assertSame('rent_collection_rate', $kept['key']);
        $this->assertSame(PerformanceMeasures::suggest('rent_collection_rate', 80, 98), $kept['suggested']);

        // Once finalised, the review shows the figures as they were then, even if the invoices change afterwards
        $review = $service->saveHr($review, $this->hrUser(), [$item->id => ['rating' => 7, 'comment' => null]], 'Done', true);
        DB::table('sys_pm_debtors_invoices')->update(['current_balance' => 0]);
        $shown = app(PerformanceReviewPresenter::class)->show($this->hrUser(), $review->refresh());
        $this->assertEqualsWithDelta(80.0, $shown['items'][0]['measure']['value'], 0.001);
    }

    public function test_the_supervisor_and_hr_see_the_figure_but_the_staff_member_does_not(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        DB::table('sys_pm_debtors_invoices')->insert(['property_id' => 1, 'date_time' => '2027-02-10', 'total_amount' => 1000, 'current_balance' => 0]);
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 100, 'sort_order' => 1, 'is_active' => true, 'measure_key' => 'rent_collection_rate', 'target_value' => 98]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());
        $review = PerformanceReview::where('staff_id', 10)->firstOrFail();
        $presenter = app(PerformanceReviewPresenter::class);

        $staff = $presenter->show($this->userFor(10), $review);
        $this->assertArrayNotHasKey('measure', $staff['items'][0]);
        $this->assertArrayNotHasKey('metrics', $staff);

        $hr = $presenter->show($this->hrUser(), $review);
        $this->assertSame(100.0, $hr['items'][0]['measure']['value']);
        $this->assertSame(10, $hr['items'][0]['measure']['suggested']);

        $review = app(PerformanceReviewService::class)->saveSelf($review, $this->userFor(10), [$review->items()->firstOrFail()->id => ['rating' => 8, 'comment' => null]], null, true);
        $review = $this->holdMeeting($review);
        $supervisor = $presenter->show($this->userFor(2), $review);
        $this->assertSame(100.0, $supervisor['items'][0]['measure']['value']);
    }

    public function test_a_fault_in_working_a_figure_out_never_stops_the_review_opening(): void
    {
        DB::table('sys_pm_properties')->insert(['id' => 1, 'active' => 1, 'field_officer_id' => 10]);
        PerformanceKpi::create(['position_id' => self::POS_FIELD_OFFICER, 'name' => 'Collection', 'weight' => 100, 'sort_order' => 1, 'is_active' => true, 'measure_key' => 'rent_collection_rate', 'target_value' => 98]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 2);
        $this->nameSupervisor(12, 2);
        app(PerformanceCycleService::class)->publish($this->draftCycle(), $this->hrUser());
        $review = PerformanceReview::where('staff_id', 10)->firstOrFail();
        Schema::drop('sys_pm_debtors_invoices');   // the invoices table is gone

        $shown = app(PerformanceReviewPresenter::class)->show($this->hrUser(), $review);

        $this->assertNull($shown['items'][0]['measure']['value']);
        $this->assertSame('No data', $shown['items'][0]['measure']['display']);
    }
}
