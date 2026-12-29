@php
    $free = $payment['amount'] - $payment['allocated'];
@endphp
<section class="card">
    <div class="card-header"><h5 class="mb-0">Allocate the free KES {{ number_format($free, 2) }} to an invoice</h5></div>
    <div class="card-body">
        @if($invoices->isEmpty())
            <p class="mb-0">{{ $payment['tenant'] ?? 'This tenant' }} has no unpaid invoice with this landlord.</p>
        @else
            <div class="table-responsive" style="max-height:24rem;">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr><th scope="col">Invoice</th><th scope="col">Narration</th><th scope="col">Unit</th><th scope="col">Due</th><th scope="col" class="text-end">Owing</th><th scope="col" class="text-end">Will take</th><th scope="col"></th></tr>
                    </thead>
                    <tbody>
                        @foreach($invoices as $invoice)
                            <tr>
                                <td>{{ $invoice->reference_number }}</td>
                                <td>{{ $invoice->narration }}</td>
                                <td>{{ $invoice->unit ?? '-' }}</td>
                                <td class="text-nowrap">{{ $invoice->date_due ? \Carbon\Carbon::parse($invoice->date_due)->format('d M Y') : '-' }}</td>
                                <td class="text-end text-nowrap">KES {{ number_format($invoice->current_balance, 2) }}</td>
                                <td class="text-end text-nowrap">KES {{ number_format(min($free, $invoice->current_balance), 2) }}</td>
                                <td class="text-end">
                                    @if($invoice->agrees)
                                        <form method="POST" action="{{ route('tenant.payments.recall.allocate', $payment['payment_id']) }}" data-question="Allocate KES {{ number_format(min($free, $invoice->current_balance), 2) }} to invoice {{ $invoice->reference_number }}?" onsubmit="if (!confirm(this.dataset.question)) return false; this.querySelector('button').disabled = true;">
                                            @csrf
                                            <input type="hidden" name="invoice_id" value="{{ $invoice->id }}">
                                            <button type="submit" class="btn btn-outline-primary btn-sm">Allocate</button>
                                        </form>
                                    @else
                                        <span class="small text-muted">Its records do not agree with its balance</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
