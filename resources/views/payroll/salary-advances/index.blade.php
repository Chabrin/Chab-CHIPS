@extends('layouts.main')

@section('content')
@php use App\Models\SalaryAdvance; @endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">

        @if($errors->any())
            <div class="alert alert-danger py-2">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
        @endif

        <div class="row mb-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Salary Advances</h5>
                            <small class="text-muted">Requests for part of the pay early. Each is paid out by the accountant and taken back from that month's payroll.</small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
                            @if($waitingCount > 0)<span class="badge bg-warning text-dark" id="waitingBadge">{{ $waitingCount }} waiting for you</span>@endif
                            @if($canCreate)
                                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#applyForModal">Enter a request for a staff member</button>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        <ul class="nav nav-tabs mb-3">
                            <li class="nav-item"><a class="nav-link {{ $tab === 'requests' ? 'active' : '' }}" href="{{ route('salary-advances.index') }}">Requests</a></li>
                            <li class="nav-item"><a class="nav-link {{ $tab === 'overrides' ? 'active' : '' }}" href="{{ route('salary-advances.index', ['tab' => 'overrides']) }}">Emergency overrides</a></li>
                            <li class="nav-item"><a class="nav-link {{ $tab === 'settings' ? 'active' : '' }}" href="{{ route('salary-advances.index', ['tab' => 'settings']) }}">Settings</a></li>
                        </ul>

                        @if($tab === 'requests')
                            <form method="GET" action="{{ route('salary-advances.index') }}" class="row g-2 mb-3 align-items-end">
                                <div class="col-auto">
                                    <label class="form-label small mb-0" for="statusFilter">Show</label>
                                    <select class="form-select form-select-sm" name="status" id="statusFilter">
                                        <option value="open" {{ $status === 'open' ? 'selected' : '' }}>Still open</option>
                                        <option value="all" {{ $status === 'all' ? 'selected' : '' }}>Everything</option>
                                        @foreach(SalaryAdvance::STATUS_LABELS as $key => $label)
                                            <option value="{{ $key }}" {{ $status === $key ? 'selected' : '' }}>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-auto">
                                    <label class="form-label small mb-0" for="monthFilter">Pay month</label>
                                    <input type="month" class="form-control form-control-sm" name="month" id="monthFilter" value="{{ $month }}">
                                </div>
                                <div class="col-auto"><button class="btn btn-light btn-sm" type="submit">Filter</button></div>
                            </form>

                            @if($rows->isEmpty())
                                <p class="text-muted mb-0">No requests to show.</p>
                            @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="advancesTable">
                                    <thead><tr><th>Asked</th><th>Staff member</th><th>Pay month</th><th class="text-end">Amount (KES)</th><th>Status</th><th>Waiting on</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($rows as $advance)
                                        <tr>
                                            <td>{{ $advance->created_at?->format('d M Y') }}</td>
                                            <td>{{ $advance->staff?->full_names }}<div class="small text-muted">{{ $advance->staff?->staff_number }}</div></td>
                                            <td>{{ $advance->payroll_month?->format('M Y') }}</td>
                                            <td class="text-end">{{ number_format($advance->final_amount, 2) }}</td>
                                            <td>
                                                <span class="badge bg-{{ $advance->status_colour }}">{{ $advance->status_label }}</span>
                                                @if($advance->is_emergency)<span class="badge bg-danger">Emergency</span>@endif
                                                @if($advance->overrides->isNotEmpty())<span class="badge bg-dark">{{ $advance->overrides->count() }} override{{ $advance->overrides->count() === 1 ? '' : 's' }}</span>@endif
                                            </td>
                                            <td>{{ $advance->waiting_on }}</td>
                                            <td class="text-end"><a class="btn btn-outline-primary btn-sm" href="{{ route('salary-advances.show', $advance->token) }}">Open</a></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @endif

                        @elseif($tab === 'overrides')
                            @if($overrides->isEmpty())
                                <p class="text-muted mb-0">No emergency override has been given yet.</p>
                            @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="overridesTable">
                                    <thead><tr><th>Given</th><th>Staff member</th><th>Pay month</th><th class="text-end">Amount (KES)</th><th>Rule overridden</th><th>Reason</th><th>Given by</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($overrides as $override)
                                        <tr>
                                            <td>{{ $override->created_at?->format('d M Y H:i') }}</td>
                                            <td>{{ $override->advance?->staff?->full_names }}</td>
                                            <td>{{ $override->advance?->payroll_month?->format('M Y') }}</td>
                                            <td class="text-end">{{ $override->advance ? number_format($override->advance->final_amount, 2) : '' }}</td>
                                            <td>{{ $override->rule_label }}</td>
                                            <td>{{ $override->reason }}</td>
                                            <td>{{ $override->grantedBy?->name }}</td>
                                            <td class="text-end">@if($override->advance)<a class="btn btn-outline-primary btn-sm" href="{{ route('salary-advances.show', $override->advance->token) }}">Open</a>@endif</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @endif

                        @else
                            <form method="POST" action="{{ route('salary-advances.settings') }}" id="settingsForm" style="max-width:560px;">
                                @csrf
                                <fieldset {{ $canManage ? '' : 'disabled' }}>
                                    <label class="form-label" for="open_day">Advances open on this day of the month <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control" name="open_day" id="open_day" min="1" max="28" value="{{ old('open_day', $settings['open_day']) }}" required>
                                    <small class="text-muted">From this day until that month's payroll is processed. Before it, staff can only ask as an emergency.</small>

                                    <label class="form-label mt-3" for="deduction_percent">All deductions together may be at most this percent of basic pay</label>
                                    <input type="number" step="0.01" min="1" max="100" class="form-control" name="deduction_percent" id="deduction_percent" value="{{ old('deduction_percent', $settings['deduction_percent_of_basic']) }}" placeholder="Blank means two-thirds">
                                    <small class="text-muted">Now: {{ $shareText }}. The legal limits (two-thirds of gross pay, and half of what is left for a company loan) always apply as well.</small>

                                    <label class="form-label mt-3" for="max_percent">One advance may be at most this percent of basic pay</label>
                                    <input type="number" step="0.01" min="1" max="100" class="form-control" name="max_percent" id="max_percent" value="{{ old('max_percent', $settings['max_percent_of_basic']) }}" placeholder="Blank means no extra cap">

                                    <div class="form-check mt-3">
                                        <input class="form-check-input" type="checkbox" name="emergencies_enabled" id="emergencies_enabled" value="1" {{ old('emergencies_enabled', $settings['emergencies_enabled']) ? 'checked' : '' }}>
                                        <label class="form-check-label" for="emergencies_enabled">Staff can ask for an emergency advance (an exception to the usual rules)</label>
                                    </div>
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="checkbox" name="probation_eligible" id="probation_eligible" value="1" {{ old('probation_eligible', $settings['probation_eligible']) ? 'checked' : '' }}>
                                        <label class="form-check-label" for="probation_eligible">Staff still on probation can ask for an advance</label>
                                    </div>
                                    @if($canManage)<button type="submit" class="btn btn-primary mt-3">Save settings</button>@endif
                                </fieldset>
                                @unless($canManage)<small class="text-muted d-block mt-2">You can see these settings but not change them.</small>@endunless
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('modals')
@if($canCreate)
<div class="modal fade" id="applyForModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('salary-advances.store') }}" id="applyForForm">
            @csrf
            <div class="modal-header"><h5 class="modal-title">Enter a request for a staff member</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                {{-- A request the system refused comes back here with its reason, so nothing has to be typed again --}}
                @if(old('staff_id') && $errors->any())
                    <div class="alert alert-danger py-2" id="applyForErrors">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
                @endif
                <label class="form-label" for="staff_id">Staff member <span class="text-danger">*</span></label>
                <select class="form-select" name="staff_id" id="staff_id" required>
                    <option value="">Search by name or staff number...</option>
                    @foreach($staffList as $person)<option value="{{ $person->id }}" {{ (string) old('staff_id') === (string) $person->id ? 'selected' : '' }}>{{ $person->full_names }}{{ $person->staff_number ? ' (' . $person->staff_number . ')' : '' }}</option>@endforeach
                </select>
                <label class="form-label mt-3" for="apply_amount">Amount (KES) <span class="text-danger">*</span></label>
                <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="apply_amount" value="{{ old('amount') }}" required>
                <label class="form-label mt-3" for="apply_reason">What is it for? <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="apply_reason" rows="2" minlength="5" maxlength="2000" required>{{ old('reason') }}</textarea>
                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" name="emergency" id="apply_emergency" value="1" {{ old('emergency') ? 'checked' : '' }}>
                    <label class="form-check-label" for="apply_emergency">This is an emergency</label>
                </div>
                <textarea class="form-control mt-2" name="emergency_reason" rows="2" maxlength="2000" placeholder="Why is it an emergency? (needed when it is)">{{ old('emergency_reason') }}</textarea>
                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" name="declaration" id="apply_declaration" value="1" required {{ old('declaration') ? 'checked' : '' }}>
                    <label class="form-check-label" for="apply_declaration">The staff member has agreed that this amount will be taken from their pay.</label>
                </div>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Enter request</button></div>
        </form>
    </div></div>
</div>
@endif
@endsection

@section('scripts')
@if($canCreate)
<script>
// The staff list is long: make it searchable by name or staff number. This runs once the page is ready, because the dialog is printed after the scripts.
jQuery(function () {
    var $modal = jQuery("#applyForModal");
    if (!$modal.length) { return; }
    if (jQuery.fn.select2) {
        jQuery("#staff_id").select2({ width: "100%", placeholder: "Search by name or staff number", dropdownParent: $modal });
    }
    @if(old('staff_id') && $errors->any())
    // The last request was refused: open the dialog again, with what was typed and the reason
    $modal.modal("show");
    @endif
});
</script>
@endif
@endsection
