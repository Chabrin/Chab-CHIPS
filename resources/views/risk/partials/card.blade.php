{{--
    One measure as a card: critical (an alert box), high or medium. Low and "for information" measures are rows in a list instead.
    Needs: $metric, $period, $saved, $savedMonth, $groupNames. The words are kept to a few lines; the rest is behind Details.
--}}
@use('App\Services\Risk\RiskRank')
@php
    $rank = $metric['rank'];
    $critical = $rank === RiskRank::CRITICAL;
    $parts = explode(' (', (string) $metric['display'], 2);
    $headline = $parts[0];
    $inBrackets = isset($parts[1]) ? '(' . $parts[1] : '';
    $firstSentence = fn ($text) => trim((string) (preg_split('/(?<=[.!?])\s/', trim((string) $text))[0] ?? ''));
    $previous = $saved->get($metric['key']);
    $previousDisplay = $previous ? (json_decode($previous->detail, true)['display'] ?? '') : null;
    $statusWords = ['green' => 'Low', 'amber' => 'Medium or High', 'red' => 'Critical', 'info' => 'For information', 'grey' => 'Needs data'];
    // A card that is red although its figure looks fine (a small team over its limit) says why on its face
    $escalation = $critical ? ($escalations ?? collect())->get($metric['key']) : null;
    $canChange = $canChange ?? false;
    $isSecretary = $isSecretary ?? false;
    $secretaryName = $secretaryName ?? null;
    $why = $critical && $metric['note'] && str_contains((string) $metric['note'], 'Teams over the team limit') ? $firstSentence($metric['note']) : '';
@endphp
<div class="{{ $critical ? 'risk-alert-card' : 'risk-card ' . $rank }} risk-jump" id="metric-{{ $metric['key'] }}">
    @if($critical)
        <div class="risk-alert-flag"><span class="risk-dot"></span> CRITICAL: ESCALATE TO THE RISK COMMITTEE</div>
    @endif
    <div class="{{ $critical ? 'p-3' : '' }}">
        <div class="d-flex flex-wrap align-items-start gap-3">
            <div class="flex-grow-1" style="min-width:240px;">
                <div class="fw-semibold fs-5 metric-name">{{ $metric['name'] }}</div>
                <div>{{ $metric['question'] }}</div>
            </div>
            <div class="text-end">
                <div class="risk-figure">{{ $headline }}</div>
                <span class="risk-chip {{ $rank }}">{{ RiskRank::LABELS[$rank] }}</span>
            </div>
        </div>
        @if($metric['working'])<div class="risk-working" title="How the figure is worked out, with the real numbers">{{ $metric['working'] }}</div>@endif
        @if($metric['target_line'])<div class="risk-target">{{ $metric['target_line'] }}</div>@endif
        @if($why)<div class="small mt-1"><strong>Why:</strong> {{ $why }}</div>@endif
        <div class="risk-todo">
            @if($critical)
                <strong>To do:</strong> {{ $metric['action'] }}
            @elseif($rank === RiskRank::HIGH)
                <strong>{{ RiskRank::ACTIONS[RiskRank::HIGH] }}</strong> {{ $firstSentence($metric['action']) }}
            @else
                <strong>{{ RiskRank::ACTIONS[RiskRank::MEDIUM] }}</strong>
            @endif
        </div>
        @if($critical)
            <div class="mt-2"@if($escalation) id="escalation-{{ $escalation->id }}"@endif>
                @if($escalation)
                    @if($escalation->isOpen())
                        <div class="risk-escalated"><strong>Escalated</strong> to the Risk Committee on {{ $escalation->escalated_at->format('d M Y') }} by {{ $escalation->escalated_by_name ?: 'someone' }}. Waiting for the committee's decision.
                            @if(!$isSecretary)<div class="small">{{ $secretaryName ? 'Only ' . $secretaryName . ', the committee secretary, writes down the decision.' : 'No committee secretary has been chosen yet, so nobody can write down the decision. Choose one on the Risk committee tab.' }}</div>@endif
                        </div>
                    @else
                        <div class="risk-decision">
                            <strong>Committee decision</strong> ({{ $escalation->decided_at?->format('d M Y') }}, written down by {{ $escalation->decided_by_name ?: 'HR' }}):
                            <div style="white-space:pre-line;">{{ $escalation->decision_note }}</div>
                            <div class="small text-muted">Escalated on {{ $escalation->escalated_at->format('d M Y') }} by {{ $escalation->escalated_by_name ?: 'someone' }}.</div>
                            @include('risk.partials.decision-history', ['escalation' => $escalation])
                        </div>
                    @endif
                @endif
                @if(($canChange && (!$escalation || !$escalation->isOpen())) || ($escalation && $isSecretary))
                    <div class="d-flex flex-wrap align-items-start gap-2 mt-2">
                        @if($canChange && (!$escalation || !$escalation->isOpen()))
                            <form method="POST" action="{{ route('risk.escalate') }}" onsubmit="return confirm('Escalate this risk to the Risk Committee now? The committee, HR and the Directors are told on the bell.');">
                                @csrf
                                <input type="hidden" name="metric" value="{{ $metric['key'] }}">
                                @foreach($period->query() as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                <button type="submit" class="btn btn-danger btn-sm">{{ $escalation ? 'Escalate again' : 'Escalate to the Risk Committee' }}</button>
                            </form>
                        @endif
                        @if($escalation && $isSecretary)
                            <details class="small flex-grow-1">
                                <summary>{{ $escalation->isOpen() ? 'Write down the decision' : 'Amend the decision' }}</summary>
                                @include('risk.partials.decision-form', ['escalation' => $escalation])
                            </details>
                        @endif
                    </div>
                @endif
            </div>
        @endif
        <div class="d-flex flex-wrap align-items-start gap-2 mt-2">
            <details class="small flex-grow-1">
                <summary>Details</summary>
                <div class="mt-1">
                    <div class="text-muted">{{ $groupNames[$metric['group']] ?? '' }}</div>
                    @if($metric['plain'])<div>{{ $metric['plain'] }}</div>@endif
                    @if($inBrackets)<div><strong>This figure:</strong> {{ $headline }} {{ $inBrackets }}</div>@endif
                    @if($metric['note'])<div class="text-muted">{{ $metric['note'] }}</div>@endif
                    <div><strong>Formula:</strong> {{ $metric['formula'] }}</div>
                    <div><strong>Measured as:</strong> {{ $metric['judged_on'] }}</div>
                    <div><strong>Target:</strong> {{ $metric['target_now'] }}@if($metric['custom_target']) <span class="badge bg-light text-dark border">changed</span>@endif</div>
                    @if($metric['formula_note'])<div class="text-warning-emphasis"><strong>Formula note:</strong> {{ $metric['formula_note'] }}</div>@endif
                    @if($metric['action'])<div><strong>What to do, in full:</strong> {{ $metric['action'] }}</div>@endif
                    <div><strong>{{ $savedMonth }} (saved):</strong>
                        @if($previous)<span class="badge bg-secondary">{{ $statusWords[$previous->status] ?? $previous->status }}</span> {{ $previousDisplay }}
                        @else <span class="text-muted">not saved yet</span>@endif
                    </div>
                </div>
            </details>
            @if($metric['drill'] && $metric['value'] !== null)<a href="{{ route('risk.metric', ['key' => $metric['key']] + $period->query()) }}" class="btn btn-outline-primary btn-sm py-0">See who</a>@endif
        </div>
    </div>
</div>
