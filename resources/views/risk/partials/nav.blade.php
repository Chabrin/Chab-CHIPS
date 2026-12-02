@php
    $riskTabs = [
        ['risk.scorecard', 'Scorecard'],
        ['risk.checklist', 'Compliance checklist'],
        ['risk.targets', 'Targets and definitions'],
        ['risk.finance', 'Finance inputs'],
        ['risk.exits', 'Exit dates'],
    ];
@endphp
{{-- The theme's "secondary" colour is terracotta, which reads like a warning. "Needs data" must look plain grey, so these pages use their own. --}}
<style>
    .badge.bg-risk-grey { background-color: #6c757d !important; color: #fff; }
    /* Jumping from a count must not leave its target hidden under the fixed top bar; the outline shows where you landed */
    .risk-jump { scroll-margin-top: calc(var(--header-height, 54px) + 14px); }
    .risk-jump:target { outline: 3px solid #0d6efd; outline-offset: 2px; }
    .risk-count:hover, .risk-count:focus { filter: brightness(.9); }
</style>
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
    @foreach($riskTabs as [$route, $label])
        <li class="nav-item"><a class="nav-link py-1 {{ request()->routeIs($route) || ($route === 'risk.scorecard' && request()->routeIs('risk.metric')) ? 'active' : '' }}" href="{{ route($route) }}">{{ $label }}</a></li>
    @endforeach
</ul>
