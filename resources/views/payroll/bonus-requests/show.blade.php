@extends('layouts.main')

@section('content')
@php
    use App\Models\BonusRequest;
    $percentText = $bonus->percent !== null ? rtrim(rtrim(number_format((float) $bonus->percent, 2, '.', ''), '0'), '.') : null;
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">

        @if($errors->any())
            <div class="alert alert-danger py-2" id="bonusErrors">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
        @endif

        <div class="row mb-3">
            <div class="col-lg-8 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Bonus for {{ $bonus->staff?->full_names ?? 'Unknown' }}
                                <span class="badge bg-{{ $bonus->status_colour }} ms-2">{{ $bonus->status_label }}</span>
                            </h5>
                            <small class="text-muted">{{ $bonus->staff?->staff_number }} &middot; asked {{ $bonus->created_at?->format('d M Y H:i') }}@if($bonus->requester) by {{ $bonus->requester->name }}@endif &middot; with the {{ $bonus->payroll_month?->format('F Y') }} pay</small>
                        </div>
                        <div class="ms-auto"><a href="{{ route('bonus-requests.index') }}" class="btn btn-light btn-sm">Back to the list</a></div>
                    </div>
                    <div class="card-body">
                        <div class="row g-2 mb-3">
                            @foreach([
                                ['Amount', 'KES ' . number_format((float) $bonus->amount, 2)],
                                ['Paid with', $bonus->payroll_month?->format('F Y') . ' pay'],
                                ['Paid as', $bonus->element?->element_name ?? '-'],
                            ] as [$label, $value])
                                <div class="col-sm-4"><div class="border rounded p-2"><div class="small text-muted">{{ $label }}</div><div class="fw-semibold">{{ $value }}</div></div></div>
                            @endforeach
                        </div>

                        <p class="mb-1"><strong>How the amount was set:</strong>
                            @if($bonus->basis === BonusRequest::BASIS_FIXED)
                                A fixed amount.
                            @elseif($bonus->basis === BonusRequest::BASIS_PERCENT)
                                {{ $percentText }}% of basic pay (KES {{ number_format((float) $bonus->basic_salary, 2) }}).
                            @elseif($bonus->basis === BonusRequest::BASIS_GRATUITY)
                                The gratuity/service pay owed on the contract when it was asked for. {{ $bonus->basis_note }}
                            @elseif(!isset(\App\Models\BonusWay::BUILT_IN[$bonus->basis]))
                                {{ $bonus->basis_label }}@if($bonus->basis_note): {{ $bonus->basis_note }}@endif.@if($bonus->basic_salary) Basic pay KES {{ number_format((float) $bonus->basic_salary, 2) }}.@endif
                            @else
                                {{ $percentText }}% of basic pay (KES {{ number_format((float) $bonus->basic_salary, 2) }}), the share set for
                                <strong>{{ $levelLabel }}</strong>, from the performance review
                                @if($bonus->review)
                                    "{{ $bonus->review->cycle?->name ?? 'Review' }}" (final score {{ number_format((float) $bonus->review->final_score, 2) }})@if($canSeeReview), <a href="{{ route('performance.analysis.review', $bonus->review->id) }}">see the analysis</a>@endif.
                                @else
                                    that is no longer available.
                                @endif
                            @endif
                        </p>
                        <p class="mb-1"><strong>What it is for:</strong> {{ $bonus->reason }}</p>

                        @if($appealOpenUntil)
                            <div class="alert alert-info py-2 mt-2" id="appealNote">The staff member can still appeal this review until {{ $appealOpenUntil->format('d M Y') }}. Approving now is allowed, but an appeal could change the result.</div>
                        @endif
                        @if($bonus->status === BonusRequest::REJECTED)
                            <div class="alert alert-danger py-2 mt-2">Rejected{{ $bonus->rejected_at ? ' on ' . $bonus->rejected_at->format('d M Y') : '' }}: {{ $bonus->rejected_reason }}</div>
                        @endif
                        @if($bonus->status === BonusRequest::APPROVED)
                            <div class="alert alert-success py-2 mt-2" id="payrollState">
                                Approved on {{ $bonus->approved_at?->format('d M Y') }}@if($bonus->approver) by {{ $bonus->approver->name }}@endif. {{ $payrollState }}
                                @if($bonus->approver_note)<div class="small mt-1">Note: {{ $bonus->approver_note }}</div>@endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-4 mb-3">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">What you can do</h5></div>
                    <div class="card-body">
                        @if($canDecide)
                            <form method="POST" action="{{ route('bonus-requests.approve', $bonus->token) }}" id="approveForm">
                                @csrf
                                <p class="small text-muted">Approving adds KES {{ number_format((float) $bonus->amount, 2) }} to {{ $bonus->staff?->full_names }}'s {{ $bonus->payroll_month?->format('F Y') }} pay as a one-time item.</p>
                                <label class="form-label" for="note">Note (optional)</label>
                                <textarea class="form-control" name="note" id="note" rows="2" maxlength="2000">{{ old('note') }}</textarea>
                                <button type="submit" class="btn btn-success w-100 mt-3" id="approveButton">Approve</button>
                            </form>
                            <button type="button" class="btn btn-outline-danger w-100 mt-2" data-bs-toggle="modal" data-bs-target="#rejectModal">Reject</button>
                        @elseif($approveDenial)
                            <p class="small text-muted" id="denial">{{ $approveDenial }}</p>
                        @endif

                        @if($canCancel)
                            <form method="POST" action="{{ route('bonus-requests.cancel', $bonus->token) }}" class="mt-3" onsubmit="return confirm('{{ $bonus->status === BonusRequest::APPROVED ? 'Cancel this bonus and take it off the payroll?' : 'Cancel this request?' }}');">@csrf
                                <button type="submit" class="btn btn-outline-secondary w-100" id="cancelButton">{{ $bonus->status === BonusRequest::APPROVED ? 'Cancel and take off the payroll' : 'Cancel the request' }}</button>
                            </form>
                        @endif

                        @unless($canDecide || $canCancel || $approveDenial)
                            <p class="text-muted mb-0">There is nothing for you to do on this request.</p>
                        @endunless
                    </div>
                </div>
            </div>
        </div>

        <div class="row mb-3">
            <div class="col-12 mb-3">
                <div class="card">
                    <div class="card-header card-no-border"><h5 class="mb-0">History</h5></div>
                    <div class="card-body">
                        @forelse($bonus->events as $event)
                            <div class="mb-2 small">
                                <strong>{{ $event->label }}</strong>
                                <span class="text-muted">&middot; {{ $event->created_at?->format('d M Y H:i') }}@if($event->user) &middot; {{ $event->user->name }}@endif</span>
                                @if($event->details)<div>{{ $event->details }}</div>@endif
                                @if($event->reason)<div class="text-muted">{{ $event->reason }}</div>@endif
                            </div>
                        @empty
                            <p class="text-muted mb-0">Nothing has been done yet.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('modals')
@if($canDecide)
<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-md"><div class="modal-content">
        <form method="POST" action="{{ route('bonus-requests.reject', $bonus->token) }}">@csrf
            <div class="modal-header"><h5 class="modal-title">Reject the bonus request</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <label class="form-label" for="reject_reason">Reason <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="reject_reason" rows="2" minlength="5" maxlength="2000" required></textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
        </form>
    </div></div>
</div>
@endif
@endsection
