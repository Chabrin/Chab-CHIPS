<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ProbationReview;
use App\Models\User;
use App\Services\ProbationReviews;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsProbationTables;
use Tests\Concerns\RendersPagesWithPlainLayout;
use Tests\TestCase;

/**
 * The probation review pages (UAT A4): the open tasks, the review meeting and the three outcomes, who may do what, the confirmation letter,
 * the hand-over to Employee Termination, and the dashboard task.
 */
class ProbationReviewsHttpTest extends TestCase
{
    use BuildsProbationTables;
    use RendersPagesWithPlainLayout;

    private const HR = 101;
    private const ACCOUNTANT = 105;
    // The termination form a review leads to asks for its own permission too
    private const EVERYTHING = ['read_probation_reviews', 'update_probation_reviews', 'read_staff', 'create_employee_terminations'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlainLayout(true);
        File::put($this->plainLayoutFolder . '/layouts/main.blade.php', "@yield('styles')@yield('content')@yield('scripts')");
        $this->buildProbationTables(true);
        Storage::fake('local');
        $this->clock('2027-06-10 09:00:00');
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        $this->removePlainLayout();
        parent::tearDown();
    }

    private function actingWith(array $permissions, int $userId = self::HR): void
    {
        $user = \Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isAbleTo')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $user->id = $userId;
        $this->actingAs($user);
        $this->withoutMiddleware([\App\Http\Middleware\AccessChecker::class, \App\Http\Middleware\OneLogin::class]);
    }

    private function id(int $contractId): string
    {
        return Crypt::encrypt($contractId);
    }

    /** The response goes to that contract's review page. Links are encrypted afresh each time, so what the link names is compared, not its text. */
    private function assertGoesToTheReview($response, int $contractId): void
    {
        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('/hr/probation-reviews/', $location);
        $this->assertSame($contractId, Crypt::decrypt(urldecode(substr($location, strrpos($location, '/') + 1))));
    }

    private function pdf(string $name = 'form.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $name . uniqid('', true));
    }

    /** A probation (6 months from 1 Jan 2027, ending 30 June) with its review meeting set for 5 June: on 10 June the day has come but nobody has said it was held. */
    private function meetingDay(int $months = 6): int
    {
        $id = $this->contractWithProbation(1, '2027-01-01', $months);
        app(ProbationReviews::class)->scheduleMeeting(Contract::findOrFail($id), CarbonImmutable::parse('2027-06-05 10:00:00'), 'Boardroom', [1, 2], self::HR);

        return $id;
    }

    /** The same, with the meeting recorded as held (Mary and her boss, with the minutes), so a decision can be recorded. */
    private function readyToDecide(int $months = 6): int
    {
        $id = $this->meetingDay($months);
        app(ProbationReviews::class)->recordMeetingHeld(Contract::findOrFail($id), CarbonImmutable::parse('2027-06-05 10:00:00'), [1, 2], $this->pdf('minutes.pdf'), null, self::HR);

        return $id;
    }

    private function page(int $contractId): string
    {
        return $this->get(route('probation.show', $this->id($contractId)))->assertOk()->getContent();
    }

    // ── the list ────────────────────────────────────────────────────────

    public function test_the_list_shows_each_open_probation_with_where_it_stands_and_counts_in_the_tiles(): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->contractWithProbation(1, '2027-01-01', 6);   // ends 30 Jun: needs a meeting
        $this->contractWithProbation(3, '2026-11-01', 6);   // ended 30 Apr: overdue

        $html = $this->get(route('probation.index'))->assertOk()->getContent();

        $this->assertStringContainsString('MARY WANJIKU', $html);
        $this->assertStringContainsString('NO LOGIN PERSON', $html);
        $this->assertStringContainsString('Schedule the review meeting', $html);
        $this->assertStringContainsString('Overdue: no decision', $html);
        $this->assertLessThan(strpos($html, 'MARY WANJIKU'), strpos($html, 'NO LOGIN PERSON'), 'overdue first');
        $this->assertStringContainsString('days over', $html);
        $this->assertMatchesRegularExpression('#Overdue: no decision</div>\s*<div class="fw-semibold fs-5">1#', $html);
    }

    #[DataProvider('filters')]
    public function test_every_filter_opens(string $filter): void
    {
        $this->actingWith(self::EVERYTHING);
        $this->contractWithProbation(1, '2027-01-01', 6);

        $this->get(route('probation.index', ['filter' => $filter]))->assertOk();
    }

    public static function filters(): array
    {
        return array_map(fn ($filter) => [$filter], ['open', 'needs_meeting', 'meeting', 'overdue', 'decided', 'none']);
    }

    public function test_the_no_probation_recorded_list_and_the_decided_list_show_their_people(): void
    {
        $this->actingWith(self::EVERYTHING);
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 2, 'date_start' => '2027-03-01', 'current_status_id' => 5, 'position_id' => 11]);
        $decided = $this->readyToDecide();
        app(ProbationReviews::class)->confirm(Contract::findOrFail($decided), 'Good.', $this->pdf(), self::HR);

        $none = $this->get(route('probation.index', ['filter' => 'none']))->assertOk()->getContent();
        $this->assertStringContainsString('PETER BOSS', $none);
        $this->assertStringContainsString('Open the contract', $none);
        $done = $this->get(route('probation.index', ['filter' => 'decided']))->assertOk()->getContent();
        $this->assertStringContainsString('MARY WANJIKU', $done);
        $this->assertStringContainsString('Confirmed', $done);
    }

    // ── who may do what ─────────────────────────────────────────────────

    public function test_without_the_read_permission_nothing_can_be_opened(): void
    {
        $id = $this->contractWithProbation();
        $this->actingWith(['update_probation_reviews']);

        $this->get(route('probation.index'))->assertForbidden();
        $this->get(route('probation.show', $this->id($id)))->assertForbidden();
        $this->get(route('probation.letter', $this->id($id)))->assertForbidden();
    }

    public function test_someone_who_can_only_read_sees_the_review_but_has_no_forms_and_cannot_post(): void
    {
        $id = $this->readyToDecide();
        $this->actingWith(['read_probation_reviews']);

        $html = $this->page($id);
        $this->assertStringNotContainsString('Set the meeting', $html);
        $this->assertStringNotContainsString('Move the meeting', $html);
        $this->assertStringNotContainsString('Record the decision', $html);

        $this->post(route('probation.meeting', $this->id($id)), ['meeting_date' => '2027-06-20', 'meeting_time' => '10:00'])->assertForbidden();
        $this->post(route('probation.confirm', $this->id($id)), ['comments' => 'Fine.', 'evaluation' => $this->pdf()])->assertForbidden();
        $this->post(route('probation.extend', $this->id($id)), ['months' => 3])->assertForbidden();
        $this->post(route('probation.terminate', $this->id($id)), ['reasons' => 'Not suitable at all.'])->assertForbidden();
        $this->post(route('probation.meeting-held', $this->id($id)), ['held_date' => '2027-06-05', 'held_time' => '10:00', 'attendees' => [1], 'minutes' => $this->pdf(), 'confirmed' => 1])->assertForbidden();
        $this->post(route('probation.meeting-not-held', $this->id($id)), ['reason' => 'It was cancelled.'])->assertForbidden();
        $this->assertNull(ProbationReview::first()->outcome);
    }

    public function test_a_role_that_is_not_hr_or_directors_cannot_record_anything_even_with_the_permission(): void
    {
        $id = $this->readyToDecide();
        $this->actingWith(self::EVERYTHING, self::ACCOUNTANT);

        $html = $this->page($id);
        $this->assertStringNotContainsString('Record the decision', $html);
        $this->post(route('probation.confirm', $this->id($id)), ['comments' => 'Fine.', 'evaluation' => $this->pdf()])->assertForbidden();
        $this->assertNull(ProbationReview::first()->outcome);
    }

    public function test_a_changed_link_or_a_contract_without_probation_is_not_found(): void
    {
        $this->actingWith(self::EVERYTHING);
        $plain = DB::table('sys_hr_employee_contracts')->insertGetId(['staff_id' => 2, 'date_start' => '2027-03-01', 'current_status_id' => 5]);

        $this->get(route('probation.show', 'not-a-real-id'))->assertNotFound();
        $this->get(route('probation.show', $this->id($plain)))->assertNotFound();
        $this->get(route('probation.show', $this->id(9999)))->assertNotFound();
        $this->post(route('probation.meeting', 'not-a-real-id'), [])->assertNotFound();
    }

    // ── the review page and the meeting ─────────────────────────────────

    public function test_the_page_says_to_schedule_the_meeting_and_the_decision_waits_for_it(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-02 09:00:00');

        $html = $this->page($id);

        $this->assertStringContainsString('Schedule the review meeting.', $html);
        $this->assertStringContainsString('Set the meeting', $html);
        $this->assertStringContainsString('Enter the review meeting date first. The meeting is recorded, and then the decision made, after it.', $html);
        $this->assertStringContainsString('Probation ends', $html);
        $this->assertStringContainsString('30 Jun 2027', $html);
        $this->assertStringContainsString('PETER BOSS', $html, 'the line manager');
        $this->assertStringNotContainsString('id="pane-confirm"', $html);
    }

    public function test_setting_the_meeting_saves_it_and_the_page_then_shows_it(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);

        $response = $this->post(route('probation.meeting', $this->id($id)), ['meeting_date' => '2027-06-20', 'meeting_time' => '14:30', 'venue' => 'Boardroom', 'attendees' => [1, 2]]);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('The review meeting is set for 20 Jun 2027 at 14:30', session('success'));
        $review = ProbationReview::firstOrFail();
        $this->assertSame('2027-06-20 14:30', $review->meeting_at->format('Y-m-d H:i'));
        $html = $this->page($id);
        $this->assertStringContainsString('20 Jun 2027, 14:30', $html);
        $this->assertStringContainsString('Venue: Boardroom', $html);
        $this->assertStringContainsString('Move the meeting', $html);
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027 at 14:30. Once it has taken place, record here that it was held', $html);
    }

    public function test_a_meeting_after_the_end_of_probation_or_without_a_date_is_refused_with_the_reason(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $page = route('probation.show', $this->id($id));

        $late = $this->from($page)->followingRedirects()->post(route('probation.meeting', $this->id($id)), ['meeting_date' => '2027-07-05', 'meeting_time' => '10:00']);
        $this->assertStringContainsString('on or before the day probation ends (30 Jun 2027)', $late->getContent());
        $none = $this->from($page)->followingRedirects()->post(route('probation.meeting', $this->id($id)), ['meeting_time' => '10:00']);
        $this->assertStringContainsString('Choose the date of the review meeting.', $none->getContent());
        $time = $this->from($page)->followingRedirects()->post(route('probation.meeting', $this->id($id)), ['meeting_date' => '2027-06-20', 'meeting_time' => '25:99']);
        $this->assertStringContainsString('Enter the time like 14:30.', $time->getContent());
        $this->assertSame(0, ProbationReview::count());
    }

    // ── the decision panel ──────────────────────────────────────────────

    public function test_once_the_meeting_day_has_come_the_three_decisions_are_offered(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();

        $html = $this->page($id);

        foreach (['id="pane-confirm"', 'id="pane-extend"', 'id="pane-terminate"', 'Confirm probation', 'Extend probation', 'Record the termination'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('by up to 6 more months', $html);
        $this->assertStringContainsString('never beyond 12 months in total', $html);
        $this->assertStringContainsString("at least 7 days' written notice, or 7 days' pay instead", $html);
    }

    public function test_a_twelve_month_probation_shows_that_it_cannot_be_extended(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2026-06-01', 12);
        $this->clock('2027-05-20 09:00:00');
        app(ProbationReviews::class)->scheduleMeeting(Contract::findOrFail($id), CarbonImmutable::parse('2027-05-10 10:00:00'), null, [], self::HR);
        app(ProbationReviews::class)->recordMeetingHeld(Contract::findOrFail($id), CarbonImmutable::parse('2027-05-10 10:00:00'), [1], $this->pdf(), null, self::HR);

        $html = $this->page($id);

        $this->assertStringContainsString('the longest it can be (12 months in total). It cannot be extended.', $html);
        $this->assertStringNotContainsString('Extend probation</button>', $html);
    }

    // ── the meeting: held, or not held ──────────────────────────────────

    public function test_on_the_meeting_day_the_page_asks_for_the_meeting_to_be_recorded_and_the_decision_stays_locked(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->meetingDay();

        $html = $this->page($id);

        foreach (['id="meetingHeldForm"', 'id="meetingDueNotice"', 'Meeting due: record that it was held', 'The meeting was planned for 05 Jun 2027 at 10:00', 'The meeting did not take place',
            'Record the meeting as held', 'name="minutes"', 'name="confirmed"', 'I confirm the review meeting took place with the people listed.'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        foreach (['id="pane-confirm"', 'id="pane-extend"', 'id="pane-terminate"', 'id="meetingHeldSummary"'] as $text) {
            $this->assertStringNotContainsString($text, $html, $text . ' must wait');
        }
        // The people invited are chosen for the attendance list, and the employee is named as someone who has to be there
        $this->assertMatchesRegularExpression('/<option value="1" selected>MARY WANJIKU/', $html);
        $this->assertStringContainsString('MARY WANJIKU has to be there for the meeting to count', $html);
    }

    public function test_on_the_day_but_before_the_planned_time_the_page_does_not_say_the_meeting_is_due(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-20 09:00:00');
        app(ProbationReviews::class)->scheduleMeeting(Contract::findOrFail($id), CarbonImmutable::parse('2027-06-20 15:40:00'), null, [1], self::HR);

        $this->clock('2027-06-20 15:39:00');
        $early = $this->page($id);
        $this->assertStringContainsString('id="meetingNotYet"', $early);
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027 at 15:40', $early);
        foreach (['id="meetingHeldForm"', 'id="meetingDueNotice"', 'was due on', 'Meeting due: record that it was held'] as $text) {
            $this->assertStringNotContainsString($text, $early, $text . ' must wait for the planned time');
        }

        $this->clock('2027-06-20 15:41:00');
        $late = $this->page($id);
        $this->assertStringContainsString('The review meeting was due on 20 Jun 2027 at 15:40.', $late);
        $this->assertStringContainsString('id="meetingHeldForm"', $late);
        $this->assertStringNotContainsString('id="meetingNotYet"', $late);
    }

    public function test_a_contract_that_has_not_started_says_it_starts_and_a_meeting_before_it_is_refused(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-06-12', 3);
        $page = route('probation.show', $this->id($id));

        $html = $this->page($id);
        $this->assertStringContainsString('Contract starts', $html);
        $this->assertStringNotContainsString('Contract started', $html);

        $refused = $this->from($page)->followingRedirects()->post(route('probation.meeting', $this->id($id)), ['meeting_date' => '2027-06-10', 'meeting_time' => '10:00']);
        $this->assertStringContainsString('cannot be before the contract starts on 12 Jun 2027', $refused->getContent());
        $this->assertSame(0, ProbationReview::count());
    }

    public function test_before_the_meeting_day_there_is_nothing_to_record_yet(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        app(ProbationReviews::class)->scheduleMeeting(Contract::findOrFail($id), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [1], self::HR);

        $html = $this->page($id);

        $this->assertStringContainsString('Once it has taken place, record here that it was held', $html);
        $this->assertStringNotContainsString('id="meetingHeldForm"', $html);
    }

    public function test_recording_the_meeting_as_held_unlocks_the_decision_and_the_page_shows_what_was_recorded(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->meetingDay();

        $response = $this->post(route('probation.meeting-held', $this->id($id)), [
            'held_date' => '2027-06-05', 'held_time' => '10:30', 'attendees' => [1, 2], 'minutes' => $this->pdf('minutes.pdf'), 'notes' => 'Went well.', 'confirmed' => '1',
        ]);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('recorded as held', session('success'));
        $review = ProbationReview::firstOrFail();
        $this->assertSame('2027-06-05 10:30', $review->meeting_held_at->format('Y-m-d H:i'));
        $this->assertSame(['MARY WANJIKU', 'PETER BOSS'], array_column($review->meeting_held_attendees, 'name'));

        $html = $this->page($id);
        $this->assertStringContainsString('id="meetingHeldSummary"', $html);
        $this->assertStringContainsString('Meeting held on 05 Jun 2027 at 10:30', $html);
        $this->assertStringContainsString('Attended: MARY WANJIKU, PETER BOSS', $html);
        $this->assertStringContainsString('Held 05 Jun 2027, 10:30', $html, 'in the summary boxes');
        $this->assertStringContainsString('Probation Meeting Minutes', $html, 'among the documents');
        $this->assertStringContainsString('minutes.pdf', $html);
        $this->assertStringContainsString('Review meeting recorded as held on 05 Jun 2027 at 10:30', $html, 'in the history');
        $this->assertStringContainsString('Notes: Went well.', $html);
        foreach (['id="pane-confirm"', 'id="pane-extend"', 'id="pane-terminate"', 'id="meetingLockedNote"'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringNotContainsString('id="meetingHeldForm"', $html);
        // and the decision goes through
        $this->assertGoesToTheReview($this->post(route('probation.confirm', $this->id($id)), ['comments' => 'Met every target.', 'evaluation' => $this->pdf('evaluation.pdf')]), $id);
    }

    public function test_the_meeting_form_refuses_what_is_missing_or_wrong_and_keeps_what_was_typed(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->meetingDay();
        $page = route('probation.show', $this->id($id));
        $good = ['pane' => 'held', 'held_date' => '2027-06-05', 'held_time' => '10:00', 'attendees' => [1, 2], 'confirmed' => '1']; // pane is the hidden field the real form sends
        $post = fn (array $data, ?UploadedFile $minutes = null) => $this->from($page)->followingRedirects()
            ->post(route('probation.meeting-held', $this->id($id)), $data + ['minutes' => $minutes ?? $this->pdf('minutes.pdf')])->getContent();

        $this->assertStringContainsString('Choose who attended the meeting.', $post(['attendees' => []] + $good));
        $this->assertStringContainsString('MARY WANJIKU has to be among those who attended', $post(['attendees' => [2]] + $good));
        $this->assertStringContainsString('Tick the box to confirm that the meeting took place with the people listed.', $post(['confirmed' => null] + $good));
        $this->assertStringContainsString('Enter the date the meeting took place.', $post(['held_date' => ''] + $good));
        $this->assertStringContainsString('cannot be recorded as held on a day that has not come yet', $post(['held_date' => '2027-06-11'] + $good));
        $this->assertStringContainsString('Enter the time like 14:30.', $post(['held_time' => '25:99'] + $good));
        $this->assertStringContainsString('The file must be a PDF or an image (PNG or JPG).', $post($good, UploadedFile::fake()->create('notes.exe', 10, 'application/x-msdownload')));
        $this->assertStringContainsString('Attach the minutes of the meeting, or an attendance sheet signed by those who attended.', $this->from($page)->followingRedirects()->post(route('probation.meeting-held', $this->id($id)), $good)->getContent());

        // What was typed is still in the form after a refusal
        $kept = $post(['notes' => 'My notes are kept.', 'attendees' => [2]] + $good);
        $this->assertStringContainsString('My notes are kept.', $kept);
        $this->assertStringContainsString('id="meetingHeldForm"', $kept);

        $this->assertNull(ProbationReview::firstOrFail()->meeting_held_at);
        $this->assertSame(0, DB::table('employee_documents')->count(), 'nothing was saved');
    }

    public function test_saying_the_meeting_did_not_take_place_clears_the_date_and_asks_for_a_new_one(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->meetingDay();
        $page = route('probation.show', $this->id($id));

        $short = $this->from($page)->followingRedirects()->post(route('probation.meeting-not-held', $this->id($id)), ['reason' => 'no'])->getContent();
        $this->assertStringContainsString('Say why the meeting did not take place', $short);
        $this->assertNotNull(ProbationReview::firstOrFail()->meeting_at, 'still planned');

        $response = $this->post(route('probation.meeting-not-held', $this->id($id)), ['reason' => 'The employee was on sick leave.']);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('the meeting did not take place', session('success'));
        $this->assertNull(ProbationReview::firstOrFail()->meeting_at);
        $html = $this->page($id);
        $this->assertStringContainsString('Not scheduled', $html);
        $this->assertStringContainsString('Set the meeting', $html);
        $this->assertStringContainsString('did not take place. A new date has to be set.', $html, 'in the history');
        $this->assertStringContainsString('Reason: The employee was on sick leave.', $html);
        $this->assertStringNotContainsString('id="meetingHeldForm"', $html);
    }

    // ── confirm ─────────────────────────────────────────────────────────

    public function test_confirming_records_the_decision_and_offers_the_letter_and_the_documents(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();

        $response = $this->post(route('probation.confirm', $this->id($id)), ['comments' => 'Met every target.', 'evaluation' => $this->pdf('evaluation.pdf')]);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('Probation confirmed for MARY WANJIKU', session('success'));
        $html = $this->page($id);
        $this->assertStringContainsString('Confirmed', $html);
        $this->assertStringContainsString('Met every target.', $html);
        $this->assertStringContainsString('Download the confirmation letter', $html);
        $this->assertStringNotContainsString('Record the decision', $html, 'nothing more to decide');
        $this->assertStringContainsString('Probation Evaluation Form', $html);
        $this->assertStringContainsString('evaluation.pdf', $html);
        $this->assertStringContainsString(route('documents.view', DB::table('employee_documents')->value('id')), $html);
        $this->assertStringContainsString('Probation confirmed. Employment continues as a confirmed employee.', $html, 'in the history');
    }

    public function test_a_decision_without_comments_or_the_evaluation_form_or_with_the_wrong_file_is_refused(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();
        $page = route('probation.show', $this->id($id));
        $post = fn (array $data) => $this->from($page)->followingRedirects()->post(route('probation.confirm', $this->id($id)), $data)->getContent();

        $this->assertStringContainsString('Add your comments on the review.', $post(['evaluation' => $this->pdf()]));
        $this->assertStringContainsString('Attach the signed evaluation form.', $post(['comments' => 'Fine.']));
        $this->assertStringContainsString('The file must be a PDF or an image (PNG or JPG).', $post(['comments' => 'Fine.', 'evaluation' => UploadedFile::fake()->create('form.exe', 10, 'application/x-msdownload')]));
        $this->assertStringContainsString('The file is too big (the limit is 5 MB).', $post(['comments' => 'Fine.', 'evaluation' => UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf')]));
        $this->assertNull(ProbationReview::first()->outcome);
        $this->assertSame(1, DB::table('employee_documents')->count(), 'only the minutes of the meeting');
    }

    public function test_deciding_before_the_meeting_is_refused_with_the_reason(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $page = route('probation.show', $this->id($id));

        $html = $this->from($page)->followingRedirects()->post(route('probation.confirm', $this->id($id)), ['comments' => 'Fine.', 'evaluation' => $this->pdf()])->getContent();

        $this->assertStringContainsString('Enter the review meeting date first', $html);
        $this->assertSame(0, ProbationReview::count());
    }

    // ── extend ──────────────────────────────────────────────────────────

    public function test_extending_needs_the_signed_agreement_and_stays_within_twelve_months(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();
        $page = route('probation.show', $this->id($id));
        $post = fn (array $data) => $this->from($page)->followingRedirects()->post(route('probation.extend', $this->id($id)), $data)->getContent();

        $this->assertStringContainsString('Attach the employee&#039;s signed agreement to the extension. Probation cannot be extended without it.', $post(['months' => 3, 'comments' => 'More time.', 'evaluation' => $this->pdf()]));
        $this->assertStringContainsString('Enter how many months to extend probation by.', $post(['comments' => 'More time.', 'evaluation' => $this->pdf(), 'agreement' => $this->pdf()]));
        $this->assertStringContainsString('1 to 6 months', $post(['months' => 7, 'comments' => 'More time.', 'evaluation' => $this->pdf(), 'agreement' => $this->pdf()]));
        $this->assertSame(6, (int) DB::table('sys_hr_employee_contracts')->where('id', $id)->value('probation_months'), 'nothing changed');
    }

    public function test_extending_moves_the_end_date_and_the_page_shows_the_new_one(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();

        $response = $this->post(route('probation.extend', $this->id($id)), ['months' => 3, 'comments' => 'Needs more time on collections.', 'evaluation' => $this->pdf('eval.pdf'), 'agreement' => $this->pdf('agreement.pdf')]);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('Probation extended. It now ends on 30 Sep 2027', session('success'));
        $html = $this->page($id);
        $this->assertStringContainsString('30 Sep 2027', $html);
        $this->assertStringContainsString('9 months', $html);
        $this->assertStringContainsString('Probation Extension Agreement', $html);
        $this->assertStringContainsString('Probation extended by 3 months with the employee&#039;s signed agreement', $html);
        $this->assertStringContainsString('Schedule the review meeting', $this->get(route('probation.index'))->getContent() . $html, 'the cycle starts again');
    }

    // ── terminate ───────────────────────────────────────────────────────

    public function test_terminating_needs_the_reasons_the_notice_date_and_the_letter(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();
        $page = route('probation.show', $this->id($id));
        $post = fn (array $data) => $this->from($page)->followingRedirects()->post(route('probation.terminate', $this->id($id)), $data)->getContent();
        $good = ['reasons' => 'Did not meet the targets set at the start.', 'notice_date' => '2027-06-09', 'evaluation' => $this->pdf(), 'letter' => $this->pdf()];

        $this->assertStringContainsString('Record the reasons for ending employment.', $post(['reasons' => ''] + $good));
        $this->assertStringContainsString('Give the reasons in a sentence or two', $post(['reasons' => 'Short'] + $good));
        $this->assertStringContainsString('Enter the date the employee was given notice.', $post(['notice_date' => ''] + $good));
        $this->assertStringContainsString('The notice date cannot be in the future.', $post(['notice_date' => '2027-06-11'] + $good));
        $this->assertStringContainsString('The notice date cannot be before the contract started.', $post(['notice_date' => '2026-12-31'] + $good));
        $this->assertStringContainsString('Attach the letter given to the employee.', $post(['letter' => null] + $good));
        $this->assertNull(ProbationReview::first()->outcome);
    }

    public function test_terminating_records_it_and_hands_over_to_employee_termination_without_ending_employment(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();

        $response = $this->post(route('probation.terminate', $this->id($id)), [
            'reasons' => 'Did not meet the targets set at the start.', 'notice_date' => '2027-06-09', 'response' => 'Said she understood.',
            'evaluation' => $this->pdf('eval.pdf'), 'letter' => $this->pdf('letter.pdf'),
        ]);

        $this->assertGoesToTheReview($response, $id);
        $this->assertStringContainsString('Employment has not ended yet', session('success'));
        $html = $this->page($id);
        $this->assertStringContainsString('Termination recorded', $html);
        $this->assertStringContainsString('Notice given:</strong> 09 Jun 2027', $html);
        $this->assertStringContainsString('Said she understood.', $html);
        $this->assertStringContainsString('Complete it in the Employee Termination module.', $html);
        $this->assertStringContainsString(route('employee.termination.create', ['staff' => 1, 'contract' => $id]), str_replace('&amp;', '&', $html));
        $this->assertSame(1, (int) DB::table('sys_staff')->where('id', 1)->value('current_status_id'));
    }

    public function test_the_exit_form_opens_with_the_staff_member_chosen_and_the_probation_decision_carried_over(): void
    {
        $this->actingWith(self::EVERYTHING);
        // The staff exit tables (Employee Termination)
        Schema::create('hr_employment_termination', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_time')->nullable();
            $t->integer('staff_id')->nullable();
            $t->integer('contract_id')->nullable();
            $t->string('termination_reason_id')->nullable();
            $t->integer('current_status_id')->nullable();
        });
        (require database_path('migrations/2026_12_11_100000_add_exit_process_to_employment_termination.php'))->up();
        $id = $this->readyToDecide();

        // Before a termination is recorded only the person is chosen
        $html = $this->get(route('employee.termination.create', ['staff' => 1, 'contract' => $id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="1"\s+selected>/', $html);
        $this->assertStringNotContainsString('Filled in from the probation review', $html);

        // After it, the way of leaving, the notice date, the reasons and a last working day 7 days after the notice are carried over
        app(ProbationReviews::class)->terminate(Contract::findOrFail($id), 'Did not meet the targets set at the start.', CarbonImmutable::parse('2027-06-09'), null,
            $this->pdf('eval.pdf'), $this->pdf('letter.pdf'), self::HR);
        $html = $this->get(route('employee.termination.create', ['staff' => 1, 'contract' => $id]))->assertOk()->getContent();
        $this->assertStringContainsString('Filled in from the probation review', $html);
        $this->assertStringContainsString('<option value="' . \App\Services\Exits\ExitTypes::PROBATION . '" selected>', $html);
        $this->assertStringContainsString('value="2027-06-09"', $html);
        $this->assertStringContainsString('value="2027-06-16"', $html);
        $this->assertStringContainsString('Did not meet the targets set at the start.', $html);

        $plain = $this->get(route('employee.termination.create'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/<option value="\d+"\s+selected>/', $plain, 'nothing is chosen without a hand-over');
    }

    // ── the letter ──────────────────────────────────────────────────────

    public function test_the_confirmation_letter_downloads_only_once_confirmed(): void
    {
        $this->actingWith(self::EVERYTHING);
        $id = $this->readyToDecide();

        $this->get(route('probation.letter', $this->id($id)))->assertNotFound();
        app(ProbationReviews::class)->confirm(Contract::findOrFail($id), 'Good.', $this->pdf(), self::HR);
        $response = $this->get(route('probation.letter', $this->id($id)))->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('probation-confirmation-e-001-mary-wanjiku.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_the_letter_wording_is_in_the_template(): void
    {
        $letter = view('probation.confirmation-letter', ['letter' => [
            'company' => 'Chabrin Agencies Ltd', 'name' => 'MARY WANJIKU', 'staff_number' => 'E-001', 'position' => 'Field Officer',
            'started' => CarbonImmutable::parse('2027-01-01'), 'ended' => CarbonImmutable::parse('2027-06-30'), 'months' => 6,
            'confirmed_on' => now(), 'date' => now(),
        ], 'generatedBy' => 'Hannah HR'])->render();

        foreach (['Chabrin Agencies Ltd', 'MARY WANJIKU', 'Field Officer', '01 January 2027', '30 June 2027', 'confirmed'] as $text) {
            $this->assertStringContainsString($text, $letter, $text);
        }
    }

    // ── the dashboard and the profile ───────────────────────────────────

    public function test_the_dashboard_shows_the_open_tasks_to_those_who_may_open_them_and_nothing_when_there_are_none(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->contractWithProbation(3, '2026-11-01', 6);

        $this->actingWith(self::EVERYTHING);
        $html = view('dashboards.probation-overview')->render();
        $this->assertStringContainsString('Probation reviews that need action', $html);
        $this->assertStringContainsString('2 probations need attention, 1 past the end date with no decision.', $html);
        $this->assertStringContainsString('MARY WANJIKU', $html);

        $this->actingWith(['read_staff']);
        $this->assertStringNotContainsString('Probation reviews', view('dashboards.probation-overview')->render(), 'not for people who may not open them');

        DB::table('sys_hr_employee_contracts')->delete();
        $this->actingWith(self::EVERYTHING);
        $this->assertStringNotContainsString('Probation reviews', view('dashboards.probation-overview')->render(), 'nothing to do, nothing shown');
    }

    public function test_the_contract_form_cannot_change_a_probation_period_that_has_a_decision(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/StaffController.php'));

        $this->assertStringContainsString('lockedProbation($contract)', $source);
        $this->assertStringContainsString('$contract->fill($lockedProbation)', $source);
    }

    /**
     * The staff profile and the other views touched here have no page test of their own, and a Blade slip only shows when someone opens the
     * page, so each one is compiled and parsed.
     */
    #[DataProvider('touchedViews')]
    public function test_the_views_compile_to_valid_php(string $view): void
    {
        $compiled = app('blade.compiler')->compileString(str_replace("\r", '', file_get_contents(resource_path("views/$view.blade.php"))));

        try {
            token_get_all($compiled, TOKEN_PARSE);
        } catch (\ParseError $error) {
            $this->fail("$view does not compile to valid PHP: " . $error->getMessage() . ' (line ' . $error->getLine() . ')');
        }
        $this->assertTrue(true);
    }

    public static function touchedViews(): array
    {
        return array_map(fn ($view) => [$view], [
            'probation/index', 'probation/show', 'probation/confirmation-letter', 'dashboards/probation-overview', 'dashboards/hr-manager',
            'dashboards/director', 'staff/details', 'staff/employee_termination/create',
        ]);
    }
}
