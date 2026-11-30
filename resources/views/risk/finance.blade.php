@extends('layouts.main')
@section('content')
@php
    $monthLabel = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y');
    $money = fn ($value) => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    $value = fn ($field) => old('month') === $month ? old($field) : ($row ? $money($row->{$field}) : '');
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="row">
            <div class="col-lg-7 mb-3">
                <div class="card">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Finance inputs: {{ $monthLabel }}</h5>
                        <small class="text-muted">These figures come from accounts, not from HR. Enter what you have for the month and leave the rest blank: a figure that is blank is simply not used. They feed revenue per employee, HC-ROI, HR cost, health care cost, training spend and ROI, and cost per hire.</small>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('risk.finance') }}" class="row g-2 align-items-end mb-3">
                            <div class="col-auto">
                                <label class="form-label" for="month_pick">Month</label>
                                <input type="month" class="form-control" id="month_pick" name="month" value="{{ $month }}" max="{{ now()->format('Y-m') }}">
                            </div>
                            <div class="col-auto"><button type="submit" class="btn btn-light">Open</button></div>
                        </form>

                        <form method="POST" action="{{ route('risk.finance.save') }}">
                            @csrf
                            <input type="hidden" name="month" value="{{ $month }}">
                            @foreach($fields as $field => $label)
                                <div class="mb-2">
                                    <label class="form-label mb-0" for="{{ $field }}">{{ $label }} <span class="text-muted small">KES</span></label>
                                    <input type="text" inputmode="decimal" class="form-control @if($errors->has($field)) is-invalid @endif" id="{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" @disabled(!$canChange)>
                                    @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
                                </div>
                            @endforeach
                            <div class="mb-2">
                                <label class="form-label mb-0" for="employees_covered">Employees signed up for health care</label>
                                <input type="text" inputmode="numeric" class="form-control @if($errors->has('employees_covered')) is-invalid @endif" id="employees_covered" name="employees_covered" value="{{ old('month') === $month ? old('employees_covered') : ($row?->employees_covered ?? '') }}" @disabled(!$canChange)>
                                @error('employees_covered')<div class="text-danger small">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-2">
                                <label class="form-label mb-0" for="notes">Notes <span class="text-muted small">- optional</span></label>
                                <textarea class="form-control" id="notes" name="notes" rows="2" @disabled(!$canChange)>{{ old('month') === $month ? old('notes') : ($row?->notes ?? '') }}</textarea>
                            </div>
                            @error('month')<div class="text-danger small">{{ $message }}</div>@enderror
                            @if($canChange)
                                <div class="d-flex justify-content-end mt-3"><button type="submit" class="btn btn-primary">Save {{ $monthLabel }}</button></div>
                            @else
                                <p class="small text-muted mb-0">You can look at these figures but not change them.</p>
                            @endif
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-5 mb-3">
                <div class="card">
                    <div class="card-header card-no-border"><h5 class="mb-0">Months entered</h5></div>
                    <div class="card-body pt-0">
                        @forelse($entered as $entry)
                            @php $key = \Carbon\CarbonImmutable::parse($entry->month)->format('Y-m'); @endphp
                            <div class="d-flex justify-content-between border-bottom py-1">
                                <a href="{{ route('risk.finance', ['month' => $key]) }}">{{ \Carbon\CarbonImmutable::parse($entry->month)->format('F Y') }}</a>
                                <span class="small text-muted">{{ $entry->gross_revenue !== null ? 'revenue KES ' . number_format((float) $entry->gross_revenue, 0) : 'no revenue entered' }}</span>
                            </div>
                        @empty
                            <p class="text-muted mb-0">No month has been entered yet.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
