<section class="card">
    <div class="card-header"><h5 class="mb-0">History of this payment</h5></div>
    <div class="card-body">
        @if($recalls->isNotEmpty())
            <h6>Recalls</h6>
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead>
                        <tr><th scope="col">Reference</th><th scope="col">Invoice</th><th scope="col" class="text-end">Amount</th><th scope="col">By</th><th scope="col">When</th><th scope="col">Reason</th></tr>
                    </thead>
                    <tbody>
                        @foreach($recalls as $record)
                            <tr>
                                <td><strong>{{ $record->reference }}</strong></td>
                                <td>{{ $record->invoice_reference }}</td>
                                <td class="text-end">KES {{ number_format($record->amount, 2) }}</td>
                                <td>{{ $record->recalled_by_name ?? 'user ' . $record->recalled_by }}</td>
                                <td>{{ \Carbon\Carbon::parse($record->created_at)->format('d M Y H:i') }}</td>
                                <td>{{ $record->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if($moves->isNotEmpty())
            <h6 class="mt-3">Moves</h6>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr><th scope="col">Reference</th><th scope="col">From</th><th scope="col">To</th><th scope="col" class="text-end">Amount</th><th scope="col">Put on</th><th scope="col">By</th><th scope="col">When</th><th scope="col">Reason</th></tr>
                    </thead>
                    <tbody>
                        @foreach($moves as $move)
                            <tr>
                                <td><strong>{{ $move->reference }}</strong></td>
                                <td>{{ $move->from_unit ?? '-' }} &middot; {{ $move->from_tenant ?? '-' }}</td>
                                <td>{{ $move->to_unit ?? '-' }} &middot; {{ $move->to_tenant ?? '-' }}</td>
                                <td class="text-end">KES {{ number_format($move->amount, 2) }}</td>
                                <td>{{ $move->invoices !== '' ? 'KES ' . number_format($move->allocated, 2) . ' on ' . $move->invoices : 'No invoice' }}</td>
                                <td>{{ $move->moved_by_name ?? 'user ' . $move->moved_by }}</td>
                                <td>{{ \Carbon\Carbon::parse($move->created_at)->format('d M Y H:i') }}</td>
                                <td>{{ $move->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>
