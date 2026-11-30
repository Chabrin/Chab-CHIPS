@extends('layouts.main')
@section('content')
@php
    $rowsByGroup = collect($rows)->groupBy('group');
    $unitNote = ['percent' => 'in %', 'years' => 'in years', 'days' => 'in days', 'ratio' => 'as a number', 'count' => '', 'hours' => 'in hours', 'kes' => ''];
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="card mb-3">
            <div class="card-header card-no-border">
                <h5 class="mb-0">Targets and definitions</h5>
                <small class="text-muted">Every metric with its formula as HR wrote it and the numbers it is judged against. The numbers start as the document's own. HR and the Directors can change them; every change is kept below with who made it and when. The formulas themselves are not editable.</small>
            </div>
        </div>

        @foreach($groups as $groupKey => $groupName)
            @continue(!$rowsByGroup->has($groupKey))
            <div class="card mb-3">
                <div class="card-header card-no-border"><h5 class="mb-0">{{ $groupName }}</h5></div>
                <div class="card-body pt-0">
                    @foreach($rowsByGroup[$groupKey] as $row)
                        <div class="border rounded p-3 mb-2" id="metric-{{ $row['key'] }}" style="background:#fff;color:#24352c;">
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="fw-semibold">{{ $row['name'] }}</span>
                                @if($row['custom'])<span class="badge bg-warning text-dark">changed from the document</span>@endif
                                <span class="small text-muted ms-auto">Now: {{ $row['describe'] }}</span>
                            </div>
                            <div class="small text-muted mt-1"><strong>Formula:</strong> {{ $row['formula'] }}</div>
                            <div class="small text-muted"><strong>The document says:</strong> {{ $row['target_text'] }}</div>
                            @if(!empty($row['formula_note']))<div class="small" style="color:#8a5a00;"><strong>Formula note:</strong> {{ $row['formula_note'] }}</div>@endif
                            @if($row['action'])<div class="small text-muted"><strong>If it is off target:</strong> {{ $row['action'] }}</div>@endif

                            @if(count($row['fields']) > 0)
                                <form method="POST" action="{{ route('risk.targets.save') }}" class="row g-2 align-items-end mt-1">
                                    @csrf
                                    <input type="hidden" name="metric" value="{{ $row['key'] }}">
                                    @foreach($row['fields'] as $field => $label)
                                        <div class="col-6 col-md-3 col-xl-2">
                                            <label class="form-label small mb-0" for="{{ $row['key'] }}-{{ $field }}">{{ $label }} <span class="text-muted">{{ $unitNote[$row['unit']] ?? '' }}</span></label>
                                            <input type="text" inputmode="decimal" class="form-control form-control-sm @if(old('metric') === $row['key'] && $errors->has($field)) is-invalid @endif" id="{{ $row['key'] }}-{{ $field }}" name="{{ $field }}"
                                                   value="{{ old('metric') === $row['key'] ? old($field) : ($row['effective'][$field] !== null ? rtrim(rtrim(number_format((float) $row['effective'][$field], 2, '.', ''), '0'), '.') : '') }}" @disabled(!$canChange)>
                                            <div class="small text-muted">Document: {{ $row['defaults'][$field] !== null ? rtrim(rtrim(number_format((float) $row['defaults'][$field], 2, '.', ''), '0'), '.') : 'none' }}</div>
                                        </div>
                                    @endforeach
                                    @if($canChange)
                                        <div class="col-auto d-flex gap-2">
                                            <button type="submit" class="btn btn-primary btn-sm">Save</button>
                                        </div>
                                    @endif
                                </form>
                                @if(old('metric') === $row['key'])
                                    @foreach($errors->all() as $message)<div class="text-danger small mt-1">{{ $message }}</div>@endforeach
                                @endif
                                @if($canChange && $row['custom'])
                                    <form method="POST" action="{{ route('risk.targets.reset', $row['key']) }}" class="mt-1" onsubmit="return confirm('Go back to the numbers in the document?')">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-secondary btn-sm py-0">Go back to the document's numbers</button>
                                    </form>
                                @endif
                            @else
                                <div class="small mt-1 text-muted">No number to set: the document gives none for this metric.</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach

        <div class="card mb-3">
            <div class="card-header card-no-border"><h5 class="mb-0">Recent changes to the numbers</h5></div>
            <div class="card-body pt-0">
                @if($history->isEmpty())
                    <p class="text-muted mb-0">Nothing has been changed: every metric uses the document's numbers.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>When</th><th>Who</th><th>Metric</th><th>Number</th><th>From</th><th>To</th></tr></thead>
                            <tbody>
                                @foreach($history as $change)
                                    <tr>
                                        <td>{{ $change->created_at?->format('d M Y H:i') }}</td>
                                        <td>{{ $change->user_name ?? 'unknown' }}</td>
                                        <td>{{ \App\Services\Risk\RiskMetricDefinitions::get($change->metric_key)['name'] ?? $change->metric_key }}</td>
                                        <td>{{ str_replace('_', ' ', $change->field) }}</td>
                                        <td>{{ $change->old_value === null ? 'none' : rtrim(rtrim(number_format((float) $change->old_value, 2, '.', ''), '0'), '.') }}</td>
                                        <td>{{ $change->new_value === null ? 'none' : rtrim(rtrim(number_format((float) $change->new_value, 2, '.', ''), '0'), '.') }}</td>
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
@endsection
