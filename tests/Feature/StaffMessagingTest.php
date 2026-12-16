<?php

namespace Tests\Feature;

use App\Events\StaffMessagingUpdated;
use App\Models\Notification;
use App\Models\StaffConversation;
use App\Models\StaffMessage;
use App\Models\User;
use App\Services\ReturnApprovalInbox;
use App\Services\ReturnApprovalWorkflowService;
use App\Services\StaffPasswordPolicy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffMessagingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // These fixtures are isolated from the workstation's property database.
        config(['database.default' => 'messaging_test', 'database.connections.messaging_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('messaging_test');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->mock(StaffPasswordPolicy::class)->shouldReceive('requiresChange')->andReturn(false);
        Event::fake([StaffMessagingUpdated::class]);

        Schema::create('josya_users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('block')->default(false);
            $table->unsignedBigInteger('staff_id')->nullable();
        });
        Schema::create('sys_staff', function (Blueprint $table) {
            $table->id();
            $table->integer('current_status_id');
        });
        Schema::create('sys_user_staff_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('staff_id');
        });
        Schema::create('cb_role_user', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->string('user_type')->default(User::class);
        });
        Schema::create('cb_roles', function (Blueprint $table) {
            $table->id();
            $table->string('display_name');
        });
        DB::table('cb_roles')->insert([
            ['id' => 1, 'display_name' => 'Staff'], ['id' => 99, 'display_name' => 'Director'],
        ]);
        Schema::create('cb_sub_modules', function (Blueprint $table) {
            $table->id();
            $table->string('sub_module_url');
        });
        (require base_path('database/migrations/2026_11_06_141825_create_staff_messaging_tables.php'))->up();
        (require base_path('database/migrations/2026_11_06_160000_add_client_token_to_staff_messages.php'))->up();
        (require base_path('database/migrations/2026_11_11_170000_create_staff_message_attachments_table.php'))->up();

        foreach ([1 => 1, 2 => 4, 3 => 1, 4 => 2, 5 => 1, 7 => 1, 8 => 1] as $id => $status) {
            DB::table('sys_staff')->insert(['id' => $id, 'current_status_id' => $status]);
        }
        foreach (range(1, 8) as $id) {
            DB::table('josya_users')->insert([
                'id' => $id, 'name' => 'Staff ' . $id, 'block' => $id === 5,
                'staff_id' => in_array($id, [7, 8]) ? $id : null,
            ]);
            DB::table('cb_role_user')->insert(['user_id' => $id, 'role_id' => $id === 3 ? 99 : 1]);
        }
        foreach (range(1, 5) as $id) {
            DB::table('sys_user_staff_links')->insert(['user_id' => $id, 'staff_id' => $id]);
        }
        DB::table('sys_user_staff_links')->insert(['user_id' => 8, 'staff_id' => 4]);
        $this->actingAs(User::findOrFail(1));
    }

    private function conversation(int $first = 1, int $second = 2): StaffConversation
    {
        return StaffConversation::create(['first_user_id' => $first, 'second_user_id' => $second]);
    }

    public function test_the_notification_center_combines_private_conversations_and_workflow_messages(): void
    {
        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_add_workflow_assignments_to_notifications.php'))->up();
        (require base_path('database/migrations/2026_12_14_140000_create_inbox_archives.php'))->up();
        foreach ([$this->conversation(), $this->conversation(2, 3)] as $conversation) {
            $conversation->messages()->create(['body' => 'Private message', 'sender_id' => 2, 'client_token' => (string) Str::uuid()]);
        }

        $assignment = Notification::create([
            'type' => 'ReturnApprovalAssigned', 'notifiable_type' => User::class, 'notifiable_id' => 1, 'data' => [],
            'title' => 'Landlord return ready for review', 'action_url' => '/returns/123/details#approvals',
            'assignment_key' => 'return-approval:10', 'action_subject' => 'return-approval:1',
        ]);
        Notification::create([
            'type' => 'Announcement', 'notifiable_type' => User::class, 'notifiable_id' => 1,
            'title' => 'Office update', 'data' => [],
        ]);
        Notification::create([
            'type' => 'Announcement', 'notifiable_type' => User::class, 'notifiable_id' => 3,
            'title' => 'Another user’s update', 'data' => [],
        ]);

        $this->getJson('/notifications/inbox')->assertOk()->assertJsonCount(3, 'items')
            ->assertJsonPath('unread_count', 3)
            ->assertJsonMissing(['title' => 'Another user’s update']);
        $this->getJson('/notifications/feed?inbox=1')->assertOk()->assertJsonPath('unread_count', 3);
        $this->getJson('/notifications/inbox?filter=staff')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Staff 2');
        $this->getJson('/notifications/inbox?filter=updates')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Office update');

        $this->postJson("/notifications/{$assignment->id}/read")->assertOk();
        $this->getJson('/notifications/inbox?filter=action')->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.unread', false)->assertJsonPath('items.0.action_status', 'pending')
            ->assertJsonPath('items.0.action_url', '/returns/123/details#approvals');
        $this->deleteJson("/notifications/{$assignment->id}")->assertConflict();

        $this->getJson('/notifications/inbox?filter=action&unread=1')->assertOk()
            ->assertJsonCount(0, 'items')->assertJsonPath('pending_count', 1);
        $this->getJson('/notifications/inbox?q=OFFICE')->assertOk()
            ->assertJsonPath('items.0.title', 'Office update');
        $this->getJson('/notifications/inbox?q=Staff%202')->assertOk()
            ->assertJsonPath('items.0.kind', 'staff');
        $this->postJson("/notifications/{$assignment->id}/unread")->assertNoContent();
        $this->getJson('/notifications/inbox?filter=action&unread=1&order=asc')->assertJsonCount(1, 'items');
        $this->getJson('/notifications/inbox?since=2099-01-01')->assertJsonCount(0, 'items');
        $this->postJson("/notifications/{$assignment->id}/read")->assertOk();
        $move = ['kind' => 'notification', 'id' => $assignment->id, 'archive' => true];
        $this->postJson('/notifications/archive', $move)->assertConflict();
        $this->postJson('/notifications/archive', array_replace($move, ['id' => Notification::max('id')]))->assertNotFound();
        $assignment->update(['resolved_at' => now()]);
        $this->getJson('/notifications/inbox?filter=updates')->assertOk()
            ->assertJsonCount(2, 'items')->assertJsonPath('pending_count', 0)
            ->assertJsonFragment(['action_status' => 'complete']);
        $this->postJson('/notifications/read-all')->assertOk()->assertJsonPath('unread_count', 1);
        $this->getJson('/notifications/inbox?filter=sent')->assertOk();
        $this->postJson('/notifications/archive', $move)->assertNoContent();
        $this->getJson('/notifications/inbox?filter=archived')->assertOk()->assertJsonCount(1, 'items');
        $this->getJson('/notifications/inbox')->assertOk()->assertJsonCount(2, 'items');
        $this->postJson('/notifications/archive', array_replace($move, ['archive' => false]))->assertNoContent();
        $thread = $this->getJson('/notifications/inbox?filter=staff')->json('items.0');
        $this->postJson('/notifications/archive', $thread + ['archive' => true])->assertNoContent();
        $this->getJson('/notifications/inbox?filter=archived')->assertJsonPath('items.0.kind', 'staff');
        StaffConversation::findOrFail($thread['id'])->messages()->create([
            'body' => 'New reply', 'sender_id' => 2, 'client_token' => (string) Str::uuid(),
        ]);
        $this->getJson('/notifications/inbox?filter=archived')->assertJsonCount(0, 'items');
        $this->postJson('/notifications/archive', $thread + ['archive' => true])->assertConflict();
        $this->getJson('/notifications/inbox?filter=action')->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_two_staff_inboxes_follow_replies_and_private_archives(): void
    {
        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_14_140000_create_inbox_archives.php'))->up();
        $this->get('/notifications', ['Accept' => 'text/html'])->assertRedirect(route('notifications.center'));
        $this->getJson('/notifications')->assertOk()->assertJsonPath('success', true);
        $id = $this->conversation()->id;
        $base = '/staff-messaging/conversations/'.$id;
        $send = fn ($body) => $this->postJson($base.'/messages', [
            'body' => $body, 'client_token' => (string) Str::uuid(),
        ])->assertCreated()->json('message.id');
        $first = $send('Test handover');
        $this->getJson('/staff-messaging/conversations?unread=1')->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson('/staff-messaging/conversations?search=staff%202')->assertOk()->assertJsonCount(1, 'conversations');
        $this->getJson('/staff-messaging/conversations?search=Staff%201')->assertOk()->assertJsonCount(0, 'conversations');
        $this->getJson('/notifications/inbox?filter=sent')->assertJsonPath('items.0.unread', false);
        $this->actingAs(User::findOrFail(2));
        $this->getJson('/staff-messaging/conversations?unread=1')->assertOk()->assertJsonPath('conversations.0.id', $id);
        $item = $this->getJson('/notifications/inbox')->assertJsonPath('unread_count', 1)
            ->assertJsonPath('items.0.message', 'Test handover')->json('items.0');
        $this->postJson($base.'/read', ['through_id' => $first])->assertSuccessful();
        $this->postJson('/notifications/archive', $item + ['archive' => true])->assertNoContent();
        $this->getJson('/staff-messaging/conversations?archived=1')->assertJsonPath('conversations.0.id', $id);
        $this->getJson('/staff-messaging/conversations')->assertJsonCount(0, 'conversations');
        $this->getJson('/notifications/inbox')->assertJsonCount(0, 'items');
        $this->actingAs(User::findOrFail(1));
        $this->getJson('/notifications/inbox')->assertJsonCount(1, 'items');
        $send('Follow up');
        $this->actingAs(User::findOrFail(2));
        $this->getJson('/notifications/inbox')->assertJsonPath('items.0.message', 'Follow up');
        $send('Acknowledged');
        $this->actingAs(User::findOrFail(1));
        $this->getJson('/notifications/inbox')->assertJsonPath('unread_count', 1)
            ->assertJsonPath('items.0.message', 'Acknowledged');
    }

    public function test_shared_approvals_follow_the_assignee_and_close_on_outcome(): void
    {
        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_add_workflow_assignments_to_notifications.php'))->up();
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_type');
            $table->integer('request_id');
            $table->integer('current_level');
            $table->integer('current_approver_id')->nullable();
            $table->integer('initiated_by');
            $table->string('status');
        });
        Schema::create('approval_requests_logs', function (Blueprint $table) {
            $table->id();
            $table->integer('approval_request_id');
            $table->integer('approver_id');
        });
        $id = DB::table('approval_requests')->insertGetId([
            'request_type' => 'voucher', 'request_id' => 91, 'current_level' => 1,
            'current_approver_id' => 1, 'initiated_by' => 3, 'status' => 'pending',
        ]);
        $this->mock(\App\Observers\AuditLogsObserver::class)->shouldIgnoreMissing();
        DB::table('approval_requests_logs')->insert(['approval_request_id' => $id, 'approver_id' => 3]);
        $observer = new \App\Observers\ApprovalInboxObserver();
        \App\Models\ApprovalRequest::findOrFail($id)->save();
        $this->assertSame(1, Notification::count());
        $observer->sync($id);
        $this->getJson('/notifications/inbox?filter=action')->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.forwarded_by', 'Staff 3')
            ->assertJsonPath('items.0.stage', 'Approval level 1')
            ->assertJsonPath('items.0.action_url', '/accounting/pending/approvals?review='.$id);
        DB::table('approval_requests_logs')->insert(['approval_request_id' => $id, 'approver_id' => 1]);
        DB::table('approval_requests')->update(['current_approver_id' => 2, 'current_level' => 2]);
        $observer->sync($id);
        $this->getJson('/notifications/inbox?filter=action')->assertJsonCount(0, 'items');
        $this->assertEquals(2, Notification::whereNull('resolved_at')->sole()->notifiable_id);
        $this->actingAs(User::findOrFail(2));
        $this->getJson('/notifications/inbox?filter=action&sections=1')->assertOk()
            ->assertJsonPath('counts.action', 1)
            ->assertJsonPath('items.0.forwarded_by', 'Staff 1')
            ->assertJsonPath('items.0.initiated_by', 'Staff 3')
            ->assertJsonPath('items.0.stage', 'Approval level 2');
        DB::table('approval_requests')->update(['status' => 'changes_requested']);
        $observer->sync($id);
        $this->assertEquals(3, Notification::whereNull('resolved_at')->sole()->notifiable_id);
        DB::table('approval_requests')->update(['status' => 'approved', 'current_approver_id' => null]);
        $observer->sync($id);
        $observer->sync($id);
        $this->assertSame(0, Notification::whereNotNull('assignment_key')->whereNull('resolved_at')->count());
        $this->assertEquals(3, Notification::where('type', 'ApprovalOutcome')->sole()->notifiable_id);
    }

    public function test_a_return_workflow_hands_off_the_inbox_assignment_and_closes_it_on_approval(): void
    {
        (require base_path('database/migrations/2026_01_23_115917_create_notifications_table.php'))->up();
        (require base_path('database/migrations/2026_12_01_100000_add_workflow_assignments_to_notifications.php'))->up();
        $item = (object) ['id' => 12, 'item_id' => 456, 'item_reference' => 'RET-456', 'initiated_by' => 1];
        $workflow = $this->mock(ReturnApprovalWorkflowService::class);
        $workflow->shouldReceive('eligibleUserIds')->with($item, 2)->andReturn([1, 2, 5]);
        $workflow->shouldReceive('actorRefusal')->with($item, 2, 1)->andReturn('The submitter cannot review.');
        $workflow->shouldReceive('actorRefusal')->with($item, 2, 2)->andReturnNull();
        $workflow->shouldReceive('eligibleUserIds')->with($item, 3)->andReturn([3]);
        $workflow->shouldReceive('actorRefusal')->with($item, 3, 3)->andReturnNull();
        $inbox = app(ReturnApprovalInbox::class);

        DB::transaction(function () use ($inbox, $item) {
            $inbox->transition($item, 20, 2, 1);
            $inbox->transition($item, 20, 2, 1);
        });
        $first = Notification::sole();
        $this->assertSame(2, (int) $first->notifiable_id);
        $this->assertStringEndsWith('#approvals', $first->action_url);
        $path = parse_url($first->action_url, PHP_URL_PATH);
        $this->assertSame(456, decrypt(explode('/', $path)[2]));

        DB::transaction(fn () => $inbox->transition($item, 21, 3, 2));
        $this->assertNotNull($first->fresh()->resolved_at);
        $this->assertSame(3, (int) Notification::whereNull('resolved_at')->sole()->notifiable_id);

        DB::transaction(fn () => $inbox->transition($item, 22, 2, 3, returned: true));
        $sentBack = Notification::whereNotNull('assignment_key')->whereNull('resolved_at')->sole();
        $this->assertSame(2, (int) $sentBack->notifiable_id);
        $this->assertSame('Staff 3', $sentBack->data['forwarded_by']);
        $this->assertSame('Staff 1', $sentBack->data['initiated_by']);
        $this->assertSame('Landlord return sent back', $sentBack->title);
        $this->assertSame(1, (int) Notification::whereNull('assignment_key')->sole()->notifiable_id);

        DB::transaction(fn () => $inbox->transition($item, 23, null, 3));
        $this->assertNotNull($sentBack->fresh()->resolved_at);
        $this->assertSame(0, Notification::whereNotNull('assignment_key')->whereNull('resolved_at')->count());
        $approved = Notification::whereNull('assignment_key')->where('title', 'Landlord return approved')->sole();
        $this->assertSame(1, (int) $approved->notifiable_id);
        $this->assertSame('Landlord return approved', $approved->title);
    }

    public function test_attachments_are_private_and_a_retry_does_not_store_them_twice(): void
    {
        $disk = Storage::fake('staff-attachments');
        $conversation = $this->conversation();
        $url = "/staff-messaging/conversations/{$conversation->id}/messages";
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ3sAAAAASUVORK5CYII=');
        $token = (string) Str::uuid();
        $makeUpload = function ($name, $contents) {
            $fake = UploadedFile::fake()->createWithContent($name, $contents);
            // Use an actual UploadedFile for MIME detection rather than the fake's filename-based MIME.
            return [$fake, new UploadedFile($fake->getPathname(), $name, null, UPLOAD_ERR_OK, true)];
        };
        $send = function ($contents) use ($makeUpload, $url, $token, $png) {
            [$pdfTemp, $pdfFile] = $makeUpload('note.pdf', $contents);
            [$pngTemp, $pngFile] = $makeUpload('photo.png', $png);

            return $this->post($url, ['client_token' => $token, 'attachments' => [$pdfFile, $pngFile]], ['Accept' => 'application/json']);
        };

        $result = $send($pdf)->assertCreated()
            ->assertJsonPath('message.body', '')->assertJsonPath('message.attachment_count', 2)
            ->assertJsonMissingPath('message.attachments.0.storage_path')->json('message');
        $send($pdf)->assertOk()->assertJsonPath('message.id', $result['id']);
        $send($pdf."\nchanged")->assertConflict();
        $this->assertCount(2, $disk->allFiles());
        $this->assertSame(1, StaffMessage::count());

        $this->actingAs(User::findOrFail(2));
        $this->getJson($url)->assertOk()->assertJsonPath('messages.0.attachments.1.name', 'photo.png');
        $this->getJson('/staff-messaging/conversations')->assertOk()->assertJsonPath('conversations.0.latest_message.attachment_count', 2);
        $download = $this->get($result['attachments'][0]['url'])->assertOk()->assertDownload('note.pdf');
        $this->assertSame($pdf, $download->streamedContent());
        $this->actingAs(User::findOrFail(3));
        $this->getJson($result['attachments'][0]['url'])->assertNotFound();
    }

    public function test_disguised_file_is_rejected_without_creating_a_message(): void
    {
        $disk = Storage::fake('staff-attachments');
        $conversation = $this->conversation();
        $temp = UploadedFile::fake()->createWithContent('fake.png', '<html>Not an image</html>');
        $file = new UploadedFile($temp->getPathname(), 'fake.png', 'image/png', UPLOAD_ERR_OK, true);
        $this->post("/staff-messaging/conversations/{$conversation->id}/messages", [
            'client_token' => (string) Str::uuid(),
            'attachments' => [$file],
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachments.0');
        $this->assertSame([], $disk->allFiles());
        $this->assertSame(0, StaffMessage::count());
    }

    private function message(StaffConversation $conversation, int $sender, string $body = 'Hello'): StaffMessage
    {
        return StaffMessage::create([
            'conversation_id' => $conversation->id, 'sender_id' => $sender,
            'body' => $body, 'client_token' => (string) Str::uuid(),
        ]);
    }

    public function test_starting_from_either_side_reuses_one_conversation(): void
    {
        $first = $this->postJson('/staff-messaging/conversations', ['user_id' => 2])
            ->assertCreated()->json('conversation.id');
        $this->actingAs(User::findOrFail(2));
        $this->postJson('/staff-messaging/conversations', ['user_id' => 1])
            ->assertOk()->assertJsonPath('conversation.id', $first);
        $this->assertSame(1, StaffConversation::count());
        $this->postJson('/staff-messaging/conversations', ['user_id' => 2])->assertUnprocessable();
    }

    public function test_directory_and_eligibility_honor_staff_link_precedence_and_legacy_accounts(): void
    {
        $this->getJson('/staff-messaging/directory')->assertOk()->assertJsonPath('users', [
            ['id' => 2, 'name' => 'Staff 2', 'role' => 'Staff'],
            ['id' => 3, 'name' => 'Staff 3', 'role' => 'Director'],
            ['id' => 7, 'name' => 'Staff 7', 'role' => 'Staff'],
        ]);
        foreach ([4, 5, 6, 8] as $id) {
            $this->postJson('/staff-messaging/conversations', ['user_id' => $id])->assertUnprocessable();
        }
        $this->actingAs(User::findOrFail(5));
        $this->getJson('/staff-messaging/directory')->assertForbidden();
        $this->postJson('/staff-messaging/conversations', ['user_id' => 1])->assertForbidden();
    }

    public function test_send_uses_session_identity_and_retries_do_not_duplicate_messages(): void
    {
        $conversation = $this->conversation();
        $payload = ['body' => '  Hello colleague  ', 'client_token' => (string) Str::uuid(), 'sender_id' => 3, 'read_at' => now()];
        $url = '/staff-messaging/conversations/' . $conversation->id . '/messages';
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('message.sender_id', 1)
            ->assertJsonPath('message.body', 'Hello colleague')->assertJsonPath('message.read_at', null)->json('message.id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('message.id', $id);
        $this->assertSame(1, StaffMessage::count());
        $this->postJson($url, array_replace($payload, ['body' => 'Different message']))->assertConflict();
        Event::assertDispatchedTimes(StaffMessagingUpdated::class, 1);
        Event::assertDispatched(StaffMessagingUpdated::class, function ($event) {
            $channels = array_map(fn ($channel) => $channel->name, $event->broadcastOn());
            $this->assertSame(['private-staff-messaging.user.1', 'private-staff-messaging.user.2'], $channels);
            $this->assertArrayNotHasKey('body', get_object_vars($event));
            return $event->kind === 'message_created';
        });
    }

    public function test_nonparticipant_director_cannot_read_send_or_mark_messages_read(): void
    {
        $conversation = $this->conversation();
        $message = $this->message($conversation, 1, 'Private content');
        $this->actingAs(User::findOrFail(3));
        Gate::before(fn () => true);
        $base = '/staff-messaging/conversations/' . $conversation->id;
        $this->getJson($base . '/messages')->assertNotFound();
        $this->postJson($base . '/messages', ['body' => 'Intrusion', 'client_token' => (string) Str::uuid()])->assertNotFound();
        $this->postJson($base . '/read', ['through_id' => $message->id])->assertNotFound();
        $this->getJson('/staff-messaging/conversations')->assertJsonPath('conversations', []);
        $this->getJson('/staff-messaging/unread-count')->assertJsonPath('unread_count', 0);
        $this->assertNull($message->fresh()->read_at);
    }

    public function test_live_delivery_failure_preserves_the_saved_message_and_safe_retry(): void
    {
        $dispatcher = \Mockery::mock(Event::getFacadeRoot())->makePartial();
        $dispatcher->shouldReceive('dispatch')
            ->with(\Mockery::type(StaffMessagingUpdated::class))
            ->andThrow(new \RuntimeException('Simulated live delivery outage'));
        Event::swap($dispatcher);
        $conversation = $this->conversation();
        $payload = ['body' => 'Saved during an outage', 'client_token' => (string) Str::uuid()];
        $url = '/staff-messaging/conversations/' . $conversation->id . '/messages';
        $id = $this->postJson($url, $payload)->assertCreated()->json('message.id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('message.id', $id);
        $this->assertSame(1, StaffMessage::count());
    }

    public function test_read_markers_only_change_received_messages_through_the_displayed_boundary(): void
    {
        $conversation = $this->conversation();
        $first = $this->message($conversation, 1, 'First');
        $own = $this->message($conversation, 2, 'Reply');
        $later = $this->message($conversation, 1, 'Later');
        $this->actingAs(User::findOrFail(2));
        $this->getJson('/staff-messaging/unread-count')->assertJsonPath('unread_count', 2);
        $this->postJson('/staff-messaging/conversations/' . $conversation->id . '/read', ['through_id' => $own->id])
            ->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('unread_count', 1);
        $this->assertNotNull($first->fresh()->read_at);
        $this->assertNull($own->fresh()->read_at);
        $this->assertNull($later->fresh()->read_at);
        $this->getJson('/staff-messaging/unread-count')->assertJsonPath('unread_count', 1);
    }

    public function test_history_and_incremental_updates_are_ordered_and_paginated(): void
    {
        $conversation = $this->conversation();
        foreach (range(1, 55) as $number) $this->message($conversation, 1, 'Message ' . $number);
        $url = '/staff-messaging/conversations/' . $conversation->id . '/messages';
        $recent = $this->getJson($url)->assertOk()->assertJsonCount(50, 'messages')->assertJsonPath('has_more', true);
        $this->assertSame('Message 6', $recent->json('messages.0.body'));
        $this->getJson($url . '?before_id=6')->assertOk()->assertJsonCount(5, 'messages')->assertJsonPath('has_more', false);
        $this->getJson($url . '?after_id=50')->assertOk()->assertJsonCount(5, 'messages')->assertJsonPath('messages.0.body', 'Message 51');
        $this->getJson($url . '?before_id=6&after_id=50')->assertUnprocessable();
        $this->getJson('/staff-messaging/conversations')->assertJsonPath('conversations.0.latest_message.body', 'Message 55');
        $this->assertSame(55, StaffMessage::whereNull('read_at')->count());
    }

    public function test_blank_messages_and_foreign_read_markers_are_rejected(): void
    {
        $conversation = $this->conversation();
        $other = $this->conversation(2, 3);
        $foreign = $this->message($other, 2);
        $base = '/staff-messaging/conversations/' . $conversation->id;
        $this->postJson($base . '/messages', ['body' => " \n ", 'client_token' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($base . '/messages', ['body' => str_repeat('x', 5001), 'client_token' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($base . '/read', ['through_id' => $foreign->id])->assertUnprocessable();
        $this->assertSame(0, $conversation->messages()->count());
    }

    public function test_guest_and_other_users_cannot_authorize_the_private_channel(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => [
            'driver' => 'reverb', 'key' => 'test-key', 'secret' => 'test-secret', 'app_id' => 'test-app',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]]);
        Broadcast::purge('reverb');
        require base_path('routes/channels.php');
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-staff-messaging.user.1'])
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-staff-messaging.user.2'])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson('/staff-messaging/conversations')->assertUnauthorized();
    }
}
