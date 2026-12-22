<?php

namespace Tests\Feature;

use App\Http\Middleware\AccessChecker;
use App\Http\Middleware\OneLogin;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Services\Performance\PerformanceAnalysis;
use App\Services\Performance\PerformanceCycleService;
use App\Services\Performance\PerformanceException;
use App\Services\Performance\PerformanceMeetingService;
use App\Services\Performance\PerformanceReviewService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\BuildsPerformanceOrg;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The analysis of performance, quantitative and qualitative, for one employee and for the company. See BuildsPerformanceOrg: field officers
 * 10 and 11 (supervised by 2 and 3), accountant 21 (supervised by 20), HR is user 1060 (staff 60). Each criterion weighs the same.
 */
class PerformanceAnalysisTest extends TestCase
{
    use BuildsPerformanceOrg;
    use RendersPagesWithPlainLayout;

    private const SECTIONS = [
        'goals' => ['notes' => "- Reports in by the 5th\n2) Fill vacant units within 30 days", 'approved' => true],
        'training_needs' => ['notes' => 'Report writing course', 'approved' => true],
        'skill_gaps' => ['notes' => 'Planning of month-end work.'],
    ];

    private PerformanceCycle $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true); // starts a fresh in-memory database, so it comes first
        $this->buildPerformanceSchema();
        (require database_path('migrations/2026_12_16_110000_add_performance_analysis.php'))->up();
        Schema::create('sys_set_departments', function (Blueprint $t) { $t->id(); $t->string('department_name'); });
        $this->seedPerformanceOrg();
        DB::table('sys_set_departments')->insert([['id' => 1, 'department_name' => 'Property'], ['id' => 2, 'department_name' => 'Accounts']]);
        DB::table('sys_staff')->whereIn('id', [10, 11, 12])->update(['department_id' => 1]);
        DB::table('sys_staff')->where('id', 21)->update(['department_id' => 2]);
        $this->nameSupervisor(10, 2);
        $this->nameSupervisor(11, 3);
        $this->first = $this->publishedCycle();
    }

    protected function tearDown(): void
    {
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function analysis(): PerformanceAnalysis
    {
        return app(PerformanceAnalysis::class);
    }

    private function ratings(PerformanceReview $review, array $values): array
    {
        $out = [];
        foreach ($review->items()->get() as $index => $item) {
            $out[$item->id] = ['rating' => $values[$index], 'comment' => "comment {$values[$index]}"];
        }

        return $out;
    }

    /** A review taken all the way to finalised: self, the joint meeting with its notes, the supervisor and HR. */
    private function finalised(PerformanceCycle $cycle, int $staffId, array $self, array $sup, array $hr, array $sections = [], array $skills = []): PerformanceReview
    {
        $reviews = app(PerformanceReviewService::class);
        $meetings = app(PerformanceMeetingService::class);
        $review = PerformanceReview::where('cycle_id', $cycle->id)->where('staff_id', $staffId)->firstOrFail();
        $review = $reviews->saveSelf($review, $this->userFor($staffId), $this->ratings($review, $self), 'My own words', true);
        $options = $meetings->options($review);
        $meeting = $meetings->schedule($review, $this->hrUser(), 'review', [
            'scheduled_at' => '2027-02-01 10:00', 'venue' => 'Boardroom', 'hr_user_id' => $options['hr'][0]['user_id'], 'committee_staff_ids' => [$options['committee'][0]['staff_id']],
        ]);
        $everyone = $meeting->attendees()->pluck('id')->mapWithKeys(fn ($id) => [$id => 1])->all();
        $supervisor = $this->userFor((int) $review->supervisor_staff_id);
        $meetings->record($review->refresh(), $supervisor, $everyone, $sections + ['performance_feedback' => ['notes' => 'Strong with tenants.']], [], $skills);
        $review = $reviews->saveSupervisor($review->refresh(), $supervisor, $this->ratings($review, $sup), 'Supervisor words', true);

        return $reviews->saveHr($review, $this->hrUser(), $this->ratings($review, $hr), 'HR words', true)->refresh();
    }

    /** Field officer 10 finalised at 7.0 with meeting notes, 11 at 5.0, accountant 21 at 9.5; officer 12 not started. */
    private function firstCycleDone(): PerformanceReview
    {
        $felix = $this->finalised($this->first, 10, [9, 9], [7, 5], [8, 6], self::SECTIONS, ['Report writing', 'Time management', 'Not on the list']);
        $this->finalised($this->first, 11, [6, 6], [5, 5], [5, 5], [], ['Report writing']);
        $this->finalised($this->first, 21, [9, 9], [10, 9], [10, 9]);

        return $felix;
    }

    private function secondCycle(): PerformanceCycle
    {
        $cycle = $this->draftCycle('Q2 2027');
        $cycle->update(['period_start' => '2027-04-01', 'period_end' => '2027-06-30', 'deadline' => '2027-07-31']);
        app(PerformanceCycleService::class)->publish($cycle, $this->hrUser());

        return $cycle->refresh();
    }

    private function refused(callable $do): PerformanceException
    {
        try {
            $do();
        } catch (PerformanceException $exception) {
            return $exception;
        }
        $this->fail('Expected a refusal.');
    }

    // ── levels ──────────────────────────────────────────────────────────

    public function test_a_score_falls_into_a_level_and_hr_can_change_where_each_starts(): void
    {
        foreach ([[9.5, 'outstanding'], [9.0, 'outstanding'], [7.0, 'good'], [6.73, 'meets'], [5.5, 'meets'], [4.0, 'needs'], [3.99, 'poor']] as [$score, $level]) {
            $this->assertSame($level, $this->analysis()->levelOf($score)['key'], "{$score}");
        }
        $this->assertNull($this->analysis()->levelOf(null));

        $this->analysis()->saveLevels(['outstanding' => 9.5, 'good' => 8, 'meets' => 6, 'needs' => 4]);
        $this->assertSame('meets', $this->analysis()->levelOf(7.0)['key']);
        $this->assertStringContainsString('lower than the one above', $this->refused(fn () => $this->analysis()->saveLevels(['outstanding' => 8, 'good' => 8, 'meets' => 6, 'needs' => 4]))->getMessage());
    }

    // ── one employee ────────────────────────────────────────────────────

    public function test_hr_gets_the_numbers_and_the_words_of_one_finalised_review(): void
    {
        $review = $this->firstCycleDone();

        $data = $this->analysis()->employee($this->hrUser(), $review);

        $this->assertSame([7.0, 'good', 9.0, 6.0, null], [$data['score'], $data['level']['key'], $data['selfScore'], $data['supervisorScore'], $data['change']]);
        $this->assertSame(['Attendance', 'Quality of work'], $data['criteria']->pluck('name')->all());
        $this->assertSame([1, 3], $data['criteria']->pluck('gap')->all());
        $this->assertSame(['Attendance'], $data['strengths']->pluck('name')->all());
        $this->assertSame(['Quality of work'], $data['weakest']->pluck('name')->all());
        $this->assertSame(['Employee' => 'comment 9', 'Supervisor' => 'comment 5', 'HR' => 'comment 6'], $data['weakest'][0]['comments']);
        $this->assertSame('Strong with tenants.', $data['meeting']['feedback']);
        $this->assertSame(['Report writing', 'Time management'], $data['skills'], 'only skills on the list are kept');
        $this->assertSame(['Reports in by the 5th', 'Fill vacant units within 30 days'], $data['goals']->pluck('text')->all());
        $this->assertSame(['Report writing course'], $data['training']->pluck('text')->all());
        $this->assertNotEmpty($data['records'], 'the attendance and leave figures kept with the review');
        $this->assertSame('Zane Zonemanager', $data['supervisorName']);
        $this->assertCount(1, $data['trend']);
    }

    public function test_the_employee_sees_their_own_analysis_without_what_is_kept_from_them(): void
    {
        $review = $this->firstCycleDone();
        $this->analysis()->setHrAnalysis($this->hrUser(), $review, 'Keep an eye on report dates.', 'training');

        $own = $this->analysis()->employee($this->userFor(10), $review->refresh());
        $supervisor = $this->analysis()->employee($this->userFor(2), $review);
        $hr = $this->analysis()->employee($this->hrUser(), $review);

        $this->assertSame([null, [], null, null, false], [$own['supervisorName'], $own['records'], $own['hrAnalysis'], $own['recommendation'], $own['canEdit']]);
        $this->assertSame(7.0, $own['score']);
        $this->assertNotEmpty($supervisor['records']);
        $this->assertNull($supervisor['hrAnalysis'], "HR's note is for HR");
        $this->assertTrue($supervisor['canEdit']);
        $this->assertSame(['Keep an eye on report dates.', 'training'], [$hr['hrAnalysis'], $hr['recommendation']]);
    }

    public function test_others_get_nothing_and_an_unfinished_review_has_no_analysis(): void
    {
        $review = $this->firstCycleDone();
        $unfinished = PerformanceReview::where('staff_id', 12)->firstOrFail();

        $this->assertSame(403, $this->refused(fn () => $this->analysis()->employee($this->userFor(11), $review))->status(), 'a colleague');
        $this->assertSame(403, $this->refused(fn () => $this->analysis()->employee($this->userFor(3), $review))->status(), "another team's supervisor");
        $this->assertSame(422, $this->refused(fn () => $this->analysis()->employee($this->hrUser(), $unfinished))->status());
        $this->assertSame(403, $this->refused(fn () => $this->analysis()->setSkills($this->userFor(10), $review, ['Teamwork']))->status(), 'not on your own review');
        $this->assertSame(403, $this->refused(fn () => $this->analysis()->setHrAnalysis($this->userFor(2), $review, 'x', null))->status());
    }

    // ── follow-up and the second cycle ──────────────────────────────────

    public function test_training_and_goals_are_followed_up_and_last_cycles_goals_come_back(): void
    {
        $firstReview = $this->firstCycleDone();
        $training = $this->analysis()->followUps($firstReview, 'training')->first();
        $this->analysis()->setFollowUp($this->userFor(2), $firstReview, $firstReview->id, 'training', $training['hash'], 'done');
        $this->assertSame('Done', $this->analysis()->followUps($firstReview->refresh(), 'training')->first()['label']);
        $this->assertStringContainsString('not on this review', $this->refused(fn () => $this->analysis()->setFollowUp($this->hrUser(), $firstReview, $firstReview->id, 'goal', str_repeat('0', 40), 'met'))->getMessage());

        $second = $this->finalised($this->secondCycle(), 10, [9, 9], [9, 7], [9, 7]);
        $data = $this->analysis()->employee($this->hrUser(), $second);

        $this->assertSame([8.0, 7.0, 1.0], [$data['score'], $data['previousScore'], $data['change']]);
        $this->assertSame([7.0, 8.0], $data['trend']->pluck('score')->all());
        $this->assertCount(2, $data['lastGoals']);
        $goal = $data['lastGoals'][0];
        $this->analysis()->setFollowUp($this->userFor(2), $second, $goal['review_id'], 'goal', $goal['hash'], 'met');
        $this->assertSame('Met', $this->analysis()->employee($this->hrUser(), $second)['lastGoals'][0]['label']);

        $company = $this->analysis()->company($second->cycle);
        $this->assertSame([2, 1, 100], [$company['goals']['set'], $company['goals']['assessed'], $company['goals']['met']]);
        $this->assertSame([7.17, 8.0], $company['trend']->pluck('average')->all());
    }

    // ── the company ─────────────────────────────────────────────────────

    public function test_the_company_analysis_counts_levels_departments_criteria_skills_and_follow_up(): void
    {
        $this->firstCycleDone();

        $data = $this->analysis()->company($this->first);

        $this->assertSame([4, 3, 1, 7.17, 2, 1], [$data['total'], $data['finalised'], $data['open'], $data['average'], $data['goodOrBetter'], $data['needsOrPoor']]);
        $this->assertSame([1, 1, 0, 1, 0], array_values(array_column($data['distribution'], 'count')));
        $property = $data['byDepartment']->firstWhere('name', 'Property');
        $this->assertSame([2, 3, 6.0, 'Report writing'], [$property['reviewed'], $property['total'], $property['average'], $property['topSkill']]);
        $this->assertSame(9.5, $data['byDepartment']->firstWhere('name', 'Accounts')['average']);
        $this->assertSame('Quality of work', $data['weakestCriteria'][0]['name']);
        $this->assertSame(['Report writing' => 2, 'Time management' => 1], $data['skills']->all());
        $this->assertSame(['approved' => 1, 'total' => 1, 'done' => 0], $data['training']);
        $this->assertSame(2, $this->analysis()->company($this->first, 1)['finalised'], 'one department');
    }

    // ── the pages ───────────────────────────────────────────────────────

    private function signIn(?int $staffId, array $roles = []): void
    {
        $this->actingAs($this->userFor($staffId, $roles));
        $this->withoutMiddleware([AccessChecker::class, OneLogin::class]);
    }

    public function test_one_analysis_downloads_as_a_pdf_with_only_what_that_person_may_see(): void
    {
        $review = $this->firstCycleDone();
        $this->analysis()->setHrAnalysis($this->hrUser(), $review, 'Keep an eye on report dates.', 'training');
        $printed = fn ($viewer) => html_entity_decode(view('hr.performance.analysis.employee-pdf', $this->analysis()->employee($viewer, $review->refresh()) + ['printedBy' => 'x', 'printedAt' => now()])->render(), ENT_QUOTES);

        $hr = $printed($this->hrUser());
        foreach (['Felix Officer', 'Supervisor: Zane Zonemanager', '7.00', 'Good', 'Attendance and leave records', 'Strong with tenants.', 'comment 5', 'First review', 'Reports in by the 5th', 'Keep an eye on report dates.'] as $text) {
            $this->assertStringContainsString($text, $hr, $text);
        }
        $own = $printed($this->userFor(10));
        foreach (['Zane Zonemanager', 'Attendance and leave records', 'Keep an eye on report dates.'] as $text) {
            $this->assertStringNotContainsString($text, $own, $text);
        }

        $this->signIn(60, ['hr_manager']);
        $page = $this->get(route('performance.analysis.review', $review->id))->assertOk()->getContent();
        $this->assertStringContainsString(route('performance.analysis.review.pdf', $review->id), $page);
        $file = $this->get(route('performance.analysis.review.pdf', $review->id))->assertOk();
        $this->assertStringStartsWith('%PDF', $file->getContent());
        $this->assertStringContainsString('performance-analysis-felix-officer-2027-03-31.pdf', (string) $file->headers->get('content-disposition'));

        $this->signIn(10);
        $this->assertStringStartsWith('%PDF', $this->get(route('performance.analysis.review.pdf', $review->id))->assertOk()->getContent());
        $this->signIn(11);
        $this->get(route('performance.analysis.review.pdf', $review->id))->assertForbidden();
    }

    public function test_the_pages_open_for_the_right_people_and_show_both_kinds_of_analysis(): void
    {
        $review = $this->firstCycleDone();

        $this->signIn(60, ['hr_manager']);
        $employee = $this->get(route('performance.analysis.review', $review->id))->assertOk()->getContent();
        foreach (['QUANTITATIVE', 'QUALITATIVE', 'Felix Officer', '7.00 / 10', 'Good', 'Attendance and leave records', 'Strong with tenants.', 'Reports in by the 5th', "HR's analysis and recommendation"] as $text) {
            $this->assertStringContainsString($text, html_entity_decode($employee, ENT_QUOTES), $text);
        }
        $company = $this->get(route('performance.analysis.company'))->assertOk()->getContent();
        foreach (['3 of 4', '7.17', 'Property', 'Accounts', 'Quality of work', 'Report writing', 'How many staff are at each level', "HR's analysis for management"] as $text) {
            $this->assertStringContainsString($text, html_entity_decode($company, ENT_QUOTES), $text);
        }
        $this->assertStringStartsWith('%PDF', $this->get(route('performance.analysis.pdf'))->assertOk()->getContent());
        Excel::fake();
        $this->get(route('performance.analysis.excel'))->assertOk();
        Excel::assertDownloaded('performance-analysis-2027-03-31.xlsx');

        $this->post(route('performance.analysis.note'), ['cycle' => $this->first->id, 'management_analysis' => 'Time management is the weak spot.'])->assertSessionHas('success');
        $this->assertSame('Time management is the weak spot.', $this->first->refresh()->management_analysis);
        $this->post(route('performance.analysis.settings'), ['levels' => ['outstanding' => 9, 'good' => 8, 'meets' => 6, 'needs' => 4], 'skill_areas' => "Negotiation\nReport writing"])->assertSessionHas('success');
        $this->assertSame(['Negotiation', 'Report writing'], $this->analysis()->skillAreas());

        $this->signIn(10);
        $own = $this->get(route('performance.analysis.review', $review->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('Attendance and leave records', $own);
        $this->assertStringNotContainsString("HR's analysis and recommendation", html_entity_decode($own, ENT_QUOTES));
        $this->assertStringNotContainsString('Zane Zonemanager', $own, 'who the supervisor is stays hidden');
        $this->get(route('performance.analysis.company'))->assertForbidden();
        $this->post(route('performance.analysis.hr', $review->id), ['hr_analysis' => 'x'])->assertForbidden();

        $this->signIn(11);
        $this->get(route('performance.analysis.review', $review->id))->assertForbidden();
    }
}
