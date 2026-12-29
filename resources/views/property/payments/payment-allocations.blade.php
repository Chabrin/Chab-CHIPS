@extends('layouts.main')

@section('styles')
<link rel="stylesheet" href="{{ asset('assets/css/chabrin.css') }}">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
<style>
    .info-alert {
        background-color: #e3f2fd;
        border-left: 4px solid #2196F3;
        padding: 15px;
        border-radius: 4px;
        margin-bottom: 20px;
    }

    /* Custom styles for SweetAlert2 bluish theme */
    .swal2-bluish {
        border-radius: 12px !important;
        font-family: 'Roboto', Arial, sans-serif !important;
    }

    .swal2-bluish-btn {
        background: #2196F3 !important;
        color: #fff !important;
        border: 1px solid #2196F3 !important;
        border-radius: 8px !important;
        font-weight: 600 !important;
        font-family: 'Roboto', Arial, sans-serif !important;
        font-size: 1rem !important;
        padding: 0.5em 1.5em !important;
        display: flex !important;
        align-items: center !important;
        gap: 4px !important;
    }

    .swal2-bluish-btn:hover {
        background: #1769aa !important;
        border-color: #1769aa !important;
    }

    .filter-section {
        background-color: #f8f9fa;
        padding: 15px;
        border-radius: 8px;
        margin-bottom: 20px;
    }
</style>
@endsection

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <!-- Payment Allocations Card -->
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center">
                        <h5 class="mb-0">Payment to Invoice Matching</h5>
                    </div>
                    <div class="card-body">
                        <!-- Info Alert -->
                        <div class="info-alert">
                            <div class="d-flex align-items-start">
                                <span class="material-symbols-outlined me-2" style="color: #2196F3;">info</span>
                                <div>
                                    <strong>Automatic Payment Allocation</strong>
                                    <p class="mb-0 mt-1">This process automatically matches all unallocated payments to their corresponding invoices across all properties in the system. The system processes payments in chronological order and allocates them to outstanding invoices.</p>
                                </div>
                            </div>
                        </div>

                        <!-- Action Button -->
                        @permission('create_invoices')
                        <button type="button" class="btn btn-primary" id="match-payments-btn">
                            <span class="material-symbols-outlined align-middle" style="font-size: 18px;">sync</span>
                            Match Payments to Invoices
                        </button>
                        @endpermission
                    </div>
                </div>

                @permission('create_invoices|recall_tenant_payments')
                <div class="card" id="unapplied-card">
                    <div class="card-header"><h5 class="mb-0">Allocate by hand</h5></div>
                    <div class="card-body">
                        <p>Payments that still have money on them. Choose one to put it on an invoice of your choice.
                            @permission('recall_tenant_payments') A payment that is on no invoice can also be moved to another unit. @endpermission</p>
                        <div class="table-responsive">
                            <table class="display w-100" id="unapplied-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Payment date</th>
                                        <th scope="col">Receipt</th>
                                        <th scope="col">Reference</th>
                                        <th scope="col">Tenant</th>
                                        <th scope="col">Unit</th>
                                        <th scope="col" class="text-end">Paid in</th>
                                        <th scope="col" class="text-end">Unallocated</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="card" id="invoices-card" hidden>
                    <div class="card-header"><h5 class="mb-0" id="invoices-title"></h5></div>
                    <div class="card-body">
                        <p class="text-muted" id="invoices-empty" hidden>This tenant has no open invoice for this payment.</p>
                        <div class="table-responsive">
                            <table class="table table-sm w-100">
                                <thead>
                                    <tr>
                                        <th scope="col">Invoice</th>
                                        <th scope="col">Narration</th>
                                        <th scope="col">Unit</th>
                                        <th scope="col">Due</th>
                                        <th scope="col" class="text-end">Invoice total</th>
                                        <th scope="col" class="text-end">Balance</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="invoices-body"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                @permission('recall_tenant_payments')
                    @include('property.payments.partials.move')
                @endpermission
                @endpermission
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
@permission('recall_tenant_payments')
    @include('property.payments.partials.move-script')
@endpermission
@permission('create_invoices|recall_tenant_payments')
<script>
    $(function() {
        const paymentsUrl = '{{ route("ajax.payment.allocations.payments") }}';
        const baseUrl = '{{ url("/ajax/payment/allocations") }}';
        const text = $.fn.dataTable.render.text();
        const money = value => Number(value || 0).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const amount = (value, type) => type === 'display' ? money(value) : Number(value);
        const day = value => (value || '').slice(0, 10);
        const problem = xhr => (xhr.responseJSON && xhr.responseJSON.message) || 'Something went wrong. Please try again.';
        const mayMove = @permission('recall_tenant_payments') true @else false @endpermission;
        // Only the answer for the payment chosen last is shown, so the move form can never be for another one
        let asked = 0;
        // The payment page links here with the payment it has just freed, and a refused move comes back to it
        let wanted = Number(new URLSearchParams(window.location.search).get('payment')) || null;

        const table = $('#unapplied-table').DataTable({
            columns: [
                { data: 'payment_date', render: (value, type) => type === 'display' ? text.display(day(value)) : day(value) },
                { data: 'receipt_number', defaultContent: '', render: text },
                { data: 'reference', defaultContent: '', render: text },
                { data: 'tenant', defaultContent: '', render: text },
                { data: 'unit', defaultContent: '', render: text },
                { data: 'amount', className: 'text-end', render: amount },
                { data: 'unallocated', className: 'text-end', render: amount },
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    // Only a payment on no invoice can be moved
                    render: (value, type, row) => '<button type="button" class="btn btn-primary btn-sm text-nowrap choose-payment">' + (mayMove && Number(row.unallocated) === Number(row.amount) ? 'Allocate or move' : 'Allocate') + '</button>'
                }
            ],
            order: [[0, 'desc']],
            language: { emptyTable: 'Every payment is fully allocated.' }
        });

        function loadPayments() {
            $.getJSON(paymentsUrl).done(function(response) {
                table.clear().rows.add(response.payments).draw();

                if (wanted) {
                    const payment = response.payments.find(row => row.id === wanted);
                    wanted = null;
                    if (payment) showInvoices(payment);
                }
            }).fail(xhr => toastr.error(problem(xhr)));
        }

        function cell(row, value, className) {
            $('<td>').addClass(className || '').text(value ?? '').appendTo(row);
        }

        function showInvoices(payment) {
            const body = $('#invoices-body').empty();
            const ticket = ++asked;
            history.replaceState(null, '', window.location.pathname + '?payment=' + payment.id);
            window.moveCard?.hide();
            $('#invoices-title').text('Allocate KES ' + money(payment.unallocated) + ' from ' + (payment.receipt_number || payment.reference) + ' (' + (payment.tenant || '') + ')');

            $.getJSON(baseUrl + '/' + payment.id + '/invoices').done(function(response) {
                if (ticket !== asked) return;

                body.empty();
                response.invoices.forEach(function(invoice) {
                    const row = $('<tr>').appendTo(body);
                    cell(row, invoice.reference_number);
                    cell(row, invoice.narration);
                    cell(row, invoice.unit);
                    cell(row, day(invoice.date_due));
                    cell(row, money(invoice.total_amount), 'text-end');
                    cell(row, money(invoice.current_balance), 'text-end');
                    const action = $('<td>').appendTo(row);
                    if (invoice.agrees) {
                        $('<button type="button" class="btn btn-success btn-sm">Put it here</button>')
                            .on('click', function() { apply(payment, invoice, this); })
                            .appendTo(action);
                    } else {
                        action.addClass('text-muted').text('Allocation records disagree with this balance');
                    }
                });
                $('#invoices-empty').prop('hidden', response.invoices.length > 0);
                window.moveCard?.show(payment, response.move);
                $('#invoices-card').prop('hidden', false)[0].scrollIntoView({ behavior: 'smooth' });
            }).fail(xhr => toastr.error(problem(xhr)));
        }

        function apply(payment, invoice, button) {
            const value = Math.min(Number(payment.unallocated), Number(invoice.current_balance));
            if (!confirm('Allocate KES ' + money(value) + ' to invoice ' + invoice.reference_number + '?')) return;

            button.disabled = true;
            $.ajax({ url: baseUrl + '/' + payment.id + '/apply', method: 'POST', data: { invoice_id: invoice.id, _token: '{{ csrf_token() }}' } })
                .done(function(response) {
                    toastr.success(response.message);
                    $('#invoices-card').prop('hidden', true);
                    window.moveCard?.hide();
                    loadPayments();
                })
                .fail(function(xhr) {
                    button.disabled = false;
                    toastr.error(problem(xhr));
                });
        }

        $('#unapplied-table tbody').on('click', '.choose-payment', function() {
            showInvoices(table.row($(this).closest('tr')).data());
        });

        loadPayments();
    });
</script>
@endpermission
<script>
    $(document).ready(function() {
        // Match payments button
        $('#match-payments-btn').on('click', function() {
            // Confirm before processing
            Swal.fire({
                icon: 'question',
                title: '<span style="font-family:Roboto,Arial,sans-serif;font-weight:600;font-size:1.1rem;letter-spacing:0.5px;display:flex;align-items:center;"><span class="material-symbols-outlined" style="color:#2196F3;font-size:1.5em;margin-right:6px;vertical-align:middle;">help</span>Confirm Allocation</span>',
                html: '<span style="font-family:Roboto,Arial,sans-serif;font-size:1rem;">Are you sure you want to process all unallocated payments?<br><br>This will automatically match unallocated payments to their corresponding invoices.</span>',
                showCancelButton: true,
                confirmButtonText: '<span style="display:flex;align-items:center;"><span class="material-symbols-outlined" style="font-size:1.2em;margin-right:4px;vertical-align:middle;">check_circle</span>Yes, Process</span>',
                cancelButtonText: '<span style="display:flex;align-items:center;"><span class="material-symbols-outlined" style="font-size:1.2em;margin-right:4px;vertical-align:middle;">cancel</span>Cancel</span>',
                customClass: {
                    popup: 'swal2-bluish',
                    confirmButton: 'swal2-bluish-btn',
                    cancelButton: 'btn btn-secondary'
                },
                buttonsStyling: false,
                allowOutsideClick: false
            }).then((result) => {
                if (result.isConfirmed) {
                    processPaymentAllocations();
                }
            });
        });

        function processPaymentAllocations() {
            // Show processing alert
            Swal.fire({
                title: '<span style="font-family:Roboto,Arial,sans-serif;font-weight:600;">Processing Payment Allocations</span>',
                html: '<span style="font-family:Roboto,Arial,sans-serif;">Please wait while we match payments to invoices...</span>',
                allowOutsideClick: false,
                allowEscapeKey: false,
                allowEnterKey: false,
                showConfirmButton: false,
                didOpen: () => {
                    Swal.showLoading();
                }
            });

            // Build request data
            let requestData = {
                _token: '{{ csrf_token() }}'
            };

            // Submit the request
            $.ajax({
                url: '{{ route("payments.process") }}',
                method: 'POST',
                data: requestData,
                success: function(response) {
                    if (response.success) {
                        // Build detailed result message
                        let errorHtml = '';
                        if (response.results.errors && response.results.errors.length > 0) {
                            errorHtml = '<div class="mt-3" style="font-size: 0.9rem; text-align: left; max-height: 200px; overflow-y: auto; border: 1px solid #ffc107; padding: 10px; border-radius: 4px; background-color: #fff9e6;">';
                            errorHtml += '<strong style="color: #ff9800;">⚠ Errors Encountered:</strong><br>';
                            response.results.errors.forEach(function(error) {
                                errorHtml += `<small>• Payment ${error.payment_ref || error.payment_id}: ${error.error}</small><br>`;
                            });
                            errorHtml += '</div>';
                        }

                        Swal.fire({
                            icon: response.results.errors && response.results.errors.length > 0 ? 'warning' : 'success',
                            title: '<span style="font-family:Roboto,Arial,sans-serif;font-weight:600;font-size:1.1rem;letter-spacing:0.5px;display:flex;align-items:center;"><span class="material-symbols-outlined" style="color:#2196F3;font-size:1.5em;margin-right:6px;vertical-align:middle;">check_circle</span>Processing Complete!</span>',
                            html: `<span style="font-family:Roboto,Arial,sans-serif;font-size:1rem;">
                                <div style="text-align: left;">
                                    <div style="margin-bottom: 10px;"><strong>📊 Allocation Summary:</strong></div>
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#2196F3;font-size:1.2em;margin-right:4px;">payments</span>
                                        <span><strong>Payments Processed:</strong> ${response.results.payments_processed}</span>
                                    </div>
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#2196F3;font-size:1.2em;margin-right:4px;">link</span>
                                        <span><strong>Allocations Created:</strong> ${response.results.allocations_created}</span>
                                    </div>
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#4caf50;font-size:1.2em;margin-right:4px;">task_alt</span>
                                        <span><strong>Invoices Fully Cleared:</strong> ${response.results.invoices_cleared}</span>
                                    </div>
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#ff9800;font-size:1.2em;margin-right:4px;">schedule</span>
                                        <span><strong>Invoices Partially Cleared:</strong> ${response.results.invoices_partial}</span>
                                    </div>
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#9c27b0;font-size:1.2em;margin-right:4px;">cached</span>
                                        <span><strong>Returns Updated:</strong> ${response.results.returns_updated}</span>
                                    </div>
                                    ${response.results.errors && response.results.errors.length > 0 ? `
                                    <div style="display: flex; align-items: center; margin-bottom: 5px;">
                                        <span class="material-symbols-outlined" style="color:#f44336;font-size:1.2em;margin-right:4px;">error</span>
                                        <span><strong>Errors:</strong> ${response.results.errors.length}</span>
                                    </div>
                                    ` : ''}
                                </div>
                                ${errorHtml}
                            </span>`,
                            allowOutsideClick: false,
                            confirmButtonText: '<span style="display:flex;align-items:center;"><span class="material-symbols-outlined" style="font-size:1.2em;margin-right:4px;vertical-align:middle;">done</span>OK</span>',
                            customClass: {
                                popup: 'swal2-bluish',
                                confirmButton: 'swal2-bluish-btn'
                            },
                            buttonsStyling: false,
                            width: '600px'
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: '<span style="font-family:Roboto,Arial,sans-serif;font-weight:600;">Processing Failed</span>',
                            html: `<span style="font-family:Roboto,Arial,sans-serif;">${response.message || 'Failed to process payment allocations'}</span>`,
                            allowOutsideClick: false,
                            confirmButtonText: '<span style="display:flex;align-items:center;"><span class="material-symbols-outlined" style="font-size:1.2em;margin-right:4px;vertical-align:middle;">done</span>OK</span>',
                            customClass: {
                                popup: 'swal2-bluish',
                                confirmButton: 'swal2-bluish-btn'
                            },
                            buttonsStyling: false
                        });
                    }
                },
                error: function(xhr) {
                    let errorMessage = 'Failed to process payment allocations. Please try again.';

                    if (xhr.responseJSON && xhr.responseJSON.message) {
                        errorMessage = xhr.responseJSON.message;
                    }

                    Swal.fire({
                        icon: 'error',
                        title: '<span style="font-family:Roboto,Arial,sans-serif;font-weight:600;">Error</span>',
                        html: `<span style="font-family:Roboto,Arial,sans-serif;">${errorMessage}</span>`,
                        allowOutsideClick: false,
                        confirmButtonText: '<span style="display:flex;align-items:center;"><span class="material-symbols-outlined" style="font-size:1.2em;margin-right:4px;vertical-align:middle;">done</span>OK</span>',
                        customClass: {
                            popup: 'swal2-bluish',
                            confirmButton: 'swal2-bluish-btn'
                        },
                        buttonsStyling: false
                    });
                }
            });
        }
    });
</script>
@endsection