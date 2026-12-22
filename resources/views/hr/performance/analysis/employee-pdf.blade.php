<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Performance analysis {{ $review->staff?->full_names }}</title>
    <style>
        @page { margin: 30px 34px 42px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #222; }
        h1 { font-size: 15px; margin: 0 0 3px; }
        h2 { font-size: 11px; margin: 14px 0 5px; padding-bottom: 2px; border-bottom: 2px solid #3b6fd4; page-break-after: avoid; }
        h3 { font-size: 9px; margin: 7px 0 3px; page-break-after: avoid; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 4px 6px; text-align: left; vertical-align: top; }
        th { background: #f0f2f5; }
        tr { page-break-inside: avoid; }
        .muted { color: #666; }
        .big { font-size: 15px; font-weight: bold; }
        .track { background: #e9ecef; height: 8px; margin-top: 2px; }
        .track div { height: 8px; }
        .box { border-left: 3px solid #b9c3d3; background: #f6f8fb; padding: 4px 8px; margin-bottom: 4px; white-space: pre-line; }
        .foot { position: fixed; left: 0; right: 0; bottom: -26px; font-size: 8px; color: #777; }
        .foot span:after { content: counter(page); }
    </style>
</head>
<body>
@php
    $number = fn ($value) => $value === null ? '-' : number_format($value, 2);
    $signed = fn ($value) => $value === null ? '-' : ($value > 0 ? '+' : '') . number_format($value, 2);
    $short = fn ($value) => rtrim(rtrim(number_format($value, 2), '0'), '.');
    $barColour = fn ($rating) => $rating >= 7 ? '#2e9d5b' : ($rating >= 5.5 ? '#f2c200' : '#f08a24');
    $flags = ['good' => 'Good', 'watch' => 'Watch', 'concern' => 'Concern'];
    $commented = $criteria->filter(fn ($row) => $row['comments']);
@endphp
<div class="foot">CONFIDENTIAL staff information &middot; page <span></span></div>

<h1>Performance analysis: {{ $review->staff?->full_names }}</h1>
<div class="muted">{{ $review->position_name }}@if($supervisorName) &middot; Supervisor: {{ $supervisorName }}@endif &middot; {{ $review->cycle?->name }} ({{ $review->cycle?->period_start?->format('d M Y') }} to {{ $review->cycle?->period_end?->format('d M Y') }}) &middot; finalised {{ $review->finalised_at?->format('d M Y') }}</div>
<div class="muted">Printed by {{ $printedBy }} on {{ $printedAt->format('d M Y H:i') }}</div>

<h2>Summary</h2>
<table>
    <tr><th style="width:20%;">Final score</th><th style="width:30%;">Performance level</th><th style="width:22%;">Change since last cycle</th><th>Self rating against final</th></tr>
    <tr>
        <td><span class="big">{{ $number($score) }}</span> / 10</td>
        <td style="background:{{ $level['colour'] ?? '#fff' }};color:{{ $level['text'] ?? '#222' }};"><span class="big">{{ $level['label'] ?? '-' }}</span></td>
        <td>@if($change === null) First review @else <span class="big">{{ $signed($change) }}</span><br><span class="muted">Last cycle: {{ $number($previousScore) }}</span>@endif</td>
        <td><span class="big">{{ $signed($selfScore !== null && $score !== null ? $selfScore - $score : null) }}</span><br><span class="muted">Self {{ $number($selfScore) }} &middot; Supervisor {{ $number($supervisorScore) }}</span></td>
    </tr>
</table>

<h2>Quantitative: rating per criterion</h2>
<table>
    <tr><th style="width:30%;">Criterion</th><th>Weight</th><th>Self</th><th>Supervisor</th><th>Final</th><th style="width:23%;">Final rating</th><th style="width:11%;">Self vs final</th></tr>
    @foreach($criteria as $row)
        <tr>
            <td>{{ $row['name'] }}</td>
            <td>{{ $short($row['weight']) }}</td>
            <td>{{ $row['self'] ?? '-' }}</td>
            <td>{{ $row['supervisor'] ?? '-' }}</td>
            <td><strong>{{ $row['hr'] ?? '-' }}</strong></td>
            <td>@if($row['hr'] !== null)<div class="track"><div style="width:{{ $row['hr'] * 10 }}%;background:{{ $barColour($row['hr']) }};"></div></div>@endif</td>
            <td>{{ $row['gap'] === null ? '-' : ($row['gap'] > 0 ? '+' : '') . $row['gap'] }}</td>
        </tr>
    @endforeach
</table>

<h2>Trend</h2>
<table>
    <tr><th style="width:50%;">Cycle</th><th>Score</th><th style="width:30%;">Level</th></tr>
    @foreach($trend as $point)
        <tr><td>{{ $point['cycle'] }}</td><td>{{ $number($point['score']) }}</td><td style="background:{{ $point['level']['colour'] ?? '#fff' }};color:{{ $point['level']['text'] ?? '#222' }};">{{ $point['level']['label'] ?? '-' }}</td></tr>
    @endforeach
</table>

<h2>Strongest and weakest</h2>
<table>
    <tr><th style="width:50%;">Strengths</th><th>To improve</th></tr>
    <tr>
        <td>@forelse($strengths as $row){{ $row['name'] }} ({{ $row['hr'] }})<br>@empty - @endforelse</td>
        <td>@forelse($weakest as $row){{ $row['name'] }} ({{ $row['hr'] }})<br>@empty - @endforelse</td>
    </tr>
</table>

@if($records)
    <h2>Attendance and leave records</h2>
    <div class="muted" style="margin-bottom:4px;">For reference. They do not change the score.</div>
    <table>
        @foreach($records as $record)
            <tr><td style="width:40%;">{{ $record['label'] }}</td><td>{{ $record['display'] ?? $record['value'] ?? '-' }}</td><td style="width:15%;">{{ $flags[$record['flag'] ?? ''] ?? '' }}</td></tr>
        @endforeach
    </table>
@endif

<h2>Qualitative: comments</h2>
@foreach($commented as $row)
    <h3>{{ $row['name'] }}</h3>
    @foreach($row['comments'] as $who => $comment)<div class="box"><strong>{{ $who }}:</strong> {{ $comment }}</div>@endforeach
@endforeach
@if($summaries)
    <h3>Overall</h3>
    @foreach($summaries as $who => $comment)<div class="box"><strong>{{ $who }}:</strong> {{ $comment }}</div>@endforeach
@endif
@if($commented->isEmpty() && !$summaries)<div class="muted">No comments were written.</div>@endif

<h2>Joint meeting</h2>
<div class="box"><strong>Feedback given:</strong> {{ $meeting['feedback'] ?: 'Not recorded.' }}</div>
<div class="box"><strong>Skill gaps:</strong> {{ $meeting['skill_gaps'] ?: 'None written.' }}</div>
@foreach($meeting['extras'] as $extra)<div class="box"><strong>{{ $extra['title'] }}:</strong> {{ $extra['notes'] }}</div>@endforeach
<div>Skill areas with a gap: {{ $skills ? implode(', ', $skills) : 'none ticked' }}.</div>

<h2>Goals and training</h2>
@if($lastGoals->isNotEmpty())
    <h3>Last cycle's goals ({{ $lastReview->cycle?->name }})</h3>
    <table>@foreach($lastGoals as $row)<tr><td>{{ $row['text'] }}</td><td style="width:22%;">{{ $row['label'] ?? 'Not recorded' }}</td></tr>@endforeach</table>
@endif
<h3>Training needs</h3>
@if($training->isNotEmpty())
    <div class="muted" style="margin-bottom:3px;">{{ $training->first()['approved'] ? 'Approved by the committee.' : 'Not marked as approved by the committee.' }}</div>
    <table>@foreach($training as $row)<tr><td>{{ $row['text'] }}</td><td style="width:22%;">{{ $row['label'] ?? 'Not recorded' }}</td></tr>@endforeach</table>
@else
    <div class="muted">No training need was written at the meeting.</div>
@endif
<h3>Goals for the next cycle</h3>
@forelse($goals as $goal)<div>{{ $loop->iteration }}. {{ $goal['text'] }}</div>@empty<div class="muted">No goals were written at the meeting.</div>@endforelse

@if($appeal)
    <h2>Appeal</h2>
    <div>Decision: <strong>{{ ucfirst(str_replace('_', ' ', $appeal->outcome)) }}</strong>. {{ $appeal->decision_reason }}</div>
@endif

@if($canAnalyse)
    <h2>HR's analysis and recommendation</h2>
    <div class="box">{{ $hrAnalysis ?: 'Not written.' }}</div>
    <div>Recommendation: <strong>{{ \App\Services\Performance\PerformanceAnalysis::RECOMMENDATIONS[$recommendation] ?? '-' }}</strong></div>
@endif
</body>
</html>
