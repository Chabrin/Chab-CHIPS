{{-- Amended: why, and the earlier versions. Needs: $escalation --}}
@if($escalation->amendment_reason)
    <div class="small"><strong>Amended:</strong> {{ $escalation->amendment_reason }}</div>
    <details class="small">
        <summary>Earlier versions ({{ count($escalation->decision_history ?? []) }})</summary>
        @foreach(array_reverse($escalation->decision_history ?? []) as $version)
            <div class="mt-1 ps-2 border-start">
                <div style="white-space:pre-line;">{{ $version['note'] }}</div>
                <div class="text-muted">{{ $version['at'] ? \Illuminate\Support\Carbon::parse($version['at'])->format('d M Y') : '' }}, by {{ $version['by'] ?: 'HR' }}. Changed because: {{ $version['reason'] }}</div>
            </div>
        @endforeach
    </details>
@endif
