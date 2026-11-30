@extends('layouts.main')
@section('content')
@php
    use App\Models\AkibaUpload as Upload;
    $pending = $upload->status === Upload::PENDING;
    $money = fn ($amount) => number_format((float) $amount, 2);
    $withoutConsent = $upload->rows()->whereNotNull('staff_id')->where('has_consent', false)->count();
    $canConfirm = $pending && $upload->problems_count === 0 && !$lockReason;
    $confirmText = $replaces
        ? 'This replaces the upload that was confirmed on ' . $replaces->confirmed_at?->format('d M Y') . ' (KES ' . $money($replaces->total_amount) . '). Continue?'
        : 'Confirm these amounts for ' . $month . '? Payroll will take them.';
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Akiba deductions: {{ $month }}
                                <span class="badge bg-{{ $upload->status_colour }} ms-2">{{ $upload->status_label }}</span>
                            </h5>
                            <small class="text-muted">
                                {{ $upload->original_name }} &middot; uploaded {{ $upload->created_at?->format('d M Y H:i') }} by {{ $upload->uploader?->name ?? 'unknown' }}
                                @if($upload->confirmed_at) &middot; confirmed {{ $upload->confirmed_at->format('d M Y H:i') }} by {{ $upload->confirmer?->name ?? 'unknown' }} @endif
                            </small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <a href="{{ route('akiba.index') }}" class="btn btn-light btn-sm">Back to the uploads</a>
                            <a href="{{ route('akiba.file', $encryptedId) }}" class="btn btn-outline-secondary btn-sm">Download the sheet</a>
                            @if($upload->status === Upload::CONFIRMED)
                                <a href="{{ route('akiba.report', $encryptedId) }}" class="btn btn-outline-primary btn-sm">Download the report for Akiba</a>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        @if($lockReason)
                            <div class="alert alert-secondary py-2">{{ $lockReason }}</div>
                        @endif
                        @if($replaces)
                            <div class="alert alert-warning py-2">
                                <strong>This month already has an upload.</strong> Confirming this one replaces the upload confirmed on {{ $replaces->confirmed_at?->format('d M Y') }}
                                by {{ $replaces->uploader?->name ?? 'unknown' }} (KES {{ $money($replaces->total_amount) }}).
                            </div>
                        @endif
                        @if($processedWarning)
                            <div class="alert alert-warning py-2">{{ $processedWarning }}</div>
                        @endif
                        @if($pending && $upload->problems_count > 0)
                            <div class="alert alert-danger py-2">
                                <strong>{{ $upload->problems_count }} row(s) have a problem.</strong> Nothing is applied until every row is fixed. Correct the sheet and upload it again.
                            </div>
                        @elseif($pending)
                            <div class="alert alert-success py-2">Every row is fine. Compare the totals below with Akiba's, then confirm.</div>
                        @endif
                        @if($withoutConsent > 0)
                            <div class="alert alert-warning py-2">
                                {{ $withoutConsent }} row(s) are for staff with no Akiba consent on file.
                                {{ config('akiba.require_consent') ? 'Payroll holds these amounts back until the consent is attached.' : 'They are flagged only: the amounts are still taken.' }}
                                @if($canAttachConsent)
                                    Use <strong>Attach consent</strong> beside a row below, or the Documents tab on the staff member's Edit page.
                                @else
                                    Attach the consent under Documents on the staff member's Edit page.
                                @endif
                            </div>
                        @endif
                        @if($errors->has('documents.akiba') || $errors->has('documents') || $errors->has('row_id'))
                            <div class="alert alert-danger py-2">{{ $errors->first('documents.akiba') ?: ($errors->first('documents') ?: $errors->first('row_id')) }}</div>
                        @endif

                        <div class="row g-2">
                            @foreach([
                                ['Rows in the sheet', $upload->rows_count],
                                ['Staff', $upload->staff_count],
                                ['Total (KES)', $money($upload->total_amount)],
                                ['Loan repayments (KES)', $money($upload->loan_total)],
                                ['Contributions (KES)', $money($upload->contribution_total)],
                                ['Rows with a problem', $upload->problems_count],
                            ] as [$label, $value])
                                <div class="col-6 col-md-4 col-xl-2">
                                    <div class="border rounded p-2 h-100" style="background:#fff;color:#24352c;">
                                        <div class="small text-muted text-uppercase">{{ $label }}</div>
                                        <div class="fw-semibold">{{ $value }}</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        @permission('create_akiba_uploads')
                        @if($pending)
                            <div class="d-flex flex-wrap gap-2 mt-3">
                                <form method="POST" action="{{ route('akiba.confirm', $encryptedId) }}" onsubmit="return confirm({{ \Illuminate\Support\Js::from($confirmText) }})">
                                    @csrf
                                    <button type="submit" class="btn btn-primary" {{ $canConfirm ? '' : 'disabled' }}>Confirm and apply to {{ $month }}</button>
                                </form>
                                <a href="{{ route('akiba.index') }}" class="btn btn-outline-primary">Upload a corrected file</a>
                                <form method="POST" action="{{ route('akiba.discard', $encryptedId) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-secondary">Drop this upload</button>
                                </form>
                            </div>
                            @error('file')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
                        @endif
                        @endpermission
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <h5 class="mb-0">Rows</h5>
                        <form method="GET" action="{{ route('akiba.show', $encryptedId) }}" class="ms-auto d-flex align-items-center gap-2">
                            <label for="show" class="form-label mb-0">Show</label>
                            <select name="show" id="show" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
                                <option value="all" {{ $show === 'all' ? 'selected' : '' }}>All rows ({{ $upload->rows_count }})</option>
                                <option value="problems" {{ $show === 'problems' ? 'selected' : '' }}>Rows with a problem ({{ $upload->problems_count }})</option>
                                <option value="warnings" {{ $show === 'warnings' ? 'selected' : '' }}>Rows with a note ({{ $upload->warnings_count }})</option>
                            </select>
                        </form>
                    </div>
                    <div class="card-body">
                        @if($rows->isEmpty())
                            <p class="text-muted mb-0">There are no rows to show.</p>
                        @else
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr><th>Row</th><th>Staff number</th><th>Name in the sheet</th><th>Type</th><th class="text-end">Amount (KES)</th><th>Result</th></tr>
                                </thead>
                                <tbody>
                                    @foreach($rows as $row)
                                        <tr>
                                            <td>{{ $row->row_number }}</td>
                                            <td>{{ $row->staff_number ?? '-' }}</td>
                                            <td>{{ $row->staff_name ?? '-' }}</td>
                                            <td>{{ $typeLabels[$row->type] ?? ($row->type_text ?: '-') }}</td>
                                            <td class="text-end">{{ $row->amount !== null ? $money($row->amount) : ($row->amount_text ?: '-') }}</td>
                                            <td>
                                                @if($row->hasProblems())
                                                    @foreach($row->problems as $problem)<div style="color:#b3261e;">{{ $problem }}</div>@endforeach
                                                @else
                                                    <span class="badge bg-success">OK</span>
                                                @endif
                                                @foreach($row->warnings ?? [] as $warning)<div class="small" style="color:#8a5a00;">{{ $warning }}</div>@endforeach
                                                @if($canAttachConsent && $row->staff_id && $row->has_consent === false)
                                                    <button type="button" class="btn btn-outline-primary btn-sm mt-1 py-0" data-bs-toggle="modal" data-bs-target="#akibaConsentModal"
                                                            data-row-id="{{ $row->id }}" data-staff="{{ $row->staff?->full_names ?? $row->staff_name }}">Attach consent</button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@if($canAttachConsent)
{{-- One form for every row: the button beside a row fills in who it is for --}}
<div class="modal fade" id="akibaConsentModal" tabindex="-1" aria-labelledby="akibaConsentTitle" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('akiba.consent', $encryptedId) }}" enctype="multipart/form-data" class="modal-content">
            @csrf
            <input type="hidden" name="row_id" id="akibaConsentRow" value="">
            <input type="hidden" name="show" value="{{ $show }}">
            <div class="modal-header">
                <h5 class="modal-title" id="akibaConsentTitle">Attach Akiba consent</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">For <strong id="akibaConsentStaff"></strong>. The signed agreement to Akiba deductions is saved with the staff member's documents, the same as on their Edit page.</p>
                <input type="file" name="documents[akiba]" id="akibaConsentFile" class="form-control" accept=".pdf,.png,.jpg,.jpeg" required>
                <small class="text-muted">A PDF or an image, up to 5 MB.</small>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Attach consent</button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection

@section('scripts')
@if($canAttachConsent)
<script>
    (function () {
        var modal = document.getElementById('akibaConsentModal');
        if (!modal) return;
        modal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            if (!button) return;
            document.getElementById('akibaConsentRow').value = button.getAttribute('data-row-id') || '';
            document.getElementById('akibaConsentStaff').textContent = button.getAttribute('data-staff') || '';
            document.getElementById('akibaConsentFile').value = '';
        });
    })();
</script>
@endif
@endsection
