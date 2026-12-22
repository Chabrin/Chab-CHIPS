@extends('layouts.main')
@section('content')
@use('App\Services\Risk\RiskRank')
@php
    $byRank = collect($card['metrics'])->groupBy(fn ($metric) => $metric['rank'] ?? $metric['status']);
    $criticalCards = $byRank->get(RiskRank::CRITICAL, collect());
    $highCards = $byRank->get(RiskRank::HIGH, collect());
    $mediumCards = $byRank->get(RiskRank::MEDIUM, collect());
    $lowRows = $byRank->get(RiskRank::LOW, collect());
    $infoRows = $byRank->get('info', collect());
    $notMeasured = $byRank->get('grey', collect());
    // The counts at the top: [rank, words, the place on the page it jumps to (none when there is nothing there)]
    $summary = [
        [RiskRank::CRITICAL, 'Critical', $criticalCards->isNotEmpty() ? 'section-critical' : null],
        [RiskRank::HIGH, 'High', $highCards->isNotEmpty() ? 'section-high' : null],
        [RiskRank::MEDIUM, 'Medium', $mediumCards->isNotEmpty() ? 'section-medium' : null],
        [RiskRank::LOW, 'Low', $lowRows->isNotEmpty() ? 'section-low' : null],
        ['info', 'For information', $infoRows->isNotEmpty() ? 'metric-' . $infoRows->first()['key'] : null],
        ['grey', 'Needs data', $notMeasured->isNotEmpty() ? 'section-not-measured' : null],
    ];
    $readinessColour = ['ok' => 'success', 'info' => 'info', 'warning' => 'warning'];
    $groupNames = $groups;
    $cardData = compact('period', 'saved', 'savedMonth', 'groupNames', 'escalations', 'canChange');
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
                            @foreach($summary as [$rank, $words, $target])
                                @if($target)
                                    <a href="#{{ $target }}" class="badge risk-count {{ $rank }} fs-6 fw-normal text-decoration-none" title="Go to these">{{ $rankCounts[$rank] }} {{ $words }} &darr;</a>
                                @else
                                    <span class="badge risk-count {{ $rank }} fs-6 fw-normal opacity-50">{{ $rankCounts[$rank] }} {{ $words }}</span>
                                @endif
                            @endforeach
                        </div>

                        <details class="mb-2">
                            <summary class="fw-semibold">How to read this page</summary>
                            <ul class="mt-2 mb-0 small">
                                <li>The figure is on the right. Under the name, the working shows the numbers it comes from.</li>
                                <li><span class="risk-chip low">Low</span> accept and monitor. <span class="risk-chip medium">Medium</span> put safeguards in place and track regularly.</li>
                                <li><span class="risk-chip high">High</span> assign an owner (the head of department) and a mitigation plan. <span class="risk-chip critical">Critical</span> escalate to the Risk Committee.</li>
                                <li>Critical means past the red line. Between the target and the red line, the half nearer the target is Medium and the half nearer the red line is High.</li>
                                <li>No target number means <strong>For information</strong>. No data means <strong>Needs data</strong>. Nothing is guessed.</li>
                                <li>Press <strong>Details</strong> for the full formula, and <strong>See who</strong> for the staff behind a figure.</li>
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

        {{-- Critical: the alert box --}}
        <div class="row mb-3">
            <div class="col-sm-12">
                @if($criticalCards->isNotEmpty())
                    <div class="risk-alert-panel risk-jump" id="section-critical" role="alert">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <h5 class="mb-0 text-danger">&#9888; {{ $criticalCards->count() }} critical {{ $criticalCards->count() === 1 ? 'risk' : 'risks' }}: escalate to the Risk Committee</h5>
                            <a href="{{ route('risk.committee') }}" class="ms-auto small">Risk committee</a>
                        </div>
                        <p class="small mb-3">
                            @if($committeeNames)
                                <strong>Risk Committee:</strong> {{ implode(', ', $committeeNames) }}. They are told on the bell each day.
                            @else
                                <strong>No Risk Committee has been chosen yet.</strong> The alert goes to HR and the Directors until one is. <a href="{{ route('risk.committee') }}">Choose the committee</a>
                            @endif
                        </p>
                        @foreach($criticalCards as $metric)
                            @include('risk.partials.card', ['metric' => $metric] + $cardData)
                        @endforeach
                    </div>
                @else
                    <div class="alert alert-success mb-0 risk-jump" id="section-critical">Nothing is critical in this period.</div>
                @endif
            </div>
        </div>

        @foreach([['section-high', 'High', $highCards, RiskRank::ACTIONS[RiskRank::HIGH]], ['section-medium', 'Medium', $mediumCards, RiskRank::ACTIONS[RiskRank::MEDIUM]]] as [$anchor, $heading, $cards, $rule])
            @continue($cards->isEmpty())
            <div class="row mb-3">
                <div class="col-sm-12">
                    <div class="card risk-jump" id="{{ $anchor }}">
                        <div class="card-header card-no-border d-flex flex-wrap align-items-center gap-2"><h5 class="mb-0"><span class="risk-chip {{ strtolower($heading) }}">{{ $heading }}</span> <span class="text-muted fs-6">({{ $cards->count() }})</span></h5><span class="small text-muted risk-plain">{{ $rule }}</span></div>
                        <div class="card-body pt-0">
                            @foreach($cards as $metric)
                                @include('risk.partials.card', ['metric' => $metric] + $cardData)
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endforeach

        @if($lowRows->isNotEmpty() || $infoRows->isNotEmpty())
            <div class="row mb-3">
                <div class="col-sm-12">
                    <div class="card risk-jump" id="section-low">
                        <div class="card-header card-no-border d-flex flex-wrap align-items-center gap-2"><h5 class="mb-0"><span class="risk-chip low">Low</span> <span class="text-muted fs-6">({{ $lowRows->count() }})</span></h5><span class="small text-muted risk-plain">{{ RiskRank::ACTIONS[RiskRank::LOW] }} @if($infoRows->isNotEmpty())The {{ $infoRows->count() }} marked For information have no target number, so they are not rated. @endif</span></div>
                        <div class="card-body pt-0">
                            @foreach($lowRows->concat($infoRows) as $metric)
                                @php
                                    $parts = explode(' (', (string) $metric['display'], 2);
                                    $isInfo = $metric['status'] === 'info';
                                @endphp
                                <div class="risk-row risk-jump" id="metric-{{ $metric['key'] }}">
                                    <div class="fw-semibold metric-name" style="min-width:220px;">{{ $metric['name'] }}</div>
                                    <div class="fw-semibold">{{ $parts[0] }}</div>
                                    <span class="risk-chip {{ $isInfo ? 'info' : 'low' }}">{{ $isInfo ? 'For information' : 'Low' }}</span>
                                    @if($metric['working'])<div class="small text-muted flex-grow-1">{{ $metric['working'] }}</div>@endif
                                    <details class="small w-100">
                                        <summary>Details</summary>
                                        <div class="mt-1">
                                            <div>{{ $metric['question'] }}</div>
                                            @if($metric['plain'])<div>{{ $metric['plain'] }}</div>@endif
                                            <div class="text-muted">{{ $groupNames[$metric['group']] ?? '' }}</div>
                                            @if(isset($parts[1]))<div><strong>This figure:</strong> {{ $parts[0] }} ({{ $parts[1] }}</div>@endif
                                            @if($metric['note'])<div class="text-muted">{{ $metric['note'] }}</div>@endif
                                            <div><strong>Formula:</strong> {{ $metric['formula'] }}</div>
                                            <div><strong>Measured as:</strong> {{ $metric['judged_on'] }}</div>
                                            <div><strong>Target:</strong> {{ $metric['target_now'] }}@if($metric['custom_target']) <span class="badge bg-light text-dark border">changed</span>@endif</div>
                                            @if($metric['formula_note'])<div class="text-warning-emphasis"><strong>Formula note:</strong> {{ $metric['formula_note'] }}</div>@endif
                                            @if($metric['drill'] && $metric['value'] !== null)<a href="{{ route('risk.metric', ['key' => $metric['key']] + $period->query()) }}" class="btn btn-outline-primary btn-sm py-0 mt-1">See who</a>@endif
                                        </div>
                                    </details>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        @endif

        @if($notMeasured->isNotEmpty())
            <div class="row mb-3">
                <div class="col-sm-12">
                    <div class="card risk-jump" id="section-not-measured">
                        <div class="card-header card-no-border d-flex flex-wrap align-items-center gap-2"><h5 class="mb-0"><span class="risk-chip grey">Needs data</span> <span class="text-muted fs-6">({{ $notMeasured->count() }})</span></h5><span class="small text-muted risk-plain">We do not hold this yet, so nothing is guessed.</span></div>
                        <div class="card-body pt-0">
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
