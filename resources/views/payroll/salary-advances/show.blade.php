@extends('layouts.main')

@section('content')
@php
    use App\Models\SalaryAdvance;
    use App\Services\SalaryAdvances\AdvanceLimits;
    $limits = $evaluation['limits'];
    $granted = $advance->overrides->pluck('rule')->all();
    $skipping = $advance->status === SalaryAdvance::WITH_SUPERVISOR;
    // The rules HR still has to override to approve: those the request breaks now, plus the supervisor step when it is skipped
    $toOverride = array_values(array_diff(array_merge($needsNow, $skipping && $canHrSkip ? ['supervisor'] : []), $granted));
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">

        @if($errors->any())
            <div class="alert alert-danger py-2" id="advanceErrors">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
        @endif

        <div class="row mb-3">
            <div class="col-lg-8 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Salary advance for {{ $advance->staff?->full_names ?? 'Unknown' }}
                                <span class="badge bg-{{ $advance->status_colour }} ms-2">{{ $advance->status_label }}</span>
                                @if($advance->is_emergency)<span class="badge bg-danger">Emergency</span>@endif
                            </h5>
                            <small class="text-muted">{{ $advance->staff?->staff_number }} &middot; asked {{ $advance->created_at?->format('d M Y H:i') }} &middot; from the {{ $advance->payroll_month?->format('F Y') }} pay</small>
                        </div>
                        <div class="ms-auto"><a href="{{ route('salary-advances.index') }}" class="btn btn-light btn-sm">Back to the list</a></div>
                    </div>
                    <div class="card-body">
                        <div class="row g-2 mb-3">
                            @foreach([
                                ['Asked for', 'KES ' . number_format((float) $advance->amount, 2)],
                                ['To be paid', 'KES ' . number_format($advance->final_amount, 2)],
                                ['Waiting on', $waitingOn ?? '-'],
                            ] as [$label, $value])
                                <div class="col-sm-4"><div class="border rounded p-2"><div class="small text-muted">{{ $label }}</div><div class="fw-semibold">{{ $value }}</div></div></div>
                            @endforeach
                        </div>
                        <p class="mb-1"><strong>What it is for:</strong> {{ $advance->reason }}</p>
                        @if($advance->is_emergency)<p class="mb-1"><strong>Why it is an emergency:</strong> {{ $advance->emergency_reason }}</p>@endif
                        @if($advance->status === SalaryAdvance::REJECTED)<div class="alert alert-danger py-2 mt-2">Rejected at the {{ $advance->rejected_stage }} step: {{ $advance->rejected_reason }}</div>@endif
                        @if($advance->status === SalaryAdvance::PAID)
                            <div class="alert alert-success py-2 mt-2">
                                Paid on {{ $advance->payment_date?->format('d M Y') }}, reference {{ $advance->payment_reference }}.
                                Taken from the {{ $advance->recover_month?->format('F Y') }} pay.
                                @if($advance->deduction)<a href="{{ route('scheduled-deductions.show', \Illuminate\Support\Facades\Crypt::encrypt($advance->deduction->id)) }}">See the deduction</a>@endif
                            </div>
                        @endif

                        @if($advance->isOpen())
                            <hr>
                            <h6>The limit, as things stand now</h6>
                            @if($evaluation['blocked'])
                                <div class="alert alert-warning py-2">@foreach($evaluation['blocked'] as $message)<div>{{ $message }}</div>@endforeach</div>
                            @elseif($limits)
                                <div class="row g-2">
                                    @foreach([
                                        ['Basic pay', $limits['basic']], ['Gross pay', $limits['gross']], ['Other deductions this month', $limits['deductions']],
                                        ['Most that can be given', $limits['normal_max']], ['Most with an emergency override', $limits['override_max']],
                                    ] as [$label, $value])
                                        <div class="col-sm-4 col-md"><div class="border rounded p-2"><div class="small text-muted">{{ $label }}</div><div class="fw-semibold">KES {{ number_format((float) $value, 2) }}</div></div></div>
                                    @endforeach
                                </div>
                                <small class="text-muted d-block mt-2">{{ AdvanceLimits::bindingMessage($limits) }}</small>
                            @endif

                            @if($needsNow)
                                <div class="alert alert-warning py-2 mt-3" id="needsBox">
                                    <strong>This request breaks these rules and needs an emergency override:</strong>
                                    <ul class="mb-0">
                                        @foreach($needsNow as $rule)
                                            <li>{{ SalaryAdvance::OVERRIDE_LABELS[$rule] ?? $rule }} @if(in_array($rule, $granted, true))<span class="badge bg-success">Override given</span>@endif</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-4 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">What you can do</h5></div>
                    <div class="card-body">
                        @if($canHr || $canHrSkip)
                            <form method="POST" action="{{ route('salary-advances.hr-approve', $advance->token) }}" id="hrApproveForm">
                                @csrf
                                @if($skipping)<div class="alert alert-info py-2 small">This request is still with the supervisor. You can approve it now, which skips that step and needs an override.</div>@endif
                                <label class="form-label" for="approved_amount">Amount to approve (KES)</label>
                                <input type="number" step="0.01" min="0.01" max="{{ (float) $advance->amount }}" class="form-control" name="approved_amount" id="approved_amount" value="{{ old('approved_amount', (float) $advance->amount) }}">
                                <small class="text-muted">You can approve less than was asked, with a note saying why.</small>
                                <label class="form-label mt-2" for="note">Note</label>
                                <textarea class="form-control" name="note" id="note" rows="2" maxlength="2000">{{ old('note') }}</textarea>

                                @foreach($toOverride as $rule)
                                    <label class="form-label mt-2" for="override_{{ $rule }}">Override: {{ SalaryAdvance::OVERRIDE_LABELS[$rule] ?? $rule }} <span class="text-danger">*</span></label>
                                    <textarea class="form-control" name="overrides[{{ $rule }}]" id="override_{{ $rule }}" rows="2" maxlength="2000" placeholder="The reason for this override">{{ old('overrides.' . $rule) }}</textarea>
                                @endforeach

                                <button type="submit" class="btn btn-success w-100 mt-3" id="hrApproveButton">Approve</button>
                            </form>
                        @endif
                        @if($canHrReject)
                            <button type="button" class="btn btn-outline-danger w-100 mt-2" data-bs-toggle="modal" data-bs-target="#hrRejectModal">Reject</button>
                        @endif

                        @if($canPay)
                            @if($unmet)
                                <div class="alert alert-warning py-2 small" id="unmetBox">It cannot be paid yet. HR has to override: {{ implode('; ', array_map(fn ($rule) => SalaryAdvance::OVERRIDE_LABELS[$rule] ?? $rule, $unmet)) }}.</div>
                            @endif
                            <form method="POST" action="{{ route('salary-advances.pay', $advance->token) }}" id="payForm">
                                @csrf
                                <p class="small text-muted mb-2">Pay <strong>KES {{ number_format($advance->final_amount, 2) }}</strong> to the staff member outside the system, then record it here. Payroll then takes it back.</p>
                                <label class="form-label" for="payment_date">Date paid <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" name="payment_date" id="payment_date" max="{{ now()->toDateString() }}" value="{{ old('payment_date', now()->toDateString()) }}" required>
                                <label class="form-label mt-2" for="payment_reference">Payment reference <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="payment_reference" id="payment_reference" maxlength="100" value="{{ old('payment_reference') }}" required>
                                <button type="submit" class="btn btn-success w-100 mt-3" id="payButton">Mark as paid</button>
                            </form>
                            <button type="button" class="btn btn-outline-danger w-100 mt-2" data-bs-toggle="modal" data-bs-target="#payRejectModal">Do not pay (reject)</button>
                        @endif

                        @if($canOverride && !$canHr && !$canHrSkip)
                            <p class="small text-muted">Only the rules that have to be overridden before it can be approved or paid can be given an override here.</p>
                        @endif
                        @if($canOverride && $needsNow && array_diff($needsNow, $granted))
                            <form method="POST" action="{{ route('salary-advances.override', $advance->token) }}" id="overrideForm" class="mt-3">
                                @csrf
                                <label class="form-label" for="override_rule">Give an override</label>
                                <select class="form-select" name="rule" id="override_rule">
                                    @foreach(array_diff($needsNow, $granted) as $rule)<option value="{{ $rule }}">{{ SalaryAdvance::OVERRIDE_LABELS[$rule] ?? $rule }}</option>@endforeach
                                </select>
                                <textarea class="form-control mt-2" name="reason" rows="2" maxlength="2000" minlength="5" required placeholder="The reason for this override"></textarea>
                                <button type="submit" class="btn btn-outline-primary w-100 mt-2">Record the override</button>
                            </form>
                        @endif

                        @if($canCancel)
                            <form method="POST" action="{{ route('salary-advances.cancel', $advance->token) }}" class="mt-3" onsubmit="return confirm('Cancel this request?');">@csrf
                                <button type="submit" class="btn btn-outline-secondary w-100">Cancel the request</button>
                            </form>
                        @endif

                        @unless($canHr || $canHrSkip || $canHrReject || $canPay || $canOverride || $canCancel)
                            <p class="text-muted mb-0">There is nothing for you to do on this request.</p>
                        @endunless
                    </div>
                </div>
            </div>
        </div>

        <div class="row mb-3">
            <div class="col-lg-6 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">History</h5></div>
                    <div class="card-body">@include('payroll.salary-advances.partials.history', ['advance' => $advance])</div>
                </div>
            </div>
            <div class="col-lg-6 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">Emergency overrides on this request</h5></div>
                    <div class="card-body">
                        @forelse($advance->overrides as $override)
                            <div class="mb-2 small">
                                <strong>{{ $override->rule_label }}</strong>
                                <span class="text-muted">&middot; {{ $override->created_at?->format('d M Y H:i') }}@if($override->grantedBy) &middot; {{ $override->grantedBy->name }}@endif</span>
                                <div>{{ $override->reason }}</div>
                            </div>
                        @empty
                            <p class="text-muted mb-0">No override has been given.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('modals')
@if($canHrReject)
<div class="modal fade" id="hrRejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('salary-advances.hr-reject', $advance->token) }}">@csrf
            <div class="modal-header"><h5 class="modal-title">Reject the request</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label" for="hr_reason">Reason <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="hr_reason" rows="2" minlength="5" maxlength="2000" required></textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
        </form>
    </div></div>
</div>
@endif
@if($canPay)
<div class="modal fade" id="payRejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('salary-advances.pay-reject', $advance->token) }}">@csrf
            <div class="modal-header"><h5 class="modal-title">Do not pay this advance</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label" for="pay_reason">Reason <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="pay_reason" rows="2" minlength="5" maxlength="2000" required></textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
        </form>
    </div></div>
</div>
@endif
@endsection
