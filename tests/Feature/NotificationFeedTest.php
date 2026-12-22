<?php

namespace Tests\Feature;

use App\Http\Controllers\NotificationController;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'notification_feed_test']);
        config(['database.connections.notification_feed_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('notifiable_type');
            $table->integer('notifiable_id');
            $table->text('data');
            $table->string('title');
            $table->text('message')->nullable();
            $table->string('action_url')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();
        });
    }

    private function notification(int $userId, bool $read = false): Notification
    {
        return Notification::create([
            'type' => 'LeaveApplicationSubmitted', 'notifiable_type' => User::class,
            'notifiable_id' => $userId, 'data' => ['private' => 'not part of the feed'],
            'title' => 'Leave application', 'message' => 'Please review.',
            'read_at' => $read ? now() : null,
        ]);
    }

    private function feed(int $userId, ?int $after = null): array
    {
        $request = Request::create('/notifications/feed', 'GET', $after === null ? [] : ['after_id' => $after]);
        $request->setUserResolver(fn () => (new User())->forceFill(['id' => $userId]));
        $response = app(NotificationController::class)->feed($request);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        return $response->getData(true);
    }

    public function test_initial_feed_counts_only_the_users_unread_notifications_without_replaying_old_toasts(): void
    {
        $own = $this->notification(1);
        $latest = $this->notification(1, true);
        $this->notification(2);
        $feed = $this->feed(1);
        $this->assertSame(1, $feed['unread_count']);
        $this->assertSame([], $feed['notifications']);
        $this->assertSame($latest->id, $feed['cursor']);

        $fresh = $this->notification(1);
        $this->notification(2);
        $feed = $this->feed(1, $latest->id);
        $this->assertSame([$fresh->id], array_column($feed['notifications'], 'id'));
        $this->assertArrayNotHasKey('data', $feed['notifications'][0]);
        $this->assertSame([], $this->feed(1, $feed['cursor'])['notifications']);
    }

    public function test_burst_arrivals_are_paged_without_losing_notifications(): void
    {
        $expected = [];
        for ($i = 0; $i < 55; $i++) {
            $expected[] = $this->notification(1)->id;
        }
        $first = $this->feed(1, 0);
        $this->assertCount(50, $first['notifications']);
        $this->assertTrue($first['has_more']);
        $second = $this->feed(1, $first['cursor']);
        $this->assertCount(5, $second['notifications']);
        $this->assertFalse($second['has_more']);
        $actual = array_merge(array_column($first['notifications'], 'id'), array_column($second['notifications'], 'id'));
        $this->assertSame($expected, $actual);
    }

    public function test_another_user_cannot_mark_someone_elses_notification_as_read(): void
    {
        $notification = $this->notification(1);
        $this->actingAs((new User())->forceFill(['id' => 2]));
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(NotificationController::class)->markAsRead($notification->id);
    }

    // ── which notifications pop up ────────────────────────────────────────

    /** Every HR type the app creates today, from the HR modules, plus ones from other modules that must stay quiet. */
    private const POPUP_TYPES = [
        'BonusRequestRequested' => true, 'BonusRequestApproved' => true, 'BonusRequestRejected' => true, 'BonusRequestCancelled' => true,
        'SalaryAdvanceRequested' => true, 'SalaryAdvanceWith_accountant' => true, 'SalaryAdvancePaid' => true,
        'FinalDuesSubmitted' => true, 'FinalDuesApproved' => true, 'FinalDuesPaid' => true, 'PayrollRun' => true,
        'PerformanceReviewWaitingForHr' => true, 'PerformanceMeetingScheduled' => true, 'PerformanceAppealFiled' => true,
        'ProbationMeetingScheduled' => true, 'RiskEscalation' => true, 'StaffExitCompleted' => true,
        'StaffOnboardingInvitationSent' => true, 'StaffOnboardingInvitationFailed' => true, 'Discipline' => true,
        'LeaveApplicationSubmitted' => true, 'LeaveAutoApproved' => true, 'LeaveRecall' => true,
        'EmployeeContractExpirySummary' => true, 'EmployeeContractExpiry' => true,
        // not HR: these keep their old behaviour
        'LeaseExpiring' => false, 'ReturnApprovalAssigned' => false, 'ReturnApprovalUpdated' => false, 'SupportTicket' => false,
        'Communication' => false, 'TenantExitLandlordConsentRequested' => false, 'StaffPasswordExpiring' => false, 'PropertyOwnershipTransferDue' => false,
    ];

    public function test_the_hr_types_pop_up_and_the_others_do_not(): void
    {
        foreach (self::POPUP_TYPES as $type => $pops) {
            $this->assertSame($pops, Notification::popsUp($type), $type . ($pops ? ' pops up' : ' stays quiet'));
        }
        $this->assertFalse(Notification::popsUp(null));
        $this->assertFalse(Notification::popsUp(''));
        $this->assertTrue(Notification::popsUp('SalaryAdvanceCancelled'), 'a new type of an HR family joins without a change');
        $this->assertFalse(Notification::popsUp('XLeaveSomething'), 'it has to start with the family name, not just contain it');
    }

    public function test_the_feed_tells_the_browser_which_notifications_to_pop_up(): void
    {
        $baseline = $this->notification(1, true);
        foreach (array_keys(self::POPUP_TYPES) as $type) {
            Notification::create(['type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => 1, 'data' => [], 'title' => $type, 'message' => 'm']);
        }

        $feed = $this->feed(1, $baseline->id);

        $this->assertCount(count(self::POPUP_TYPES), $feed['notifications']);
        $this->assertSame(self::POPUP_TYPES, array_column($feed['notifications'], 'popup', 'title'));
        $this->assertArrayNotHasKey('type', $feed['notifications'][0], 'only the flag is sent, not the internal type');
        $this->assertArrayNotHasKey('data', $feed['notifications'][0]);
    }

    public function test_an_item_waiting_for_action_is_still_marked_as_pending_whatever_its_type(): void
    {
        // The columns action items use, which the shared setup of this class leaves out
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('assignment_key')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->string('action_subject')->nullable();
        });
        $baseline = $this->notification(1, true);
        Notification::create(['type' => 'ReturnApprovalAssigned', 'notifiable_type' => User::class, 'notifiable_id' => 1, 'data' => [], 'title' => 'Return', 'message' => 'm', 'assignment_key' => 'return:5']);

        $item = $this->feed(1, $baseline->id)['notifications'][0];

        $this->assertSame('pending', $item['action_status']);
        $this->assertFalse($item['popup'], 'it pops through the action rule, not the HR one');
    }
}
