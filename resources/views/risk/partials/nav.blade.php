@php
    $riskTabs = [
        ['risk.scorecard', 'Scorecard'],
        ['risk.checklist', 'Compliance checklist'],
        ['risk.targets', 'Targets and definitions'],
        ['risk.finance', 'Finance inputs'],
        ['risk.committee', 'Risk committee'],
    ];
@endphp
{{-- The theme's "secondary" colour is terracotta, which reads like a warning. "Needs data" must look plain grey, so these pages use their own. --}}
<style>
    .badge.bg-risk-grey { background-color: #6c757d !important; color: #fff; }
    /* Jumping from a count must not leave its target hidden under the fixed top bar; the outline shows where you landed */
    .risk-jump { scroll-margin-top: calc(var(--header-height, 54px) + 14px); }
    .risk-jump:target { outline: 3px solid #0d6efd; outline-offset: 2px; }
    .risk-count:hover, .risk-count:focus { filter: brightness(.9); }

    /* The four ranks, in the standard risk colours: green, yellow, orange, red */
    .risk-chip { display: inline-block; padding: .15rem .6rem; border-radius: 999px; font-size: .8rem; font-weight: 600; }
    .risk-chip.low { background: #2e9d5b; color: #fff; }
    .risk-chip.medium { background: #f2c200; color: #3b2f00; }
    .risk-chip.high { background: #f08a24; color: #fff; }
    .risk-chip.critical { background: #d32f2f; color: #fff; }
    .risk-chip.info { background: #17a2b8; color: #fff; }
    .risk-chip.grey { background: #6c757d; color: #fff; }
    .risk-count.low { background: #2e9d5b; color: #fff; }
    .risk-count.medium { background: #f2c200; color: #3b2f00; }
    .risk-count.high { background: #f08a24; color: #fff; }
    .risk-count.critical { background: #d32f2f; color: #fff; }
    .risk-count.info { background: #17a2b8; color: #fff; }
    .risk-count.grey { background: #6c757d; color: #fff; }

    .risk-card { border: 1px solid #dee2e6; border-left: 6px solid #adb5bd; border-radius: .375rem; padding: .75rem 1rem; margin-bottom: .5rem; background: #fff; }
    .risk-card.high { border-left-color: #f08a24; background: #fff6ec; }
    .risk-card.medium { border-left-color: #f2c200; background: #fffbe6; }
    .risk-figure { font-size: 1.5rem; font-weight: 600; line-height: 1.1; margin-bottom: .25rem; }
    .risk-working { margin-top: .4rem; font-size: .95rem; font-variant-numeric: tabular-nums; color: #343a40; }
    .risk-target { font-size: .85rem; color: #6c757d; }
    .risk-todo { margin-top: .4rem; font-size: .9rem; }

    /* A Critical risk is an alert box. It pulses slowly (about 1.5 seconds) and stays still for anyone who asked their computer for less motion. */
    .risk-alert-panel { border: 2px solid #d32f2f; border-radius: .5rem; background: #fdecea; padding: 1rem; margin-bottom: 1rem; }
    .risk-alert-card { border: 3px solid #d32f2f; border-radius: .5rem; background: #fff; margin-bottom: .75rem; overflow: hidden; animation: risk-pulse 1.5s ease-in-out infinite; }
    .risk-alert-flag { background: #d32f2f; color: #fff; font-weight: 700; letter-spacing: .03em; font-size: .85rem; padding: .35rem .75rem; display: flex; align-items: center; gap: .5rem; }
    .risk-dot { width: .7rem; height: .7rem; border-radius: 50%; background: #fff; display: inline-block; animation: risk-dot 1.5s ease-in-out infinite; }
    @keyframes risk-pulse { 0%, 100% { box-shadow: 0 0 0 0 rgba(211, 47, 47, .55); } 50% { box-shadow: 0 0 0 .55rem rgba(211, 47, 47, 0); } }
    @keyframes risk-dot { 0%, 100% { opacity: 1; } 50% { opacity: .25; } }
    @media (prefers-reduced-motion: reduce) { .risk-alert-card, .risk-dot { animation: none; } }

    .risk-plain { text-transform: none; }
    .risk-escalated { background: #eef4ff; border-left: 4px solid #3b6fd4; padding: .4rem .6rem; font-size: .9rem; }
    .risk-decision { background: #eef8f1; border-left: 4px solid #2e9d5b; padding: .4rem .6rem; font-size: .9rem; }
    .risk-row { display: flex; flex-wrap: wrap; align-items: baseline; gap: .25rem 1rem; padding: .4rem 0; border-bottom: 1px solid #eef0f2; }
    .risk-row:last-child { border-bottom: 0; }
</style>
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
    @foreach($riskTabs as [$route, $label])
        <li class="nav-item"><a class="nav-link py-1 {{ request()->routeIs($route) || ($route === 'risk.scorecard' && request()->routeIs('risk.metric')) ? 'active' : '' }}" href="{{ route($route) }}">{{ $label }}</a></li>
    @endforeach
</ul>
