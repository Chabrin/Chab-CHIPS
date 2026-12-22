<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Notification;
use App\Models\ProbationEvent;
use App\Models\ProbationReview;
use App\Services\ContractPeriod;
use App\Services\ProbationReviews;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsProbationTables;
use Tests\TestCase;

/**
 * Probation review and outcome (UAT A4): where a probation stands, the reminders (a month before, weekly, 14 and 7 days, until a meeting date
 * is entered; overdue once the end passes), the review meeting, and the outcome: confirm, extend (agreement, 12 months at most) or terminate.
 */
class ProbationReviewServiceTest extends TestCase
{
    use BuildsProbationTables;

    private const HR = 101;
    private const DIRECTOR = 102;
    private const BOSS = 103;
    private const MARY_LOGIN = 104;
    private const ACCOUNTANT = 105;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProbationTables();
        Storage::fake('local');
        $this->clock('2027-01-15 09:00:00');
    }

    protected function tearDown(): void
    {
        $this->clearClock();
        parent::tearDown();
    }

    private function service(): ProbationReviews
    {
        return app(ProbationReviews::class);
    }

    private function contract(int $id): Contract
    {
        return Contract::with(['employee', 'position'])->findOrFail($id);
    }

    private function pdf(string $name = 'form.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $name . uniqid('', true));
    }

    private function stage(int $contractId, string $today): string
    {
        return $this->service()->state($this->contract($contractId), CarbonImmutable::parse($today))['stage'];
    }

    /** The days a kind of reminder went out, running the daily job from one day to another. */
    private function reminderDays(string $from, string $to): array
    {
        $days = ['due' => [], 'overdue' => []];
        for ($day = CarbonImmutable::parse($from); $day->lte(CarbonImmutable::parse($to)); $day = $day->addDay()) {
            $this->clock($day->toDateString() . ' 08:00:00');
            $result = $this->service()->sendReminders();
            foreach (['due', 'overdue'] as $kind) {
                if ($result[$kind] > 0) {
                    $days[$kind][] = $day->toDateString();
                }
            }
        }

        return $days;
    }

    /** A probation whose review meeting was set for 5 June, whose day has come (10 June, end 30 June), and that nobody has recorded as held yet. */
    private function meetingDay(int $months = 6): Contract
    {
        $id = $this->contractWithProbation(1, '2027-01-01', $months);
        $this->clock('2027-06-01 09:00:00');
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-05 10:00:00'), 'Boardroom', [1, 2], self::HR);
        $this->clock('2027-06-10 09:00:00');

        return $this->contract($id);
    }

    /** Record that the meeting took place (the employee, Mary, and her boss were there), with the minutes. */
    private function hold(Contract $contract, string $at = '2027-06-05 10:00:00', array $attendees = [1, 2]): ProbationReview
    {
        return $this->service()->recordMeetingHeld($this->contract($contract->id), CarbonImmutable::parse($at), $attendees, $this->pdf('minutes.pdf'), null, self::HR);
    }

    /** The same, with the meeting recorded as held: the decision can now be made. */
    private function readyToDecide(int $months = 6): Contract
    {
        $contract = $this->meetingDay($months);
        $this->hold($contract);

        return $this->contract($contract->id);
    }

    private function error(callable $work, string $field): string
    {
        try {
            $work();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors(), 'the error is on the ' . $field . ' field: ' . json_encode($exception->errors()));

            return $exception->errors()[$field][0];
        }
        $this->fail('Expected a validation error on ' . $field);
    }

    // ── where a probation stands ────────────────────────────────────────

    public function test_a_probation_moves_through_its_stages_by_the_dates(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6); // ends 30 June 2027

        $this->assertSame('upcoming', $this->stage($id, '2027-05-29'));
        $this->assertSame('needs_meeting', $this->stage($id, '2027-05-30'), 'a month before the end');
        $this->assertSame('needs_meeting', $this->stage($id, '2027-06-30'), 'still open on the last day');
        $this->assertSame('overdue', $this->stage($id, '2027-07-01'));
        $state = $this->service()->state($this->contract($id), CarbonImmutable::parse('2027-07-03'));
        $this->assertSame(-3, $state['days_left']);
        $this->assertSame('danger', $state['colour']);
    }

    public function test_a_meeting_moves_it_to_scheduled_then_due_then_held_and_the_end_date_still_turns_it_overdue(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-12 14:00:00'), null, [], self::HR);

        $this->assertSame('meeting_set', $this->stage($id, '2027-06-11'));
        $this->assertSame('meeting_set', $this->stage($id, '2027-06-12 13:59'), 'on the day, but the time has not come');
        $this->assertSame('meeting_due', $this->stage($id, '2027-06-12 14:00'), 'from the planned time, until HR records that it took place');
        $this->assertSame('meeting_due', $this->stage($id, '2027-06-20'), 'a date passing is not proof: it stays due');

        $this->clock('2027-06-12 15:00:00');
        $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-12 14:00:00'), [1], $this->pdf('minutes.pdf'), null, self::HR);
        $this->assertSame('meeting_held', $this->stage($id, '2027-06-12'));
        $this->assertSame('overdue', $this->stage($id, '2027-07-02'), 'no decision by the end date: red, whatever the meeting');
    }

    public function test_only_open_probations_of_people_still_employed_on_an_active_contract_are_listed(): void
    {
        $open = $this->contractWithProbation(1);
        $this->contractWithProbation(2, '2027-01-01', 6, ['current_status_id' => 6]);           // an old contract
        DB::table('sys_staff')->where('id', 3)->update(['current_status_id' => 3]);
        $this->contractWithProbation(3);                                                         // has left
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 2, 'date_start' => '2027-01-01', 'current_status_id' => 5]); // no probation

        $this->assertSame([$open], $this->service()->openContracts()->pluck('id')->all());
    }

    public function test_decided_probations_leave_the_open_list_and_appear_in_the_decided_list(): void
    {
        $contract = $this->readyToDecide();
        $this->service()->confirm($contract, 'Good.', $this->pdf(), self::HR);

        $this->assertSame([], $this->service()->openContracts()->pluck('id')->all());
        $decided = $this->service()->decidedRows();
        $this->assertCount(1, $decided);
        $this->assertSame('confirmed', $decided[0]['state']['stage']);
    }

    // ── the reminders: the spec's own example ───────────────────────────

    public function test_six_months_from_1_january_reminds_a_month_before_then_weekly_and_at_14_and_7_days_then_flags_overdue(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);

        $days = $this->reminderDays('2027-05-29', '2027-07-15');

        $this->assertSame(['2027-05-30', '2027-06-06', '2027-06-13', '2027-06-16', '2027-06-23', '2027-06-30'], $days['due'],
            'around 1 June, weekly, and again with 14 days (16 June) and 7 days (23 June) left');
        $this->assertSame(['2027-07-01', '2027-07-08', '2027-07-15'], $days['overdue'], 'the day after the end, then weekly');
    }

    public function test_running_the_job_twice_in_a_day_sends_once(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $this->assertSame(1, $this->service()->sendReminders()['due']);
        $this->assertSame(0, $this->service()->sendReminders()['due']);
        $this->assertSame(3, Notification::where('type', ProbationReviews::NOTIFY_DUE)->count(), 'HR, the Director and the line manager once each');
    }

    public function test_entering_a_meeting_date_ends_the_reminders_and_clears_the_unread_ones(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');
        $this->service()->sendReminders();
        $this->assertSame(3, Notification::where('type', ProbationReviews::NOTIFY_DUE)->unread()->count());

        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-10 10:00:00'), null, [], self::HR);

        $this->assertSame(0, Notification::where('type', ProbationReviews::NOTIFY_DUE)->unread()->count(), 'the reminders have done their job');
        $days = $this->reminderDays('2027-05-31', '2027-06-29');
        $this->assertSame([], $days['due'], 'nothing more until the end date');
        $this->assertSame(['2027-07-01'], array_slice($this->reminderDays('2027-06-30', '2027-07-01')['overdue'], 0, 1), 'but no decision by the end date is still flagged');
    }

    public function test_the_reminder_says_what_the_spec_says_and_goes_to_hr_the_directors_and_the_line_manager_only(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $this->service()->sendReminders();

        $told = Notification::where('type', ProbationReviews::NOTIFY_DUE)->pluck('notifiable_id')->sort()->values()->all();
        $this->assertSame([self::HR, self::DIRECTOR, self::BOSS], $told, 'not the accountant, and not Mary');
        $note = Notification::where('notifiable_id', self::HR)->firstOrFail();
        $this->assertSame('Probation review due', $note->title);
        $this->assertSame('Probation review due for MARY WANJIKU. Probation ends on 30 Jun 2027. Schedule the review meeting.', $note->message);
        $this->assertStringContainsString('/hr/probation-reviews/', $note->action_url);
    }

    public function test_the_staff_member_is_never_reminded_about_their_own_probation_even_when_they_are_hr(): void
    {
        DB::table('cb_role_user')->insert(['user_id' => self::MARY_LOGIN, 'role_id' => 1, 'user_type' => \App\Models\User::class]);
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $this->service()->sendReminders();

        $this->assertSame(0, Notification::where('notifiable_id', self::MARY_LOGIN)->count());
        $this->assertSame(2, Notification::where('type', ProbationReviews::NOTIFY_DUE)->whereIn('notifiable_id', [self::HR, self::DIRECTOR])->count());
    }

    public function test_when_the_line_manager_cannot_be_found_hr_and_the_directors_are_still_told(): void
    {
        DB::table('josya_users')->where('id', self::BOSS)->update(['block' => 1]);
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $this->service()->sendReminders();

        $this->assertSame([self::HR, self::DIRECTOR], Notification::where('type', ProbationReviews::NOTIFY_DUE)->pluck('notifiable_id')->sort()->values()->all());
    }

    public function test_the_overdue_alert_goes_to_hr_and_the_directors_with_its_own_wording(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-07-01 08:00:00');

        $result = $this->service()->sendReminders();

        $this->assertSame(['due' => 0, 'overdue' => 1, 'alerts' => 2], $result);
        $note = Notification::where('type', ProbationReviews::NOTIFY_OVERDUE)->where('notifiable_id', self::HR)->firstOrFail();
        $this->assertSame('Probation decision overdue', $note->title);
        $this->assertSame('Probation for MARY WANJIKU ended on 30 Jun 2027 and no decision has been recorded. Record the outcome.', $note->message);
        $this->assertSame(0, Notification::where('notifiable_id', self::BOSS)->count(), 'the alert is for HR and the Directors');
    }

    public function test_an_unread_reminder_is_updated_not_repeated_and_a_read_one_is_followed_by_a_new_one(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');
        $this->service()->sendReminders();
        $this->clock('2027-06-06 08:00:00');
        $this->service()->sendReminders();

        $this->assertSame(1, Notification::where('type', ProbationReviews::NOTIFY_DUE)->where('notifiable_id', self::HR)->count(), 'still one for HR');
        $this->assertSame(24, Notification::where('notifiable_id', self::HR)->firstOrFail()->data['days_left']);

        Notification::query()->update(['read_at' => now()]);
        $this->clock('2027-06-13 08:00:00');
        $this->service()->sendReminders();

        $this->assertSame(2, Notification::where('type', ProbationReviews::NOTIFY_DUE)->where('notifiable_id', self::HR)->count(), 'the read one stays, a new one follows');
    }

    public function test_nothing_is_sent_for_staff_who_left_old_contracts_decided_probations_or_contracts_without_probation(): void
    {
        $this->contractWithProbation(2, '2027-01-01', 6, ['current_status_id' => 6]);
        DB::table('sys_staff')->where('id', 3)->update(['current_status_id' => 3]);
        $this->contractWithProbation(3);
        $decided = $this->readyToDecide();
        $this->service()->confirm($decided, 'Fine.', $this->pdf(), self::HR);
        $this->clock('2027-05-30 08:00:00');

        $this->assertSame(['due' => 0, 'overdue' => 0, 'alerts' => 0], $this->service()->sendReminders());
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $result = $this->service()->sendReminders(null, true);

        $this->assertSame(1, $result['due']);
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, ProbationReview::count());
    }

    public function test_the_daily_command_runs_the_reminders_skips_when_the_tables_are_missing_and_is_scheduled(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-05-30 08:00:00');

        $this->artisan('hr:check-probation-reviews --dry-run')->expectsOutputToContain('Preview, nothing sent. Reminders due today: 1 review(s) coming up, 0 overdue')->assertSuccessful();
        $this->assertSame(0, Notification::count());
        $this->artisan('hr:check-probation-reviews')->expectsOutputToContain('Bell alerts sent: 3')->assertSuccessful();
        $this->assertSame(3, Notification::count());

        Schema::drop('hr_probation_events');
        Schema::drop('hr_probation_reviews');
        $this->artisan('hr:check-probation-reviews')->expectsOutputToContain('Run the migrations first')->assertSuccessful();

        $scheduled = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->contains(fn ($event) => str_contains($event->command, 'hr:check-probation-reviews'));
        $this->assertTrue($scheduled);
    }

    // ── the review meeting ──────────────────────────────────────────────

    public function test_scheduling_records_the_attendees_logs_it_and_tells_those_with_a_login(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');

        $review = $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-15 14:30:00'), 'Boardroom', [1, 2, 3], self::HR);

        $this->assertSame('2027-06-15 14:30', $review->meeting_at->format('Y-m-d H:i'));
        $this->assertSame('Boardroom', $review->meeting_venue);
        $this->assertSame(['MARY WANJIKU', 'NO LOGIN PERSON', 'PETER BOSS'], array_column($review->meeting_attendees, 'name'));
        $this->assertSame(self::HR, (int) $review->meeting_scheduled_by);
        $event = ProbationEvent::where('contract_id', $id)->firstOrFail();
        $this->assertSame('meeting_scheduled', $event->type);
        $this->assertStringContainsString('15 Jun 2027 at 14:30, Boardroom', $event->summary);

        $mary = Notification::where('type', ProbationReviews::NOTIFY_MEETING)->where('notifiable_id', self::MARY_LOGIN)->firstOrFail();
        $this->assertSame('Your probation review meeting is on 15 Jun 2027 at 14:30, Boardroom.', $mary->message);
        $boss = Notification::where('type', ProbationReviews::NOTIFY_MEETING)->where('notifiable_id', self::BOSS)->firstOrFail();
        $this->assertStringContainsString("MARY WANJIKU's probation review meeting", $boss->message);
        $this->assertSame(2, Notification::where('type', ProbationReviews::NOTIFY_MEETING)->count(), 'the attendee with no login is simply not reached');
    }

    public function test_moving_the_meeting_is_logged_as_a_move_and_keeps_one_review(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-15 14:30:00'), null, [], self::HR);

        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-20 09:00:00'), null, [], self::HR);

        $this->assertSame(1, ProbationReview::count());
        $this->assertSame(['meeting_scheduled', 'meeting_rescheduled'], ProbationEvent::orderBy('id')->pluck('type')->all());
        $this->assertStringContainsString('moved from 15 Jun 2027 14:30 to 20 Jun 2027 at 09:00', ProbationEvent::latest('id')->first()->summary);
    }

    public function test_the_meeting_cannot_be_after_the_day_probation_ends_unless_it_has_already_ended(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');

        $message = $this->error(fn () => $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-07-02 10:00:00'), null, [], self::HR), 'meeting_at');
        $this->assertStringContainsString('on or before the day probation ends (30 Jun 2027)', $message);
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-30 16:00:00'), null, [], self::HR); // the last day is fine

        $this->clock('2027-07-05 09:00:00');
        $late = $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-07-08 10:00:00'), null, [], self::HR);
        $this->assertSame('2027-07-08', $late->meeting_at->toDateString(), 'once it is overdue, any date from now is allowed');
    }

    public function test_a_meeting_cannot_be_set_after_a_decision(): void
    {
        $contract = $this->readyToDecide();
        $this->service()->confirm($contract, 'Good.', $this->pdf(), self::HR);

        $message = $this->error(fn () => $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [], self::HR), 'meeting_at');

        $this->assertStringContainsString('already been recorded', $message);
    }

    // ── the outcome: confirm ────────────────────────────────────────────

    public function test_a_decision_needs_a_meeting_date_first_and_the_meeting_day_to_have_come(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-10 09:00:00');

        $first = $this->error(fn () => $this->service()->confirm($this->contract($id), 'Good.', $this->pdf(), self::HR), 'comments');
        $this->assertStringContainsString('Enter the review meeting date first', $first);

        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [], self::HR);
        $second = $this->error(fn () => $this->service()->confirm($this->contract($id), 'Good.', $this->pdf(), self::HR), 'comments');
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027', $second);
        $this->assertSame(0, DB::table('employee_documents')->count(), 'nothing was saved');

        // The day has come, but nobody has said the meeting took place: the decision is still locked
        $this->clock('2027-06-20 18:00:00');
        $third = $this->error(fn () => $this->service()->confirm($this->contract($id), 'Good.', $this->pdf(), self::HR), 'comments');
        $this->assertStringContainsString('Record that the review meeting was held first', $third);
        $this->assertSame(0, DB::table('employee_documents')->count(), 'nothing was saved');
    }

    public function test_confirming_records_the_outcome_keeps_the_evaluation_form_and_changes_nothing_else(): void
    {
        $contract = $this->readyToDecide();

        $review = $this->service()->confirm($contract, 'Met every target.', $this->pdf('evaluation.pdf'), self::HR);

        $this->assertSame('confirmed', $review->outcome);
        $this->assertSame(self::HR, (int) $review->outcome_by);
        $this->assertSame('Met every target.', $review->outcome_comments);
        $document = DB::table('employee_documents')->find($review->evaluation_document_id);
        $this->assertSame('Probation Evaluation Form', $document->title);
        $this->assertSame(1, (int) $document->employee_id);
        $this->assertNull($document->contract_id, 'not tied to the contract: that link is for the signed contract');
        $this->assertSame('evaluation.pdf', $document->file_name);
        Storage::disk('local')->assertExists($document->file_path);
        $this->assertSame(1, (int) DB::table('sys_staff')->where('id', 1)->value('current_status_id'), 'the staff status is not touched');
        $this->assertSame(6, (int) DB::table('sys_hr_employee_contracts')->where('id', $contract->id)->value('probation_months'));
        $this->assertSame('confirmed', ProbationEvent::where('contract_id', $contract->id)->latest('id')->first()->type);
    }

    public function test_a_second_decision_is_refused(): void
    {
        $contract = $this->readyToDecide();
        $this->service()->confirm($contract, 'Good.', $this->pdf(), self::HR);

        $this->assertStringContainsString('already been recorded', $this->error(fn () => $this->service()->confirm($this->contract($contract->id), 'Again.', $this->pdf(), self::HR), 'comments'));
        $this->assertStringContainsString('already been recorded', $this->error(fn () => $this->service()->terminate($this->contract($contract->id), 'Changed my mind.', CarbonImmutable::parse('2027-06-10'), null, $this->pdf(), $this->pdf(), self::HR), 'comments'));
    }

    public function test_the_confirmation_letter_data_exists_only_once_confirmed(): void
    {
        $contract = $this->readyToDecide();
        $this->assertNull($this->service()->letterData($this->contract($contract->id)));

        $this->service()->confirm($contract, 'Good.', $this->pdf(), self::HR);
        $letter = $this->service()->letterData($this->contract($contract->id));

        $this->assertSame('MARY WANJIKU', $letter['name']);
        $this->assertSame('Field Officer', $letter['position']);
        $this->assertSame('2027-01-01', $letter['started']->toDateString());
        $this->assertSame('2027-06-30', $letter['ended']->toDateString());
    }

    public function test_a_file_already_saved_for_someone_else_is_refused_and_nothing_is_kept(): void
    {
        $contract = $this->readyToDecide();
        Storage::disk('local')->put('employee_documents/2/other.pdf', "%PDF-1.4\nsomeone else's form");
        DB::table('employee_documents')->insert(['employee_id' => 2, 'document_type_id' => 1, 'file_path' => 'employee_documents/2/other.pdf']);
        $same = UploadedFile::fake()->createWithContent('copy.pdf', "%PDF-1.4\nsomeone else's form");

        $message = $this->error(fn () => $this->service()->confirm($contract, 'Good.', $same, self::HR), 'evaluation');

        $this->assertStringContainsString('already saved for another employee', $message);
        $this->assertNull(ProbationReview::where('contract_id', $contract->id)->value('outcome'));
        $this->assertSame(2, DB::table('employee_documents')->count(), 'the minutes of the meeting and the other file, nothing more');
    }

    // ── the outcome: extend ─────────────────────────────────────────────

    public function test_extending_moves_the_end_date_clears_the_meeting_restarts_the_reminders_and_keeps_both_documents(): void
    {
        $contract = $this->readyToDecide();

        $review = $this->service()->extend($contract, 3, 'Needs more time on collections.', $this->pdf('eval.pdf'), $this->pdf('agreement.pdf'), self::HR);

        $fresh = $this->contract($contract->id);
        $this->assertSame(9, (int) $fresh->probation_months);
        $this->assertSame('2027-09-30', $fresh->probation_end->toDateString());
        $this->assertNull($review->outcome, 'an extension is not an outcome: probation is open again');
        $this->assertNull($review->meeting_at);
        $this->assertNull($review->last_reminder_on);
        $event = ProbationEvent::where('contract_id', $contract->id)->where('type', 'extended')->firstOrFail();
        $this->assertSame(['2027-06-30', '2027-09-30', 3, 9], [$event->data['previous_end'], $event->data['new_end'], $event->data['months'], $event->data['total_months']]);
        $this->assertSame(['Probation Meeting Minutes', 'Probation Evaluation Form', 'Probation Extension Agreement'], DB::table('employee_documents')->orderBy('id')->pluck('title')->all());
        $this->assertSame(['MARY WANJIKU'], $this->service()->openRows()->map(fn ($row) => $row['staff']->full_names)->all(), 'still an open probation');
        // the reminders start again a month before the new end date, not for the old one
        $days = $this->reminderDays('2027-06-11', '2027-08-31');
        $this->assertSame('2027-08-30', $days['due'][0]);
        $this->assertSame([], $days['overdue']);
    }

    public function test_the_extension_is_limited_to_six_months_at_a_time_and_twelve_in_total(): void
    {
        $contract = $this->readyToDecide();

        $this->assertStringContainsString('1 to 6 months', $this->error(fn () => $this->service()->extend($contract, 0, 'x', $this->pdf(), $this->pdf(), self::HR), 'months'));
        $this->assertStringContainsString('1 to 6 months', $this->error(fn () => $this->service()->extend($contract, 7, 'x', $this->pdf(), $this->pdf(), self::HR), 'months'));
        $this->service()->extend($contract, 3, 'First extension.', $this->pdf(), $this->pdf(), self::HR);          // 9 months

        $this->clock('2027-09-20 09:00:00');
        $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-09-10 10:00:00'), null, [], self::HR);
        $this->hold($contract, '2027-09-10 10:00:00', [1]);
        $message = $this->error(fn () => $this->service()->extend($this->contract($contract->id), 4, 'Too long.', $this->pdf(), $this->pdf(), self::HR), 'months');
        $this->assertStringContainsString('never be longer than 12 months in total', $message);
        $this->assertStringContainsString('at most 3 more', $message);
        $this->assertSame(9, (int) $this->contract($contract->id)->probation_months, 'nothing changed');

        $this->service()->extend($this->contract($contract->id), 3, 'Exactly twelve.', $this->pdf(), $this->pdf(), self::HR); // 12 months is allowed
        $this->assertSame(12, (int) $this->contract($contract->id)->probation_months);
        $this->assertSame('2027-12-31', $this->contract($contract->id)->probation_end->toDateString());

        $this->clock('2027-12-20 09:00:00');
        $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-12-10 10:00:00'), null, [], self::HR);
        $this->hold($contract, '2027-12-10 10:00:00', [1]);
        $this->assertStringContainsString('it cannot be extended', $this->error(fn () => $this->service()->extend($this->contract($contract->id), 1, 'More.', $this->pdf(), $this->pdf(), self::HR), 'months'));
    }

    public function test_a_probation_that_is_already_twelve_months_cannot_be_extended_at_all(): void
    {
        $contract = $this->meetingDay(12);
        $this->clock('2027-12-20 09:00:00');
        $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-12-10 10:00:00'), null, [], self::HR);
        $this->hold($contract, '2027-12-10 10:00:00', [1]);

        $this->assertStringContainsString('it cannot be extended', $this->error(fn () => $this->service()->extend($this->contract($contract->id), 1, 'More.', $this->pdf(), $this->pdf(), self::HR), 'months'));
    }

    public function test_a_failed_extension_leaves_the_contract_and_the_files_alone(): void
    {
        $contract = $this->readyToDecide();
        $same = $this->pdf('same.pdf');

        $this->error(fn () => $this->service()->extend($contract, 3, 'Needs time.', $same, $same, self::HR), 'agreement');

        $this->assertSame(6, (int) $this->contract($contract->id)->probation_months);
        $this->assertSame(1, DB::table('employee_documents')->count(), 'only the minutes of the meeting: no evaluation form or agreement was kept');
        $this->assertSame([DB::table('employee_documents')->value('file_path')], Storage::disk('local')->allFiles(), 'and no file of the failed extension is left on disk');
    }

    // ── the outcome: terminate ──────────────────────────────────────────

    public function test_terminating_records_the_reasons_notice_and_letter_but_does_not_end_employment(): void
    {
        $contract = $this->readyToDecide();

        $review = $this->service()->terminate($contract, 'Did not meet the targets set at the start.', CarbonImmutable::parse('2027-06-09'), 'Said she understood.', $this->pdf('eval.pdf'), $this->pdf('letter.pdf'), self::HR);

        $this->assertSame('terminated', $review->outcome);
        $this->assertSame('2027-06-09', $review->termination_notice_date->toDateString());
        $this->assertSame('Did not meet the targets set at the start.', $review->termination_reasons);
        $this->assertSame('Said she understood.', $review->termination_response);
        $this->assertSame(['Probation Meeting Minutes', 'Probation Evaluation Form', 'Probation Termination Letter'], DB::table('employee_documents')->orderBy('id')->pluck('title')->all());
        $this->assertSame(1, (int) DB::table('sys_staff')->where('id', 1)->value('current_status_id'), 'HR completes it in Employee Termination');
        $this->assertSame(5, (int) DB::table('sys_hr_employee_contracts')->where('id', $contract->id)->value('current_status_id'));
        $this->assertSame('terminated', ProbationEvent::where('contract_id', $contract->id)->latest('id')->first()->type);
        $this->assertSame([], $this->service()->openContracts()->pluck('id')->all());
    }

    // ── contract edits, the lists and the dashboard ─────────────────────

    public function test_the_probation_period_is_locked_once_a_decision_or_an_extension_is_recorded(): void
    {
        $contract = $this->readyToDecide();
        $this->assertNull($this->service()->lockedProbation($contract), 'free to edit while open');

        $this->service()->extend($contract, 3, 'Needs time.', $this->pdf(), $this->pdf(), self::HR);

        $locked = $this->service()->lockedProbation($this->contract($contract->id));
        $this->assertSame(['probation_months' => 9, 'probation_end' => '2027-09-30'], $locked);
    }

    public function test_recent_contracts_with_no_probation_are_listed_for_hr_to_check(): void
    {
        $this->clock('2027-06-10 09:00:00');
        $recent = DB::table('sys_hr_employee_contracts')->insertGetId(['staff_id' => 1, 'date_start' => '2027-03-01', 'current_status_id' => 5]);
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 2, 'date_start' => '2025-01-01', 'current_status_id' => 5]);   // long ago
        $this->contractWithProbation(3, '2027-04-01', 6);                                                                           // has one
        DB::table('sys_staff')->insert(['id' => 4, 'staff_number' => 'E-004', 'full_names' => 'LEFT PERSON', 'current_status_id' => 3, 'position_id' => 10]);
        DB::table('sys_hr_employee_contracts')->insert(['staff_id' => 4, 'date_start' => '2027-03-01', 'current_status_id' => 5]);  // has left

        $this->assertSame([$recent], $this->service()->noProbationRecorded()->pluck('id')->all());
    }

    public function test_the_dashboard_lists_what_needs_action_with_the_overdue_count_and_skips_the_rest(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);                 // ends 30 June
        $this->contractWithProbation(3, '2026-11-01', 6);                 // ended 30 April: overdue
        $this->clock('2027-06-05 09:00:00');

        $tasks = $this->service()->dashboardTasks();

        $this->assertSame(2, $tasks['count']);
        $this->assertSame(1, $tasks['overdue']);
        $this->assertSame(['NO LOGIN PERSON', 'MARY WANJIKU'], $tasks['rows']->map(fn ($row) => $row['staff']->full_names)->all(), 'overdue first');

        $this->service()->scheduleMeeting($this->contract(1), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [], self::HR);
        $this->assertSame(1, $this->service()->dashboardTasks()['count'], 'a meeting in the future is no longer an open task');
    }

    public function test_the_profile_gets_the_newest_contract_with_a_probation_period(): void
    {
        $this->contractWithProbation(1, '2026-01-01', 3);
        $newest = $this->contractWithProbation(1, '2027-01-01', 6);

        $found = $this->service()->forStaff(1);

        $this->assertSame($newest, $found['contract']->id);
        $this->assertNull($this->service()->forStaff(2));
    }

    // ── the meeting: held, or not held ──────────────────────────────────

    public function test_recording_the_meeting_as_held_keeps_when_who_and_the_minutes_and_unlocks_the_decision(): void
    {
        $contract = $this->meetingDay();
        $this->assertSame('meeting_due', $this->stage($contract->id, '2027-06-10'));

        $review = $this->service()->recordMeetingHeld($this->contract($contract->id), CarbonImmutable::parse('2027-06-05 10:30:00'), [2, 1], $this->pdf('minutes.pdf'), '  It went well.  ', self::HR);

        $this->assertSame('2027-06-05 10:30', $review->meeting_held_at->format('Y-m-d H:i'), 'when it really took place, not when it was planned');
        $this->assertSame([['staff_id' => 1, 'name' => 'MARY WANJIKU'], ['staff_id' => 2, 'name' => 'PETER BOSS']], $review->meeting_held_attendees);
        $this->assertSame(self::HR, (int) $review->meeting_held_by);
        $this->assertNotNull($review->meeting_held_recorded_at);
        $this->assertSame('It went well.', $review->meeting_held_notes);
        $document = DB::table('employee_documents')->find($review->meeting_minutes_document_id);
        $this->assertSame('Probation Meeting Minutes', $document->title);
        $this->assertSame(1, (int) $document->employee_id);
        Storage::disk('local')->assertExists($document->file_path);
        $event = ProbationEvent::where('contract_id', $contract->id)->where('type', 'meeting_held')->firstOrFail();
        $this->assertStringContainsString('MARY WANJIKU, PETER BOSS', $event->summary);
        $this->assertSame([$document->id], $event->data['document_ids']);
        $this->assertSame('meeting_held', $this->stage($contract->id, '2027-06-10'));

        $this->assertSame('confirmed', $this->service()->confirm($this->contract($contract->id), 'Met every target.', $this->pdf(), self::HR)->outcome, 'the decision is open now');
    }

    public function test_the_meeting_day_must_have_come_and_the_time_cannot_be_in_the_future_or_before_the_contract(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-10 09:00:00');
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [1], self::HR);

        $early = $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-10 08:00:00'), [1], $this->pdf(), null, self::HR), 'held_at');
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027', $early);

        $this->clock('2027-06-20 11:00:00');
        $future = $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-20 12:00:00'), [1], $this->pdf(), null, self::HR), 'held_at');
        $this->assertStringContainsString('has not come yet', $future);

        $before = $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2026-12-31 10:00:00'), [1], $this->pdf(), null, self::HR), 'held_at');
        $this->assertStringContainsString('before the contract started on 01 Jan 2027', $before);
        $this->assertSame(0, DB::table('employee_documents')->count(), 'nothing was saved');
        $this->assertNull(ProbationReview::where('contract_id', $id)->value('meeting_held_at'));
    }

    public function test_there_has_to_be_a_meeting_to_record_and_it_cannot_be_recorded_twice_or_after_a_decision(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-10 09:00:00');
        $this->assertStringContainsString('Enter the review meeting date first', $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-10 08:00:00'), [1], $this->pdf(), null, self::HR), 'held_at'));

        $contract = $this->meetingDay();   // a second contract is not needed: Mary's own, set up properly
        $this->hold($contract);
        $this->assertStringContainsString('already been recorded as held', $this->error(fn () => $this->hold($contract), 'held_at'));

        $this->service()->confirm($this->contract($contract->id), 'Good.', $this->pdf(), self::HR);
        $this->assertStringContainsString('already been recorded', $this->error(fn () => $this->hold($contract), 'held_at'));
    }

    public function test_someone_must_have_attended_and_so_must_the_employee_unless_the_setting_says_otherwise(): void
    {
        $contract = $this->meetingDay();
        $record = fn (array $who) => $this->service()->recordMeetingHeld($this->contract($contract->id), CarbonImmutable::parse('2027-06-05 10:00:00'), $who, $this->pdf(), null, self::HR);

        $this->assertStringContainsString('Choose who attended', $this->error(fn () => $record([]), 'attendees'));
        $this->assertStringContainsString('MARY WANJIKU has to be among those who attended', $this->error(fn () => $record([2]), 'attendees'));
        $this->assertSame(0, DB::table('employee_documents')->count(), 'nothing was saved');

        config(['probation.employee_must_attend' => false]);
        $this->assertSame([['staff_id' => 2, 'name' => 'PETER BOSS']], $record([2])->meeting_held_attendees);
    }

    public function test_the_minutes_get_the_same_file_checks_as_every_staff_document(): void
    {
        $contract = $this->meetingDay();
        Storage::disk('local')->put('employee_documents/2/other.pdf', "%PDF-1.4\nsomeone else's minutes");
        DB::table('employee_documents')->insert(['employee_id' => 2, 'document_type_id' => 1, 'file_path' => 'employee_documents/2/other.pdf']);
        $same = UploadedFile::fake()->createWithContent('copy.pdf', "%PDF-1.4\nsomeone else's minutes");

        $message = $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($contract->id), CarbonImmutable::parse('2027-06-05 10:00:00'), [1], $same, null, self::HR), 'minutes');

        $this->assertStringContainsString('already saved for another employee', $message);
        $this->assertNull(ProbationReview::where('contract_id', $contract->id)->value('meeting_held_at'));
        $this->assertSame(1, DB::table('employee_documents')->count());
    }

    public function test_a_meeting_that_was_held_cannot_be_moved(): void
    {
        $contract = $this->readyToDecide();

        $message = $this->error(fn () => $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-06-12 10:00:00'), null, [], self::HR), 'meeting_at');

        $this->assertStringContainsString('already been recorded as held, so it cannot be moved', $message);
    }

    public function test_recording_that_the_meeting_did_not_take_place_clears_it_keeps_the_history_and_the_reminders_start_again(): void
    {
        $contract = $this->meetingDay();
        $this->assertNull($this->service()->reminderKind($this->contract($contract->id), CarbonImmutable::parse('2027-06-11')), 'with a meeting date entered there are no reminders');

        $review = $this->service()->recordMeetingNotHeld($this->contract($contract->id), 'The employee was on sick leave.', self::HR);

        $this->assertNull($review->meeting_at);
        $this->assertNull($review->meeting_held_at);
        $this->assertNull($review->last_reminder_on);
        $event = ProbationEvent::where('contract_id', $contract->id)->where('type', 'meeting_not_held')->firstOrFail();
        $this->assertStringContainsString('planned for 05 Jun 2027 at 10:00 did not take place', $event->summary);
        $this->assertSame('The employee was on sick leave.', $event->data['reason']);
        $this->assertSame(['MARY WANJIKU', 'PETER BOSS'], $event->data['planned_attendees']);
        $this->assertSame('needs_meeting', $this->stage($contract->id, '2027-06-10'));
        $this->assertSame('due', $this->service()->reminderKind($this->contract($contract->id), CarbonImmutable::parse('2027-06-11')), 'the reminders are back');
        $this->assertStringContainsString('Enter the review meeting date first', $this->error(fn () => $this->service()->confirm($this->contract($contract->id), 'Good.', $this->pdf(), self::HR), 'comments'));

        // A new meeting, held this time, opens the decision
        $this->service()->scheduleMeeting($this->contract($contract->id), CarbonImmutable::parse('2027-06-12 10:00:00'), null, [1], self::HR);
        $this->clock('2027-06-12 12:00:00');
        $this->hold($contract, '2027-06-12 10:00:00', [1]);
        $this->assertSame('confirmed', $this->service()->confirm($this->contract($contract->id), 'Good.', $this->pdf(), self::HR)->outcome);
    }

    public function test_not_held_needs_a_reason_a_meeting_whose_day_has_come_and_one_that_was_not_already_recorded_as_held(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');
        $this->assertStringContainsString('no review meeting to record', $this->error(fn () => $this->service()->recordMeetingNotHeld($this->contract($id), 'It was cancelled.', self::HR), 'reason'));

        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [1], self::HR);
        $this->assertStringContainsString('still to come, on 20 Jun 2027', $this->error(fn () => $this->service()->recordMeetingNotHeld($this->contract($id), 'It was cancelled.', self::HR), 'reason'));

        $this->clock('2027-06-20 18:00:00');
        $this->assertStringContainsString('at least 5 characters', $this->error(fn () => $this->service()->recordMeetingNotHeld($this->contract($id), 'no', self::HR), 'reason'));
        $this->assertNotNull(ProbationReview::where('contract_id', $id)->value('meeting_at'), 'the meeting is still there');

        $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-20 10:00:00'), [1], $this->pdf(), null, self::HR);
        $this->assertStringContainsString('already been recorded as held', $this->error(fn () => $this->service()->recordMeetingNotHeld($this->contract($id), 'It was cancelled.', self::HR), 'reason'));
    }

    public function test_an_extension_clears_the_held_record_so_the_next_decision_needs_a_new_meeting_held(): void
    {
        $contract = $this->readyToDecide();
        $minutes = ProbationReview::where('contract_id', $contract->id)->value('meeting_minutes_document_id');

        $review = $this->service()->extend($contract, 3, 'More time.', $this->pdf(), $this->pdf(), self::HR);

        $this->assertNull($review->meeting_held_at);
        $this->assertNull($review->meeting_held_attendees);
        $this->assertNull($review->meeting_minutes_document_id);
        $this->assertNotNull(DB::table('employee_documents')->find($minutes), 'the old minutes stay on file');
        $this->assertStringContainsString('Enter the review meeting date first', $this->error(fn () => $this->service()->confirm($this->contract($contract->id), 'Good.', $this->pdf(), self::HR), 'comments'));
    }

    public function test_the_dashboard_counts_a_meeting_day_that_has_not_been_recorded_and_a_recorded_one_waiting_for_the_decision(): void
    {
        $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-01 09:00:00');
        $this->service()->scheduleMeeting($this->contract(1), CarbonImmutable::parse('2027-06-20 10:00:00'), null, [], self::HR);
        $this->assertSame(0, $this->service()->dashboardTasks()['count'], 'a meeting still to come is not a task');

        $this->clock('2027-06-20 18:00:00');
        $this->assertSame(1, $this->service()->dashboardTasks()['count'], 'the meeting day has come: record that it was held');
        $this->assertSame('Meeting due: record that it was held', $this->service()->state($this->contract(1))['label']);

        $this->service()->recordMeetingHeld($this->contract(1), CarbonImmutable::parse('2027-06-20 10:00:00'), [1], $this->pdf(), null, self::HR);
        $this->assertSame(1, $this->service()->dashboardTasks()['count'], 'held, and waiting for the decision');
    }

    public function test_on_the_day_of_the_meeting_nothing_can_be_recorded_before_its_planned_time(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-06-20 09:00:00');
        $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2027-06-20 14:00:00'), null, [1], self::HR);

        $this->clock('2027-06-20 13:59:00');
        $this->assertSame('meeting_set', $this->stage($id, '2027-06-20 13:59'));
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027 at 14:00', $this->error(fn () => $this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-20 13:00:00'), [1], $this->pdf(), null, self::HR), 'held_at'));
        $this->assertStringContainsString('still to come, on 20 Jun 2027 at 14:00', $this->error(fn () => $this->service()->recordMeetingNotHeld($this->contract($id), 'It was cancelled.', self::HR), 'reason'));
        $this->assertStringContainsString('The review meeting is on 20 Jun 2027 at 14:00', $this->error(fn () => $this->service()->confirm($this->contract($id), 'Good.', $this->pdf(), self::HR), 'comments'));
        $this->assertSame(0, $this->service()->dashboardTasks()['count'], 'not a task yet');

        $this->clock('2027-06-20 14:01:00');
        $this->assertSame('meeting_due', $this->stage($id, '2027-06-20 14:01'));
        $this->assertSame(1, $this->service()->dashboardTasks()['count']);
        $this->assertNotNull($this->service()->recordMeetingHeld($this->contract($id), CarbonImmutable::parse('2027-06-20 14:00:00'), [1], $this->pdf(), null, self::HR)->meeting_held_at, 'recorded once the time has come');
    }

    public function test_a_meeting_cannot_be_set_before_the_contract_starts(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);
        $this->clock('2027-01-02 09:00:00');

        $message = $this->error(fn () => $this->service()->scheduleMeeting($this->contract($id), CarbonImmutable::parse('2026-12-31 10:00:00'), null, [1], self::HR), 'meeting_at');

        $this->assertStringContainsString('cannot be before the contract starts on 01 Jan 2027', $message);
        $this->assertSame(0, ProbationReview::count(), 'nothing was saved');
        $this->assertNull(ProbationReview::where('contract_id', $id)->value('meeting_at'));
    }

    public function test_the_meeting_held_migration_adds_its_columns_and_the_minutes_document_type_once(): void
    {
        foreach (['meeting_held_at', 'meeting_held_attendees', 'meeting_held_by', 'meeting_held_recorded_at', 'meeting_minutes_document_id', 'meeting_held_notes'] as $column) {
            $this->assertTrue(Schema::hasColumn('hr_probation_reviews', $column), $column);
        }

        (require database_path('migrations/2026_12_10_110000_add_meeting_held_to_probation_reviews.php'))->up(); // safe to run twice

        $this->assertSame(1, DB::table('document_types')->where('name', 'Probation Meeting Minutes')->count());
    }

    public function test_the_migration_adds_the_tables_and_the_three_document_types_once(): void
    {
        $this->assertTrue(Schema::hasTable('hr_probation_reviews'));
        $this->assertTrue(Schema::hasTable('hr_probation_events'));

        $migration = require database_path('migrations/2026_11_25_100000_create_probation_review_tables.php');
        $migration->up(); // safe to run twice

        foreach (['Probation Evaluation Form', 'Probation Extension Agreement', 'Probation Termination Letter'] as $name) {
            $this->assertSame(1, DB::table('document_types')->where('name', $name)->count(), $name);
        }
    }

    public function test_the_spec_example_of_a_six_month_probation_from_1_january_2027(): void
    {
        $id = $this->contractWithProbation(1, '2027-01-01', 6);

        $this->assertSame('2027-06-30', ContractPeriod::probationEnd('2027-01-01', 6)->toDateString());
        $this->assertSame('2027-05-30', $this->service()->state($this->contract($id))['starts_on']->toDateString(), 'the reminder begins around 1 June');
    }
}
