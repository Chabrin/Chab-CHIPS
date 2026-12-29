@extends('layouts.main')
@section('content')
<div class="page-body uc"><div class="container-fluid">
@php
    $labels = \App\Models\UnitChange::LABELS;
    $types = \App\Models\UnitChange::TYPES;
    $icons = ['rent'=>'trending-up','movement'=>'move','status'=>'home','claim'=>'receipt','override'=>'list',''=>'list'];
    $states = ['pending'=>'Pending','scheduled'=>'Scheduled','completed'=>'Applied','blocked'=>'Blocked',
        'returned'=>'Returned','rejected'=>'Rejected','cancelled'=>'Cancelled','recorded'=>'Recorded'];
    $amount = fn($n) => is_numeric($n) ? number_format($n,2) : '—';
@endphp
    @include('property.unit-changes.shared')
    @include('property.unit-changes.messages')
    @php
        $title = $labels[$kind] ?? 'Unit Change Approvals';
        // A threshold override is asked for on the return itself, so its register has no create button.
        $create = $create && $kind !== 'override';
        $createLabel = $kind && $kind !== 'override' ? \App\Models\UnitChange::createLabel($kind) : null;
        $descriptions = [
            'rent'=>'Review changes to monthly rent and track when they take effect.',
            'movement'=>'Track transfers between units, including moves to another property.',
            'status'=>'Assign a unit to an owner or caretaker, or return it to normal rental.',
            'claim'=>'Trace payments posted to the wrong unit and follow each correction.',
            'override'=>'Requests to pay or hold back a rent line of a draft return, against the 85% rule. They are asked for on the return itself.',
            ''=>'Review requests and follow their progress through approval.'
        ];
        $columns = match($kind) {
            'rent'=>['Property / unit','Tenant','Current rent','New rent','Change','Effective date'],
            'movement'=>['Tenant','From','To','Old rent','New rent','Arrears','Move date'],
            'status'=>['Property / unit','Current use','Requested use','Occupant','Effective date'],
            'claim'=>['Transaction','Amount','Code on slip','Correct code','Tenant','Verification'],
            'override'=>['Property / unit','Tenant','Decision asked','Effective date'],
            default=>['Request','Property / unit','Tenant or occupant','Effective date']
        };
        $filtered = count(array_filter($filters, fn($value) => filled($value))) > 0;
        $state = $filters['state'] ?? '';
        $name = ['rent'=>'rent reviews','movement'=>'tenant movements','claim'=>'wrong code claims','status'=>'owner or caretaker requests','override'=>'threshold overrides',''=>'requests'][$kind];
    @endphp
    <div class="uc-head">
        <div class="uc-title">
            <span class="uc-mark"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-{{ $icons[$kind] }}"/></svg></span>
            <div><h1>{{ $title }}</h1><p>{{ $descriptions[$kind] }}</p></div>
        </div>
        <div class="uc-actions">
            @if($rentRoles)
            <button type="button" class="btn uc-gear" onclick="document.getElementById('uc-settings-dialog').showModal()" aria-label="Rent review settings" title="Rent review reminders and cancellation"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-settings"/></svg></button>
            @endif
            @if($kind && $create)<a class="btn btn-primary" href="{{ route('unit-changes.create',$kind) }}"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-plus"/></svg>{{ $createLabel }}</a>@endif
        </div>
    </div>
    @if($rentRoles) @include('property.unit-changes.rent-settings') @endif
    <div class="uc-panel uc-metrics" aria-label="Filter by approval status">
        @foreach(['pending'=>'clock','scheduled'=>'calendar','completed'=>'check','rejected'=>'cross'] as $key=>$icon)
        <a href="{{ request()->fullUrlWithQuery(['state'=>$key===$state ? null : $key,'page'=>null]) }}" class="uc-metric {{ $key }}" @if($state===$key) aria-current="true" @endif>
            <span class="uc-mark"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-{{ $icon }}"/></svg></span>
            <span>{{ $states[$key] }}<strong>{{ number_format($counts[$key] ?? 0) }}</strong></span>
        </a>
        @endforeach
    </div>
    <section class="uc-panel uc-register">
        <form method="get" class="uc-tools">
            <div class="uc-search"><label for="uc-search-box">Search</label><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-search"/></svg>
                <input id="uc-search-box" class="form-control" type="search" name="q" maxlength="150" value="{{ $filters['q'] ?? '' }}" placeholder="{{ $kind==='claim'?'Transaction, tenant or code':($kind==='status'?'Occupant, unit or reference':'Tenant, unit or reference') }}">
            </div>
            @unless($kind)
            <div><label for="uc-process">Process</label><select id="uc-process" name="process" class="form-select"><option value="">All processes</option>
                @foreach($labels as $key=>$label)<option value="{{ $key }}" @selected(($filters['process'] ?? '')===$key)>{{ $label }}</option>@endforeach
            </select></div>
            @endunless
            <div><label for="uc-house">{{ $kind==='movement'?'From property':'Property' }}</label>
                <select name="property" id="uc-house" class="form-select" data-search>
                    <option value="">All properties</option>
                    @foreach($properties as $p)<option value="{{ $p->id }}" @selected(($filters['property'] ?? '')==$p->id)>{{ $p->property_name }} {{ $p->reference_number }}</option>@endforeach
                </select>
            </div>
            <div><label for="uc-month">{{ $kind==='claim'?'Request month':'Effective month' }}</label><input type="month" id="uc-month" name="month" class="form-control" value="{{ $filters['month'] ?? '' }}"></div>
            <div><label for="uc-state">Approval status</label>
                <select name="state" id="uc-state" class="form-select"><option value="">All statuses</option>
                    @foreach($states as $key=>$label)<option value="{{ $key }}" @selected($state===$key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="uc-actions"><button class="btn uc-secondary"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-filter"/></svg>Filter</button>
                @if($filtered)<a href="{{ url()->current() }}">Reset</a>@endif
            </div>
        </form>
        <div class="table-responsive">
            <table class="table align-middle" aria-label="{{ $title }}">
                <thead><tr>@foreach($columns as $column)<th scope="col">{{ $column }}@if(in_array($column,['Old rent','New rent','Current rent','Arrears','Amount'])) <small>(KES)</small>@endif</th>@endforeach<th>Approval</th><th></th></tr></thead>
                <tbody>
                @foreach($changes as $c)
                    @include('property.unit-changes.row')
                @endforeach
                </tbody>
            </table>
        </div>
        @if(!$changes->count())
        <div class="uc-empty">
            <svg class="uc-art" aria-hidden="true" viewBox="0 0 160 100">
                <ellipse cx="80" cy="91" rx="61" ry="4" fill="#e9f1fa"/>
                <circle cx="80" cy="50" r="46" fill="#eef6ff"/>
                <g stroke="#accdec" fill="#d9ebff" stroke-width="1.5"><path d="M30 87V34h27v53m44 0V47h29v40"/><path stroke="white" stroke-width="5" stroke-dasharray="5 5" d="M38 42v40m9-40v40m65-25v25m10-25v25"/></g>
                <path d="M53 88V18q0-5 5-5h37l14 15v60z" fill="white" stroke="#6398ce" stroke-width="2"/>
                <path d="M95 13v15h14M64 67h31m-31 9h19" stroke="#99bfe3" stroke-width="2.5" fill="none"/>
                <svg x="65" y="30" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2674bc" stroke-width="2"><use href="#uc-{{ $filtered?'search':$icons[$kind] }}"/></svg>
                <circle cx="109" cy="76" r="15" fill="#216ab2"/><svg x="100" y="67" width="18" height="18" viewBox="0 0 24 24" stroke="white" stroke-width="2" fill="none"><use href="#uc-{{ $filtered?'search':($kind && $create?'plus':'check') }}"/></svg>
            </svg>
            <h2>{{ $filtered?'No matching '.$name:'No '.$name.' yet' }}</h2>
            <p>{{ $filtered?'Try a different search or clear the filters.':($kind && $create?'Select '.$createLabel.' to create your first request.':'Requests you can review will appear here.') }}</p>
        </div>
        @else
        <div class="uc-foot"><span>Showing {{ $changes->firstItem() }}–{{ $changes->lastItem() }} of {{ number_format($changes->total()) }}</span>{{ $changes->onEachSide(1)->links() }}</div>
        @endif
    </section>
</div></div>
@endsection
