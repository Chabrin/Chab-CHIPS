@extends('layouts.main')
@section('content')
@php
    $tabs = ['needs_confirming' => 'Need confirming', 'unknown' => 'No date at all', 'recorded' => 'Confirmed', 'all' => 'Everyone who left'];
    $sourceLabel = fn ($person) => match (true) {
        $person['end'] === null => 'No payslip or contract to estimate from',
        $person['end_source'] === 'recorded' => 'Confirmed',
        $person['end_source'] === 'proposed date' => 'Proposed: not confirmed yet',
        default => 'Estimated from the ' . $person['end_source'],
    };
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="card mb-3">
            <div class="card-header card-no-border">
                <h5 class="mb-0">Exit dates</h5>
                <small class="text-muted">When each person marked Terminated left. Turnover, retention, early turnover and probation failure place people in a period by this date. Where none is recorded the figures estimate it from the last payslip or contract end; confirm or correct those here.</small>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2">
                    @foreach($tabs as $key => $label)
                        <a href="{{ route('risk.exits', ['show' => $key]) }}" class="btn btn-sm {{ $show === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }} ({{ $counts[$key] }})</a>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                @if($rows->isEmpty())
                    <p class="text-muted mb-0">Nobody to show here.</p>
                @else
                    <form method="POST" action="{{ route('risk.exits.save') }}">
                        @csrf
                        <input type="hidden" name="show" value="{{ $show }}">
                        @foreach($errors->all() as $message)<div class="text-danger small">{{ $message }}</div>@endforeach
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead>
                                    <tr>
                                        @if($canChange)<th style="width:2rem;"><input type="checkbox" id="exitsAll" aria-label="Select everyone shown"></th>@endif
                                        <th>Staff member</th><th>Staff number</th><th>Date now</th><th>Where it comes from</th>
                                        @if($canChange)<th>Exit date</th><th>How they left</th><th>Reason <span class="text-muted small">- optional</span></th>@endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rows as $person)
                                        <tr>
                                            @if($canChange)<td><input type="checkbox" name="staff[]" value="{{ $person['id'] }}" class="exitsRow" aria-label="Select {{ $person['name'] }}"></td>@endif
                                            <td>{{ $person['name'] }}</td>
                                            <td>{{ $person['number'] }}</td>
                                            <td>{{ $person['end']?->format('d M Y') ?? '-' }}</td>
                                            <td class="small">{{ $sourceLabel($person) }}</td>
                                            @if($canChange)
                                                <td><input type="date" class="form-control form-control-sm" name="rows[{{ $person['id'] }}][exit_date]" value="{{ old('rows.' . $person['id'] . '.exit_date') }}" max="{{ now()->toDateString() }}"></td>
                                                <td>
                                                    <select class="form-select form-select-sm" name="rows[{{ $person['id'] }}][exit_type]">
                                                        <option value="">-</option>
                                                        @foreach($types as $value => $label)
                                                            <option value="{{ $value }}" @selected(old('rows.' . $person['id'] . '.exit_type', $person['exit_type']) === $value)>{{ $label }}</option>
                                                        @endforeach
                                                    </select>
                                                </td>
                                                <td><input type="text" class="form-control form-control-sm" name="rows[{{ $person['id'] }}][exit_reason]" maxlength="255" value="{{ old('rows.' . $person['id'] . '.exit_reason') }}"></td>
                                            @endif
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if($canChange)
                            <div class="d-flex flex-wrap gap-2 justify-content-between mt-2">
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="submit" name="action" value="accept" class="btn btn-outline-secondary btn-sm" title="Records the estimated date of each ticked person, marked as a proposal">Record the ticked estimates as proposals</button>
                                    <button type="submit" name="action" value="confirm" class="btn btn-outline-success btn-sm" title="Confirms the proposed date of each ticked person as it stands">Confirm the ticked proposed dates</button>
                                </div>
                                <button type="submit" name="action" value="save" class="btn btn-primary btn-sm">Save the dates typed in</button>
                            </div>
                            <p class="small text-muted mt-2 mb-0">Type an exit date to record it as confirmed. Only rows with something typed in are saved.</p>
                        @endif
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    (function () {
        var all = document.getElementById('exitsAll');
        if (!all) return;
        all.addEventListener('change', function () {
            Array.prototype.forEach.call(document.querySelectorAll('.exitsRow'), function (box) { box.checked = all.checked; });
        });
    })();
</script>
@endsection
