@php
    $riskTabs = [
        ['risk.scorecard', 'Scorecard'],
        ['risk.checklist', 'Compliance checklist'],
        ['risk.targets', 'Targets and definitions'],
        ['risk.finance', 'Finance inputs'],
        ['risk.exits', 'Exit dates'],
    ];
@endphp
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
    @foreach($riskTabs as [$route, $label])
        <li class="nav-item"><a class="nav-link py-1 {{ request()->routeIs($route) || ($route === 'risk.scorecard' && request()->routeIs('risk.metric')) ? 'active' : '' }}" href="{{ route($route) }}">{{ $label }}</a></li>
    @endforeach
</ul>
