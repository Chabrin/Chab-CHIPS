{{-- Step 11: the decision, the appeal window, the letters and (for a dismissal) the exit --}}
@php
    // This case's own decision. ($case->outcome->first() would read the first decision in the whole table.)
    $outcome = $case->outcome()->first();
    $hearingHeld = $case->hearings->first()?->minutes;
    $calendar = app(\App\Services\Discipline\DisciplineCalendar::class);
    $inForce = $outcome ? ($outcome->final_decision ?: $outcome->decision) : null;
    $appealPending = $outcome ? $case->appeals()->where('status', 'Pending')->exists() : false;
    $windowClosed = $outcome ? $calendar->appealWindowClosed($outcome) : false;
    $exit = $outcome ? app(\App\Services\Discipline\DisciplineFile::class)->exitOf($case) : null;
    $badges = ['No Action' => 'badge-light-success', 'Caution' => 'badge-light-info', 'Verbal Warning' => 'badge-light-info', 'Written Warning' => 'badge-light-warning',
        'Final Warning' => 'badge-light-danger', 'Suspension' => 'badge-light-dark', 'Demotion' => 'badge-light-secondary', 'Dismissal' => 'badge-light-danger', 'Summary Dismissal' => 'badge-light-danger'];
@endphp
<div class="tab-pane fade {{ $case->current_step == 11 ? 'show active' : '' }}" id="step11" role="tabpanel" aria-labelledby="step11-tab">
    <div class="card">
        <div class="card-header d-flex align-items-center">
            <h5 class="mb-0"><span class="material-symbols-outlined" style="vertical-align:middle;">gavel</span> Step 11: Final Outcome</h5>
            <div class="ms-auto">
                @if($outcome)<span class="badge bg-success">Completed</span>
                @elseif($case->current_step == 11)<span class="badge bg-primary">Current Step</span>
                @else<span class="badge bg-secondary">Pending</span>@endif
            </div>
        </div>
        <div class="card-body">
            @if($outcome)
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <a href="{{ route('discipline.tracker.decision.letter', $case->id) }}" target="_blank" class="btn btn-outline-primary btn-sm">Decision letter</a>
                    @if($windowClosed && !$appealPending)
                        <a href="{{ route('discipline.tracker.implementation.letter', $case->id) }}" target="_blank" class="btn btn-outline-primary btn-sm">Implementation letter</a>
                    @endif
                    @if(in_array($inForce, \App\Services\Discipline\DisciplineFile::DISMISSALS, true))
                        @if($exit)
                            <a href="{{ route('employee.termination.show', \Illuminate\Support\Facades\Crypt::encrypt($exit->id)) }}" class="btn btn-dark btn-sm">Open the exit and final dues</a>
                        @elseif($windowClosed && !$appealPending)
                            <a href="{{ route('discipline.tracker.start.exit', $case->id) }}" class="btn btn-danger btn-sm">Start the exit</a>
                        @else
                            <span class="small text-muted align-self-center">The exit can be started once {{ $appealPending ? 'the appeal is decided' : 'the employee can no longer appeal (after ' . $outcome->appeal_deadline?->format('d M Y') . ')' }}.</span>
                        @endif
                    @endif
                </div>
                @if($outcome->appeal_result)
                    <div class="alert alert-warning">Appeal: <strong>{{ $outcome->appeal_result }}</strong>. The decision now in force is <strong>{{ $inForce }}</strong>.</div>
                @endif
                <div class="row">
                    <div class="col-md-4 mb-3"><label class="form-label text-muted">Decision</label><div><span class="badge {{ $badges[$outcome->decision] ?? 'badge-light-primary' }} fs-6">{{ $outcome->decision }}</span></div></div>
                    <div class="col-md-4 mb-3"><label class="form-label text-muted">Decision date</label><div class="fw-bold">{{ $outcome->decision_date?->format('d M Y') ?? '-' }}</div></div>
                    <div class="col-md-4 mb-3"><label class="form-label text-muted">Takes effect</label><div class="fw-bold">{{ $outcome->effective_date?->format('d M Y') ?? '-' }}</div></div>
                    @if($outcome->suspension_days)<div class="col-md-4 mb-3"><label class="form-label text-muted">Suspension</label><div class="fw-bold">{{ $outcome->suspension_days }} days</div></div>@endif
                    <div class="col-12 mb-3"><label class="form-label text-muted">Findings</label><div class="border rounded p-3 bg-light">{{ $outcome->findings }}</div></div>
                    <div class="col-12 mb-3"><label class="form-label text-muted">Reasoning</label><div class="border rounded p-3 bg-light">{{ $outcome->reasoning }}</div></div>
                    @if($outcome->sanctions)<div class="col-12 mb-3"><label class="form-label text-muted">Sanctions</label><div class="border rounded p-3 bg-light">{{ $outcome->sanctions }}</div></div>@endif
                    <div class="col-md-4 mb-3"><label class="form-label text-muted">Last day to appeal</label><div class="fw-bold">{{ $outcome->appeal_allowed ? $outcome->appeal_deadline?->format('d M Y') : 'No appeal (no penalty)' }}</div></div>
                    <div class="col-md-4 mb-3"><label class="form-label text-muted">Decided by</label><div class="fw-bold">{{ $outcome->decidedBy->full_names ?? '-' }}</div></div>
                    @if($outcome->approved_by)<div class="col-md-4 mb-3"><label class="form-label text-muted">Approved by</label><div class="fw-bold">{{ $outcome->approvedBy->full_names ?? '-' }}</div></div>@endif
                    @if($outcome->documents->isNotEmpty())
                        <div class="col-12 mb-3">
                            <label class="form-label text-muted">Documents</label>
                            <div class="list-group">
                                @foreach($outcome->documents as $doc)
                                    <a href="{{ route('discipline.tracker.document', ['outcome', $doc->id]) }}" target="_blank" class="list-group-item list-group-item-action">{{ $doc->document_name }}</a>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @elseif($case->current_step == 11 && $hearingHeld?->approved_at)
                <form id="step11Form">
                    @csrf
                    <input type="hidden" name="case_id" value="{{ $case->id }}">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="decision_date" class="form-label">Decision Date <span class="text-danger">*</span></label>
                            <input type="date" class="form-control" id="decision_date" name="decision_date" value="{{ date('Y-m-d') }}" max="{{ date('Y-m-d') }}" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="decision" class="form-label">Decision <span class="text-danger">*</span></label>
                            <select class="form-select" id="decision" name="decision" required>
                                <option value="">Select Decision</option>
                                @foreach(['No Action', 'Caution', 'Verbal Warning', 'Written Warning', 'Final Warning', 'Suspension', 'Demotion', 'Dismissal', 'Summary Dismissal', 'Other'] as $option)
                                    <option value="{{ $option }}">{{ $option }}</option>
                                @endforeach
                            </select>
                            @if($handling['atDepartment'] ?? false)
                                <small class="text-muted d-block mt-1">You can decide up to a Final Warning. For anything heavier, what you write here goes to HR as your recommendation and HR decides.</small>
                                <div class="alert alert-warning py-2 mt-2 mb-0 d-none" id="recommendOnlyNote">This sanction is decided by HR. Saving sends your recommendation and the case moves to HR.</div>
                            @endif
                        </div>
                        <div class="col-md-6 mb-3" id="suspension_days_wrapper" style="display:none;">
                            <label for="suspension_days" class="form-label">Suspension Days <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="suspension_days" name="suspension_days" min="1" max="365">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="effective_date" class="form-label">Effective Date</label>
                            <input type="date" class="form-control" id="effective_date" name="effective_date" min="{{ date('Y-m-d') }}">
                        </div>
                        <div class="col-12 mb-3">
                            <label for="findings" class="form-label">Findings <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="findings" name="findings" rows="4" required placeholder="What the investigation and the hearing established"></textarea>
                        </div>
                        <div class="col-12 mb-3">
                            <label for="reasoning" class="form-label">Reasons <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="reasoning" name="reasoning" rows="3" required placeholder="Why this decision, and why it is proportionate to the offence"></textarea>
                        </div>
                        <div class="col-12 mb-3">
                            <label for="sanctions" class="form-label">Sanctions Applied</label>
                            <textarea class="form-control" id="sanctions" name="sanctions" rows="3"></textarea>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="decided_by_id" class="form-label">Decided By <span class="text-danger">*</span></label>
                            <select class="form-select" id="decided_by_id" name="decided_by_id" required><option value="">Select Decision Maker</option></select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="approved_by" class="form-label">Approved By</label>
                            <select class="form-select" id="approved_by" name="approved_by"><option value="">Select Approving Authority</option></select>
                        </div>
                        <div class="col-12 mb-3">
                            <label for="documents" class="form-label">Upload Outcome Documents</label>
                            <input type="file" class="form-control" id="documents" name="documents[]" multiple>
                        </div>
                        <div class="col-12"><div class="alert alert-info">Any decision other than No Action can be appealed within {{ config('discipline.appeal_working_days') }} working days. The system counts the last day.</div></div>
                    </div>
                    <div class="d-flex justify-content-end"><button type="submit" class="btn btn-primary" id="saveOutcomeBtn">Save Final Outcome</button></div>
                </form>
                <script>
                $(document).ready(function() {
                    $.ajax({
                        url: "{{ url('/ajax/hr/staff/list') }}",
                        type: 'GET',
                        success: function(response) {
                            let options = '';
                            (response.staff || []).forEach(function(staff) {
                                options += `<option value="${staff.id}">${staff.full_names} - ${staff.position || 'N/A'}</option>`;
                            });
                            $('#decided_by_id').html('<option value="">Select Decision Maker</option>' + options).select2({ width: '100%' });
                            $('#approved_by').html('<option value="">Select Approving Authority</option>' + options).select2({ width: '100%' });
                        },
                        error: function(xhr) {
                            toastr.error((xhr.responseJSON && xhr.responseJSON.error) || 'Failed to load staff options.');
                        }
                    });

                    $('#decision').on('change', function() {
                        let suspended = $(this).val() === 'Suspension';
                        $('#suspension_days_wrapper').toggle(suspended);
                        $('#suspension_days').attr('required', suspended);
                        if (!suspended) $('#suspension_days').val('');
                    });

                    @if($handling['atDepartment'] ?? false)
                    $('#decision').on('change', function() {
                        let mine = {!! json_encode(\App\Services\Discipline\DisciplineHandling::HEAD_MAY_DECIDE) !!};
                        $('#recommendOnlyNote').toggleClass('d-none', $(this).val() === '' || mine.indexOf($(this).val()) !== -1);
                    });
                    @endif

                    $('#step11Form').on('submit', function(e) {
                        e.preventDefault();
                        let $button = $('#saveOutcomeBtn').prop('disabled', true);
                        $.ajax({
                            url: "{{ route('discipline.tracker.save.outcome', $case->id) }}",
                            type: 'POST',
                            data: new FormData(this),
                            processData: false,
                            contentType: false,
                            success: function(response) {
                                if (response.success) {
                                    toastr.success(response.message);
                                    window.reloadCasePage();
                                }
                            },
                            error: function(xhr) {
                                $button.prop('disabled', false);
                                toastr.error(xhr.responseJSON?.error || 'An error occurred while saving the outcome');
                            }
                        });
                    });
                });
                </script>
            @elseif($case->current_step == 11)
                <div class="alert alert-warning">The hearing minutes must be signed (step 10) before the decision can be recorded.</div>
            @else
                <div class="alert alert-warning">This step will be available after completing the previous steps.</div>
            @endif
        </div>
    </div>
</div>
