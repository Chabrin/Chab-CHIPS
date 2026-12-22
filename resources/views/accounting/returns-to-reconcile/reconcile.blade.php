@extends('layouts.main')

@section('styles')
<style>
.reconcile-table td, .reconcile-table th { font-size: 0.8rem; vertical-align: middle; }
.reconcile-table .form-check-input { margin-top: 0; }
.entry-section-label {
    font-size: 0.65rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.7px;
    color: #3598db;
    margin-bottom: 6px;
}
.tick-note { font-size: 0.72rem; color: #b02a37; display: none; }
.summary-line { display: flex; justify-content: space-between; align-items: center; padding: 4px 0; font-size: 0.85rem; }
.summary-line.total { border-top: 1px solid #dee2e6; margin-top: 4px; padding-top: 8px; font-weight: 700; font-size: 0.95rem; }
</style>
@endsection

@section('content')
@php
    $clientName = $client->names ?? $return->landlord_code;
    $period = $return->year . '/' . str_pad((string) $return->month, 2, '0', STR_PAD_LEFT);
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">

                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h5 class="mb-0">Reconcile return</h5>
                        <small class="text-muted">Add the expenses posted to the client account after this return was generated, so the voucher pays the return net of them.</small>
                    </div>
                    <a href="{{ $listUrl }}" class="btn btn-outline-secondary btn-sm">Back to listing</a>
                </div>

                <div id="reconcileAlert" class="alert alert-danger py-2" style="display:none;"></div>

                <div class="card mb-3">
                    <div class="card-body py-2">
                        <div class="row g-2">
                            <div class="col-md-4">
                                <div class="text-muted" style="font-size:0.72rem;">Client</div>
                                <div class="fw-semibold">{{ $clientName }}</div>
                                <small class="text-muted">{{ $return->landlord_code }}</small>
                            </div>
                            <div class="col-md-4">
                                <div class="text-muted" style="font-size:0.72rem;">Return</div>
                                <div><code>{{ $return->return_code }}</code>
                                    @if($isMaster)<span class="badge bg-info text-dark">Merged</span>@endif
                                </div>
                                <small class="text-muted">
                                    @if($isMaster){{ $properties ?: 'Merged properties' }}@else{{ $return->property_code ?: '-' }}@endif
                                </small>
                            </div>
                            <div class="col-md-2">
                                <div class="text-muted" style="font-size:0.72rem;">Period</div>
                                <div>{{ $period }}</div>
                            </div>
                            <div class="col-md-2 text-md-end">
                                <div class="text-muted" style="font-size:0.72rem;">Return net amount</div>
                                <div class="fw-bold" style="font-size:1.05rem;">{{ number_format($netBalance, 2) }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-8">

                        <div class="card mb-3">
                            <div class="card-header card-no-border py-2">
                                <h6 class="mb-0">Already on the return <span class="badge badge-light-secondary ms-1">{{ $locked->count() }}</span></h6>
                                <small class="text-muted">Part of the return's figure already. They cannot be taken off.</small>
                            </div>
                            <div class="card-body pt-0">
                                <div class="table-responsive">
                                    <table class="table table-sm reconcile-table mb-0">
                                        <thead>
                                            <tr>
                                                <th style="width:40px;"></th>
                                                <th>Type</th>
                                                <th>Particulars</th>
                                                <th>Property</th>
                                                <th>Date</th>
                                                <th class="text-end">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse($locked as $row)
                                            <tr>
                                                <td><input type="checkbox" class="form-check-input" checked disabled></td>
                                                <td>{{ $row->entry_type_code }} <small class="text-muted">{{ $row->entry_description }}</small></td>
                                                <td>{{ $row->entry_particulars }}</td>
                                                <td>{{ $row->property_code ?: '-' }}</td>
                                                <td>{{ $row->entry_date ? \Carbon\Carbon::parse($row->entry_date)->format('d M Y') : '-' }}</td>
                                                <td class="text-end">{{ number_format((float) $row->debit_amount, 2) }}</td>
                                            </tr>
                                            @empty
                                            <tr><td colspan="6" class="text-muted text-center py-2">No expenses on this return.</td></tr>
                                            @endforelse
                                        </tbody>
                                        @if($locked->isNotEmpty())
                                        <tfoot>
                                            <tr>
                                                <td colspan="5" class="text-end fw-semibold">Total</td>
                                                <td class="text-end fw-semibold">{{ number_format($lockedTotal, 2) }}</td>
                                            </tr>
                                        </tfoot>
                                        @endif
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="card mb-3">
                            <div class="card-header card-no-border py-2">
                                <h6 class="mb-0">Posted after the return was generated <span class="badge badge-light-warning ms-1">{{ $late->count() }}</span></h6>
                                <small class="text-muted">Tick the ones to add to this return. Only expenses due up to this return's month are shown, and the ticks cannot add up to more than the return.</small>
                            </div>
                            <div class="card-body pt-0">
                                @if($late->isEmpty())
                                <div class="text-center text-muted py-4">
                                    <span class="material-symbols-outlined" style="font-size:36px;">task_alt</span>
                                    <div class="mt-2">Nothing posted after this return was generated.</div>
                                    @if($older->isNotEmpty())
                                    <div class="small mt-1">There are older expenses on the account below. Tick any that belong on this return, then Reconcile.</div>
                                    @endif
                                    <a href="{{ $voucherUrl }}" class="btn btn-success btn-sm mt-3">Create voucher</a>
                                </div>
                                @else
                                <div class="table-responsive">
                                    <table class="table table-sm reconcile-table mb-0" id="lateTable">
                                        <thead>
                                            <tr>
                                                <th style="width:40px;"></th>
                                                <th>Type</th>
                                                <th>Particulars</th>
                                                <th>Property</th>
                                                <th>Date</th>
                                                <th class="text-end">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($late as $row)
                                            <tr>
                                                <td><input type="checkbox" class="form-check-input late-tick" value="{{ $row->id }}" data-amount="{{ number_format((float) $row->debit_amount, 2, '.', '') }}" id="late{{ $row->id }}"></td>
                                                <td><label for="late{{ $row->id }}" class="mb-0">{{ $row->entry_type_code }} <small class="text-muted">{{ $row->entry_description }}</small></label></td>
                                                <td>{{ $row->entry_particulars }}<div class="tick-note" id="note{{ $row->id }}">Not added: it would take the ticked total above the return amount.</div></td>
                                                <td>{{ $row->property_code ?: '-' }}</td>
                                                <td>{{ $row->entry_date ? \Carbon\Carbon::parse($row->entry_date)->format('d M Y') : '-' }}</td>
                                                <td class="text-end">{{ number_format((float) $row->debit_amount, 2) }}</td>
                                            </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                @endif
                            </div>
                        </div>

                        @if($older->isNotEmpty())
                        <div class="card mb-3">
                            <div class="card-header card-no-border py-2">
                                <h6 class="mb-0">Older expenses on the client account <span class="badge badge-light-info ms-1">{{ $older->count() }}</span></h6>
                                <small class="text-muted">Posted before this return was generated and not on it (for example a registration fee). Tick any that belong on this return. They do not hold the voucher back, and the ticks still cannot add up to more than the return.</small>
                            </div>
                            <div class="card-body pt-0">
                                <div class="table-responsive">
                                    <table class="table table-sm reconcile-table mb-0" id="olderTable">
                                        <thead>
                                            <tr>
                                                <th style="width:40px;"></th>
                                                <th>Type</th>
                                                <th>Particulars</th>
                                                <th>Property</th>
                                                <th>Date</th>
                                                <th class="text-end">Amount</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($older as $row)
                                            <tr>
                                                <td><input type="checkbox" class="form-check-input late-tick" value="{{ $row->id }}" data-amount="{{ number_format((float) $row->debit_amount, 2, '.', '') }}" id="older{{ $row->id }}"></td>
                                                <td><label for="older{{ $row->id }}" class="mb-0">{{ $row->entry_type_code }} <small class="text-muted">{{ $row->entry_description }}</small></label></td>
                                                <td>{{ $row->entry_particulars }}<div class="tick-note" id="note{{ $row->id }}">Not added: it would take the ticked total above the return amount.</div></td>
                                                <td>{{ $row->property_code ?: '-' }}</td>
                                                <td>{{ $row->entry_date ? \Carbon\Carbon::parse($row->entry_date)->format('d M Y') : '-' }}</td>
                                                <td class="text-end">{{ number_format((float) $row->debit_amount, 2) }}</td>
                                            </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        @endif

                    </div>

                    <div class="col-lg-4">
                        <div class="card">
                            <div class="card-header card-no-border py-2">
                                <h6 class="mb-0">Summary</h6>
                            </div>
                            <div class="card-body pt-0">
                                <div class="summary-line"><span>Return net amount</span><span id="sumReturn">{{ number_format($netBalance, 2) }}</span></div>
                                <div class="summary-line"><span>Ticked to add</span><span id="sumTicked">0.00</span></div>
                                <div class="summary-line total"><span>New net</span><span id="sumNet">{{ number_format($netBalance, 2) }}</span></div>

                                <div id="zeroWarning" class="alert alert-warning py-2 mt-3 mb-0" style="display:none; font-size:0.8rem;">
                                    This uses up the whole return, so there will be nothing to pay and the return is settled.
                                </div>

                                <div class="d-grid gap-2 mt-3">
                                    <button type="button" class="btn btn-warning btn-sm" id="reconcileBtn">Continue without adding</button>
                                    <a href="{{ $listUrl }}" class="btn btn-outline-secondary btn-sm">Back to listing</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

{{-- Confirm before the expenses are added --}}
<div class="modal fade" id="confirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title">Add these expenses to the return?</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="confirmNone" class="alert alert-info py-2 mb-0" style="display:none; font-size:0.8rem;">
                    Nothing is ticked, so nothing is added to the return. The expenses posted since it was generated stay on the client's account for a later return.
                </div>
                <div id="confirmSummary">
                    <div class="summary-line"><span>Expenses ticked</span><span id="confirmCount">0</span></div>
                    <div class="summary-line"><span>Total added</span><span id="confirmTicked">0.00</span></div>
                    <div class="summary-line total"><span>New net of the return</span><span id="confirmNet">0.00</span></div>
                </div>
                <div id="confirmZero" class="alert alert-warning py-2 mt-3 mb-0" style="display:none; font-size:0.8rem;">
                    This uses up the whole return, so there will be nothing to pay and the return is settled.
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-warning btn-sm" id="confirmReconcileBtn">Reconcile</button>
            </div>
        </div>
    </div>
</div>

{{-- Shown once the expenses have been added --}}
<div class="modal fade" id="successModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title d-flex align-items-center gap-1">
                    <span class="material-symbols-outlined" style="font-size:20px; color:#28a745;">task_alt</span> Return reconciled
                </h6>
            </div>
            <div class="modal-body">
                <p class="mb-0" id="successMessage"></p>
            </div>
            <div class="modal-footer py-2">
                <a href="{{ $listUrl }}" class="btn btn-outline-secondary btn-sm" id="successListBtn">Back to listing</a>
                <a href="{{ $voucherUrl }}" class="btn btn-success btn-sm" id="successVoucherBtn">Create voucher</a>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(document).ready(function () {
    var netCents = Math.round(@json((float) $netBalance) * 100);
    var storeUrl = @json($storeUrl);

    function money(cents) { return (cents / 100).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function tickedCents() {
        var sum = 0;
        $('.late-tick:checked').each(function () { sum += Math.round(parseFloat($(this).data('amount')) * 100); });
        return sum;
    }

    function refreshSummary() {
        var ticked = tickedCents();
        var newNet = netCents - ticked;
        $('#sumTicked').text(money(ticked));
        $('#sumNet').text(money(newNet));
        $('#zeroWarning').toggle(ticked > 0 && newNet === 0);
        // Nothing ticked is allowed: the accountant has looked at what was posted since and adds none of it
        $('#reconcileBtn').text($('.late-tick:checked').length === 0 ? 'Continue without adding' : 'Reconcile');
    }

    // A tick that would take the total above the return is refused: the box is unticked again with a short note
    $('.late-tick').on('change', function () {
        var $box = $(this);
        var id = $box.val();
        $('#note' + id).hide();

        if ($box.is(':checked') && tickedCents() > netCents) {
            $box.prop('checked', false);
            $('#note' + id).show();
            setTimeout(function () { $('#note' + id).fadeOut(); }, 4000);
        }

        refreshSummary();
    });

    function showAlert(message) {
        $('#reconcileAlert').text(message).show();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    $('#reconcileBtn').on('click', function () {
        var ticked = tickedCents();
        $('#confirmCount').text($('.late-tick:checked').length);
        $('#confirmTicked').text(money(ticked));
        $('#confirmNet').text(money(netCents - ticked));
        $('#confirmZero').toggle(ticked > 0 && netCents - ticked === 0);
        $('#confirmNone').toggle($('.late-tick:checked').length === 0);
        $('#confirmSummary').toggle($('.late-tick:checked').length > 0);
        $('#confirmReconcileBtn').text($('.late-tick:checked').length === 0 ? 'Continue' : 'Reconcile');
        $('#reconcileAlert').hide();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal')).show();
    });

    $('#confirmReconcileBtn').on('click', function () {
        var $btn = $(this);
        var ids = $('.late-tick:checked').map(function () { return $(this).val(); }).get();

        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span> Reconciling...');

        $.ajax({
            url: storeUrl,
            method: 'POST',
            dataType: 'json',
            data: { _token: '{{ csrf_token() }}', ids: ids },
            success: function (r) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal')).hide();

                if (!r.success) {
                    showAlert(r.message || 'The return could not be reconciled.');
                    $btn.prop('disabled', false).text(ids.length ? 'Reconcile' : 'Continue');
                    return;
                }

                $('#reconcileBtn').prop('disabled', true);
                $('.late-tick').prop('disabled', true);
                $('#successMessage').text(r.message || 'The expenses were added to the return.');
                $('#successListBtn').attr('href', r.list_url || '{{ $listUrl }}');
                $('#successVoucherBtn').attr('href', r.voucher_url || '{{ $voucherUrl }}').toggle(!r.settled);
                bootstrap.Modal.getOrCreateInstance(document.getElementById('successModal')).show();
            },
            error: function (xhr) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal')).hide();
                var message = (xhr.responseJSON && xhr.responseJSON.message) || 'The return could not be reconciled.';
                if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                    message = Object.values(xhr.responseJSON.errors)[0][0];
                }
                showAlert(message);
                $btn.prop('disabled', false).text(ids.length ? 'Reconcile' : 'Continue');
            }
        });
    });

    refreshSummary();
});
</script>
@endsection
