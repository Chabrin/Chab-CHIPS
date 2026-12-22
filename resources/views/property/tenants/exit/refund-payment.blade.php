<section class="te-panel te-panel-body mb-3" id="exitRefund-{{ $refund->id }}" aria-labelledby="exit-refund-{{ $refund->id }}">
    <h2 id="exit-refund-{{ $refund->id }}">Deposit refund</h2>
    <div class="te-actions my-2">
        <strong>KES {{ number_format((float) $refund->refund_amount, 2) }}</strong>
        <span class="te-status {{ $refund->paid_at ? 'closed' : '' }}">{{ $refund->paymentStatusLabel() }}</span>
    </div>
    @if($refund->paid_at)
        <p>Paid on {{ $refund->paid_at->format('d M Y') }}@if($canAccounts && $refund->payment_reference) · {{ $refund->payment_reference }}@endif</p>
    @elseif($canAccounts && $tracksRefunds)
        <p class="mb-3">Record the payment here once the refund has been paid.</p>
        <form action="{{ route('reports.accounts.deposit-refunds.record-payment', $refund) }}" method="post" class="row g-3" data-case-action data-refund-payment>
            @csrf
            <div class="col-md-3">
                <label class="form-label" for="refundDate-{{ $refund->id }}">Paid date</label>
                <input id="refundDate-{{ $refund->id }}" class="form-control" type="date" name="paid_at" max="{{ now()->toDateString() }}" required>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="refundRef-{{ $refund->id }}">Payment reference</label>
                <input id="refundRef-{{ $refund->id }}" class="form-control" name="payment_reference" maxlength="120" required>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="refundVoucher-{{ $refund->id }}">Voucher number (optional)</label>
                <input id="refundVoucher-{{ $refund->id }}" class="form-control" name="voucher_number" maxlength="100">
            </div>
            <div class="col-12"><button class="btn btn-primary">Record Payment</button></div>
            <p class="text-danger mb-0" role="alert" data-case-error></p>
        </form>
    @elseif($canAccounts)
        <p>Install the tenant exit refund-payment migration to record payments here.</p>
    @endif
</section>
