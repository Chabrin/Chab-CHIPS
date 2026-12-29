@extends('layouts.main')

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <p class="mb-2"><a href="{{ route('tenant.payments.index') }}">&larr; Back to Tenant Payments</a></p>

        @if($history->isNotEmpty())
            <section class="card">
                <div class="card-header"><h5 class="mb-0">Moves of this payment</h5></div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr><th scope="col">Reference</th><th scope="col">From</th><th scope="col">To</th><th scope="col" class="text-end">Amount</th><th scope="col">Put on</th><th scope="col">By</th><th scope="col">When</th><th scope="col">Reason</th></tr>
                            </thead>
                            <tbody>
                                @foreach($history as $move)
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
                </div>
            </section>
        @endif

        @if($preview['on_invoices'])
            <div class="alert alert-info" role="status">
                This payment is on invoices. To move it again, <a href="{{ route('tenant.payments.recall', $preview['payment_id']) }}">recall it</a> first.
            </div>
        @else
            @if($preview['blockers'])
                <div class="alert alert-danger" role="alert">
                    <strong>This payment cannot be moved.</strong>
                    <ul class="mb-0">
                        @foreach($preview['blockers'] as $blocker)
                            <li>{{ $blocker }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <section class="card">
                <div class="card-header"><h5 class="mb-0">Move KES {{ number_format($preview['amount'], 2) }} to another unit</h5></div>
                <div class="card-body">
                    <table class="table table-sm w-auto">
                        <tr><th scope="row">Receipt</th><td>{{ $preview['receipt_number'] ?: '-' }}</td></tr>
                        <tr><th scope="row">Reference</th><td>{{ $preview['reference'] ?: '-' }}</td></tr>
                        <tr><th scope="row">Date</th><td>{{ $preview['date'] }}</td></tr>
                        <tr><th scope="row">Now with</th><td>{{ $preview['tenant'] ?? '-' }}, unit {{ $preview['unit'] ?? '-' }} &middot; {{ $preview['property'] ?? '-' }}</td></tr>
                    </table>

                    @if($preview['receipt_status'] === 'Sent')
                        <p class="text-danger">A receipt was already emailed to {{ $preview['tenant'] ?? 'the tenant' }}. It cannot be taken back, and none is sent to the new tenant.</p>
                    @elseif($preview['receipt_status'] === 'Queued')
                        <p class="text-danger">A receipt for this payment is waiting to be emailed.</p>
                    @endif

                    @if(!$preview['blockers'])
                        @if($errors->any())
                            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
                        @endif

                        <form method="POST" action="{{ route('tenant.payments.move.store', $preview['payment_id']) }}" id="move-form">
                            @csrf
                            <input type="hidden" name="unit_id" id="move-unit-id">
                            <input type="hidden" name="lease_id" id="move-lease-id">

                            <div class="row g-3">
                                <div class="col-lg-4">
                                    <label for="move-client" class="form-label">Landlord</label>
                                    <select id="move-client" class="form-select"><option></option></select>
                                </div>
                                <div class="col-lg-4">
                                    <label for="move-property" class="form-label">Property</label>
                                    <select id="move-property" class="form-select" disabled><option></option></select>
                                </div>
                                <div class="col-lg-4">
                                    <label for="move-lease" class="form-label">Unit and tenant</label>
                                    <select id="move-lease" class="form-select" disabled><option></option></select>
                                    <label class="form-check mt-1">
                                        <input type="checkbox" class="form-check-input" id="move-ended">
                                        <span class="form-check-label small">Include ended leases</span>
                                    </label>
                                </div>
                            </div>

                            <label for="reason" class="form-label mt-3">Reason for the move</label>
                            <textarea class="form-control" id="reason" name="reason" rows="2" maxlength="500" required>{{ old('reason') }}</textarea>

                            <p class="mt-3 mb-2" id="move-summary" role="status">Choose the landlord, the property and then the unit and tenant.</p>
                            <button type="submit" class="btn btn-danger" id="move-confirm" disabled>Confirm move</button>
                            <a class="btn btn-light" href="{{ route('tenant.payments.index') }}">Cancel</a>
                        </form>
                    @endif
                </div>
            </section>
        @endif
    </div>
</div>
@endsection

@section('scripts')
@if(!$preview['on_invoices'] && !$preview['blockers'])
<script>
    $(function() {
        const amount = @json(number_format($preview['amount'], 2));
        const urls = {
            client: '{{ route('ajax.tenant.payments.move.clients') }}',
            property: '{{ route('ajax.tenant.payments.move.properties') }}',
            lease: '{{ route('ajax.tenant.payments.move.leases') }}'
        };
        const picked = { client: null, property: null, lease: null };
        const client = $('#move-client');
        const property = $('#move-property');
        const lease = $('#move-lease');
        const ended = $('#move-ended');
        const confirmButton = $('#move-confirm');

        const withReference = (name, reference) => name + (reference ? ' (' + reference + ')' : '');
        const labels = {
            client: row => withReference(row.names, row.reference),
            property: row => withReference(row.name, row.reference),
            lease: row => row.unit_code + ' \u00b7 ' + row.tenant + (row.status === 'Active' ? '' : ' (' + row.status + ')')
        };
        const params = {
            client: () => ({}),
            property: () => ({ client_id: picked.client ? picked.client.id : 0 }),
            lease: () => ({ property_id: picked.property ? picked.property.id : 0, include_ended: ended.is(':checked') ? 1 : 0 })
        };

        function dropdown(select, kind, placeholder) {
            select.select2({
                width: '100%',
                placeholder: placeholder,
                allowClear: true,
                ajax: {
                    url: urls[kind],
                    dataType: 'json',
                    delay: 250,
                    cache: false,
                    data: typed => Object.assign({ q: typed.term || '' }, params[kind]()),
                    processResults: response => {
                        const items = response.data.map(row => ({ id: row.id, text: labels[kind](row), row: row }));
                        if (response.total > response.data.length) {
                            items.push({ id: '', text: 'Showing the first ' + response.data.length + ' of ' + response.total + '. Type to narrow the list.', disabled: true });
                        }
                        return { results: items };
                    }
                }
            });
        }

        function reset(select, disabled) {
            select.empty().append('<option></option>').val(null).trigger('change').prop('disabled', disabled);
        }

        function refresh() {
            const chosen = picked.lease;
            $('#move-unit-id').val(chosen ? chosen.unit_id : '');
            $('#move-lease-id').val(chosen ? chosen.id : '');
            confirmButton.prop('disabled', !chosen);
            $('#move-summary').text(chosen
                ? 'KES ' + amount + ' moves to ' + chosen.tenant + ', unit ' + chosen.unit_code + '. It goes on their unpaid invoices at once, oldest month first and bills before rent. Anything left over stays as their credit.'
                : 'Choose the landlord, the property and then the unit and tenant.');
        }

        dropdown(client, 'client', 'Search by name or reference');
        dropdown(property, 'property', 'Search by property name or reference');
        dropdown(lease, 'lease', 'Search by unit or tenant');

        client.on('select2:select', function(event) {
            picked.client = event.params.data.row;
            picked.property = picked.lease = null;
            reset(property, false);
            reset(lease, true);
            refresh();
        }).on('select2:clear', function() {
            picked.client = picked.property = picked.lease = null;
            reset(property, true);
            reset(lease, true);
            refresh();
        });

        property.on('select2:select', function(event) {
            picked.property = event.params.data.row;
            picked.lease = null;
            reset(lease, false);
            refresh();
        }).on('select2:clear', function() {
            picked.property = picked.lease = null;
            reset(lease, true);
            refresh();
        });

        lease.on('select2:select', function(event) {
            picked.lease = event.params.data.row;
            refresh();
        }).on('select2:clear', function() {
            picked.lease = null;
            refresh();
        });

        ended.on('change', function() {
            if (!this.checked && picked.lease && picked.lease.status !== 'Active') {
                picked.lease = null;
                reset(lease, false);
                refresh();
            }
        });

        $('#move-form').on('submit', function() {
            confirmButton.prop('disabled', true);
        });
    });
</script>
@endif
@endsection
