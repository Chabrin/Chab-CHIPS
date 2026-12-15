@extends('layouts.main')
@section('content')
@php
    $monthLabel = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y');
    $money = fn ($value) => $value === null ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    $value = fn ($field) => old('month') === $month ? old($field) : ($row ? $money($row->{$field}) : '');
    $kes = fn ($amount) => 'KES ' . number_format((float) $amount, 0);
    $commission = collect($pulled)->firstWhere('key', 'commission')['amount'] ?? null;
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="row">
            <div class="col-lg-7 mb-3">
                <div class="card mb-3" id="fromSystem">
                    <div class="card-header card-no-border pb-0">
                        <h5 class="mb-0">Taken from the system: {{ $monthLabel }}</h5>
                        <small class="text-muted">Nothing to type here. The scorecard reads these itself, from the modules that own them.</small>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="{{ route('risk.finance') }}" class="row g-2 align-items-end mb-3">
                            <div class="col-auto">
                                <label class="form-label" for="month_pick">Month</label>
                                <input type="month" class="form-control" id="month_pick" name="month" value="{{ $month }}" max="{{ now()->format('Y-m') }}">
                            </div>
                            <div class="col-auto"><button type="submit" class="btn btn-light">Open</button></div>
                        </form>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <tbody>
                                    @foreach($pulled as $item)
                                        <tr>
                                            <td style="width:34%"><strong>{{ $item['label'] }}</strong></td>
                                            <td style="width:22%" class="text-end">@if($item['amount'] !== null){{ $kes($item['amount']) }}@else<span class="text-muted">Nothing for this month</span>@endif</td>
                                            <td class="small text-muted">{{ $item['source'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header card-no-border pb-0">
                        <h5 class="mb-0">Typed in: {{ $monthLabel }}</h5>
                        <small class="text-muted">The system holds none of these, so they are typed in once a month, by whoever has them (usually the accountant). Under each box is why the system cannot supply it. Leave a box empty when you have nothing: an empty box is simply not used.</small>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('risk.finance.save') }}">
                            @csrf
                            <input type="hidden" name="month" value="{{ $month }}">
                            @foreach($groups as $group => $groupFields)
                                <h6 class="mt-3 mb-2 border-bottom pb-1">{{ $group }}</h6>
                                @foreach($groupFields as $field)
                                    @php $info = $guide[$field]; $numeric = $field === 'employees_covered'; @endphp
                                    <div class="mb-3" data-field="{{ $field }}">
                                        <label class="form-label mb-0" for="{{ $field }}">{{ $info['label'] }} @unless($numeric)<span class="text-muted small">KES</span>@endunless</label>
                                        @if($field === 'gross_revenue' && $commission !== null)
                                            <div class="small text-muted mb-1">The system has {{ $kes($commission) }} from returns for this month. Leave this box empty to use it.</div>
                                        @endif
                                        @if($numeric)
                                            <input type="text" inputmode="numeric" class="form-control @if($errors->has($field)) is-invalid @endif" id="{{ $field }}" name="{{ $field }}" value="{{ old('month') === $month ? old($field) : ($row?->{$field} ?? '') }}" @disabled(!$canChange)>
                                        @else
                                            <input type="text" inputmode="decimal" class="form-control @if($errors->has($field)) is-invalid @endif" id="{{ $field }}" name="{{ $field }}" value="{{ $value($field) }}" @disabled(!$canChange)>
                                        @endif
                                        @error($field)<div class="text-danger small">{{ $message }}</div>@enderror
                                        <div class="form-text why-typed"><strong>Why it is typed in:</strong> {{ $info['why'] }}</div>
                                    </div>
                                @endforeach
                            @endforeach
                            <div class="mb-2 mt-3">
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
                    <div class="card-header card-no-border"><h5 class="mb-0">Months with typed figures</h5></div>
                    <div class="card-body pt-0">
                        @forelse($entered as $entry)
                            @php
                                $key = \Carbon\CarbonImmutable::parse($entry->month)->format('Y-m');
                                $typedCount = collect(array_keys($fields))->filter(fn ($field) => $entry->{$field} !== null)->count() + ($entry->employees_covered !== null ? 1 : 0);
                            @endphp
                            <div class="d-flex justify-content-between border-bottom py-1">
                                <a href="{{ route('risk.finance', ['month' => $key]) }}">{{ \Carbon\CarbonImmutable::parse($entry->month)->format('F Y') }}</a>
                                <span class="small text-muted">{{ $typedCount }} {{ $typedCount === 1 ? 'figure' : 'figures' }} typed</span>
                            </div>
                        @empty
                            <p class="text-muted mb-0">No month has typed figures yet.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
