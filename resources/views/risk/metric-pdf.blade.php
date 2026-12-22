<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $detail['title'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        .muted { color: #555; }
        .figure { font-size: 11px; margin: 8px 0 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #ccd3da; padding: 3px 5px; text-align: left; vertical-align: top; }
        th { background: #eef2f6; }
    </style>
</head>
<body>
    <h1>{{ $detail['title'] }}: who is behind the figure</h1>
    <div class="muted">Period {{ $period->label() }} &middot; as at {{ $as_of->format('d M Y') }} &middot; printed by {{ $printedBy }} on {{ $printedAt->format('d M Y H:i') }}</div>
    <div class="muted"><strong>Confidential staff information.</strong></div>
    <div class="figure"><strong>Figure:</strong> {{ $metric['display'] }} &middot; {{ $statusWord }}@if($metric['working']) &middot; {{ $metric['working'] }}@endif</div>
    @if($metric['note'])<div class="muted">{{ $metric['note'] }}</div>@endif
    <div class="muted"><strong>Formula:</strong> {{ $metric['formula'] }}</div>
    <p>{{ $detail['intro'] }}</p>
    @if(count($detail['rows']) === 0)
        <p>There is nobody to list for this period.</p>
    @else
        <table>
            <thead><tr>@foreach($detail['columns'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach($detail['rows'] as $row)
                    <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                @endforeach
            </tbody>
        </table>
        <div class="muted">{{ count($detail['rows']) }} {{ count($detail['rows']) === 1 ? 'row' : 'rows' }}.</div>
    @endif
</body>
</html>
