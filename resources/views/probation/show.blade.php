@extends('layouts.main')
@section('content')
@php
    use App\Services\ProbationReviews as Probation;
    $outcome = $review?->outcome;
    $isOpen = !$outcome;
    $decidable = $isOpen && $state['meeting_at'] !== null && in_array($state['stage'], [Probation::STAGE_MEETING_HELD, Probation::STAGE_OVERDUE], true);
    $profileUrl = route('staff.show', \Illuminate\Support\Facades\Crypt::encrypt($staff->id));
    $months = (int) $contract->probation_months;
    $room = max(0, $maxTotal - $months);
    $allowed = min($maxStep, $room);
    $pane = old('pane', $errors->hasAny(['months', 'agreement']) ? 'extend' : ($errors->hasAny(['reasons', 'notice_date', 'response', 'letter']) ? 'terminate' : 'confirm'));
    $chosen = collect(old('attendees', $review?->meeting_attendees ? array_column($review->meeting_attendees, 'staff_id') : $defaultAttendees))->map(fn ($id) => (int) $id)->all();
    $fieldError = fn ($field) => $errors->first($field);
    $fileNote = 'A PDF or an image (PNG or JPG), up to 5 MB.';
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row mb-3">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Probation review: {{ $staff->full_names }}
                                <span class="badge bg-{{ $state['colour'] }} ms-2">{{ $state['label'] }}</span>
                            </h5>
                            <small class="text-muted">{{ $staff->staff_number }} &middot; {{ $contract->position?->position_name ?? 'No position' }}</small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2">
                            <a href="{{ route('probation.index') }}" class="btn btn-light btn-sm">Back to probation reviews</a>
                            <a href="{{ $profileUrl }}" class="btn btn-outline-secondary btn-sm">Open the staff profile</a>
                            @if($outcome === 'confirmed')
                                <a href="{{ route('probation.letter', $encryptedId) }}" class="btn btn-outline-primary btn-sm">Download the confirmation letter</a>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        @if($errors->any())
                            <div class="alert alert-danger py-2">Nothing was saved. Please fix what is marked below.</div>
                        @endif
                        @if($state['overdue'] && $isOpen)
                            <div class="alert alert-danger py-2"><strong>Probation ended on {{ $state['end']->format('d M Y') }} and no decision has been recorded.</strong> Record the outcome as soon as the review meeting has been held. HR is reminded every {{ config('probation.repeat_days') }} days until then.</div>
                        @elseif($state['stage'] === Probation::STAGE_NEEDS_MEETING)
                            <div class="alert alert-warning py-2"><strong>Schedule the review meeting.</strong> Probation ends on {{ $state['end']->format('d M Y') }}. The reminders continue until a meeting date is entered.</div>
                        @endif

                        <div class="row g-2">
                            @foreach([
                                ['Contract started', $contract->date_start?->format('d M Y') ?? '-'],
                                ['Probation period', $months ? $months . ($months === 1 ? ' month' : ' months') : '-'],
                                ['Probation ends', $state['end']?->format('d M Y') ?? '-'],
                                [$state['days_left'] !== null && $state['days_left'] < 0 ? 'Days over' : 'Days left', $state['days_left'] === null ? '-' : abs($state['days_left'])],
                                ['Line manager', $manager?->full_names ?? 'None, so HR handles it'],
                                ['Review meeting', $state['meeting_at']?->format('d M Y, H:i') ?? 'Not scheduled'],
                            ] as [$label, $value])
                                <div class="col-6 col-md-4 col-xl-2">
                                    <div class="border rounded p-2 h-100" style="background:#fff;color:#24352c;">
                                        <div class="small text-muted text-uppercase">{{ $label }}</div>
                                        <div class="fw-semibold">{{ $value }}</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @if($review?->meeting_at && $review->meeting_venue)
                            <p class="small text-muted mt-2 mb-0">Venue: {{ $review->meeting_venue }}@if($review->meeting_attendees) &middot; Attendees: {{ implode(', ', array_column($review->meeting_attendees, 'name')) }}@endif</p>
                        @elseif($review?->meeting_attendees)
                            <p class="small text-muted mt-2 mb-0">Attendees: {{ implode(', ', array_column($review->meeting_attendees, 'name')) }}</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @if($outcome === 'confirmed')
            <div class="row mb-3"><div class="col-sm-12">
                <div class="card"><div class="card-body">
                    <h6 class="mb-2"><span class="badge bg-success">Confirmed</span> on {{ $review->outcome_at?->format('d M Y') }} by {{ $review->decider?->name ?? 'unknown' }}</h6>
                    <p class="mb-0" style="white-space:pre-line;">{{ $review->outcome_comments }}</p>
                </div></div>
            </div></div>
        @elseif($outcome === 'terminated')
            <div class="row mb-3"><div class="col-sm-12">
                <div class="card"><div class="card-body">
                    <h6 class="mb-2"><span class="badge bg-dark">Termination recorded</span> on {{ $review->outcome_at?->format('d M Y') }} by {{ $review->decider?->name ?? 'unknown' }}</h6>
                    <p class="mb-1"><strong>Notice given:</strong> {{ $review->termination_notice_date?->format('d M Y') }}</p>
                    <p class="mb-1" style="white-space:pre-line;"><strong>Reasons:</strong> {{ $review->termination_reasons }}</p>
                    @if($review->termination_response)<p class="mb-1" style="white-space:pre-line;"><strong>Employee's response:</strong> {{ $review->termination_response }}</p>@endif
                    <div class="alert alert-warning py-2 mt-2 mb-2">Employment has not ended yet. Complete it in the Employee Termination module.</div>
                    @if($canChange)
                        <a href="{{ route('employee.termination.create', ['staff' => $staff->id, 'contract' => $contract->id]) }}" class="btn btn-primary btn-sm">Continue in Employee Termination</a>
                    @endif
                </div></div>
            </div></div>
        @endif

        @if($isOpen && $canChange)
            <div class="row mb-3">
                <div class="col-lg-5 mb-3 mb-lg-0">
                    <div class="card h-100">
                        <div class="card-header card-no-border"><h5 class="mb-0">{{ $review?->meeting_at ? 'Move the review meeting' : 'Schedule the review meeting' }}</h5>
                            <small class="text-muted">Entering the date stops the reminders. Each attendee with a login is told in the bell.</small></div>
                        <div class="card-body">
                            <form method="POST" action="{{ route('probation.meeting', $encryptedId) }}">
                                @csrf
                                <div class="row g-2">
                                    <div class="col-7">
                                        <label class="form-label" for="meeting_date">Date</label>
                                        <input type="date" class="form-control @if($fieldError('meeting_date') || $fieldError('meeting_at')) is-invalid @endif" id="meeting_date" name="meeting_date" value="{{ old('meeting_date', $review?->meeting_at?->format('Y-m-d') ?? $today->format('Y-m-d')) }}" required>
                                    </div>
                                    <div class="col-5">
                                        <label class="form-label" for="meeting_time">Time</label>
                                        <input type="time" class="form-control @if($fieldError('meeting_time')) is-invalid @endif" id="meeting_time" name="meeting_time" value="{{ old('meeting_time', $review?->meeting_at?->format('H:i') ?? '09:00') }}" required>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="venue">Venue <span class="text-muted small">- optional</span></label>
                                        <input type="text" class="form-control" id="venue" name="venue" maxlength="255" value="{{ old('venue', $review?->meeting_venue) }}">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="probationAttendees">Attendees</label>
                                        <select class="form-select" id="probationAttendees" name="attendees[]" multiple>
                                            @foreach($attendeeChoices as $choice)
                                                <option value="{{ $choice->id }}" @selected(in_array((int) $choice->id, $chosen, true))>{{ $choice->full_names }} ({{ $choice->staff_number }})</option>
                                            @endforeach
                                        </select>
                                        <small class="text-muted">The employee and the line manager are chosen for you. Add anyone else who attends.</small>
                                    </div>
                                </div>
                                @foreach(['meeting_date', 'meeting_time', 'meeting_at', 'attendees'] as $field)
                                    @if($fieldError($field))<div class="text-danger small mt-2">{{ $fieldError($field) }}</div>@endif
                                @endforeach
                                <div class="d-flex justify-content-end mt-3">
                                    <button type="submit" class="btn btn-primary">{{ $review?->meeting_at ? 'Move the meeting' : 'Set the meeting' }}</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7">
                    <div class="card h-100">
                        <div class="card-header card-no-border"><h5 class="mb-0">Record the decision</h5>
                            <small class="text-muted">Recorded after the review meeting. Every decision needs your comments and the signed evaluation form.</small></div>
                        <div class="card-body">
                            @if(!$decidable)
                                <div class="alert alert-secondary py-2 mb-0">
                                    @if($state['meeting_at'] === null)
                                        Enter the review meeting date first. The decision is recorded after the meeting.
                                    @else
                                        The review meeting is on {{ $state['meeting_at']->format('d M Y') }}. Record the decision on or after that day.
                                    @endif
                                </div>
                            @else
                                <ul class="nav nav-pills mb-3" role="tablist">
                                    @foreach(['confirm' => 'Confirm', 'extend' => 'Extend', 'terminate' => 'Terminate'] as $key => $label)
                                        <li class="nav-item" role="presentation">
                                            <button class="nav-link {{ $pane === $key ? 'active' : '' }}" id="tab-{{ $key }}" data-bs-toggle="tab" data-bs-target="#pane-{{ $key }}" type="button" role="tab">{{ $label }}</button>
                                        </li>
                                    @endforeach
                                </ul>
                                <div class="tab-content">
                                    <div class="tab-pane fade {{ $pane === 'confirm' ? 'show active' : '' }}" id="pane-confirm" role="tabpanel">
                                        <form method="POST" action="{{ route('probation.confirm', $encryptedId) }}" enctype="multipart/form-data" onsubmit="return confirm({{ \Illuminate\Support\Js::from('Confirm probation for ' . $staff->full_names . '?') }})">
                                            @csrf
                                            <input type="hidden" name="pane" value="confirm">
                                            <p class="small text-muted">The employee becomes a confirmed employee, and you can download the confirmation letter.</p>
                                            <label class="form-label" for="confirm_comments">Comments</label>
                                            <textarea class="form-control @if($fieldError('comments')) is-invalid @endif" id="confirm_comments" name="comments" rows="3" required>{{ $pane === 'confirm' ? old('comments') : '' }}</textarea>
                                            <label class="form-label mt-2" for="confirm_evaluation">Signed evaluation form</label>
                                            <input type="file" class="form-control @if($fieldError('evaluation')) is-invalid @endif" id="confirm_evaluation" name="evaluation" accept=".pdf,.png,.jpg,.jpeg" required>
                                            <small class="text-muted">{{ $fileNote }}</small>
                                            @if($pane === 'confirm')
                                                @foreach(['comments', 'evaluation'] as $field)@if($fieldError($field))<div class="text-danger small mt-1">{{ $fieldError($field) }}</div>@endif @endforeach
                                            @endif
                                            <div class="d-flex justify-content-end mt-3"><button type="submit" class="btn btn-success">Confirm probation</button></div>
                                        </form>
                                    </div>

                                    <div class="tab-pane fade {{ $pane === 'extend' ? 'show active' : '' }}" id="pane-extend" role="tabpanel">
                                        @if($allowed < 1)
                                            <div class="alert alert-secondary py-2 mb-0">Probation is already {{ $months }} months, the longest it can be ({{ $maxTotal }} months in total). It cannot be extended.</div>
                                        @else
                                            <form method="POST" action="{{ route('probation.extend', $encryptedId) }}" enctype="multipart/form-data" onsubmit="return confirm('Extend probation? The reminders start again for the new end date.')">
                                                @csrf
                                                <input type="hidden" name="pane" value="extend">
                                                <p class="small text-muted">Probation is {{ $months }} months now. It can be extended only with the employee's signed agreement, by up to {{ $allowed }} more {{ $allowed === 1 ? 'month' : 'months' }} (never beyond {{ $maxTotal }} months in total).</p>
                                                <label class="form-label" for="extend_months">Extend by (months)</label>
                                                <input type="number" class="form-control @if($fieldError('months')) is-invalid @endif" id="extend_months" name="months" min="1" max="{{ $allowed }}" value="{{ $pane === 'extend' ? old('months') : '' }}" required style="max-width:10rem;">
                                                <label class="form-label mt-2" for="extend_comments">Comments</label>
                                                <textarea class="form-control @if($fieldError('comments')) is-invalid @endif" id="extend_comments" name="comments" rows="3" required>{{ $pane === 'extend' ? old('comments') : '' }}</textarea>
                                                <label class="form-label mt-2" for="extend_evaluation">Signed evaluation form</label>
                                                <input type="file" class="form-control @if($fieldError('evaluation')) is-invalid @endif" id="extend_evaluation" name="evaluation" accept=".pdf,.png,.jpg,.jpeg" required>
                                                <label class="form-label mt-2" for="extend_agreement">Employee's signed agreement to the extension</label>
                                                <input type="file" class="form-control @if($fieldError('agreement')) is-invalid @endif" id="extend_agreement" name="agreement" accept=".pdf,.png,.jpg,.jpeg" required>
                                                <small class="text-muted">{{ $fileNote }}</small>
                                                @if($pane === 'extend')
                                                    @foreach(['months', 'comments', 'evaluation', 'agreement'] as $field)@if($fieldError($field))<div class="text-danger small mt-1">{{ $fieldError($field) }}</div>@endif @endforeach
                                                @endif
                                                <div class="d-flex justify-content-end mt-3"><button type="submit" class="btn btn-warning">Extend probation</button></div>
                                            </form>
                                        @endif
                                    </div>

                                    <div class="tab-pane fade {{ $pane === 'terminate' ? 'show active' : '' }}" id="pane-terminate" role="tabpanel">
                                        <form method="POST" action="{{ route('probation.terminate', $encryptedId) }}" enctype="multipart/form-data" onsubmit="return confirm({{ \Illuminate\Support\Js::from('Record the termination of ' . $staff->full_names . '? Employment ends only when you complete it in Employee Termination.') }})">
                                            @csrf
                                            <input type="hidden" name="pane" value="terminate">
                                            <p class="small text-muted">During probation the employee must be given at least {{ $noticeDays }} days' written notice, or {{ $noticeDays }} days' pay instead. They should also be told the reasons and be given the chance to respond. This records the decision; you then complete it in Employee Termination.</p>
                                            <label class="form-label" for="terminate_reasons">Reasons</label>
                                            <textarea class="form-control @if($fieldError('reasons')) is-invalid @endif" id="terminate_reasons" name="reasons" rows="3" required>{{ $pane === 'terminate' ? old('reasons') : '' }}</textarea>
                                            <div class="row g-2 mt-0">
                                                <div class="col-md-6">
                                                    <label class="form-label mt-2" for="terminate_notice_date">Date notice was given</label>
                                                    <input type="date" class="form-control @if($fieldError('notice_date')) is-invalid @endif" id="terminate_notice_date" name="notice_date" max="{{ $today->format('Y-m-d') }}" value="{{ $pane === 'terminate' ? old('notice_date') : '' }}" required>
                                                </div>
                                            </div>
                                            <label class="form-label mt-2" for="terminate_response">Employee's response <span class="text-muted small">- optional</span></label>
                                            <textarea class="form-control" id="terminate_response" name="response" rows="2">{{ $pane === 'terminate' ? old('response') : '' }}</textarea>
                                            <label class="form-label mt-2" for="terminate_evaluation">Signed evaluation form</label>
                                            <input type="file" class="form-control @if($fieldError('evaluation')) is-invalid @endif" id="terminate_evaluation" name="evaluation" accept=".pdf,.png,.jpg,.jpeg" required>
                                            <label class="form-label mt-2" for="terminate_letter">Letter given to the employee</label>
                                            <input type="file" class="form-control @if($fieldError('letter')) is-invalid @endif" id="terminate_letter" name="letter" accept=".pdf,.png,.jpg,.jpeg" required>
                                            <small class="text-muted">{{ $fileNote }}</small>
                                            @if($pane === 'terminate')
                                                @foreach(['reasons', 'notice_date', 'response', 'evaluation', 'letter', 'comments'] as $field)@if($fieldError($field))<div class="text-danger small mt-1">{{ $fieldError($field) }}</div>@endif @endforeach
                                            @endif
                                            <div class="d-flex justify-content-end mt-3"><button type="submit" class="btn btn-danger">Record the termination</button></div>
                                        </form>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <div class="row">
            <div class="col-lg-5 mb-3 mb-lg-0">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">Documents</h5></div>
                    <div class="card-body">
                        @forelse($documents as $document)
                            <div class="d-flex align-items-center justify-content-between border-bottom py-2">
                                <div class="text-truncate me-2">
                                    <div class="fw-semibold small">{{ $document->title }}</div>
                                    <div class="text-muted small text-truncate" title="{{ $document->file_name }}">{{ $document->file_name }} &middot; {{ $document->created_at?->format('d M Y') }}</div>
                                </div>
                                @if($canOpenDocuments)
                                    <div class="d-flex gap-1 flex-shrink-0">
                                        <a href="{{ route('documents.view', $document->id) }}" target="_blank" class="btn btn-sm btn-outline-primary py-0">View</a>
                                        <a href="{{ route('documents.download', $document->id) }}" class="btn btn-sm btn-outline-success py-0">Download</a>
                                    </div>
                                @else
                                    <span class="text-muted small">HR only</span>
                                @endif
                            </div>
                        @empty
                            <p class="text-muted mb-0">Nothing is attached yet. The signed evaluation form, the extension agreement and the letter appear here once a decision is recorded.</p>
                        @endforelse
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card h-100">
                    <div class="card-header card-no-border"><h5 class="mb-0">History</h5></div>
                    <div class="card-body">
                        @forelse($events as $event)
                            <div class="border-start ps-3 pb-3" style="border-color:#c9d6e2 !important;">
                                <div class="small text-muted">{{ $event->created_at?->format('d M Y, H:i') }} &middot; {{ $event->user?->name ?? 'System' }}</div>
                                <div>{{ $event->summary }}</div>
                                @if(!empty($event->data['comments']))<div class="small text-muted" style="white-space:pre-line;">Comments: {{ $event->data['comments'] }}</div>@endif
                            </div>
                        @empty
                            <p class="text-muted mb-0">Nothing has happened yet. The reminders start {{ config('probation.reminder_lead_months') }} {{ config('probation.reminder_lead_months') == 1 ? 'month' : 'months' }} before probation ends{{ $state['starts_on'] ? ' (' . $state['starts_on']->format('d M Y') . ')' : '' }}.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    (function () {
        if (window.jQuery && jQuery.fn.select2) {
            jQuery('#probationAttendees').select2({ width: '100%', placeholder: 'Choose who attends' });
        }
    })();
</script>
@endsection
