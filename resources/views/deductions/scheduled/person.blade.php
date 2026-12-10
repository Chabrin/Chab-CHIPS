@extends('layouts.main')
@section('content')
@php
    use App\Models\ScheduledDeduction as SD;
    $money = fn ($amount) => number_format((float) $amount, 2);
    $lastMonth = fn ($line) => $line['end_month'] ? \Carbon\Carbon::parse($line['end_month'] . '-01')->format('M Y') : '-';
    $everything = $open->count() + $finished->count();
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">{{ $staff->full_names }}</h5>
                            <small class="text-muted">
                                {{ $staff->staff_number }}
                                @if($staff->position?->position_name) &middot; {{ $staff->position->position_name }} @endif
                                @if($staff->department?->department_name) &middot; {{ $staff->department->department_name }} @endif
                                &middot; scheduled deductions
                            </small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <a href="{{ route('scheduled-deductions.index') }}" class="btn btn-light btn-sm">Back to the list</a>
                            @permission('create_scheduled_deductions')
                                @unless($hasLeft)
                                    <a href="{{ route('scheduled-deductions.create', ['staff' => $staffToken]) }}" class="btn btn-primary btn-sm d-flex align-items-center" id="addAnother">
                                        <span class="material-symbols-outlined">add_circle</span>
                                        <span class="ms-1">{{ $everything > 0 ? 'Add another deduction' : 'Add deduction' }}</span>
                                    </a>
                                @endunless
                            @endpermission
                        </div>
                    </div>
                    <div class="card-body">
                        @if($hasLeft)
                            <div class="alert alert-secondary py-2">This staff member has left, so no new deduction can be added. The ones below are kept as a record.</div>
                        @endif

                        <div class="row g-2">
                            @php
                                // "1 active · 1 on hold": the ones that are being taken first
                                $sayStatuses = collect([SD::ACTIVE, SD::ON_HOLD, SD::PAUSED])
                                    ->filter(fn ($status) => ($statuses[$status] ?? 0) > 0)
                                    ->map(fn ($status) => $statuses[$status] . ' ' . strtolower(SD::STATUS_LABELS[$status]))->implode(' · ');
                            @endphp
                            @foreach([
                                ['Open deductions', $open->count() . ($sayStatuses ? ' (' . $sayStatuses . ')' : '')],
                                ['Taken each month', 'KES ' . $money($monthly)],
                                ['Still owed', 'KES ' . $money($owed)],
                                ['Taken so far', 'KES ' . $money($takenInAll)],
                            ] as [$label, $value])
                                <div class="col-6 col-xl-3">
                                    <div class="border rounded p-2 h-100" style="background:#fff;color:#24352c;">
                                        <div class="small text-muted text-uppercase">{{ $label }}</div>
                                        <div class="fw-semibold">{{ $value }}</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <small class="text-muted d-block mt-2">&ldquo;Taken each month&rdquo; counts the active deductions only: one that is on hold or paused takes nothing from the pay. Payroll takes one instalment from each active deduction.</small>
                    </div>
                </div>
            </div>
        </div>

        @if($everything === 0)
            <div class="card"><div class="card-body"><p class="text-muted mb-0">{{ $staff->full_names }} has no scheduled deductions yet.</p></div></div>
        @endif

        @if($open->isNotEmpty())
        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border"><h5 class="mb-0">Open deductions</h5></div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0" id="openDeductions">
                                <thead>
                                    <tr>
                                        <th>Deduction</th>
                                        <th>Status</th>
                                        <th class="text-end">Total owed</th>
                                        <th class="text-end">Monthly</th>
                                        <th class="text-end">Taken so far</th>
                                        <th class="text-end">Balance</th>
                                        <th class="text-end">Months left</th>
                                        <th>Last month</th>
                                        <th>Consent form</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($open as $line)
                                        @php $deduction = $line['deduction']; @endphp
                                        <tr>
                                            <td>
                                                <strong>{{ $deduction->type?->name }}</strong>
                                                @if($deduction->description)<br><small class="text-muted">{{ $deduction->description }}</small>@endif
                                                <br><small class="text-muted">Added {{ $deduction->created_at?->format('d M Y') }}</small>
                                            </td>
                                            <td><span class="badge bg-{{ $deduction->status_colour }}">{{ $deduction->status_label }}</span></td>
                                            <td class="text-end">{{ $money($deduction->total_amount) }}</td>
                                            <td class="text-end">{{ $money($deduction->monthly_amount) }}</td>
                                            <td class="text-end">{{ $money($line['taken']) }}</td>
                                            <td class="text-end"><strong>{{ $money($deduction->balance) }}</strong></td>
                                            <td class="text-end">{{ $line['months_left'] }}</td>
                                            <td>{{ $lastMonth($line) }}</td>
                                            <td>
                                                @if($deduction->hasConsent())
                                                    <span class="text-success">Added</span>
                                                @elseif($deduction->consent_at)
                                                    <span class="text-success">Declaration</span>
                                                @else
                                                    <span class="text-danger">Not yet</span>
                                                @endif
                                            </td>
                                            <td class="text-end"><a href="{{ route('scheduled-deductions.show', $line['token']) }}" class="btn btn-outline-primary btn-sm">Open</a></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <small class="text-muted d-block mt-2">Open a deduction to see its schedule and history, add or replace its consent form, change its monthly amount, pause or close it, or download its report.</small>
                    </div>
                </div>
            </div>
        </div>
        @endif

        @if($finished->isNotEmpty())
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border"><h5 class="mb-0">Finished deductions</h5></div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0" id="finishedDeductions">
                                <thead>
                                    <tr>
                                        <th>Deduction</th>
                                        <th>Status</th>
                                        <th class="text-end">Total owed</th>
                                        <th class="text-end">Taken</th>
                                        <th class="text-end">Still owed</th>
                                        <th>Ended</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($finished as $line)
                                        @php $deduction = $line['deduction']; @endphp
                                        <tr>
                                            <td>
                                                <strong>{{ $deduction->type?->name }}</strong>
                                                @if($deduction->description)<br><small class="text-muted">{{ $deduction->description }}</small>@endif
                                            </td>
                                            <td><span class="badge bg-{{ $deduction->status_colour }}">{{ $deduction->status_label }}</span></td>
                                            <td class="text-end">{{ $money($deduction->total_amount) }}</td>
                                            <td class="text-end">{{ $money($line['taken']) }}</td>
                                            <td class="text-end">{{ $money($deduction->balance) }}</td>
                                            <td>{{ $deduction->status === SD::CLOSED ? $deduction->closed_at?->format('d M Y') : $deduction->end_month?->format('M Y') }}</td>
                                            <td class="text-end"><a href="{{ route('scheduled-deductions.show', $line['token']) }}" class="btn btn-outline-primary btn-sm">Open</a></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        @endif
    </div>
</div>
@endsection
