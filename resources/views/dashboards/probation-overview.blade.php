@php
    // Probation reviews that need action (UAT A4): overdue, waiting for a review meeting date, or meeting held and waiting for the decision.
    // Shown only to people who may open probation reviews, and only while there is something to do.
    $probationTasks = auth()->check() && auth()->user()->isAbleTo('read_probation_reviews')
        ? app(\App\Services\ProbationReviews::class)->dashboardTasks()
        : null;
    $probationSummary = $probationTasks
        ? $probationTasks['count'] . ($probationTasks['count'] === 1 ? ' probation needs' : ' probations need') . ' attention'
            . ($probationTasks['overdue'] > 0 ? ', ' . $probationTasks['overdue'] . ' past the end date with no decision' : '') . '.'
        : '';
@endphp
@if($probationTasks && $probationTasks['count'] > 0)
<section class="card" style="margin-top:24px;" aria-labelledby="probation-overview-title">
    <div class="card-header card-no-border d-flex flex-wrap align-items-center justify-content-between gap-2">
        <div>
            <h5 id="probation-overview-title" class="mb-1" style="text-transform:none;">Probation reviews that need action</h5>
            <p class="text-muted mb-0">{{ $probationSummary }}</p>
        </div>
        <a href="{{ route('probation.index') }}" class="btn btn-primary btn-sm">View all</a>
    </div>
    <div class="card-body pt-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Employee</th><th>Probation ends</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @foreach($probationTasks['rows'] as $task)
                        <tr @if($task['state']['overdue']) style="background:#fdecea;" @endif>
                            <td>{{ $task['staff']->full_names }} <span class="text-muted small">{{ $task['staff']->staff_number }}</span></td>
                            <td>{{ $task['state']['end']?->format('d M Y') }}</td>
                            <td><span class="badge bg-{{ $task['state']['colour'] }}">{{ $task['state']['label'] }}</span></td>
                            <td class="text-end"><a href="{{ route('probation.show', \Illuminate\Support\Facades\Crypt::encrypt($task['contract']->id)) }}" class="btn btn-outline-primary btn-sm py-0">Open</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@endif
