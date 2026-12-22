@extends('layouts.main')
@section('content')
@php
    $chip = fn (?array $level) => $level ? '<span class="pa-chip" style="background:' . $level['colour'] . ';color:' . $level['text'] . ';">' . e($level['label']) . '</span>' : '<span class="text-muted">-</span>';
    $number = fn ($value, int $places = 2) => $value === null ? '-' : number_format($value, $places);
    $signed = fn ($value) => $value === null ? '-' : ($value > 0 ? '+' : '') . number_format($value, 2);
    $short = fn ($value) => rtrim(rtrim(number_format($value, 2), '0'), '.');
    $barColour = fn ($rating) => $rating >= 7 ? '#2e9d5b' : ($rating >= 5.5 ? '#f2c200' : '#f08a24');
    $flags = ['good' => ['Good', '#2e9d5b', '#fff'], 'watch' => ['Watch', '#f2c200', '#3b2f00'], 'concern' => ['Concern', '#f08a24', '#fff']];
    $voices = ['Employee' => '', 'Supervisor' => 'is-supervisor', 'HR' => 'is-hr'];
    $weakestOne = $weakest->first();
    $name = (string) $review->staff?->full_names;
    $initials = collect(preg_split('/\s+/', trim($name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    $scale = collect($levels)->sortBy('min')->values(); // lowest first, for the scale bar
    $next = $score === null ? null : $scale->first(fn ($step) => $step['min'] > $score);
    $selfGap = $selfScore !== null && $score !== null ? round($selfScore - $score, 2) : null;
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid pa">
        @include('hr.performance.analysis._style')

        <div class="pa-box pa-hero">
            <div class="pa-avatar" aria-hidden="true">{{ $initials }}</div>
            <div class="pa-hero-text">
                <div class="pa-kicker">Performance analysis</div>
                <div class="pa-name">{{ $name }}</div>
                <div class="pa-meta">
                    @if($review->position_name)<span>{{ $review->position_name }}</span>@endif
                    @if($supervisorName)<span>Supervisor: {{ $supervisorName }}</span>@endif
                    <span>{{ $review->cycle?->name }} ({{ $review->cycle?->period_start?->format('d M Y') }} to {{ $review->cycle?->period_end?->format('d M Y') }})</span>
                    <span class="pa-done">Finalised</span>
                </div>
            </div>
            <div class="pa-actions no-print">
                <a href="{{ route('performance.review', $review->id) }}" class="btn btn-light btn-sm">Back to the review</a>
                <a href="{{ route('performance.analysis.review.pdf', $review->id) }}" class="btn btn-primary btn-sm">Download PDF</a>
                <button type="button" class="btn btn-outline-primary btn-sm" onclick="window.print()">Print</button>
            </div>
        </div>

        <div class="pa-summary">
            <div class="pa-tile pa-center">
                <div class="pa-label">Final score</div>
                <div class="pa-ring" role="img" aria-label="Final score {{ $number($score) }} / 10" style="background:conic-gradient({{ $level['colour'] ?? '#e9ecef' }} {{ ($score ?? 0) * 10 }}%, #e9ecef 0);">
                    <div><strong>{{ $number($score) }}</strong><span>out of 10</span></div>
                </div>
            </div>

            <div class="pa-tile">
                <div class="pa-label">Performance level</div>
                <div class="pa-level">{!! $chip($level) !!}</div>
                @if($score !== null)
                    <div class="pa-scale">
                        <div class="pa-scale-bar">
                            @foreach($scale as $i => $step)
                                <span title="{{ $step['label'] }}: from {{ $short($step['min']) }}" style="width:{{ (($scale[$i + 1]['min'] ?? 10) - $step['min']) * 10 }}%;background:{{ $step['colour'] }};opacity:{{ $step['label'] === ($level['label'] ?? null) ? 1 : .3 }};"></span>
                            @endforeach
                        </div>
                        <i class="pa-scale-mark" style="left:{{ max(1, min(99, $score * 10)) }}%;"></i>
                        @foreach($scale->skip(1) as $step)<small class="pa-scale-tick" style="left:{{ $step['min'] * 10 }}%;">{{ $short($step['min']) }}</small>@endforeach
                    </div>
                    <div class="pa-sub">{{ $next ? $number($next['min'] - $score) . ' more reaches ' . $next['label'] : 'The highest level' }}</div>
                @endif
            </div>

            <div class="pa-tile">
                <div class="pa-label">Change since last cycle</div>
                @if($change === null)
                    <div class="pa-value pa-muted">First review</div>
                    <div class="pa-sub">Nothing earlier to compare with</div>
                @else
                    <div class="pa-value" style="color:{{ $change > 0 ? '#2e7d4f' : ($change < 0 ? '#c2410c' : '#495057') }};">{!! $change > 0 ? '&#9650;' : ($change < 0 ? '&#9660;' : '&#9644;') !!} {{ $signed($change) }}</div>
                    <div class="pa-sub">Last cycle: {{ $number($previousScore) }}</div>
                @endif
            </div>

            <div class="pa-tile">
                <div class="pa-label">Self rating against final</div>
                <div class="pa-value">{{ $signed($selfGap) }}</div>
                @if($selfGap !== null)<div class="pa-sub">{{ $selfGap > 0 ? 'Higher than the final score' : ($selfGap < 0 ? 'Lower than the final score' : 'Same as the final score') }}</div>@endif
                <div class="pa-sub">Self {{ $number($selfScore) }} &middot; Supervisor {{ $number($supervisorScore) }}</div>
            </div>
        </div>

        <nav class="pa-nav no-print" aria-label="Parts of this page">
            <a href="#numbers">The numbers</a>
            <a href="#words">The words</a>
            <a href="#follow-ups">Goals and training</a>
            @if($canAnalyse)<a href="#hr-analysis">HR's analysis</a>@endif
        </nav>

        <div class="pa-part" id="numbers">QUANTITATIVE: THE NUMBERS</div>
        <div class="pa-box">
            <div class="pa-head">
                <div class="pa-title">Rating per criterion</div>
                <div class="pa-sub">Final bar: green from 7, yellow from 5.5, orange below</div>
            </div>
            @foreach($criteria as $row)
                <div class="pa-crit">
                    <div class="pa-crit-name">{{ $row['name'] }}<span>Weight {{ $short($row['weight']) }}</span></div>
                    <div class="pa-crit-bars">
                        @foreach(['self' => ['Self', '#b9c3d3'], 'supervisor' => ['Supervisor', '#5c83cf'], 'hr' => ['Final', $row['hr'] === null ? '#e9ecef' : $barColour($row['hr'])]] as $key => [$label, $colour])
                            <div class="pa-line {{ $key === 'hr' ? 'is-final' : '' }}">
                                <span class="pa-line-label">{{ $label }}</span>
                                <span class="pa-track"><span style="width:{{ ($row[$key] ?? 0) * 10 }}%;background:{{ $colour }};"></span></span>
                                <span class="pa-line-value">{{ $row[$key] ?? '-' }}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="pa-crit-gap">
                        @if($row['gap'] === null)
                            <span class="pa-gap">-</span>
                        @elseif($row['gap'] === 0)
                            <span class="pa-gap">Self agrees</span>
                        @else
                            <span class="pa-gap {{ $row['gap'] > 0 ? 'is-over' : 'is-under' }}" title="Self rating minus the final rating">Self {{ $row['gap'] > 0 ? '+' : '' }}{{ $row['gap'] }}</span>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        <div class="row">
            @if($records)
                <div class="col-lg-6">
                    <div class="pa-box">
                        <div class="pa-title">Attendance and leave records</div>
                        <div class="pa-sub mb-2">For reference. They do not change the score.</div>
                        <div class="pa-records">
                            @foreach($records as $record)
                                @php $flag = $flags[$record['flag'] ?? ''] ?? null; @endphp
                                <div class="pa-record" style="border-left-color:{{ $flag[1] ?? '#cbd5e1' }};" title="{{ $record['note'] ?? '' }}">
                                    <div class="pa-label">{{ $record['label'] }}</div>
                                    <div class="pa-record-value {{ ($record['value'] ?? null) === null ? 'is-empty' : '' }}">{{ $record['display'] ?? $record['value'] ?? '-' }}</div>
                                    @if($flag)<span class="pa-chip" style="background:{{ $flag[1] }};color:{{ $flag[2] }};">{{ $flag[0] }}</span>@endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
            <div class="{{ $records ? 'col-lg-6' : 'col-12' }}">
                <div class="pa-box">
                    <div class="pa-title">Trend</div>
                    @foreach($trend as $point)
                        <div class="pa-trend {{ $loop->last ? 'is-current' : '' }}">
                            <div class="pa-trend-top">
                                <div class="pa-trend-name">{{ $point['cycle'] }}</div>
                                <div class="pa-trend-score"><strong>{{ $number($point['score']) }}</strong>{!! $chip($point['level']) !!}</div>
                            </div>
                            <span class="pa-track"><span style="width:{{ ($point['score'] ?? 0) * 10 }}%;background:{{ $loop->last ? '#3b6fd4' : '#a9bbe0' }};"></span></span>
                        </div>
                    @endforeach
                    @if($trend->count() < 2)<div class="pa-sub">The trend grows as more cycles are finalised.</div>@endif
                </div>
                <div class="pa-box">
                    <div class="pa-title">Strongest and weakest</div>
                    <div class="pa-duo">
                        @foreach(['Strengths' => [$strengths, 'is-good'], 'To improve' => [$weakest, 'is-improve']] as $heading => [$rows, $tone])
                            <div class="pa-side {{ $tone }}">
                                <div class="pa-side-title">{{ $heading }}</div>
                                @forelse($rows as $row)<div class="pa-side-row"><span>{{ $row['name'] }}</span><strong>{{ $row['hr'] }}</strong></div>@empty<div class="text-muted">-</div>@endforelse
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        <div class="pa-part" id="words">QUALITATIVE: THE WORDS</div>
        <div class="row">
            <div class="col-lg-6">
                <div class="pa-box">
                    <div class="pa-title">Comments @if($weakestOne) on the weakest criterion: {{ $weakestOne['name'] }} @endif</div>
                    @php $commented = $criteria->filter(fn ($row) => $row['comments']); @endphp
                    @if($weakestOne)
                        @forelse($weakestOne['comments'] as $who => $comment)
                            <div class="pa-say {{ $voices[$who] ?? '' }}"><span class="pa-who">{{ $who }}</span><div class="pa-say-text">{{ $comment }}</div></div>
                        @empty
                            <div class="pa-sub">No comment was written on it.</div>
                        @endforelse
                    @elseif(!$summaries && $commented->isEmpty())
                        <div class="pa-sub">No comments were written.</div>
                    @endif
                    @if($summaries)
                        <div class="pa-subtitle">Overall</div>
                        @foreach($summaries as $who => $comment)<div class="pa-say {{ $voices[$who] ?? '' }}"><span class="pa-who">{{ $who }}</span><div class="pa-say-text">{{ $comment }}</div></div>@endforeach
                    @endif
                    @if($commented->isNotEmpty())
                        <details class="pa-more">
                            <summary>All comments, criterion by criterion</summary>
                            @foreach($commented as $row)
                                <div class="pa-subtitle">{{ $row['name'] }}</div>
                                @foreach($row['comments'] as $who => $comment)<div class="pa-say {{ $voices[$who] ?? '' }}"><span class="pa-who">{{ $who }}</span><div class="pa-say-text">{{ $comment }}</div></div>@endforeach
                            @endforeach
                        </details>
                    @endif
                </div>

                <div class="pa-box">
                    <div class="pa-title">Joint meeting</div>
                    <div class="pa-say"><span class="pa-who">Feedback given</span><div class="pa-say-text">{{ $meeting['feedback'] ?: 'Not recorded.' }}</div></div>
                    <div class="pa-say"><span class="pa-who">Skill gaps</span><div class="pa-say-text">{{ $meeting['skill_gaps'] ?: 'None written.' }}</div></div>
                    @foreach($meeting['extras'] as $extra)<div class="pa-say"><span class="pa-who">{{ $extra['title'] }}</span><div class="pa-say-text">{{ $extra['notes'] }}</div></div>@endforeach
                    <div id="skills">
                        <div class="pa-subtitle">Skill areas with a gap</div>
                        @if($canEdit)
                            <form method="POST" action="{{ route('performance.analysis.skills', $review->id) }}" class="no-print">
                                @csrf
                                <div class="pa-pills">
                                    @foreach($skillAreas as $i => $skill)
                                        <span class="pa-pick"><input type="checkbox" name="skills[]" value="{{ $skill }}" id="skill{{ $i }}" @checked(in_array($skill, $skills, true))><label class="pa-pill" for="skill{{ $i }}">{{ $skill }}</label></span>
                                    @endforeach
                                </div>
                                <button type="submit" class="btn btn-outline-primary btn-sm mt-2">Save the skill areas</button>
                            </form>
                        @endif
                        <div class="{{ $canEdit ? 'd-none d-print-block' : '' }}">
                            @forelse($skills as $skill)<span class="pa-tag">{{ $skill }}</span>@empty<span class="pa-sub">None ticked.</span>@endforelse
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="pa-box" id="follow-ups">
                    <div class="pa-title">Last cycle's goals</div>
                    @if($lastGoals->isNotEmpty())
                        <div class="pa-sub mb-1">Set in {{ $lastReview->cycle?->name }}.</div>
                        @include('hr.performance.analysis._follow-ups', ['rows' => $lastGoals, 'kind' => 'goal', 'review' => $review, 'canEdit' => $canEdit])
                    @else
                        <div class="pa-empty">No goals from an earlier cycle. They appear here from the second cycle on.</div>
                    @endif
                </div>

                <div class="pa-box">
                    <div class="pa-title">Training needs</div>
                    @if($training->isNotEmpty())
                        <div class="pa-sub mb-1">{{ $training->first()['approved'] ? 'Approved by the committee.' : 'Not marked as approved by the committee.' }}</div>
                        @include('hr.performance.analysis._follow-ups', ['rows' => $training, 'kind' => 'training', 'review' => $review, 'canEdit' => $canEdit])
                    @else
                        <div class="pa-empty">No training need was written at the meeting.</div>
                    @endif
                </div>

                <div class="pa-box">
                    <div class="pa-title">Goals for the next cycle</div>
                    @forelse($goals as $goal)<div class="pa-goal"><span>{{ $loop->iteration }}</span><div>{{ $goal['text'] }}</div></div>@empty<div class="pa-empty">No goals were written at the meeting.</div>@endforelse
                </div>

                @if($appeal)
                    <div class="pa-box">
                        <div class="pa-title">Appeal</div>
                        <div class="small">Decision: <strong>{{ ucfirst(str_replace('_', ' ', $appeal->outcome)) }}</strong>. {{ $appeal->decision_reason }}</div>
                    </div>
                @endif
            </div>
        </div>

        @if($canAnalyse)
            <div class="pa-box pa-hr" id="hr-analysis">
                <div class="pa-head">
                    <div class="pa-title">HR's analysis and recommendation</div>
                    <div class="pa-sub">Seen by HR only.</div>
                </div>
                <form method="POST" action="{{ route('performance.analysis.hr', $review->id) }}" class="no-print">
                    @csrf
                    <textarea class="form-control" name="hr_analysis" rows="4" maxlength="4000" aria-label="HR's analysis" placeholder="What the numbers and the words add up to">{{ $hrAnalysis }}</textarea>
                    <div class="pa-subtitle">Recommendation</div>
                    <div class="pa-pills" role="radiogroup" aria-label="Recommendation">
                        @foreach(['' => 'None yet'] + \App\Services\Performance\PerformanceAnalysis::RECOMMENDATIONS as $value => $label)
                            <span class="pa-pick"><input type="radio" name="recommendation" value="{{ $value }}" id="recommendation-{{ $value ?: 'none' }}" @checked((string) $recommendation === (string) $value)><label class="pa-pill" for="recommendation-{{ $value ?: 'none' }}">{{ $label }}</label></span>
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary mt-3">Save the analysis</button>
                </form>
                <div class="d-none d-print-block">
                    <div class="pa-say"><div class="pa-say-text">{{ $hrAnalysis ?: 'Not written.' }}</div></div>
                    <div class="small">Recommendation: <strong>{{ \App\Services\Performance\PerformanceAnalysis::RECOMMENDATIONS[$recommendation] ?? '-' }}</strong></div>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
