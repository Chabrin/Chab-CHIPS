@extends('layouts.main')
@section('content')
@php
    $d=$c->details;
    $kind=$c->kind;
    $types=\App\Models\UnitChange::TYPES;
    $title=\App\Models\UnitChange::LABELS[$kind];
    $money=fn($amount)=>'KES '.number_format($amount,2);
    $compare=match($kind) {
        'movement'=>[['From',$d['property'].' · '.$d['unit'],$money($d['rent']).' per month'],
                     ['To',$d['new_property'].' · '.$d['new_unit'],$money($d['new_rent']).' per month']],
        'rent'=>[['Current monthly rent',$money($d['rent']),$d['property'].' · '.$d['unit']],
                 ['New monthly rent',$money($d['new_rent']),($d['difference']>0?'Increase of ':'Reduction of ').$money(abs($d['difference']))]],
        'status'=>[['Previous use',$types[$d['current_type']],$d['property'].' · '.$d['unit']],
                   ['Requested use',$types[$d['type']],$d['type']==1?'Available for rental':'No monthly invoices · KES 0.00']],
        'claim'=>[['Account on slip',$d['original_property'].' · '.$d['wrong_code'],$d['original_tenant']],
                  ['Correct account',$d['property'].' · '.$d['unit'],$d['tenant']]],
        'override'=>[['Now on the return',$d['direction']==='release'?'Held back':'Paid to the landlord',($d['property'].' · '.$d['unit'].' · previous rent invoice '.($d['pay_percentage']!==null&&$d['pay_percentage']!==''?$d['pay_percentage'].'% paid':'paid share not recorded'))],
                     ['Asked for',$d['direction']==='release'?'Pay this rent':'Hold back this rent','Rent line of '.$money($d['rent_amount'])]]
    };
    $fields=match($kind) {
        'movement'=>['tenant'=>'Tenant','phone'=>'Telephone','identity'=>'ID ending','end'=>'New lease end',
            'arrears'=>'Previous arrears','carry'=>'Move outstanding invoices','deposit'=>'Recorded deposit','required_deposit'=>'Required deposit',
            'deposit_difference'=>'Deposit difference','deposit_instruction'=>'Deposit treatment'],
        'rent'=>['tenant'=>'Tenant'],
        'status'=>['occupant'=>'New occupant','pending_recoveries'=>'Pending recoveries','outstanding'=>'Outstanding balance'],
        'claim'=>['reference'=>'Transaction reference','paid_on'=>'Transaction date','amount'=>'Payment amount','allocated'=>'Previously allocated'],
        'override'=>['tenant'=>'Tenant','return_code'=>'Return','return_period'=>'Return period']
    };
    $fields['reason']='Reason';
    $current=$events->where('revision',$c->revision);
    $approved=$current->where('action','approved')->pluck('step');
    $bypass=$current->firstWhere('action','direct_approved');
    $manage=$direct || $c->creator_id==$actor->id;
    $decide=($assigned || $canCancel || ($manage && $c->state==='blocked')) && in_array($c->state,['pending','scheduled','blocked','returned']);
@endphp
<div class="page-body uc"><div class="container-fluid">
    @include('property.unit-changes.shared')
    <a class="uc-back" href="{{ \App\Models\UnitChange::registerUrl($kind) }}"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-back"/></svg>Back to {{ $title }}</a>
    <div class="uc-head">
        <div><h1>{{ $title }} · {{ $c->reference() }}</h1>
            <p>Effective {{ $c->effective_on->format('d M Y') }} · Workflow v{{ $c->version }} · Revision {{ $c->revision }}</p>
        </div>
        <span class="uc-badge {{ $c->state }}">{{ $c->stage() }}</span>
    </div>
    @include('property.unit-changes.messages')
    @if($c->error)<div role="alert" class="alert alert-danger">{{ $c->error }}</div>@endif
    <div class="uc-grid">
        <div>
            <section class="uc-panel">
                <h2>Request details</h2>
                <div class="uc-compare">
                    @foreach($compare as [$label,$value,$detail])
                    <div class="uc-box {{ $loop->last?'uc-next':'' }}"><span class="uc-caption">{{ $label }}</span><strong>{{ $value }}</strong><p>{{ $detail }}</p></div>
                    @endforeach
                </div>
                <dl class="uc-facts">
                    @foreach($fields as $key=>$label)
                    @if(isset($d[$key]))
                    <div @class(['uc-wide'=>$key==='reason'])><dt>{{ $label }}</dt><dd>{{ match($key) {
                        'arrears','deposit','required_deposit','deposit_difference','pending_recoveries','outstanding','amount','allocated'=>$money($d[$key]),
                        'carry'=>$d[$key]?'Yes':'No',default=>$d[$key]
                    } }}</dd></div>
                    @endif
                    @endforeach
                </dl>
                @if($c->evidence)<a class="btn uc-secondary mt-3" href="{{ route('unit-changes.evidence',$c->id) }}">Download evidence</a>@endif
                @if(isset($c->result['lease_reference']))<div class="uc-note">New lease {{ $c->result['lease_reference'] }}</div>@endif
                @if(isset($c->result['unallocated']))<div class="uc-note">Remaining unallocated payment {{ $money($c->result['unallocated']) }}</div>@endif
            </section>
            @if(!empty($d['billing']))
            <section class="uc-panel">
                <h2>Replacement lease charges</h2>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Item</th><th>Amount (KES)</th><th>Billing cycle</th></tr></thead>
                    <tbody>@foreach($d['billing'] as $item)
                        <tr><td>{{ $item['name'] }}</td><td>{{ number_format($item['amount'], 2) }}</td><td>{{ $item['cycle_name'] }}</td></tr>
                    @endforeach</tbody>
                </table></div>
            </section>
            @endif
            <section class="uc-panel">
                <h2>Decision history</h2>
                <ol class="uc-history">
                    @foreach($events->reverse() as $event)
                    <li>
                        <div><strong>{{ ucfirst(str_replace('_',' ',$event->action)) }}</strong><br><small>Revision {{ $event->revision }}</small></div>
                        <div>{{ $event->name ?? 'System' }}<br><small>{{ match($event->action){
                            'submitted'=>'Submission','direct_approved'=>'Director','completed','blocked','cancelled','reminded'=>'Processing',
                            default=>$c->steps[$event->step]['label'] ?? 'Review'
                        } }}</small></div>
                        <small>{{ \Illuminate\Support\Carbon::parse($event->created_at)->format('d M Y, H:i') }}</small>
                        @if($event->notes)<p>{{ $event->notes }}</p>@endif
                        @if($event->action==='direct_approved')<p>Skipped {{ implode(' → ',array_column(json_decode($event->snapshot,true)['skipped'],'label')) }}</p>@endif
                    </li>
                    @endforeach
                </ol>
            </section>
        </div>
        <aside>
            <section class="uc-panel">
                <h2>Approval steps</h2>
                <ol class="uc-path">
                    <li class="done"><b>✓</b><span>Submitted<small>{{ $current->firstWhere('action','submitted')?->name }}</small></span></li>
                    @foreach($c->steps as $i=>$step)
                        @php
                            $done=$approved->contains($i);
                            $active=$c->state==='pending' && $c->step==$i;
                            $skipped=$bypass && $i>=$bypass->step;
                        @endphp
                        <li @class(['active'=>$active,'done'=>$done]) @if($active) aria-current="step" @endif>
                            <b>{{ $done?'✓':($skipped?'–':$i+2) }}</b>
                            <span>{{ $step['label'] }}<small>{{ $active?'Awaiting decision':($done?'Approved':($skipped?'Skipped by Director':'')) }}</small></span>
                        </li>
                    @endforeach
                    @if($bypass)<li class="done"><b>✓</b><span>Director direct approval<small>{{ $bypass->name }}</small></span></li>@endif
                </ol>
                @if($c->state==='returned' && $c->creator_id==$actor->id && $kind==='override')
                <p class="mt-3">Open the return and ask for the override again with the correction.</p>
                @elseif($c->state==='returned' && $c->creator_id==$actor->id)
                <a class="btn btn-primary mt-3" href="{{ route('unit-changes.create',[$kind,'resubmit'=>$c->id]) }}">Correct and resubmit</a>
                @endif
            </section>
            @if($decide)
            <form class="uc-panel" method="POST" action="{{ route('unit-changes.decide',$c->id) }}">
                @csrf
                <h2>Your decision</h2>
                @foreach(['step','revision','state'] as $field)<input type="hidden" name="{{ $field }}" value="{{ $c->$field }}">@endforeach
                <label for="uc-notes">{{ $kind==='claim' && $c->step===0?'People contacted and verification details':'Decision notes' }}</label>
                <textarea id="uc-notes" class="form-control" rows="3" name="notes" maxlength="1500">{{ old('notes') }}</textarea>
                <p>Give a reason for a return, rejection, cancellation or direct approval.</p>
                <div class="uc-actions">
                    @if($assigned)<button name="action" value="approve" class="btn btn-primary w-100">{{ $c->step===count($c->steps)-1?($kind==='override'?'Confirm the override':'Confirm and apply on effective date'):'Approve and forward' }}</button>@endif
                    @if((($assigned || $direct) && $c->state==='pending') || ($manage && $c->state==='blocked'))
                        <button name="action" value="return" class="btn uc-secondary">Return for correction</button>
                        @if($c->state==='pending')<button name="action" value="reject" class="btn btn-outline-danger">Reject</button>@endif
                    @endif
                    @if($canCancel)<button name="action" value="cancel" class="btn btn-outline-danger">Cancel request</button>@endif
                </div>
                @if($direct && $c->state==='pending')
                <div class="uc-direct">
                    @if($kind==='override')
                    <strong>Director</strong><p>Confirms the override now and skips the remaining steps. Enter your reason above.</p>
                    <button name="action" value="direct" class="btn uc-secondary w-100">Director confirms the override</button>
                    @else
                    <strong>Testing only</strong><p>Direct approval skips all remaining steps. Enter your reason above.</p>
                    <button name="action" value="direct" class="btn uc-secondary w-100">Director direct approval</button>
                    @endif
                </div>
                @endif
            </form>
            @endif
        </aside>
    </div>
</div></div>
@endsection