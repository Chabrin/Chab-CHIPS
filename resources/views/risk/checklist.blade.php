@extends('layouts.main')
@section('content')
@php
    // [heading, colour of the count, colour of the left edge]
    $severity = ['high' => ['High priority', 'bg-danger text-white', '#dc3545'], 'medium' => ['Medium priority', 'bg-warning text-dark', '#f0ad4e'], 'low' => ['Low priority', 'bg-risk-grey text-white', '#6c757d']];
    $all = collect($checks);
    $toFix = $all->where('state', 'attention')->groupBy('severity');
    $clear = $all->where('state', 'clear')->values();
    $cannot = $all->whereIn('state', ['needs_data', 'error'])->values();
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')

        {{-- Nothing here uses .card-header for text: the theme turns every span in a card header small and faded --}}
        <style>
            .risk-tile { display: block; height: 100%; background: #fff; color: #24352c !important; }
            a.risk-tile:hover, a.risk-tile:focus { background: #f4f7fa; }
            .risk-check { background: #fff; }
            .risk-check > summary { cursor: pointer; list-style: none; }
            .risk-check > summary::-webkit-details-marker { display: none; }
            .risk-check > summary:hover { background: #f8fafc; }
            .risk-chevron { display: inline-block; color: #64748b; font-size: 18px; transition: transform .15s; }
            .risk-check[open] .risk-chevron { transform: rotate(90deg); }
            .risk-list { max-height: 420px; overflow-y: auto; }
            .risk-list thead th { position: sticky; top: 0; z-index: 1; background: #f4f7fa; }
        </style>

        <div class="card mb-3">
            <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-0">Compliance checklist</h5>
                    <small class="text-muted">Staff records that need fixing. Start with high priority.</small>
                </div>
                <div class="ms-auto d-flex flex-wrap gap-2">
                    <a href="{{ route('risk.export.excel') }}" class="btn btn-outline-secondary btn-sm">Download Excel</a>
                    <a href="{{ route('risk.export.pdf') }}" class="btn btn-outline-primary btn-sm">Download PDF</a>
                </div>
            </div>
            <div class="card-body">
                <div class="row g-2">
                    @foreach([['high', 'High priority', '#dc3545'], ['medium', 'Medium priority', '#f0ad4e'], ['low', 'Low priority', '#6c757d'], ['total', 'All to fix', '#0d6efd']] as [$key, $label, $edge])
                        @php $target = $counts[$key] > 0 ? ($key === 'total' ? 'to-fix' : 'priority-' . $key) : null; @endphp
                        <div class="col-6 col-md-3">
                            @if($target)
                                <a href="#{{ $target }}" class="risk-tile risk-count border rounded p-3 text-decoration-none" style="border-left:6px solid {{ $edge }} !important;">
                                    <div class="fs-2 fw-semibold lh-1 mb-1">{{ $counts[$key] }}</div>
                                    <div>{{ $label }} &darr;</div>
                                </a>
                            @else
                                <div class="risk-tile border rounded p-3 opacity-50" style="border-left:6px solid {{ $edge }} !important;">
                                    <div class="fs-2 fw-semibold lh-1 mb-1">{{ $counts[$key] }}</div>
                                    <div>{{ $label }}</div>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <p class="small text-muted mt-2 mb-0">These count records to fix. One person can be on more than one list. Click a list to see who is on it.</p>
            </div>
        </div>

        <div id="to-fix" class="risk-jump">
            @if($toFix->isEmpty())
                <div class="card mb-3"><div class="card-body"><span class="text-success me-1">&#10003;</span> Nothing needs fixing in the checks that could be made.</div></div>
            @endif
            @foreach($severity as $level => [$heading, $classes, $edge])
                @continue(!$toFix->has($level))
                <div class="card mb-3 risk-jump" id="priority-{{ $level }}">
                    <div class="card-body pb-2">
                        <h5 class="mb-3">{{ $heading }} <span class="text-muted fs-6">({{ $toFix[$level]->sum('count') }} to fix)</span></h5>
                        @foreach($toFix[$level] as $check)
                            @php
                                // When every line says the same thing, say it once instead of in a column
                                $same = count($check['rows']) > 1 && collect($check['rows'])->pluck('detail')->unique()->count() === 1;
                            @endphp
                            <details class="risk-check border rounded mb-2" id="check-{{ $check['key'] }}" style="border-left:6px solid {{ $edge }} !important;">
                                <summary class="d-flex align-items-center gap-3 p-3">
                                    <span class="risk-chevron" aria-hidden="true">&#9656;</span>
                                    <span class="flex-grow-1">
                                        <span class="d-block fw-semibold">{{ $check['title'] }}</span>
                                        <span class="d-block small text-muted">{{ $check['why'] }}</span>
                                    </span>
                                    <span class="badge {{ $classes }} fs-6 fw-normal text-nowrap">{{ $check['count'] }} to fix</span>
                                </summary>
                                <div class="px-3 pb-3">
                                    @if($check['fix'])<div class="rounded p-2 mb-2" style="background:#f4f7fa;"><strong>What to do:</strong> {{ $check['fix'] }}</div>@endif
                                    @if($check['note'])<div class="small text-muted mb-2">{{ $check['note'] }}</div>@endif
                                    @if($same)<div class="small mb-2"><strong>The same for all {{ $check['count'] }}:</strong> {{ $check['rows'][0]['detail'] }}</div>@endif
                                    <div class="table-responsive risk-list border rounded">
                                        <table class="table table-sm table-hover align-middle mb-0">
                                            <thead><tr><th>Staff member</th><th>Staff number</th>@if(!$same)<th>What is wrong</th>@endif<th></th></tr></thead>
                                            <tbody>
                                                @foreach($check['rows'] as $row)
                                                    <tr>
                                                        <td>{{ $row['name'] }}</td>
                                                        <td>{{ $row['number'] ?: '-' }}</td>
                                                        @if(!$same)<td>{{ $row['detail'] }}</td>@endif
                                                        <td class="text-end text-nowrap">@if($row['id'])<a href="{{ route('staff.show', \Illuminate\Support\Facades\Crypt::encrypt($row['id'])) }}" class="btn btn-outline-primary btn-sm py-0 text-nowrap">Open the record</a>
                                                            {{-- An expired contract that will not be renewed: the exit starts with the contract's end as the last working day --}}
                                                            @if($check['key'] === 'contract_expired' && auth()->user()?->isAbleTo('create_employee_terminations'))<a href="{{ route('employee.termination.create', ['staff' => $row['id'], 'way' => \App\Services\Exits\ExitTypes::CONTRACT_ENDED]) }}" class="btn btn-outline-secondary btn-sm py-0 text-nowrap ms-1">Start an exit</a>@endif
                                                            {{-- Someone who left before the exit process, with no date: record their exit after the fact --}}
                                                            @if($check['key'] === 'left_no_exit_date' && auth()->user()?->isAbleTo('create_employee_terminations'))<a href="{{ route('employee.termination.create', ['past' => 1, 'staff' => $row['id']]) }}" class="btn btn-outline-secondary btn-sm py-0 text-nowrap ms-1">Record their exit</a>@endif
                                                        @endif</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </details>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        @if($cannot->isNotEmpty())
            <div class="card mb-3">
                <div class="card-body">
                    <h5 class="mb-2">Cannot be checked yet <span class="text-muted fs-6">({{ $cannot->count() }})</span></h5>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Check</th><th>Why not</th></tr></thead>
                            <tbody>
                                @foreach($cannot as $check)
                                    <tr>
                                        <td>
                                            <div class="fw-semibold">{{ $check['title'] }}</div>
                                            @if($check['state'] === 'needs_data')<span class="badge bg-risk-grey">Needs data</span>
                                            @else<span class="badge bg-risk-grey">Could not be checked</span>@endif
                                        </td>
                                        <td class="small">{{ $check['note'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        @if($clear->isNotEmpty())
            <div class="card mb-3">
                <div class="card-body">
                    <details>
                        <summary class="fw-semibold">Nothing to fix ({{ $clear->count() }} {{ $clear->count() === 1 ? 'check' : 'checks' }})</summary>
                        <ul class="list-unstyled mt-2 mb-0">
                            @foreach($clear as $check)
                                <li class="py-1"><span class="text-success me-2" aria-hidden="true">&#10003;</span>{{ $check['title'] }}</li>
                            @endforeach
                        </ul>
                    </details>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
