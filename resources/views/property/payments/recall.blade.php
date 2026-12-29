@extends('layouts.main')

@section('content')
@php
    $free = $payment['amount'] - $payment['allocated'];
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <p class="mb-2"><a href="{{ route('tenant.payments.index') }}">&larr; Back to Tenant Payments</a></p>

        <section class="card">
            <div class="card-header"><h5 class="mb-0">Payment {{ $payment['receipt_number'] ?: $payment['reference'] }}</h5></div>
            <div class="card-body">
                <div class="row g-4">
                    <div class="col-lg-6">
                        <table class="table table-sm mb-0">
                            <tr><th scope="row">Reference</th><td>{{ $payment['reference'] ?: '-' }}</td></tr>
                            <tr><th scope="row">Date</th><td>{{ $payment['date'] }}</td></tr>
                            <tr><th scope="row">Tenant</th><td>{{ $payment['tenant'] ?? '-' }}</td></tr>
                            <tr><th scope="row">Unit</th><td>{{ $payment['unit'] ?? '-' }} &middot; {{ $payment['property'] ?? '-' }}</td></tr>
                        </table>
                    </div>
                    <div class="col-lg-6">
                        <table class="table table-sm mb-0">
                            <tr><th scope="row">Paid in</th><td>KES {{ number_format($payment['amount'], 2) }}</td></tr>
                            <tr><th scope="row">On invoices</th><td>KES {{ number_format($payment['allocated'], 2) }}</td></tr>
                            <tr><th scope="row">Free</th><td>KES {{ number_format($free, 2) }}</td></tr>
                        </table>
                    </div>
                </div>

                @if($payment['receipt_status'] === 'Sent')
                    <p class="text-danger mt-3 mb-0">A receipt was already emailed for this payment. It cannot be taken back, and no new one is sent.</p>
                @elseif($payment['receipt_status'] === 'Queued')
                    <p class="text-danger mt-3 mb-0">A receipt for this payment is waiting to be emailed.</p>
                @endif
            </div>
        </section>

        @includeWhen($preview, 'property.payments.partials.recall')

        @if($awaitsAllocation)
            <section class="card">
                <div class="card-header"><h5 class="mb-0">KES {{ number_format($free, 2) }} is not on any invoice</h5></div>
                <div class="card-body">
                    <p>{{ $payment['on_invoices'] ? 'Put it on an invoice on Payment Allocations.' : 'Put it on an invoice, or move it to another unit, on Payment Allocations.' }}</p>
                    <a class="btn btn-primary" href="{{ route('payment.allocations.page', ['payment' => $payment['payment_id']]) }}">{{ $payment['on_invoices'] ? 'Allocate the rest' : 'Allocate or move this payment' }}</a>
                </div>
            </section>
        @endif

        @includeWhen($recalls->isNotEmpty() || $moves->isNotEmpty(), 'property.payments.partials.history')
    </div>
</div>
@endsection
