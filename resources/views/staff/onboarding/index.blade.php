@extends('layouts.main')
@section('content')
@php
    $tabs = ['in_progress' => 'In progress', 'finished' => 'Finished', 'closed' => 'Cancelled or failed'];
    $marks = ['complete' => ['check_circle', 'text-success', 'complete'], 'problem' => ['error', 'text-danger', 'has a problem'], 'pending' => ['radio_button_unchecked', 'text-muted', 'not done yet']];
    // What the search and "Started as" filter carry from one link to the next
    $keep = array_filter(['q' => $search, 'source' => $source], fn ($value) => $value !== null && $value !== '');
@endphp
<style>
    .onboarding-stages { display: inline-flex; flex-wrap: nowrap; gap: 2px; align-items: center; }
    .onboarding-stages .material-symbols-outlined { font-size: 18px; }
    .onboarding-stages .stage-gap { width: 6px; }

    .ob-tabs { display: flex; gap: 4px; border-bottom: 1px solid #e3e7ee; margin-bottom: 16px; flex-wrap: wrap; }
    .ob-tab { padding: 9px 16px; border-bottom: 3px solid transparent; color: #475467; text-decoration: none; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; margin-bottom: -1px; }
    .ob-tab:hover { color: #1d4ed8; }
    .ob-tab.active { color: #1d4ed8; border-bottom-color: #1d4ed8; }
    .ob-tab .ob-count { background: #eef1f6; color: #475467; border-radius: 999px; padding: 1px 9px; font-size: 12px; font-weight: 600; }
    .ob-tab.active .ob-count { background: #1d4ed8; color: #fff; }

    .ob-filters { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 12px; }
    .ob-filters .ob-search { position: relative; flex: 1 1 280px; max-width: 420px; }
    .ob-filters .ob-search .material-symbols-outlined { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 20px; color: #98a2b3; pointer-events: none; }
    .ob-filters .ob-search input { padding-left: 38px; }
    .ob-filters select { width: auto; min-width: 170px; }

    .ob-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; align-items: center; }
    .ob-chips .ob-chips-label { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #667085; margin-right: 2px; }
    .ob-chip { display: inline-flex; align-items: center; gap: 7px; padding: 4px 12px; border-radius: 999px; border: 1px solid #d5dbe5; background: #fff; color: #344054; font-size: 13px; text-decoration: none; }
    .ob-chip:hover { border-color: #1d4ed8; color: #1d4ed8; }
    .ob-chip .ob-chip-count { background: #eef1f6; border-radius: 999px; padding: 0 7px; font-size: 11.5px; font-weight: 600; }
    .ob-chip.active { background: #1d4ed8; border-color: #1d4ed8; color: #fff; }
    .ob-chip.active .ob-chip-count { background: rgba(255, 255, 255, .22); color: #fff; }

    .onboarding-table { background: #fff; border: 1px solid #e3e7ee; border-radius: 10px; overflow: hidden; }
    .onboarding-table thead th { background: #f6f8fb; color: #475467; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; font-weight: 600; border-bottom: 1px solid #e3e7ee; white-space: nowrap; }
    .onboarding-table tbody tr:hover { background: #f8fafd; }
    .onboarding-table td { vertical-align: middle; }

    .ob-avatar { width: 36px; height: 36px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 36px; }
    .ob-avatar .material-symbols-outlined { font-size: 20px; }
    .ob-avatar.invitation { background: #e0ecff; color: #1d4ed8; }
    .ob-avatar.hr { background: #e5f4ea; color: #1e7a46; }

    .ob-badge { display: inline-block; padding: 3px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; }
    .ob-badge.info { background: #e0f2fe; color: #075985; }
    .ob-badge.warning { background: #fef3c7; color: #92400e; }
    .ob-badge.primary { background: #e0e7ff; color: #3730a3; }
    .ob-badge.secondary { background: #eceff3; color: #475467; }
    .ob-badge.success { background: #dcfce7; color: #166534; }
    .ob-badge.danger { background: #fee2e2; color: #991b1b; }

    .ob-age-warn { color: #b45309; font-weight: 600; }
    .ob-age-late { color: #b42318; font-weight: 600; }
    .ob-progress-count { font-size: 12px; color: #667085; margin-top: 2px; }
    .ob-empty { padding: 36px 12px; text-align: center; color: #667085; }
    .ob-empty .material-symbols-outlined { font-size: 38px; color: #b8c0cc; display: block; margin: 0 auto 6px; }
</style>
<div class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h3 class="mb-0">Staff onboarding</h3>
        <div class="d-flex gap-2">
            <a class="btn btn-outline-primary" href="{{ route('staff.create') }}">Add staff directly</a>
            <a class="btn btn-primary" href="{{ route('staff.onboarding.create') }}">Invite staff</a>
        </div>
    </div>
    <p class="text-muted">Everyone being onboarded is here, whether HR invited them to fill in their own form or added them directly on Add Staff.
        The stages are the tabs of Add Staff, then the contract, which is added once the staff member is saved.</p>

    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

    <nav class="ob-tabs" aria-label="Onboarding groups">
        @foreach($tabs as $key => $label)
        <a class="ob-tab {{ $show === $key ? 'active' : '' }}" href="{{ route('staff.onboarding.index', ['show' => $key] + $keep) }}" @if($show === $key) aria-current="page" @endif>
            {{ $label }} <span class="ob-count">{{ $counts[$key] }}</span>
        </a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('staff.onboarding.index') }}" class="ob-filters" role="search">
        <input type="hidden" name="show" value="{{ $show }}">
        @if($status)<input type="hidden" name="status" value="{{ $status }}">@endif
        <div class="ob-search">
            <span class="material-symbols-outlined" aria-hidden="true">search</span>
            <input type="search" name="q" value="{{ $search }}" class="form-control" placeholder="Search name, email or staff number" aria-label="Search onboardings" maxlength="100">
        </div>
        <select name="source" class="form-select" aria-label="Started as" onchange="this.form.submit()">
            <option value="">Started as: anyone</option>
            @foreach(\App\Services\StaffOnboardingTracker::SOURCES as $value => $name)
            <option value="{{ $value }}" @selected($source === $value)>Started as: {{ $name }}</option>
            @endforeach
        </select>
        <button class="btn btn-primary" type="submit">Search</button>
        @if($filtered)
        <a class="btn btn-link" href="{{ route('staff.onboarding.index', ['show' => $show]) }}">Clear filters</a>
        @endif
    </form>

    @if(count($statuses) > 1)
    <div class="ob-chips" role="group" aria-label="Filter by status">
        <span class="ob-chips-label">Status</span>
        <a class="ob-chip {{ $status === null ? 'active' : '' }}" href="{{ route('staff.onboarding.index', ['show' => $show] + $keep) }}">All <span class="ob-chip-count">{{ $narrowed->count() }}</span></a>
        @foreach($statuses as $key => [$statusLabel, $colour])
            @php
                $statusCount = $statusCounts[$key] ?? 0;
            @endphp
            @if($statusCount > 0 || $status === $key)
            <a class="ob-chip {{ $status === $key ? 'active' : '' }}" href="{{ route('staff.onboarding.index', ['show' => $show, 'status' => $key] + $keep) }}" @if($status === $key) aria-current="true" @endif>
                {{ $statusLabel }} <span class="ob-chip-count">{{ $statusCount }}</span>
            </a>
            @endif
        @endforeach
    </div>
    @endif

    <div class="table-responsive onboarding-table">
        <table class="table table-borderless align-middle mb-0" id="onboardingTable">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Status</th>
                    @unless($show === 'closed')
                    <th>Stages</th>
                    <th>Now at</th>
                    @endunless
                    <th>{{ $show === 'in_progress' ? 'Days open' : ($show === 'finished' ? 'Finished' : 'Started') }}</th>
                    <th>Staff No.</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            @forelse($onboardings as $row)
                @php
                    [$statusLabel, $colour] = \App\Services\StaffOnboardingTracker::STATUSES[$row['status_key']] ?? [$row['status_label'], 'secondary'];
                    $stagesDone = collect($row['stages'])->where('status', 'complete')->count();
                @endphp
                <tr data-onboarding="{{ $row['key'] }}" data-status="{{ $row['status_key'] }}">
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <span class="ob-avatar {{ $row['source'] === 'Invitation' ? 'invitation' : 'hr' }}" aria-hidden="true">
                                <span class="material-symbols-outlined">{{ $row['source'] === 'Invitation' ? 'forward_to_inbox' : 'person_add' }}</span>
                            </span>
                            <div>
                                <div class="fw-semibold">{{ $row['name'] }}</div>
                                <div class="small text-muted">
                                    {{ $row['source'] }}@if($row['email'] && $row['email'] !== $row['name']) · {{ $row['email'] }}@endif
                                    @if($row['started_by']) · by {{ $row['started_by'] }}@endif
                                </div>
                            </div>
                        </div>
                    </td>
                    <td><span class="ob-badge {{ $colour }}" title="{{ $row['status_label'] }}">{{ $statusLabel }}</span></td>
                    @unless($show === 'closed')
                    <td>
                        @if($row['group'] !== 'closed')
                        <span class="onboarding-stages">
                            @foreach($row['stages'] as $stage)
                                @if($stage['key'] === 'contract')<span class="stage-gap"></span>@endif
                                @php
                                    [$icon, $markColour, $word] = $marks[$stage['status']] ?? $marks['pending'];
                                @endphp
                                <span class="material-symbols-outlined {{ $markColour }}" title="{{ $stage['label'] }}: {{ $word }}" aria-label="{{ $stage['label'] }}: {{ $word }}">{{ $icon }}</span>
                            @endforeach
                        </span>
                        <div class="ob-progress-count">{{ $stagesDone }} of {{ count($row['stages']) }} done</div>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td>{{ $row['now_at'] }}</td>
                    @endunless
                    <td>
                        @if($show === 'in_progress')
                            <span class="{{ $row['days_open'] >= 30 ? 'ob-age-late' : ($row['days_open'] >= 14 ? 'ob-age-warn' : '') }}">{{ $row['days_open'] }} {{ $row['days_open'] === 1 ? 'day' : 'days' }}</span>
                            @if($row['expires_at'])<div class="small text-muted">link expires {{ $row['expires_at']->format('d M Y') }}</div>@endif
                        @elseif($show === 'finished')
                            {{ $row['finished_at'] ? $row['finished_at']->format('d M Y') : '—' }}
                        @else
                            {{ $row['started_at']->format('d M Y') }}
                        @endif
                    </td>
                    <td>{{ $row['staff_number'] ?: '—' }}</td>
                    <td>
                        <div class="d-flex flex-wrap gap-1">
                        @foreach($row['actions'] as $action)
                            @if($action['method'] === 'delete')
                            <form method="POST" action="{{ $action['url'] }}" onsubmit="return confirm(@js($action['confirm'] ?? 'Are you sure?'))">
                                @csrf @method('DELETE')
                                <button class="btn btn-sm btn-{{ $action['style'] }}">{{ $action['label'] }}</button>
                            </form>
                            @else
                            <a class="btn btn-sm btn-{{ $action['style'] }}" href="{{ $action['url'] }}">{{ $action['label'] }}</a>
                            @endif
                        @endforeach
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="{{ $show === 'closed' ? 5 : 7 }}">
                    <div class="ob-empty">
                        <span class="material-symbols-outlined" aria-hidden="true">{{ $filtered ? 'search_off' : 'inbox' }}</span>
                        @if($filtered)
                            Nothing here matches these filters.
                            <div class="mt-2"><a class="btn btn-sm btn-outline-primary" href="{{ route('staff.onboarding.index', ['show' => $show]) }}">Clear filters</a></div>
                        @elseif($show === 'in_progress') Nobody is being onboarded right now.
                        @elseif($show === 'finished') Nothing has been finished yet.
                        @else Nothing has been cancelled or failed.
                        @endif
                    </div>
                </td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if($onboardings->total() > 0)
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
        <div class="small text-muted">Showing {{ $onboardings->firstItem() }}–{{ $onboardings->lastItem() }} of {{ $onboardings->total() }}@if($filtered) matching @endif</div>
        {{ $onboardings->links() }}
    </div>
    @endif
</div>
@endsection
