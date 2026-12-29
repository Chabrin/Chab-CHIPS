@extends('layouts.main')
@section('content')
@php
    use App\Models\EmployeeTermination;
    use App\Services\Exits\ExitTypes;
    $exit = $record;
    $staff = $exit->staff;
    $name = $staff?->full_names ?? 'the staff member';
    $canUpdate = auth()->user()?->isAbleTo('update_employee_terminations') ?? false;
    $open = $exit->isOpen();
    $completed = $exit->isCompleted();
    // Recorded after the person had already left: there were no steps to go through
    $past = (bool) $exit->past_record;
    $dues = $exit->dues;
    $canReadDues = auth()->user()?->isAbleTo('read_final_dues') ?? false;
    $change = $open && $canUpdate;
    $pane = old('pane');
    $fieldError = fn ($field) => $errors->first($field);
    $interview = $exit->exitInterview;
    $skipped = $exit->interview_skipped_at !== null;
    $profileUrl = $staff ? route('staff.show', \Illuminate\Support\Facades\Crypt::encrypt($staff->id)) : null;
    $last = $state['last'];
    $checks = $state['checks'];
    $kes = fn ($amount) => 'KES ' . (fmod((float) $amount, 1.0) == 0.0 ? number_format((float) $amount) : number_format((float) $amount, 2));
    $days = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');

    // The progress bar: each step is done, the current one (the first not done) or still to come
    $steps = [
        'started' => ['Exit started', true, $exit->date_time?->format('d M Y')],
        'last_day' => ['Last working day', $completed || ($checks['last_day']['ok'] ?? false), $last?->format('d M Y') ?? 'Not entered'],
        'clearance' => ['Clearance', $completed || $exit->clearanceDone(), $exit->clearanceDone() ? 'Done' : 'To do'],
        'interview' => ['Exit interview', $completed || $interview !== null || $skipped, $interview ? 'Recorded' : ($skipped ? 'Skipped' : 'To do')],
        'final_dues' => ['Final dues', $completed || ($checks['final_dues']['ok'] ?? false), ($completed || ($checks['final_dues']['ok'] ?? false)) ? 'Approved' : ($dues ? $dues->status_label : 'To do')],
        'payroll' => ['Final payroll', $completed || ($checks['payroll']['ok'] ?? false), ($completed || ($checks['payroll']['ok'] ?? false)) ? 'Approved' : 'Waiting'],
        'completed' => ['Completed', $completed, $completed ? $exit->completed_at?->format('d M Y') : ($state['can_complete'] ? 'Ready' : 'Not yet')],
    ];
    $current = $open ? collect($steps)->search(fn ($step) => !$step[1]) : null;

    // The one thing to do next, and where on the page it is done
    $firstMissing = collect($checks)->search(fn ($check) => !$check['ok']);
    $nextTarget = match ($firstMissing) { 'clearance' => '#clearanceCard', 'interview' => '#interviewCard', 'final_dues' => '#finalDuesCard', false => '#completeCard', default => null };

    // What the system knows, as four figures
    $owed = collect($facts['deductions'] ?? []);
    $helb = collect($facts['helb'] ?? []);
    $advances = collect($facts['advances'] ?? []);
    $leave = $facts['leave'] ?? null;

    $clearanceFormOpen = $change && (!$exit->clearanceDone() || $pane === 'clearance');
    // The notice to clear (Absconded and any way HR set to send one): null for every other way of leaving
    $notice = $notice ?? null;
    $noticeOver = $notice !== null && $notice['lapsed'];
    $noticeFormOpen = $change && $pane === 'notice' && ($errors->has('given_on') || $errors->has('how'));
    $interviewFormOpen = $change && (($interview === null && !$skipped) || $pane === 'interview');
    $assets = old('assets_status', $exit->assets_status);
    $handover = old('handover_status', $exit->handover_status);
    $checkIcon = fn (string $key, bool $ok) => $ok ? ['check_circle', 'text-success'] : (in_array($key, ['last_day', 'payroll'], true) ? ['schedule', 'text-info'] : ['radio_button_unchecked', 'text-muted']);
@endphp
<style>
    .exit-page .exit-steps { display: flex; list-style: none; padding: 0; margin: 0; overflow-x: auto; }
    .exit-page .exit-steps li { flex: 1 1 0; min-width: 110px; position: relative; text-align: center; padding: 0 4px; }
    .exit-page .exit-steps li:not(:first-child)::before { content: ''; position: absolute; top: 15px; left: -50%; width: 100%; height: 2px; background: #dfe5ec; }
    .exit-page .exit-steps li.done:not(:first-child)::before, .exit-page .exit-steps li.current:not(:first-child)::before { background: #2e9d5b; }
    .exit-page .exit-dot { position: relative; z-index: 1; width: 32px; height: 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center;
        border: 2px solid #cfd8e3; background: #fff; color: #8a97a8; font-weight: 600; font-size: 13px; }
    .exit-page li.done .exit-dot { background: #2e9d5b; border-color: #2e9d5b; color: #fff; }
    .exit-page li.current .exit-dot { border-color: #2f6fe4; color: #2f6fe4; box-shadow: 0 0 0 4px rgba(47, 111, 228, .15); }
    .exit-page .exit-step-label { font-size: 12.5px; font-weight: 600; margin-top: 4px; color: #24352c; }
    .exit-page li:not(.done):not(.current) .exit-step-label { color: #8a97a8; }
    .exit-page .exit-step-sub { font-size: 11.5px; color: #8a97a8; }
    .exit-page .exit-next { display: flex; align-items: center; gap: 10px; border-radius: 8px; padding: 10px 14px; background: #eef4ff; border: 1px solid #cddcfb; }
    .exit-page .exit-next.ready { background: #eaf7ef; border-color: #bfe5cd; }
    .exit-page .exit-notice { border: 1px solid #cddcfb; border-left: 4px solid #2f6fe4; border-radius: 8px; padding: 12px 14px; background: #f7faff; }
    .exit-page .exit-notice.is-todo { border-color: #f0d9a4; border-left-color: #e0a100; background: #fffaf0; }
    .exit-page .exit-notice.is-given { border-color: #bfe5cd; border-left-color: #2e9d5b; background: #f4fbf7; }
    .exit-page .exit-notice.is-over { border-color: #f1c4c4; border-left-color: #d64545; background: #fff6f6; }
    .exit-page .exit-notice .n-title { font-weight: 700; color: #24352c; }
    .exit-page .exit-tile { border: 1px solid #e3e8ef; border-radius: 8px; padding: 10px 12px; height: 100%; background: #fff; }
    .exit-page .exit-tile.attention { border-color: #f0c36d; background: #fffaf0; }
    .exit-page .exit-tile .t-label { font-size: 11px; text-transform: uppercase; letter-spacing: .03em; color: #8a97a8; }
    .exit-page .exit-tile .t-value { font-size: 17px; font-weight: 700; color: #24352c; line-height: 1.3; }
    .exit-page .exit-tile .t-sub { font-size: 11.5px; color: #6b7a8c; }
    .exit-page .exit-card-title { display: flex; align-items: center; gap: 6px; margin: 0; font-size: .95rem; }
    .exit-page .exit-card-title .material-symbols-outlined { font-size: 20px; }
    .exit-page .exit-question { border: 1px solid #edf0f4; border-radius: 8px; padding: 12px; height: 100%; }
    .exit-page .exit-question .q { font-weight: 600; margin-bottom: 8px; }
    .exit-page .exit-checks li { display: flex; gap: 8px; margin-bottom: 10px; }
    .exit-page .exit-checks .material-symbols-outlined { font-size: 20px; margin-top: 1px; }
    .exit-page .exit-timeline { list-style: none; padding: 0 0 0 14px; margin: 0; border-left: 2px solid #e3e8ef; }
    .exit-page .exit-timeline li { position: relative; padding: 0 0 12px 10px; }
    .exit-page .exit-timeline li::before { content: ''; position: absolute; left: -20px; top: 4px; width: 10px; height: 10px; border-radius: 50%; background: #b8c4d2; border: 2px solid #fff; }
    .exit-page .exit-timeline li:first-child::before { background: #2f6fe4; }
    .exit-page details.exit-more summary { cursor: pointer; color: #2f6fe4; font-size: 13px; }
    .exit-page details.exit-more ul { padding-left: 18px; list-style: disc; margin: 6px 0 0; }
    .exit-page details.exit-more li { display: list-item; }
    @media (min-width: 992px) { .exit-page .exit-side { position: sticky; top: 90px; } }
</style>
<div class="page-body exit-page" style="padding-top:10px;">
    <div class="container-fluid">
        {{-- Who, how, when, and where the exit stands --}}
        <div class="card mb-3">
            <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2 pb-2">
                <div>
                    <h5 class="mb-0">Exit: {{ $staff?->full_names ?? 'Unknown staff member' }}
                        <span class="badge bg-{{ $state['colour'] }} ms-2 align-middle" id="exitStage">{{ $state['label'] }}</span>
                    </h5>
                    <small class="text-muted">{{ $staff?->staff_number }} &middot; {{ $exit->contract?->position?->position_name ?? $staff?->position?->position_name ?? 'No position' }} &middot; {{ $exit->way_label }}</small>
                </div>
                <div class="ms-auto d-flex flex-wrap gap-2">
                    <a href="{{ route('employee.termination.index') }}" class="btn btn-light btn-sm">Back to the list</a>
                    @if($profileUrl)<a href="{{ $profileUrl }}" class="btn btn-outline-secondary btn-sm">Staff profile</a>@endif
                    @if($change)
                        <a href="{{ route('employee.termination.edit', $exit->id) }}" class="btn btn-outline-primary btn-sm" id="changeDetails">Change the details</a>
                    @endif
                    @if($completed)
                        <a href="{{ route('employee.termination.certificate', $exit->id) }}" target="_blank" class="btn btn-dark btn-sm" id="certificateLink">Certificate of Service</a>
                    @endif
                </div>
            </div>
            <div class="card-body pt-2">
                @if($errors->any())
                    <div class="alert alert-danger py-2">Nothing was saved. {{ $errors->first() }}</div>
                @endif

                @unless($exit->isCancelled() || $past)
                    <ol class="exit-steps mb-3" id="exitProgress">
                        @foreach($steps as $key => [$label, $done, $sub])
                            <li class="{{ $done ? 'done' : ($key === $current ? 'current' : '') }}" data-step="{{ $key }}">
                                <span class="exit-dot">@if($done)<span class="material-symbols-outlined" style="font-size:18px;">check</span>@else{{ $loop->iteration }}@endif</span>
                                <div class="exit-step-label">{{ $label }}</div>
                                <div class="exit-step-sub">{{ $sub }}</div>
                            </li>
                        @endforeach
                    </ol>
                @endunless

                @if($past && $completed)
                    <div class="alert alert-dark py-2 mb-2" id="pastNotice">Past exit, recorded on {{ $exit->completed_at?->format('d M Y') ?? 'an unknown date' }}{{ $exit->completer ? ' by ' . $exit->completer->name : '' }} after {{ $name }} had left.
                        {{ $staff?->full_names }} is marked Terminated, with {{ $last?->format('d M Y') ?? 'no date' }} as the exit date.</div>
                @elseif($past)
                    <div class="alert alert-secondary py-2 mb-2" id="cancelledNotice">Past exit removed on {{ $exit->cancelled_at?->format('d M Y') }}{{ $exit->canceller ? ' by ' . $exit->canceller->name : '' }}: {{ $exit->cancel_reason }}</div>
                @elseif($completed)
                    <div class="alert alert-dark py-2 mb-2" id="completedNotice">Completed on {{ $exit->completed_at?->format('d M Y') ?? 'an unknown date' }}{{ $exit->completer ? ' by ' . $exit->completer->name : '' }}. {{ $staff?->full_names }} is marked Terminated, with {{ $last?->format('d M Y') ?? 'no date' }} as the exit date.</div>
                @elseif($exit->isCancelled())
                    <div class="alert alert-secondary py-2 mb-2" id="cancelledNotice">Cancelled on {{ $exit->cancelled_at?->format('d M Y') }}{{ $exit->canceller ? ' by ' . $exit->canceller->name : '' }}: {{ $exit->cancel_reason }}</div>
                @elseif($state['can_complete'])
                    <div class="exit-next ready mb-2" id="nextStep">
                        <span class="material-symbols-outlined text-success">task_alt</span>
                        <div class="flex-grow-1"><strong>Everything is done.</strong> The exit can be completed.</div>
                        @if($canUpdate)<a href="#completeCard" class="btn btn-success btn-sm">Complete it</a>@endif
                    </div>
                @elseif($state['next'])
                    <div class="exit-next mb-2" id="nextStep">
                        <span class="material-symbols-outlined text-primary">arrow_forward</span>
                        <div class="flex-grow-1"><strong>Next:</strong> {{ $state['next'] }}</div>
                        @if($change && $nextTarget && $nextTarget !== '#completeCard')<a href="{{ $nextTarget }}" class="btn btn-primary btn-sm flex-shrink-0 text-nowrap">Go to it</a>@endif
                    </div>
                @endif

                @if($exit->disciplineCase)
                    <div class="alert alert-light border py-2 mb-2 small">This exit comes from the disciplinary case
                        <a href="{{ route('discipline.tracker.show', \Illuminate\Support\Facades\Crypt::encrypt($exit->disciplineCase->id)) }}">{{ $exit->disciplineCase->case_number }}</a>
                        (<a href="{{ route('discipline.tracker.decision.letter', $exit->disciplineCase->id) }}" target="_blank">decision letter</a>).
                    </div>
                @endif
                @if($warnings)
                    <div class="alert alert-warning py-2 mb-2" id="exitWarnings">
                        <div class="d-flex gap-2"><span class="material-symbols-outlined">warning</span>
                            <ul class="mb-0 ps-3" style="list-style:disc;">@foreach($warnings as $warning)<li style="display:list-item;">{{ $warning }}</li>@endforeach</ul>
                        </div>
                    </div>
                @endif

                <div class="row g-2 mt-1">
                    @foreach([
                        ['How they are leaving', $exit->way_label],
                        ['Notice given', $exit->notice_date?->format('d M Y') ?? (ExitTypes::expectsNotice($exit->termination_reason_id) ? 'Not recorded' : 'Not needed')],
                        ['Last working day', $last?->format('d M Y') ?? 'Not entered'],
                        ['Started working', $start?->format('d M Y') ?? 'Not recorded'],
                        ['Years served', $exit->years_served !== null ? (int) $exit->years_served : '-'],
                        ['Login', $exit->login_blocked_at ? 'Off since ' . $exit->login_blocked_at->format('d M Y') : ($open && $last ? 'Goes off ' . $last->addDay()->format('d M Y') : 'Not changed')],
                    ] as [$label, $value])
                        <div class="col-6 col-md-4 col-xl-2">
                            <div class="exit-tile">
                                <div class="t-label">{{ $label }}</div>
                                <div class="fw-semibold">{{ $value }}</div>
                            </div>
                        </div>
                    @endforeach
                </div>
                @if($exit->reason_details || $exit->documentTrackers->isNotEmpty())
                    <div class="mt-2 small">
                        @if($exit->reason_details)<div style="white-space:pre-line;"><span class="text-muted">Reason:</span> {{ $exit->reason_details }}</div>@endif
                        @if($exit->documentTrackers->isNotEmpty())
                            <div><span class="text-muted">Documents:</span>
                                @foreach($exit->documentTrackers as $doc)<a href="{{ asset('storage/' . $doc->params) }}" target="_blank">{{ $doc->documents }}</a>@if(!$loop->last), @endif @endforeach
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        <div class="row">
            <div class="col-lg-8">
                {{-- Clearance --}}
                <div class="card mb-3" id="clearanceCard">
                    <div class="card-header bg-light py-2 d-flex align-items-center">
                        <h6 class="exit-card-title"><span class="material-symbols-outlined {{ $exit->clearanceDone() ? 'text-success' : 'text-muted' }}">{{ $exit->clearanceDone() ? 'check_circle' : 'inventory_2' }}</span> Clearance</h6>
                        @if($change && !$clearanceFormOpen)
                            <a class="btn btn-sm btn-outline-secondary ms-auto" data-bs-toggle="collapse" href="#clearanceFormWrap">Change</a>
                        @endif
                    </div>
                    <div class="card-body">
                        @if($notice)
                            @php
                                $nTo = implode(', ', $notice['to']);
                                $nLeft = $notice['days_left'];
                                $nTone = $noticeOver ? 'is-over' : ($notice['status'] === 'sent' ? 'is-given' : ($notice['status'] === 'sending' ? '' : 'is-todo'));
                            @endphp
                            <div class="exit-notice {{ $nTone }} mb-3" id="clearanceNotice" data-status="{{ $notice['status'] }}">
                                <div class="d-flex align-items-start gap-3 flex-wrap">
                                    <div class="flex-grow-1" style="min-width:240px;">
                                        <div class="n-title">Notice to clear
                                            @if($notice['status'] === 'sent')
                                                <span class="badge bg-{{ $noticeOver ? 'danger' : 'success' }} ms-1 align-middle" id="noticeBadge">{{ $noticeOver ? 'Days are over' : 'Given' }}</span>
                                            @elseif($notice['status'] === 'sending')
                                                <span class="badge bg-info ms-1 align-middle" id="noticeBadge">Sending</span>
                                            @elseif($notice['status'] === 'failed')
                                                <span class="badge bg-danger ms-1 align-middle" id="noticeBadge">Not sent</span>
                                            @else
                                                <span class="badge bg-warning text-dark ms-1 align-middle" id="noticeBadge">Not given yet</span>
                                            @endif
                                        </div>
                                        <div class="small" id="noticeText">
                                            @if($notice['status'] === 'none')
                                                {{ $name }} has not been given the notice. They have {{ $notice['days'] }} days from the day it is given to come and clear with the company.
                                                @if($notice['addresses'])It will be emailed to {{ implode(', ', $notice['addresses']) }}.@else<strong>There is no email address on their staff record</strong>, so give it another way (a call, a visit, a message) and record it here.@endif
                                            @elseif($notice['status'] === 'sending')
                                                The notice is being emailed to {{ $nTo }}. The {{ $notice['days'] }} days to clear start when it goes out.
                                            @elseif($notice['status'] === 'failed')
                                                The email to {{ $nTo }} could not be sent. Check the address and send it again, or record that it was given another way.
                                            @else
                                                @if($notice['via'] === 'email')Emailed to {{ $nTo }} on {{ $notice['sent_on']?->format('d M Y') }}.@else Given another way on {{ $notice['sent_on']?->format('d M Y') }}: {{ $notice['note'] }}@endif
                                                @if($noticeOver)
                                                    The {{ $notice['days'] }} days ended on <strong>{{ $notice['due']->format('d M Y') }}</strong>. If {{ $name }} has not cleared, record the company assets as Not returned and the handover as Not done below.
                                                @else
                                                    {{ $name }} has until <strong>{{ $notice['due']->format('d M Y') }}</strong> to clear ({{ $nLeft === 0 ? 'today is the last day' : $nLeft . ($nLeft === 1 ? ' day' : ' days') . ' left' }}).
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                    @if($change)
                                        <div class="d-flex flex-wrap gap-2 align-items-start">
                                            @if($notice['can_email'])
                                                <form method="POST" action="{{ route('employee.termination.notice', $exit->id) }}" id="noticeEmailForm">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm {{ $notice['status'] === 'none' || $notice['status'] === 'failed' ? 'btn-primary' : 'btn-outline-secondary' }}" id="sendNotice">{{ in_array($notice['status'], ['none', 'failed'], true) ? 'Send the notice by email' : 'Send the email again' }}</button>
                                                </form>
                                            @endif
                                            <a class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" href="#noticeGivenWrap" id="noticeGivenToggle">{{ $notice['status'] === 'sent' ? 'Record a new notice' : 'Record that it was given another way' }}</a>
                                        </div>
                                    @endif
                                </div>
                                @if($errors->has('notice'))<div class="text-danger small mt-2" id="noticeError">{{ $errors->first('notice') }}</div>@endif
                                @if($change)
                                    <div class="collapse {{ $noticeFormOpen ? 'show' : '' }}" id="noticeGivenWrap">
                                        <form method="POST" action="{{ route('employee.termination.notice.given', $exit->id) }}" id="noticeGivenForm" class="row g-2 mt-1">
                                            @csrf
                                            <div class="col-md-3">
                                                <label class="form-label small mb-1" for="noticeGivenOn">Day it was given <span class="text-danger">*</span></label>
                                                <input type="date" class="form-control form-control-sm" name="given_on" id="noticeGivenOn" max="{{ $today->toDateString() }}" value="{{ old('given_on', $today->toDateString()) }}" required>
                                                @if($fieldError('given_on'))<div class="text-danger small mt-1">{{ $fieldError('given_on') }}</div>@endif
                                            </div>
                                            <div class="col-md-9">
                                                <label class="form-label small mb-1" for="noticeHow">How it was given <span class="text-danger">*</span></label>
                                                <textarea class="form-control form-control-sm" name="how" id="noticeHow" rows="2" maxlength="1000" required placeholder="For example: Phoned on his personal number and told his brother, who promised to pass it on.">{{ old('how') }}</textarea>
                                                @if($fieldError('how'))<div class="text-danger small mt-1">{{ $fieldError('how') }}</div>@endif
                                            </div>
                                            <div class="col-12">
                                                <button type="submit" class="btn btn-primary btn-sm" id="saveNoticeGiven">Save the notice</button>
                                                <span class="small text-muted ms-2">The {{ $notice['days'] }} days to clear count from this day.@if($notice['status'] === 'sent') It replaces the notice above.@endif</span>
                                            </div>
                                        </form>
                                    </div>
                                @endif
                            </div>
                        @endif

                        @if($facts)
                            <div class="row g-2 mb-3" id="clearanceFacts">
                                <div class="col-6 col-md-3">
                                    <div class="exit-tile {{ $owed->isNotEmpty() ? 'attention' : '' }}">
                                        <div class="t-label">Still owed to the company</div>
                                        <div class="t-value">{{ $owed->isNotEmpty() ? $kes($owed->sum('balance')) : 'Nothing' }}</div>
                                        <div class="t-sub">
                                            @forelse($owed as $deduction)<div>{{ $deduction['what'] }}: {{ $kes($deduction['balance']) }}</div>@empty No loan or advance running @endforelse
                                        </div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="exit-tile {{ $helb->isNotEmpty() ? 'attention' : '' }}">
                                        <div class="t-label">HELB loan</div>
                                        <div class="t-value">{{ $helb->isNotEmpty() ? $kes($helb->sum('balance')) : 'None' }}</div>
                                        <div class="t-sub">{{ $helb->isNotEmpty() ? 'Tell HELB they have left' : 'Nothing to report' }}</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="exit-tile {{ $advances->isNotEmpty() ? 'attention' : '' }}">
                                        <div class="t-label">Advance requests waiting</div>
                                        <div class="t-value">{{ $advances->isNotEmpty() ? $advances->count() . ' (' . $kes($advances->sum('amount')) . ')' : 'None' }}</div>
                                        <div class="t-sub">{{ $advances->isNotEmpty() ? 'Cancelled when the exit is completed' : 'Nothing to cancel' }}</div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="exit-tile {{ $leave && $leave['left'] < 0 ? 'attention' : '' }}">
                                        <div class="t-label">Annual leave left</div>
                                        @if($leave)
                                            <div class="t-value">{{ $leave['left'] < 0 ? '-' . $days(abs($leave['left'])) : $days($leave['left']) }} {{ abs($leave['left']) == 1 ? 'day' : 'days' }}</div>
                                            <div class="t-sub">Earned {{ $days($leave['earned']) }} of {{ $days($leave['allowed']) }} in {{ $leave['year'] }}, taken {{ $days($leave['taken']) }}</div>
                                        @else
                                            <div class="t-value">-</div>
                                            <div class="t-sub">{{ $last ? 'Leave is not set up' : 'Needs the last working day' }}</div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @if($owed->isNotEmpty())<p class="small text-muted mb-3">Payroll stops taking these once they leave: recover what is left in the final dues.</p>@endif
                        @endif

                        @if($exit->assets_status || $exit->handover_status || !$change)
                            <div class="row g-2 small {{ $clearanceFormOpen ? 'd-none' : '' }}" id="clearanceSummary">
                                <div class="col-md-6"><span class="text-muted">Company assets:</span> <strong class="{{ $exit->assets_status === 'not_returned' ? 'text-danger' : '' }}">{{ $exit->assets_status ? (EmployeeTermination::ASSETS[$exit->assets_status] ?? $exit->assets_status) : 'Not recorded' }}</strong>{{ $exit->assets_notes ? ' (' . $exit->assets_notes . ')' : '' }}</div>
                                <div class="col-md-6"><span class="text-muted">Handover:</span> <strong class="{{ $exit->handover_status === 'not_done' ? 'text-danger' : '' }}">{{ $exit->handover_status ? (EmployeeTermination::HANDOVER[$exit->handover_status] ?? $exit->handover_status) : 'Not recorded' }}</strong>{{ $exit->handoverStaff ? ' to ' . $exit->handoverStaff->full_names : '' }}{{ $exit->handover_notes ? ' (' . $exit->handover_notes . ')' : '' }}</div>
                            </div>
                        @endif

                        @if($change)
                            <div class="collapse {{ $clearanceFormOpen ? 'show' : '' }}" id="clearanceFormWrap">
                                <form method="POST" action="{{ route('employee.termination.clearance', $exit->id) }}" id="clearanceForm" class="{{ $clearanceFormOpen ? '' : 'mt-3' }}">
                                    @csrf
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <div class="exit-question">
                                                <div class="q">Were company assets returned?</div>
                                                <div class="small text-muted mb-2">Laptop, phone, ID card, keys.</div>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <input type="radio" class="btn-check" name="assets_status" id="assets_returned" value="returned" autocomplete="off" @checked($assets === 'returned')>
                                                    <label class="btn btn-outline-success btn-sm" for="assets_returned">Returned</label>
                                                    <input type="radio" class="btn-check" name="assets_status" id="assets_none" value="none" autocomplete="off" @checked($assets === 'none')>
                                                    <label class="btn btn-outline-secondary btn-sm" for="assets_none">Nothing to return</label>
                                                    @if($noticeOver || $assets === 'not_returned')
                                                        <input type="radio" class="btn-check" name="assets_status" id="assets_not_returned" value="not_returned" autocomplete="off" @checked($assets === 'not_returned')>
                                                        <label class="btn btn-outline-danger btn-sm" for="assets_not_returned">Not returned</label>
                                                    @endif
                                                </div>
                                                @if($notice && !$noticeOver && $assets !== 'not_returned')<div class="small text-muted mt-1" id="assetsNoticeHint">"Not returned" can be recorded after the days to clear end{{ $notice['due'] ? ' on ' . $notice['due']->format('d M Y') : ', once the notice has been given' }}.</div>@endif
                                                @if($fieldError('assets_status'))<div class="text-danger small mt-1">{{ $fieldError('assets_status') }}</div>@endif
                                                <input type="text" class="form-control form-control-sm mt-2" name="assets_notes" maxlength="2000" value="{{ old('assets_notes', $exit->assets_notes) }}" placeholder="Note, for example what is still out (optional)">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="exit-question">
                                                <div class="q">Was their work handed over?</div>
                                                <div class="small text-muted mb-2">Files, clients, passwords, open tasks.</div>
                                                <div class="d-flex flex-wrap gap-2">
                                                    <input type="radio" class="btn-check" name="handover_status" id="handover_done" value="done" autocomplete="off" @checked($handover === 'done')>
                                                    <label class="btn btn-outline-success btn-sm" for="handover_done">Handed over</label>
                                                    <input type="radio" class="btn-check" name="handover_status" id="handover_not_needed" value="not_needed" autocomplete="off" @checked($handover === 'not_needed')>
                                                    <label class="btn btn-outline-secondary btn-sm" for="handover_not_needed">Not needed</label>
                                                    @if($noticeOver || $handover === 'not_done')
                                                        <input type="radio" class="btn-check" name="handover_status" id="handover_not_done" value="not_done" autocomplete="off" @checked($handover === 'not_done')>
                                                        <label class="btn btn-outline-danger btn-sm" for="handover_not_done">Not done</label>
                                                    @endif
                                                </div>
                                                @if($notice && !$noticeOver && $handover !== 'not_done')<div class="small text-muted mt-1" id="handoverNoticeHint">"Not done" can be recorded after the days to clear end{{ $notice['due'] ? ' on ' . $notice['due']->format('d M Y') : ', once the notice has been given' }}.</div>@endif
                                                @if($fieldError('handover_status'))<div class="text-danger small mt-1">{{ $fieldError('handover_status') }}</div>@endif
                                                <div class="mt-2" id="handoverTo" @if($handover !== 'done') style="display:none" @endif>
                                                    <select class="form-select form-select-sm" name="handover_staff_id" id="handover_staff_id">
                                                        <option value="">Handed over to (optional)</option>
                                                        @foreach($handoverOptions as $person)
                                                            <option value="{{ $person->id }}" @selected((int) old('handover_staff_id', $exit->handover_staff_id) === (int) $person->id)>{{ $person->full_names }}</option>
                                                        @endforeach
                                                    </select>
                                                    @if($fieldError('handover_staff_id'))<div class="text-danger small mt-1">{{ $fieldError('handover_staff_id') }}</div>@endif
                                                </div>
                                                <input type="text" class="form-control form-control-sm mt-2" name="handover_notes" maxlength="2000" value="{{ old('handover_notes', $exit->handover_notes) }}" placeholder="Note on the handover (optional)">
                                            </div>
                                        </div>
                                    </div>
                                    <button type="submit" class="btn btn-primary btn-sm mt-3">Save the clearance</button>
                                </form>
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Exit interview --}}
                <div class="card mb-3" id="interviewCard">
                    <div class="card-header bg-light py-2 d-flex align-items-center">
                        <h6 class="exit-card-title"><span class="material-symbols-outlined {{ $interview || $skipped ? 'text-success' : 'text-muted' }}">{{ $interview || $skipped ? 'check_circle' : 'forum' }}</span> Exit interview</h6>
                        @if($change && !$interviewFormOpen)
                            <a class="btn btn-sm btn-outline-secondary ms-auto" data-bs-toggle="collapse" href="#interviewFormWrap">{{ $interview ? 'Change' : 'Record it instead' }}</a>
                        @endif
                    </div>
                    <div class="card-body">
                        @if($interview)
                            <div id="interviewSummary" class="small">
                                <div class="text-muted mb-1">Recorded {{ $interview->conducted_at?->format('d M Y') }}{{ $interview->conductedBy ? ' by ' . $interview->conductedBy->name : '' }}</div>
                                @if($interview->reason_confirmation)<div class="mb-1" style="white-space:pre-line;"><span class="text-muted">Why they are leaving:</span> {{ $interview->reason_confirmation }}</div>@endif
                                @if($interview->feedback)<div class="mb-1" style="white-space:pre-line;"><span class="text-muted">Feedback:</span> {{ $interview->feedback }}</div>@endif
                                <div><span class="text-muted">Would recommend the company:</span> {{ $interview->would_recommend_rating ? $interview->would_recommend_rating . ' out of 5' : 'Not asked' }}</div>
                            </div>
                        @elseif($skipped)
                            <p class="small mb-0" id="interviewSkipped"><span class="text-muted">Skipped on {{ $exit->interview_skipped_at->format('d M Y') }}:</span> {{ $exit->interview_skipped_reason }}</p>
                        @elseif(!$change)
                            <p class="text-muted small mb-0">Not recorded.</p>
                        @endif

                        @if($change)
                            <div class="collapse {{ $interviewFormOpen ? 'show' : '' }}" id="interviewFormWrap">
                                <form method="POST" action="{{ route('employee.termination.interview', $exit->id) }}" id="interviewForm" class="{{ $interviewFormOpen ? '' : 'mt-3' }}">
                                    @csrf
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold">Why they are leaving, in their words</label>
                                            <textarea class="form-control form-control-sm" name="reason_confirmation" rows="3">{{ old('reason_confirmation', $interview?->reason_confirmation) }}</textarea>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold">Feedback on the job, the team and the company</label>
                                            <textarea class="form-control form-control-sm @if($fieldError('feedback')) is-invalid @endif" name="feedback" rows="3">{{ old('feedback', $interview?->feedback) }}</textarea>
                                            @if($fieldError('feedback'))<div class="invalid-feedback d-block">{{ $fieldError('feedback') }}</div>@endif
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label small fw-semibold d-block">Would they recommend the company as a place to work?</label>
                                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                                @php $rating = (int) old('would_recommend_rating', $interview?->would_recommend_rating); @endphp
                                                <span class="small text-muted me-1">Not at all</span>
                                                @for($i = 1; $i <= 5; $i++)
                                                    <input type="radio" class="btn-check" name="would_recommend_rating" id="rating{{ $i }}" value="{{ $i }}" autocomplete="off" @checked($rating === $i)>
                                                    <label class="btn btn-outline-primary btn-sm" style="min-width:36px;" for="rating{{ $i }}">{{ $i }}</label>
                                                @endfor
                                                <span class="small text-muted ms-1">Very likely</span>
                                            </div>
                                        </div>
                                    </div>
                                    <button type="submit" class="btn btn-primary btn-sm mt-3">Save the interview</button>
                                </form>
                                @if(!$interview && !$skipped)
                                    <div class="mt-3 pt-2 border-top">
                                        <a class="small text-muted" data-bs-toggle="collapse" href="#skipFormWrap">The interview will not happen</a>
                                        <div class="collapse @if($pane === 'skip') show @endif" id="skipFormWrap">
                                            <form method="POST" action="{{ route('employee.termination.interview.skip', $exit->id) }}" id="skipForm" class="mt-2 d-flex flex-wrap gap-2 align-items-start">
                                                @csrf
                                                <div class="flex-grow-1">
                                                    <input type="text" class="form-control form-control-sm @if($fieldError('skip_reason')) is-invalid @endif" name="skip_reason" value="{{ old('skip_reason') }}" placeholder="Why, for example: declined, passed away, absconded">
                                                    @if($fieldError('skip_reason'))<div class="invalid-feedback d-block">{{ $fieldError('skip_reason') }}</div>@endif
                                                </div>
                                                <button type="submit" class="btn btn-outline-secondary btn-sm">Skip the interview</button>
                                            </form>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                {{-- Final dues: worked out by the system, approved by the accountant, on the Final Dues page --}}
                @unless($past)
                    @php
                        $duesCheck = $checks['final_dues'] ?? null;
                        $net = $dues ? (float) $dues->net_amount : 0.0;
                    @endphp
                    <div class="card mb-3" id="finalDuesCard">
                        <div class="card-header bg-light py-2 d-flex align-items-center">
                            <h6 class="exit-card-title"><span class="material-symbols-outlined {{ $dues && $dues->isCleared() ? 'text-success' : 'text-muted' }}">{{ $dues && $dues->isCleared() ? 'check_circle' : 'payments' }}</span> Final dues</h6>
                            @if($dues)<span class="badge bg-{{ $dues->status_colour }} ms-2" id="duesStatusBadge">{{ $dues->status_label }}</span>@endif
                            @if($dues && $canReadDues)
                                <a href="{{ route('final-dues.show', $dues->token) }}" class="btn btn-sm btn-outline-primary ms-auto" id="openFinalDues">Open the final dues</a>
                            @endif
                        </div>
                        <div class="card-body py-2">
                            @if($dues)
                                <div class="row g-2 mb-2">
                                    <div class="col-6 col-md-4"><div class="exit-tile"><div class="t-label">Owed to them</div><div class="fw-semibold">{{ $kes($dues->total_earnings) }}</div></div></div>
                                    <div class="col-6 col-md-4"><div class="exit-tile"><div class="t-label">Owed by them</div><div class="fw-semibold">{{ $kes($dues->total_deductions) }}</div></div></div>
                                    <div class="col-12 col-md-4"><div class="exit-tile"><div class="t-label">{{ $net < 0 ? 'They owe the company' : 'Payable to them' }}</div><div class="fw-bold {{ $net < 0 ? 'text-danger' : 'text-success' }}">{{ $kes(abs($net)) }}</div></div></div>
                                </div>
                                @if($duesCheck && !$duesCheck['ok'])<p class="small text-muted mb-0">{{ $duesCheck['detail'] }}</p>@elseif($duesCheck)<p class="small text-muted mb-0">{{ $duesCheck['detail'] }}</p>@endif
                            @elseif($open)
                                <p class="small text-muted mb-2">Not prepared yet. The system works out what is owed to them and what they owe (leave, notice, severance, loans), HR checks it, and the accountant approves it. Salary for the last month is paid by payroll, not here.</p>
                                @if($change && $last)
                                    <form method="POST" action="{{ route('final-dues.prepare', $exit->id) }}" id="prepareDuesForm">
                                        @csrf
                                        <button type="submit" class="btn btn-primary btn-sm" id="prepareDues">Prepare the final dues</button>
                                    </form>
                                @elseif($change)
                                    <p class="small text-warning mb-0">Enter the last working day first (Change the details).</p>
                                @endif
                                @if($errors->has('dues'))<div class="text-danger small mt-2">{{ $errors->first('dues') }}</div>@endif
                            @else
                                <p class="small text-muted mb-0">No final dues were prepared for this exit.</p>
                            @endif
                            @if($exit->finalDues)
                                <p class="small text-muted mt-2 mb-0" id="legacyDues">Entered by hand before the final dues were worked out by the system: total {{ $kes($exit->finalDues->total_amount) }}{{ $exit->finalDues->notes ? ' (' . $exit->finalDues->notes . ')' : '' }}.</p>
                            @endif
                            @if($exit->elements->isNotEmpty())
                                <p class="small mb-0 mt-1"><span class="text-muted">Severance items entered before:</span>
                                    @foreach($exit->elements as $element){{ $element->element->element_name ?? 'Item' }} {{ $kes($element->amount) }}@if(!$loop->last), @endif @endforeach
                                </p>
                            @endif
                        </div>
                    </div>
                @endunless
            </div>

            <div class="col-lg-4">
                <div class="exit-side">
                    {{-- Complete, cancel or reopen --}}
                    <div class="card mb-3" id="completeCard">
                        <div class="card-header bg-light py-2">
                            <h6 class="exit-card-title"><span class="material-symbols-outlined">{{ $completed ? 'verified' : ($exit->isCancelled() ? 'block' : 'flag') }}</span>
                                {{ $completed ? 'Completed' : ($exit->isCancelled() ? 'Cancelled' : 'Complete the exit') }}</h6>
                        </div>
                        <div class="card-body">
                            @if($open)
                                <ul class="list-unstyled exit-checks mb-2" id="completeChecks">
                                    @foreach($checks as $key => $check)
                                        @php [$icon, $colour] = $checkIcon($key, $check['ok']); @endphp
                                        <li data-check="{{ $key }}" data-ok="{{ $check['ok'] ? 'yes' : 'no' }}">
                                            <span class="material-symbols-outlined {{ $colour }}">{{ $icon }}</span>
                                            <div>
                                                <div class="fw-semibold small">{{ $check['label'] }}</div>
                                                <div class="small text-muted">{{ $check['detail'] }}</div>
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>

                                @if($canUpdate)
                                    <form method="POST" action="{{ route('employee.termination.complete', $exit->id) }}" id="completeForm" class="border-top pt-3">
                                        @csrf
                                        @if($state['can_complete'])
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" name="confirmed" value="1" id="completeConfirmed">
                                                <label class="form-check-label small" for="completeConfirmed">I confirm {{ $name }} has left.</label>
                                            </div>
                                        @endif
                                        @if($fieldError('complete'))<div class="text-danger small mb-2">{{ $fieldError('complete') }}</div>@endif
                                        <button type="submit" class="btn btn-success w-100" id="completeButton" @disabled(true)>Complete the exit</button>
                                        @unless($state['can_complete'])<div class="small text-muted mt-1 text-center">Possible once every item above is ticked.</div>@endunless
                                    </form>
                                @endif

                                <details class="exit-more mt-3">
                                    <summary>What does completing do?</summary>
                                    <ul class="small">
                                        <li>Marks {{ $name }} as <strong>Terminated</strong>, with {{ $last?->format('d M Y') ?? 'the last working day' }} as the exit date (Risk and Compliance uses it).</li>
                                        <li>Keeps the contract ending on the last working day.</li>
                                        <li>Switches off their login{{ $exit->login_blocked_at ? ' (already off)' : '' }}.</li>
                                        <li>Cancels any salary advance request still waiting.</li>
                                        <li>Makes the Certificate of Service available, and tells HR and the accountant.</li>
                                        <li>If that month's payroll is later reversed and run again, they will not be in it: payroll pays only staff who are still employed.</li>
                                    </ul>
                                </details>

                                @if($canUpdate)
                                    <div class="mt-3 pt-2 border-top">
                                        <a class="small text-danger" data-bs-toggle="collapse" href="#cancelFormWrap">Cancel the exit</a>
                                        <div class="collapse @if($pane === 'cancel') show @endif" id="cancelFormWrap">
                                            <form method="POST" action="{{ route('employee.termination.cancel', $exit->id) }}" id="cancelForm" class="mt-2">
                                                @csrf
                                                <p class="small text-muted mb-1">For a withdrawn resignation, or an exit started by mistake. The contract end date and the login go back to how they were.</p>
                                                <textarea class="form-control form-control-sm @if($fieldError('cancel_reason')) is-invalid @endif" name="cancel_reason" rows="2" placeholder="Why the exit is cancelled">{{ old('cancel_reason') }}</textarea>
                                                @if($fieldError('cancel_reason'))<div class="invalid-feedback d-block">{{ $fieldError('cancel_reason') }}</div>@endif
                                                <button type="submit" class="btn btn-outline-danger btn-sm mt-2">Cancel the exit</button>
                                            </form>
                                        </div>
                                    </div>
                                @endif
                            @elseif($completed)
                                <p class="small mb-2">Completed on {{ $exit->completed_at?->format('d M Y, H:i') ?? 'an unknown date' }}{{ $exit->completer ? ' by ' . $exit->completer->name : '' }}.</p>
                                <a href="{{ route('employee.termination.certificate', $exit->id) }}" target="_blank" class="btn btn-outline-dark btn-sm w-100 mb-2">Download the Certificate of Service</a>
                                @if($canUpdate && $past)
                                    <a class="small text-danger" data-bs-toggle="collapse" href="#removeFormWrap">Remove this record</a>
                                    <div class="collapse @if($pane === 'remove') show @endif" id="removeFormWrap">
                                        <form method="POST" action="{{ route('employee.termination.remove', $exit->id) }}" id="removeForm" class="mt-2">
                                            @csrf
                                            <p class="small text-muted mb-1">If it was recorded wrongly. The exit date comes off their staff record (they stay Terminated) so it can be recorded again. Their login stays off.</p>
                                            <textarea class="form-control form-control-sm @if($fieldError('remove_reason')) is-invalid @endif" name="remove_reason" rows="2" placeholder="What was wrong">{{ old('remove_reason') }}</textarea>
                                            @if($fieldError('remove_reason'))<div class="invalid-feedback d-block">{{ $fieldError('remove_reason') }}</div>@endif
                                            <button type="submit" class="btn btn-outline-danger btn-sm mt-2">Remove the record</button>
                                        </form>
                                    </div>
                                @elseif($canUpdate)
                                    <a class="small" data-bs-toggle="collapse" href="#reopenFormWrap">Reopen to correct it</a>
                                    <div class="collapse @if($pane === 'reopen') show @endif" id="reopenFormWrap">
                                        <form method="POST" action="{{ route('employee.termination.reopen', $exit->id) }}" id="reopenForm" class="mt-2">
                                            @csrf
                                            <p class="small text-muted mb-1">Their staff record goes back to how it was (not Terminated, no exit date) until the exit is completed again. Their login stays off.</p>
                                            <textarea class="form-control form-control-sm @if($fieldError('reopen_reason')) is-invalid @endif" name="reopen_reason" rows="2" placeholder="What needs correcting">{{ old('reopen_reason') }}</textarea>
                                            @if($fieldError('reopen_reason'))<div class="invalid-feedback d-block">{{ $fieldError('reopen_reason') }}</div>@endif
                                            <button type="submit" class="btn btn-outline-warning btn-sm mt-2">Reopen the exit</button>
                                        </form>
                                    </div>
                                @endif
                            @else
                                <p class="small mb-0">{{ $exit->cancel_reason }}</p>
                            @endif
                        </div>
                    </div>

                    {{-- History --}}
                    <div class="card mb-3" id="historyCard">
                        <div class="card-header bg-light py-2"><h6 class="exit-card-title"><span class="material-symbols-outlined">history</span> History</h6></div>
                        <div class="card-body" style="max-height:420px;overflow-y:auto;">
                            @if($exit->events->isNotEmpty())
                                <ul class="exit-timeline">
                                    @foreach($exit->events as $event)
                                        <li>
                                            <div class="small text-muted">{{ $event->created_at?->format('d M Y, H:i') }} &middot; {{ $event->user?->name ?? 'The system' }}</div>
                                            <div class="small">{{ $event->summary }}</div>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="small text-muted mb-0">Nothing recorded yet. Exits recorded before the exit process have no history.</p>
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
    if ($('#handover_staff_id').length) {
        $('#handover_staff_id').select2({ placeholder: 'Handed over to (optional)', allowClear: true, width: '100%' });
    }
    // Who it was handed over to only matters when it was handed over
    $('input[name="handover_status"]').on('change', function () {
        $('#handoverTo').toggle($('#handover_done').is(':checked'));
    });
    // The summary gives way to the form while the form is open
    $('#clearanceFormWrap').on('show.bs.collapse', function () { $('#clearanceSummary').addClass('d-none'); })
        .on('hide.bs.collapse', function () { $('#clearanceSummary').removeClass('d-none'); });

    // Complete only after the box is ticked
    $('#completeConfirmed').on('change', function () {
        $('#completeButton').prop('disabled', !this.checked);
    });

});
</script>
@endsection
