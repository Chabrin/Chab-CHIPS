@extends('layouts.main')

@section('content')
<div class="page-body" style="padding-top:10px;">
<div class="container-fluid">

    <div class="d-flex align-items-center justify-content-between mb-3">
        <div>
            <h4 class="mb-0 fw-bold" style="color:#1a1a2e;">
                <span class="material-symbols-outlined align-middle me-1" style="font-size:22px;">currency_exchange</span>
                Deposit Refunds Report
            </h4>
        </div>
        <a href="{{ route('reports.index') }}" class="btn btn-sm btn-outline-secondary">
            <span class="material-symbols-outlined align-middle" style="font-size:14px;">arrow_back</span> All Reports
        </a>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <form id="filterForm">
                @csrf
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-2">
                        <label class="form-label form-label-sm mb-1">Exit Date From</label>
                        <input type="date" class="form-control form-control-sm" name="date_from" id="date_from">
                    </div>
                    <div class="col-12 col-md-2">
                        <label class="form-label form-label-sm mb-1">Exit Date To</label>
                        <input type="date" class="form-control form-control-sm" name="date_to" id="date_to">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label form-label-sm mb-1">Property</label>
                        <select class="form-select form-select-sm" name="property_id" id="property_id">
                            <option value="">All Properties</option>
                            @foreach($properties as $prop)
                                <option value="{{ $prop->id }}">{{ $prop->reference_number }} — {{ $prop->property_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-md-2">
                        <label for="payment_status" class="form-label form-label-sm mb-1">Payment Status</label>
                        <select class="form-select form-select-sm" name="payment_status" id="payment_status">
                            <option value="">All Statuses</option>
                            @foreach($statuses as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-md-auto d-flex gap-2">
                        <button type="submit" id="loadBtn" class="btn btn-primary btn-sm">
                            <span class="material-symbols-outlined align-middle" style="font-size:14px;">refresh</span> Load Report
                        </button>
                        <button type="button" id="exportBtn" class="btn btn-success btn-sm" disabled>
                            <span class="material-symbols-outlined align-middle" style="font-size:14px;">download</span> Export Excel
                        </button>
                    </div>
                </div>
            </form>

            <div id="resultsSection" class="mt-3">
                <span id="resultsInfo" class="text-muted d-block mb-2" style="font-size:0.82rem;"></span>
                <div class="table-responsive">
                    <table id="reportTable" class="table table-sm table-bordered table-hover mb-0" style="font-size:0.82rem;">
                        <thead style="background:#1a1a2e;color:#fff;">
                            <tr>
                                <th style="width:40px;">#</th>
                                <th>Exit Date</th>
                                <th>Tenant Name</th>
                                <th>Tenant Ref</th>
                                <th>Property</th>
                                <th>Unit</th>
                                <th class="text-end">Original Deposit (KES)</th>
                                <th class="text-end">Refund Amount (KES)</th>
                                <th>Payment Status</th>
                                <th>Approval / Record Date</th>
                                <th>Paid Date</th>
                                <th>Payment Reference</th>
                                <th>Voucher</th>
                                @if($canRecordPayments)
                                    <th>Action</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody id="reportBody"></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>
</div>

@if($canRecordPayments)
<div class="modal fade" id="paymentModal" tabindex="-1" aria-labelledby="paymentModalTitle" aria-hidden="true">
    <div class="modal-dialog">
        <form id="paymentForm" class="modal-content">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="paymentModalTitle">Record Refund Payment</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="paymentSummary" class="fw-semibold mb-3"></p>
                <p class="text-muted small">Enter the details from the payment you already made.</p>
                <div id="paymentError" class="alert alert-danger d-none" role="alert"></div>
                <div class="mb-3">
                    <label for="refundPaidDate" class="form-label">Paid Date</label>
                    <input type="date" class="form-control" id="refundPaidDate" name="paid_at" max="{{ now()->toDateString() }}" required>
                </div>
                <div class="mb-3">
                    <label for="refundPaymentReference" class="form-label">Bank, M-Pesa or Cheque Reference</label>
                    <input type="text" class="form-control" id="refundPaymentReference" name="payment_reference" maxlength="120" required>
                </div>
                <div>
                    <label for="refundVoucherNumber" class="form-label">Voucher Number (optional)</label>
                    <input type="text" class="form-control" id="refundVoucherNumber" name="voucher_number" maxlength="100">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Record Payment</button>
            </div>
        </form>
    </div>
</div>
@endif

<script src="{{ asset('assets/datatables/datatables.min.js') }}"></script>
<script>
$(function () {
    const LOAD_URL   = "{{ route('ajax.reports.accounts.deposit-refunds') }}";
    const EXPORT_URL = "{{ route('reports.accounts.deposit-refunds.export') }}";
    const text = $.fn.dataTable.render.text();
    const statusColours = {
        awaiting_payment: 'bg-warning text-dark',
        paid: 'bg-success',
        unverified: 'bg-secondary',
        no_refund: 'bg-light text-dark'
    };

    var reportDT = $('#reportTable').DataTable({
        processing: true,
        columns: [
            { data: null, orderable: false, render: function (d, t, r, m) { return m.row + 1; } },
            { data: 'exit_date' },
            { data: 'tenant_name', render: text },
            { data: 'tenant_ref', render: text },
            { data: 'property', render: text },
            { data: 'unit', render: text },
            { data: 'original_deposit', className: 'text-end' },
            { data: 'refund_amount', className: 'text-end' },
            {
                data: 'payment_status',
                render: function (d, t, r) {
                    return t === 'display'
                        ? $('<span>').addClass('badge ' + statusColours[r.payment_status_code]).text(d).prop('outerHTML')
                        : d;
                }
            },
            { data: 'approval_date' },
            { data: 'paid_date' },
            { data: 'payment_reference', render: text },
            {
                data: 'voucher_number',
                render: function (d, t, r) {
                    if (t !== 'display') return d;
                    return r.voucher_url
                        ? $('<a>').attr('href', r.voucher_url).text(d).prop('outerHTML')
                        : text.display(d);
                }
            },
            @if($canRecordPayments)
                {
                    data: 'record_payment_url',
                    orderable: false,
                    render: function (url) {
                        return url ? '<button type="button" class="btn btn-sm btn-outline-primary text-nowrap record-payment">Record Payment</button>' : '';
                    }
                },
            @endif
        ],
        order: [],
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
        language: { emptyTable: 'Apply filters and click Load Report.' }
    });

    $('#filterForm').on('submit', function (e) {
        e.preventDefault();
        var $btn = $('#loadBtn').prop('disabled', true)
                               .html('<span class="spinner-border spinner-border-sm me-1"></span> Loading...');
        $.ajax({
            url: LOAD_URL,
            type: 'POST',
            data: $(this).serialize(),
            success: function (res) {
                if (!res.success) { toastr.error(res.message || 'Failed to load report'); return; }
                reportDT.clear().rows.add(res.data).draw();
                $('#resultsInfo').text(res.count + ' record(s) found');
                $('#exportBtn').prop('disabled', false);
            },
            error: function () { toastr.error('Failed to load report'); },
            complete: function () {
                $btn.prop('disabled', false)
                    .html('<span class="material-symbols-outlined align-middle" style="font-size:14px;">refresh</span> Load Report');
            }
        });
    });

    @if($canRecordPayments)
        const paymentModal = new bootstrap.Modal(document.getElementById('paymentModal'));
        const $paymentForm = $('#paymentForm');
        const $paymentError = $('#paymentError');
        let paymentUrl;

        $('#reportTable').on('click', '.record-payment', function () {
            const row = reportDT.row($(this).closest('tr')).data();
            paymentUrl = row.record_payment_url;
            $paymentForm[0].reset();
            $paymentError.addClass('d-none').text('');
            $('#paymentSummary').text(row.tenant_name + ' (' + row.tenant_ref + ') - KES ' + row.refund_amount);
            paymentModal.show();
        });

        $paymentForm.on('submit', function (event) {
            event.preventDefault();
            const $submit = $paymentForm.find(':submit').prop('disabled', true);
            $paymentError.addClass('d-none').text('');

            $.ajax({
                url: paymentUrl,
                type: 'POST',
                data: $paymentForm.serialize(),
                dataType: 'json',
                success: function (response) {
                    toastr.success(response.message);
                    paymentModal.hide();
                    $('#filterForm').trigger('submit');
                },
                error: function (xhr) {
                    const response = xhr.responseJSON || {};
                    const errors = Object.values(response.errors || {}).flat();
                    $paymentError.text(errors.join(' ') || response.message || 'Could not record payment.').removeClass('d-none');
                },
                complete: function () {
                    $submit.prop('disabled', false);
                }
            });
        });
    @endif

    $('#exportBtn').on('click', function () {
        var $form = $('<form>', { method: 'POST', action: EXPORT_URL });
        $form.append($('#filterForm').find('input, select').clone());
        $('body').append($form);
        $form.submit();
        $form.remove();
    });
});
</script>
@endsection
