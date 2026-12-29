    @if(count($arrears ?? []))
    <div class="row justify-content-end mt-3">
        <section class="col-lg-9 col-xl-8" aria-label="Arrears details">
            <div class="border rounded p-3">
                <h6 class="mb-3">Arrears details</h6>
                <table class="table table-sm mb-0">
                    <thead><tr><th>Date</th><th>Details</th><th>Room</th><th class="text-end">Amount</th></tr></thead>
                    <tbody>
                        @foreach($arrears as $row)
                        <tr><td>{{ $row['date'] }}</td><td>{{ $row['details'] }}</td><td>{{ $row['room'] }}</td><td class="text-end statement-amount">{{ number_format($row['amount'], 2) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr class="fw-bold"><td colspan="3">Total</td><td class="text-end statement-amount">{{ number_format(array_sum(array_column($arrears, 'amount')), 2) }}</td></tr></tfoot>
                </table>
            </div>
        </section>
    </div>
    @endif
