{{-- Step 10 of HR's process: the complete file, and what is still missing. Needs: $case --}}
@php $items = app(\App\Services\Discipline\DisciplineFile::class)->items($case); @endphp
<div class="mb-3">
    <h6>The case file</h6>
    <ul class="list-group">
        @foreach($items as $item)
            <li class="list-group-item d-flex justify-content-between align-items-center py-1">
                <span>{{ ucfirst($item['label']) }}@if($item['note']) <span class="text-muted small">({{ $item['note'] }})</span>@endif</span>
                @if($item['done'])<span class="badge bg-success">On file</span>
                @elseif($item['needed'])<span class="badge bg-danger">Missing</span>
                @else<span class="badge bg-secondary">Not needed</span>@endif
            </li>
        @endforeach
    </ul>
</div>
