<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Show cause letter {{ $case->case_number }}</title></head>
<body>
@include('discipline_tracker.pdf.partials.head', ['title' => 'Letter to show cause (' . $case->showCauseNotice->notice_number . ')'])

<p>The following has been alleged against you. You are asked to explain in writing why disciplinary action should not be taken.</p>
<p><strong>The allegations</strong></p>
<div class="box">{{ $case->showCauseNotice->allegations }}</div>
@if($case->showCauseNotice->potential_consequences)
    <p><strong>What may follow</strong></p>
    <div class="box">{{ $case->showCauseNotice->potential_consequences }}</div>
@endif
@if($case->showCauseNotice->documents->isNotEmpty())
    <p><strong>Enclosed</strong></p>
    <ul>@foreach($case->showCauseNotice->documents as $document)<li>{{ $document->document_name }}</li>@endforeach</ul>
    <p>The enclosures are also available to you under My Disciplinary Cases.</p>
@endif
<p><strong>Your reply must reach us by {{ \Carbon\Carbon::parse($case->showCauseNotice->response_deadline)->format('d M Y, h:i A') }}.</strong>
You may reply under My Disciplinary Cases or hand a written reply to the HR Manager. You may ask for more time before that date.
If no reply is received, the matter will proceed on the information available.</p>

<table class="sign" style="width:100%;"><tr><td>______________________<br>HR Manager</td><td>______________________<br>Received by (employee), and date</td></tr></table>
</body>
</html>
