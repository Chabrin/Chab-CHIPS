<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><title>Implementation {{ $case->case_number }}</title></head>
<body>
@php $inForce = $outcome->final_decision ?: $outcome->decision; @endphp
@include('discipline_tracker.pdf.partials.head', ['title' => 'Implementation of the disciplinary decision'])

<p>Further to the decision letter dated {{ $outcome->decision_date?->format('d M Y') }}, the time to appeal has passed{{ $outcome->appeal_result ? ' and your appeal has been decided (' . strtolower($outcome->appeal_result) . ')' : '' }}.</p>
<p>The following now takes effect:</p>
<p style="font-size:13px;"><strong>{{ $inForce }}</strong>@if($outcome->suspension_days && $inForce === 'Suspension') for {{ $outcome->suspension_days }} days @endif @if($outcome->effective_date), from {{ $outcome->effective_date->format('d M Y') }}@endif</p>
@if($outcome->sanctions && !$outcome->final_decision)
    <div class="box">{{ $outcome->sanctions }}</div>
@endif
@if(in_array($inForce, ['Dismissal', 'Summary Dismissal'], true))
    <p>HR will take you through the separation process: the handover and return of company property, the exit interview, your final dues and your certificate of service.</p>
@elseif($inForce === 'No Action')
    <p>No action is taken against you.</p>
@else
    <p>This will be kept on your disciplinary record.</p>
@endif

<table class="sign" style="width:100%;"><tr><td>______________________<br>HR Manager</td><td>______________________<br>Received by (employee), and date</td></tr></table>
</body>
</html>
