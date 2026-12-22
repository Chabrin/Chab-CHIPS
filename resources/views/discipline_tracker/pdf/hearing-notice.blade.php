<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Hearing notice {{ $case->case_number }}</title></head>
<body>
@include('discipline_tracker.pdf.partials.head', ['title' => 'Notice to attend a disciplinary hearing'])

<p>You are required to attend a disciplinary hearing.</p>
<table class="meta">
    <tr><td style="width:110px;"><strong>Date:</strong></td><td>{{ $hearing->hearing_date?->format('l, d M Y') }}</td></tr>
    <tr><td><strong>Time:</strong></td><td>{{ $hearing->hearing_date?->format('h:i A') }}</td></tr>
    <tr><td><strong>Place:</strong></td><td>{{ $hearing->hearing_location }}</td></tr>
</table>

<p><strong>The allegations</strong></p>
<div class="box">{{ $case->showCauseNotice?->allegations }}</div>

<p><strong>Your rights</strong></p>
<ul>
    <li>You may be accompanied by a work colleague of your choice.</li>
    <li>You may bring witnesses, present your own evidence and question the witnesses.</li>
</ul>

<p><strong>The disciplinary committee</strong></p>
<table class="list">
    <tr><th>Name</th><th>Position</th><th>Role</th></tr>
    @foreach($members as $member)
        <tr><td>{{ $member->full_names }}</td><td>{{ $member->position?->position_name ?? '-' }}</td><td>{{ (int) $member->id === (int) $hearing->chairperson_id ? 'Chairperson' : 'Member' }}</td></tr>
    @endforeach
</table>

<p><strong>The evidence to be relied on</strong></p>
@php $files = $case->evidence->flatMap->files; @endphp
@if($files->isEmpty() && $case->evidence->isEmpty())
    <p>No documents beyond those sent with the show cause letter.</p>
@else
    <ul>
        @foreach($case->evidence as $evidence)
            <li>{{ $evidence->evidence_type }}: {{ $evidence->evidence_description }}@if($evidence->files->isNotEmpty()) ({{ $evidence->files->pluck('file_name')->implode(', ') }})@endif</li>
        @endforeach
    </ul>
    <p>The files are available to you under My Disciplinary Cases.</p>
@endif

<table class="sign" style="width:100%;"><tr><td>______________________<br>HR Manager</td><td>______________________<br>Received by (employee), and date</td></tr></table>
</body>
</html>
