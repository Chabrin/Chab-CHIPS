@extends('layouts.main')
@section('content')
@php
    $tiles = [
        ['open', 'Open probations', $counts['open'], 'secondary'],
        ['needs_meeting', 'Need a review meeting', $counts['needs_meeting'], 'warning'],
        ['meeting', 'Meeting set, decision to come', $counts['meeting'], 'primary'],
        ['overdue', 'Overdue: no decision', $counts['overdue'], 'danger'],
        ['decided', 'Decided in the last year', $counts['decided'], 'success'],
        ['none', 'No probation recorded', $counts['none'], 'dark'],
    ];
    $titles = [
        'open' => 'Open probations', 'needs_meeting' => 'Probations that need a review meeting', 'meeting' => 'Meeting set, decision still to be recorded',
        'overdue' => 'Probations that ended with no decision', 'decided' => 'Decisions recorded in the last year', 'none' => 'Recent contracts with no probation recorded',
    ];
    $nothing = [
        'open' => 'No probation is open. A probation shows here once a contract has a probation period.',
        'needs_meeting' => 'No review meeting needs scheduling right now.',
        'meeting' => 'Nothing is waiting for a decision.',
        'overdue' => 'No probation has passed its end date without a decision.',
        'decided' => 'No decision has been recorded in the last year.',
        'none' => 'Every recent contract has a probation period recorded.',
    ];
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Probation Reviews</h5>
                        <small class="text-muted">A month before probation ends HR, the Directors and the line manager are reminded in the bell, until a review meeting date is entered. After the meeting, record the decision: confirm, extend or terminate.</small>
                    </div>
                    <div class="card-body">
                        <div class="row g-2">
                            @foreach($tiles as [$key, $label, $number, $colour])
                                <div class="col-6 col-md-4 col-xl-2">
                                    <a href="{{ route('probation.index', ['filter' => $key]) }}" class="d-block border rounded p-2 h-100 text-decoration-none" style="background:#fff;color:#24352c;{{ $filter === $key ? 'box-shadow:0 0 0 2px var(--theme-default, #3498db);' : '' }}">
                                        <div class="small text-muted text-uppercase">{{ $label }}</div>
                                        <div class="fw-semibold fs-5">{{ $number }}@if($key === 'overdue' && $number > 0) <span class="badge bg-danger ms-1">Red</span>@endif</div>
                                    </a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <h5 class="mb-0">{{ $titles[$filter] }}</h5>
                    </div>
                    <div class="card-body">
                        @if($filter === 'none')
                            @if($none->isEmpty())
                                <p class="text-muted mb-0">{{ $nothing['none'] }}</p>
                            @else
                                <p class="small text-muted">Contracts that began in the last {{ config('probation.look_back_months') }} months for staff still employed. If a probation period applies, add it on the contract so the reminders can run.</p>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle mb-0">
                                        <thead><tr><th>Staff</th><th>Position</th><th>Contract started</th><th></th></tr></thead>
                                        <tbody>
                                            @foreach($none as $contract)
                                                <tr>
                                                    <td>{{ $contract->employee?->full_names }} <span class="text-muted small">{{ $contract->employee?->staff_number }}</span></td>
                                                    <td>{{ $contract->position?->position_name ?? '-' }}</td>
                                                    <td>{{ $contract->date_start?->format('d M Y') }}</td>
                                                    <td class="text-end"><a href="{{ route('contract.edit', \Illuminate\Support\Facades\Crypt::encrypt($contract->staff_id)) }}" class="btn btn-outline-primary btn-sm py-0">Open the contract</a></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                        @elseif($rows->isEmpty())
                            <p class="text-muted mb-0">{{ $nothing[$filter] }}</p>
                        @elseif($filter === 'decided')
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>Staff</th><th>Position</th><th>Decision</th><th>Decided on</th><th>By</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach($rows as $row)
                                            @php $review = $row['state']['review']; @endphp
                                            <tr>
                                                <td>{{ $row['staff']->full_names }} <span class="text-muted small">{{ $row['staff']->staff_number }}</span></td>
                                                <td>{{ $row['contract']->position?->position_name ?? '-' }}</td>
                                                <td><span class="badge bg-{{ $row['state']['colour'] }}">{{ $row['state']['label'] }}</span></td>
                                                <td>{{ $review?->outcome_at?->format('d M Y') }}</td>
                                                <td>{{ $review?->decider?->name ?? '-' }}</td>
                                                <td class="text-end"><a href="{{ route('probation.show', \Illuminate\Support\Facades\Crypt::encrypt($row['contract']->id)) }}" class="btn btn-outline-primary btn-sm py-0">Open</a></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0">
                                    <thead><tr><th>Staff</th><th>Position</th><th>Probation ends</th><th>Days left</th><th>Review meeting</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach($rows as $row)
                                            @php $state = $row['state']; @endphp
                                            <tr @if($state['overdue']) style="background:#fdecea;" @endif>
                                                <td>{{ $row['staff']->full_names }} <span class="text-muted small">{{ $row['staff']->staff_number }}</span></td>
                                                <td>{{ $row['contract']->position?->position_name ?? '-' }}</td>
                                                <td>{{ $state['end']?->format('d M Y') }}</td>
                                                <td>
                                                    @if($state['days_left'] === null) -
                                                    @elseif($state['days_left'] < 0) <span class="text-danger fw-semibold">{{ abs($state['days_left']) }} {{ abs($state['days_left']) === 1 ? 'day' : 'days' }} over</span>
                                                    @else {{ $state['days_left'] }}
                                                    @endif
                                                </td>
                                                <td>{{ $state['meeting_at']?->format('d M Y, H:i') ?? 'Not scheduled' }}</td>
                                                <td><span class="badge bg-{{ $state['colour'] }}">{{ $state['label'] }}</span></td>
                                                <td class="text-end"><a href="{{ route('probation.show', \Illuminate\Support\Facades\Crypt::encrypt($row['contract']->id)) }}" class="btn btn-outline-primary btn-sm py-0">Open</a></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
