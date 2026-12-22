@extends('layouts.main')
@section('content')
@php $secretary = $members->firstWhere('secretary', true); @endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="row">
            <div class="col-lg-8 mb-3">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Risk Committee <span class="text-muted fs-6">({{ $members->count() }})</span></h5>
                            <small class="text-muted">The people a Critical risk is escalated to. When a measure goes past its red line, each member gets a bell alert saying what it is and what to do, and the scorecard names them. One member, the secretary, writes down the committee's decision.</small>
                        </div>
                    </div>
                    <div class="card-body">
                        @if($members->isEmpty())
                            <div class="alert alert-warning py-2" id="noCommittee">No one is on the Risk Committee yet, so a Critical risk is told only to HR and the Directors. {{ $canChange ? 'Add members on the right.' : 'HR or the Directors choose the members.' }}</div>
                        @else
                            @if(!$secretary)
                                <div class="alert alert-warning py-2" id="noSecretary">No secretary has been chosen, so nobody can write down the committee's decision. {{ $canChange ? 'Make one member the secretary: the HR Manager is the usual choice.' : 'HR or the Directors choose the secretary.' }}</div>
                            @elseif(!$secretary['reachable'] || !$secretary['can_open'])
                                <div class="alert alert-warning py-2" id="secretaryBlocked">{{ $secretary['name'] }} is the secretary but cannot write down decisions right now: {{ !$secretary['reachable'] ? 'there is no working login' : 'the login has no access to Risk and Compliance' }}. Fix that, or make someone else the secretary.</div>
                            @endif
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0" id="committeeTable">
                                    <thead><tr><th>Member</th><th>Position</th><th>Role</th><th>Alerts</th><th></th></tr></thead>
                                    <tbody>
                                        @foreach($members as $member)
                                            <tr>
                                                <td>{{ $member['name'] }}<div class="small text-muted">{{ $member['number'] }}</div></td>
                                                <td>{{ $member['position'] ?: '-' }}</td>
                                                <td>@if($member['secretary'])<span class="badge bg-primary" title="Only the secretary writes down the committee's decision">Secretary</span>@else<span class="text-muted small">Member</span>@endif</td>
                                                <td>@if($member['reachable'])<span class="badge bg-success">Will be told</span>@else<span class="badge bg-warning text-dark" title="Their login is missing, blocked or not active">No working login: cannot be reached</span>@endif</td>
                                                <td class="text-end">
                                                    @if($canChange && !$member['secretary'])
                                                        @if($member['reachable'] && $member['can_open'])
                                                            <form method="POST" action="{{ route('risk.committee.secretary', $member['id']) }}" class="d-inline" onsubmit="return confirm('Make this person the committee secretary? Only the secretary writes down decisions, and the current secretary stops being it.');">
                                                                @csrf
                                                                <button type="submit" class="btn btn-outline-primary btn-sm py-0 text-nowrap">Make secretary</button>
                                                            </form>
                                                        @else
                                                            <span class="small text-muted" title="The secretary needs a working login and access to Risk and Compliance">Cannot be secretary</span>
                                                        @endif
                                                    @endif
                                                    @if($canChange)
                                                        <form method="POST" action="{{ route('risk.committee.remove', $member['id']) }}" onsubmit="return confirm('Take this person off the Risk Committee?');">
                                                            @csrf
                                                            <button type="submit" class="btn btn-outline-danger btn-sm py-0">Remove</button>
                                                        </form>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if($members->contains(fn ($member) => !$member['reachable']))
                                <p class="small text-warning-emphasis mt-2 mb-0">Someone without a working login cannot get the alert. Give them a login, or tell them yourself.</p>
                            @endif
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-4 mb-3">
                @if($canChange)
                    <div class="card mb-3">
                        <div class="card-header card-no-border pb-0"><h6 class="mb-0">Add a member</h6></div>
                        <div class="card-body">
                            <form method="POST" action="{{ route('risk.committee.add') }}" id="addMemberForm">
                                @csrf
                                <select class="form-select @if($errors->has('staff_id')) is-invalid @endif" name="staff_id" id="staff_id" required>
                                    <option value="">Search for a staff member</option>
                                    @foreach($candidates as $person)
                                        <option value="{{ $person->id }}">{{ $person->full_names }}{{ $person->staff_number ? ' (' . $person->staff_number . ')' : '' }}</option>
                                    @endforeach
                                </select>
                                @error('staff_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                <button type="submit" class="btn btn-primary btn-sm mt-2">Add to the committee</button>
                            </form>
                        </div>
                    </div>

                    <div class="card mb-3">
                        <div class="card-header card-no-border pb-0"><h6 class="mb-0">Start from the Performance Review committee</h6></div>
                        <div class="card-body">
                            <p class="small text-muted">Copies the {{ $performanceCount }} {{ $performanceCount === 1 ? 'person' : 'people' }} on that committee who are still employed. It is only a copy: the two lists stay separate afterwards, so changing one never changes the other.</p>
                            <form method="POST" action="{{ route('risk.committee.copy') }}" id="copyForm">
                                @csrf
                                <button type="submit" class="btn btn-outline-secondary btn-sm" @disabled($performanceCount === 0)>Copy them here</button>
                            </form>
                        </div>
                    </div>
                @else
                    <p class="small text-muted">HR or the Directors choose the members. You can look at the list but not change it.</p>
                @endif
                <div class="card">
                    <div class="card-body">
                        <h6>Who usually sits on it</h6>
                        <ul class="small mb-0 ps-3">
                            <li>A Director or the Managing Director (chair)</li>
                            <li>The HR Manager (secretary)</li>
                            <li>The Chief Accountant</li>
                            <li>The Property Manager or Field Manager</li>
                            <li>The Internal Auditor (advisory)</li>
                        </ul>
                        <p class="small text-muted mt-2 mb-0">A suggestion only. The company decides.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-sm-12 mb-3">
                <div class="card" id="escalations">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Escalated risks <span class="text-muted fs-6">({{ $escalations->count() }})</span></h5>
                        <small class="text-muted">Every Critical risk sent to the committee, and what the committee decided. Escalate from a card on the scorecard.</small>
                    </div>
                    <div class="card-body">
                        @if($escalations->isEmpty())
                            <p class="text-muted mb-0" id="noEscalations">Nothing has been escalated yet.</p>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0" id="escalationsTable">
                                    <thead><tr><th>Risk</th><th>Escalated</th><th>Decision</th></tr></thead>
                                    <tbody>
                                        @foreach($escalations as $escalation)
                                            <tr id="escalation-{{ $escalation->id }}">
                                                <td>
                                                    <div class="fw-semibold">{{ $escalation->metric_name }}</div>
                                                    <div>{{ $escalation->figure }}@if($escalation->red_line) <span class="text-muted small">(red line {{ $escalation->red_line }})</span>@endif</div>
                                                    @if($escalation->working)<div class="small text-muted">{{ $escalation->working }}</div>@endif
                                                    <div class="small text-muted">{{ $escalation->period_from->format('d M Y') }} to {{ $escalation->period_to->format('d M Y') }}</div>
                                                </td>
                                                <td class="small">{{ $escalation->escalated_at->format('d M Y') }}<div class="text-muted">by {{ $escalation->escalated_by_name ?: 'someone' }}; {{ $escalation->notified_count }} told on the bell</div></td>
                                                <td>
                                                    @if($escalation->isOpen())
                                                        <span class="badge bg-warning text-dark">Waiting for the decision</span>
                                                        @if(!$isSecretary)<div class="small text-muted">{{ $secretary ? 'Only ' . $secretary['name'] . ', the committee secretary, writes it down.' : 'No committee secretary has been chosen yet.' }}</div>@endif
                                                    @else
                                                        <div style="white-space:pre-line;">{{ $escalation->decision_note }}</div>
                                                        <div class="small text-muted">{{ $escalation->decided_at?->format('d M Y') }}, written down by {{ $escalation->decided_by_name ?: 'HR' }}</div>
                                                        @include('risk.partials.decision-history', ['escalation' => $escalation])
                                                    @endif
                                                    @if($isSecretary)
                                                        <details class="small">
                                                            <summary>{{ $escalation->isOpen() ? 'Write down the decision' : 'Amend the decision' }}</summary>
                                                            @include('risk.partials.decision-form', ['escalation' => $escalation])
                                                        </details>
                                                    @endif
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
    </div>
</div>
<script>
$(document).ready(function () {
    if ($('#staff_id').length) {
        $('#staff_id').select2({ placeholder: 'Search for a staff member', allowClear: true, width: '100%' });
    }
});
</script>
@endsection
