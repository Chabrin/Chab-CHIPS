@extends('layouts.main')

@section('styles')
<style>
#reconcile-table td, #reconcile-table th { font-size: 0.8rem; vertical-align: middle; }
#reconcile-table .return-code { font-family: monospace; font-size: 0.75rem; }
.reconcile-actions { white-space: nowrap; }
.reconcile-actions .btn { font-size: 0.75rem; }
</style>
@endsection

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">

                <div class="mb-3">
                    <h5 class="mb-0">Returns to Reconcile</h5>
                    <small class="text-muted">Approved returns that have no payment voucher yet. A return with expenses posted to the client account after it was generated is reconciled first; any other return goes straight to Create Voucher.</small>
                </div>

                <div class="card mb-3">
                    <div class="card-body py-2">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-2">
                                <label class="form-label mb-1">Year</label>
                                <select class="form-select form-select-sm" id="fYear">
                                    @foreach($years as $year)
                                    <option value="{{ $year }}" {{ $year == $currentYear ? 'selected' : '' }}>{{ $year }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label mb-1">Month</label>
                                <select class="form-select form-select-sm" id="fMonth">
                                    @for($m = 1; $m <= 12; $m++)
                                    <option value="{{ $m }}" {{ $m == $currentMonth ? 'selected' : '' }}>{{ date('F', mktime(0, 0, 0, $m, 1)) }}</option>
                                    @endfor
                                </select>
                            </div>
                            <div class="col-md-5">
                                <label class="form-label mb-1">Client, return or property</label>
                                <input type="text" class="form-control form-control-sm" id="fSearch" placeholder="Search" autocomplete="off">
                            </div>
                            <div class="col-md-3">
                                <button type="button" class="btn btn-primary btn-sm w-100" id="refreshBtn">
                                    <span class="material-symbols-outlined" style="font-size:16px; vertical-align:middle;">refresh</span> Refresh
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header card-no-border py-2">
                        <h6 class="mb-0">Returns without a voucher <span id="countBadge" class="badge badge-light-primary ms-1">0</span>
                            <small class="text-muted ms-2">Total net <strong id="totalNet">0.00</strong></small></h6>
                    </div>
                    <div class="card-body pt-0">
                        <div class="table-responsive custom-scrollbar">
                            <table class="display" id="reconcile-table" style="width:100%;">
                                <thead>
                                    <tr>
                                        <th>Client</th>
                                        <th>Return</th>
                                        <th>Property</th>
                                        <th>Period</th>
                                        <th class="text-end">Net balance</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(document).ready(function () {
    var canReconcile = @json((bool) $canReconcile);
    var canCreateVoucher = @json((bool) $canCreateVoucher);

    function esc(value) { return $('<div>').text(value == null ? '' : value).html(); }
    function money(n) { return Number(n).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

    function statusBadge(row) {
        if (row.needs_reconcile) {
            return '<span class="badge badge-light-warning">Needs reconcile (' + esc(row.late_count) + ', ' + money(row.late_total) + ')</span>';
        }
        var older = row.older_count > 0 ? '<div class="mt-1"><span class="badge badge-light-info">Older expenses on the account (' + esc(row.older_count) + ', ' + money(row.older_total) + ')</span></div>' : '';
        if (row.reconciled) {
            return '<span class="badge badge-light-success">Reconciled</span>' + older;
        }
        return '<span class="badge badge-light-primary">Ready</span>' + older;
    }

    // Each button sits in a span that carries the tooltip, because a disabled button does not show its own title
    function actionButtons(row) {
        // Reconcile is also open when older expenses are on the account, so they can be added to the return
        var reconcileOn = (row.needs_reconcile || row.older_count > 0) && canReconcile;
        var voucherOn = !row.needs_reconcile && canCreateVoucher;
        var reconcileWhy = !canReconcile ? 'You do not have permission to reconcile returns' : 'Nothing was posted to the client account after this return was generated, and no older expense is waiting';
        var voucherWhy = row.needs_reconcile ? 'Reconcile this return first: expenses were posted after it was generated' : 'You do not have permission to create vouchers';

        var reconcileBtn = reconcileOn
            ? '<a href="' + esc(row.reconcile_url) + '" class="btn btn-warning btn-sm">Reconcile</a>'
            : '<span title="' + esc(reconcileWhy) + '"><button type="button" class="btn btn-warning btn-sm" disabled>Reconcile</button></span>';
        var voucherBtn = voucherOn
            ? '<a href="' + esc(row.voucher_url) + '" class="btn btn-success btn-sm">Create voucher</a>'
            : '<span title="' + esc(voucherWhy) + '"><button type="button" class="btn btn-success btn-sm" disabled>Create voucher</button></span>';

        return '<div class="reconcile-actions d-flex gap-1">' + reconcileBtn + voucherBtn + '</div>';
    }

    var table = $('#reconcile-table').DataTable({
        data: [],
        columns: [
            { data: 'landlord_name', render: function (d, t, r) { return esc(d) + '<br><small class="text-muted">' + esc(r.landlord_code) + '</small>'; } },
            { data: 'return_code', render: function (d, t, r) {
                var html = '<span class="return-code">' + esc(d) + '</span>';
                if (r.is_master) {
                    html += ' <span class="badge bg-info text-dark">Merged</span>';
                    if (r.merged_properties) { html += '<br><small class="text-muted">' + esc(r.merged_properties) + '</small>'; }
                } else if (r.return_type && r.return_type !== 'MAINRETURN') {
                    html += '<br><small class="text-muted">' + esc(r.return_type) + '</small>';
                }
                return html;
            } },
            { data: 'property_name', render: function (d, t, r) { return r.is_master ? '<span class="text-muted">Merged properties</span>' : esc(d); } },
            { data: 'period', render: function (d) { return esc(d); } },
            { data: 'net_balance_raw', className: 'text-end', render: function (d, t) { return t === 'display' ? money(d) : d; } },
            { data: 'needs_reconcile', render: function (d, t, r) { return statusBadge(r); } },
            { data: null, orderable: false, render: function (d, t, r) { return actionButtons(r); } }
        ],
        order: [],
        pageLength: 25,
        searching: false,
        language: { emptyTable: 'No returns without a voucher for these filters', loadingRecords: 'Loading...' }
    });

    var loadToken = 0;

    function loadData() {
        var token = ++loadToken;
        $('#refreshBtn').prop('disabled', true);

        $.ajax({
            url: '{{ route("ajax.accounting.returns-to-reconcile.data") }}',
            type: 'GET',
            dataType: 'json',
            data: { year: $('#fYear').val(), month: $('#fMonth').val(), search: $('#fSearch').val() },
            success: function (r) {
                if (token !== loadToken) { return; }
                if (r.success) {
                    table.clear().rows.add(r.data).draw();
                    $('#countBadge').text(r.data.length);
                    var total = r.data.reduce(function (sum, row) { return sum + (parseFloat(row.net_balance_raw) || 0); }, 0);
                    $('#totalNet').text(money(total));
                } else {
                    toastr.error(r.message || 'Failed to load the returns');
                }
            },
            error: function (xhr) {
                if (token !== loadToken) { return; }
                toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to load the returns');
            },
            complete: function () {
                if (token === loadToken) { $('#refreshBtn').prop('disabled', false); }
            }
        });
    }

    var searchTimer = null;
    $('#fSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadData, 400);
    });
    $('#fSearch').on('keydown', function (e) { if (e.key === 'Enter') { clearTimeout(searchTimer); loadData(); } });
    $('#refreshBtn').on('click', loadData);
    $('#fYear, #fMonth').on('change', loadData);

    // The voucher page sends the user back here with the number of the voucher it has just created
    var created = new URLSearchParams(window.location.search).get('voucher');
    if (created) {
        toastr.success('Return voucher ' + created + ' created successfully.');
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, document.title, window.location.pathname);
        }
    }

    loadData();
});
</script>
@endsection
