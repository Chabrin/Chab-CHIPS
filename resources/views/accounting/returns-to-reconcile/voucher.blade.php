@extends('layouts.main')

@section('styles')
<style>
.form-label { font-size: 0.78rem; font-weight: 500; margin-bottom: 3px; }
.entry-section-label {
    font-size: 0.65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.7px;
    color: #3598db;
    margin-bottom: 6px;
}
</style>
@endsection

@section('content')
@php
    $pageData = [
        'id' => $return->id,
        'landlord_id' => $client->id ?? null,
        'landlord_encrypted_id' => $landlordEncryptedId,
        'property_id' => $property->id ?? null,
        'is_master' => $isMaster,
        'net_balance_raw' => round((float) $return->net_balance, 2),
        'merged_bank' => $merged['bank'] ?? null,
    ];
    $clientName = $client->names ?? $return->landlord_code;
    $period = $return->year . '/' . str_pad((string) $return->month, 2, '0', STR_PAD_LEFT);
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-lg-8 mx-auto">

                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h5 class="mb-0">Create return voucher</h5>
                        <small class="text-muted">
                            <code>{{ $return->return_code }}</code> &middot; {{ $period }}
                            @if($isMaster)<span class="badge bg-info text-dark">Merged</span> {{ $properties }}@elseif($property) &middot; {{ $property->property_name }}@endif
                        </small>
                    </div>
                    <a href="{{ $listUrl }}" class="btn btn-outline-secondary btn-sm">Back to listing</a>
                </div>

                @unless($client)
                <div class="alert alert-danger py-2">The client of this return could not be found, so a voucher cannot be created for it.</div>
                @endunless

                <div class="card">
                    <div class="card-header card-no-border py-2">
                        <h6 class="mb-0">
                            <span class="material-symbols-outlined" style="font-size:18px;vertical-align:middle;">receipt_long</span>
                            Returns Voucher Details
                        </h6>
                    </div>
                    <div class="card-body">
                        <input type="hidden" id="returnLandlordId">
                        <input type="hidden" id="returnPropertyId">
                        <input type="hidden" id="returnSummaryId">

                            {{-- Landlord Info --}}
                            <div class="entry-section-label">Payee Details</div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Landlord</label>
                                    <input type="text" class="form-control form-control-sm" id="returnLandlordName" readonly style="background-color:#f8f9fa;" placeholder="Select return">
                                    <button type="button" class="btn btn-link btn-sm p-0 mt-1 js-view-landlord-account" id="viewReturnLandlordAccountBtn" style="display:none; font-size:0.78rem;">
                                        <span class="material-symbols-outlined" style="font-size:14px; vertical-align:middle;">account_balance_wallet</span> View landlord account
                                    </button>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Reference</label>
                                    <input type="text" class="form-control form-control-sm" id="returnReference" readonly style="background-color:#f8f9fa;" placeholder="Select return">
                                </div>
                            </div>

                            {{-- Bank Details (Read-only) --}}
                            <div class="entry-section-label">
                                Bank Details (Landlord)
                                <span id="returnBankWarning" class="text-muted ms-2" style="font-size:0.72rem; display:none;">
                                    <span class="material-symbols-outlined" style="font-size:12px;vertical-align:middle;">info</span>
                                    No bank details (cheque client)
                                </span>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label">Bank Name</label>
                                    <input type="text" class="form-control form-control-sm" id="returnBankName" readonly style="background-color:#f8f9fa;" placeholder="-">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Account Name</label>
                                    <input type="text" class="form-control form-control-sm" id="returnAccountName" readonly style="background-color:#f8f9fa;" placeholder="-">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Account Number</label>
                                    <input type="text" class="form-control form-control-sm" id="returnAccountNumber" readonly style="background-color:#f8f9fa;" placeholder="-">
                                </div>
                            </div>

                            {{-- Payment Details (for amounts <= 1M only) --}}
                            <div id="returnSinglePaymentSection">
                                <div class="entry-section-label">Payment Details</div>
                                <div class="row g-2 mb-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Source Account <span class="text-danger">*</span></label>
                                        <select class="form-select form-select-sm" id="returnSourceAccount">
                                            <option value="">-- Select Source Account --</option>
                                            @foreach($bankAccounts as $acc)
                                            <option value="{{ $acc->id }}"
                                                    data-account-number="{{ $acc->account_number }}"
                                                    data-account-name="{{ $acc->account_name }}"
                                                    data-bank-name="{{ $acc->bank->bank_name ?? '' }}">
                                                {{ $acc->account_name }}{{ $acc->bank ? ' — ' . $acc->bank->bank_name : '' }}
                                            </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Cheque Book</label>
                                        <select class="form-select form-select-sm" id="returnChequeBook">
                                            <option value="">-- Select cheque book --</option>
                                        </select>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Cheque No.</label>
                                        <input type="text" class="form-control form-control-sm" id="returnChequeNo" readonly placeholder="Auto">
                                        <div id="returnChequeMsg" class="text-danger mt-1" style="font-size:0.72rem;"></div>
                                    </div>
                                </div>
                            </div>

                            {{-- Voucher Info --}}
                            <div class="entry-section-label">Voucher Info</div>
                            <div class="row g-2 mb-3">
                                <div class="col-md-4">
                                    <label class="form-label">Voucher Date <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control form-control-sm" id="returnVoucherDate" value="{{ date('Y-m-d') }}">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Post to Year <span class="text-danger">*</span></label>
                                    <select class="form-select form-select-sm" id="returnPostYear">
                                        @foreach($years as $yr)
                                        <option value="{{ $yr }}" {{ $yr == $currentYear ? 'selected' : '' }}>{{ $yr }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Post to Month <span class="text-danger">*</span></label>
                                    <select class="form-select form-select-sm" id="returnPostMonth">
                                        @foreach([1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'] as $num => $name)
                                        <option value="{{ $num }}" {{ $num == $currentMonth ? 'selected' : '' }}>{{ $name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>

                            {{-- Return Amount & Entries --}}
                            <div class="entry-section-label">Return Amount</div>
                            <div class="row g-2 mb-2">
                                <div class="col-md-4">
                                    <label class="form-label">Return net amount</label>
                                    <input type="text" class="form-control form-control-sm" id="returnAmountDisplay" readonly style="background-color:#f8f9fa;" value="{{ number_format((float) $return->net_balance, 2) }}">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Banking services charge</label>
                                    <input type="text" class="form-control form-control-sm" id="returnChargeDisplay" readonly style="background-color:#f8f9fa;" value="0.00">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Cheque amount</label>
                                    <input type="text" class="form-control form-control-sm fw-bold" id="returnNetBalance" readonly style="background-color:#f0f7ff; color:#1a5f9e;" placeholder="0.00">
                                </div>
                            </div>
                            <div class="form-check mb-3">
                                <input class="form-check-input" type="checkbox" id="chargeBank" {{ $chargeFits ? 'checked' : 'disabled' }}>
                                <label class="form-check-label" for="chargeBank" style="font-size:0.85rem;">Charge banking services (KES {{ number_format($charge, 2) }})</label>
                                @if($chargeFits)
                                <div class="text-muted" style="font-size:0.72rem;">The charge is taken from the client's account and added to the return, so the cheque is the return net less the charge.</div>
                                @else
                                <div class="text-muted" style="font-size:0.72rem;">{{ $chargeNote ?? 'This return is too small to take the charge: its net must stay above zero after it.' }}</div>
                                @endif
                            </div>

                            <div class="mb-3" id="returnBreakdownWrap" style="display:none;">
                                <a class="small" data-bs-toggle="collapse" href="#returnBreakdownBody" role="button" aria-expanded="false">
                                    <span class="material-symbols-outlined" style="font-size:14px; vertical-align:middle;">receipt_long</span> How this amount was reached
                                </a>
                                <div class="collapse mt-2" id="returnBreakdownBody">
                                    <table class="table table-sm mb-0" id="returnBreakdownTable" style="font-size:0.8rem;"><tbody></tbody></table>
                                </div>
                            </div>

                            <div id="returnSplitSection" style="display:none;">
                                <div class="py-2 mb-3" style="font-size:0.82rem; border-left:3px solid #3598db; padding-left:0.75rem;">
                                    <span class="material-symbols-outlined" style="font-size:16px;vertical-align:middle;color:#3598db;">info</span>
                                    Amount exceeds 1M. Split into multiple entries (max 999,999 each).
                                </div>

                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <div class="entry-section-label mb-0">Split Entries</div>
                                    <button type="button" class="btn btn-sm btn-primary" id="addReturnSplitBtn">
                                        <span class="material-symbols-outlined" style="font-size:14px;">add</span>
                                        Add Entry
                                    </button>
                                </div>

                                <div id="returnSplitEntriesList" class="mb-3">
                                    {{-- Split entries will be added here --}}
                                </div>

                                <div class="d-flex justify-content-between align-items-center p-2" style="border-top:1px solid #dee2e6;">
                                    <span style="font-size:0.85rem;">Total Split Amount:</span>
                                    <span class="fw-bold" id="returnSplitTotal" style="font-size:0.9rem;">0.00</span>
                                </div>
                                <div id="returnSplitWarning" class="text-danger mt-1" style="font-size:0.75rem; display:none;">
                                    Total must equal the cheque amount
                                </div>
                            </div>

                            <div class="d-flex justify-content-end gap-2">
                                <a href="{{ $listUrl }}" class="btn btn-secondary btn-sm">
                                    <span class="material-symbols-outlined" style="font-size:16px; vertical-align:middle;">arrow_back</span>
                                    Back to listing
                                </a>
                                <button type="button" class="btn btn-success btn-sm" id="createReturnVoucherBtn" disabled>
                                    <span class="material-symbols-outlined" style="font-size:16px;">task_alt</span>
                                    Create Voucher
                                </button>
                            </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

{{-- ── Return Split Entry Modal ── --}}
<div class="modal fade" id="returnSplitModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title d-flex align-items-center gap-1">
                    <span class="material-symbols-outlined" style="font-size:18px; color:#3598db;">receipt_long</span>
                    <span id="splitModalTitle">Add Split Entry</span>
                </h6>
                <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <input type="hidden" id="editSplitIndex" value="">
                
                <div class="mb-3">
                    <label class="form-label">Amount <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0.01" max="999999" class="form-control form-control-sm" id="splitAmount" placeholder="Max 999,999">
                    <small class="text-muted">Maximum amount per entry: 999,999</small>
                </div>

                <div class="mb-3">
                    <label class="form-label">Source Account <span class="text-danger">*</span></label>
                    <select class="form-select form-select-sm" id="splitSourceAccount">
                        <option value="">-- Select Source Account --</option>
                        @foreach($bankAccounts as $acc)
                        <option value="{{ $acc->id }}"
                                data-account-number="{{ $acc->account_number }}"
                                data-account-name="{{ $acc->account_name }}"
                                data-bank-name="{{ $acc->bank->bank_name ?? '' }}">
                            {{ $acc->account_name }}
                        </option>
                        @endforeach
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Cheque Book <span class="text-danger">*</span></label>
                    <select class="form-select form-select-sm" id="splitChequeBook">
                        <option value="">-- Select cheque book --</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Cheque No.</label>
                    <input type="text" class="form-control form-control-sm" id="splitChequeNo" readonly placeholder="Auto">
                    <div id="splitChequeMsg" class="text-danger mt-1" style="font-size:0.72rem;"></div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="saveSplitEntryBtn">
                    <span class="material-symbols-outlined" style="font-size:16px;vertical-align:middle;">save</span>
                    Save Entry
                </button>
            </div>
        </div>
    </div>
</div>

{{-- Landlord account (ledger) viewer --}}
<div class="modal fade" id="landlordAccountModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <div>
                    <h6 class="modal-title mb-0" id="laName">Landlord account</h6>
                    <small class="text-muted" id="laMeta"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div><span class="text-muted">Balance</span> <strong id="laBalance" style="font-size:1.1rem;">-</strong></div>
                    <a href="#" target="_blank" class="btn btn-outline-primary btn-sm" id="laStatementLink" style="display:none;">Open full statement</a>
                </div>
                <div class="text-muted mb-1" style="font-size:0.78rem;" id="laNote"></div>
                <table class="table table-sm" style="font-size:0.8rem;">
                    <thead><tr><th>Date</th><th>Reference</th><th>Narration</th><th class="text-end">Debit</th><th class="text-end">Credit</th><th class="text-end">Balance</th></tr></thead>
                    <tbody id="laRows"><tr><td colspan="6" class="text-muted">Loading...</td></tr></tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(document).ready(function () {

    // ─── The one return this page is for ──────────────────────────────
    var pageData = @json($pageData);
    var CHARGE_CENTS = Math.round(@json((float) $charge) * 100);

    // ─── Helpers ──────────────────────────────────────────────────────
    function fmtNum(n) {
        return n.toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function laMoney(n) {
        return Number(n).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function laEsc(v) { return $('<div>').text(v == null ? '' : v).html(); }

    function showLandlordAccount(encryptedId) {
        if (!encryptedId) { return; }
        $('#laName').text('Landlord account');
        $('#laMeta').text('');
        $('#laBalance').text('-');
        $('#laNote').text('');
        $('#laStatementLink').hide();
        $('#laRows').html('<tr><td colspan="6" class="text-muted">Loading...</td></tr>');
        new bootstrap.Modal(document.getElementById('landlordAccountModal')).show();

        $.get('{{ route("ajax.payment.vouchers.landlord-account") }}', { client: encryptedId }, function (r) {
            if (!r.success) { $('#laRows').html('<tr><td colspan="6" class="text-danger">' + laEsc(r.message || 'Could not load the account.') + '</td></tr>'); return; }
            $('#laName').text(r.account.names || 'Landlord account');
            $('#laMeta').text(r.account.reference_number || '');
            $('#laBalance').text(laMoney(r.balance));
            $('#laNote').text(r.entry_count > r.data.length ? 'Showing the latest ' + r.data.length + ' of ' + r.entry_count + ' entries, newest first.' : '');
            $('#laStatementLink').attr('href', '{{ route("landlord.account.statement") }}?landlord=' + encodeURIComponent(r.account.encrypted_id)).show();
            var html = '';
            r.data.forEach(function (e) {
                html += '<tr><td>' + laEsc(e.date_formatted || e.date) + '</td><td>' + laEsc(e.reference) + '</td><td>' + laEsc(e.narration) + '</td>'
                    + '<td class="text-end">' + (e.debit ? laMoney(e.debit) : '') + '</td><td class="text-end">' + (e.credit ? laMoney(e.credit) : '') + '</td>'
                    + '<td class="text-end">' + laMoney(e.balance) + '</td></tr>';
            });
            $('#laRows').html(html || '<tr><td colspan="6" class="text-muted">No entries on this account.</td></tr>');
        }).fail(function () {
            $('#laRows').html('<tr><td colspan="6" class="text-danger">Could not load the account.</td></tr>');
        });
    }

    $('#viewReturnLandlordAccountBtn').on('click', function () {
        showLandlordAccount(pageData.landlord_encrypted_id);
    });

    // ─── Cheque amount: the return net, less the banking services charge when it is ticked ───
    function chargeApplied() {
        return $('#chargeBank').is(':checked') && !$('#chargeBank').prop('disabled');
    }

    function chequeAmount() {
        var cents = Math.round((parseFloat(pageData.net_balance_raw) || 0) * 100) - (chargeApplied() ? CHARGE_CENTS : 0);
        return cents / 100;
    }

    // Show the charge and the cheque amount. The split section only restarts when the cheque amount crosses 1M.
    function showChequeAmount() {
        $('#returnChargeDisplay').val(chargeApplied() ? '-' + fmtNum(CHARGE_CENTS / 100) : '0.00');
        $('#returnNetBalance').val(fmtNum(chequeAmount()));
    }

    function applyChequeAmount() {
        var splitShown = $('#returnSplitSection').is(':visible');
        var cheque = chequeAmount();
        showChequeAmount();

        if ((cheque > 1000000) !== splitShown) {
            displayReturnLineItems(cheque);
        } else if (cheque > 1000000) {
            renderReturnSplitEntries();
        }

        validateReturnVoucherForm();
    }

    $('#chargeBank').on('change', applyChequeAmount);

    // ─── Returns voucher form (copied from Create Payment Voucher > Returns Vouchers) ───
    // How the return's amount was reached
    function loadReturnBreakdown(returnId) {
        $('#returnBreakdownWrap').hide();
        $('#returnBreakdownBody').removeClass('show');
        $('#returnBreakdownTable tbody').empty();
        if (!returnId) { return; }

        function breakdownFailed(why) {
            $('#returnBreakdownTable tbody').html('<tr><td class="text-danger">' + laEsc(why) + '</td></tr>');
            $('#returnBreakdownWrap').show();
            $('#returnBreakdownBody').addClass('show');
        }

        $.get('{{ url("/ajax/payment/vouchers/return") }}/' + returnId + '/breakdown', function (r) {
            if (!r.success) { breakdownFailed('The breakdown could not be loaded: ' + (r.message || 'unknown error')); return; }
            if (!r.rows || !r.rows.length) { breakdownFailed('This return has no lines to show.'); return; }
            var html = '';
            r.rows.forEach(function (row) {
                var strong = row.kind === 'strong' || row.kind === 'closing';
                var meta = [row.reference, row.date].filter(Boolean).join(' · ');
                html += '<tr' + (row.kind === 'closing' ? ' class="table-light"' : '') + '><td' + (strong ? ' class="fw-semibold"' : '') + '>' + laEsc(row.label)
                    + (meta ? ' <small class="text-muted">' + laEsc(meta) + '</small>' : '') + '</td><td class="text-end' + (strong ? ' fw-semibold' : '') + '">'
                    + (row.kind === 'less' ? '-' : '') + laMoney(row.amount) + '</td></tr>';
            });
            $('#returnBreakdownTable tbody').html(html);
            $('#returnBreakdownWrap').show();
        }).fail(function (xhr) {
            breakdownFailed('The breakdown could not be loaded (error ' + xhr.status + ').');
        });
    }

    // Load property bank details
    function loadPropertyBankDetails(propertyId, netBalance) {
        $.ajax({
            url: '{{ route("ajax.property.bank-details") }}',
            type: 'GET',
            data: { property_id: propertyId },
            success: function(response) {
                if (response.success && response.data) {
                    // Populate bank details
                    $('#returnBankName').val(response.data.bank_name);
                    $('#returnAccountName').val(response.data.account_name);
                    $('#returnAccountNumber').val(response.data.account_number);
                    
                    // Hide warning
                    $('#returnBankWarning').hide();
                } else {
                    // Clear bank details and show warning
                    $('#returnBankName').val('');
                    $('#returnAccountName').val('');
                    $('#returnAccountNumber').val('');
                    $('#returnBankWarning').show();
                }
                
                // Show line items if amount > 1M
                displayReturnLineItems(netBalance);
                
                // Validate form
                validateReturnVoucherForm();
            },
            error: function(xhr) {
                // Clear bank details and show warning
                $('#returnBankName').val('');
                $('#returnAccountName').val('');
                $('#returnAccountNumber').val('');
                $('#returnBankWarning').show();
                toastr.warning('Could not load bank details. The voucher can still be created for a cheque payment.');
                validateReturnVoucherForm();
            }
        });
    }

    // Split entries management
    var returnSplitEntries = [];
    var splitEntryIdCounter = 0;

    // Display split section if amount exceeds 1M
    function displayReturnLineItems(netBalance) {
        if (netBalance > 1000000) {
            // Show split section, hide single payment section
            $('#returnSplitSection').show();
            $('#returnSinglePaymentSection').hide();
            
            // Clear single payment fields
            $('#returnSourceAccount').val('');
            $('#returnChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
            $('#returnChequeNo').val('');
            $('#returnChequeMsg').text('');
            
            // Start with empty split entries - user must add manually
            returnSplitEntries = [];
            splitEntryIdCounter = 0;
            
            renderReturnSplitEntries();
        } else {
            // Show single payment section, hide split section
            $('#returnSplitSection').hide();
            $('#returnSinglePaymentSection').show();
            returnSplitEntries = [];
        }
    }

    // Render split entries table
    function renderReturnSplitEntries() {
        var html = '<div class="table-responsive">';
        html += '<table class="table table-sm table-hover mb-0" style="font-size:0.82rem; border:none;">';
        html += '<thead style="border-bottom:2px solid #dee2e6;"><tr>';
        html += '<th style="border:none; width:50px;">#</th>';
        html += '<th style="border:none;">Amount</th>';
        html += '<th style="border:none;">Source Account</th>';
        html += '<th style="border:none;">CHQ</th>';
        html += '<th style="border:none; width:80px;">Actions</th>';
        html += '</tr></thead><tbody>';
        
        if (returnSplitEntries.length === 0) {
            html += '<tr><td colspan="5" class="text-center text-muted py-3" style="border:none;">No split entries. Click "Add Entry" to split the amount.</td></tr>';
        } else {
            returnSplitEntries.forEach(function(entry, idx) {
                var isComplete = entry.amount && entry.source_account_id && entry.cheque_number;
                var rowStyle = isComplete ? '' : 'border-left:3px solid #ffc107;';
                
                html += '<tr style="' + rowStyle + '">';
                html += '<td style="border:none; padding-top:12px;">' + (idx + 1) + '</td>';
                html += '<td style="border:none; padding-top:12px;">' + (entry.amount ? fmtNum(entry.amount) : '<span class="text-muted">-</span>') + '</td>';
                html += '<td style="border:none; padding-top:12px;"><small>' + (entry.source_account_name || '<span class="text-muted">Not set</span>') + '</small></td>';
                html += '<td style="border:none; padding-top:12px;"><code style="font-size:0.75rem;">' + (entry.cheque_number || '<span class="text-muted">-</span>') + '</code></td>';
                html += '<td style="border:none;">';
                html += '<button type="button" class="btn btn-sm btn-link text-primary p-0 me-2 edit-split-entry" data-index="' + idx + '" title="Edit">';
                html += '<span class="material-symbols-outlined" style="font-size:16px;">edit</span></button>';
                html += '<button type="button" class="btn btn-sm btn-link text-danger p-0 delete-split-entry" data-index="' + idx + '" title="Delete">';
                html += '<span class="material-symbols-outlined" style="font-size:16px;">delete</span></button>';
                html += '</td></tr>';
            });
        }
        
        html += '</tbody></table></div>';
        $('#returnSplitEntriesList').html(html);
        
        // Update total
        var total = returnSplitEntries.reduce(function(sum, e) { return sum + (parseFloat(e.amount) || 0); }, 0);
        $('#returnSplitTotal').text(fmtNum(total));
        
        // Check if total matches
        var netBalance = parseFloat($('#returnNetBalance').val().replace(/,/g, '')) || 0;
        if (Math.abs(total - netBalance) > 0.01) {
            $('#returnSplitWarning').show();
        } else {
            $('#returnSplitWarning').hide();
        }
        
        validateReturnVoucherForm();
    }

    // Add split entry button
    $('#addReturnSplitBtn').on('click', function() {
        $('#splitModalTitle').text('Add Split Entry');
        $('#editSplitIndex').val('');
        $('#splitAmount').val('');
        $('#splitSourceAccount').val('');
        $('#splitChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
        $('#splitChequeNo').val('');
        $('#splitChequeMsg').text('');
        $('#returnSplitModal').modal('show');
    });

    // Edit split entry
    $(document).on('click', '.edit-split-entry', function() {
        var index = $(this).data('index');
        var entry = returnSplitEntries[index];
        
        $('#splitModalTitle').text('Edit Split Entry');
        $('#editSplitIndex').val(index);
        $('#splitAmount').val(entry.amount);
        $('#splitSourceAccount').val(entry.source_account_id);
        
        // Load cheque books for the account
        if (entry.source_account_id) {
            loadSplitChequeBooks(entry.source_account_id, entry.cheque_book_id);
        }
        
        $('#splitChequeNo').val(entry.cheque_number);
        $('#returnSplitModal').modal('show');
    });

    // Delete split entry
    $(document).on('click', '.delete-split-entry', function() {
        var index = $(this).data('index');
        returnSplitEntries.splice(index, 1);
        renderReturnSplitEntries();
    });

    // Split source account change
    $('#splitSourceAccount').on('change', function() {
        var accountId = $(this).val();
        $('#splitChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
        $('#splitChequeNo').val('');
        $('#splitChequeMsg').text('');
        
        if (accountId) {
            loadSplitChequeBooks(accountId);
        }
    });

    // Load cheque books for split
    function loadSplitChequeBooks(accountId, selectedBookId) {
        $.ajax({
            url: '{{ route("ajax.voucher-cheque.book") }}',
            method: 'POST',
            data: { bank_account_id: accountId, _token: '{{ csrf_token() }}' },
            success: function(r) {
                $('#splitChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
                if (r.success && r.books && r.books.length > 0) {
                    r.books.forEach(function(book) {
                        var selected = selectedBookId && book.id == selectedBookId ? 'selected' : '';
                        $('#splitChequeBook').append(
                            `<option value="${book.id}" ${selected}>Cheque #${book.first_cheque_number} (${book.leafs} leaves)</option>`
                        );
                    });
                } else {
                    $('#splitChequeBook').append('<option value="">No cheque books available</option>');
                }
            },
            error: function(xhr) {
                $('#splitChequeMsg').text('Failed to load cheque books');
            }
        });
    }

    // Split cheque book change
    $('#splitChequeBook').on('change', function() {
        var bookId = $(this).val();
        $('#splitChequeNo').val('');
        $('#splitChequeMsg').text('');
        
        if (!bookId) return;
        
        $.ajax({
            url: '{{ route("ajax.voucher-cheque.lock") }}',
            method: 'POST',
            data: { cheque_book_id: bookId, _token: '{{ csrf_token() }}' },
            success: function(r) {
                if (r.success && r.cheque_number) {
                    $('#splitChequeNo').val(r.cheque_number);
                    $('#splitChequeNo').data('leaf-token-id', r.lock_token);
                    $('#splitChequeNo').data('leaf-id', r.leaf_id);
                } else {
                    $('#splitChequeMsg').text('No cheque number available');
                }
            },
            error: function(xhr) {
                $('#splitChequeMsg').text('Failed to lock cheque number');
            }
        });
    });

    // Save split entry
    $('#saveSplitEntryBtn').on('click', function() {
        var amount = parseFloat($('#splitAmount').val());
        var sourceAccountId = $('#splitSourceAccount').val();
        var sourceAccountName = $('#splitSourceAccount option:selected').text();
        var chequeBookId = $('#splitChequeBook').val();
        var chequeNumber = $('#splitChequeNo').val();
        var chequeLeafToken = $('#splitChequeNo').data('leaf-token-id');
        var chequeLeafId = $('#splitChequeNo').data('leaf-id');
        
        // Validate
        if (!amount || amount <= 0) {
            toastr.error('Please enter a valid amount');
            return;
        }
        if (amount > 999999) {
            toastr.error('Amount cannot exceed 999,999');
            return;
        }
        if (!sourceAccountId) {
            toastr.error('Please select a source account');
            return;
        }
        if (!chequeNumber) {
            toastr.error('Please select a cheque book to get cheque number');
            return;
        }
        
        var editIndex = $('#editSplitIndex').val();
        
        if (editIndex !== '') {
            // Update existing
            returnSplitEntries[parseInt(editIndex)] = {
                id: returnSplitEntries[parseInt(editIndex)].id,
                amount: amount,
                source_account_id: sourceAccountId,
                source_account_name: sourceAccountName,
                cheque_book_id: chequeBookId,
                cheque_number: chequeNumber,
                cheque_leaf_id: chequeLeafId,
                cheque_leaf_token: chequeLeafToken
            };
        } else {
            // Add new
            returnSplitEntries.push({
                id: ++splitEntryIdCounter,
                amount: amount,
                source_account_id: sourceAccountId,
                source_account_name: sourceAccountName,
                cheque_book_id: chequeBookId,
                cheque_number: chequeNumber,
                cheque_leaf_id: chequeLeafId,
                cheque_leaf_token: chequeLeafToken
            });
        }
        
        renderReturnSplitEntries();
        $('#returnSplitModal').modal('hide');
    });

    // Clear modal on close
    $('#returnSplitModal').on('hidden.bs.modal', function() {
        $('#splitModalTitle').text('Add Split Entry');
        $('#editSplitIndex').val('');
        $('#splitAmount').val('');
        $('#splitSourceAccount').val('');
        $('#splitChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
        $('#splitChequeNo').val('').data('leaf-token-id', '').data('leaf-id', '');
        $('#splitChequeMsg').text('');
    });

    // Source account selection - load cheque books
    $('#returnSourceAccount').on('change', function() {
        var bankAccountId = $(this).val();
        
        // Clear cheque fields
        $('#returnChequeBook').empty().append('<option value="">-- Select cheque book --</option>');
        $('#returnChequeNo').val('');
        $('#returnChequeMsg').text('');
        
        if (!bankAccountId) {
            validateReturnVoucherForm();
            return;
        }
        
        // Fetch cheque books for this account
        $.ajax({
            url: '{{ route("ajax.voucher-cheque.book") }}',
            method: 'POST',
            data: { bank_account_id: bankAccountId, _token: '{{ csrf_token() }}' },
            success: function(r) {
                if (r.success && r.books && r.books.length > 0) {
                    r.books.forEach(function(book) {
                        $('#returnChequeBook').append(
                            `<option value="${book.id}">Cheque #${book.first_cheque_number} (${book.leafs} leaves)</option>`
                        );
                    });
                } else {
                    $('#returnChequeBook').append('<option value="">No cheque books available</option>');
                }
                validateReturnVoucherForm();
            },
            error: function(xhr) {
                var msg = xhr.responseJSON?.message || 'No available cheques';
                $('#returnChequeMsg').text(msg);
                toastr.warning(msg);
                validateReturnVoucherForm();
            }
        });
    });

    // Cheque book selection - lock cheque number
    $('#returnChequeBook').on('change', function() {
        var bookId = $(this).val();
        
        $('#returnChequeNo').val('');
        $('#returnChequeMsg').text('');
        
        if (!bookId) {
            validateReturnVoucherForm();
            return;
        }
        
        $.ajax({
            url: '{{ route("ajax.voucher-cheque.lock") }}',
            method: 'POST',
            data: { cheque_book_id: bookId, _token: '{{ csrf_token() }}' },
            success: function(r) {
                if (r.success && r.cheque_number) {
                    $('#returnChequeNo').val(r.cheque_number);
                    $('#returnChequeNo').data('leaf-token-id', r.lock_token);
                    $('#returnChequeNo').data('leaf-id', r.leaf_id);
                    $('#returnChequeMsg').text('');
                } else {
                    $('#returnChequeMsg').text('No cheque number available.');
                }
                validateReturnVoucherForm();
            },
            error: function(xhr) {
                var msg = xhr.responseJSON?.message || 'Failed to lock cheque number';
                $('#returnChequeMsg').text(msg);
                toastr.error(msg);
                validateReturnVoucherForm();
            }
        });
    });

    // Validate return voucher form
    function validateReturnVoucherForm() {
        var isValid = true;
        
        // Check if return is selected
        if (!$('#returnSummaryId').val()) {
            isValid = false;
        }
        
        // Bank details are optional: cheque clients have none
        // Check if voucher date is set
        if (!$('#returnVoucherDate').val()) {
            isValid = false;
        }
        
        // Check if net balance is set
        var netBalance = parseFloat($('#returnNetBalance').val().replace(/,/g, '')) || 0;
        if (!netBalance) {
            isValid = false;
        }
        
        // Check split entries if amount > 1M
        if (netBalance > 1000000) {
            // Must have split entries
            if (returnSplitEntries.length === 0) {
                isValid = false;
            } else {
                // Check all entries are complete
                var allComplete = returnSplitEntries.every(function(e) {
                    return e.amount && e.source_account_id && e.cheque_number;
                });
                if (!allComplete) {
                    isValid = false;
                }
                
                // Check total matches
                var total = returnSplitEntries.reduce(function(sum, e) { return sum + (parseFloat(e.amount) || 0); }, 0);
                if (Math.abs(total - netBalance) > 0.01) {
                    isValid = false;
                }
            }
        } else {
            // For amounts <= 1M, check single source account and cheque
            if (!$('#returnSourceAccount').val() || !$('#returnChequeNo').val()) {
                isValid = false;
            }
        }
        
        $('#createReturnVoucherBtn').prop('disabled', !isValid);
    }

    // Trigger validation on field changes
    $('#returnVoucherDate, #returnPostYear, #returnPostMonth').on('change', function() {
        validateReturnVoucherForm();
    });

    // ─── Fill the form for this return ────────────────────────────────
    $('#returnLandlordId').val(pageData.landlord_id);
    $('#returnPropertyId').val(pageData.property_id);
    // Without a client there is nothing to pay, so the form stays on "no return selected" and the button stays off
    $('#returnSummaryId').val(pageData.landlord_id ? pageData.id : '');
    $('#returnLandlordName').val(@json($clientName));
    $('#returnReference').val(@json($return->landlord_code));
    $('#viewReturnLandlordAccountBtn').toggle(!!pageData.landlord_encrypted_id);
    loadReturnBreakdown(pageData.id);
    showChequeAmount();

    if (pageData.is_master) {
        // A merged return is paid into the one bank account chosen for the merged properties (none: paid by cheque)
        var bank = pageData.merged_bank || {};
        $('#returnBankName').val(bank.bank_name || '');
        $('#returnAccountName').val(bank.account_name || '');
        $('#returnAccountNumber').val(bank.account_number || '');
        $('#returnBankWarning').toggle(!bank.bank_name);
        displayReturnLineItems(chequeAmount());
        validateReturnVoucherForm();
    } else if (pageData.property_id) {
        loadPropertyBankDetails(pageData.property_id, chequeAmount());
    } else {
        $('#returnBankWarning').show();
        displayReturnLineItems(chequeAmount());
        validateReturnVoucherForm();
    }

    // Create return voucher
    $('#createReturnVoucherBtn').on('click', function() {
        if (!pageData.landlord_id) {
            toastr.error('The client of this return could not be found');
            return;
        }

        // Bank details are optional (cheque clients): the voucher is paid by cheque either way
        var netBalance = chequeAmount();
        var voucherData = {
            return_summary_id: pageData.id,
            landlord_id: pageData.landlord_id,
            property_id: pageData.property_id,
            vendor_name: $('#returnLandlordName').val(),
            vendor_type: 'Landlord',
            bank_name: $('#returnBankName').val(),
            account_name: $('#returnAccountName').val(),
            account_number: $('#returnAccountNumber').val(),
            voucher_date: $('#returnVoucherDate').val(),
            post_year: $('#returnPostYear').val(),
            post_month: $('#returnPostMonth').val(),
            net_balance: netBalance,
            // The server takes the charge itself; it only needs to know whether it was ticked
            charge_bank: chargeApplied() ? 1 : 0,
            via_reconcile: 1
        };

        // Check if splitting is required
        if (netBalance > 1000000) {
            // Use split entries
            if (returnSplitEntries.length === 0) {
                toastr.error('Please add split entries for amounts exceeding 1M');
                return;
            }

            var total = returnSplitEntries.reduce(function(sum, e) { return sum + (parseFloat(e.amount) || 0); }, 0);
            if (Math.abs(total - netBalance) > 0.01) {
                toastr.error('Total split amount must equal the cheque amount');
                return;
            }

            voucherData.split_entries = returnSplitEntries.map(function(e) {
                return {
                    amount: e.amount,
                    source_account_id: e.source_account_id,
                    cheque_number: e.cheque_number,
                    cheque_leaf_id: e.cheque_leaf_id,
                    cheque_lock_token: e.cheque_leaf_token
                };
            });
        } else {
            // Single entry
            if (!$('#returnSourceAccount').val()) {
                toastr.error('Please select a source account');
                return;
            }
            if (!$('#returnChequeNo').val()) {
                toastr.error('Please select a cheque book to get cheque number');
                return;
            }

            voucherData.source_account_id = $('#returnSourceAccount').val();
            voucherData.cheque_number = $('#returnChequeNo').val();
            voucherData.cheque_leaf_id = $('#returnChequeNo').data('leaf-id');
            voucherData.cheque_lock_token = $('#returnChequeNo').data('leaf-token-id');
        }

        $('#createReturnVoucherBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Creating...');
        $('#chargeBank').prop('disabled', true);

        $.ajax({
            url: @json($storeUrl),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({
                _token: '{{ csrf_token() }}',
                ...voucherData
            }),
            success: function(r) {
                if (r.success) {
                    toastr.success('Return voucher ' + (r.voucher_number || '') + ' created successfully!');
                    var listUrl = @json($listUrl);
                    setTimeout(function () {
                        window.location.href = listUrl + '?voucher=' + encodeURIComponent(r.voucher_number || '');
                    }, 1200);
                } else {
                    toastr.error(r.message || 'Failed to create voucher');
                    createFailed();
                }
            },
            error: function(xhr) {
                var msg = xhr.responseJSON?.message || 'Failed to create return voucher';
                if (xhr.status === 422 && xhr.responseJSON?.errors) {
                    var firstErr = Object.values(xhr.responseJSON.errors)[0][0];
                    toastr.error(firstErr);
                } else {
                    toastr.error(msg);
                }
                createFailed();
            }
        });
    });

    // The voucher was not created (the server rolls the charge back with it): put the form back so it can be tried again
    function createFailed() {
        $('#chargeBank').prop('disabled', @json(!$chargeFits));
        validateReturnVoucherForm();
        $('#createReturnVoucherBtn').prop('disabled', false).html('<span class="material-symbols-outlined" style="font-size:16px;">task_alt</span> Create Voucher');
    }

});
</script>
@endsection
