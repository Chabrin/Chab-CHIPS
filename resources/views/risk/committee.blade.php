@extends('layouts.main')
@section('content')
@php
    $secretary = $members->firstWhere('secretary', true);
    $cannotBeReached = $members->filter(fn ($member) => !$member['reachable'])->count();
    // Two letters for the avatar, and one of six soft colours that stays the same for the same name
    $initials = fn (string $name) => collect(preg_split('/\s+/', trim($name)) ?: [])->filter()->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->take(2)->implode('');
    $tone = fn (string $name) => crc32($name) % 6;
@endphp
<style>
    .rc-card { background: #fff; border: 1px solid #e3e7ee; border-radius: 14px; box-shadow: 0 6px 22px rgba(16, 39, 92, .05); overflow: hidden; }
    .rc-head { display: flex; align-items: flex-start; gap: 14px; padding: 20px 22px 16px; border-bottom: 1px solid #eef1f6; }
    .rc-head-icon { flex: 0 0 44px; width: 44px; height: 44px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; background: #e8efff; color: #2563eb; }
    .rc-head-icon.amber { background: #fff3d6; color: #a15c00; }
    .rc-head h5 { margin: 0; font-size: 1.15rem; font-weight: 700; color: #1b2b4b; }
    .rc-head h5 .rc-count { margin-left: 6px; padding: 1px 10px; border-radius: 999px; background: #eef1f6; color: #475467; font-size: .8rem; font-weight: 700; vertical-align: middle; }
    .rc-head small { display: block; margin-top: 4px; color: #667085; line-height: 1.5; max-width: 70ch; }
    .rc-body { padding: 18px 22px 22px; }

    .rc-summary { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 18px; }
    .rc-tile { padding: 12px 14px; border-radius: 12px; background: #f6f8fb; border: 1px solid #e8edf4; min-width: 0; }
    .rc-tile.warn { background: #fff8e6; border-color: #f3dfa6; }
    .rc-tile.good { background: #effaf3; border-color: #cfeadb; }
    .rc-tile-label { font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; font-weight: 700; color: #667085; }
    .rc-tile-value { margin-top: 2px; font-size: 1.05rem; font-weight: 700; color: #1b2b4b; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .rc-tile.warn .rc-tile-value { color: #8a5a00; }
    .rc-tile.good .rc-tile-value { color: #1e7a46; }

    .rc-notice { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: 12px; margin-bottom: 14px; font-size: .9rem; line-height: 1.5; }
    .rc-notice .material-symbols-outlined { flex: 0 0 22px; font-size: 22px; margin-top: 1px; }
    .rc-notice.warn { background: #fff8e6; border: 1px solid #f3dfa6; color: #6b4a00; }
    .rc-notice.warn .material-symbols-outlined { color: #c27b00; }

    .rc-members { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; }
    .rc-member { display: flex; flex-direction: column; gap: 12px; padding: 16px; border-radius: 14px; border: 1px solid #e3e7ee; background: #fff; transition: box-shadow .15s, border-color .15s; }
    .rc-member:hover { box-shadow: 0 8px 22px rgba(16, 39, 92, .08); }
    .rc-member.is-secretary { border-color: #b9ccff; background: linear-gradient(180deg, #f3f7ff, #fff 60%); }
    .rc-member.is-unreachable { border-color: #f3dfa6; }
    .rc-member-top { display: flex; align-items: center; gap: 12px; min-width: 0; }
    .rc-avatar { flex: 0 0 46px; width: 46px; height: 46px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-weight: 800; font-size: .95rem; }
    .rc-avatar.t0 { background: #e0ecff; color: #1d4ed8; } .rc-avatar.t1 { background: #e5f4ea; color: #1e7a46; } .rc-avatar.t2 { background: #fdebd8; color: #a24b00; }
    .rc-avatar.t3 { background: #f1e5fb; color: #7a2fb0; } .rc-avatar.t4 { background: #fde4ea; color: #b02a4a; } .rc-avatar.t5 { background: #dff3f5; color: #0f6c7a; }
    .rc-who { min-width: 0; flex: 1 1 auto; }
    .rc-name { font-weight: 700; color: #1b2b4b; line-height: 1.25; overflow-wrap: anywhere; }
    .rc-meta { margin-top: 2px; font-size: .82rem; color: #667085; }
    .rc-meta .rc-number { display: inline-block; margin-right: 6px; padding: 0 7px; border-radius: 6px; background: #eef1f6; font-family: ui-monospace, Consolas, monospace; font-size: .75rem; color: #475467; }
    .rc-pill { display: inline-block; flex: 0 0 auto; padding: 3px 11px; border-radius: 999px; font-size: .75rem; font-weight: 700; background: #eef1f6; color: #475467; }
    .rc-pill.primary { background: #2563eb; color: #fff; }
    .rc-status { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: .78rem; font-weight: 700; }
    .rc-status .material-symbols-outlined { font-size: 16px; }
    .rc-status.ok { background: #e6f6ec; color: #1e7a46; }
    .rc-status.warn { background: #fff3d6; color: #8a5a00; }
    .rc-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: auto; padding-top: 12px; border-top: 1px dashed #e3e7ee; }
    .rc-actions form { margin: 0; }
    .rc-btn { display: inline-flex; align-items: center; gap: 6px; padding: 6px 13px; border-radius: 10px; border: 1px solid #c9d3e6; background: #fff; color: #1b2b4b; font-size: .85rem; font-weight: 600; cursor: pointer; white-space: nowrap; transition: background .15s, border-color .15s; }
    .rc-btn .material-symbols-outlined { font-size: 17px; }
    .rc-btn.primary { border-color: #2563eb; color: #2563eb; }
    .rc-btn.primary:hover { background: #2563eb; color: #fff; }
    .rc-btn.danger { border-color: transparent; color: #b42318; margin-left: auto; }
    .rc-btn.danger:hover { background: #fdecea; }
    .rc-btn.solid { background: #2563eb; border-color: #2563eb; color: #fff; width: 100%; justify-content: center; padding: 9px 14px; }
    .rc-btn.solid:hover { background: #1d4ed8; }
    .rc-btn:disabled { opacity: .5; cursor: not-allowed; }
    .rc-btn:focus-visible { outline: 3px solid rgba(37, 99, 235, .35); outline-offset: 2px; }
    .rc-note { font-size: .8rem; color: #667085; }

    .rc-empty { padding: 28px 10px; text-align: center; }
    .rc-empty .material-symbols-outlined { font-size: 44px; color: #b8c2d4; }

    .rc-side-title { display: flex; align-items: center; gap: 10px; margin: 0; font-size: 1rem; font-weight: 700; color: #1b2b4b; }
    .rc-side-title .material-symbols-outlined { font-size: 22px; color: #2563eb; }
    .rc-side-sub { margin: 4px 0 0 32px; font-size: .8rem; color: #667085; }
    .rc-side { margin-bottom: 16px; }
    .rc-side .rc-body { padding: 16px 20px 20px; }
    .rc-count-chip { margin-left: auto; padding: 2px 10px; border-radius: 999px; background: #e8efff; color: #1d4ed8; font-size: .75rem; font-weight: 700; white-space: nowrap; }
    .rc-roles { list-style: none; margin: 12px 0 0; padding: 0; display: grid; gap: 10px; }
    .rc-roles li { display: flex; align-items: baseline; gap: 10px; font-size: .88rem; color: #344054; }
    .rc-tag { flex: 0 0 78px; text-align: center; padding: 2px 0; border-radius: 8px; background: #eef1f6; color: #475467; font-size: .7rem; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; }
    .rc-tag.chair { background: #e0ecff; color: #1d4ed8; } .rc-tag.secretary { background: #dff1ff; color: #0b5c99; } .rc-tag.advisory { background: #f1e5fb; color: #7a2fb0; }

    .rc-table { margin: 0; }
    .rc-table thead th { background: #f6f8fb; color: #667085; font-size: .72rem; text-transform: uppercase; letter-spacing: .05em; font-weight: 700; border-bottom: 1px solid #e3e7ee; white-space: nowrap; }
    .rc-table td { vertical-align: top; padding-top: .8rem; padding-bottom: .8rem; }
    .rc-table tbody tr:hover { background: #fafbfe; }

    @media (max-width: 1199px) { .rc-members { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 575px) { .rc-summary { grid-template-columns: minmax(0, 1fr); } .rc-head, .rc-body { padding-left: 16px; padding-right: 16px; } }
</style>
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        @include('risk.partials.nav')
        <div class="row">
            <div class="col-lg-8 mb-3">
                <div class="rc-card">
                    <div class="rc-head">
                        <span class="rc-head-icon"><span class="material-symbols-outlined" aria-hidden="true">groups</span></span>
                        <div>
                            <h5>Risk Committee <span class="rc-count">({{ $members->count() }})</span></h5>
                            <small>The people a Critical risk is escalated to. When a measure goes past its red line, each member gets a bell alert saying what it is and what to do, and the scorecard names them. One member, the secretary, writes down the committee's decision.</small>
                        </div>
                    </div>
                    <div class="rc-body">
                        @if($members->isEmpty())
                            <div class="rc-empty">
                                <span class="material-symbols-outlined" aria-hidden="true">group_off</span>
                                <div class="rc-notice warn mt-3 text-start" id="noCommittee"><span class="material-symbols-outlined" aria-hidden="true">warning</span><div>No one is on the Risk Committee yet, so a Critical risk is told only to HR and the Directors. {{ $canChange ? 'Add members on the right.' : 'HR or the Directors choose the members.' }}</div></div>
                            </div>
                        @else
                            <div class="rc-summary">
                                <div class="rc-tile">
                                    <div class="rc-tile-label">Members</div>
                                    <div class="rc-tile-value">{{ $members->count() }} on the committee</div>
                                </div>
                                <div class="rc-tile {{ $secretary ? 'good' : 'warn' }}">
                                    <div class="rc-tile-label">Secretary</div>
                                    <div class="rc-tile-value" title="{{ $secretary['name'] ?? '' }}">{{ $secretary['name'] ?? 'Not chosen yet' }}</div>
                                </div>
                                <div class="rc-tile {{ $cannotBeReached ? 'warn' : 'good' }}">
                                    <div class="rc-tile-label">Bell alerts</div>
                                    <div class="rc-tile-value">{{ $cannotBeReached ? $cannotBeReached . ' cannot be reached' : 'Everyone can be reached' }}</div>
                                </div>
                            </div>

                            @if(!$secretary)
                                <div class="rc-notice warn" id="noSecretary"><span class="material-symbols-outlined" aria-hidden="true">warning</span><div>No secretary has been chosen, so nobody can write down the committee's decision. {{ $canChange ? 'Make one member the secretary: the HR Manager is the usual choice.' : 'HR or the Directors choose the secretary.' }}</div></div>
                            @elseif(!$secretary['reachable'] || !$secretary['can_open'])
                                <div class="rc-notice warn" id="secretaryBlocked"><span class="material-symbols-outlined" aria-hidden="true">warning</span><div>{{ $secretary['name'] }} is the secretary but cannot write down decisions right now: {{ !$secretary['reachable'] ? 'there is no working login' : 'the login has no access to Risk and Compliance' }}. Fix that, or make someone else the secretary.</div></div>
                            @endif

                            <div class="rc-members" id="committeeTable">
                                @foreach($members as $member)
                                    <div class="rc-member {{ $member['secretary'] ? 'is-secretary' : '' }} {{ $member['reachable'] ? '' : 'is-unreachable' }}">
                                        <div class="rc-member-top">
                                            <span class="rc-avatar t{{ $tone($member['name']) }}" aria-hidden="true">{{ $initials($member['name']) }}</span>
                                            <div class="rc-who">
                                                <div class="rc-name">{{ $member['name'] }}</div>
                                                <div class="rc-meta"><span class="rc-number">{{ $member['number'] }}</span>{{ $member['position'] ?: '-' }}</div>
                                            </div>
                                            @if($member['secretary'])<span class="rc-pill primary" title="Only the secretary writes down the committee's decision">Secretary</span>@else<span class="rc-pill">Member</span>@endif
                                        </div>
                                        <div>
                                            @if($member['reachable'])<span class="rc-status ok"><span class="material-symbols-outlined" aria-hidden="true">notifications_active</span>Will be told</span>@else<span class="rc-status warn" title="Their login is missing, blocked or not active"><span class="material-symbols-outlined" aria-hidden="true">notifications_off</span>No working login: cannot be reached</span>@endif
                                        </div>
                                        @if($canChange)
                                            <div class="rc-actions">
                                                @if(!$member['secretary'])
                                                    @if($member['reachable'] && $member['can_open'])
                                                        <form method="POST" action="{{ route('risk.committee.secretary', $member['id']) }}" class="d-inline" onsubmit="return confirm('Make this person the committee secretary? Only the secretary writes down decisions, and the current secretary stops being it.');">
                                                            @csrf
                                                            <button type="submit" class="rc-btn primary"><span class="material-symbols-outlined" aria-hidden="true">edit_note</span>Make secretary</button>
                                                        </form>
                                                    @else
                                                        <span class="rc-note" title="The secretary needs a working login and access to Risk and Compliance">Cannot be secretary</span>
                                                    @endif
                                                @endif
                                                <form method="POST" action="{{ route('risk.committee.remove', $member['id']) }}" class="ms-auto" onsubmit="return confirm('Take this person off the Risk Committee?');">
                                                    @csrf
                                                    <button type="submit" class="rc-btn danger"><span class="material-symbols-outlined" aria-hidden="true">person_remove</span>Remove</button>
                                                </form>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                            @if($cannotBeReached)
                                <p class="rc-note mt-3 mb-0">Someone without a working login cannot get the alert. Give them a login, or tell them yourself.</p>
                            @endif
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-4 mb-3">
                @if($canChange)
                    <div class="rc-card rc-side">
                        <div class="rc-body">
                            <h6 class="rc-side-title"><span class="material-symbols-outlined" aria-hidden="true">person_add</span>Add a member</h6>
                            <form method="POST" action="{{ route('risk.committee.add') }}" id="addMemberForm" class="mt-3">
                                @csrf
                                <select class="form-select @if($errors->has('staff_id')) is-invalid @endif" name="staff_id" id="staff_id" required>
                                    <option value="">Search for a staff member</option>
                                    @foreach($candidates as $person)
                                        <option value="{{ $person->id }}">{{ $person->full_names }}{{ $person->staff_number ? ' (' . $person->staff_number . ')' : '' }}</option>
                                    @endforeach
                                </select>
                                @error('staff_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                <button type="submit" class="rc-btn solid mt-3">Add to the committee</button>
                            </form>
                        </div>
                    </div>

                    <div class="rc-card rc-side">
                        <div class="rc-body">
                            <h6 class="rc-side-title"><span class="material-symbols-outlined" aria-hidden="true">content_copy</span>Start from the Performance Review committee</h6>
                            <p class="small text-muted mt-3">Copies the {{ $performanceCount }} {{ $performanceCount === 1 ? 'person' : 'people' }} on that committee who are still employed. It is only a copy: the two lists stay separate afterwards, so changing one never changes the other.</p>
                            <form method="POST" action="{{ route('risk.committee.copy') }}" id="copyForm">
                                @csrf
                                <button type="submit" class="rc-btn primary" @disabled($performanceCount === 0)>Copy them here</button>
                            </form>
                        </div>
                    </div>
                @else
                    <p class="small text-muted">HR or the Directors choose the members. You can look at the list but not change it.</p>
                @endif
                <div class="rc-card rc-side">
                    <div class="rc-body">
                        <h6 class="rc-side-title"><span class="material-symbols-outlined" aria-hidden="true">lightbulb</span>Who usually sits on it</h6>
                        <ul class="rc-roles">
                            <li><strong class="rc-tag chair">Chair</strong><span>A Director or the Managing Director</span></li>
                            <li><strong class="rc-tag secretary">Secretary</strong><span>The HR Manager</span></li>
                            <li><strong class="rc-tag">Member</strong><span>The Chief Accountant</span></li>
                            <li><strong class="rc-tag">Member</strong><span>The Property Manager or Field Manager</span></li>
                            <li><strong class="rc-tag advisory">Advisory</strong><span>The Internal Auditor</span></li>
                        </ul>
                        <p class="small text-muted mt-3 mb-0">A suggestion only. The company decides.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <div class="col-sm-12 mb-3">
                <div class="rc-card" id="escalations">
                    <div class="rc-head">
                        <span class="rc-head-icon amber"><span class="material-symbols-outlined" aria-hidden="true">crisis_alert</span></span>
                        <div>
                            <h5>Escalated risks <span class="rc-count">({{ $escalations->count() }})</span></h5>
                            <small>Every Critical risk sent to the committee, and what the committee decided. Escalate from a card on the scorecard.</small>
                        </div>
                    </div>
                    <div class="rc-body">
                        @if($escalations->isEmpty())
                            <div class="rc-empty py-3"><span class="material-symbols-outlined" aria-hidden="true">task_alt</span><p class="text-muted mb-0 mt-2" id="noEscalations">Nothing has been escalated yet.</p></div>
                        @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle rc-table" id="escalationsTable">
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
                                                        <span class="rc-status warn">Waiting for the decision</span>
                                                        @if(!$isSecretary)<div class="small text-muted mt-1">{{ $secretary ? 'Only ' . $secretary['name'] . ', the committee secretary, writes it down.' : 'No committee secretary has been chosen yet.' }}</div>@endif
                                                    @else
                                                        <div style="white-space:pre-line;">{{ $escalation->decision_note }}</div>
                                                        <div class="small text-muted">{{ $escalation->decided_at?->format('d M Y') }}, written down by {{ $escalation->decided_by_name ?: 'HR' }}</div>
                                                        @include('risk.partials.decision-history', ['escalation' => $escalation])
                                                    @endif
                                                    @if($isSecretary)
                                                        <details class="small mt-1">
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
