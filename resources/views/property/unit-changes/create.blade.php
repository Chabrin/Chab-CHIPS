@extends('layouts.main')
@section('content')
@php
    $d = $prior?->details ?? [];
    $selectedUnits = array_values((array) old('units', [$d['unit_id'] ?? '']));
    $destinationId = old('destination_id', $d['destination_id'] ?? '');
    $label = \App\Models\UnitChange::LABELS[$kind];
    $bulk = $kind==='rent' && !$prior;
    $steps = $prior?->steps ?? $version['steps'];
    $today = \App\Services\UnitChangeEffects::today();
    $section = 0;
    $instructions = [
        'movement'=>'Select the current tenancy and a vacant unit, then check the replacement lease.',
        'rent'=>'Choose active units and preview the proposed monthly rent for each tenant.',
        'status'=>'Choose an unoccupied unit and check how the new use affects billing.',
        'claim'=>'Match the payment to the slip, then select the account that should receive it.'
    ];
@endphp
<div class="page-body uc"><div class="container-fluid">
    @include('property.unit-changes.shared')
    <a class="uc-back" href="{{ \App\Models\UnitChange::registerUrl($kind) }}"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-back"/></svg>Back to {{ $label }}</a>
    <div class="uc-head"><div>
        <h1>{{ $prior ? 'Correct '.$prior->reference() : \App\Models\UnitChange::createLabel($kind) }}</h1>
        <p>{{ $instructions[$kind] }}</p>
    </div></div>
    @include('property.unit-changes.messages')
    <form method="POST" action="{{ route('unit-changes.store',$kind) }}" enctype="multipart/form-data" class="uc-grid" id="change-form">
        @csrf
        @if($prior)<input type="hidden" name="resubmit" value="{{ $prior->id }}">@endif
        <div>
            @if($kind==='claim')
            <section class="uc-panel">
                <h2><span class="uc-num">{{ ++$section }}</span>Payment on the slip</h2>
                <div class="uc-fields">
                    @foreach(['reference'=>'Slip or M-Pesa reference','paid_on'=>'Transaction date','amount'=>'Amount (KES)','wrong_code'=>'Unit code on slip'] as $key=>$title)
                    <div><label for="uc-{{ $key }}">{{ $title }}</label>
                        <input id="uc-{{ $key }}" class="form-control" type="{{ $key==='paid_on'?'date':($key==='amount'?'number':'text') }}" @if($key==='amount') step="0.01" min="0.01" @endif name="{{ $key }}" value="{{ old($key,$d[$key] ?? '') }}" required>
                    </div>
                    @endforeach
                </div>
                <p id="uc-match" role="status" class="uc-note">Enter all four details to find the payment automatically.</p>
            </section>
            @endif
            <section class="uc-panel">
                <h2><span class="uc-num">{{ ++$section }}</span>{{ ['claim'=>'Correct tenancy','movement'=>'Current tenancy','rent'=>'Units for review','status'=>'Property and unit'][$kind] }}</h2>
                <div class="uc-fields">
                    <div @class(['uc-wide'=>$bulk])><label for="uc-property">{{ $kind==='claim'?'Correct property':'Property' }}</label>
                        <select name="property" id="uc-property" class="form-select" required data-search>
                            <option value="">Select property</option>
                            @foreach($properties as $p)
                            <option value="{{ $p->id }}" @selected(old('property',$d['property_id'] ?? '')==$p->id)>{{ $p->property_name }} · {{ $p->reference_number }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div @class(['uc-wide'=>$bulk])>
                        <label for="uc-units">{{ $kind==='claim'?'Correct unit':($bulk?'Units and tenants':'Current unit') }}</label>
                        <select class="form-select" id="uc-units" name="units[]" required data-search @if($bulk) multiple data-placeholder="Select units" @endif></select>
                        <div class="d-flex flex-wrap justify-content-between gap-2 mt-1">
                            <small role="status" id="uc-unit-info"></small>
                            @if($bulk)<button type="button" id="select-units" class="uc-link" hidden>Select all active units</button>@endif
                        </div>
                    </div>
                </div>
                @if($kind==='claim')
                <div class="uc-compare mt-3 mb-0">
                    <div class="uc-box"><span class="uc-caption">Account on slip</span><strong id="uc-original">Awaiting payment match</strong><p id="uc-original-name"></p></div>
                    <div class="uc-box uc-next"><span class="uc-caption">Correct account</span><strong id="uc-correct">Select a unit</strong><p id="uc-correct-name"></p></div>
                </div>
                @elseif($kind!=='rent')
                <div id="uc-preview" class="uc-preview" aria-live="polite"></div>
                @endif
            </section>
            @if($kind!=='claim')
            <section class="uc-panel">
                <h2><span class="uc-num">{{ ++$section }}</span>{{ ['movement'=>'Destination and lease dates','rent'=>'Rent adjustment','status'=>'How the unit will be used'][$kind] }}</h2>
                <div class="uc-fields {{ $kind==='movement'?'':'uc-three' }}">
                @if($kind==='movement')
                    <div><label for="uc-to">Destination landlord and property</label>
                        <select name="destination_property" id="uc-to" class="form-select" required data-search>
                            <option value="">Select destination</option>
                            @foreach($destinations as $p)
                            <option value="{{ $p->id }}" @selected(old('destination_property',$d['new_property_id'] ?? '')==$p->id)>{{ $p->property_name }} · {{ $p->reference_number }} · {{ $p->names }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div><label for="uc-destination">Vacant unit</label><select class="form-select" name="destination_id" id="uc-destination" required data-search></select><small role="status" id="uc-destination-info"></small></div>
                @elseif($kind==='rent')
                    <div><label for="uc-mode">Review method</label><select id="uc-mode" class="form-select" name="mode">
                        @foreach(['exact'=>'Set monthly rent','flat'=>'Change by KES','percent'=>'Change by percentage'] as $key=>$name)
                        <option value="{{ $key }}" @selected(old('mode',$d['mode'] ?? '')===$key)>{{ $name }}</option>
                        @endforeach
                    </select></div>
                    <div><label id="uc-value-label" for="uc-value">New rent (KES)</label><input id="uc-value" class="form-control" type="number" step="0.01" name="value" required value="{{ old('value',$d['value'] ?? '') }}"><small id="uc-reduction" hidden>Use a negative value for a reduction.</small></div>
                @else
                    <div><label for="uc-type">Requested use</label><select id="uc-type" name="type" class="form-select" required>
                        <option value="">Select unit use</option>
                        @foreach(\App\Models\UnitChange::TYPES as $id=>$type)<option value="{{ $id }}" @selected(old('type',$d['type'] ?? '')==$id)>{{ $type }}</option>@endforeach
                    </select></div>
                    <div><label for="uc-occupant">Owner or caretaker name</label><input id="uc-occupant" class="form-control" name="occupant" maxlength="255" value="{{ old('occupant',$d['occupant'] ?? '') }}"></div>
                @endif
                    <div><label for="uc-effective">{{ $kind==='movement'?'Move date':'Effective date' }}</label><input type="date" id="uc-effective" class="form-control" required name="effective_on" min="{{ $today }}" value="{{ old('effective_on',$prior?->effective_on->toDateString() ?? $today) }}"></div>
                @if($kind==='movement')
                    <div><label for="uc-end">Lease end</label><input type="date" id="uc-end" required name="end" value="{{ old('end',$d['end'] ?? '') }}" class="form-control"></div>
                @endif
                </div>
                @if($kind==='rent')
                    <div id="uc-preview" class="uc-preview" aria-live="polite"></div>
                @elseif($kind==='status')
                    <div id="uc-impact" class="uc-note" role="status"></div>
                @endif
            </section>
            @endif
            @if($kind==='movement')
            <section class="uc-panel">
                <h2><span class="uc-num">{{ ++$section }}</span>Deposit and outstanding invoices</h2>
                <div class="uc-fields align-items-center">
                    <div><label for="uc-deposit">Required deposit (KES)</label><input id="uc-deposit" type="number" name="required_deposit" min="0" step="0.01" required value="{{ old('required_deposit',$d['required_deposit'] ?? '') }}" class="form-control"></div>
                    <div><input type="hidden" name="carry" value="0">
                        <label class="mb-0"><input type="checkbox" name="carry" value="1" @checked(old('carry',$d['carry'] ?? false))> Transfer outstanding invoices to the replacement lease</label>
                    </div>
                </div>
                <p class="uc-note">For a different landlord, leave the box unchecked. Existing deposits and invoices stay with the previous landlord. Collect or refund any deposit difference separately.</p>
            </section>
            <section class="uc-panel">
                @php($section++)
                @include('property.unit-changes.billing')
            </section>
            @endif
            <section class="uc-panel">
                <h2><span class="uc-num">{{ ++$section }}</span>Reason and supporting documents</h2>
                <div class="uc-fields">
                    <div><label for="uc-reason">Reason for {{ ['claim'=>'correction','status'=>'the change','movement'=>'movement','rent'=>'review'][$kind] }}</label>
                        <textarea id="uc-reason" name="reason" required maxlength="1500" rows="3" class="form-control">{{ old('reason',$d['reason'] ?? '') }}</textarea></div>
                    <div><label for="uc-file">{{ $kind==='claim'?'Proof of payment':'Supporting document (optional)' }}</label>
                        <input id="uc-file" type="file" name="evidence" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control" @required($kind==='claim' && !$prior)>
                        <small>PDF or image up to 10 MB. @if($prior?->evidence)Leave blank to keep the previous attachment.@endif</small>
                    </div>
                </div>
            </section>
        </div>
        <aside>
            <section class="uc-panel">
                <h2>Approval steps</h2>
                <ol class="uc-path">
                    <li class="active"><b>1</b><span>Field Officer<small>Sign and submit</small></span></li>
                    @foreach($steps as $step)<li><b>{{ $loop->iteration+1 }}</b><span>{{ $step['label'] }}</span></li>@endforeach
                </ol>
            </section>
            <section class="uc-panel">
                <h2>Review and submit</h2>
                <div id="uc-summary" class="uc-box" aria-live="polite">Select a unit to review your request.</div>
                <button class="btn btn-primary w-100 mt-3" name="action" value="submit"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-check"/></svg>Sign and submit</button>
                @if($direct)
                <details class="uc-direct" @if(old('action')==='direct') open @endif>
                    <summary>Director direct approval</summary>
                    <p>For testing only. This skips the remaining steps and applies the change on its effective date.</p>
                    <label for="uc-notes">Director testing reason</label>
                    <input id="uc-notes" name="notes" class="form-control" maxlength="1500" value="{{ old('notes') }}">
                    <button class="btn uc-secondary w-100" name="action" value="direct">Direct approve</button>
                </details>
                @endif
            </section>
        </aside>
    </form>
</div></div>
@include('property.unit-changes.form-script')
@endsection