<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Risk and Compliance</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 14px 0 4px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        th, td { border: 1px solid #ccd3da; padding: 3px 5px; text-align: left; vertical-align: top; }
        th { background: #eef2f6; }
        .critical { background: #d32f2f; color: #fff; font-weight: bold; }
        .high { background: #f08a24; color: #fff; font-weight: bold; }
        .medium { background: #f2c200; color: #3b2f00; font-weight: bold; }
        .low { background: #2e9d5b; color: #fff; font-weight: bold; }
        .info, .grey { background: #e9ecef; color: #41464b; }
        .small { font-size: 8px; color: #555; }
        .alert { border: 2px solid #d32f2f; background: #fdecea; padding: 6px 8px; margin: 8px 0; }
        .alert h2 { margin: 0 0 4px; color: #b71c1c; }
        .alert .item { border-top: 1px solid #e8a5a0; padding: 4px 0; }
    </style>
</head>
<body>
    @php
        $word = fn ($metric) => $metric['rank'] ? \App\Services\Risk\RiskRank::LABELS[$metric['rank']] : \App\Services\Risk\RiskRank::NO_RANK[$metric['status']];
        $byGroup = collect($card['metrics'])->groupBy('group');
        $critical = collect($card['metrics'])->where('rank', \App\Services\Risk\RiskRank::CRITICAL);
    @endphp
    <h1>Risk and Compliance scorecard</h1>
    <div class="muted">Period {{ $card['period']->label() }} &middot; as at {{ $card['as_of']->format('d M Y') }} &middot; printed by {{ $generatedBy ?? 'unknown' }} on {{ $generatedAt->format('d M Y H:i') }}</div>
    <div class="muted">{{ $rankCounts['critical'] }} critical, {{ $rankCounts['high'] }} high, {{ $rankCounts['medium'] }} medium, {{ $rankCounts['low'] }} low, {{ $rankCounts['info'] }} for information, {{ $rankCounts['grey'] }} need data.</div>

    @if($critical->isNotEmpty())
        <div class="alert">
            <h2>CRITICAL: escalate to the Risk Committee ({{ $critical->count() }})</h2>
            <div class="small">Risk Committee: {{ $committeeNames ? implode(', ', $committeeNames) : 'not chosen yet (HR and the Directors are told)' }}</div>
            @foreach($critical as $metric)
                <div class="item">
                    <strong>{{ $metric['name'] }}: {{ $metric['display'] }}</strong>
                    @if($metric['working'])<div>{{ $metric['working'] }}</div>@endif
                    @if($metric['target_line'])<div class="small">{{ $metric['target_line'] }}</div>@endif
                    @if($metric['action'])<div><strong>To do:</strong> {{ $metric['action'] }}</div>@endif
                </div>
            @endforeach
        </div>
    @endif

    @foreach($groups as $groupKey => $groupName)
        @continue(!$byGroup->has($groupKey))
        <h2>{{ $groupName }}</h2>
        <table>
            <thead><tr><th style="width:18%;">Metric</th><th style="width:30%;">Figure and working</th><th style="width:8%;">Rank</th><th style="width:20%;">Target and red line</th><th>Formula</th></tr></thead>
            <tbody>
                @foreach($byGroup[$groupKey] as $metric)
                    <tr>
                        <td>{{ $metric['name'] }}</td>
                        <td>{{ $metric['value'] === null ? 'Needs data' : $metric['display'] }}@if($metric['working'])<div class="small">{{ $metric['working'] }}</div>@endif @if($metric['note'])<div class="small">{{ $metric['note'] }}</div>@endif</td>
                        <td class="{{ $metric['rank'] ?? $metric['status'] }}">{{ $word($metric) }}</td>
                        <td>{{ $metric['target_line'] ?: $metric['target_now'] }}</td>
                        <td class="small">{{ $metric['formula'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <h2>Data readiness</h2>
    <table>
        <tbody>
            @foreach($card['readiness'] as $item)
                <tr><td style="width:18%;">{{ $item['label'] }}</td><td>{{ $item['detail'] }}</td></tr>
            @endforeach
        </tbody>
    </table>

    <h2>Compliance checklist: {{ $checkCounts['total'] }} {{ $checkCounts['total'] === 1 ? 'person' : 'people' }} to fix ({{ $checkCounts['high'] }} high, {{ $checkCounts['medium'] }} medium, {{ $checkCounts['low'] }} low)</h2>
    <table>
        <thead><tr><th style="width:30%;">Check</th><th style="width:10%;">Severity</th><th style="width:10%;">People</th><th>First names on the list</th></tr></thead>
        <tbody>
            @foreach($checks as $check)
                <tr>
                    <td>{{ $check['title'] }}</td>
                    <td>{{ ucfirst($check['severity']) }}</td>
                    <td>{{ $check['state'] === 'needs_data' ? 'Needs data' : ($check['state'] === 'error' ? 'Could not be checked' : $check['count']) }}</td>
                    <td class="small">{{ collect($check['rows'])->take(8)->pluck('name')->implode(', ') }}{{ $check['count'] > 8 ? ' and ' . ($check['count'] - 8) . ' more' : '' }}{{ $check['state'] === 'needs_data' ? $check['note'] : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
