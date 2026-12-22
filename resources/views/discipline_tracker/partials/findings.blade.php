{{-- The investigation findings, asked for before a show cause letter (step 2 of HR's process). Needs: $case --}}
@php
    $report = $case->investigationReport;
    $locked = $report && $case->showCauseNotice;
@endphp
@if($report)
    <div class="border rounded p-3 mb-3">
        <div class="d-flex align-items-center mb-2">
            <h6 class="mb-0">Investigation findings</h6>
            <span class="badge {{ $report->grounds ? 'bg-warning text-dark' : 'bg-success' }} ms-2">{{ $report->grounds ? 'Grounds established' : 'No grounds' }}</span>
        </div>
        <div class="small"><strong>Records reviewed:</strong> <span style="white-space:pre-line;">{{ $report->records_reviewed }}</span></div>
        <div class="small"><strong>Policy or procedure breached:</strong> <span style="white-space:pre-line;">{{ $report->policy_breached }}</span></div>
        @if($report->law_reference)<div class="small"><strong>Law:</strong> {{ $report->law_reference }}</div>@endif
        <div class="small"><strong>Summary:</strong> <span style="white-space:pre-line;">{{ $report->summary }}</span></div>
        @unless($report->grounds)<div class="alert alert-info mt-2 mb-0 small">There are no grounds, so no letter is issued. Close the case with your notes (step 14).</div>@endunless
    </div>
@endif
@if(!$locked && $case->current_step >= 7 && !$case->closure)
    <details class="mb-3" @if(!$report) open @endif>
        <summary class="fw-semibold">{{ $report ? 'Change the findings' : 'Record the investigation findings' }}</summary>
        <form id="findingsForm" class="mt-2">
            @csrf
            <div class="mb-2"><label class="form-label">Workplace records reviewed <span class="text-danger">*</span></label><textarea class="form-control" name="records_reviewed" rows="2" required>{{ $report?->records_reviewed }}</textarea></div>
            <div class="mb-2"><label class="form-label">Company policy or procedure breached <span class="text-danger">*</span></label><textarea class="form-control" name="policy_breached" rows="2" required>{{ $report?->policy_breached }}</textarea></div>
            <div class="mb-2"><label class="form-label">Employment Act or other law</label><input type="text" class="form-control" name="law_reference" value="{{ $report?->law_reference }}"></div>
            <div class="mb-2"><label class="form-label">What the evidence shows <span class="text-danger">*</span></label><textarea class="form-control" name="summary" rows="3" required>{{ $report?->summary }}</textarea></div>
            <div class="mb-2">
                <label class="form-label">Are there grounds to proceed? <span class="text-danger">*</span></label>
                <select class="form-select" name="grounds" required>
                    <option value="">Select</option>
                    <option value="1" @selected($report && $report->grounds)>Yes, issue a show cause letter</option>
                    <option value="0" @selected($report && !$report->grounds)>No, there are no grounds</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-sm">Save the findings</button>
        </form>
    </details>
    <script>
    $(document).ready(function() {
        $('#findingsForm').on('submit', function(e) {
            e.preventDefault();
            let $button = $(this).find('button[type=submit]').prop('disabled', true);
            $.ajax({
                url: "{{ route('discipline.tracker.investigation.report', $case->id) }}",
                type: 'POST',
                data: $(this).serialize(),
                success: function(response) {
                    toastr.success(response.message);
                    window.reloadCasePage();
                },
                error: function(xhr) {
                    $button.prop('disabled', false);
                    toastr.error(xhr.responseJSON?.error || 'Failed to save the findings');
                }
            });
        });
    });
    </script>
@endif
