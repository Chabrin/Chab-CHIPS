@extends('layouts.main')

@section('content')
@php
    use App\Models\SalaryAdvance;
    $ordinal = fn (int $n) => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : ([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th'));
    $needs = $evaluation['needs'] ?? [];
    $blocked = $evaluation['blocked'] ?? [];
    $monthName = ($evaluation['month'] ?? null)?->format('F Y');
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">

        @if($errors->any())
            <div class="alert alert-danger py-2" id="advanceErrors">
                @foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach
            </div>
        @endif

        @if(!$staff)
            <div class="alert alert-warning d-flex align-items-center gap-2">
                <span class="material-symbols-outlined">warning</span>
                <div>Your login is not linked to a staff record, so you cannot ask for a salary advance. Please contact HR.</div>
            </div>
        @else
        <div class="row mb-3">
            <div class="col-lg-5 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Ask for a salary advance</h5>
                        <small class="text-muted">{{ $staff->full_names }}@if($monthName) &middot; {{ $monthName }} pay @endif</small>
                    </div>
                    <div class="card-body">
                        @if($blocked)
                            <div class="alert alert-warning py-2">@foreach($blocked as $message)<div>{{ $message }}</div>@endforeach</div>
                        @else
                            <div class="alert alert-info py-2" id="advanceInfo">
                                You can ask for up to <strong>KES {{ number_format($evaluation['max'], 2) }}</strong> from your {{ $monthName }} pay.
                                It is taken back from that month's pay, and you can have one advance a month.
                                @if(in_array('date', $needs, true))
                                    <div class="mt-1">Advances open on the {{ $ordinal($openDay) }} of the month. Before that you can only ask as an emergency.</div>
                                @endif
                                @if(in_array('second_advance', $needs, true))
                                    <div class="mt-1">You already have an advance for {{ $monthName }}. A second one can only be asked for as an emergency.</div>
                                @endif
                                @if(in_array('after_payroll', $needs, true))
                                    <div class="mt-1">The {{ $monthName }} payroll was already run. An advance now can only be asked for as an emergency and is taken from next month's pay.</div>
                                @endif
                            </div>

                            <form method="POST" action="{{ route('self-service.salary-advancements.apply') }}" id="advanceForm">
                                @csrf
                                <label for="amount" class="form-label">Amount (KES) <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="amount" value="{{ old('amount') }}" required>
                                <div class="small mt-1" id="amountHint"></div>

                                <label for="reason" class="form-label mt-3">What is it for? <span class="text-danger">*</span></label>
                                <textarea class="form-control" name="reason" id="reason" rows="2" minlength="5" maxlength="2000" required>{{ old('reason') }}</textarea>

                                @if($emergencies)
                                <div class="form-check mt-3">
                                    <input class="form-check-input" type="checkbox" name="emergency" id="emergency" value="1" {{ old('emergency') ? 'checked' : '' }}>
                                    <label class="form-check-label" for="emergency">This is an emergency</label>
                                </div>
                                <div id="emergencyBox" class="mt-2" style="display:none;">
                                    <label for="emergency_reason" class="form-label">Why is it an emergency? <span class="text-danger">*</span></label>
                                    <textarea class="form-control" name="emergency_reason" id="emergency_reason" rows="2" maxlength="2000">{{ old('emergency_reason') }}</textarea>
                                    <small class="text-muted">HR decides whether to make an exception to the usual rules.</small>
                                </div>
                                @endif

                                <div class="form-check mt-3">
                                    <input class="form-check-input" type="checkbox" name="declaration" id="declaration" value="1" {{ old('declaration') ? 'checked' : '' }} required>
                                    <label class="form-check-label" for="declaration">I agree that this amount will be taken from my {{ $monthName }} pay.</label>
                                </div>

                                <button type="submit" class="btn btn-primary mt-3" id="advanceSubmit">Send request</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-7 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">My requests</h5></div>
                    <div class="card-body">
                        @if($mine->isEmpty())
                            <p class="text-muted mb-0">You have not asked for a salary advance yet.</p>
                        @else
                        <div class="table-responsive">
                            <table class="table table-sm align-middle" id="myAdvancesTable">
                                <thead><tr><th>Asked</th><th>Pay month</th><th>What it is for</th><th class="text-end">Amount (KES)</th><th>Status</th><th></th></tr></thead>
                                <tbody>
                                @foreach($mine as $advance)
                                    <tr>
                                        <td>{{ $advance->created_at?->format('d M Y') }}</td>
                                        <td>{{ $advance->payroll_month?->format('M Y') }}</td>
                                        <td>{{ $advance->reason }}</td>
                                        <td class="text-end">
                                            {{ number_format($advance->final_amount, 2) }}
                                            @if($advance->approved_amount !== null)<div class="small text-muted">asked {{ number_format((float) $advance->amount, 2) }}</div>@endif
                                        </td>
                                        <td>
                                            <span class="badge bg-{{ $advance->status_colour }}">{{ $advance->status_label }}</span>
                                            @if($advance->is_emergency)<span class="badge bg-danger">Emergency</span>@endif
                                            @if($advance->status === SalaryAdvance::REJECTED)<div class="small text-muted">{{ $advance->rejected_reason }}</div>@endif
                                            @if($advance->status === SalaryAdvance::PAID && $advance->recover_month)<div class="small text-muted">Taken from {{ $advance->recover_month->format('F Y') }} pay</div>@endif
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <button type="button" class="btn btn-light btn-sm" data-bs-toggle="collapse" data-bs-target="#history{{ $advance->id }}">History</button>
                                            @if(in_array($advance->status, [SalaryAdvance::WITH_SUPERVISOR, SalaryAdvance::WITH_HR], true))
                                                <form method="POST" action="{{ route('self-service.salary-advancements.cancel', $advance->token) }}" class="d-inline" onsubmit="return confirm('Cancel this request?');">@csrf
                                                    <button type="submit" class="btn btn-outline-secondary btn-sm">Cancel</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                    <tr class="collapse" id="history{{ $advance->id }}">
                                        <td colspan="6" class="bg-light">
                                            @include('payroll.salary-advances.partials.history', ['advance' => $advance])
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
        @endif

        @if($waiting->isNotEmpty())
        <div class="row mb-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Waiting for my decision</h5>
                        <small class="text-muted">Requests from the people you supervise, or whose supervisor is on leave and named you to cover.</small>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm align-middle" id="waitingTable">
                                <thead><tr><th>Staff member</th><th>Pay month</th><th class="text-end">Amount (KES)</th><th>What it is for</th><th>Notes</th><th></th></tr></thead>
                                <tbody>
                                @foreach($waiting as $advance)
                                    <tr>
                                        <td>{{ $advance->staff?->full_names }}<div class="small text-muted">{{ $advance->staff?->staff_number }}</div></td>
                                        <td>{{ $advance->payroll_month?->format('M Y') }}</td>
                                        <td class="text-end">{{ number_format((float) $advance->amount, 2) }}</td>
                                        <td>{{ $advance->reason }}</td>
                                        <td>
                                            @if($advance->is_emergency)
                                                <span class="badge bg-danger">Emergency</span>
                                                <div class="small">{{ $advance->emergency_reason }}</div>
                                            @endif
                                            @foreach((array) $advance->needs_overrides as $rule)
                                                <div class="small text-muted">{{ SalaryAdvance::OVERRIDE_LABELS[$rule] ?? $rule }}</div>
                                            @endforeach
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#approveModal{{ $advance->id }}">Approve</button>
                                            <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#rejectModal{{ $advance->id }}">Reject</button>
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
        @endif
    </div>
</div>
@endsection

@section('modals')
@foreach($waiting as $advance)
<div class="modal fade" id="approveModal{{ $advance->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('self-service.salary-advancements.approve', $advance->token) }}">
            @csrf
            <div class="modal-header"><h5 class="modal-title">Approve the request</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <p>{{ $advance->staff?->full_names }} asked for <strong>KES {{ number_format((float) $advance->amount, 2) }}</strong>. It goes to HR next.</p>
                <label class="form-label" for="note{{ $advance->id }}">Note (optional)</label>
                <textarea class="form-control" name="note" id="note{{ $advance->id }}" rows="2" maxlength="2000"></textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success">Approve</button></div>
        </form>
    </div></div>
</div>
<div class="modal fade" id="rejectModal{{ $advance->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('self-service.salary-advancements.reject', $advance->token) }}">
            @csrf
            <div class="modal-header"><h5 class="modal-title">Reject the request</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label" for="reason{{ $advance->id }}">Reason <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="reason{{ $advance->id }}" rows="2" minlength="5" maxlength="2000" required></textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
        </form>
    </div></div>
</div>
@endforeach
@endsection

@section('scripts')
<script>
(function () {
    var form = document.getElementById("advanceForm");
    if (!form) { return; }
    var amount = document.getElementById("amount");
    var emergency = document.getElementById("emergency");
    var box = document.getElementById("emergencyBox");
    var hint = document.getElementById("amountHint");
    var reason = document.getElementById("emergency_reason");
    var timer = null;

    function syncEmergency() {
        if (!emergency || !box) { return; }
        box.style.display = emergency.checked ? "" : "none";
        if (reason) { reason.required = emergency.checked; }
    }

    function check() {
        var value = amount.value;
        if (value === "" || isNaN(parseFloat(value))) { hint.textContent = ""; return; }
        fetch("{{ route('self-service.salary-advancements.check') }}?amount=" + encodeURIComponent(value), { headers: { "Accept": "application/json" }, credentials: "same-origin" })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                var parts = [];
                if (data.blocked && data.blocked.length) {
                    hint.className = "small mt-1 text-danger";
                    hint.textContent = data.blocked.join(" ");
                    return;
                }
                if (data.needs && data.needs.length) {
                    hint.className = "small mt-1 text-warning-emphasis";
                    hint.textContent = "This breaks a rule, so it can only be asked for as an emergency and HR decides: " + data.needs.join("; ") + ".";
                } else {
                    hint.className = "small mt-1 text-success";
                    hint.textContent = "This is within the limit.";
                }
            })
            .catch(function () { hint.textContent = ""; });
    }

    if (emergency) { emergency.addEventListener("change", syncEmergency); syncEmergency(); }
    amount.addEventListener("input", function () { clearTimeout(timer); timer = setTimeout(check, 350); });
    if (amount.value !== "") { check(); }
})();
</script>
@endsection
