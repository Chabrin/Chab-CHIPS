@extends('layouts.main')

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <p class="mb-2"><a href="{{ route('tenant.payments.index') }}">&larr; Back to Tenant Payments</a></p>

        @if($record)
            <section class="card">
                <div class="card-header"><h5 class="mb-0">Payment recalled</h5></div>
                <div class="card-body">
                    <p class="mb-1"><strong>{{ $record->reference }}</strong>: KES {{ number_format($record->amount, 2) }} recalled from invoice <strong>{{ $record->invoice_reference }}</strong>.</p>
                    <p class="mb-1">By {{ $record->recalled_by_name ?? 'user ' . $record->recalled_by }} on {{ \Carbon\Carbon::parse($record->created_at)->format('d M Y H:i') }}.</p>
                    <p class="mb-3">Reason: {{ $record->reason }}</p>
                    <a class="btn btn-primary" href="{{ route('payment.allocations.page', ['payment' => $record->payment_id]) }}">Allocate now</a>
                </div>
            </section>
        @else
            @if($preview['blockers'])
                <div class="alert alert-danger" role="alert">
                    <strong>This payment cannot be recalled.</strong>
                    <ul class="mb-0">
                        @foreach($preview['blockers'] as $blocker)
                            <li>{{ $blocker }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if($preview['landlord_note'])
                <div class="alert alert-warning" role="alert">{{ $preview['landlord_note'] }}</div>
            @endif

            <section class="card">
                <div class="card-header"><h5 class="mb-0">Recall KES {{ number_format($preview['amount'], 2) }} from invoice {{ $preview['invoice']['reference'] }}</h5></div>
                <div class="card-body">
                    <div class="row g-4">
                        <div class="col-lg-6">
                            <h6>Payment</h6>
                            <table class="table table-sm mb-0">
                                <tr><th scope="row">Receipt</th><td>{{ $preview['payment']['receipt_number'] ?: '-' }}</td></tr>
                                <tr><th scope="row">Reference</th><td>{{ $preview['payment']['reference'] ?: '-' }}</td></tr>
                                <tr><th scope="row">Date</th><td>{{ $preview['payment']['date'] }}</td></tr>
                                <tr><th scope="row">Amount paid in</th><td>KES {{ number_format($preview['payment']['amount'], 2) }}</td></tr>
                                <tr><th scope="row">Tenant</th><td>{{ $preview['payment']['tenant'] ?? '-' }}</td></tr>
                                <tr><th scope="row">Unit</th><td>{{ $preview['payment']['unit'] ?? '-' }} &middot; {{ $preview['payment']['property'] ?? '-' }}</td></tr>
                            </table>
                        </div>
                        <div class="col-lg-6">
                            <h6>What changes</h6>
                            <table class="table table-sm mb-0">
                                <thead>
                                    <tr><th scope="col"></th><th scope="col">Now</th><th scope="col">After recall</th></tr>
                                </thead>
                                <tbody>
                                    <tr><th scope="row">Invoice balance</th><td>KES {{ number_format($preview['invoice']['balance_now'], 2) }}</td><td>KES {{ number_format($preview['invoice']['balance_after'], 2) }}</td></tr>
                                    <tr><th scope="row">Invoice status</th><td>{{ $preview['invoice']['status_now'] }}</td><td>{{ $preview['invoice']['status_after'] }}</td></tr>
                                    <tr><th scope="row">Unallocated on payment</th><td>KES {{ number_format($preview['payment']['unallocated_now'], 2) }}</td><td>KES {{ number_format($preview['payment']['unallocated_after'], 2) }}</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <h6 class="mt-4">Entries that will be posted, dated today</h6>
                    <ul>
                        <li>Tenant ledger: debit of KES {{ number_format($preview['amount'], 2) }}</li>
                        @foreach($preview['journal'] as $line)
                            <li>GL: {{ $line['type'] }} {{ $line['account'] }}, KES {{ number_format($line['amount'], 2) }}</li>
                        @endforeach
                    </ul>

                    @if($preview['other_invoices']->isNotEmpty())
                        <p class="mb-2">This payment also paid
                            @foreach($preview['other_invoices'] as $other)
                                invoice {{ $other->reference_number }} (KES {{ number_format($other->amount_allocated, 2) }}){{ $loop->last ? '' : ',' }}
                            @endforeach
                            . Those stay as they are.</p>
                    @endif

                    @if($preview['receipt_status'] === 'Sent')
                        <p class="text-danger mb-2">A receipt was already emailed to the tenant. It cannot be taken back.</p>
                    @elseif($preview['receipt_status'] === 'Queued')
                        <p class="text-danger mb-2">A receipt is waiting to be emailed to the tenant.</p>
                    @endif

                    <form method="POST" action="{{ route('tenant.payments.recall.store', $preview['allocation_id']) }}" class="mt-3" onsubmit="this.querySelector('button').disabled = true;">
                        @csrf
                        <label for="reason" class="form-label">Reason for the recall</label>
                        <textarea class="form-control @error('reason') is-invalid @enderror" id="reason" name="reason" rows="2" maxlength="500" required {{ $preview['blockers'] ? 'disabled' : '' }}>{{ old('reason') }}</textarea>
                        @error('reason')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <button type="submit" class="btn btn-danger mt-3" {{ $preview['blockers'] ? 'disabled' : '' }}>Confirm recall</button>
                        <a class="btn btn-light mt-3" href="{{ route('tenant.payments.index') }}">Cancel</a>
                    </form>
                </div>
            </section>
        @endif
    </div>
</div>
@endsection
