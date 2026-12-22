@extends('layouts.main')

@section('content')
<div class="page-body"><div class="container-fluid">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h1 class="h4 mb-1">Tenant Exit Approvals</h1>
                <p class="text-muted mb-0">Open a tenant’s exit record to review the vacancy or close the account.</p>
            </div>
            @if($canAccounts)
                <nav class="btn-group" aria-label="Tenant exit approval filters">
                    <a href="{{ route('tenant-exit-reviews.index') }}" class="btn btn-sm {{ $settlementsOnly ? 'btn-outline-primary' : 'btn-primary' }}" @if(!$settlementsOnly) aria-current="page" @endif>All reviews</a>
                    <a href="{{ route('tenant-exit-reviews.index', ['view' => 'settlements']) }}" class="btn btn-sm {{ $settlementsOnly ? 'btn-primary' : 'btn-outline-primary' }}" @if($settlementsOnly) aria-current="page" @endif>Settlements to review</a>
                </nav>
            @endif
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Tenant</th><th>Property and unit</th><th>Move-out date</th><th>Vacancy approval</th><th>Settlement</th><th></th></tr></thead>
                    <tbody>
                        @forelse($items as $exit)
                            @php($review = $exit->vacancyReview)
                            @php($settlementStatus = (int) $exit->settlement?->current_status_id)
                            <tr>
                                <td>{{ $exit->tenant?->names }}<small class="d-block text-muted">{{ $exit->tenant?->reference_number }}</small></td>
                                <td>{{ $exit->property?->property_name }}<small class="d-block text-muted">{{ $exit->unit?->unit_code }}</small></td>
                                <td>{{ ($review?->vacated_on ?? $exit->actual_exit_date)?->format('d M Y') ?? '—' }}</td>
                                <td>{{ $review?->stageLabel() ?? 'Vacancy approved' }}</td>
                                <td>{{ match(true) {
                                    (int) $exit->current_status_id === 2 => 'Account closed',
                                    !$exit->process_1_completed_at => 'After vacancy approval',
                                    $settlementStatus === 1 => 'Settlement ready for review',
                                    $settlementStatus === 41 => 'Returned for correction',
                                    default => 'Waiting for proposal',
                                } }}</td>
                                <td><a href="{{ route('tenant.exit.record', $exit) }}" class="btn btn-sm btn-outline-primary">Open Tenant Exit</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">{{ $settlementsOnly ? 'No submitted settlements awaiting review.' : 'No tenant exits have reached review.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $items->links() }}
        </div>
    </div>
</div></div>
@endsection
