@extends('layouts.main')
@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="card">
            <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                <div>
                    <h5 class="mb-0">{{ $detail['title'] }}: who is behind the figure</h5>
                    <small class="text-muted">{{ $period->label() }}</small>
                </div>
                <div class="ms-auto d-flex flex-wrap gap-2">
                    <a href="{{ route('risk.metric.pdf', ['key' => $key] + $period->query()) }}" class="btn btn-outline-primary btn-sm">Download PDF</a>
                    <a href="{{ route('risk.metric.excel', ['key' => $key] + $period->query()) }}" class="btn btn-outline-secondary btn-sm">Download Excel</a>
                    <a href="{{ route('risk.scorecard', $period->query()) }}" class="btn btn-light btn-sm">Back to the scorecard</a>
                </div>
            </div>
            <div class="card-body">
                <p class="text-muted">{{ $detail['intro'] }}</p>
                <p class="small"><strong>Formula:</strong> {{ $definition['formula'] }}</p>
                @if(count($detail['rows']) === 0)
                    <p class="text-muted mb-0">There is nobody to list for this period.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr>@foreach($detail['columns'] as $column)<th>{{ $column }}</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach($detail['rows'] as $row)
                                    <tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="small text-muted mt-2 mb-0">{{ count($detail['rows']) }} {{ count($detail['rows']) === 1 ? 'row' : 'rows' }}.</p>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
