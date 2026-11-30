@extends('layouts.main')
@section('styles')
<link rel="stylesheet" href="{{ asset('assets/css/return-workflow.css') }}?v={{ filemtime(public_path('assets/css/return-workflow.css')) }}">
@endsection
@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border recovery-toolbar">
                        <h4 class="mb-0">Recovery Details <span class="text-muted">- {{ $recovery->ref_number }}</span></h4>
                        <div class="recovery-toolbar-actions">
                            @if($isInvoiceRecovery && (int) $recovery->current_status_id === 1)
                            {{-- Always shown while the recovery is Pending; greyed out, with the reason on hover, when this user cannot act --}}
                            @php($canAct = $refusal === null)
                            <span @if(!$canAct) title="{{ $refusal }}" @endif>
                                <button type="button" id="po-confirm-btn" class="btn btn-success btn-sm d-flex align-items-center" @if(!$canAct) disabled style="pointer-events:none;" @endif>
                                    <span class="material-symbols-outlined me-1" style="font-size:18px;">check_circle</span>
                                    <span>Confirm</span>
                                </button>
                            </span>
                            <span @if(!$canAct) title="{{ $refusal }}" @endif>
                                <button type="button" id="po-reject-btn" class="btn btn-danger btn-sm d-flex align-items-center" @if($canAct) data-bs-toggle="modal" data-bs-target="#po-reject-modal" @else disabled style="pointer-events:none;" @endif>
                                    <span class="material-symbols-outlined me-1" style="font-size:18px;">cancel</span>
                                    <span>Reject</span>
                                </button>
                            </span>
                            @endif
                            @if((int) $recovery->current_status_id === 1)
                            <a href="{{ route('property.recoveries.edit', Crypt::encrypt($recovery->id)) }}" class="btn recovery-quiet btn-sm d-flex align-items-center">
                                <span class="material-symbols-outlined me-1" style="font-size:18px;">edit</span>
                                <span>Edit</span>
                            </a>
                            @endif
                            <a href="{{ route('property.recoveries.index') }}" class="btn btn-light btn-sm d-flex align-items-center">
                                <span class="material-symbols-outlined">arrow_back</span>
                                <span class="ms-1">Back to List</span>
                            </a>
                        </div>
                    </div>
                    <div class="card-body">
                        @if(!empty($relatedReturn))
                        @php($returnRoute = (int) $relatedReturn->paid_status === 1 ? 'processed.returns.details' : 'returns.details')
                        <section class="return-workflow-panel mb-3" aria-labelledby="related-return-heading">
                            <div class="return-workflow-heading">
                                <div>
                                    <h2 id="related-return-heading">Landlord return {{ $relatedReturn->return_code }}</h2>
                                    <p class="return-workflow-description">{{ $relatedReturn->paid_owner_correction_pending
                                        ? 'This recovery is confirmed. The revised landlord payout is awaiting approval on the return.'
                                        : 'This recovery is confirmed. Open the linked return to see its payout and approval status.' }}</p>
                                </div>
                                <a class="btn btn-primary btn-sm" href="{{ route($returnRoute, encrypt($relatedReturn->id)) }}{{ $relatedReturn->paid_owner_correction_pending ? '#approvals' : '' }}">Open landlord return</a>
                            </div>
                        </section>
                        @elseif($isInvoiceRecovery && (int) $recovery->current_status_id === 1 && $refusal)
                        <p class="return-workflow-panel">{{ $refusal }}</p>
                        @endif
                        <!-- Recovery Information -->
                        <div class="row mb-4">
                            <div class="col-md-12">
                                <h5 class="border-bottom pb-2 mb-3">Recovery Information</h5>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Reference Number</label>
                                <p class="fw-bold">{{ $recovery->ref_number ?? '-' }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Recovery Date</label>
                                <p class="fw-bold">{{ $recovery->recovery_date ? \Carbon\Carbon::parse($recovery->recovery_date)->format('d-m-Y') : '-' }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Amount</label>
                                <p class="fw-bold">KES {{ number_format($recovery->amount ?? 0, 2) }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Transaction Type</label>
                                <p class="fw-bold">{{ $recovery->transactionType->type_name ?? $recovery->type_id ?? '-' }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Status</label>
                                <p class="fw-bold">
                                    @php($badge = match((int) $recovery->current_status_id) { 5 => 'is-confirmed', 41 => 'is-rejected', default => '' })
                                    <span class="recovery-status {{ $badge }}">{{ $statusLabel }}</span>
                                </p>
                            </div>
                        </div>

                        @if($isInvoiceRecovery)
                        <!-- The invoice it settles, the proof, the receipt and the confirmation -->
                        <div class="row mb-4">
                            <div class="col-md-12">
                                <h5 class="border-bottom pb-2 mb-3">{{ $reason['label'] }}</h5>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Invoice</label>
                                <p class="fw-bold">{{ $invoice->reference_number ?? '-' }}</p>
                                <small class="text-muted">{{ $invoice->narration ?? '' }}</small>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Invoice total / still to pay</label>
                                <p class="fw-bold">KES {{ number_format((float) ($invoice->total_amount ?? 0), 2) }} / {{ number_format((float) ($invoice->current_balance ?? $invoice->total_amount ?? 0), 2) }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Proof (receipt / acknowledgement)</label>
                                <p class="fw-bold">{{ $recovery->proof_reference ?: '-' }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Who confirms</label>
                                <p class="fw-bold">{{ $confirmer }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Commission</label>
                                <p class="fw-bold">{{ $recovery->commisionable === 'Yes' ? 'Kept' : 'Marked for reversal' }}</p>
                                @if($recovery->commisionable !== 'Yes')
                                <small class="text-muted">Not applied yet: commission is worked out on the rent as before.</small>
                                @endif
                            </div>
                            @if((int) $recovery->current_status_id === 5)
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Receipt to the tenant</label>
                                <p class="fw-bold">{{ $recovery->ref_number }}</p>
                                <small class="text-muted">Settled by recovery: no cash came in.</small>
                            </div>
                            @endif
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Proof document</label>
                                <p class="mb-0">
                                    @if($recovery->proof_path && $canViewProof)
                                        <button type="button" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center" id="po-proof-btn" data-bs-toggle="modal" data-bs-target="#po-proof-modal">
                                            <span class="material-symbols-outlined me-1" style="font-size:18px;">description</span>
                                            <span>View document</span>
                                        </button>
                                    @elseif($recovery->proof_path)
                                        <span class="text-muted">No access to the document</span>
                                    @else
                                        <span class="{{ $reason['proof_required'] ? 'text-danger' : 'text-muted' }}">None attached</span>
                                    @endif
                                </p>
                            </div>
                            @if($actionedBy)
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">{{ (int) $recovery->current_status_id === 41 ? 'Rejected by' : 'Confirmed by (user)' }}</label>
                                <p class="fw-bold">{{ $actionedBy }}</p>
                                <small class="text-muted">{{ $recovery->actioned_at ? $recovery->actioned_at->format('d-m-Y H:i') : '' }}</small>
                            </div>
                            @endif
                            @if($recovery->rejection_reason)
                            <div class="col-md-6 mb-3">
                                <label class="form-label text-muted">Rejection reason</label>
                                <p class="fw-bold">{{ $recovery->rejection_reason }}</p>
                            </div>
                            @endif
                            @if((int) $recovery->current_status_id === 1 && $refusal !== null)
                            <div class="col-md-12">
                                <div class="alert alert-info py-2 mb-0">{{ $refusal }}</div>
                            </div>
                            @endif
                        </div>
                        @endif

                        <!-- Client & Property Information -->
                        <div class="row mb-4">
                            <div class="col-md-12">
                                <h5 class="border-bottom pb-2 mb-3">Client & Property Information</h5>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Client</label>
                                <p class="fw-bold">{{ $recovery->client->names ?? '-' }}</p>
                                <small class="text-muted">{{ $recovery->client->reference_number ?? '' }}</small>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Property</label>
                                <p class="fw-bold">{{ $recovery->property->property_name ?? '-' }}</p>
                                <small class="text-muted">{{ $recovery->property->reference_number ?? '' }}</small>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Zone</label>
                                <p class="fw-bold">{{ $recovery->zone->zone_name ?? '-' }}</p>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">SLA Reference</label>
                                <p class="fw-bold">{{ $recovery->sla->reference_number ?? $recovery->sla_id ?? '-' }}</p>
                            </div>
                        </div>

                        <!-- Tenant & Lease Information -->
                        <div class="row mb-4">
                            <div class="col-md-12">
                                <h5 class="border-bottom pb-2 mb-3">Tenant & Lease Information</h5>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Unit</label>
                                <p class="fw-bold">{{ $recovery->unit->unit_number ?? $recovery->unit->unit_name ?? $recovery->unit_id ?? '-' }}</p>
                                @if(!empty($recovery->unit->unit_name) && $recovery->unit->unit_name !== ($recovery->unit->unit_number ?? null))
                                <small class="text-muted">{{ $recovery->unit->unit_name }}</small>
                                @endif
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Tenant</label>
                                <p class="fw-bold">{{ $recovery->tenant->names ?? $recovery->tenant_id ?? '-' }}</p>
                                <small class="text-muted">{{ $recovery->tenant->reference_number ?? '' }}</small>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Lease</label>
                                <p class="fw-bold">{{ $recovery->lease->ref_number ?? $recovery->lease_id ?? '-' }}</p>
                                @if($recovery->lease && $recovery->lease->date_start)
                                <small class="text-muted">{{ \Carbon\Carbon::parse($recovery->lease->date_start)->format('d-m-Y') }}{{ $recovery->lease->date_end ? ' to ' . \Carbon\Carbon::parse($recovery->lease->date_end)->format('d-m-Y') : '' }}</small>
                                @endif
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Offset Invoice</label>
                                <p class="fw-bold">{{ $invoice->reference_number ?? $recovery->offset_invoice_id ?? '-' }}</p>
                            </div>
                        </div>

                        <!-- Additional Information -->
                        <div class="row mb-4">
                            <div class="col-md-12">
                                <h5 class="border-bottom pb-2 mb-3">Additional Information</h5>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label text-muted">Commissionable</label>
                                <p class="fw-bold">
                                    @if($recovery->commisionable === 'Yes')
                                        <span class="badge bg-success">Yes</span>
                                    @else
                                        <span class="badge bg-secondary">No</span>
                                    @endif
                                </p>
                            </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@if($recovery->proof_path && $canViewProof)
<style>
    .po-proof-dialog { max-width: 1000px; }
    /* The app's left menu is 253px wide and sits above the backdrop: place the window inside the page area, not the whole screen */
    @media (min-width: 1200px) {
        .po-proof-dialog {
            width: 1000px;
            max-width: calc(100vw - 253px - 2rem);
            margin-left: calc(253px + max(1rem, (100vw - 253px - 1000px) / 2));
            margin-right: 1rem;
        }
    }
</style>
<div class="modal fade" id="po-proof-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable po-proof-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h6 class="modal-title mb-0">Proof document</h6>
                    <small class="text-muted">{{ $recovery->proof_name }} - attached by {{ $proofBy ?? '-' }}{{ $recovery->proof_uploaded_at ? ' on ' . $recovery->proof_uploaded_at->format('d-m-Y H:i') : '' }}</small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <iframe id="po-proof-frame" title="Proof document" data-src="{{ route('property.recoveries.proof', Crypt::encrypt($recovery->id)) }}" style="width:100%;height:75vh;border:0;"></iframe>
            </div>
            <div class="modal-footer">
                <a class="btn btn-outline-secondary btn-sm" href="{{ route('property.recoveries.proof', Crypt::encrypt($recovery->id)) }}?download=1">Download</a>
                <a class="btn btn-outline-primary btn-sm" target="_blank" href="{{ route('property.recoveries.proof', Crypt::encrypt($recovery->id)) }}">Open in a new tab</a>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<script>
    // The PDF is fetched only when the modal opens, and dropped when it closes
    (function () {
        var modal = document.getElementById('po-proof-modal');
        var frame = document.getElementById('po-proof-frame');
        modal.addEventListener('show.bs.modal', function () { frame.setAttribute('src', frame.getAttribute('data-src')); });
        modal.addEventListener('hidden.bs.modal', function () { frame.setAttribute('src', 'about:blank'); });
    })();
</script>
@endif

@if($isInvoiceRecovery && $refusal === null)
<div class="modal fade" id="po-reject-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Reject recovery</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="po-reject-reason">Reason <span class="text-danger">*</span></label>
                <textarea class="form-control" id="po-reject-reason" rows="3" maxlength="500"></textarea>
                <div id="po-reject-error" class="text-danger small mt-1 d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger btn-sm" id="po-reject-submit">Reject</button>
            </div>
        </div>
    </div>
</div>

<script>
    (function () {
        var token = '{{ csrf_token() }}';
        var base = '{{ url('/property/recovery/' . Crypt::encrypt($recovery->id)) }}';

        function send(action, body, done) {
            fetch(base + '/' + action, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify(body || {})
            }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); })
              .then(done)
              .catch(function () { done({ ok: false, body: { message: 'The request failed. Please try again.' } }); });
        }

        document.getElementById('po-confirm-btn').addEventListener('click', function () {
            if (!confirm('Confirm this recovery? The tenant invoice will be paid down, the tenant given a receipt and the client ledger debited. This cannot be undone.')) { return; }
            var button = this;
            button.disabled = true;
            send('confirm', {}, function (res) {
                alert(res.body.message || (res.ok ? 'Confirmed.' : 'Failed.'));
                if (res.ok) { window.location.reload(); } else { button.disabled = false; }
            });
        });

        document.getElementById('po-reject-submit').addEventListener('click', function () {
            var reason = document.getElementById('po-reject-reason').value.trim();
            var error = document.getElementById('po-reject-error');
            if (reason === '') { error.textContent = 'Give the reason for rejecting.'; error.classList.remove('d-none'); return; }
            this.disabled = true;
            var button = this;
            send('reject', { reason: reason }, function (res) {
                if (res.ok) { window.location.reload(); return; }
                error.textContent = res.body.message || 'Failed.'; error.classList.remove('d-none'); button.disabled = false;
            });
        });
    })();
</script>
@endif
@endsection
