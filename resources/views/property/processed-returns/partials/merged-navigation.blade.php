@php($navigation = $mergedNavigation ?? null)
@if($navigation && !$navigation['is_master'])
    <div class="border rounded p-3 mb-3" id="merged-return-navigation">
        <div class="d-flex flex-wrap align-items-end justify-content-between gap-3">
            <div>
                <div class="text-muted small mb-1">Part of merged return</div>
                <a class="btn btn-outline-primary btn-sm return-navigation-link" href="{{ $navigation['master_url'] }}">
                    <span class="material-symbols-outlined align-middle me-1" style="font-size:16px;">arrow_back</span>Back to merged return
                </a>
            </div>
            <div style="flex:1;min-width:220px;max-width:420px;">
                <label class="form-label small mb-1" for="merged-property-switcher">View another property in this merged return</label>
                <select class="form-select form-select-sm" id="merged-property-switcher">
                    @foreach($navigation['properties'] as $row)
                        <option value="{{ $row['url'] }}" @selected($row['active'])>{{ $row['property'] }} ({{ $row['property_code'] }}) · {{ $row['type'] }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </div>
@endif
@if($return->return_type === 'MASTERRETURN')
    <div id="merged-summary" class="border rounded p-3 mb-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div>
                <h6 class="fw-semibold mb-1">Merged return summary</h6>
                @if(!empty($headerInfo['merged']['batch_reference']))
                    <div class="small text-muted">Batch {{ $headerInfo['merged']['batch_reference'] }}</div>
                @endif
            </div>
            <span class="badge {{ (int) $return->paid_status === 1 ? 'badge-light-success' : 'badge-light-warning' }}">{{ (int) $return->paid_status === 1 ? 'Paid' : 'Not paid' }}</span>
        </div>
        <div class="row g-2 mb-3">
            <div class="col-md-4"><div class="border rounded p-3 h-100">
                <div class="text-muted small mb-1">Property returns</div>
                <h5 class="mb-0">{{ $navigation ? $navigation['count'] : '—' }}</h5>
            </div></div>
            <div class="col-md-4"><div class="border rounded p-3 h-100">
                <div class="text-muted small mb-1">Total of property returns (KES)</div>
                <h5 class="mb-0">{{ isset($navigation['total']) ? number_format($navigation['total'], 2) : '—' }}</h5>
            </div></div>
            <div class="col-md-4"><div class="border rounded p-3 h-100 bg-light">
                <div class="text-muted small mb-1">Net payable (KES)</div>
                <h5 class="mb-0 fw-bold">{{ number_format($navigation['net'] ?? $return->net_balance ?? $return->net_amount ?? 0, 2) }}</h5>
            </div></div>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between mb-2">
            <h6 class="fw-semibold mb-0">Individual property returns</h6>
            @if(count($navigation['properties'] ?? []) > 5)
                <input type="search" class="form-control form-control-sm" style="max-width:280px;" id="merged-property-filter" placeholder="Search property or return reference" aria-label="Search individual property returns">
            @endif
        </div>
        @if(!empty($navigation['hidden_count']))
            <p class="small text-muted">Showing {{ count($navigation['properties']) }} of {{ $navigation['count'] }} property returns you have access to. Totals are for the complete merged return.</p>
        @endif
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-2" id="merged-properties-table">
                <thead class="table-light"><tr><th>Property</th><th>Return reference</th><th class="text-end text-nowrap">Net (KES)</th><th>Status</th><th class="text-end">Action</th></tr></thead>
                <tbody>
                    @forelse($navigation['properties'] ?? [] as $row)
                        <tr class="merged-property-row">
                            <td><div class="fw-semibold">{{ $row['property'] }}</div><div class="text-muted small">{{ $row['property_code'] }} · {{ $row['type'] }}</div></td>
                            <td class="small text-break">{{ $row['return_code'] }}</td>
                            <td class="text-end text-nowrap fw-semibold">{{ number_format($row['net'], 2) }}</td>
                            <td><span class="badge {{ $row['status'] === 'Paid' ? 'badge-light-success' : ($row['status'] === 'Approved' ? 'badge-light-primary' : 'badge-light-warning') }}">{{ $row['status'] }}</span></td>
                            <td class="text-end"><a class="btn btn-outline-primary btn-sm text-nowrap return-navigation-link" href="{{ $row['url'] }}">View return <span class="material-symbols-outlined align-middle" style="font-size:15px;">chevron_right</span></a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No verified property returns are available to view.</td></tr>
                    @endforelse
                    <tr id="merged-property-no-match" class="d-none"><td colspan="5" class="text-center text-muted py-3">No property returns match your search.</td></tr>
                </tbody>
            </table>
        </div>
        @if(isset($navigation['total']))
            <div class="d-flex justify-content-between border-top pt-2 text-muted small"><span>Less landlord deductions (listed below)</span><strong>KES {{ number_format($navigation['total'] - $navigation['net'], 2) }}</strong></div>
        @endif
        <div class="text-muted small mt-2">Paid into: {{ !empty($headerInfo['merged']['bank']) ? trim(($headerInfo['merged']['bank']['bank_name'] ?? '') . ' ' . ($headerInfo['merged']['bank']['account_name'] ?? '') . ' ' . ($headerInfo['merged']['bank']['account_number'] ?? '')) : 'no bank account chosen for this batch: paid by cheque' }}</div>
    </div>
@endif

