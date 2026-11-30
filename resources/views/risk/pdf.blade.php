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
        .red { background: #f8d7da; color: #842029; font-weight: bold; }
        .amber { background: #fff3cd; color: #664d03; font-weight: bold; }
        .green { background: #d1e7dd; color: #0f5132; font-weight: bold; }
        .info, .grey { background: #e9ecef; color: #41464b; }
        .small { font-size: 8px; color: #555; }
    </style>
</head>
<body>
    @php
        $labels = ['green' => 'On target', 'amber' => 'Watch', 'red' => 'RED', 'info' => 'For information', 'grey' => 'Needs data'];
        $byGroup = collect($card['metrics'])->groupBy('group');
    @endphp
    <h1>Risk and Compliance scorecard</h1>
    <div class="muted">Period {{ $card['period']->label() }} &middot; as at {{ $card['as_of']->format('d M Y') }} &middot; printed by {{ $generatedBy ?? 'unknown' }} on {{ $generatedAt->format('d M Y H:i') }}</div>
    <div class="muted">{{ $counts['red'] }} red, {{ $counts['amber'] }} watch, {{ $counts['green'] }} on target, {{ $counts['info'] }} not judged, {{ $counts['grey'] }} need data.</div>

    @foreach($groups as $groupKey => $groupName)
        @continue(!$byGroup->has($groupKey))
        <h2>{{ $groupName }}</h2>
        <table>
            <thead><tr><th style="width:21%;">Metric</th><th style="width:27%;">Figure</th><th style="width:9%;">Status</th><th style="width:21%;">Judged against</th><th>Formula</th></tr></thead>
            <tbody>
                @foreach($byGroup[$groupKey] as $metric)
                    <tr>
                        <td>{{ $metric['name'] }}</td>
                        <td>{{ $metric['value'] === null ? 'Needs data' : $metric['display'] }}@if($metric['note'])<div class="small">{{ $metric['note'] }}</div>@endif</td>
                        <td class="{{ $metric['status'] }}">{{ $labels[$metric['status']] }}</td>
                        <td>{{ $metric['target_now'] }}</td>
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
