@extends('layouts.main')

@php
    $roleLabels = ['preparer' => 'Field officer / preparer', 'approver' => 'Approver', 'accounts' => 'Accounts'];
    $tiles = $report['tiles'];
    $monthKey = $month->format('Y-m');
    $pageUrl = fn (array $extra = []) => route('returns.due.page', array_merge(array_filter($filters, fn ($value, $key) => !in_array($key, ['month', 'day'], true) && $value !== null && $value !== '', ARRAY_FILTER_USE_BOTH), ['month' => $monthKey], $extra));
    $timing = function (string $state, $at) {
        $date = $at ? ' <span class="rd-muted">' . e($at->format('d M')) . '</span>' : '';

        return match ($state) {
            'on_time' => '<span class="rd-pill rd-pill-ok">On time</span>' . $date,
            'late' => '<span class="rd-pill rd-pill-late">Late</span>' . $date,
            'pending' => '<span class="rd-muted">Not yet</span>',
            default => '<span class="rd-muted">Date unknown</span>',
        };
    };
    // A count, or a quiet dash when it is zero, so the numbers that matter stand out
    $cell = fn (int $value, string $class = '') => $value > 0 ? '<span class="' . $class . '">' . $value . '</span>' : '<span class="rd-zero">&ndash;</span>';
    $share = fn (int $part, int $whole) => $whole > 0 ? round($part / $whole * 100, 2) : 0;
    // How a set of returns divides between the four outcomes: one stacked bar, with the counts spelled out for screen readers
    $outcomeBar = fn (array $cells) => '<div class="rd-bar" role="img" aria-label="' . e($cells['paid_on_time'] . ' paid on time, ' . $cells['paid_late'] . ' paid late, ' . $cells['paid_unknown'] . ' paid with the date unknown, ' . $cells['pending'] . ' not paid yet') . '">'
        . '<i class="rd-seg rd-seg-ok" style="width:' . $share($cells['paid_on_time'], $cells['due']) . '%"></i>'
        . '<i class="rd-seg rd-seg-late" style="width:' . $share($cells['paid_late'], $cells['due']) . '%"></i>'
        . '<i class="rd-seg rd-seg-unknown" style="width:' . $share($cells['paid_unknown'], $cells['due']) . '%"></i>'
        . '<i class="rd-seg rd-seg-wait" style="width:' . $share($cells['pending'], $cells['due']) . '%"></i></div>';
    $narrowed = array_filter($filters, fn ($value, $key) => !in_array($key, ['month', 'day'], true) && $value !== null && $value !== '', ARRAY_FILTER_USE_BOTH);
    $activeDays = array_filter($report['days'], fn ($cells) => $cells['due'] > 0);
    $quietDays = count($report['days']) - count($activeDays);
    $stageMax = max([1, ...array_values($report['stages'])]);
    $holderMax = max([1, ...array_column($report['holders'], 'pending')]);
    $delayMax = max([1, ...array_column($report['people'], 'delay_days')]);
    $thisMonth = \Carbon\Carbon::today()->format('Y-m');
    $paidShare = $tiles['due'] > 0 ? round($tiles['paid'] / $tiles['due'] * 100) : 0;
@endphp

@section('content')
@include('layouts.return-due-bar')
<div class="page-body rd-page" style="padding-top:16px;">
    <div class="container-fluid">

        <div class="rd-head">
            <div>
                <h4>Returns due</h4>
                <p class="rd-sub">Landlord returns against their payment day, and who is holding them up.</p>
            </div>
            <div class="rd-head-side">
                <div class="rd-month" role="group" aria-label="Month">
                    <a href="{{ $pageUrl(['month' => $previous]) }}" aria-label="Previous month">&lsaquo;</a>
                    <span>{{ $month->format('F Y') }}</span>
                    <a href="{{ $pageUrl(['month' => $next]) }}" aria-label="Next month">&rsaquo;</a>
                </div>
                @if ($monthKey !== $thisMonth)
                    <a href="{{ $pageUrl(['month' => $thisMonth]) }}">This month</a>
                @endif
                <a href="{{ route('dashboard') }}">Back to the dashboard</a>
            </div>
        </div>

        <form method="get" action="{{ route('returns.due.page') }}" class="rd-card rd-filters">
            <input type="hidden" name="month" value="{{ $monthKey }}">
            <div>
                <label for="rd-stage">Stage</label>
                <select id="rd-stage" name="stage" class="form-select form-select-sm">
                    <option value="">All</option>
                    @foreach ($stages as $stage)
                        <option value="{{ $stage }}" @selected(($filters['stage'] ?? '') === $stage)>{{ $stage }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="rd-zone">Zone</label>
                <select id="rd-zone" name="zone" class="form-select form-select-sm">
                    <option value="">All</option>
                    @foreach ($report['zones'] as $zoneId => $zoneName)
                        <option value="{{ $zoneId }}" @selected((int) ($filters['zone'] ?? 0) === (int) $zoneId)>{{ $zoneName }}</option>
                    @endforeach
                </select>
            </div>
            <div class="rd-grow"><label for="rd-property">Property, landlord or return</label><input type="text" id="rd-property" name="property" class="form-control form-control-sm" value="{{ $filters['property'] ?? '' }}"></div>
            <div class="rd-grow"><label for="rd-person">Person</label><input type="text" id="rd-person" name="person" class="form-control form-control-sm" value="{{ $filters['person'] ?? '' }}"></div>
            <div class="rd-actions">
                <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('returns.due.page', ['month' => $monthKey]) }}">Reset</a>
            </div>
        </form>

        <section class="rd-card rd-summary" aria-label="The month at a glance">
            <div class="rd-kpis">
                <div class="rd-kpi"><strong>{{ $tiles['due'] }}</strong><span>Due this month</span></div>
                <div class="rd-kpi rd-kpi-ok"><strong>{{ $tiles['paid'] }}</strong><span>Paid</span><small>{{ $paidShare }}% of those due</small></div>
                <div class="rd-kpi"><strong>{{ $tiles['pending'] }}</strong><span>Not paid yet</span></div>
                <div class="rd-kpi {{ $tiles['overdue'] > 0 ? 'rd-kpi-late' : '' }}"><strong>{{ $tiles['overdue'] }}</strong><span>Overdue now</span><small>past their payment day</small></div>
            </div>

            @if ($tiles['due'] > 0)
                {!! $outcomeBar($tiles) !!}
                <ul class="rd-legend">
                    <li><i class="rd-seg rd-seg-ok"></i>Paid on time <strong>{{ $tiles['paid_on_time'] }}</strong></li>
                    <li><i class="rd-seg rd-seg-late"></i>Paid late <strong>{{ $tiles['paid_late'] }}</strong></li>
                    <li><i class="rd-seg rd-seg-unknown"></i>Paid, date unknown <strong>{{ $tiles['paid_unknown'] }}</strong></li>
                    <li><i class="rd-seg rd-seg-wait"></i>Not paid yet <strong>{{ $tiles['pending'] }}</strong></li>
                </ul>
                <p class="rd-note">
                    Approved by the due date: <strong>{{ $tiles['approved_on_time'] }}</strong> &middot; approved late: <strong>{{ $tiles['approved_late'] }}</strong>
                    @if ($tiles['no_due_date'] > 0) &middot; {{ $tiles['no_due_date'] }} with no payment day on their agreement are not counted @endif
                </p>
            @else
                <p class="rd-note">No returns fall due in {{ $month->format('F Y') }}@if ($narrowed) with these filters @endif.</p>
            @endif

            <details class="rd-how">
                <summary>How is this worked out?</summary>
                <ul>
                    <li>A return is due on the landlord payment day of its service agreement, in its own month.</li>
                    <li>Main and merged returns are counted. The property returns inside a merged return, and mini returns, have no due date of their own.</li>
                    <li>"Date unknown" means the return is paid but no payment date was ever recorded for it; for those, the approval date is the measure of timing.</li>
                    <li>Only HR managers and Directors see this page, with the names of who held each return.</li>
                </ul>
            </details>
        </section>

        <div class="row g-3 rd-row">
            <div class="col-xl-7">
                <section class="rd-card h-100">
                    <h5>Day by day</h5>
                    <div class="table-responsive">
                        <table class="table rd-table">
                            <thead>
                                <tr><th>Due on</th><th class="rd-num">Due</th><th class="rd-num">Paid</th><th class="rd-num">Not paid</th><th class="rd-num">Overdue</th><th class="rd-barcol">Outcome</th></tr>
                            </thead>
                            <tbody>
                                @forelse ($activeDays as $number => $cells)
                                    <tr class="{{ $day === $number ? 'rd-selected' : '' }}">
                                        <td class="rd-nowrap"><a href="{{ $pageUrl(['day' => $number]) }}#rd-list">{{ $cells['date']->format('D j M') }}</a></td>
                                        <td class="rd-num">{{ $cells['due'] }}</td>
                                        <td class="rd-num">{!! $cell($cells['paid']) !!}</td>
                                        <td class="rd-num">{!! $cell($cells['pending']) !!}</td>
                                        <td class="rd-num">@if ($cells['overdue'] > 0)<span class="rd-pill rd-pill-late">{{ $cells['overdue'] }}</span>@else<span class="rd-zero">&ndash;</span>@endif</td>
                                        <td class="rd-barcol">{!! $outcomeBar($cells) !!}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="rd-muted">Nothing falls due this month.</td></tr>
                                @endforelse
                            </tbody>
                            @if ($activeDays)
                                <tfoot>
                                    <tr>
                                        <td>Whole month</td>
                                        <td class="rd-num">{{ $tiles['due'] }}</td>
                                        <td class="rd-num">{{ $tiles['paid'] }}</td>
                                        <td class="rd-num">{{ $tiles['pending'] }}</td>
                                        <td class="rd-num">{{ $tiles['overdue'] }}</td>
                                        <td class="rd-barcol">{!! $outcomeBar($tiles) !!}</td>
                                    </tr>
                                </tfoot>
                            @endif
                        </table>
                    </div>
                    <p class="rd-note mb-0">Choose a day to list the returns due on it. The bar shows how that day's returns went, in the colours of the key above.@if ($quietDays > 0) {{ $quietDays }} {{ $quietDays === 1 ? 'day' : 'days' }} with nothing due {{ $quietDays === 1 ? 'is' : 'are' }} left out.@endif</p>
                </section>
            </div>

            <div class="col-xl-5">
                <section class="rd-card">
                    <h5>Waiting, by stage</h5>
                    <ul class="rd-bars">
                        @forelse ($report['stages'] as $stageName => $count)
                            <li>
                                <a href="{{ $pageUrl(['stage' => $stageName]) }}">{{ $stageName }}</a>
                                <strong>{{ $count }}</strong>
                                <span class="rd-track"><i style="width:{{ round($count / $stageMax * 100) }}%"></i></span>
                            </li>
                        @empty
                            <li class="rd-muted">Nothing is waiting.</li>
                        @endforelse
                    </ul>
                </section>

                <section class="rd-card">
                    <h5>Waiting, with whom</h5>
                    <ul class="rd-bars">
                        @forelse ($report['holders'] as $holder)
                            <li>
                                <span class="rd-label">{{ $holder['label'] }}@if ($holder['overdue'] > 0) <small class="rd-late">{{ $holder['overdue'] }} overdue</small>@endif</span>
                                <strong>{{ $holder['pending'] }}</strong>
                                <span class="rd-track"><i style="width:{{ round($holder['pending'] / $holderMax * 100) }}%"></i></span>
                            </li>
                        @empty
                            <li class="rd-muted">Nothing is waiting.</li>
                        @endforelse
                    </ul>
                </section>
            </div>
        </div>

        <section class="rd-card">
            <h5>Who held the returns behind</h5>
            <p class="rd-note">
                The days between two hand-overs are credited to the person who acted at the end of them, because the return was waiting for them; a return still waiting is credited to whoever holds it now.
                "Days of delay" are only the days after the due date.
            </p>
            @php
                $personRow = function (array $person) use ($roleLabels, $pageUrl, $cell, $delayMax) {
                    return '<tr><td><a href="' . e($pageUrl(['person' => $person['who']])) . '">' . e($person['who']) . '</a><small class="rd-role">' . e($roleLabels[$person['role']] ?? $person['role']) . '</small></td>'
                        . '<td class="rd-num">' . $person['returns'] . '</td><td class="rd-num">' . $person['held_days'] . '</td><td class="rd-num">' . $cell($person['late_returns']) . '</td>'
                        . '<td class="rd-delaycol"><span class="rd-delay"><b class="' . ($person['delay_days'] > 0 ? 'rd-late' : 'rd-zero') . '">' . $person['delay_days'] . '</b>'
                        . '<span class="rd-track"><i style="width:' . round($person['delay_days'] / $delayMax * 100) . '%"></i></span></span></td></tr>';
                };
                $topPeople = array_slice($report['people'], 0, 10);
                $otherPeople = array_slice($report['people'], 10);
                $peopleCols = '<colgroup><col style="width:30%"><col style="width:12%"><col style="width:12%"><col style="width:14%"><col style="width:32%"></colgroup>';
            @endphp
            <div class="table-responsive">
                <table class="table rd-table rd-fixed">
                    {!! $peopleCols !!}
                    <thead><tr><th>Person</th><th class="rd-num">Returns held</th><th class="rd-num">Days held</th><th class="rd-num">Returns delayed</th><th class="rd-delaycol">Days of delay</th></tr></thead>
                    <tbody>
                        @forelse ($topPeople as $person)
                            {!! $personRow($person) !!}
                        @empty
                            <tr><td colspan="5" class="rd-muted">No hand-overs were recorded for these returns.</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if ($otherPeople)
                    <details class="rd-more">
                        <summary>Show the other {{ count($otherPeople) }} {{ count($otherPeople) === 1 ? 'person' : 'people' }}</summary>
                        <table class="table rd-table rd-fixed">
                            {!! $peopleCols !!}
                            <tbody>
                                @foreach ($otherPeople as $person)
                                    {!! $personRow($person) !!}
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                @endif
            </div>
        </section>

        <section class="rd-card" id="rd-list">
            <div class="rd-list-head">
                <h5>
                    @if ($day) Returns due on {{ $month->copy()->day($day)->format('l j F Y') }} @else Returns overdue now @endif
                    <span class="rd-count">{{ $listedTotal }}@if ($listedTotal > count($listed)), first {{ count($listed) }} shown @endif</span>
                </h5>
                @if ($day)
                    <a href="{{ $pageUrl() }}#rd-list">Show the overdue ones instead</a>
                @else
                    <span class="rd-muted">Choose a day in "Day by day" to list the returns due on it.</span>
                @endif
            </div>
            <div class="table-responsive">
                <table class="table rd-table rd-tight">
                    <thead>
                        <tr><th>Return</th><th>Landlord and property</th><th class="rd-num">Net</th><th>Due</th><th>Stage</th><th>Held by now</th><th class="rd-delayed">Delayed by</th><th>Approved</th><th>Paid</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($listed as $row)
                            <tr>
                                <td><span class="rd-code">{{ $row['return_code'] }}</span>@if ($row['type'] !== 'MAINRETURN')<small class="rd-role">{{ $row['type'] === 'MASTERRETURN' ? 'Merged' : $row['type'] }}</small>@endif</td>
                                <td>{{ $row['landlord'] }}<small class="rd-role">{{ $row['property'] }}@if ($row['zone']) &middot; {{ $row['zone'] }}@endif</small></td>
                                <td class="rd-num rd-nowrap">{{ number_format($row['net'], 2) }}</td>
                                <td class="rd-nowrap">{{ $row['due']->format('d M') }}@if ($row['overdue_days'] > 0)<small class="rd-late rd-role">{{ $row['overdue_days'] }} {{ $row['overdue_days'] === 1 ? 'day' : 'days' }} overdue</small>@endif</td>
                                <td>{{ $row['stage'] }}</td>
                                <td>{{ $row['holder']['label'] ?? '-' }}</td>
                                <td class="rd-delayed">
                                    @forelse (array_slice($row['delayed_by'], 0, 4) as $delayed)
                                        <div>{{ $delayed['who'] }} <span class="rd-late">{{ $delayed['days'] }} {{ $delayed['days'] === 1 ? 'day' : 'days' }}</span></div>
                                    @empty
                                        <span class="rd-muted">-</span>
                                    @endforelse
                                </td>
                                <td>{!! $timing($row['approval'], $row['approved_at']) !!}</td>
                                <td>{!! $timing($row['payment'], $row['paid_at']) !!}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="rd-muted">No returns to show.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

    </div>
</div>
@endsection
