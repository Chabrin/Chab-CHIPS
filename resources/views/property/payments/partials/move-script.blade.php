<script>
    $(function() {
        const moveUrl = '{{ url('/tenant/payments/move') }}';
        let amount = '';
        let shown = null;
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

        // The page shows this form for whichever payment is chosen under Allocate by hand
        window.moveCard = {
            hide: () => $('#move-card').prop('hidden', true),
            show: (payment, move) => {
                if (!move) return;

                if (shown !== payment.id) {
                    // The reason typed, and why a move was refused, belong to the payment they were about
                    if (shown !== null) {
                        $('#move-reason').val('');
                        $('#move-errors').remove();
                    }
                    shown = payment.id;
                    picked.client = picked.property = picked.lease = null;
                    ended.prop('checked', false);
                    reset(client, false);
                    reset(property, true);
                    reset(lease, true);
                }

                amount = Number(payment.amount).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                $('#move-title').text('Move KES ' + amount + ' to another unit');
                $('#move-refusals').empty().append(move.refusals.map(reason => $('<li>').text(reason)));
                $('#move-refused').prop('hidden', !move.refusals.length);
                $('#move-form').prop('hidden', move.refusals.length > 0).attr('action', moveUrl + '/' + payment.id);
                refresh();
                $('#move-card').prop('hidden', false);
            }
        };
    });
</script>
