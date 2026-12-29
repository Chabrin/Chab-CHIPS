@extends('layouts.main')
@section('content')
@php
    $failed = $errors->any() && old('form_mode');
    $fieldError = fn ($field) => $errors->first($field);
@endphp
<style>
    .xw-note { background: #f7f9fc; border: 1px solid #e3e8ef; border-radius: 8px; padding: 10px 14px; font-size: .875rem; color: #44546a; }
    .xw-table thead th { background: #f6f8fb; color: #5b6b7c; font-size: .72rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; white-space: nowrap; }
    .xw-table td { vertical-align: middle; }
    .xw-table tr.xw-off > td { background: #fafafa; color: #7a8794; }
    .xw-name { font-weight: 600; color: #1f2d3d; }
    .xw-hint { font-size: .8125rem; color: #6b7a8c; }
    .xw-chip { display: inline-block; white-space: nowrap; font-size: .72rem; font-weight: 600; padding: 2px 9px; border-radius: 999px; background: #eef2f7; color: #5b6b7c; margin-left: 6px; vertical-align: middle; }
    .xw-chip.is-yes { background: #e6f5ec; color: #1f7a45; }
    .xw-chip.is-docs { background: #fdf3dc; color: #8a5a00; }
    .xw-chip.is-off { background: #f0f0f0; color: #777; }
    .xw-switch { position: relative; display: flex; align-items: flex-start; gap: .7rem; margin: 0 0 .9rem; cursor: pointer; }
    .xw-switch input[type=checkbox] { position: absolute; opacity: 0; width: 2.4rem; height: 1.35rem; margin: 0; cursor: pointer; }
    .xw-track { position: relative; flex: none; width: 2.4rem; height: 1.35rem; border-radius: 999px; background: #cbd5e1; transition: background-color .15s ease; margin-top: .1rem; }
    .xw-track::after { content: ""; position: absolute; top: .15rem; left: .15rem; width: 1.05rem; height: 1.05rem; border-radius: 50%; background: #fff; box-shadow: 0 1px 2px rgba(0, 0, 0, .25); transition: transform .15s ease; }
    .xw-switch input:checked + .xw-track { background: #2e9e5b; }
    .xw-switch input:checked + .xw-track::after { transform: translateX(1.05rem); }
    .xw-switch input:disabled + .xw-track { opacity: .55; }
    .xw-switch input:focus-visible + .xw-track { outline: 2px solid #3598db; outline-offset: 2px; }
    .xw-switch-title { font-weight: 600; color: #1f2d3d; }
    .xw-switch-help { font-size: .8125rem; color: #6b7a8c; }
</style>
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Ways of leaving</h5>
                            <small class="text-muted">The list HR picks from under "How they are leaving" when an exit is started. Add your own, and decide which need notice, supporting documents or a notice to clear.</small>
                        </div>
                        <div class="ms-auto d-flex gap-2">
                            <a href="{{ route('employee.termination.index') }}" class="btn btn-light btn-sm">Back to the exits</a>
                            <button type="button" class="btn btn-primary btn-sm d-flex align-items-center" id="addWay">
                                <span class="material-symbols-outlined">add_circle</span><span class="ms-1">Add a way of leaving</span>
                            </button>
                        </div>
                    </div>
                    <div class="card-body pt-2">
                        @if(session('success'))<div class="alert alert-success py-2">{{ session('success') }}</div>@endif
                        @if(session('error'))<div class="alert alert-danger py-2">{{ session('error') }}</div>@endif

                        <div class="xw-note mb-3">
                            The built-in ways have rules behind them (the shorter notice for probation, the severance for redundancy, what is done when someone dies). You can rename them and change their settings, but not delete them,
                            and two of them are used by other pages so they stay on. A way you add follows the plain rules: it asks for notice only if you say so, and sends no notice to clear unless you switch it on. Exits already made keep the way they were saved with, whatever you change here.
                        </div>

                        <div class="table-responsive">
                            <table class="table xw-table align-middle" id="waysTable">
                                <thead><tr><th>Order</th><th>Way of leaving</th><th>Notice</th><th>Documents</th><th>Notice to clear</th><th>Used by</th><th>Status</th><th></th></tr></thead>
                                <tbody>
                                    @foreach($ways as $way)
                                        @php $used = $usage[$way->id] ?? 0; @endphp
                                        <tr @class(['xw-off' => !$way->is_active]) data-way="{{ $way->id }}"
                                            data-name="{{ $way->name }}" data-hint="{{ $way->hint }}" data-notice="{{ $way->expects_notice ? 1 : 0 }}" data-documents="{{ $way->requires_documents ? 1 : 0 }}" data-clear="{{ $way->sends_clearance_notice ? 1 : 0 }}"
                                            data-active="{{ $way->is_active ? 1 : 0 }}" data-order="{{ $way->sort_order }}" data-core="{{ $way->is_core ? 1 : 0 }}" data-builtin="{{ $way->is_builtin ? 1 : 0 }}">
                                            <td class="text-muted">{{ $way->sort_order }}</td>
                                            <td>
                                                <span class="xw-name">{{ $way->name }}</span>@if($way->is_builtin)<span class="xw-chip">Built in</span>@endif
                                                @if($way->hint)<div class="xw-hint">{{ $way->hint }}</div>@endif
                                            </td>
                                            <td>@if($way->expects_notice)<span class="xw-chip is-yes">Expected</span>@else<span class="xw-chip">Not expected</span>@endif</td>
                                            <td>@if($way->requires_documents)<span class="xw-chip is-docs">Compulsory</span>@else<span class="xw-chip">Optional</span>@endif</td>
                                            <td>@if($way->sends_clearance_notice)<span class="xw-chip is-docs">Sent</span>@else<span class="xw-chip">Not sent</span>@endif</td>
                                            <td class="text-nowrap">{{ $used }} {{ $used === 1 ? 'exit' : 'exits' }}</td>
                                            <td>@if($way->is_active)<span class="xw-chip is-yes">On</span>@else<span class="xw-chip is-off">Switched off</span>@endif</td>
                                            <td class="text-end text-nowrap">
                                                <button type="button" class="btn btn-sm btn-outline-primary edit-way">Edit</button>
                                                @if(!$way->is_builtin && $used === 0)
                                                    <form method="POST" action="{{ route('employee.termination.ways.destroy', $way->id) }}" class="d-inline" onsubmit="return confirm('Delete {{ addslashes($way->name) }}? This cannot be undone.');">
                                                        @csrf @method('DELETE')
                                                        <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                                    </form>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="wayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content" id="wayForm" action="{{ route('employee.termination.ways.store') }}">
            @csrf
            <input type="hidden" name="form_mode" id="wayMode" value="add">
            <div class="modal-header">
                <h5 class="modal-title" id="wayTitle">Add a way of leaving</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="wayName">Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control @if($failed && $fieldError('name')) is-invalid @endif" name="name" id="wayName" maxlength="80" required placeholder="For example: Dismissal for absence">
                    @if($failed && $fieldError('name'))<div class="invalid-feedback d-block">{{ $fieldError('name') }}</div>@endif
                </div>
                <div class="mb-3">
                    <label class="form-label" for="wayHint">Explanation</label>
                    <input type="text" class="form-control @if($failed && $fieldError('hint')) is-invalid @endif" name="hint" id="wayHint" maxlength="255" placeholder="Shown under the list when this way is chosen">
                    @if($failed && $fieldError('hint'))<div class="invalid-feedback d-block">{{ $fieldError('hint') }}</div>@endif
                </div>
                <label class="xw-switch" for="wayNotice">
                    <input type="hidden" name="expects_notice" value="0"><input type="checkbox" name="expects_notice" value="1" id="wayNotice">
                    <span class="xw-track" aria-hidden="true"></span>
                    <span><span class="xw-switch-title">Notice is expected</span><span class="xw-switch-help d-block">The form asks for the date notice was given, and a warning shows when the notice was short.</span></span>
                </label>
                <label class="xw-switch" for="wayDocuments">
                    <input type="hidden" name="requires_documents" value="0"><input type="checkbox" name="requires_documents" value="1" id="wayDocuments">
                    <span class="xw-track" aria-hidden="true"></span>
                    <span><span class="xw-switch-title">Supporting documents are compulsory</span><span class="xw-switch-help d-block">At least one document, such as the letter, must be attached before an exit with this way can be saved or completed.</span></span>
                </label>
                <label class="xw-switch" for="wayClear">
                    <input type="hidden" name="sends_clearance_notice" value="0"><input type="checkbox" name="sends_clearance_notice" value="1" id="wayClear">
                    <span class="xw-track" aria-hidden="true"></span>
                    <span><span class="xw-switch-title">Send a notice to clear</span><span class="xw-switch-help d-block">When an exit with this way starts, the person is emailed to come and clear with the company within {{ (int) config('exits.clearance_notice_days', 14) }} days. Only after those days can their assets be recorded as not returned.</span></span>
                </label>
                <label class="xw-switch" for="wayActive">
                    <input type="hidden" name="is_active" id="wayActiveHidden" value="0"><input type="checkbox" name="is_active" value="1" id="wayActive">
                    <span class="xw-track" aria-hidden="true"></span>
                    <span><span class="xw-switch-title">On</span><span class="xw-switch-help d-block" id="wayActiveHelp">Switched-off ways cannot be chosen for a new exit. Exits already made keep them.</span></span>
                </label>
                <div>
                    <label class="form-label" for="wayOrder">Order</label>
                    <input type="number" class="form-control @if($failed && $fieldError('sort_order')) is-invalid @endif" name="sort_order" id="wayOrder" min="0" max="65000" step="1" placeholder="Last">
                    @if($failed && $fieldError('sort_order'))<div class="invalid-feedback d-block">{{ $fieldError('sort_order') }}</div>@endif
                    <div class="form-text">Where it appears in the list: smaller numbers first. Leave empty to put a new one last.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="waySave">Save</button>
            </div>
        </form>
    </div>
</div>

<script>
$(document).ready(function () {
    const modal = new bootstrap.Modal(document.getElementById('wayModal'));
    const addUrl = @json(route('employee.termination.ways.store'));
    const editUrl = @json(url('/hr/employee/termination/ways'));
    const failed = @json($failed ? ['mode' => old('form_mode'), 'id' => old('form_id'), 'values' => old()] : null);

    // Fills the form for a new way (values empty) or for one that exists
    function open(mode, id, values, core) {
        $('#wayMode').val(mode);
        $('#wayForm').attr('action', mode === 'edit' ? editUrl + '/' + id : addUrl);
        $('#wayTitle').text(mode === 'edit' ? 'Edit ' + (values.name || 'way of leaving') : 'Add a way of leaving');
        $('#wayName').val(values.name || '');
        $('#wayHint').val(values.hint || '');
        $('#wayNotice').prop('checked', String(values.notice) === '1');
        $('#wayDocuments').prop('checked', String(values.documents) === '1');
        $('#wayClear').prop('checked', String(values.clear) === '1');
        $('#wayOrder').val(values.order === undefined || values.order === null ? '' : values.order);
        // The two ways other pages create exits with always stay on
        const on = values.active === undefined ? true : String(values.active) === '1';
        $('#wayActive').prop('checked', core ? true : on).prop('disabled', !!core);
        $('#wayActiveHidden').val(core ? 1 : 0);
        $('#wayActiveHelp').text(core ? 'The Discipline and probation pages create exits with this way, so it stays on.' : 'Switched-off ways cannot be chosen for a new exit. Exits already made keep them.');
        modal.show();
    }

    $('#addWay').on('click', function () { open('add', null, { notice: 0, documents: 0, clear: 0, active: 1 }, false); });
    $('#waysTable').on('click', '.edit-way', function () {
        const $row = $(this).closest('tr');
        open('edit', $row.data('way'), {
            name: $row.attr('data-name'), hint: $row.attr('data-hint'), notice: $row.attr('data-notice'), documents: $row.attr('data-documents'), clear: $row.attr('data-clear'),
            active: $row.attr('data-active'), order: $row.attr('data-order')
        }, $row.attr('data-core') === '1');
    });

    // After a refused save the form opens again with what was typed
    if (failed) {
        const $row = failed.id ? $('#waysTable tr[data-way="' + failed.id + '"]') : $();
        open(failed.mode, failed.id, {
            name: failed.values.name, hint: failed.values.hint, notice: failed.values.expects_notice, documents: failed.values.requires_documents, clear: failed.values.sends_clearance_notice,
            active: failed.values.is_active, order: failed.values.sort_order
        }, $row.attr('data-core') === '1');
    }
});
</script>
@endsection
