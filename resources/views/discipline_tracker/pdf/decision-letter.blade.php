<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Decision letter {{ $case->case_number }}</title></head>
<body>
@include('discipline_tracker.pdf.partials.head', ['title' => 'Outcome of the disciplinary hearing'])

<p>After considering the hearing and your answer, the decision of {{ $outcome->decision_date?->format('d M Y') }} is:</p>
<p style="font-size:13px;"><strong>{{ $outcome->decision }}</strong>@if($outcome->suspension_days) for {{ $outcome->suspension_days }} days @endif @if($outcome->effective_date), with effect from {{ $outcome->effective_date->format('d M Y') }}@endif</p>

<p><strong>Findings</strong></p>
<div class="box">{{ $outcome->findings }}</div>
<p><strong>Reasons</strong></p>
<div class="box">{{ $outcome->reasoning }}</div>
@if($outcome->sanctions)
    <p><strong>Sanctions</strong></p>
    <div class="box">{{ $outcome->sanctions }}</div>
@endif

<p><strong>Your right of appeal</strong></p>
@if($outcome->appeal_allowed)
    <p>You may appeal within {{ config('discipline.appeal_working_days') }} working days, that is by <strong>{{ $outcome->appeal_deadline?->format('d M Y') }}</strong>. File the appeal under My Disciplinary Cases or hand it in writing to the HR Manager, stating your grounds.</p>
@else
    <p>No penalty has been imposed, so there is nothing to appeal.</p>
@endif

<table class="sign" style="width:100%;"><tr><td>______________________<br>For the company</td><td>______________________<br>Received by (employee), and date</td></tr></table>
</body>
</html>
