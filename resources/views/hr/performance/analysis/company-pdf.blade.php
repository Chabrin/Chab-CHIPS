<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Performance analysis {{ $data['cycle']->name }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #222; }
        h1 { font-size: 14px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 12px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 3px 5px; text-align: left; }
        th { background: #f0f2f5; }
        .muted { color: #666; }
        .box { border: 1px solid #ccc; padding: 6px; white-space: pre-line; }
    </style>
</head>
<body>
@php $number = fn ($value) => $value === null ? '-' : number_format($value, 2); @endphp
<h1>Performance analysis: {{ $data['cycle']->name }}</h1>
<div class="muted">CONFIDENTIAL &middot; {{ $data['departmentId'] ? ($data['departments'][$data['departmentId']] ?? 'One department') : 'All departments' }} &middot; printed by {{ $printedBy }} on {{ $printedAt->format('d M Y H:i') }}</div>

<h2>Summary</h2>
<table>
    <tr><th>Reviews finalised</th><th>Average score</th><th>Good or outstanding</th><th>Needs improvement or poor</th><th>Appeals</th></tr>
    <tr><td>{{ $data['finalised'] }} of {{ $data['total'] }}</td><td>{{ $number($data['average']) }}</td><td>{{ $data['goodOrBetter'] }}</td><td>{{ $data['needsOrPoor'] }}</td><td>{{ $data['appeals'] }} ({{ $data['appealsChanged'] }} changed a rating)</td></tr>
</table>

<h2>Staff at each level</h2>
<table>
    <tr>@foreach($data['distribution'] as $level)<th style="background:{{ $level['colour'] }};color:{{ $level['text'] }};">{{ $level['label'] }}</th>@endforeach</tr>
    <tr>@foreach($data['distribution'] as $level)<td>{{ $level['count'] }}</td>@endforeach</tr>
</table>

<h2>By department</h2>
<table>
    <tr><th>Department</th><th>Reviewed</th><th>Average</th><th>Change</th><th>Self minus final</th><th>Most common skill gap</th></tr>
    @foreach($data['byDepartment'] as $row)
        <tr><td>{{ $row['name'] }}</td><td>{{ $row['reviewed'] }} of {{ $row['total'] }}</td><td>{{ $number($row['average']) }}</td><td>{{ $number($row['change']) }}</td><td>{{ $number($row['selfGap']) }}</td><td>{{ $row['topSkill'] ?? '-' }}</td></tr>
    @endforeach
</table>

<h2>Weakest criteria</h2>
<table>
    <tr><th>Criterion</th><th>Average rating</th><th>Staff rated</th></tr>
    @foreach($data['weakestCriteria'] as $criterion)<tr><td>{{ $criterion['name'] }}</td><td>{{ $criterion['average'] }}</td><td>{{ $criterion['staff'] }}</td></tr>@endforeach
</table>

<h2>Skill gaps and follow-up</h2>
<table>
    <tr><th>Skill area</th><th>Staff</th></tr>
    @forelse($data['skills'] as $skill => $count)<tr><td>{{ $skill }}</td><td>{{ $count }}</td></tr>@empty<tr><td colspan="2">No skill area has been ticked.</td></tr>@endforelse
</table>
<p>Training needs raised: {{ $data['training']['total'] }}, approved: {{ $data['training']['approved'] }}, done: {{ $data['training']['done'] }}. Goals of the previous cycle assessed: {{ $data['goals']['assessed'] }} of {{ $data['goals']['set'] }}.</p>

<h2>HR's analysis</h2>
<div class="box">{{ $data['cycle']->management_analysis ?: 'Not written.' }}</div>
</body>
</html>
