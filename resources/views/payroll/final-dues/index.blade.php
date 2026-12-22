@extends('layouts.main')
@section('content')
@php
    use App\Models\ExitDues;
    use App\Services\Exits\ExitTypes;
    $kes = fn ($amount) => 'KES ' . number_format((float) $amount, 2);
    $openTotal = $counts[ExitDues::DRAFT] + $counts[ExitDues::WITH_ACCOUNTANT] + $counts[ExitDues::APPROVED];
    $options = [
        'open' => 'Not paid yet (' . $openTotal . ')',
        ExitDues::DRAFT => 'With HR (' . $counts[ExitDues::DRAFT] . ')',
        ExitDues::WITH_ACCOUNTANT => 'With the accountant (' . $counts[ExitDues::WITH_ACCOUNTANT] . ')',
        ExitDues::APPROVED => 'Approved, to be paid (' . $counts[ExitDues::APPROVED] . ')',
        ExitDues::PAID => 'Paid (' . $counts[ExitDues::PAID] . ')',
        'all' => 'Everything (' . array_sum($counts) . ')',
    ];
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Final Dues</h5>
                        <small class="text-muted">What is owed to staff who are leaving, and what they owe. HR works the figures out and sends them, the accountant approves them and records the payment. Salary for the last month is paid by payroll and is not included. Figures are before tax.</small>
                    </div>
                    <div class="card-body pt-2">
                        <form method="GET" action="{{ route('final-dues.index') }}" class="row g-2 align-items-end mb-3">
                            <div class="col-auto">
                                <label class="form-label small mb-0" for="showFilter">Show</label>
                                <select class="form-select form-select-sm" name="show" id="showFilter" onchange="this.form.submit()">
                                    @foreach($options as $key => $label)
                                        <option value="{{ $key }}" @selected($show === $key)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </form>

                        @if($rows->isEmpty())
                            <p class="text-muted mb-0" id="noDues">No final dues to show.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="finalDuesTable">
                                    <thead>
                                        <tr><th>Staff member</th><th>How they are leaving</th><th>Last working day</th><th class="text-end">Payable to them</th><th>Where it stands</th><th></th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach($rows as $dues)
                                            @php $net = (float) $dues->net_amount; @endphp
                                            <tr>
                                                <td>{{ $dues->staff?->full_names ?? 'Unknown' }}<div class="small text-muted">{{ $dues->staff?->staff_number }}</div></td>
                                                <td>{{ ExitTypes::label($dues->termination?->termination_reason_id) }}</td>
                                                <td>{{ $dues->termination?->last_working_day?->format('d M Y') ?? '-' }}</td>
                                                <td class="text-end">@if($net < 0)<span class="text-danger">They owe {{ $kes(abs($net)) }}</span>@else{{ $kes($net) }}@endif</td>
                                                <td>
                                                    <span class="badge bg-{{ $dues->status_colour }}">{{ $dues->status_label }}</span>
                                                    @if($dues->status === ExitDues::DRAFT && $dues->returned_reason)<div class="small text-danger">Sent back: {{ $dues->returned_reason }}</div>@endif
                                                </td>
                                                <td class="text-end"><a href="{{ route('final-dues.show', $dues->token) }}" class="btn btn-outline-primary btn-sm py-0">Open</a></td>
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
