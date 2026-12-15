@php($canUseStaffMessaging = auth()->user()?->canUseStaffMessaging())
<li class="header-notifications">
    <a href="{{ route('notifications.center') }}" class="notification-bell-trigger" id="hr-notification-bell" aria-label="Notification center" title="Notification center"
        @if (request()->routeIs('notifications.center')) aria-current="page" @endif
        data-user-id="{{ auth()->id() }}" data-feed-url="{{ route('notifications.feed') }}"
        data-read-base="{{ url('/notifications') }}"
        @if ($canUseStaffMessaging) data-staff-messaging-url="{{ route('staff-messaging.index') }}" @endif>
        <svg class="notification-bell-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" />
            <path d="M10 21h4M12 2V1" />
        </svg>
        <span id="hr-notification-count" class="notification-bell-count d-none" aria-hidden="true"></span>
    </a>
</li>
<script src="{{ asset('assets/js/notification-bell.js') }}?v={{ filemtime(public_path('assets/js/notification-bell.js')) }}" defer></script>
