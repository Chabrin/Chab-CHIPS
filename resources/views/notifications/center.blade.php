@extends('layouts.main')

@section('content')
<div class="page-body nc-page">
    <main class="container-fluid notification-center" aria-label="Notification Centre">
        <section class="nc-shell">
            <nav class="nc-tabs" aria-label="Notification Centre sections">
                @foreach ($filters as $key => $label)
                    <a href="{{ route('notifications.center', ['filter' => $key]) }}"
                       @if ($activeFilter === $key) aria-current="page" @endif>
                        <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                            @if ($key === 'action')
                                <rect x="4" y="4" width="16" height="17" rx="3"/><path d="M9 2h6v4H9zM8 13l3 3 5-6"/>
                            @elseif ($key === 'updates')
                                <path d="M4 17h16l-2-4V9a6 6 0 0 0-12 0v4zM10 20q2 2 4 0M12 2v1"/>
                            @else
                                <path d="M5 4h14q2 0 2 2v10q0 2-2 2H9l-6 4V6q0-2 2-2zM7 9h10M7 13h6"/>
                            @endif
                        </svg>
                        {{ $label }} <span id="nc-count-{{ $key }}" @if (!$counts[$key]) hidden @endif>{{ $counts[$key] }}</span>
                    </a>
                @endforeach
            </nav>
            @if ($activeFilter === 'staff')
                @include('staff-messaging.workspace')
            @else
                <div class="nc-controls">
                    <div class="nc-tools">
                        <label class="nc-search">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="10" cy="10" r="6.5"/><path d="m15 15 6 6"/></svg>
                            <input type="search" id="nc-query" maxlength="100" aria-label="Search this section"
                                   placeholder="{{ $activeFilter === 'action' ? 'Search requests' : 'Search updates' }}">
                        </label>
                        <button type="button" class="nc-toggle" id="nc-toggle" aria-controls="nc-panel" aria-expanded="false">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 7h3m4 0h11M3 17h11m4 0h3"/><circle cx="8" cy="7" r="2"/><circle cx="16" cy="17" r="2"/></svg>
                            Filters <span id="nc-applied" hidden></span>
                            <svg aria-hidden="true" class="nc-chevron" viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg>
                        </button>
                        <button type="button" class="nc-text-action" id="nc-read-all" data-url="{{ route('notifications.mark-all-read') }}"
                                aria-label="Mark all notifications read" title="Mark all notifications read">
                            <svg aria-hidden="true" viewBox="0 0 24 24"><path d="m2 12 5 5L17 6M12 16l1 1L23 6"/></svg>
                            <span>Mark all as read</span>
                        </button>
                    </div>
                    <div class="nc-panel" id="nc-panel" role="group" aria-label="Filter options" hidden>
                        <label class="nc-field">From date
                            <input type="date" id="nc-since">
                        </label>
                        <label class="nc-field">Sort by
                            <select id="nc-order">
                                <option value="desc">Newest first</option>
                                <option value="asc">Oldest first</option>
                            </select>
                        </label>
                        <div class="nc-checks">
                            <label><input type="checkbox" id="nc-unread"> Unread only</label>
                            @if ($archives && $activeFilter === 'updates')
                                <label><input type="checkbox" id="nc-archived"> Archived</label>
                            @endif
                        </div>
                        <button type="button" class="nc-text-action" id="nc-reset">Reset filters</button>
                    </div>
                </div>
                <div id="nc-receipt" class="small px-3" role="status"></div>
                <div class="nc-layout nc-{{ $activeFilter }}">
                    <div class="nc-inbox">
                        <div id="hr-notification-list" aria-live="polite" aria-busy="true"
                             @if ($archives) data-archive="{{ route('notifications.archive') }}" @endif
                             data-url="{{ route('notifications.inbox') }}" data-filter="{{ $activeFilter }}">
                            <div class="notification-state">Loading</div>
                        </div>
                        <button type="button" id="hr-notification-more" class="btn btn-outline-primary btn-sm notification-list-more" hidden>Load more</button>
                    </div>
                    @if ($activeFilter === 'updates')
                        <section id="nc-reader" tabindex="-1" aria-label="Update details">
                            <div class="notification-state">Select an update to read it here.</div>
                        </section>
                    @endif
                </div>
            @endif
        </section>
    </main>
</div>
@endsection
