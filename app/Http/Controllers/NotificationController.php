<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\StaffConversation;
use App\Models\StaffMessage;
use App\Models\StaffMessageAttachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NotificationController extends Controller
{
    public function center(Request $request)
    {
        $user = $request->user();
        $filters = ['action' => 'Needs Action', 'updates' => 'System Updates'];
        if ($user->canUseStaffMessaging()) {
            $filters['staff'] = 'Staff Messages';
        }
        $counts = $this->sectionCounts($user);
        $requested = $request->query('filter');
        $activeFilter = is_string($requested) && isset($filters[$requested]) ? $requested
            : ($counts['action'] ? 'action' : ($counts['staff'] ? 'staff' : 'updates'));

        return response()->view('notifications.center', [
            'filters' => $filters,
            'counts' => $counts,
            'archives' => Schema::hasTable('inbox_archives'),
            'activeFilter' => $activeFilter,
            'uploadLimits' => $activeFilter === 'staff' ? StaffMessageAttachment::uploadLimits() : null,
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Poll unread arrivals for this user. The first request establishes a baseline
     * so signing in does not replay every historical notification as a new toast.
     */
    public function feed(Request $request)
    {
        $validated = $request->validate(['after_id' => 'nullable|integer|min:0', 'inbox' => 'sometimes|boolean']);
        $user = $request->user();
        $query = Notification::where('notifiable_type', get_class($user))->where('notifiable_id', $user->id);
        $latest = (int) (clone $query)->max('id');
        $items = collect();
        if (isset($validated['after_id'])) {
            $items = (clone $query)->unread()->where('id', '>', $validated['after_id'])
                ->orderBy('id')->limit(51)->get();
        }
        $hasMore = $items->count() > 50;
        $items = $items->take(50)->values();
        $this->personalizeLeaveMessages($items, $user);
        $unreadCount = (clone $query)->unread()->count();
        if (($validated['inbox'] ?? false) && $user->canUseStaffMessaging()) {
            $unreadCount += StaffMessage::unreadCountForUser($user->id);
        }

        return response()->json([
            'counts' => $request->boolean('sections') ? $this->sectionCounts($user) : null,
            'notifications' => $items->map(fn (Notification $item) => $this->notificationItem($item)),
            'unread_count' => $unreadCount,
            'cursor' => $hasMore ? (int) $items->last()->id : max($latest, (int) ($items->last()?->id ?? 0), (int) ($validated['after_id'] ?? 0)),
            'has_more' => $hasMore,
        ])->header('Cache-Control', 'no-store');
    }

    public function markUnread(Request $request, int $id)
    {
        $user = $request->user();
        Notification::where('notifiable_type', get_class($user))->where('notifiable_id', $user->id)
            ->findOrFail($id)->update(['read_at' => null]);

        return response()->noContent();
    }

    private function sectionCounts($user): array
    {
        $updates = Notification::where('notifiable_type', get_class($user))->where('notifiable_id', $user->id);
        $pending = 0;
        if (Schema::hasColumn('notifications', 'assignment_key')) {
            $pending = (clone $updates)->whereNotNull('assignment_key')->whereNull('resolved_at')->count();
            $updates->where(fn ($q) => $q->whereNull('assignment_key')->orWhereNotNull('resolved_at'));
        }
        return [
            'action' => $pending,
            'updates' => $updates->unread()->count(),
            'staff' => $user->canUseStaffMessaging() ? StaffMessage::unreadCountForUser($user->id) : 0,
        ];
    }

    public function archive(Request $request)
    {
        $input = $request->validate([
            'kind' => 'required|in:staff,notification',
            'id' => 'required|integer|min:1',
            'archive' => 'required|boolean',
            'last_message_id' => 'nullable|integer',
        ]);
        $user = $request->user();
        abort_unless(Schema::hasTable('inbox_archives'), 503);

        return DB::transaction(function () use ($input, $user) {
            $key = ['user_id' => $user->id, 'kind' => $input['kind'], 'item_id' => $input['id']];
            $last = null;
            if ($input['kind'] === 'staff') {
                abort_unless($user->canUseStaffMessaging(), 403);
                $thread = StaffConversation::forUser($user->id)->lockForUpdate()->findOrFail($input['id']);
                $last = $thread->messages()->max('id');
                abort_if($input['archive'] && (!$last || $last != ($input['last_message_id'] ?? null)), 409);
            } else {
                $item = Notification::where('notifiable_type', get_class($user))
                    ->where('notifiable_id', $user->id)->lockForUpdate()->findOrFail($input['id']);
                abort_if($input['archive'] && $item->assignment_key && !$item->resolved_at, 409);
            }
            if ($input['archive']) {
                DB::table('inbox_archives')->upsert([$key + ['last_message_id' => $last]], array_keys($key), ['last_message_id']);
            } else {
                DB::table('inbox_archives')->where($key)->delete();
            }

            return response()->noContent();
        });
    }

    public function inbox(Request $request)
    {
        $validated = $request->validate([
            'filter' => 'sometimes|in:all,action,staff,updates,sent,archived',
            'page' => 'sometimes|integer|min:1',
            'q' => 'nullable|string|max:100',
            'unread' => 'sometimes|boolean',
            'order' => 'sometimes|in:asc,desc',
            'since' => 'sometimes|date_format:Y-m-d',
        ]);
        $filter = $validated['filter'] ?? 'all';
        $user = $request->user();
        $canMessage = $user->canUseStaffMessaging();
        abort_if(in_array($filter, ['staff', 'sent'], true) && !$canMessage, 403);

        $notifications = Notification::where('notifiable_type', get_class($user))->where('notifiable_id', $user->id);
        $unreadCount = (clone $notifications)->unread()->count()
            + ($canMessage ? StaffMessage::unreadCountForUser($user->id) : 0);
        $rows = (clone $notifications)->selectRaw("id, 'notification' as kind, created_at as activity_at");
        $archives = Schema::hasTable('inbox_archives');
        abort_if(!$archives && $filter === 'archived', 503);
        if ($archives) {
            $saved = DB::table('inbox_archives')->where('user_id', $user->id);
            $rows->whereIn('id', (clone $saved)->where('kind', 'notification')->select('item_id'),
                'and', $filter !== 'archived');
        }
        $hasAssignments = Schema::hasColumns('notifications', ['assignment_key', 'resolved_at']);
        $pending = $hasAssignments
            ? (clone $notifications)->whereNotNull('assignment_key')->whereNull('resolved_at')->count()
            : null;
        $search = trim($validated['q'] ?? '');
        $pattern = '%'.mb_strtolower($search).'%';
        if ($search !== '') {
            $rows->where(fn ($q) => $q->whereRaw('LOWER(title) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(message) LIKE ?', [$pattern]));
        }
        if ($request->boolean('unread')) {
            $rows->unread();
        }
        if (in_array($filter, ['action', 'updates'], true)) {
            if ($filter === 'action' && !$hasAssignments) {
                return response()->json([
                    'items' => [], 'unread_count' => $unreadCount, 'has_more' => false, 'available' => false,
                ])->header('Cache-Control', 'no-store');
            }
            if ($hasAssignments) {
                $filter === 'action'
                    ? $rows->whereNotNull('assignment_key')->whereNull('resolved_at')
                    : $rows->where(fn ($q) => $q->whereNull('assignment_key')->orWhereNotNull('resolved_at'));
            }
        }

        $conversations = StaffConversation::forUser($user->id);
        if ($canMessage && in_array($filter, ['all', 'staff', 'sent', 'archived'], true) && !($filter === 'archived' && $request->boolean('sections'))) {
            $staffRows = (clone $conversations)->has('messages')
                ->selectRaw("id, 'staff' as kind, updated_at as activity_at");
            if ($archives) {
                // A newer reply returns the thread to each participant's inbox independently.
                $threads = (clone $saved)->where('kind', 'staff')->whereNotExists(fn ($q) => $q
                    ->from('cb_staff_messages')->whereColumn('conversation_id', 'inbox_archives.item_id')
                    ->whereColumn('cb_staff_messages.id', '>', 'inbox_archives.last_message_id'));
                $staffRows->whereIn('id', $threads->select('item_id'), 'and', $filter !== 'archived');
            }
            if ($filter === 'sent') {
                $staffRows->whereHas('messages', fn ($m) => $m->where('sender_id', $user->id));
            }
            if ($search !== '') {
                $staffRows->where(function ($q) use ($pattern, $user) {
                    $other = fn ($person) => $person->where('id', '!=', $user->id)
                        ->whereRaw('LOWER(name) LIKE ?', [$pattern]);
                    $q->whereHas('messages', fn ($m) => $m->whereRaw('LOWER(body) LIKE ?', [$pattern]))
                        ->orWhereHas('firstUser', $other)->orWhereHas('secondUser', $other);
                });
            }
            if ($request->boolean('unread')) {
                $staffRows->whereHas('messages', fn ($m) => $m->unreadBy($user->id));
            }
            $rows = in_array($filter, ['sent', 'staff'], true) ? $staffRows : $rows->unionAll($staffRows);
        }

        $order = $validated['order'] ?? 'desc';
        $page = DB::query()->fromSub($rows->toBase(), 'inbox_items')
            ->when($validated['since'] ?? null, fn ($q, $date) => $q->where('activity_at', '>=', $date))
            ->orderBy('activity_at', $order)->orderBy('kind')->orderBy('id', $order)->simplePaginate(15);
        $notificationItems = $notifications->whereKey($page->getCollection()->where('kind', 'notification')->pluck('id')->all())
            ->get()->keyBy('id');
        $this->personalizeLeaveMessages($notificationItems, $user);
        $staffIds = $page->getCollection()->where('kind', 'staff')->pluck('id')->all();
        $staffItems = $staffIds ? $conversations->whereKey($staffIds)
            ->with(['firstUser:id,name', 'secondUser:id,name', 'latestMessage'])
            ->withCount(['messages as unread_count' => fn ($query) => $query->unreadBy($user->id)])
            ->get()->keyBy('id') : collect();

        $items = $page->getCollection()->map(function ($row) use ($notificationItems, $staffItems, $user) {
            if ($row->kind === 'notification') {
                $item = $notificationItems->get($row->id);

                return $item ? $this->notificationItem($item) : null;
            }

            $item = $staffItems->get($row->id);
            if (!$item?->latestMessage) {
                return null;
            }
            $other = (int) $item->first_user_id === (int) $user->id ? $item->secondUser : $item->firstUser;

            return [
                'id' => $item->id,
                'kind' => 'staff',
                'last_message_id' => $item->latestMessage->id,
                'title' => $other?->name ?? 'Staff conversation',
                'message' => Str::limit($item->latestMessage->body ?: 'Attachment', 160),
                'action_url' => route('notifications.center', ['filter' => 'staff', 'conversation' => $item->id], false),
                'created_at' => $item->latestMessage->created_at,
                'unread' => $item->unread_count > 0,
            ];
        })->filter()->values();

        return response()->json([
            'items' => $items,
            'pending_count' => $pending,
            'counts' => $request->boolean('sections') ? $this->sectionCounts($user) : null,
            'unread_count' => $unreadCount,
            'has_more' => $page->hasMorePages(),
        ])->header('Cache-Control', 'no-store');
    }

    private function notificationItem(Notification $item): array
    {
        return [
            'id' => $item->id,
            'kind' => 'notification',
            'title' => $item->title,
            'message' => $item->message,
            'action_url' => $item->action_url,
            'created_at' => $item->created_at,
            'read_at' => $item->read_at,
            'unread' => !$item->isRead(),
            'forwarded_by' => $item->data['forwarded_by'] ?? null,
            'initiated_by' => $item->data['initiated_by'] ?? null,
            'stage' => $item->data['stage'] ?? null,
            'action_status' => $item->assignment_key ? ($item->resolved_at ? 'complete' : 'pending') : null,
            'action_label' => $item->assignment_key ? ($item->data['action_label'] ?? null) : null,
            // HR updates pop up when they arrive too, not only the items waiting for action (see Notification::POPUP_TYPE_PREFIXES)
            'popup' => Notification::popsUp($item->type),
        ];
    }

    /** Get the authenticated user's notification history. */
    public function index(Request $request)
    {
        if (!$request->expectsJson() && $request->prefers(['application/json', 'text/html']) === 'text/html') {
            return redirect()->route('notifications.center');
        }

        $user = Auth::user();
        
        $query = Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->orderBy('created_at', 'desc');

        // Filter by read/unread
        if ($request->has('unread_only') && $request->unread_only) {
            $query->unread();
        }

        $notifications = $query->paginate(20);
        $this->personalizeLeaveMessages($notifications->getCollection(), $user);

        return response()->json([
            'success' => true,
            'notifications' => $notifications,
            'unread_count' => $this->getUnreadCount(),
        ]);
    }

    private function personalizeLeaveMessages($items, $user): void
    {
        $legacy = $items->filter(fn ($item) => isset($item->data['staff_id'])
            && str_starts_with((string) $item->type, 'Leave')
            && str_contains((string) $item->message, ' applied for leave ('));
        if ($legacy->isEmpty()) return;
        $staffId = $user->linkedStaff()?->id;
        foreach ($legacy as $item) {
            $isApplicant = $staffId && (int) $item->data['staff_id'] === (int) $staffId;
            // The saved private link identifies alerts addressed to the relief recipient.
            $path = parse_url((string) $item->action_url, PHP_URL_PATH) ?: '';
            $isRelief = (bool) preg_match('#^/self-service/leave-handovers/[0-9]+$#', $path);
            $copy = \App\Services\Leave\LeaveNotificationMessage::legacyDisplay($item->type, $item->message, (bool) $isApplicant, $isRelief);
            if ($copy) {
                $item->title = $copy[0];
                $item->message = $copy[1];
            }
        }
    }

    /**
     * Get unread notifications count
     */
    public function getUnreadCount()
    {
        $user = Auth::user();
        
        return Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->unread()
            ->count();
    }

    /**
     * Mark a notification as read
     */
    public function markAsRead($id)
    {
        $user = Auth::user();
        
        $notification = Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->findOrFail($id);

        $notification->markAsRead();

        return response()->json([
            'success' => true,
            'message' => 'Notification marked as read',
            'unread_count' => $this->getUnreadCount(),
        ]);
    }

    /**
     * Mark all notifications as read
     */
    public function markAllAsRead()
    {
        $user = Auth::user();
        
        Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->unread()
            ->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'All notifications marked as read',
            'unread_count' => $user->canUseStaffMessaging() ? StaffMessage::unreadCountForUser($user->id) : 0,
        ]);
    }

    /**
     * Delete a notification
     */
    public function destroy($id)
    {
        $user = Auth::user();
        
        $notification = Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->findOrFail($id);

        abort_if($notification->assignment_key && !$notification->resolved_at, 409, 'This item is waiting for action.');
        $notification->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notification deleted',
            'unread_count' => $this->getUnreadCount(),
        ]);
    }

    /**
     * Get notification details
     */
    public function show($id)
    {
        $user = Auth::user();
        
        $notification = Notification::where('notifiable_type', get_class($user))
            ->where('notifiable_id', $user->id)
            ->findOrFail($id);

        // Mark as read when viewed
        if (!$notification->isRead()) {
            $notification->markAsRead();
        }

        return response()->json([
            'success' => true,
            'notification' => $notification,
            'unread_count' => $this->getUnreadCount(),
        ]);
    }
}
