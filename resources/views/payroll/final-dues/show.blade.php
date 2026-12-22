@extends('layouts.main')
@section('content')
@php
    use App\Models\ExitDues;
    use App\Models\ExitDuesLine;
    $staff = $dues->staff;
    $name = $staff?->full_names ?? 'the staff member';
    $kes = fn ($amount) => 'KES ' . number_format((float) $amount, 2);
    $plain = fn ($amount) => number_format((float) $amount, 2, '.', '');
    $net = (float) $dues->net_amount;
    $pane = old('pane');
    $fieldError = fn ($field) => $errors->first($field);
    $groups = [
        ['Owed to them', ExitDuesLine::EARNING, 'The company pays these.'],
        ['Owed by them', ExitDuesLine::DEDUCTION, 'The company takes these off.'],
    ];
    $lastDay = $exit?->last_working_day;
@endphp
<style>
    .dues-page .dues-tile { border: 1px solid #e3e8ef; border-radius: 8px; padding: 10px 12px; height: 100%; background: #fff; }
    .dues-page .dues-tile .t-label { font-size: 11px; text-transform: uppercase; letter-spacing: .03em; color: #8a97a8; }
    .dues-page .dues-tile .t-value { font-size: 18px; font-weight: 700; color: #24352c; line-height: 1.3; }
    .dues-page .dues-tile .t-sub { font-size: 11.5px; color: #6b7a8c; }
    .dues-page .dues-lines td { vertical-align: top; }
    .dues-page .dues-lines .basis { font-size: 12px; color: #6b7a8c; }
    .dues-page .dues-lines tr.zero .line-label { color: #8a97a8; }
    .dues-page .dues-timeline { list-style: none; padding: 0 0 0 14px; margin: 0; border-left: 2px solid #e3e8ef; }
    .dues-page .dues-timeline li { position: relative; padding: 0 0 12px 10px; }
    .dues-page .dues-timeline li::before { content: ''; position: absolute; left: -20px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: #b8c4d2; border: 2px solid #fff; }
    .dues-page .dues-timeline li:first-child::before { background: #2f6fe4; }
    @media (min-width: 992px) { .dues-page .dues-side { position: sticky; top: 90px; } }
</style>
<div class="page-body dues-page" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="card mb-3">
            <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2 pb-2">
                <div>
                    <h5 class="mb-0">Final dues: {{ $name }}
                        <span class="badge bg-{{ $dues->status_colour }} ms-2 align-middle" id="duesStatus">{{ $dues->status_label }}</span>
                    </h5>
                    <small class="text-muted">{{ $staff?->staff_number }} &middot; {{ $wayLabel }} &middot; last working day {{ $lastDay?->format('d M Y') ?? 'not entered' }}</small>
                </div>
                <div class="ms-auto d-flex flex-wrap gap-2">
                    <a href="{{ route('final-dues.index') }}" class="btn btn-light btn-sm">Back to the list</a>
                    @if($canSeeExit)<a href="{{ $exitUrl }}" class="btn btn-outline-secondary btn-sm" id="openExit">Open the exit</a>@endif
                </div>
            </div>
            <div class="card-body pt-2">
                @if($errors->any())
                    <div class="alert alert-danger py-2" id="duesErrors">Nothing was saved. {{ $errors->first() }}</div>
                @endif
                @if($dues->status === ExitDues::DRAFT && $dues->returned_reason)
                    <div class="alert alert-danger py-2" id="returnedNotice"><strong>Sent back by the accountant:</strong> {{ $dues->returned_reason }}</div>
                @endif
                @if($stale)
                    <div class="alert alert-warning py-2" id="staleNotice">The last working day, the way of leaving or the notice date changed after these figures were worked out. Use <strong>Work them out again</strong> before sending them.</div>
                @endif
                @if($dues->status === ExitDues::WITH_ACCOUNTANT)
                    <div class="alert alert-info py-2" id="withAccountantNotice">Sent to the accountant on {{ $dues->submitted_at?->format('d M Y') }}{{ $dues->submitter ? ' by ' . $dues->submitter->name : '' }}. {{ $canApprove ? 'Check the figures and approve them, or send them back.' : ($mine ? 'You prepared or sent them, so someone else must approve them.' : 'Waiting for the accountant.') }}</div>
                @elseif($dues->status === ExitDues::APPROVED)
                    <div class="alert alert-success py-2" id="approvedNotice">Approved by {{ $dues->approver?->name ?? 'the accountant' }} on {{ $dues->approved_at?->format('d M Y') }}.{{ $dues->approval_note ? ' ' . $dues->approval_note : '' }} The exit can be completed once everything else is done.</div>
                @elseif($dues->status === ExitDues::PAID)
                    <div class="alert alert-dark py-2" id="paidNotice">Settled on {{ $dues->payment_date?->format('d M Y') }} by {{ $dues->payer?->name ?? 'the accountant' }}, reference {{ $dues->payment_reference }}.</div>
                @endif

                <div class="row g-2">
                    <div class="col-6 col-md-3"><div class="dues-tile"><div class="t-label">Owed to them</div><div class="t-value">{{ $kes($dues->total_earnings) }}</div></div></div>
                    <div class="col-6 col-md-3"><div class="dues-tile"><div class="t-label">Owed by them</div><div class="t-value">{{ $kes($dues->total_deductions) }}</div></div></div>
                    <div class="col-6 col-md-3">
                        <div class="dues-tile" id="duesNet" style="{{ $net < 0 ? 'border-color:#e8a5a5;background:#fff5f5;' : 'border-color:#bfe5cd;background:#f2fbf6;' }}">
                            <div class="t-label">{{ $net < 0 ? 'They owe the company' : 'Payable to them' }}</div>
                            <div class="t-value">{{ $kes(abs($net)) }}</div>
                            <div class="t-sub">before tax</div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="dues-tile">
                            <div class="t-label">Daily rate</div>
                            <div class="t-value">{{ $dues->daily_rate !== null ? $kes($dues->daily_rate) : 'Not known' }}</div>
                            <div class="t-sub">{{ $dues->basic_salary !== null ? 'Basic ' . $kes($dues->basic_salary) . ' ÷ ' . $dues->days_divisor : 'No contract salary on record' }}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-lg-8">
                @if($canEdit)
                    <form method="POST" action="{{ route('final-dues.save', $dues->token) }}" id="linesForm">
                        @csrf
                @endif

                @foreach($groups as [$title, $direction, $help])
                    @php $lines = $dues->lines->where('direction', $direction); @endphp
                    <div class="card mb-3" id="group-{{ $direction }}">
                        <div class="card-header bg-light py-2 d-flex align-items-center">
                            <h6 class="mb-0">{{ $title }}</h6>
                            <span class="small text-muted ms-2">{{ $help }}</span>
                            <span class="ms-auto fw-semibold">{{ $kes($direction === ExitDuesLine::EARNING ? $dues->total_earnings : $dues->total_deductions) }}</span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm mb-0 dues-lines">
                                    <thead><tr><th style="width:26%">Line</th><th style="width:20%" class="text-end">Amount (KES)</th><th>How it was worked out</th></tr></thead>
                                    <tbody>
                                        @foreach($lines as $line)
                                            @php
                                                $isZero = (float) $line->amount == 0.0;
                                                $manual = $line->isManual();
                                                $showReason = old("lines.{$line->id}.reason") !== null && old("lines.{$line->id}.reason") !== '' || $fieldError("lines.{$line->id}.reason");
                                            @endphp
                                            <tr class="{{ $isZero ? 'zero' : '' }}" data-line="{{ $line->line_key }}" data-line-id="{{ $line->id }}">
                                                <td class="line-label">{{ $line->label }}@if($line->isChanged())<span class="badge bg-warning text-dark ms-1">Changed</span>@endif</td>
                                                <td class="text-end">
                                                    @if($canEdit)
                                                        <input type="text" inputmode="decimal" class="form-control form-control-sm text-end line-amount @if($fieldError("lines.{$line->id}.amount")) is-invalid @endif"
                                                               name="lines[{{ $line->id }}][amount]" value="{{ old("lines.{$line->id}.amount", $plain($line->amount)) }}" data-system="{{ $manual ? '' : $plain($line->system_amount) }}">
                                                        @if($fieldError("lines.{$line->id}.amount"))<div class="invalid-feedback d-block text-start">{{ $fieldError("lines.{$line->id}.amount") }}</div>@endif
                                                    @else
                                                        <span class="{{ $isZero ? 'text-muted' : 'fw-semibold' }}">{{ number_format((float) $line->amount, 2) }}</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    <div class="basis">{{ $line->basis }}</div>
                                                    @if($line->isChanged())
                                                        <div class="basis"><strong>The system worked out {{ $kes($line->system_amount) }}.</strong> Changed because: {{ $line->reason }}</div>
                                                    @elseif($manual && $line->note && !$canEdit)
                                                        <div class="basis"><strong>{{ $line->note }}</strong></div>
                                                    @endif
                                                    @if($canEdit)
                                                        @if($manual)
                                                            <input type="text" class="form-control form-control-sm mt-1 @if($fieldError("lines.{$line->id}.note")) is-invalid @endif" name="lines[{{ $line->id }}][note]" maxlength="500"
                                                                   value="{{ old("lines.{$line->id}.note", $line->note) }}" placeholder="Describe it (needed when there is an amount)">
                                                            @if($fieldError("lines.{$line->id}.note"))<div class="invalid-feedback d-block">{{ $fieldError("lines.{$line->id}.note") }}</div>@endif
                                                        @else
                                                            <div class="reason-wrap mt-1" @if(!$line->isChanged() && !$showReason) style="display:none" @endif>
                                                                <input type="text" class="form-control form-control-sm @if($fieldError("lines.{$line->id}.reason")) is-invalid @endif" name="lines[{{ $line->id }}][reason]" maxlength="500"
                                                                       value="{{ old("lines.{$line->id}.reason", $line->reason) }}" placeholder="Why the figure is changed">
                                                                @if($fieldError("lines.{$line->id}.reason"))<div class="invalid-feedback d-block">{{ $fieldError("lines.{$line->id}.reason") }}</div>@endif
                                                            </div>
                                                        @endif
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @endforeach

                <div class="card mb-3" id="payeeCard">
                    <div class="card-body py-2">
                        <label class="form-label small fw-semibold mb-1" for="payee_note">Who receives it, and any note for the accountant</label>
                        @if($canEdit)
                            <input type="text" class="form-control form-control-sm" id="payee_note" name="payee_note" maxlength="500" value="{{ old('payee_note', $dues->payee_note) }}" placeholder="For example the next of kin when someone has died">
                        @else
                            <div class="small">{{ $dues->payee_note ?: 'Paid to the staff member.' }}</div>
                        @endif
                    </div>
                </div>

                @if($canEdit)
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <button type="submit" class="btn btn-outline-primary" id="saveLines">Save the changes</button>
                            <button type="submit" class="btn btn-primary" id="sendToAccountant" formaction="{{ route('final-dues.submit', $dues->token) }}" @disabled($stale)>Save and send to the accountant</button>
                        </div>
                    </form>
                    <form method="POST" action="{{ route('final-dues.recalculate', $dues->token) }}" id="recalculateForm" class="mb-3"
                          onsubmit="return confirm('This puts every figure the system works out back to what it works out now, and drops your changes to them. Continue?');">
                        @csrf
                        <button type="submit" class="btn btn-link btn-sm p-0">Work them out again from the system</button>
                        <span class="small text-muted">Use this after the last working day, the way of leaving or the notice changed.</span>
                    </form>
                @endif
            </div>

            <div class="col-lg-4">
                <div class="dues-side">
                    @if($canApprove)
                        <div class="card mb-3" id="decisionCard">
                            <div class="card-header bg-light py-2"><h6 class="mb-0">Your decision</h6></div>
                            <div class="card-body">
                                <form method="POST" action="{{ route('final-dues.approve', $dues->token) }}" id="approveForm">
                                    @csrf
                                    <input type="text" class="form-control form-control-sm mb-2" name="note" maxlength="500" placeholder="A note (optional)">
                                    <button type="submit" class="btn btn-success w-100">Approve the final dues</button>
                                </form>
                                <hr>
                                <form method="POST" action="{{ route('final-dues.send-back', $dues->token) }}" id="sendBackForm">
                                    @csrf
                                    <label class="form-label small mb-1">Or send them back to HR</label>
                                    <textarea class="form-control form-control-sm @if($fieldError('reason') && $pane === 'return') is-invalid @endif" name="reason" rows="2" placeholder="What must HR change?">{{ $pane === 'return' ? old('reason') : '' }}</textarea>
                                    @if($pane === 'return' && $fieldError('reason'))<div class="invalid-feedback d-block">{{ $fieldError('reason') }}</div>@endif
                                    <button type="submit" class="btn btn-outline-danger btn-sm mt-2">Send back to HR</button>
                                </form>
                            </div>
                        </div>
                    @endif

                    @if($canSettle)
                        <div class="card mb-3" id="settleCard">
                            <div class="card-header bg-light py-2"><h6 class="mb-0">{{ $net < 0 ? 'Record the recovery' : 'Record the payment' }}</h6></div>
                            <div class="card-body">
                                <form method="POST" action="{{ route('final-dues.settle', $dues->token) }}" id="settleForm">
                                    @csrf
                                    <div class="mb-2">
                                        <label class="form-label small mb-1" for="payment_date">Date</label>
                                        <input type="date" class="form-control form-control-sm @if($fieldError('payment_date')) is-invalid @endif" id="payment_date" name="payment_date" max="{{ $today->toDateString() }}" value="{{ old('payment_date', $today->toDateString()) }}">
                                        @if($fieldError('payment_date'))<div class="invalid-feedback d-block">{{ $fieldError('payment_date') }}</div>@endif
                                    </div>
                                    <div class="mb-2">
                                        <label class="form-label small mb-1" for="payment_reference">Reference</label>
                                        <input type="text" class="form-control form-control-sm @if($fieldError('payment_reference')) is-invalid @endif" id="payment_reference" name="payment_reference" maxlength="120" value="{{ old('payment_reference') }}" placeholder="The bank or M-Pesa reference">
                                        @if($fieldError('payment_reference'))<div class="invalid-feedback d-block">{{ $fieldError('payment_reference') }}</div>@endif
                                    </div>
                                    <button type="submit" class="btn btn-dark w-100">{{ $net < 0 ? 'Mark as recovered' : 'Mark as paid' }}</button>
                                </form>
                            </div>
                        </div>
                    @endif

                    @if($canTakeBack)
                        <div class="card mb-3" id="takeBackCard">
                            <div class="card-body py-2">
                                <a class="small" data-bs-toggle="collapse" href="#reopenFormWrap">Take them back to change them</a>
                                <div class="collapse @if($pane === 'reopen') show @endif" id="reopenFormWrap">
                                    <form method="POST" action="{{ route('final-dues.reopen', $dues->token) }}" id="reopenForm" class="mt-2">
                                        @csrf
                                        <p class="small text-muted mb-1">They go back to draft and the accountant approves them again.</p>
                                        <textarea class="form-control form-control-sm @if($fieldError('reason') && $pane === 'reopen') is-invalid @endif" name="reason" rows="2" placeholder="What needs changing">{{ $pane === 'reopen' ? old('reason') : '' }}</textarea>
                                        @if($pane === 'reopen' && $fieldError('reason'))<div class="invalid-feedback d-block">{{ $fieldError('reason') }}</div>@endif
                                        <button type="submit" class="btn btn-outline-warning btn-sm mt-2">Take them back</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="card mb-3" id="historyCard">
                        <div class="card-header bg-light py-2"><h6 class="mb-0">History</h6></div>
                        <div class="card-body" style="max-height:380px;overflow-y:auto;">
                            @if($events->isNotEmpty())
                                <ul class="dues-timeline mb-0">
                                    @foreach($events as $event)
                                        <li>
                                            <div class="small text-muted">{{ $event->created_at?->format('d M Y, H:i') }} &middot; {{ $event->user?->name ?? 'The system' }}</div>
                                            <div class="small">{{ $event->summary }}</div>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="small text-muted mb-0">Nothing recorded yet.</p>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function () {
    // A reason is asked for only when a figure the system worked out is changed
    function checkReason($input) {
        const system = $input.data('system');
        if (system === '' || system === undefined) {
            return;
        }
        const typed = String($input.val()).replace(/,/g, '').trim();
        const changed = typed !== '' && !isNaN(typed) && Math.abs(parseFloat(typed) - parseFloat(system)) >= 0.005;
        $input.closest('tr').find('.reason-wrap').toggle(changed || $input.closest('tr').find('.reason-wrap input').val() !== '');
    }
    $('.line-amount').on('input change', function () {
        checkReason($(this));
    });
});
</script>
@endsection
