{{-- Goals or training needs with what happened to each. Needs: $rows, $kind, $review, $canEdit --}}
@php $choices = \App\Models\PerformanceFollowUp::STATUSES[$kind]; $colours = ['met' => 'success', 'done' => 'success', 'partly' => 'warning', 'planned' => 'secondary', 'not_met' => 'danger', 'cancelled' => 'danger']; @endphp
@foreach($rows as $row)
    <div class="pa-follow">
        <div class="pa-follow-text">{{ $row['text'] }}</div>
        <div class="pa-follow-status">
            @if($canEdit)
                <form method="POST" action="{{ route('performance.analysis.follow-up', $review->id) }}" class="no-print">
                    @csrf
                    <input type="hidden" name="owner_id" value="{{ $row['review_id'] }}">
                    <input type="hidden" name="kind" value="{{ $kind }}">
                    <input type="hidden" name="hash" value="{{ $row['hash'] }}">
                    <select name="status" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Status of: {{ $row['text'] }}">
                        <option value="" disabled @selected(!$row['status'])>Not recorded</option>
                        @foreach($choices as $value => $label)<option value="{{ $value }}" @selected($row['status'] === $value)>{{ $label }}</option>@endforeach
                    </select>
                </form>
                <span class="d-none d-print-inline small">{{ $row['label'] ?? 'Not recorded' }}</span>
            @else
                <span class="badge bg-{{ $colours[$row['status']] ?? 'light text-dark' }}">{{ $row['label'] ?? 'Not recorded' }}</span>
            @endif
        </div>
    </div>
@endforeach
