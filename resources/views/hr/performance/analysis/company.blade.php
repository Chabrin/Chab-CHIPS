@extends('layouts.main')
@section('content')
@php
    $number = fn ($value, int $places = 2) => $value === null ? '-' : number_format($value, $places);
    $signed = fn ($value) => $value === null ? '-' : ($value > 0 ? '+' : '') . number_format($value, 2);
    $share = fn (int $count, int $of) => $of ? (int) round($count / $of * 100) . '%' : '-';
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid pa">
        @include('hr.performance.analysis._style')

        <div class="pa-box d-flex flex-wrap align-items-center gap-2">
            <div class="flex-grow-1">
                <div style="font-size:1.2rem;font-weight:700;">Performance analysis: the whole company</div>
                <div class="small text-muted">{{ $data ? $data['cycle']->name : 'No review cycle yet' }} &middot; built from finalised reviews</div>
            </div>
            @if($data)
                <form method="GET" action="{{ route('performance.analysis.company') }}" class="d-flex flex-wrap gap-2 no-print">
                    <select name="cycle" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()" aria-label="Cycle">
                        @foreach($data['cycles'] as $cycle)<option value="{{ $cycle->id }}" @selected($cycle->id === $data['cycle']->id)>{{ $cycle->name }}</option>@endforeach
                    </select>
                    <select name="department" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()" aria-label="Department">
                        <option value="">All departments</option>
                        @foreach($data['departments'] as $id => $name)<option value="{{ $id }}" @selected($data['departmentId'] === (int) $id)>{{ $name }}</option>@endforeach
                    </select>
                </form>
                @php $query = array_filter(['cycle' => $data['cycle']->id, 'department' => $data['departmentId']]); @endphp
                <a href="{{ route('performance.analysis.pdf', $query) }}" class="btn btn-outline-primary btn-sm no-print">Download PDF</a>
                <a href="{{ route('performance.analysis.excel', $query) }}" class="btn btn-outline-secondary btn-sm no-print">Download Excel</a>
            @endif
        </div>

        @if(!$data)
            <div class="pa-box text-muted">Publish a review cycle and finalise some reviews, then the analysis appears here.</div>
        @else
            <div class="pa-tiles">
                <div class="pa-tile"><div class="pa-label">Reviews finalised</div><div class="pa-value">{{ $data['finalised'] }} of {{ $data['total'] }}</div><div class="pa-sub">{{ $data['open'] }} still open{{ $data['pastDeadline'] ? ', ' . $data['pastDeadline'] . ' past the deadline' : '' }}</div></div>
                <div class="pa-tile"><div class="pa-label">Average score</div><div class="pa-value">{{ $number($data['average']) }}</div><div class="pa-sub">{{ $data['average'] !== null && $data['previousAverage'] !== null ? $signed($data['average'] - $data['previousAverage']) . ' on last cycle' : 'no earlier cycle to compare' }}</div></div>
                <div class="pa-tile"><div class="pa-label">Good or outstanding</div><div class="pa-value">{{ $share($data['goodOrBetter'], $data['finalised']) }}</div><div class="pa-sub">{{ $data['goodOrBetter'] }} staff</div></div>
                <div class="pa-tile"><div class="pa-label">Needs improvement or poor</div><div class="pa-value">{{ $share($data['needsOrPoor'], $data['finalised']) }}</div><div class="pa-sub">{{ $data['needsOrPoor'] }} staff</div></div>
                <div class="pa-tile"><div class="pa-label">Appeals</div><div class="pa-value">{{ $data['appeals'] }}</div><div class="pa-sub">{{ $data['appealsChanged'] }} changed a rating</div></div>
            </div>

            <div class="pa-part">QUANTITATIVE: THE NUMBERS</div>
            <div class="pa-box">
                <div class="pa-title">How many staff are at each level</div>
                <table class="table table-sm mb-0">
                    @foreach($data['distribution'] as $level)
                        <tr>
                            <td style="width:220px;"><span class="pa-chip" style="background:{{ $level['colour'] }};color:{{ $level['text'] }};">{{ $level['label'] }}</span> <span class="small text-muted">{{ $level['min'] > 0 ? 'from ' . rtrim(rtrim(number_format($level['min'], 2), '0'), '.') : 'below the rest' }}</span></td>
                            <td><span class="pa-bar" style="width:320px;"><span style="width:{{ $level['share'] * 100 }}%;background:{{ $level['colour'] }};"></span></span></td>
                            <td><strong>{{ $level['count'] }}</strong> <span class="small text-muted">({{ $share($level['count'], $data['finalised']) }})</span></td>
                        </tr>
                    @endforeach
                </table>
            </div>

            <div class="pa-box">
                <div class="pa-title">By department</div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Department</th><th>Reviewed</th><th>Average score</th><th>Change</th><th>Self minus final</th><th>Most common skill gap</th></tr></thead>
                        <tbody>
                            @forelse($data['byDepartment'] as $row)
                                <tr>
                                    <td><strong>{{ $row['name'] }}</strong></td>
                                    <td>{{ $row['reviewed'] }} of {{ $row['total'] }}</td>
                                    <td><span class="pa-bar" style="width:110px;"><span style="width:{{ ($row['average'] ?? 0) * 10 }}%;background:#3b6fd4;"></span></span> <strong>{{ $number($row['average']) }}</strong></td>
                                    <td class="{{ ($row['change'] ?? 0) < 0 ? 'text-danger' : (($row['change'] ?? 0) > 0 ? 'text-success' : '') }}">{{ $signed($row['change']) }}</td>
                                    <td>{{ $signed($row['selfGap']) }}</td>
                                    <td>{{ $row['topSkill'] ?? '-' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-muted">No reviews in this cycle for this choice.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="row">
                <div class="col-lg-6">
                    <div class="pa-box">
                        <div class="pa-title">Weakest criteria across staff</div>
                        <table class="table table-sm mb-0">
                            @forelse($data['weakestCriteria'] as $criterion)
                                <tr><td>{{ $criterion['name'] }} <span class="small text-muted">({{ $criterion['staff'] }} rated)</span></td><td><span class="pa-bar"><span style="width:{{ $criterion['average'] * 10 }}%;background:#3b6fd4;"></span></span></td><td>{{ $number($criterion['average'], 1) }}</td></tr>
                            @empty
                                <tr><td class="text-muted">Nothing rated yet.</td></tr>
                            @endforelse
                        </table>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="pa-box">
                        <div class="pa-title">Trend of the average score</div>
                        <table class="table table-sm mb-0">
                            @forelse($data['trend'] as $point)
                                <tr><td>{{ $point['cycle'] }}</td><td><span class="pa-bar"><span style="width:{{ $point['average'] * 10 }}%;background:#3b6fd4;"></span></span></td><td>{{ $number($point['average']) }}</td></tr>
                            @empty
                                <tr><td class="text-muted">No finalised reviews yet.</td></tr>
                            @endforelse
                        </table>
                    </div>
                </div>
            </div>

            <div class="pa-part">QUALITATIVE: THE WORDS</div>
            <div class="row">
                <div class="col-lg-6">
                    <div class="pa-box">
                        <div class="pa-title">Skill gaps raised</div>
                        <table class="table table-sm mb-0">
                            @forelse($data['skills'] as $skill => $count)
                                <tr><td>{{ $skill }}</td><td><span class="pa-bar"><span style="width:{{ $count / max(1, $data['skills']->max()) * 100 }}%;background:#3b6fd4;"></span></span></td><td>{{ $count }}</td></tr>
                            @empty
                                <tr><td class="text-muted">No skill area has been ticked. Tick them at the meeting or on an employee's analysis.</td></tr>
                            @endforelse
                        </table>
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="pa-box">
                        <div class="pa-title">Follow-up</div>
                        <table class="table table-sm mb-0">
                            <tr><td>Training needs raised</td><td><strong>{{ $data['training']['total'] }}</strong></td></tr>
                            <tr><td>Approved by the committee</td><td><strong>{{ $data['training']['approved'] }}</strong></td></tr>
                            <tr><td>Training done</td><td><strong>{{ $data['training']['done'] }}</strong> <span class="small text-muted">({{ $share($data['training']['done'], $data['training']['total']) }})</span></td></tr>
                            <tr><td>Goals from the previous cycle assessed</td><td><strong>{{ $data['goals']['assessed'] }} of {{ $data['goals']['set'] }}</strong></td></tr>
                            @if($data['goals']['assessed'])
                                <tr><td>Met, partly, not met</td><td><strong>{{ $data['goals']['met'] }}%, {{ $data['goals']['partly'] }}%, {{ $data['goals']['not_met'] }}%</strong></td></tr>
                            @endif
                        </table>
                    </div>
                </div>
            </div>

            <div class="pa-box" id="analysis-note">
                <div class="pa-title">HR's analysis for management <span class="small text-muted fw-normal">({{ $data['cycle']->name }}, all departments)</span></div>
                <form method="POST" action="{{ route('performance.analysis.note') }}" class="no-print">
                    @csrf
                    <input type="hidden" name="cycle" value="{{ $data['cycle']->id }}">
                    <textarea class="form-control" name="management_analysis" rows="5" maxlength="8000" placeholder="What changed, where the weak spots are and what is proposed">{{ $data['cycle']->management_analysis }}</textarea>
                    <button type="submit" class="btn btn-primary mt-2">Save the analysis</button>
                </form>
                <div class="d-none d-print-block"><div class="pa-quote">{{ $data['cycle']->management_analysis ?: 'Not written.' }}</div></div>
            </div>
        @endif

        <div class="pa-box no-print">
            <details>
                <summary class="pa-title mb-0">Performance levels and skill areas</summary>
                <form method="POST" action="{{ route('performance.analysis.settings') }}" class="mt-2">
                    @csrf
                    <div class="small text-muted mb-1">The lowest score of each level. Anything below the last one is Poor.</div>
                    <div class="row g-2 mb-2">
                        @foreach($levels as $key => $level)
                            @continue($key === 'poor')
                            <div class="col-md-3"><label class="form-label small" for="level_{{ $key }}">{{ $level['label'] }}</label><input type="number" step="0.1" min="0.1" max="10" class="form-control form-control-sm" id="level_{{ $key }}" name="levels[{{ $key }}]" value="{{ $level['min'] }}" required></div>
                        @endforeach
                    </div>
                    <label class="form-label small" for="skill_areas">Skill areas to tick at the meeting, one per line</label>
                    <textarea class="form-control" id="skill_areas" name="skill_areas" rows="8" required>{{ implode("\n", $skillAreas) }}</textarea>
                    <button type="submit" class="btn btn-outline-primary btn-sm mt-2">Save</button>
                </form>
            </details>
        </div>
    </div>
</div>
@endsection
