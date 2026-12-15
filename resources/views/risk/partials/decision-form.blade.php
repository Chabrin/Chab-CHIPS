{{-- Write down (or amend) what the Risk Committee decided. Only the committee secretary sees this. Needs: $escalation --}}
<form method="POST" action="{{ route('risk.escalation.decide', $escalation->id) }}" class="mt-2">
    @csrf
    <label class="form-label small mb-1" for="decision-{{ $escalation->id }}">{{ $escalation->isOpen() ? 'What the committee decided, and who owns the fix' : 'The decision as amended' }}</label>
    <textarea class="form-control form-control-sm" id="decision-{{ $escalation->id }}" name="decision_note" rows="3" required minlength="{{ \App\Services\Risk\RiskEscalations::NOTE_MIN }}" maxlength="{{ \App\Services\Risk\RiskEscalations::NOTE_MAX }}">{{ $escalation->decision_note }}</textarea>
    @unless($escalation->isOpen())
        <label class="form-label small mb-1 mt-1" for="reason-{{ $escalation->id }}">Why is it being changed? The earlier version is kept.</label>
        <input type="text" class="form-control form-control-sm" id="reason-{{ $escalation->id }}" name="reason" required minlength="{{ \App\Services\Risk\RiskEscalations::NOTE_MIN }}" maxlength="500">
    @endunless
    <button type="submit" class="btn btn-primary btn-sm mt-1">{{ $escalation->isOpen() ? 'Save the decision' : 'Save the amendment' }}</button>
</form>
