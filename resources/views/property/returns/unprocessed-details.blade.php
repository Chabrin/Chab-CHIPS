@extends('layouts.main')

@section('styles')
<link rel="stylesheet" href="{{ asset('assets/css/return-statement.css') }}?v={{ filemtime(public_path('assets/css/return-statement.css')) }}">
<link rel="stylesheet" href="{{ asset('assets/css/return-workflow.css') }}?v={{ filemtime(public_path('assets/css/return-workflow.css')) }}">
@endsection

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card card-no-border">
                    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
                        <h5 class="mb-0 text-break" id="header-title">{{ $headerInfo['heading'] }}</h5>
                        <a href="{{ route('returns.batches.index') }}" class="btn btn-primary btn-sm">
                            <span class="material-symbols-outlined" style="font-size:16px;vertical-align:middle;">arrow_back</span> Back
                        </a>
                    </div>
                    <div class="card-body py-2 px-3">

                        {{-- Tabs for switching between returns --}}
                        @if($allReturns->count() > 1)
                        <style>
                            #return-tabs .nav-link {
                                color: #555;
                                background: none;
                                border: none;
                                border-bottom: 3px solid transparent;
                                border-radius: 0;
                                font-weight: 500;
                                transition: color .2s, border-color .2s;
                            }

                            #return-tabs .nav-link:hover {
                                color: #7366ff;
                                border-bottom-color: #c5c0ff;
                            }

                            #return-tabs .nav-link.active {
                                color: #7366ff;
                                font-weight: 600;
                                background: none;
                                border-bottom: 3px solid #7366ff;
                            }
                        </style>
                        <ul class="nav mb-2 border-bottom" id="return-tabs" style="font-size:0.80rem;">
                            @foreach($allReturns as $ret)
                            <li class="nav-item">
                                <a href="#" class="nav-link py-1 px-3 {{ $ret->id == $return->id ? 'active' : '' }}"
                                    data-enc-id="{{ encrypt($ret->id) }}" data-return-code="{{ $ret->return_code }}">
                                    {{ $ret->return_type }}
                                    <span class="spinner-border spinner-border-sm ms-1 d-none" style="width:.8rem;height:.8rem;" role="status"></span>
                                </a>
                            </li>
                            @endforeach
                        </ul>
                        @endif

                        <div class="d-flex flex-wrap gap-3 text-muted mb-3" id="header-info">
                            <span>Landlord <strong class="text-body" id="hdr-landlord">{{ $headerInfo['landlord_label'] }}</strong></span>
                            <span>Return reference <strong class="text-body" id="hdr-return-code">{{ $headerInfo['return_code'] }}</strong></span>
                        </div>
                        @if(!empty($headerInfo['merged']))
                        <!-- Merged return: the property returns it covers -->
                        <div id="merged-summary" class="border rounded p-3 mb-3">
                            <div class="fw-bold mb-1">Merged return{{ $headerInfo['merged']['batch_reference'] ? ' &middot; batch ' . $headerInfo['merged']['batch_reference'] : '' }}</div>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered mb-1">
                                    <thead class="table-light"><tr><th>Property</th><th>Return</th><th class="text-end">Net</th><th>Status</th></tr></thead>
                                    <tbody>
                                        @foreach($headerInfo['merged']['properties'] as $row)
                                        <tr>
                                            <td>{{ $row['property'] }}</td>
                                            <td><a href="{{ $row['url'] }}">{{ $row['return_code'] }}</a></td>
                                            <td class="text-end">{{ number_format($row['net'], 2) }}</td>
                                            <td>{{ $row['status'] }}</td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr><td colspan="2" class="text-end">Total of property returns</td><td class="text-end">{{ number_format($headerInfo['merged']['total'], 2) }}</td><td></td></tr>
                                        <tr><td colspan="2" class="text-end">Less landlord deductions (listed below)</td><td class="text-end">{{ number_format($headerInfo['merged']['deductions'], 2) }}</td><td></td></tr>
                                        <tr class="fw-bold"><td colspan="2" class="text-end">Net payable</td><td class="text-end">{{ number_format($headerInfo['merged']['net'], 2) }}</td><td></td></tr>
                                    </tfoot>
                                </table>
                            </div>
                            <div class="text-muted">Paid into: {{ $headerInfo['merged']['bank'] ? trim(($headerInfo['merged']['bank']['bank_name'] ?? '') . ' ' . ($headerInfo['merged']['bank']['account_name'] ?? '') . ' ' . ($headerInfo['merged']['bank']['account_number'] ?? '')) : 'no bank account chosen for this batch: paid by cheque' }}</div>
                        </div>
                        @endif


                        <section class="return-workflow-panel mb-3" id="paid-owner-correction" hidden aria-labelledby="paid-owner-correction-title">
                            <div class="return-workflow-heading">
                                <div>
                                    <h2 id="paid-owner-correction-title"></h2>
                                    <p class="return-workflow-description" id="paid-owner-correction-description"></p>
                                </div>
                                <button type="button" class="btn btn-outline-primary btn-sm" id="review-corrected-approval" hidden>View approval steps</button>
                            </div>
                            <div id="paid-owner-correction-items"></div>
                            <form id="paid-owner-correction-form" class="return-workflow-form" hidden>
                                <label for="paid-owner-correction-reason" class="form-label">Reason for sending back</label>
                                <textarea class="form-control form-control-sm mb-2" id="paid-owner-correction-reason" rows="2" minlength="5" maxlength="500" required placeholder="Explain why the payout needs to change"></textarea>
                                <button class="btn btn-primary btn-sm" type="submit">Send Back for Correction</button>
                                <p class="return-workflow-description mt-2">The revised return goes back to the field officer. Any pending voucher for the old amount is cancelled.</p>
                            </form>
                            <p class="text-danger mt-2 mb-0" id="paid-owner-correction-error" role="alert" hidden></p>
                        </section>

                        <!-- Content Tabs: Detail Lines / Approvals -->
                        <style>
                            #contentTabs .nav-link {
                                color: #555;
                                font-weight: 600;
                                font-size: 0.88rem;
                                border: none;
                                border-bottom: 3px solid transparent;
                                border-radius: 0;
                                padding: 8px 18px;
                                transition: color .2s, border-color .2s;
                            }

                            #contentTabs .nav-link:hover {
                                color: #3598db;
                                border-bottom-color: #b8dcf0;
                            }

                            #contentTabs .nav-link.active {
                                color: #3598db;
                                font-weight: 700;
                                background: none;
                                border-bottom: 3px solid #3598db;
                            }
                        </style>
                        <ul class="nav nav-tabs border-bottom mb-0" id="contentTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="details-content-tab" data-bs-toggle="tab" data-bs-target="#details-lines-content" type="button" role="tab">
                                    <i class="fa fa-list me-1"></i> Statement
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="approvals-content-tab" data-bs-toggle="tab" data-bs-target="#approvals-content" type="button" role="tab">
                                    <i class="fa fa-check-circle me-1"></i> Approvals
                                </button>
                            </li>
                            <li class="ms-auto d-flex align-items-center gap-2">
                                <a href="{{ route('returns.pdf', encrypt($return->id)) }}" id="pdf-link" class="btn btn-primary btn-sm py-0 px-2 d-flex align-items-center">
                                    <span class="material-symbols-outlined" style="font-size:14px;">picture_as_pdf</span>
                                    <span class="ms-1" id="pdf-btn-text" style="font-size:0.72rem;">PDF</span>
                                    <span id="pdf-spinner" class="spinner-border spinner-border-sm ms-1 d-none" style="width:.7rem;height:.7rem;"></span>
                                </a>
                                <a href="{{ route('returns.excel', encrypt($return->id)) }}" id="excel-link" class="btn btn-sm py-0 px-2 d-flex align-items-center" style="background-color:#00674F;border-color:#00674F;color:#fff;">
                                    <span class="material-symbols-outlined" style="font-size:14px;">download</span>
                                    <span class="ms-1" style="font-size:0.72rem;">Excel</span>
                                </a>
                            </li>
                        </ul>

                        <div class="tab-content" id="contentTabsContent">
                            <!-- Detail Lines Tab -->
                            <div class="tab-pane fade show active pt-2" id="details-lines-content" role="tabpanel">
                        <div id="override-banner" class="alert alert-warning py-2 mb-2" style="font-size:0.78rem;" hidden></div>
                        <details id="return-transaction-details" class="mb-3 border rounded p-2">
                            <summary class="fw-semibold">Transaction details and processing totals</summary>
                                <style>
                                    #details-table td,
                                    #details-table th {
                                        padding: 2px 4px !important;
                                        font-size: 0.78rem !important;
                                        line-height: 1.2;
                                    }
                                </style>
                                <div class="table-responsive custom-scrollbar">
                                    <table class="display" id="details-table" style="width:100%;font-size:0.66rem;">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>Narration</th>
                                                <th>Tenant</th>
                                                <th>Unit</th>
                                                <th>Description</th>
                                                <th>Dr/Cr</th>
                                                <th class="text-end">Amt</th>
                                                <th class="text-end">Net</th>
                                                <th class="text-end">Pay %</th>
                                                <th class="text-center">Payable?</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>
                        <!-- Financial Summary -->
                        <style>
                            .summary-table tbody tr:nth-child(odd) {
                                background-color: #fff;
                            }

                            .summary-table tbody tr:nth-child(even) {
                                background-color: #fff;
                            }
                        </style>
                        <div id="financial-summary" class="row mb-1 gx-2"
                            data-paid-status="{{ $return->paid_status }}"
                            data-approved-status="{{ $return->approved_status }}"
                            data-enc-id="{{ encrypt($return->id) }}"
                            data-units-url="{{ route('ajax.returns.units', encrypt($return->id)) }}"
                            data-summary-base="{{ url('/ajax/returns') }}"
                            data-recovery-url="{{ url('/ajax/returns/lines') }}">
                            <div class="col-md-6">
                                <table class="table table-borderless table-sm mb-0 summary-table" style="font-size:0.72rem;">
                                    <tbody id="credits-debits-body">
                                        <tr>
                                            <td class="py-1 fw-bold" width="50%" colspan="2">Credits</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1 ps-3">Rent</td>
                                            <td class="text-end py-1" id="val-rent">{{ number_format($lineTotals->rent_total ?? 0, 2) }}</td>
                                        </tr>
                                        <tr id="row-add-back" style="{{ ($lineTotals->add_back ?? 0) > 0 ? '' : 'display:none;' }}">
                                            <td class="text-muted py-1 ps-3">Add Back Deductions</td>
                                            <td class="text-end py-1" id="val-add-back">{{ number_format($lineTotals->add_back ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="py-1 fw-bold ps-3">Total Credits</td>
                                            <td class="text-end py-1 fw-bold" style="color:#3598db;" id="val-total-cr">{{ number_format($lineTotals->total_cr ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="py-1 fw-bold" colspan="2">Debits</td>
                                        </tr>
                                        <tr id="row-deductions" style="{{ ($lineTotals->deductions ?? 0) > 0 ? '' : 'display:none;' }}">
                                            <td class="text-muted py-1 ps-3">Deductions Before Commission</td>
                                            <td class="text-end py-1" id="val-deductions">{{ number_format($lineTotals->deductions ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1 ps-3">Commissionable Total</td>
                                            <td class="text-end py-1" id="val-comm-total">{{ number_format($return->commission_total ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1 ps-3" id="lbl-commission">Commission @ {{ number_format($return->commission_rate ?? 0, 2) }}%</td>
                                            <td class="text-end py-1" id="val-commission">{{ number_format($lineTotals->commission ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1 ps-3">VAT on Commission</td>
                                            <td class="text-end py-1" id="val-vat">{{ number_format($lineTotals->vat ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="py-1 fw-bold ps-3">Total Debits</td>
                                            <td class="text-end py-1 fw-bold" style="color:#3598db;" id="val-total-dr">{{ number_format($lineTotals->total_dr ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="fw-bold py-1">Net Amount (Credits − Debits)</td>
                                            <td class="text-end py-1 fw-bold" style="color:#3598db;" id="val-net">{{ number_format(($lineTotals->total_cr ?? 0) - ($lineTotals->total_dr ?? 0), 2) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="col-md-6">
                                <table class="table table-borderless table-sm mb-0 summary-table" style="font-size:0.72rem;">
                                    <tbody>
                                        <tr>
                                            <td class="text-muted py-1" width="50%">Status</td>
                                            <td class="text-end py-1" id="val-status">
                                                {{ $return->approved_status == 1 ? 'Approved' : 'Pending Approval' }}
                                            </td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1">Prepared By</td>
                                            <td class="text-end py-1" id="val-prepared-by">{{ $return->prepared_by ?? '-' }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1">Payment Status</td>
                                            <td class="text-end py-1" id="val-paid-status">Unpaid</td>
                                        </tr>
                                        <tr>
                                            <td colspan="2" class="py-1" style="border-top:1px solid #dee2e6;">Threshold Summary</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1">Payable Units</td>
                                            <td class="text-end py-1" id="val-payable-units">{{ ($return->payable_units ?? 0) }} / {{ ($return->total_units ?? 0) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1">Payable Amount</td>
                                            <td class="text-end py-1" id="val-payable-amount">{{ number_format($return->payable_amount ?? 0, 2) }}</td>
                                        </tr>
                                        <tr>
                                            <td class="text-muted py-1">Withheld Amount</td>
                                            <td class="text-end py-1" id="val-non-payable-amount">{{ number_format($return->non_payable_amount ?? 0, 2) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="row mb-1" id="remarks-row" style="{{ ($return->remarks || $return->remarks_2) ? '' : 'display:none;' }}">
                            <div class="col-12">
                                <div class="p-1" style="font-size:0.7rem;color:#212529;" id="val-remarks">Remarks: {{ $return->remarks }} {{ $return->remarks_2 }}</div>
                            </div>
                        </div>

                        </details>
                        <div id="return-statement" aria-live="polite"><p class="text-muted py-3">Loading return statement...</p></div>
                            </div><!-- /details-lines-content -->

                            <!-- Approvals Tab -->
                            <div class="tab-pane fade pt-2" id="approvals-content" role="tabpanel">
                                <div id="approvals-loader" class="text-center py-4">
                                    <div class="spinner-border text-primary" role="status">
                                        <span class="visually-hidden">Loading...</span>
                                    </div>
                                    <p class="mt-2 text-muted">Loading approval workflow...</p>
                                </div>

                                <p id="approval-feedback" class="return-workflow-description my-2" role="status" hidden></p>
                                <section class="return-workflow-panel mb-3" id="approval-next-step" hidden aria-labelledby="approval-stage">
                                    <div class="return-workflow-heading">
                                        <div>
                                            <h2 id="approval-stage"></h2>
                                            <p class="return-workflow-description" id="approval-instructions"></p>
                                        </div>
                                        <div class="return-workflow-amount" id="approval-payout" hidden>
                                            <small>Landlord payout</small>
                                            <strong id="approval-payout-value"></strong>
                                        </div>
                                    </div>
                                    <div class="return-workflow-actions" id="action-buttons-section" hidden>
                                        <button type="button" class="btn btn-primary btn-sm" id="forward-btn" hidden><span class="js-forward-label">Forward for approval</span></button>
                                        <button type="button" class="btn btn-primary btn-sm" id="approve-btn" data-bs-toggle="modal" data-bs-target="#approveModal" hidden><span class="js-action-label">Approve</span></button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" id="reject-btn" data-bs-toggle="modal" data-bs-target="#rejectModal" hidden>Send back</button>
                                    </div>
                                </section>
                                <div class="return-workflow-grid" id="approvals-main-content" hidden>
                                    <section class="return-workflow-box" aria-labelledby="approval-steps-title">
                                        <h2 id="approval-steps-title">Approval steps</h2>
                                        <div id="compact-timeline"></div>
                                    </section>
                                    <section class="return-workflow-box" aria-labelledby="approval-history-title">
                                        <h2 id="approval-history-title">Approval history</h2>
                                        <div id="comments-trail"></div>
                                    </section>
                                </div>
                            </div><!-- /approvals-content -->
                        </div><!-- /tab-content -->

                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Recovery Modal -->
<div class="modal fade" id="recoveryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2" style="background:#7366ff;color:#fff;">
                <h6 class="modal-title d-flex align-items-center gap-1 mb-0" style="font-size:0.85rem;">
                    <span class="material-symbols-outlined" style="font-size:16px;">local_police</span>
                    Mark Recovery
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div class="mb-2" style="font-size:0.78rem;">
                    <strong id="rec-tenant-name"></strong>
                    <span class="text-muted ms-2" id="rec-unit-code" style="font-size:0.72rem;"></span>
                </div>
                <div class="mb-3">
                    <label class="form-label" style="font-size:0.78rem;font-weight:600;">Recovery Reason <span class="text-danger">*</span></label>
                    <select class="form-select form-select-sm" id="rec-reason-select">
                        <option value="">-- Select Reason --</option>
                        <option value="34">Paid Vacant</option>
                        <option value="35">Sat Deposit</option>
                        <option value="36">Absconded</option>
                        <option value="37">Paid Owner</option>
                    </select>
                </div>
                <div id="rec-feedback" class="alert d-none py-1" style="font-size:0.75rem;"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary" id="rec-save-btn" style="background:#7366ff;border-color:#7366ff;">
                    <span class="material-symbols-outlined" style="font-size:14px;vertical-align:middle;">save</span> Save
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Override Modal: ask to pay or hold back one rent line against the 85% rule -->
<div class="modal fade" id="overrideModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header py-2" style="background:#b45309;color:#fff;">
                <h6 class="modal-title d-flex align-items-center gap-1 mb-0" style="font-size:0.85rem;">
                    <span class="material-symbols-outlined" style="font-size:16px;">swap_horiz</span>
                    Override the 85% rule
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-3">
                <div class="mb-2" style="font-size:0.78rem;">
                    <strong id="ovr-tenant-name"></strong>
                    <span class="text-muted ms-2" id="ovr-unit-code" style="font-size:0.72rem;"></span>
                </div>
                <p id="ovr-explain" class="mb-2" style="font-size:0.78rem;"></p>
                <div class="mb-2" style="font-size:0.78rem;">Request: <strong id="ovr-action-label"></strong></div>
                <div class="mb-2">
                    <label class="form-label" for="ovr-reason" style="font-size:0.78rem;font-weight:600;">Reason <span class="text-danger">*</span></label>
                    <textarea class="form-control form-control-sm" id="ovr-reason" rows="3" maxlength="1500"></textarea>
                </div>
                <p class="text-muted mb-2" style="font-size:0.72rem;">The request goes to the approvers set up in Approval Setup. The return does not change until the last one approves; you then regenerate the return to apply it.</p>
                <div id="ovr-feedback" class="alert d-none py-1" style="font-size:0.75rem;"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary" id="ovr-save-btn" style="background:#b45309;border-color:#b45309;">Send for approval</button>
            </div>
        </div>
    </div>
</div>

<!-- Approve Modal -->
<div class="modal fade" id="approveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title"><i class="fa fa-check-circle me-2 text-success"></i><span class="js-action-label">Approve</span> Return</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="approval-confirm-description"></p>
                <div class="mb-3">
                    <label class="form-label">Comments (Optional)</label>
                    <textarea class="form-control" id="approve-comments" rows="3" placeholder="Add any comments..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="confirm-approve-btn">
                    <i class="fa fa-check me-1"></i> Confirm <span class="js-action-label">Approval</span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Reject Modal -->
<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Send return back</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Choose the step that should review this return again and enter your reason.</p>
                <div class="mb-3">
                    <label class="form-label">Return to Level <span class="text-danger">*</span></label>
                    <select class="form-select" id="return-to-level" required>
                        <option value="">-- Select Level --</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="reject-reason" rows="3" placeholder="Enter reason for rejection..." required></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirm-reject-btn">
                    <i class="fa fa-times me-1"></i> Send back
                </button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/return-statement.js') }}?v={{ filemtime(public_path('assets/js/return-statement.js')) }}"></script>

<script>
    $(document).ready(function() {
        var $meta = $('#financial-summary');
        var summaryBaseUrl = $meta.data('summary-base');
        var currentEncId = $meta.data('enc-id');
        var currentUnitsUrl = $meta.data('units-url');
        var recoveryBaseUrl = $meta.data('recovery-url');
        var csrfToken = $('meta[name="csrf-token"]').attr('content');
        var approvalsLoaded = false;
        var isEditable = ($meta.data('paid-status') == 0 && $meta.data('approved-status') == 0);
        // Overrides of the 85% rule: per rent line (keyed by encrypted line id) and the banner, loaded after the lines
        var overrideState = {lines: {}, banner: null};
        var overrideInboxUrl = @json(route('unit-changes.index'));

        // Pads every number in a code so codes compare in natural order: B2 before B10
        function naturalKey(value) {
            return String(value || '').toLowerCase().replace(/\d+/g, function(n) {
                return n.padStart(12, '0');
            });
        }

        var table = $('#details-table').DataTable({
            data: [],
            columns: [{
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(d, t, r, m) {
                        return m.row + 1;
                    }
                },
                {
                    data: 'narration'
                },
                {
                    data: 'tenant_name'
                },
                {
                    data: 'unit_code',
                    render: function(d, type) {
                        // Sort and type detection use the natural key (B2 before B10); the cell still shows the code as it is
                        return (type === 'sort' || type === 'type') ? naturalKey(d) : d;
                    }
                },
                {
                    data: 'entry_description',
                    render: function(d) {
                        return '<small>' + (d || '-') + '</small>';
                    }
                },
                {
                    data: 'dr_cr',
                    render: function(d) { return d || '-'; }
                },
                {
                    data: 'amount_payable_landlord',
                    className: 'text-end'
                },
                {
                    data: 'net_amount',
                    className: 'text-end',
                    render: function(d) { return d || '0.00'; }
                },
                {
                    data: 'pay_percentage',
                    className: 'text-end',
                    render: function(d) {
                        if (!d || d === '' || d === '0') return '0.00';
                        return parseFloat(d).toFixed(2);
                    }
                },
                {
                    data: 'payable_status',
                    className: 'text-center',
                    orderable: false,
                    render: function(d, t, r) {
                        var ps = parseInt(d, 10);
                        var label = ps === 1 ? 'Payable' : 'Not Payable';
                        var reason = r.payable_status_reason ? '<br><small class="text-muted" style="font-size:0.62rem;">' + escapeAttr(r.payable_status_reason) + '</small>' : '';
                        var ov = (overrideState.lines[r.line_id] || {}).override;
                        if (ov && ov.state === 'pending') {
                            reason += '<br><a href="' + escapeAttr(ov.url) + '" target="_blank" rel="noopener" class="badge bg-warning text-dark" style="font-size:0.6rem;">Override pending · ' + escapeAttr(ov.reference) + '</a>';
                        } else if (ov && ov.state === 'approved') {
                            reason += '<br><span class="badge bg-info text-dark" style="font-size:0.6rem;">Override approved · regenerate to apply</span>';
                        }
                        return label + reason;
                    }
                },
                {
                    data: 'encrypted_id',
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: function(d, t, r) {
                        var html = '';
                        if (isEditable && r.dr_cr === 'CR' && parseInt(r.payable_status) === 1) {
                            html += '<span class="material-symbols-outlined btn-recovery" ' +
                                'style="font-size:16px;cursor:pointer;vertical-align:middle;color:#0d6efd;" ' +
                                'data-line-id="' + d + '" ' +
                                'data-tenant="' + escapeAttr(r.tenant_name) + '" ' +
                                'data-unit="' + escapeAttr(r.unit_code) + '" ' +
                                'data-payable-status="' + (r.payable_status || '') + '" ' +
                                'title="Mark Recovery">edit_square</span>';
                        }
                        var ovl = overrideState.lines[r.line_id];
                        if (isEditable && ovl && ovl.can_override) {
                            html += ' <span class="material-symbols-outlined btn-override" ' +
                                'style="font-size:16px;cursor:pointer;vertical-align:middle;color:#b45309;" ' +
                                'data-line-id="' + ovl.token + '" ' +
                                'data-tenant="' + escapeAttr(r.tenant_name) + '" ' +
                                'data-unit="' + escapeAttr(r.unit_code) + '" ' +
                                'data-pay="' + escapeAttr(r.pay_percentage) + '" ' +
                                'data-direction="' + ovl.direction + '" ' +
                                'data-action="' + escapeAttr(ovl.action) + '" ' +
                                'title="Ask for an override of the 85% rule">swap_horiz</span>';
                        }
                        return html;
                    }
                }
            ],
            paging: true,
            info: true,
            lengthChange: true,
            searching: true,
            ordering: true,
            order: [
                [1, 'asc'],
                [3, 'asc']
            ],
            pageLength: 50
        });

        $('#return-transaction-details').on('toggle', function() {
            if (this.open) table.columns.adjust();
        });

        function loadDetailLines(url) {
            currentUnitsUrl = url;
            $.ajax({
                url: url,
                type: 'GET',
                success: function(response) {
                    if (response.success) {
                        renderReturnStatement(response);
                        table.clear();
                        table.rows.add(response.data);
                        table.draw();
                        loadOverrides();
                    }
                },
                error: function(xhr) {
                    toastr.error((xhr.responseJSON && xhr.responseJSON.error) || 'Failed to load return detail lines.');
                }
            });
        }

        var currentCorrection;
        function renderPaidOwnerCorrection(correction) {
            currentCorrection = correction;
            var previews = correction.previews;
            $('#paid-owner-correction').prop('hidden', !correction.pending && previews.length === 0);
            $('#paid-owner-correction-title').text(correction.pending ? 'Corrected return awaiting approval' : 'Payout on hold');
            $('#paid-owner-correction-description').text(correction.pending
                ? 'The recovery deduction is included. The revised landlord payout needs approval again.'
                : (correction.merged ? 'Open the affected property return to apply the confirmed deduction.'
                    : (correction.can_correct ? 'The landlord received part of this payout directly. Send the return back to apply the confirmed deduction.'
                        : 'The Chief Accountant or a director can send this return back to apply the confirmed deduction.')));
            $('#review-corrected-approval').prop('hidden', !correction.pending || $('#approvals-content-tab').hasClass('active'));

            var $items = $('#paid-owner-correction-items').empty();
            previews.forEach(function(preview) {
                var $row = $('<div>').addClass('return-workflow-amount-row').appendTo($items);
                $('<span>').addClass('return-workflow-reference').text(preview.recoveries.join(', ')).appendTo($row);
                approvalAmount('Recovery deduction', preview.amount).appendTo($row);
                approvalAmount('Revised payout', preview.revised_payout).appendTo($row);
                if (correction.merged) $('<a>').attr('href', preview.details_url).text('Open ' + preview.property_code).appendTo($row);
            });
            if (correction.pending) approvalAmount('Revised payout', correction.payout).appendTo($items);
            $('#paid-owner-correction-form').attr('action', correction.action_url).prop('hidden', !correction.can_correct);
            $('#paid-owner-correction-reason').val('');
            $('#paid-owner-correction-error').prop('hidden', true);
        }

        function approvalAmount(label, amount) {
            return $('<div>').addClass('return-workflow-amount').append($('<small>').text(label), $('<strong>').text('KES ' + amount));
        }

        renderPaidOwnerCorrection(@json($paidOwnerCorrection));

        $('#review-corrected-approval').on('click', function() {
            document.getElementById('approvals-content-tab').click();
            document.getElementById('contentTabs').scrollIntoView({ block: 'start' });
        });

        $('#paid-owner-correction-form').on('submit', function(event) {
            event.preventDefault();
            var $form = $(this);
            var $button = $form.find('button').prop('disabled', true);
            var $error = $('#paid-owner-correction-error').prop('hidden', true);
            $.post($form.attr('action'), { _token: csrfToken, reason: $('#paid-owner-correction-reason').val() })
                .done(function(response) { window.location.assign(response.details_url); })
                .fail(function(xhr) {
                    $error.text((xhr.responseJSON && xhr.responseJSON.message) || 'Could not send the return back for correction.').prop('hidden', false);
                })
                .always(function() { $button.prop('disabled', false); });
        });

        function updatePage(r, lt) {

            $('#header-title').text(r.heading);
            $('#hdr-return-code').text(r.return_code);
            $('#hdr-landlord').text(r.landlord_label || r.landlord_code || '-');
            $('#merged-summary').toggle(r.return_type === 'MASTERRETURN');

            $('#val-rent').text(lt.rent_total);
            if (lt.add_back_raw > 0) {
                $('#val-add-back').text(lt.add_back);
                $('#row-add-back').show();
            } else {
                $('#row-add-back').hide();
            }
            $('#val-total-cr').text(lt.total_cr);

            if (lt.deductions_raw > 0) {
                $('#val-deductions').text(lt.deductions);
                $('#row-deductions').show();
            } else {
                $('#row-deductions').hide();
            }
            $('#val-comm-total').text(r.commission_total);
            $('#lbl-commission').text('Commission @ ' + r.commission_rate + '%');
            $('#val-commission').text(lt.commission);
            $('#val-vat').text(lt.vat);
            $('#val-total-dr').text(lt.total_dr);
            $('#val-net').text(lt.net_amount);

            // Update status info
            var statusBadge = r.approved_status == 1 ?
                '<span class="badge badge-light-success">Approved</span>' :
                '<span class="badge badge-light-warning">Pending Approval</span>';
            $('#val-status').html(statusBadge);
            $('#val-prepared-by').text(r.prepared_by);

            // Update threshold summary
            $('#val-payable-units').text((r.payable_units || 0) + ' / ' + (r.total_units || 0));
            $('#val-payable-amount').text(r.payable_amount || '0.00');
            $('#val-non-payable-amount').text(r.non_payable_amount || '0.00');

            // Update edit-ability flag for Recovery modal
            isEditable = (r.paid_status == 0 && r.approved_status == 0);

            var remarks = (r.remarks || '').trim();
            if (remarks) {
                $('#val-remarks').text('Remarks: ' + remarks);
                $('#remarks-row').show();
            } else {
                $('#remarks-row').hide();
            }

            $('#pdf-link').attr('href', r.pdf_url);
            $('#excel-link').attr('href', r.excel_url);
        }

        $('#excel-link').on('click', function(e) {
            if (returnStatementHasUnsavedRemarks()) { e.preventDefault(); alert('Save your remarks before downloading the statement.'); }
        });

        // PDF download handler
        $('#pdf-link').on('click', function(e) {
            e.preventDefault();
            if (returnStatementHasUnsavedRemarks()) { alert('Save your remarks before downloading the statement.'); return; }
            var url = $(this).attr('href');
            if (!url) {
                toastr.warning('PDF generation not available');
                return;
            }
            triggerDownload(url, 'pdf-spinner', 'pdf-btn-text', 'Generating...', 'PDF');
        });

        function triggerDownload(url, spinnerSelector, textSelector, loadingText, originalText) {
            var token = 'token_' + Date.now();
            $('#' + spinnerSelector).removeClass('d-none');
            $('#' + textSelector).text(loadingText);

            var downloadUrl = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'download_token=' + token;
            window.location.href = downloadUrl;

            var checkInterval = setInterval(function() {
                var cookieName = 'download_complete_' + token;
                if (document.cookie.indexOf(cookieName) !== -1) {
                    $('#' + spinnerSelector).addClass('d-none');
                    $('#' + textSelector).text(originalText);
                    clearInterval(checkInterval);
                }
            }, 500);

            setTimeout(function() {
                if ($('#' + spinnerSelector).not('.d-none').length) {
                    $('#' + spinnerSelector).addClass('d-none');
                    $('#' + textSelector).text(originalText);
                }
                clearInterval(checkInterval);
            }, 30000);
        }

        // Initial load of detail lines
        loadDetailLines(currentUnitsUrl);;

        // Tab click handler
        $('#return-tabs').on('click', 'a.nav-link', function(e) {
            e.preventDefault();
            var $tab = $(this);
            if ($tab.hasClass('active')) return;
            if (returnStatementHasUnsavedRemarks()) { alert('Save your remarks before switching returns.'); return; }

            var encId = $tab.data('enc-id');
            var $spinner = $tab.find('.spinner-border');

            $('#return-tabs a.nav-link').removeClass('active');
            $tab.addClass('active');
            $spinner.removeClass('d-none');

            $.ajax({
                url: summaryBaseUrl + '/' + encodeURIComponent(encId) + '/summary',
                type: 'GET',
                success: function(response) {
                    if (response.success) {
                        currentEncId = encId;
                        response.return.pdf_url = response.pdfUrl;
                        response.return.excel_url = response.excelUrl;
                        updatePage(response.return, response.lineTotals);
                        renderPaidOwnerCorrection(response.paidOwnerCorrection);
                        loadDetailLines(response.unitsUrl);
                        $('#approval-feedback').prop('hidden', true);
                        // Reload approvals if that tab is active
                        if ($('#approvals-content-tab').hasClass('active')) {
                            approvalsLoaded = false;
                            loadApprovals();
                        } else {
                            approvalsLoaded = false;
                        }
                    }
                },
                error: function() {
                    alert('Failed to load return data');
                },
                complete: function() {
                    $spinner.addClass('d-none');
                }
            });
        });

        // ═══════════════════════════════════════════════════════════════
        // APPROVALS TAB LOGIC
        // ═══════════════════════════════════════════════════════════════

        // Load approvals when tab is clicked
        $('#approvals-content-tab').on('shown.bs.tab', function() {
            $('#review-corrected-approval').prop('hidden', true);
            if (!approvalsLoaded) loadApprovals();
        });
        $('#details-content-tab').on('shown.bs.tab', function() {
            $('#review-corrected-approval').prop('hidden', !currentCorrection.pending);
        });

        var actionLabel = 'Approve';
        if (window.location.hash === '#approvals') document.getElementById('approvals-content-tab').click();

        function showApprovalFeedback(message, failed) {
            $('#approval-feedback').text(message).toggleClass('text-danger', !!failed).prop('hidden', false);
        }

        function roleLabel(label) {
            return (label || '').replace(/([a-z]+(?:_[a-z]+)+)(?: \(role\))?/gi, function(_, role) {
                return role.split('_').map(function(word) {
                    return word.charAt(0).toUpperCase() + word.slice(1);
                }).join(' ');
            });
        }

        function showApprovalStep(title, instructions, payout, canForward, canApprove, canReject) {
            $('#approval-stage').text(title);
            $('#approval-instructions').text(instructions);
            $('#approval-payout').prop('hidden', !payout);
            $('#approval-payout-value').text(payout ? 'KES ' + payout : '');
            $('#forward-btn').prop('hidden', !canForward).prop('disabled', false);
            $('#approve-btn').prop('hidden', !canApprove);
            $('#reject-btn').prop('hidden', !canReject);
            $('#action-buttons-section').prop('hidden', !canForward && !canApprove && !canReject);
            $('#approval-next-step').prop('hidden', false);
        }

        function loadApprovals() {
            var returnId = currentEncId;
            $('#approvals-loader').show();
            $('#approvals-main-content, #approval-next-step').prop('hidden', true);

            $.ajax({
                url: summaryBaseUrl + '/' + encodeURIComponent(returnId) + '/approvals',
                method: 'GET',
                success: function(response) {
                    if (returnId !== currentEncId) return;
                    $('#approvals-loader').hide();
                    if (!response.success) {
                        $('.js-forward-label').text(response.forward_label || 'Forward for approval');
                        showApprovalStep(response.draft ? 'Ready to forward' : 'Approval status',
                            response.message || 'Approval details are unavailable.', null, response.can_forward);
                        approvalsLoaded = true;
                        return;
                    }

                    var data = response.data;
                    var timeline = data.timeline || [];
                    var current = timeline.find(function(step) { return step.is_current; });
                    var assigned = current ? roleLabel(current.assigned_to || current.approver_name) : '';
                    var title = 'Approval status';
                    var instructions = 'Review the approval steps below.';
                    actionLabel = data.action_label || 'Approve';

                    if (data.approved) {
                        var payoutOnHold = currentCorrection.previews.length > 0;
                        title = payoutOnHold ? 'Payout on hold' : 'Return approved';
                        instructions = payoutOnHold ? 'Apply the confirmed recovery deduction before preparing the payment voucher.'
                            : 'Finance can prepare the payment voucher for this payout.';
                    } else if (data.direct_approval) {
                        title = 'Direct approval available';
                        instructions = 'You can give final approval for this payout. The decision appears in the approval history.';
                    } else if (current && current.level === 1) {
                        title = data.can_forward ? 'Your turn to forward' : 'Waiting for the field officer';
                        instructions = data.can_forward ? 'Forward this return to the next reviewer.'
                            : assigned + ' must forward this return before the next reviewer can act.';
                    } else if (current) {
                        var action = actionLabel === 'Verify' ? 'verify' : 'approve';
                        title = data.can_approve ? 'Your turn to ' + action : 'Waiting for ' + assigned;
                        instructions = data.can_approve
                            ? (action === 'verify' ? 'Verify this payout to send it to the next reviewer.' : 'Approve this payout so Finance can prepare the voucher.')
                            : (data.waiting_message || 'The assigned reviewer acts at this step.');
                    }

                    if (currentCorrection.pending && data.approved) {
                        renderPaidOwnerCorrection(Object.assign({}, currentCorrection, { pending: false, previews: [] }));
                    }

                    $('.js-action-label').text(actionLabel);
                    $('.js-forward-label').text(data.forward_label || 'Forward for approval');
                    $('#confirm-approve-btn').text(actionLabel);
                    $('#approval-confirm-description').text(
                        actionLabel + ' the landlord payout of KES ' + data.payout + '.'
                        + (data.correction_pending ? ' This includes the recovery deduction.' : '')
                    );
                    var $levels = $('#return-to-level').empty().append($('<option>').val('').text('Select a step'));
                    (data.available_reject_levels || []).forEach(function(step) {
                        $levels.append($('<option>').val(step.level).text('Step ' + step.level + ' - ' + roleLabel(step.approver_name)));
                    });
                    showApprovalStep(title, instructions, data.payout, data.can_forward, data.can_approve, data.can_reject);
                    renderCompactTimeline(timeline);
                    renderCommentsTrail(timeline);
                    $('#approvals-main-content').prop('hidden', timeline.length === 0);
                    approvalsLoaded = true;
                },
                error: function(xhr) {
                    if (returnId !== currentEncId) return;
                    $('#approvals-loader').hide();
                    showApprovalStep('Could not load approvals',
                        (xhr.responseJSON && xhr.responseJSON.message) || 'Reload the return to try again.');
                }
            });
        }

        function renderCompactTimeline(timeline) {
            var $steps = $('<ol>').addClass('return-workflow-steps');
            timeline.forEach(function(step) {
                var state = step.is_current ? 'Current step'
                    : ({ Approved: 'Completed', Rejected: 'Sent back', Skipped: 'Skipped' }[step.status] || 'Upcoming');
                var $item = $('<li>').toggleClass('is-current', step.is_current);
                if (step.is_current) $item.attr('aria-current', 'step');
                $('<span>').addClass('return-workflow-step-number').text(step.level).appendTo($item);
                $('<strong>').text(roleLabel(step.assigned_to || step.approver_name)).appendTo($item);
                $('<span>').addClass('return-workflow-step-status').text(state).appendTo($item);
                $steps.append($item);
            });
            $('#compact-timeline').empty().append($steps);
        }

        function renderCommentsTrail(timeline) {
            var actions = timeline.flatMap(function(step) { return step.actions || []; })
                .sort(function(a, b) { return b.sequence_number - a.sequence_number; });
            var $history = $('#comments-trail').empty();
            if (actions.length === 0) {
                $('<p>').addClass('return-workflow-description').text('No approval actions yet.').appendTo($history);
                return;
            }
            actions.forEach(function(action) {
                var label = action.returned_to_level ? 'Sent back to step ' + action.returned_to_level : action.action;
                var $entry = $('<div>').addClass('return-workflow-history-entry').appendTo($history);
                $('<strong>').text(label + (action.actor_name ? ' · ' + action.actor_name : '')).appendTo($entry);
                $('<small>').text(formatDate(action.action_timestamp)).appendTo($entry);
                if (action.comments) $('<p>').text(action.comments).appendTo($entry);
            });
        }

        // Forward a draft return to the manager: only then does it go under approval
        $('#forward-btn').on('click', function() {
            var $btn = $(this).prop('disabled', true);
            $.ajax({
                url: '/ajax/returns/' + encodeURIComponent(currentEncId) + '/forward',
                method: 'POST',
                data: { _token: csrfToken },
                success: function(response) {
                    showApprovalFeedback(response.message);
                    approvalsLoaded = false;
                    loadApprovals();
                },
                error: function(xhr) {
                    alert((xhr.responseJSON && xhr.responseJSON.message) || 'Failed to forward the return.');
                    $btn.prop('disabled', false);
                }
            });
        });

        // Confirm approve
        $('#confirm-approve-btn').on('click', function() {
            var $btn = $(this);
            var comments = $('#approve-comments').val().trim();
            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Processing...');

            $.ajax({
                url: summaryBaseUrl + '/' + encodeURIComponent(currentEncId) + '/approvals/approve',
                method: 'POST',
                data: {
                    comments: comments,
                    _token: csrfToken
                },
                success: function(response) {
                    if (response.success) {
                        $('#approveModal').modal('hide');
                        $('#approve-comments').val('');
                        showApprovalFeedback(response.message);
                        approvalsLoaded = false;
                        loadApprovals();
                    } else {
                        alert(response.message || 'Failed to approve return');
                    }
                    $btn.prop('disabled', false).text(actionLabel);
                },
                error: function(xhr) {
                    var msg = 'Failed to approve return.';
                    if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                    alert(msg);
                    $btn.prop('disabled', false).text(actionLabel);
                }
            });
        });

        // Confirm reject
        $('#confirm-reject-btn').on('click', function() {
            var $btn = $(this);
            var reason = $('#reject-reason').val().trim();
            var returnToLevel = $('#return-to-level').val();

            if (!returnToLevel) {
                alert('Please select a level to return to');
                return;
            }
            if (!reason) {
                alert('Please provide a reason for rejection');
                return;
            }

            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin me-1"></i> Processing...');

            $.ajax({
                url: summaryBaseUrl + '/' + encodeURIComponent(currentEncId) + '/approvals/reject',
                method: 'POST',
                data: {
                    reason: reason,
                    return_to_level: returnToLevel,
                    _token: csrfToken
                },
                success: function(response) {
                    if (response.success) {
                        $('#rejectModal').modal('hide');
                        $('#reject-reason').val('');
                        $('#return-to-level').val('');
                        showApprovalFeedback(response.message);
                        approvalsLoaded = false;
                        loadApprovals();
                    } else {
                        alert(response.message || 'Failed to reject return');
                    }
                    $btn.prop('disabled', false).html('<i class="fa fa-times me-1"></i> Send back');
                },
                error: function(xhr) {
                    var msg = 'Failed to reject return.';
                    if (xhr.responseJSON && xhr.responseJSON.message) msg = xhr.responseJSON.message;
                    alert(msg);
                    $btn.prop('disabled', false).html('<i class="fa fa-times me-1"></i> Send back');
                }
            });
        });

        function formatDate(dateString) {
            if (!dateString) return 'N/A';
            var d = new Date(dateString);
            return d.toLocaleDateString('en-GB', {
                    day: '2-digit',
                    month: 'short',
                    year: 'numeric'
                }) + ', ' +
                d.toLocaleTimeString('en-GB', {
                    hour: '2-digit',
                    minute: '2-digit'
                });
        }

        function escapeHtml(text) {
            var div = document.createElement('div');
            div.textContent = text || '';
            return div.innerHTML;
        }

        function escapeAttr(text) {
            return (text || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }

        // ═══════════════════════════════════════════════════════════════
        // RECOVERY MODAL
        // ═══════════════════════════════════════════════════════════════
        // ═══════════════════════════════════════════════════════════════
        // OVERRIDE OF THE 85% RULE: ask here, approve in Unit Change Approvals
        // ═══════════════════════════════════════════════════════════════
        function loadOverrides() {
            $.ajax({
                url: summaryBaseUrl + '/' + encodeURIComponent(currentEncId) + '/overrides',
                type: 'GET',
                success: function(response) {
                    if (!response.success) return;
                    overrideState = {lines: response.lines || {}, banner: response.banner || null};
                    renderOverrideBanner();
                    table.rows().invalidate('data').draw(false);
                }
            });
        }

        function renderOverrideBanner() {
            var b = overrideState.banner;
            var $el = $('#override-banner');
            if (!b || (!b.pending && !b.unapplied)) {
                $el.prop('hidden', true).empty();
                return;
            }
            var html = '';
            if (b.pending) {
                html += '<div><strong>' + b.pending + ' override request' + (b.pending > 1 ? 's' : '') + ' waiting for approval</strong> (' +
                    escapeAttr((b.references || []).join(', ')) + '). This return cannot be forwarded or approved until ' +
                    (b.pending > 1 ? 'they are' : 'it is') + ' decided. <a href="' + overrideInboxUrl + '" target="_blank" rel="noopener">Open Unit Change Approvals</a></div>';
            }
            if (b.unapplied) {
                html += '<div><strong>' + b.unapplied + ' approved override' + (b.unapplied > 1 ? 's are' : ' is') + ' not on this return yet.</strong> ' +
                    'Regenerate the return to apply ' + (b.unapplied > 1 ? 'them' : 'it') + ', then forward it.' +
                    (b.regenerate ? ' <button type="button" class="btn btn-sm btn-primary ms-2" id="override-regenerate">Regenerate this return</button>' : '') + '</div>';
            }
            $el.html(html).prop('hidden', false);
        }

        $(document).on('click', '#override-regenerate', function() {
            var g = overrideState.banner && overrideState.banner.regenerate;
            if (!g) return;
            if (!confirm('Regenerate this return now? The draft is rebuilt from the invoices and the approved overrides are applied.')) return;
            var $btn = $(this).prop('disabled', true).text('Regenerating...');
            $.ajax({
                url: g.url,
                method: 'POST',
                data: {returns_month: g.month, property_id: g.property_id, return_type: 'main', _token: csrfToken},
                success: function(response) {
                    if (response.success) {
                        window.location.href = response.redirect_url || window.location.href;
                    } else {
                        toastr.error(response.message || 'The return could not be regenerated.');
                        $btn.prop('disabled', false).text('Regenerate this return');
                    }
                },
                error: function(xhr) {
                    toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'The return could not be regenerated.');
                    $btn.prop('disabled', false).text('Regenerate this return');
                }
            });
        });

        var currentOverrideLineId = null;
        var currentOverrideDirection = null;

        $(document).on('click', '.btn-override', function() {
            currentOverrideLineId = $(this).data('line-id');
            currentOverrideDirection = $(this).data('direction');
            var releasing = currentOverrideDirection === 'release';
            $('#ovr-tenant-name').text($(this).data('tenant'));
            $('#ovr-unit-code').text($(this).data('unit'));
            $('#ovr-explain').text(releasing
                ? 'This rent is held back: the tenant paid ' + ($(this).data('pay') || '0') + '% of the previous rent invoice and 85% is needed. You are asking for it to be paid to the landlord.'
                : 'This rent is payable. You are asking for it to be held back from the landlord.');
            $('#ovr-action-label').text($(this).data('action'));
            $('#ovr-reason').val('');
            $('#ovr-feedback').addClass('d-none').text('');
            $('#ovr-save-btn').prop('disabled', false).text('Send for approval');
            $('#overrideModal').modal('show');
        });

        $('#ovr-save-btn').on('click', function() {
            var reason = $.trim($('#ovr-reason').val());
            if (reason.length < 5) {
                $('#ovr-feedback').removeClass('d-none alert-danger').addClass('alert-warning').text('Give a reason of at least five characters.');
                return;
            }
            var $btn = $(this).prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> Sending...');
            $('#ovr-feedback').addClass('d-none');
            $.ajax({
                url: recoveryBaseUrl + '/' + encodeURIComponent(currentOverrideLineId) + '/override-request',
                method: 'POST',
                data: {direction: currentOverrideDirection, reason: reason, _token: csrfToken},
                success: function(response) {
                    $('#overrideModal').modal('hide');
                    toastr.success(response.message || 'Override request sent for approval.');
                    loadOverrides();
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'The request could not be sent.';
                    $('#ovr-feedback').removeClass('d-none alert-warning').addClass('alert-danger').text(msg);
                    $btn.prop('disabled', false).text('Send for approval');
                }
            });
        });

        var currentRecoveryLineId = null;

        $(document).on('click', '.btn-recovery', function() {
            currentRecoveryLineId = $(this).data('line-id');
            var existingStatus = $(this).data('payable-status');
            $('#rec-tenant-name').text($(this).data('tenant'));
            $('#rec-unit-code').text($(this).data('unit'));
            var validStatuses = [34, 35, 36, 37];
            $('#rec-reason-select').val(
                existingStatus && validStatuses.includes(parseInt(existingStatus)) ? existingStatus : ''
            );
            $('#rec-save-btn').prop('disabled', false).html(
                '<span class="material-symbols-outlined" style="font-size:14px;vertical-align:middle;">save</span> Save'
            );
            $('#rec-feedback').addClass('d-none').text('');
            $('#recoveryModal').modal('show');
        });

        $('#rec-save-btn').on('click', function() {
            var status = $('#rec-reason-select').val();
            if (!status) {
                $('#rec-feedback').removeClass('d-none alert-success').addClass('alert-warning').text('Please select a recovery reason.');
                return;
            }
            var $btn = $(this).prop('disabled', true).html(
                '<span class="spinner-border spinner-border-sm me-1"></span> Saving...'
            );
            $('#rec-feedback').addClass('d-none');

            $.ajax({
                url: recoveryBaseUrl + '/' + encodeURIComponent(currentRecoveryLineId) + '/recovery',
                method: 'POST',
                data: {
                    payable_status: status,
                    _token: csrfToken
                },
                success: function(response) {
                    if (response.success) {
                        $('#recoveryModal').modal('hide');
                        // Refresh detail lines table
                        loadDetailLines(currentUnitsUrl);
                        // Update threshold summary panel
                        var s = response.summary;
                        $('#val-payable-units').text(s.payable_units + ' / ' + s.total_units);
                        $('#val-payable-amount').text(s.payable_amount);
                        $('#val-non-payable-amount').text(s.non_payable_amount);
                    } else {
                        $('#rec-feedback').removeClass('d-none alert-warning').addClass('alert-danger').text(response.message || 'Failed to save.');
                        $btn.prop('disabled', false).html(
                            '<span class="material-symbols-outlined" style="font-size:14px;vertical-align:middle;">save</span> Save'
                        );
                    }
                },
                error: function(xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'An error occurred.';
                    $('#rec-feedback').removeClass('d-none alert-warning').addClass('alert-danger').text(msg);
                    $btn.prop('disabled', false).html(
                        '<span class="material-symbols-outlined" style="font-size:14px;vertical-align:middle;">save</span> Save'
                    );
                }
            });
        });
    });
</script>
@endsection
