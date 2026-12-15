@extends('layouts.main')
@section('content')
@php
    // colour = the bootstrap colour; label = the word shown; edge = the colour of the card's left edge
    $badge = ['green' => ['success', 'On target', '#28a745'], 'amber' => ['warning', 'Watch', '#f0ad4e'], 'red' => ['danger', 'Needs action', '#dc3545'], 'info' => ['info', 'For information', '#17a2b8'], 'grey' => ['risk-grey', 'Needs data', '#adb5bd']];
    $metricsByStatus = collect($card['metrics'])->groupBy('status');
    $actionCards = $metricsByStatus->get('red', collect());
    $watchCards = $metricsByStatus->get('amber', collect());
    // Green first, so the "for information" cards sit together and their count can jump to them
    $infoCards = $metricsByStatus->get('info', collect());
    $fineCards = $metricsByStatus->get('green', collect())->concat($infoCards);
    $notMeasured = $metricsByStatus->get('grey', collect());
    // The counts at the top: [status, words, colour, the place on the page it jumps to (none when there is nothing there)]
    $summary = [
        ['red', 'need action', 'bg-danger text-white', 'section-needs-action'],
        ['amber', 'to watch', 'bg-warning text-dark', $watchCards->isNotEmpty() ? 'section-watch' : null],
        ['green', 'on target', 'bg-success text-white', $counts['green'] > 0 ? 'section-on-target' : null],
        ['info', 'for information', 'bg-info text-white', $infoCards->isNotEmpty() ? 'metric-' . $infoCards->first()['key'] : null],
        ['grey', 'not measured yet', 'bg-risk-grey text-white', $notMeasured->isNotEmpty() ? 'section-not-measured' : null],
    ];
    $readinessColour = ['ok' => 'success', 'info' => 'info', 'warning' => 'warning'];
    $firstSentence = fn ($text) => trim((string) (preg_split('/(?<=[.!?])\s/', trim((string) $text))[0] ?? ''));
    $groupNames = $groups;
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')

        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Risk and Compliance scorecard</h5>
                            <small class="text-muted">{{ $period->label() }} &middot; as at {{ $card['as_of']->format('d M Y') }}</small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <a href="{{ route('risk.export.pdf', $period->query()) }}" class="btn btn-outline-primary btn-sm">Download PDF</a>
                            <a href="{{ route('risk.export.excel', $period->query()) }}" class="btn btn-outline-secondary btn-sm">Download Excel</a>
                        </div>
                    </div>
                    <div class="card-body">
                        <p class="mb-2">Warning lights for our people and our staff records. Start with the red ones.</p>

                        <form method="GET" action="{{ route('risk.scorecard') }}" class="row g-2 align-items-end mb-3">
                            <div class="col-md-3">
                                <label class="form-label" for="period">Period</label>
                                <select class="form-select" id="period" name="period">
                                    @foreach($presets as $value => $label)
                                        <option value="{{ $value }}" @selected($period->preset === $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2 risk-dates">
                                <label class="form-label" for="from">From</label>
                                <input type="date" class="form-control" id="from" name="from" value="{{ $period->from->toDateString() }}">
                            </div>
                            <div class="col-md-2 risk-dates">
                                <label class="form-label" for="to">To</label>
                                <input type="date" class="form-control" id="to" name="to" value="{{ $period->to->toDateString() }}">
                            </div>
                            <div class="col-md-2"><button type="submit" class="btn btn-primary w-100">Show</button></div>
                        </form>

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            @foreach($summary as [$status, $words, $classes, $target])
                                @if($target)
                                    <a href="#{{ $target }}" class="badge risk-count {{ $classes }} fs-6 fw-normal text-decoration-none" title="Go to these cards">{{ $counts[$status] }} {{ $words }} &darr;</a>
                                @else
                                    <span class="badge {{ $classes }} fs-6 fw-normal opacity-50">{{ $counts[$status] }} {{ $words }}</span>
                                @endif
                            @endforeach
                        </div>

                        <details class="mb-2">
                            <summary class="fw-semibold">How to read this page</summary>
                            <ul class="mt-2 mb-0 small">
                                <li>Each card is named after an HR measure. The question under the name is answered with a number and a colour.</li>
                                <li><strong>Red</strong> means act. <strong>Amber</strong> means keep an eye on it. <strong>Green</strong> means on target.</li>
                                <li><strong>Blue (for information)</strong> means there is no target number, so the figure is shown without being called good or bad.</li>
                                <li><strong>Grey</strong> means we do not have the data to answer yet, so nothing is guessed.</li>
                                <li>Press a coloured count above to jump straight to those cards.</li>
                                <li>Press <strong>Details</strong> to see how a figure is worked out, and <strong>See who</strong> to list the staff behind it.</li>
                                <li>The figures are only as good as the records. Fix records on the Compliance checklist, and leavers' dates on Exit dates.</li>
                            </ul>
                        </details>

                        <details>
                            <summary class="fw-semibold">How ready the data is</summary>
                            <ul class="list-unstyled mt-2 mb-0">
                                @foreach($card['readiness'] as $item)
                                    <li class="py-1">
                                        <span class="badge bg-{{ $readinessColour[$item['level']] ?? 'risk-grey' }} me-1">{{ $item['label'] }}</span>
                                        {{ $item['detail'] }}
                                        @if($item['where'])<a href="{{ route($item['where']) }}" class="ms-1 small">Open</a>@elseif($item['url'] ?? null)<a href="{{ $item['url'] }}" class="ms-1 small">Record a past exit</a>@endif
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    </div>
                </div>
            </div>
        </div>

        @foreach([['section-needs-action', 'Needs action', $actionCards, 'Nothing needs action in this period.'], ['section-watch', 'Keep an eye on', $watchCards, null], ['section-on-target', 'On target, and for information', $fineCards, null]] as [$anchor, $heading, $cards, $emptyText])
            @continue($cards->isEmpty() && !$emptyText)
            <div class="row mb-3">
                <div class="col-sm-12">
                    <div class="card risk-jump" id="{{ $anchor }}">
                        <div class="card-header card-no-border"><h5 class="mb-0">{{ $heading }} <span class="text-muted fs-6">({{ $cards->count() }})</span></h5></div>
                        <div class="card-body pt-0">
                            @if($cards->isEmpty())
                                <p class="text-muted mb-0">{{ $emptyText }}</p>
                            @endif
                            @foreach($cards as $metric)
                                @php
                                    [$colour, $label, $edge] = $badge[$metric['status']];
                                    $previous = $saved->get($metric['key']);
                                    $previousDisplay = $previous ? (json_decode($previous->detail, true)['display'] ?? '') : null;
                                    $parts = explode(' (', (string) $metric['display'], 2);
                                    $headline = $parts[0];
                                    $inBrackets = isset($parts[1]) ? '(' . $parts[1] : '';
                                    $doNext = in_array($metric['status'], ['red', 'amber'], true) && $metric['action'] ? $firstSentence($metric['action']) : '';
                                    // A red card with a figure that looks fine (turnover under 20% but a small team over 25%) says why on its face
                                    $why = in_array($metric['status'], ['red', 'amber'], true) && $metric['note'] ? $firstSentence($metric['note']) : '';
                                @endphp
                                <div class="border rounded p-3 mb-2 risk-jump" id="metric-{{ $metric['key'] }}"style="border-left:6px solid {{ $edge }} !important;@if($metric['status'] === 'red') background:#fdecea;@endif">
                                    <div class="d-flex flex-wrap align-items-start gap-3">
                                        <div class="flex-grow-1" style="min-width:240px;">
                                            <div class="fw-semibold fs-5 metric-name">{{ $metric['name'] }}</div>
                                            <div>{{ $metric['question'] }}</div>
                                            @if($metric['plain'])<div class="small text-muted">{{ $metric['plain'] }}</div>@endif
                                        </div>
                                        <div class="text-end">
                                            <div class="fs-4 fw-semibold lh-1 mb-1">{{ $headline }}</div>
                                            <span class="badge bg-{{ $colour }}">{{ $label }}</span>
                                        </div>
                                    </div>
                                    @if($why)<div class="small mt-2"><strong>Note:</strong> {{ $why }}</div>@endif
                                    @if($doNext)<div class="small mt-1"><strong>What to do:</strong> {{ $doNext }}</div>@endif
                                    <div class="d-flex flex-wrap align-items-start gap-2 mt-2">
                                        <details class="small flex-grow-1">
                                            <summary>Details</summary>
                                            <div class="mt-1">
                                                <div class="text-muted">{{ $groupNames[$metric['group']] ?? '' }}</div>
                                                @if($inBrackets)<div><strong>This figure:</strong> {{ $headline }} {{ $inBrackets }}</div>@endif
                                                @if($metric['note'])<div class="text-muted">{{ $metric['note'] }}</div>@endif
                                                <div><strong>Formula:</strong> {{ $metric['formula'] }}</div>
                                                <div><strong>Measured as:</strong> {{ $metric['judged_on'] }}</div>
                                                <div><strong>Target:</strong> {{ $metric['target_now'] }}@if($metric['custom_target']) <span class="badge bg-light text-dark border">changed</span>@endif</div>
                                                @if($metric['formula_note'])<div class="text-warning-emphasis"><strong>Formula note:</strong> {{ $metric['formula_note'] }}</div>@endif
                                                @if($metric['action'] && in_array($metric['status'], ['red', 'amber'], true))<div class="text-danger"><strong>Action:</strong> {{ $metric['action'] }}</div>@endif
                                                <div><strong>{{ $savedMonth }} (saved):</strong>
                                                    @if($previous)<span class="badge bg-{{ $badge[$previous->status][0] }}">{{ $badge[$previous->status][1] }}</span> {{ $previousDisplay }}
                                                    @else <span class="text-muted">not saved yet</span>@endif
                                                </div>
                                            </div>
                                        </details>
                                        @if($metric['drill'] && $metric['value'] !== null)<a href="{{ route('risk.metric', ['key' => $metric['key']] + $period->query()) }}" class="btn btn-outline-primary btn-sm py-0">See who</a>@endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endforeach

        @if($notMeasured->isNotEmpty())
            <div class="row mb-3">
                <div class="col-sm-12">
                    <div class="card risk-jump" id="section-not-measured">
                        <div class="card-header card-no-border"><h5 class="mb-0">Not measured yet <span class="text-muted fs-6">({{ $notMeasured->count() }})</span></h5></div>
                        <div class="card-body pt-0">
                            <p class="small text-muted">These need information we do not hold yet. They show <strong>Needs data</strong> instead of a zero, so nobody reads them wrongly.</p>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>Measure</th><th>What is missing</th></tr></thead>
                                    <tbody>
                                        @foreach($notMeasured as $metric)
                                            <tr id="metric-{{ $metric['key'] }}">
                                                <td>
                                                    <div class="fw-semibold metric-name">{{ $metric['name'] }}</div>
                                                    <div>{{ $metric['question'] }}</div>
                                                    <div class="small text-muted">{{ $groupNames[$metric['group']] ?? '' }}</div>
                                                    <details class="small text-muted">
                                                        <summary>Details</summary>
                                                        <div><strong>Formula:</strong> {{ $metric['formula'] }}</div>
                                                        <div><strong>Measured as:</strong> {{ $metric['judged_on'] }}</div>
                                                        <div><strong>Target:</strong> {{ $metric['target_now'] }}@if($metric['custom_target']) <span class="badge bg-light text-dark border">changed</span>@endif</div>
                                                        @if($metric['formula_note'])<div class="text-warning-emphasis"><strong>Formula note:</strong> {{ $metric['formula_note'] }}</div>@endif
                                                    </details>
                                                </td>
                                                <td class="small">{{ $metric['note'] ?: $metric['needs'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
@section('scripts')
<script>
    // The From and To dates only matter when "Choose dates" is picked, so they stay hidden otherwise
    (function () {
        var period = document.getElementById('period');
        var dates = document.querySelectorAll('.risk-dates');
        function showDates() {
            for (var i = 0; i < dates.length; i++) {
                dates[i].style.display = period.value === 'custom' ? '' : 'none';
            }
        }
        if (period) {
            period.addEventListener('change', showDates);
            showDates();
        }
    })();
</script>
@endsection
