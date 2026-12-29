@php($d = $c->details)
<tr>
    @if($kind==='claim')
        <td><strong>{{ $d['reference'] }}</strong><small>{{ $d['paid_on'] }} · {{ $c->reference }}</small></td>
        <td>{{ $amount($d['amount']) }}</td>
        <td>{{ $d['wrong_code'] }}<small>{{ $d['original_property'] }}</small></td>
        <td>{{ $c->unit }}<small>{{ $c->property }}</small></td>
        <td>{{ $c->tenant }}</td><td>{{ $c->verification }}</td>
    @elseif($kind==='movement')
        <td><strong>{{ $c->tenant }}</strong><small>{{ $c->reference }}</small></td>
        <td>{{ $c->property }}<small>{{ $c->unit }}</small></td>
        <td>{{ $c->destinationProperty }}<small>{{ $c->destination }}</small></td>
        <td>{{ $amount($d['rent'] ?? null) }}</td><td>{{ $amount($d['new_rent'] ?? null) }}</td><td>{{ $amount($d['arrears']) }}</td>
    @elseif($kind==='rent')
        <td><strong>{{ $c->property }}</strong><small>{{ $c->unit }} · {{ $c->reference }}</small></td>
        <td>{{ $c->tenant }}</td>
        <td>{{ $amount($d['rent']) }}</td><td><strong>{{ $amount($d['new_rent']) }}</strong></td>
        <td>@if(is_numeric($d['rent']) && is_numeric($d['new_rent']))
            @php($diff = $d['new_rent'] - $d['rent'])
            <span class="uc-badge {{ $diff<0?'scheduled':'completed' }}">{{ $diff>0?'+':'' }}{{ $d['rent']>0 ? number_format(100*$diff/$d['rent'],2).'%' : 'KES '.$amount($diff) }}</span>
            @else — @endif
        </td>
    @elseif($kind==='override')
        <td><strong>{{ $c->property }}</strong><small>{{ $c->unit }} · {{ $c->reference }}</small></td>
        <td>{{ $c->tenant }}</td>
        <td>{{ $d['action'] ?? '—' }}<small>Return period {{ $d['return_period'] ?? '' }}</small></td>
    @elseif($kind==='status')
        <td><strong>{{ $c->property }}</strong><small>{{ $c->unit }} · {{ $c->reference }}</small></td>
        <td>{{ $types[$d['current_type']] }}</td><td>{{ $types[$d['type']] }}</td><td>{{ $c->tenant }}</td>
    @else
        <td><strong>{{ $labels[$c->kind] }}</strong><small>{{ $c->reference }}</small></td>
        <td>{{ $c->property }} · {{ $c->unit }}@if($c->destination)<small>To {{ $c->destinationProperty }} · {{ $c->destination }}</small>@endif</td>
        <td>{{ $c->tenant }}</td>
    @endif
    @if($kind!=='claim')<td>{{ $c->date?->format('d M Y') ?? '—' }}</td>@endif
    <td><span class="uc-badge {{ $c->state }}">{{ $states[$c->state] ?? $c->stage }}</span>@if($c->state==='pending')<small>{{ $c->stage }}</small>@endif</td>
    <td><a href="{{ $c->url }}" aria-label="Open {{ $c->reference }}">Open →</a></td>
</tr>