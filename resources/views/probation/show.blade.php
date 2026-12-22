@extends('layouts.main')
@section('content')
@php
    use App\Services\ProbationReviews as Probation;
    $outcome = $review?->outcome;
    $isOpen = !$outcome;
    // The decision waits for HR to record that the meeting really took place (see the meeting step on the right)
    $held = $state['held_at'] !== null;
    // Started: the planned time has come, not just the day (a meeting at 15:40 is not due at 15:39)
    $started = $state['meeting_at'] !== null && $state['meeting_at']->lte(\Carbon\CarbonImmutable::now());
    $decidable = $isOpen && $held;
    $minutesDocument = $review?->meeting_minutes_document_id ? $documents->firstWhere('id', $review->meeting_minutes_document_id) : null;
    $profileUrl = route('staff.show', \Illuminate\Support\Facades\Crypt::encrypt($staff->id));
    $months = (int) $contract->probation_months;
    $room = max(0, $maxTotal - $months);
    $allowed = min($maxStep, $room);
    $pane = old('pane', $errors->hasAny(['months', 'agreement']) ? 'extend' : ($errors->hasAny(['reasons', 'notice_date', 'response', 'letter']) ? 'terminate' : 'confirm'));
    $invited = $review?->meeting_attendees ? array_column($review->meeting_attendees, 'staff_id') : $defaultAttendees;
    // The two forms that pick people share a field name, so what was typed in one is not copied into the other after an error
    $chosen = collect(old('pane') === 'held' ? $invited : old('attendees', $invited))->map(fn ($id) => (int) $id)->all();
    $heldChosen = collect(old('pane') === 'held' ? old('attendees', []) : $invited)->map(fn ($id) => (int) $id)->all();
    $heldDefault = $state['meeting_at'] !== null && $started ? $state['meeting_at'] : $today;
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
                        @elseif($state['stage'] === Probation::STAGE_MEETING_DUE)
                            <div class="alert alert-warning py-2" id="meetingDueNotice"><strong>The review meeting was due on {{ $state['meeting_at']->format('d M Y \a\t H:i') }}.</strong> Record that it was held, with who attended and the minutes, or that it did not take place. The decision stays locked until then.</div>
                        @endif

                        <div class="row g-2">
                            @foreach([
                                [$contract->date_start && $contract->date_start->copy()->startOfDay()->gt($today) ? 'Contract starts' : 'Contract started', $contract->date_start?->format('d M Y') ?? '-'],
                                ['Probation period', $months ? $months . ($months === 1 ? ' month' : ' months') : '-'],
                                ['Probation ends', $state['end']?->format('d M Y') ?? '-'],
                                [$state['days_left'] !== null && $state['days_left'] < 0 ? 'Days over' : 'Days left', $state['days_left'] === null ? '-' : abs($state['days_left'])],
                                ['Line manager', $manager?->full_names ?? 'None, so HR handles it'],
                                ['Review meeting', $held ? 'Held ' . $state['held_at']->format('d M Y, H:i') : ($state['meeting_at']?->format('d M Y, H:i') ?? 'Not scheduled')],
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
                            @if($held)
                                <p class="text-muted mb-0" id="meetingLockedNote">The meeting was held on {{ $state['held_at']->format('d M Y') }} and has been recorded, so its date can no longer be moved. Record the decision on the right.</p>
                            @else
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
                            @endif
                        </div>
                    </div>
                </div>

                <div class="col-lg-7">
                    <div class="card h-100">
                        <div class="card-header card-no-border"><h5 class="mb-0">Meeting and decision</h5>
                            <small class="text-muted">First record that the review meeting took place, then the decision. Every decision needs your comments and the signed evaluation form.</small></div>
                        <div class="card-body">
                            @if(!$decidable)
                                @if($state['meeting_at'] === null)
                                    <div class="alert alert-secondary py-2 mb-0">Enter the review meeting date first. The meeting is recorded, and then the decision made, after it.</div>
                                @elseif(!$started)
                                    <div class="alert alert-secondary py-2 mb-0" id="meetingNotYet">The review meeting is on {{ $state['meeting_at']->format('d M Y \a\t H:i') }}. Once it has taken place, record here that it was held: who attended, and the minutes. Then the decision unlocks.</div>
                                @else
                                    <div class="alert alert-warning py-2">The meeting was planned for {{ $state['meeting_at']->format('d M Y \a\t H:i') }}. Record what really happened. The decision stays locked until you do.</div>
                                    <form method="POST" action="{{ route('probation.meeting-held', $encryptedId) }}" enctype="multipart/form-data" id="meetingHeldForm">
                                        @csrf
                                        <input type="hidden" name="pane" value="held">
                                        <div class="row g-2">
                                            <div class="col-7">
                                                <label class="form-label" for="held_date">Date it took place</label>
                                                <input type="date" class="form-control @if($fieldError('held_date') || $fieldError('held_at')) is-invalid @endif" id="held_date" name="held_date" max="{{ $today->format('Y-m-d') }}" value="{{ old('held_date', $heldDefault->format('Y-m-d')) }}" required>
                                            </div>
                                            <div class="col-5">
                                                <label class="form-label" for="held_time">Time</label>
                                                <input type="time" class="form-control @if($fieldError('held_time')) is-invalid @endif" id="held_time" name="held_time" value="{{ old('held_time', $state['meeting_at']->format('H:i')) }}" required>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label" for="heldAttendees">Who attended</label>
                                                <select class="form-select @if($fieldError('attendees')) is-invalid @endif" id="heldAttendees" name="attendees[]" multiple required>
                                                    @foreach($attendeeChoices as $choice)
                                                        <option value="{{ $choice->id }}" @selected(in_array((int) $choice->id, $heldChosen, true))>{{ $choice->full_names }} ({{ $choice->staff_number }})</option>
                                                    @endforeach
                                                </select>
                                                <small class="text-muted">The people invited are listed. Take off anyone who did not come, and add anyone else who did. {{ $staff->full_names }} has to be there for the meeting to count.</small>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label" for="held_minutes">Minutes, or an attendance sheet signed by those who attended</label>
                                                <input type="file" class="form-control @if($fieldError('minutes')) is-invalid @endif" id="held_minutes" name="minutes" accept=".pdf,.png,.jpg,.jpeg" required>
                                                <small class="text-muted">{{ $fileNote }}</small>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label" for="held_notes">Notes <span class="text-muted small">- optional</span></label>
                                                <textarea class="form-control" id="held_notes" name="notes" rows="2" maxlength="2000">{{ old('pane') === 'held' ? old('notes') : '' }}</textarea>
                                            </div>
                                            <div class="col-12">
                                                <div class="form-check">
                                                    <input class="form-check-input @if($fieldError('confirmed')) is-invalid @endif" type="checkbox" id="held_confirmed" name="confirmed" value="1" required @checked(old('pane') === 'held' && old('confirmed'))>
                                                    <label class="form-check-label" for="held_confirmed">I confirm the review meeting took place with the people listed.</label>
                                                </div>
                                            </div>
                                        </div>
                                        @foreach(['held_date', 'held_time', 'held_at', 'attendees', 'minutes', 'confirmed', 'notes'] as $field)
                                            @if($fieldError($field))<div class="text-danger small mt-2">{{ $fieldError($field) }}</div>@endif
                                        @endforeach
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
                                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse" data-bs-target="#meetingNotHeldBox" id="meetingNotHeldToggle">The meeting did not take place</button>
                                            <button type="submit" class="btn btn-primary">Record the meeting as held</button>
                                        </div>
                                    </form>
                                    <div class="collapse mt-3 {{ $errors->has('reason') ? 'show' : '' }}" id="meetingNotHeldBox">
                                        <form method="POST" action="{{ route('probation.meeting-not-held', $encryptedId) }}" class="border rounded p-3" onsubmit="return confirm('Record that the meeting did not take place? The date is cleared and a new one has to be set.')">
                                            @csrf
                                            <label class="form-label" for="not_held_reason">Why did it not take place?</label>
                                            <textarea class="form-control @if($fieldError('reason')) is-invalid @endif" id="not_held_reason" name="reason" rows="2" minlength="5" maxlength="2000" required>{{ old('reason') }}</textarea>
                                            @if($fieldError('reason'))<div class="text-danger small mt-1">{{ $fieldError('reason') }}</div>@endif
                                            <small class="text-muted d-block mt-1">The date is cleared and you set a new one. The history keeps what was planned and why it did not happen.</small>
                                            <div class="d-flex justify-content-end mt-2"><button type="submit" class="btn btn-danger btn-sm">Record that it did not take place</button></div>
                                        </form>
                                    </div>
                                @endif
                            @else
                                <div class="alert alert-success py-2" id="meetingHeldSummary">
                                    <strong>Meeting held on {{ $state['held_at']->format('d M Y \a\t H:i') }}.</strong>
                                    Attended: {{ implode(', ', array_column((array) $review->meeting_held_attendees, 'name')) }}.
                                    Recorded by {{ $review->heldBy?->name ?? 'unknown' }} on {{ $review->meeting_held_recorded_at?->format('d M Y') }}.
                                    @if($minutesDocument && $canOpenDocuments)
                                        <a href="{{ route('documents.view', $minutesDocument->id) }}" target="_blank" class="alert-link">View the minutes</a>
                                    @endif
                                </div>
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
                            <p class="text-muted mb-0">Nothing is attached yet. The meeting minutes appear here once the meeting is recorded as held, and the signed evaluation form, the extension agreement and the letter once a decision is recorded.</p>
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
                                @if(!empty($event->data['reason']))<div class="small text-muted" style="white-space:pre-line;">Reason: {{ $event->data['reason'] }}</div>@endif
                                @if(!empty($event->data['notes']))<div class="small text-muted" style="white-space:pre-line;">Notes: {{ $event->data['notes'] }}</div>@endif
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
            jQuery('#heldAttendees').select2({ width: '100%', placeholder: 'Choose who attended' });
        }
    })();
</script>
@endsection
