<section class="card">
    <div class="card-header"><h5 class="mb-0">Recall KES {{ number_format($preview['amount'], 2) }} from {{ count($preview['invoices']) === 1 ? 'invoice ' . $preview['invoices'][0]['reference'] : count($preview['invoices']) . ' invoices' }}</h5></div>
    <div class="card-body">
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

        <h6>{{ $preview['blockers'] ? 'Invoices this payment is on' : 'Invoices that open again' }}</h6>
        <div class="table-responsive">
            <table class="table table-sm">
                <thead>
                    <tr><th scope="col">Invoice</th><th scope="col">Narration</th><th scope="col" class="text-end">On it</th><th scope="col" class="text-end">Balance now</th><th scope="col" class="text-end">Balance after</th><th scope="col">Status after</th></tr>
                </thead>
                <tbody>
                    @foreach($preview['invoices'] as $invoice)
                        <tr>
                            <td>{{ $invoice['reference'] }}</td>
                            <td>{{ $invoice['narration'] }}</td>
                            <td class="text-end">KES {{ number_format($invoice['amount'], 2) }}</td>
                            <td class="text-end">KES {{ number_format($invoice['balance_now'], 2) }}</td>
                            <td class="text-end">{{ $preview['blockers'] ? '-' : 'KES ' . number_format($invoice['balance_after'], 2) }}</td>
                            <td>{{ $preview['blockers'] ? '-' : $invoice['status_after'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if(!$preview['blockers'])
            <h6 class="mt-3">Entries that will be posted, dated today</h6>
            <ul>
                <li>Tenant ledger: debits of KES {{ number_format($preview['amount'], 2) }}</li>
                @foreach($preview['journal'] as $line)
                    <li>GL: {{ $line['type'] }} {{ $line['account'] }}, KES {{ number_format($line['amount'], 2) }}</li>
                @endforeach
            </ul>

            <form method="POST" action="{{ route('tenant.payments.recall.store', $preview['payment_id']) }}" class="mt-3" onsubmit="this.querySelector('button').disabled = true;">
                @csrf
                <label for="recall-reason" class="form-label">Reason for the recall</label>
                <textarea class="form-control @error('reason') is-invalid @enderror" id="recall-reason" name="reason" rows="2" maxlength="500" required>{{ old('reason') }}</textarea>
                @error('reason')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
                <button type="submit" class="btn btn-danger mt-3">Confirm recall</button>
                <p class="text-muted small mt-2 mb-0">To move this payment to another unit, recall it first, then move it on Payment Allocations.</p>
            </form>
        @endif
    </div>
</section>
