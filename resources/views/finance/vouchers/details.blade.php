@extends('layouts.main')

@section('styles')
<style>
#extraInfoPanel {
    animation: fadeSlideIn 0.18s ease;
}
@keyframes fadeSlideIn {
    from { opacity: 0; transform: translateY(-6px); }
    to   { opacity: 1; transform: translateY(0); }
}
.info-toggle-btn {
    background: none;
    border: none;
    padding: 0;
    line-height: 1;
    cursor: pointer;
}
.info-toggle-btn .material-symbols-outlined {
    font-size: 30px;
    color: #3598db;
    font-variation-settings: 'FILL' 0, 'wght' 300, 'GRAD' 0, 'opsz' 24;
    transition: color 0.15s;
}
.info-toggle-btn:hover .material-symbols-outlined,
.info-toggle-btn.active .material-symbols-outlined {
    color: #1a6fa8;
    font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;
}
.hdr-label {
    font-size: 0.67rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #8e9bae;
    margin-bottom: 2px;
}
.hdr-value {
    font-size: 0.85rem;
    color: #222;
}
.section-divider {
    font-size: 0.65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.7px;
    color: #3598db;
    margin-bottom: 8px;
}
.extra-label {
    font-size: 0.67rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: #8e9bae;
    margin-bottom: 2px;
}
.extra-value {
    font-size: 0.82rem;
    color: #333;
}
#lines-table td, #lines-table th { font-size: 0.8rem; }
</style>
@endsection

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">

                <!-- Page header -->
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h6 class="mb-0 text-muted">Voucher Details</h6>
                    <div class="d-flex align-items-center gap-2">
                        @if($canEdit && $approval?->status === \App\Models\ApprovalRequest::STATUS_CHANGES_REQUESTED)
                        <button type="button" class="btn btn-primary btn-sm" id="resubmitVoucherBtn" data-url="{{ route('ajax.approval-requests.resubmit', encrypt($approval->id)) }}" @disabled($approvalBlocker)>Resubmit for approval</button>
                        @endif
                        @if($canCancel && !$cancelRefusal)
                        <button type="button" class="btn btn-outline-danger btn-sm d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#cancelVoucherModal">
                            <span class="material-symbols-outlined" style="font-size:16px;">cancel</span> Cancel voucher and cheque
                        </button>
                        @endif
                        <a href="{{ route('payment.vouchers.index') }}" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-1">
                            <span class="material-symbols-outlined" style="font-size:16px;">arrow_back</span> Back
                        </a>
                    </div>
                </div>

                @if($approvalBlocker)
                <div class="alert alert-warning py-2 mb-2" role="alert">{{ $approvalBlocker }}</div>
                @endif

                @if($lastDecision && ($voucher->voucher_status === 'Rejected' || $approval?->status === \App\Models\ApprovalRequest::STATUS_CHANGES_REQUESTED
                    || ($lastDecision->action === 'returned' && $approval?->status === \App\Models\ApprovalRequest::STATUS_IN_PROGRESS)))
                <div class="alert alert-warning py-2 mb-2" style="font-size:0.85rem;">
                    <strong>{{ ['rejected' => 'Rejected', 'changes_requested' => 'Sent back for changes', 'returned' => 'Sent back to the previous stage'][$lastDecision->action] ?? 'Not approved' }}</strong>
                    on {{ $lastDecision->action_on?->format('d/m/Y H:i') ?? '-' }}.
                    Reason: {{ $lastDecision->comment ?: 'No reason was written.' }}
                    @if($voucher->is_printed && $approval?->status === \App\Models\ApprovalRequest::STATUS_CHANGES_REQUESTED)
                    <div>To change a printed voucher, cancel it and its cheque, then create a replacement.</div>
                    @endif
                </div>
                @endif

                @if($voucher->voucher_status === 'Cancelled')
                <div class="alert alert-danger py-2 mb-2" style="font-size:0.85rem;">
                    <strong>Cancelled</strong> by {{ $voucher->cancelled_by ?? '-' }} on {{ $voucher->cancelled_at?->format('d/m/Y H:i') ?? '-' }}.
                    Reason: {{ $voucher->cancel_reason ?? '-' }}
                </div>
                @endif

                <!-- Summary Card -->
                <div class="card mb-3">
                    <div class="card-body py-3 position-relative">

                        <!-- Info icon — top right -->
                        <button type="button" id="toggleInfoBtn" class="info-toggle-btn position-absolute" style="top:10px; right:14px;" title="More details">
                            <span class="material-symbols-outlined">tips_and_updates</span>
                        </button>

                        <!-- Primary fields -->
                        <div class="row g-3 align-items-end pe-5">
                            <div class="col-auto">
                                <div class="hdr-label">Voucher No.</div>
                                <div class="hdr-value fw-bold">{{ $voucher->voucher_number }}</div>
                            </div>
                            <div class="col-auto">
                                <div class="hdr-label">Date</div>
                                <div class="hdr-value">{{ $voucher->voucher_date?->format('d/m/Y') ?? '-' }}</div>
                            </div>
                            <div class="col-auto">
                                <div class="hdr-label">Payee Type</div>
                                <div class="hdr-value">
                                    <span class="badge badge-light-info">{{ $voucher->vendor_type ?? '-' }}</span>
                                </div>
                            </div>
                            <div class="col">
                                <div class="hdr-label">Payee</div>
                                <div class="hdr-value fw-semibold" title="{{ $voucher->vendor_id }}">{{ $voucher->vendor_name ?? '-' }}</div>
                            </div>
                            <div class="col-auto">
                                <div class="hdr-label">Amount</div>
                                <div class="hdr-value fw-bold">{{ number_format($voucher->debit_amount ?? 0, 2) }}</div>
                            </div>
                            <div class="col-auto">
                                <div class="hdr-label">Status</div>
                                <div class="hdr-value">
                                    @if($voucher->voucher_status === 'Paid')
                                    <span class="badge badge-light-success">Paid</span>
                                    @elseif($voucher->voucher_status === 'Approved')
                                    <span class="badge badge-light-primary">Approved</span>
                                    @elseif($voucher->voucher_status === 'Cancelled')
                                    <span class="badge badge-light-secondary">Cancelled</span>
                                    @elseif($voucher->voucher_status === 'Rejected')
                                    <span class="badge badge-light-warning">Rejected</span>
                                    @else
                                    <span class="badge badge-light-danger">Pending</span>
                                    @endif
                                </div>
                            </div>
                            @if($voucher->cheque_number)
                            <div class="col-auto">
                                <div class="hdr-label">Cheque No.</div>
                                <div class="hdr-value fw-semibold">{{ $voucher->cheque_number }}</div>
                            </div>
                            @endif
                        </div>

                        <!-- Extra info panel -->
                        <div id="extraInfoPanel" class="border-top mt-3 pt-3" style="display:none;">
                            <div class="row g-0">

                                <!-- Left: Voucher meta -->
                                <div class="col-md-7 pe-4">
                                    <div class="section-divider">Voucher Info</div>
                                    <div class="row g-2">
                                        <div class="col-md-4">
                                            <div class="extra-label">Description</div>
                                            <div class="extra-value">{{ $voucher->description ?? '-' }}</div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="extra-label">Prepared By</div>
                                            <div class="extra-value">{{ $voucher->prepared_by ?? '-' }}</div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="extra-label">Checked By</div>
                                            <div class="extra-value">{{ $voucher->checked_by ?? '-' }}</div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="extra-label">Check Status</div>
                                            <div class="extra-value">{{ $voucher->checked_status ?? 'No' }}</div>
                                        </div>
                                        <div class="col-md-2">
                                            <div class="extra-label">Auth. By</div>
                                            <div class="extra-value">{{ $voucher->authorized_by ?? '-' }}</div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Divider -->
                                <div class="col-auto d-none d-md-flex px-3">
                                    <div style="width:1px; background:#e9ecef;"></div>
                                </div>

                                <!-- Right: Payee details -->
                                <div class="col-md-4 ps-md-3 pt-3 pt-md-0">
                                    <div class="section-divider">Payee Details</div>
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <div class="extra-label">Name</div>
                                            <div class="extra-value fw-semibold">{{ $voucher->vendor_name ?? '-' }}</div>
                                        </div>
                                        <div class="col-6">
                                            <div class="extra-label">Type</div>
                                            <div class="extra-value">{{ $voucher->vendor_type ?? '-' }}</div>
                                        </div>
                                        <div class="col-6">
                                            <div class="extra-label">Ref / ID</div>
                                            <div class="extra-value">{{ $voucher->vendor_id ?? '-' }}</div>
                                        </div>
                                        <div class="col-6">
                                            <div class="extra-label">Month / Year</div>
                                            <div class="extra-value">
                                                @php
                                                    $monthName = \Carbon\Carbon::createFromDate(null, $voucher->month, null)->format('F');
                                                @endphp
                                                {{ $monthName }} {{ $voucher->year }}
                                            </div>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>

                    </div>
                </div>

                @if($returnId)
                <!-- How the amount was reached -->
                <div class="card mb-3">
                    <div class="card-header card-no-border py-2">
                        <h6 class="mb-0">How this amount was reached</h6>
                        <small class="text-muted" id="breakdownReturn"></small>
                    </div>
                    <div class="card-body pt-0">
                        <table class="table table-sm mb-0" id="breakdownTable" style="font-size:0.82rem;">
                            <tbody><tr><td class="text-muted">Loading...</td></tr></tbody>
                        </table>
                    </div>
                </div>
                @endif

                @if($canEdit)
                <details class="card mb-3" id="voucherEditor">
                    <summary class="card-header py-2">Edit voucher</summary>
                    <div class="card-body">
                        <div class="alert alert-danger py-2 d-none" id="voucherEditError" role="alert"></div>
                        @if($voucher->hasEditablePayee())
                        <form class="voucher-edit d-flex flex-wrap align-items-end gap-2 mb-3" method="post" action="{{ route('ajax.payment.vouchers.payee.update', encrypt($voucher->id)) }}">
                            @csrf
                            @method('PATCH')
                            <label class="form-label mb-0">Payee name
                                <input class="form-control form-control-sm" name="vendor_name" required maxlength="50" value="{{ $voucher->vendor_name }}">
                            </label>
                            <button type="submit" class="btn btn-outline-primary btn-sm">Save payee</button>
                        </form>
                        @endif
                        @foreach($editableLines->concat([null]) as $line)
                        <form class="voucher-edit row g-2 align-items-end border-top py-2" method="post"
                            action="{{ $line ? route('ajax.payment.vouchers.lines.update', [encrypt($voucher->id), $line->id]) : route('ajax.payment.vouchers.lines.add', encrypt($voucher->id)) }}">
                            @csrf
                            @if($line)
                                @method('PATCH')
                            @endif
                            <label class="col-md-4 mb-0">Description
                                <input class="form-control form-control-sm" name="entry_description" required maxlength="250" value="{{ $line?->entry_description }}">
                            </label>
                            <label class="col-md-2 mb-0">Payee bank
                                <input class="form-control form-control-sm" name="account_bank" maxlength="45" value="{{ $line?->account_bank }}">
                            </label>
                            <label class="col-md-2 mb-0">Payee account
                                <input class="form-control form-control-sm" name="account_number" maxlength="30" value="{{ $line?->account_number }}">
                            </label>
                            <label class="col-md-2 mb-0">Amount (KES)
                                <input class="form-control form-control-sm" name="amount" type="number" required min="0.01" step="0.01" value="{{ $line?->amount }}">
                            </label>
                            <div class="col-md-2 d-flex flex-wrap gap-1">
                                <button type="submit" class="btn btn-outline-primary btn-sm">{{ $line ? 'Save line' : 'Add line' }}</button>
                                @if($line)
                                <button type="button" class="btn btn-outline-danger btn-sm remove-voucher-line" data-url="{{ route('ajax.payment.vouchers.lines.remove', $line->id) }}">Remove</button>
                                @endif
                            </div>
                        </form>
                        @endforeach
                    </div>
                </details>
                @endif

                <!-- Lines Table -->
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center justify-content-between py-2">
                        <h6 class="mb-0">Voucher Lines</h6>
                        <small class="text-muted" id="lines_info" style="display:none;"><strong id="lines_count">0</strong> entries</small>
                    </div>
                    <div class="card-body pt-0">
                        <div class="table-responsive custom-scrollbar">
                            <table class="display" id="lines-table" style="width:100%;">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Description</th>
                                        <th>Payee</th>
                                        <th>Payee Account No.</th>
                                        <th>Payee Bank / Account</th>
                                        <th>CHQ</th>
                                        <th class="text-end">Amount</th>
                                        <th>Approved</th>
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

@if($canCancel && !$cancelRefusal)
<div class="modal fade" id="cancelVoucherModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Cancel voucher {{ $voucher->voucher_number }}</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2" style="font-size:0.85rem;">The voucher and its cheque number are cancelled together. The cheque number cannot be used again, and a return or advance this voucher was paying can be paid by a new voucher.</p>
                <label class="form-label">Reason for cancelling <span class="text-danger">*</span></label>
                <textarea class="form-control" id="cancelReason" rows="3" maxlength="1000" placeholder="For example: cheque spoiled at printing, wrong payee"></textarea>
                <div class="text-danger mt-1" style="font-size:0.78rem;" id="cancelError"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Keep voucher</button>
                <button type="button" class="btn btn-danger btn-sm" id="confirmCancelBtn">Cancel voucher and cheque</button>
            </div>
        </div>
    </div>
</div>
@endif
@endsection

@section('scripts')
<script>
    $(document).ready(function() {
        @if($canEdit)
        const $voucherEditor = $('#voucherEditor');
        $voucherEditor.prop('open', window.location.hash === '#voucherEditor');

        function saveVoucherEdit($button, options, keepEditorOpen = true) {
            $button.prop('disabled', true);
            $('#voucherEditError').addClass('d-none');
            $.ajax(options).done(function () {
                window.location.hash = keepEditorOpen ? 'voucherEditor' : '';
                window.location.reload();
            }).fail(function (xhr) {
                const body = xhr.responseJSON;
                const message = body?.message || Object.values(body?.errors || {}).flat()[0] || 'The voucher could not be saved.';
                $voucherEditor.prop('open', true);
                $('#voucherEditError').text(message).removeClass('d-none');
                $button.prop('disabled', false);
            });
        }

        $('.voucher-edit').on('submit', function (event) {
            event.preventDefault();
            saveVoucherEdit($(this).find('button[type="submit"]'), {url: this.action, type: 'POST', data: $(this).serialize()});
        });
        $('.remove-voucher-line').on('click', function () {
            if (window.confirm('Remove this voucher line?')) {
                saveVoucherEdit($(this), {url: this.dataset.url, type: 'DELETE', data: {_token: @json(csrf_token())}});
            }
        });
        $('#resubmitVoucherBtn').on('click', function () {
            if (window.confirm('Send this voucher back through approval?')) {
                saveVoucherEdit($(this), {url: this.dataset.url, type: 'POST', data: {_token: @json(csrf_token())}}, false);
            }
        });
        @endif

        // Info icon toggle
        $('#toggleInfoBtn').on('click', function() {
            const $panel = $('#extraInfoPanel');
            const $btn   = $(this);
            $panel.toggle();
            $btn.toggleClass('active', $panel.is(':visible'));
        });

        var table = $('#lines-table').DataTable({
            data: [],
            columns: [
                {
                    data: null,
                    orderable: false,
                    render: function(d, t, r, m) { return m.row + 1; }
                },
                {
                    data: 'entry_description',
                    render: function(d) { return '<span style="font-size:0.8rem;">' + (d || '-') + '</span>'; }
                },
                {
                    data: 'payee_name',
                    render: function(d) {
                        return d && d !== '-'
                            ? '<span class="fw-semibold" style="font-size:0.8rem;">' + d + '</span>'
                            : '<span class="text-muted">—</span>';
                    }
                },
                {
                    data: 'account_number',
                    render: function(d) {
                        return d && d !== '-'
                            ? '<code style="font-size:0.78rem;">' + d + '</code>'
                            : '<span class="text-muted">—</span>';
                    }
                },
                {
                    data: 'account_bank',
                    render: function(d) {
                        return d && d !== '-'
                            ? '<small>' + d + '</small>'
                            : '<span class="text-muted">—</span>';
                    }
                },
                {
                    data: 'cheque_number',
                    render: function(d) {
                        return d && d !== '-'
                            ? '<code style="font-size:0.78rem;">' + d + '</code>'
                            : '<span class="text-muted">—</span>';
                    }
                },
                {
                    data: 'amount',
                    className: 'text-end fw-bold'
                },
                {
                    data: 'is_approved',
                    className: 'text-center',
                    render: function(d) {
                        if (d === 'Yes') return '<span class="badge badge-light-success">Yes</span>';
                        if (d === 'No')  return '<span class="badge badge-light-danger">No</span>';
                        return d || '—';
                    }
                }
            ],
            paging: true,
            info: true,
            searching: true,
            ordering: true,
            order: [[0, 'asc']],
            pageLength: 25
        });

        function loadLines() {
            $.ajax({
                url: '/ajax/payment/vouchers/{{ encrypt($voucher->id) }}/lines',
                type: 'GET',
                success: function(response) {
                    if (response.success) {
                        $('#lines_info').show();
                        $('#lines_count').text(response.count);
                        table.clear();
                        table.rows.add(response.data);
                        table.draw();
                    }
                },
                error: function() {
                    toastr.error('Failed to load voucher lines.');
                }
            });
        }

        @unless($ownershipIssue)
        loadLines();
        @endunless

        @if($canCancel && !$cancelRefusal)
        $('#confirmCancelBtn').on('click', function () {
            var reason = $('#cancelReason').val().trim();
            if (reason.length < 5) { $('#cancelError').text('Give the reason (at least 5 characters).'); return; }
            $('#cancelError').text('');
            var $btn = $(this).prop('disabled', true);

            $.ajax({
                url: '{{ route("payment.vouchers.cancel", encrypt($voucher->id)) }}',
                type: 'POST',
                data: { _token: '{{ csrf_token() }}', reason: reason },
                success: function (r) {
                    toastr.success(r.message);
                    setTimeout(function () { location.reload(); }, 800);
                },
                error: function (xhr) {
                    $btn.prop('disabled', false);
                    $('#cancelError').text((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to cancel the voucher.');
                }
            });
        });
        @endif

        @if($returnId)
        function money(n) {
            return Number(n).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
        function esc(v) { return $('<div>').text(v == null ? '' : v).html(); }

        $.get('{{ route("ajax.payment.vouchers.return-breakdown", $returnId) }}', function (r) {
            if (!r.success) { $('#breakdownTable tbody').html('<tr><td class="text-danger">Could not load the breakdown.</td></tr>'); return; }
            $('#breakdownReturn').text('Return ' + r.return_code);
            var html = '';
            r.rows.forEach(function (row) {
                var strong = row.kind === 'strong' || row.kind === 'closing';
                var sign = row.kind === 'less' ? '-' : '';
                var meta = [row.reference, row.date].filter(Boolean).join(' · ');
                html += '<tr' + (row.kind === 'closing' ? ' class="table-light"' : '') + '>'
                    + '<td' + (strong ? ' class="fw-semibold"' : '') + '>' + esc(row.label) + (meta ? ' <small class="text-muted">' + esc(meta) + '</small>' : '') + '</td>'
                    + '<td class="text-end' + (strong ? ' fw-semibold' : '') + '">' + sign + money(row.amount) + '</td></tr>';
            });
            $('#breakdownTable tbody').html(html || '<tr><td class="text-muted">No lines.</td></tr>');
        }).fail(function () {
            $('#breakdownTable tbody').html('<tr><td class="text-danger">Could not load the breakdown.</td></tr>');
        });
        @endif
    });
</script>
@endsection
