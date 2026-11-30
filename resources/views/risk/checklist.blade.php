@extends('layouts.main')
@section('content')
@php
    $severity = ['high' => ['danger', 'High'], 'medium' => ['warning', 'Medium'], 'low' => ['secondary', 'Low']];
    $order = ['attention' => 0, 'error' => 1, 'needs_data' => 2, 'clear' => 3];
    $sorted = collect($checks)->sortBy(fn ($check) => [$order[$check['state']] ?? 9, ['high' => 0, 'medium' => 1, 'low' => 2][$check['severity']] ?? 3])->values();
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="card mb-3">
            <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-0">Compliance checklist</h5>
                    <small class="text-muted">Staff records that are missing something or about to run out. Open a check to see who, and fix it on their record.</small>
                </div>
                <div class="ms-auto d-flex flex-wrap gap-2">
                    <a href="{{ route('risk.export.excel') }}" class="btn btn-outline-secondary btn-sm">Download Excel</a>
                    <a href="{{ route('risk.export.pdf') }}" class="btn btn-outline-primary btn-sm">Download PDF</a>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-2">
                    @foreach([['high', 'High'], ['medium', 'Medium'], ['low', 'Low'], ['total', 'All']] as [$key, $label])
                        <div class="col-6 col-md-3">
                            <div class="border rounded p-2 h-100" style="background:#fff;color:#24352c;">
                                <div class="small text-muted text-uppercase">{{ $label }} (people to fix)</div>
                                <div class="fw-semibold fs-4">{{ $counts[$key] }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        @foreach($sorted as $check)
            @php
                [$colour, $label] = $severity[$check['severity']];
                $open = $check['state'] === 'attention' && $check['severity'] === 'high';
            @endphp
            <div class="card mb-2">
                <details {{ $open ? 'open' : '' }}>
                    <summary class="card-header card-no-border d-flex align-items-center flex-wrap gap-2" style="cursor:pointer;list-style:none;">
                        <span class="badge bg-{{ $colour }}">{{ $label }}</span>
                        <span class="fw-semibold">{{ $check['title'] }}</span>
                        @if($check['state'] === 'attention')<span class="badge bg-dark">{{ $check['count'] }}</span>
                        @elseif($check['state'] === 'clear')<span class="badge bg-success">Nothing to fix</span>
                        @elseif($check['state'] === 'needs_data')<span class="badge bg-secondary">Needs data</span>
                        @else<span class="badge bg-secondary">Could not be checked</span>@endif
                        <span class="text-muted small ms-auto">{{ $check['why'] }}</span>
                    </summary>
                    <div class="card-body pt-0">
                        @if($check['note'])<div class="small text-muted mb-2">{{ $check['note'] }}</div>@endif
                        @if($check['count'] > 0)
                            @if($check['fix'])<div class="small mb-2"><strong>What to do:</strong> {{ $check['fix'] }}</div>@endif
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>Staff member</th><th>Staff number</th><th>What is wrong</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach($check['rows'] as $row)
                                            <tr>
                                                <td>{{ $row['name'] }}</td>
                                                <td>{{ $row['number'] }}</td>
                                                <td>{{ $row['detail'] }}</td>
                                                <td class="text-end">@if($row['id'])<a href="{{ route('staff.show', \Illuminate\Support\Facades\Crypt::encrypt($row['id'])) }}" class="btn btn-outline-primary btn-sm py-0">Open the record</a>@endif</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </details>
            </div>
        @endforeach
    </div>
</div>
@endsection
