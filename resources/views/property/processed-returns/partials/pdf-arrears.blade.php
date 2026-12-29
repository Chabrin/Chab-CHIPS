    @if(count($arrears ?? []))
    <table class="txn" style="margin-top:14px;">
        <thead>
            <tr>
                <th style="width:14%;">ARREARS DETAILS: DATE</th>
                <th style="width:56%;">DETAILS</th>
                <th style="width:12%;">ROOM</th>
                <th class="r" style="width:18%;">AMOUNT</th>
            </tr>
        </thead>
        <tbody>
            @foreach($arrears as $row)
            <tr class="{{ $loop->even ? 'alt' : '' }}">
                <td>{{ $row['date'] }}</td>
                <td>{{ $row['details'] }}</td>
                <td>{{ $row['room'] }}</td>
                <td class="r">{{ $money($row['amount']) }}</td>
            </tr>
            @endforeach
            <tr class="totals">
                <td colspan="3">TOTAL ARREARS</td>
                <td class="r">{{ $money(array_sum(array_column($arrears, 'amount'))) }}</td>
            </tr>
        </tbody>
    </table>
    @endif
