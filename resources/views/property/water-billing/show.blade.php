@extends('layouts.main')
@section('content')
<style>
    .wb-page { color:#172c40; }
    .wb-page .wb-panel { background:#fff; border:1px solid #dde4ea; border-radius:9px; margin-bottom:16px; }
    .wb-page .wb-head { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:15px 20px; border-bottom:1px solid #e5eaf0; }
    .wb-page .wb-title { font-size:16px; font-weight:650; line-height:1.45; color:#172c40; margin:0; letter-spacing:normal; text-transform:none; }
    .wb-page .wb-body { padding:18px 20px; }
    .wb-page .wb-muted { color:#526477; font-size:13px; letter-spacing:normal; line-height:1.5; }
    .wb-page .wb-overview { display:grid; grid-template-columns:minmax(245px,1.25fr) minmax(180px,1fr) minmax(160px,.85fr); gap:20px; align-items:center; }
    .wb-page .wb-overview > div+div { border-left:1px solid #e5eaf0; padding-left:20px; }
    .wb-page .wb-status { display:inline-flex; align-items:center; gap:6px; border-radius:6px; padding:4px 9px; font-size:12px; font-weight:600; line-height:1.5; color:#34475a; background:#edf1f5; }
    .wb-page .wb-status-ready { color:#23664b; background:#e9f4ee; }
    .wb-page .wb-notice { color:#234461; background:#eff5fb; border:1px solid #d8e7f3; border-radius:7px; padding:11px 14px; line-height:1.55; font-size:13px; letter-spacing:normal; }
    .wb-page .wb-notice a { color:#14588b; font-weight:600; text-decoration:underline; }
    .wb-page details>summary { list-style:none; cursor:pointer; }
    .wb-page details>summary::-webkit-details-marker { display:none; }
    .wb-page .wb-chevron { color:#526477; transition:transform .15s; }
    .wb-page details[open] .wb-chevron { transform:rotate(180deg); }
    .wb-page .wb-settings-layout { display:grid; grid-template-columns:minmax(0,1.75fr) minmax(230px,1fr); gap:22px; align-items:start; }
    .wb-page .wb-methods { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
    .wb-page .wb-method { display:flex; align-items:flex-start; gap:9px; border:1px solid #dce4ec; border-radius:7px; cursor:pointer; padding:12px; background:#fff; color:#172c40; margin:0; }
    .wb-page .wb-method:has(input:checked) { border-color:#2785bd; background:#f0f7fc; box-shadow:0 0 0 1px #2785bd; }
    .wb-page .wb-method input { accent-color:#2785bd; margin-top:3px; flex:none; width:16px; height:16px; }
    .wb-page .wb-method-name { display:block; color:#172c40; font-weight:600; font-size:13px; line-height:1.4; letter-spacing:normal; }
    .wb-page .wb-method-desc { display:block; color:#526477; font-size:12px; line-height:1.45; margin-top:3px; letter-spacing:normal; }
    .wb-page .wb-settings-side { border-left:1px solid #e5eaf0; padding-left:20px; }
    .wb-page .wb-settings-side .form-control { max-width:235px; }
    .wb-page .wb-label { color:#263c50; font-weight:600; font-size:13px; letter-spacing:normal; display:block; margin-bottom:7px; }
    .wb-page .wb-actions { display:flex; justify-content:flex-end; border-top:1px solid #e5eaf0; padding-top:14px; margin-top:16px; }
    .wb-page .wb-empty { text-align:center; color:#526477; font-size:13px; padding:20px; }
    .wb-page [hidden] { display:none!important; }
    @media(max-width:1100px){ .wb-page .wb-overview { grid-template-columns:1fr 1fr; } .wb-page .wb-overview>div:first-child { grid-column:1/-1; } .wb-page .wb-overview>div:nth-child(2) { border-left:0; padding-left:0; } .wb-page .wb-settings-layout { grid-template-columns:1fr; gap:15px; } .wb-page .wb-settings-side { border-left:0; padding-left:0; } }
    @media(max-width:600px){ .wb-page .wb-methods,.wb-page .wb-overview { grid-template-columns:1fr; } .wb-page .wb-overview>div+div { padding-left:0; border-left:0; } .wb-page .wb-body,.wb-page .wb-head { padding:13px; } }
</style>
<div class="page-body"><div class="container-fluid wb-page">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
        <div><h4 class="mb-1">Water Billing</h4><p class="text-muted mb-0">{{ $property->property_name }} · {{ $property->reference_number }}</p></div>
        <div class="d-flex gap-2"><a class="btn btn-outline-primary btn-sm" href="{{ route('water-billing.index',['month'=>$month]) }}"><i class="fa fa-search me-1" aria-hidden="true"></i> Find another property</a><a class="btn btn-light btn-sm" href="{{ route('property.clients.show',Crypt::encrypt($property->client_id)) }}">Client details</a></div>
    </div>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php
        $modeLabels=['previous'=>'Actual bill — previous month','current'=>'Actual bill — same month','fixed'=>'Fixed monthly amount per unit','disabled'=>'Water not billed through CHIPS'];
        $monthLabel=date('F Y',strtotime($month.'-01'));
        $startMonth=old('effective_month',$hasPolicies?max($month,now()->format('Y-m')):$month);
    @endphp
    <div class="wb-panel"><div class="wb-body">
        <div class="wb-overview">
            <div>
                <form method="get" action="{{ route('water-billing.show',$property->id) }}">
                    <label class="wb-label" for="water-invoice-month">Month to invoice or review</label>
                    <div class="d-flex align-items-center gap-2"><input type="month" name="month" id="water-invoice-month" required value="{{ $month }}" class="form-control" style="max-width:205px"><button class="btn btn-primary">View</button></div>
                </form>
            </div>
            <div>
                <div class="wb-muted mb-1">Billing method for {{ $monthLabel }}</div>
                <div class="fw-semibold">{{ $modeLabels[$policy->mode ?? ''] ?? 'Not configured' }}</div>
                @if($policy && $policy->mode!=='disabled')<div class="small text-muted">{{ $policy->mode==='fixed'?'Automatic with monthly invoicing':'Manual amounts or bulk Excel upload' }}</div>@endif
                @if($policy)<div class="small text-muted">Saved property setting · continues until changed</div>@endif
            </div>
            <div>
                <div class="wb-muted mb-1">Water bills posted</div>
                <div class="fw-semibold">{{ $invoices->count() }} · KES {{ number_format($invoices->sum('total_amount'),2) }}</div>
                <div class="small text-muted">Outstanding KES {{ number_format($invoices->sum('current_balance'),2) }}</div>
            </div>
        </div>
    </div></div>
    @if(!$policy && isset($nextPolicy))
        <div class="wb-notice mb-3">This property has a billing method scheduled from <a href="{{ route('water-billing.show',['id'=>$property->id,'month'=>substr($nextPolicy->effective_month,0,7)]) }}">{{ date('F Y',strtotime($nextPolicy->effective_month)) }}</a>. No method applies to {{ $monthLabel }}.</div>
    @endif
    <details class="wb-panel" @if(!$hasPolicies || $errors->has('effective_month') || $errors->has('mode') || $errors->has('rates') || $errors->has('payment_rule')) open @endif>
        <summary class="wb-head"><div><h5 class="wb-title">{{ $hasPolicies?'Property billing settings':'Set up water billing' }}</h5><span class="wb-muted">{{ $hasPolicies?'Change only when the landlord’s arrangement changes':'One-time setup for this property' }}</span></div><div class="d-flex align-items-center gap-2"><span class="wb-status {{ $policy?'wb-status-ready':'' }}">{{ $policy?'Configured':(isset($nextPolicy)?'Scheduled':'Setup needed') }}</span><i class="fa fa-chevron-down wb-chevron" aria-hidden="true"></i></div></summary>
        <div class="wb-body">
            <p class="wb-muted mb-3">@if(!$policy && !isset($nextPolicy)) Choose and save a billing method before creating water invoices. @endif It applies every month until authorized staff change it. @if($policy) Current method applies from {{ date('F Y',strtotime($policy->effective_month)) }}. Previously posted invoices keep their original rules. @endif</p>
            @if(isset($nextPolicy))<div class="small text-primary mb-3">Next scheduled method: {{ $modeLabels[$nextPolicy->mode] ?? $nextPolicy->mode }} from {{ date('F Y',strtotime($nextPolicy->effective_month)) }}.</div>@endif
            @if(auth()->user()->isAbleTo('update_properties'))
            <form method="post" action="{{ route('water-billing.settings',$property->id) }}" id="water-settings">
                @csrf
                <div class="wb-settings-layout">
                    <fieldset class="m-0 p-0 border-0" style="min-width:0">
                        <legend class="wb-label">How is water charged at this property?</legend>
                        @php($methodDescriptions=['previous'=>'Enter last month’s actual bill. Pay landlord after full collection.','current'=>'Enter this month’s actual bill. Pay landlord whether collected or not.','fixed'=>'Set each unit’s amount once. Generate with monthly rent invoices.','disabled'=>'Do not generate new water bills for this property.'])
                        <div class="wb-methods">
                            @foreach($modeLabels as $value=>$label)
                                <label class="wb-method"><input type="radio" name="mode" value="{{ $value }}" required @checked(old('mode',$policy->mode??null)===$value)><span><span class="wb-method-name">{{ $label }}</span><span class="wb-method-desc">{{ $methodDescriptions[$value] }}</span></span></label>
                            @endforeach
                        </div>
                    </fieldset>
                    <div class="wb-settings-side">
                        <label class="wb-label" for="water-start-month">Start using this method from</label>
                        <input type="month" name="effective_month" id="water-start-month" class="form-control" required @if($hasPolicies) min="{{ now()->format('Y-m') }}" @endif value="{{ $startMonth }}">
                        <div class="wb-muted mt-2">Set this once; saving settings does not create invoices. @if($hasPolicies && now()->format('Y-m') > $month) Past configured months cannot be changed. @endif</div>
                        <div class="wb-notice mt-3" id="water-method-help" aria-live="polite">Choose a billing method to see how it works.</div>
                        <div class="mt-3" id="water-rule-wrap" @if(old('mode',$policy->mode??null)!=='fixed') hidden @endif><label class="wb-label" for="water-payment-rule">When is the landlord paid?</label><select id="water-payment-rule" name="payment_rule" class="form-select"><option value="fully_collected" @selected(old('payment_rule',$policy->payment_rule??'')==='fully_collected')>Only after tenant pays in full</option><option value="advance" @selected(old('payment_rule',$policy->payment_rule??'')==='advance')>In the same month, whether paid or not</option></select></div>
                    </div>
                </div>
                <div id="water-fixed-rates" class="mt-3 table-responsive" @if(old('mode',$policy->mode??null)!=='fixed') hidden @endif>
                    <p class="text-muted mb-2">Set the fixed monthly water amount for each unit. Enter zero explicitly for a unit with no water charge. Blank rates must be configured before automatic billing.</p>
                    <table class="table table-sm align-middle"><thead><tr><th>Unit</th><th>Reference</th><th>Monthly water charge (KES)</th></tr></thead><tbody>
                    @foreach($units as $unit)<tr><td>{{ $unit->unit_number }}</td><td>{{ $unit->unit_code }}</td><td><input class="form-control form-control-sm" type="number" min="0" step=".01" name="rates[{{ $unit->id }}]" value="{{ $rates[$unit->id]??'' }}"></td></tr>@endforeach
                    </tbody></table>
                </div>
                <div class="wb-actions"><button class="btn btn-primary">Save billing method</button></div>
            </form>
            @else<p class="text-muted mb-0">Only staff with property update permission can change these settings.</p>@endif
        </div>
    </details>
    @if($policy && $policy->mode!=='disabled')
    <div class="wb-panel">
        <div class="wb-head"><div><h5 class="wb-title">{{ $policy->mode==='fixed'?'Fixed water invoices':'Create water invoices' }}</h5><p class="wb-muted mb-0">Water period: {{ date('F Y',strtotime($period)) }} · invoice month: {{ $monthLabel }}</p></div></div>
        <div class="wb-body">
            @if(auth()->user()->isAbleTo('create_invoices'))
            @if($leases->isEmpty())
            <div class="wb-notice">No eligible tenancies were found for the water bill month of <strong>{{ date('F Y',strtotime($period)) }}</strong>. Check the property's lease records and the selected month before creating invoices. There are no rows to download.</div>
            @else
            @if($policy->mode!=='fixed')
            <p class="small text-muted mb-3">Enter amounts directly below, or download the prefilled Excel template. Enter only water amounts; blank amounts are skipped. Review the upload before posting.</p>
            <div class="d-flex flex-wrap align-items-end gap-3 border rounded p-3 mb-3">
                <a class="btn btn-outline-primary" href="{{ route('water-billing.template',['id'=>$property->id,'month'=>$month]) }}">Download Excel template</a>
                <form class="d-flex flex-wrap align-items-end gap-2" method="post" enctype="multipart/form-data" action="{{ route('water-billing.preview',$property->id) }}">@csrf<input type="hidden" name="month" value="{{ $month }}"><div><label class="form-label">Upload completed template (.xlsx)</label><input class="form-control" type="file" name="file" required accept=".xlsx"></div><button class="btn btn-outline-primary">Review upload</button></form>
            </div>
            @else
            <div class="wb-notice mb-3">Fixed water invoices are generated when monthly rent invoices are posted. If that already happened, use the button below to generate any missing water invoices. Existing invoices will be skipped.</div>
            @endif
            <form method="post" action="{{ route('water-billing.post',$property->id) }}" id="water-post">
                @csrf
                <input type="hidden" name="month" value="{{ $month }}"><input type="hidden" name="policy_id" value="{{ $policy->id }}">
                <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3"><div><label class="form-label">Tenant payment due date</label><input class="form-control" type="date" name="due" value="{{ old('due',$month.'-01') }}" required style="max-width:220px"></div><div><label for="water-tenant-search" class="form-label">Find unit or tenant</label><input id="water-tenant-search" type="search" class="form-control" placeholder="Search unit or tenant" autocomplete="off"></div></div>
                <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Unit</th><th>Tenant</th><th>Lease</th><th>Amount (KES)</th></tr></thead><tbody>
                    @forelse($leases as $lease)<tr class="water-tenant-row" data-search="{{ $lease->unit?->unit_code }} {{ $lease->tenant?->names }} {{ $lease->id }}"><td>{{ $lease->unit?->unit_code }}</td><td>{{ $lease->tenant?->names }}</td><td>{{ $lease->id }} · {{ $lease->lease_status }}</td><td>
                    @if(isset($existing[$lease->id]))<span class="badge bg-success">Already invoiced</span>
                    @elseif($policy->mode==='fixed'){{ isset($rates[$lease->unit_id])?number_format($rates[$lease->unit_id],2):'Rate not configured' }}
                    @else<input class="form-control form-control-sm water-amount" type="number" min=".01" step=".01" name="amounts[{{ $lease->id }}]" value="{{ old('amounts.'.$lease->id,session('preview_amounts',[])[$lease->id]??'') }}" placeholder="Leave blank to skip">@endif
                    </td></tr>@empty<tr><td colspan="4" class="text-muted">No qualifying leases for this billing period.</td></tr>@endforelse
                </tbody></table></div>
                @if($leases->isNotEmpty())<div class="d-flex justify-content-end align-items-center gap-3">@if($policy->mode!=='fixed')<strong>Total: KES <span id="water-total">0.00</span></strong>@endif<button class="btn btn-primary" type="submit">{{ $policy->mode==='fixed'?'Generate fixed water invoices':'Confirm & post water invoices' }}</button></div>@endif
            </form>
            @endif
            @else<p class="text-muted">Invoice creation permission is required.</p>@endif
        </div>
    </div>
    @endif
    <div class="wb-panel"><div class="wb-head"><h5 class="wb-title">Water invoice register</h5><span class="wb-muted">{{ $monthLabel }}</span></div>
    @if($invoices->isEmpty())
        <div class="wb-empty">No water invoices posted for {{ $monthLabel }}.</div>
    @else
    <div class="wb-body table-responsive">
        <table class="table table-sm align-middle"><thead><tr><th>Unit</th><th>Tenant</th><th>Invoice</th><th>Water period</th><th>Amount</th><th>Outstanding</th><th>Payment rule</th></tr></thead><tbody>
            @forelse($invoices as $invoice)<tr><td>{{ $invoice->unit?->unit_code }}</td><td>{{ $invoice->tenant?->names }}</td><td>{{ $invoice->reference_number }}</td><td>{{ $invoice->water_bill_period ? date('M Y',strtotime($invoice->water_bill_period)) : 'Legacy / unverified' }}</td><td>{{ number_format($invoice->total_amount,2) }}</td><td>{{ number_format($invoice->current_balance,2) }}</td><td>{{ $invoice->water_payment_rule ? ($invoice->water_payment_rule==='advance'?'Advance':'Full collection') : 'Legacy / review' }}</td></tr>
            @empty<tr><td colspan="7" class="text-muted">No water invoices posted for the selected invoice month.</td></tr>@endforelse
        </tbody></table>
    </div>
    @endif
    </div>
</div></div>
<script>
document.addEventListener('DOMContentLoaded',()=>{
    const modes=[...document.querySelectorAll('#water-settings input[name="mode"]')], start=document.getElementById('water-start-month');
    if(modes.length){
        const format=(date)=>date.toLocaleDateString('en-KE',{month:'long',year:'numeric'});
        const refresh=()=>{
            const mode=modes.find(input=>input.checked)?.value || '';
            const fixed=mode==='fixed';
            document.getElementById('water-fixed-rates').hidden=!fixed;
            document.getElementById('water-rule-wrap').hidden=!fixed;
            const [y,m]=(start.value||'{{ $month }}').split('-').map(Number);
            const invoice=format(new Date(y,m-1,1)), previous=format(new Date(y,m-2,1));
            const descriptions={
                previous:`In ${invoice}, staff enter or upload the actual water bill for ${previous}. The landlord receives it only after the tenant has paid the entire bill.`,
                current:`In ${invoice}, staff enter or upload the actual water bill for ${invoice}. The landlord receives it in that month's return, whether or not the tenant has paid.`,
                fixed:`Set each unit's monthly water amount once. Starting in ${invoice}, water is generated when monthly rent invoices are posted. Choose when the landlord is paid below.`,
                disabled:'CHIPS will not create new water bills under this method. Existing invoices are not cancelled.'
            };
            document.getElementById('water-method-help').textContent=descriptions[mode]||'Choose a billing method to see how it works.';
        };
        modes.forEach(input=>input.addEventListener('change',refresh));start.addEventListener('change',refresh);refresh();
    }
    const search=document.getElementById('water-tenant-search');
    if(search){search.addEventListener('input',()=>{const query=search.value.trim().toLowerCase();document.querySelectorAll('.water-tenant-row').forEach(row=>row.hidden=!row.dataset.search.toLowerCase().includes(query));});}
    const total=document.getElementById('water-total'), amounts=[...document.querySelectorAll('.water-amount')];
    if(total){const update=()=>total.textContent=amounts.reduce((n,x)=>n+(Number(x.value)||0),0).toLocaleString('en-KE',{minimumFractionDigits:2,maximumFractionDigits:2});amounts.forEach(x=>x.addEventListener('input',update));update();}
    for(const [formId,field] of [['water-settings','rates'],['water-post','amounts']]){
        const form=document.getElementById(formId);if(!form)continue;
        form.addEventListener('submit',e=>{if(formId==='water-post'&&!confirm('Post these water invoices to tenant accounts?')){e.preventDefault();return;}const values={};form.querySelectorAll('input[name^="'+field+'["]').forEach(input=>{if(input.value!=='')values[input.name.match(/\[(\d+)\]/)[1]]=input.value;input.disabled=true;});const hidden=document.createElement('input');hidden.type='hidden';hidden.name=field+'_json';hidden.value=JSON.stringify(values);form.appendChild(hidden);});
    }
});
</script>
@endsection
