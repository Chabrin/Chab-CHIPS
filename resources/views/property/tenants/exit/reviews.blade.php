@extends('layouts.main')

@section('content')
<div class="page-body"><div class="container-fluid">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h1 class="h4 mb-0">{{ $accountsOnly ? 'Tenant Exit Accounts Review' : 'Tenant Exit Approvals' }}</h1>
            @if($canAccounts)
                <a href="{{ route('tenant-exit-reviews.index', ['view' => $accountsOnly ? 'all' : 'accounts']) }}" class="btn btn-sm btn-outline-primary">
                    {{ $accountsOnly ? 'View all exits' : 'Open Accounts queue' }}
                </a>
            @endif
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Tenant</th><th>Property and unit</th><th>Move-out date</th><th>Vacancy approval</th><th>Accounts</th><th></th></tr></thead>
                    <tbody>
                        @forelse($items as $item)
                            <tr>
                                <td>{{ $item->exit->tenant?->names }}<small class="d-block text-muted">{{ $item->exit->tenant?->reference_number }}</small></td>
                                <td>{{ $item->exit->property?->property_name }}<small class="d-block text-muted">{{ $item->exit->unit?->unit_code }}</small></td>
                                <td>{{ $item->vacated_on->format('d M Y') }}</td>
                                <td>{{ $item->stageLabel() }}</td>
                                <td>{{ match(true) {
                                    (int) $item->exit->current_status_id === 2 => 'Account closed',
                                    $item->stage !== 'approved' => 'Billing handover',
                                    (int) $item->exit->settlement?->current_status_id === 1 => 'Ready for financial review',
                                    default => 'Waiting for settlement proposal',
                                } }}</td>
                                <td><a href="{{ route('tenant-exit-reviews.show', $item) }}" class="btn btn-sm btn-outline-primary">Open review</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">{{ $accountsOnly ? 'No tenant exits awaiting Accounts review.' : 'No tenant exit reviews available.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $items->links() }}
        </div>
    </div>
</div></div>
@endsection
