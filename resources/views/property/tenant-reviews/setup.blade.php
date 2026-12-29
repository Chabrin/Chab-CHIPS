@extends('layouts.main')
@section('content')
@php
    $flows = [];
    if ($canManageWorkflows) {
        $flows['tenant'] = ['name'=>'New Tenant Onboarding','number'=>$version->number,'version'=>$version->id,
            'steps'=>array_slice($version->steps,1),'url'=>route('tenant-reviews.publish'),'history'=>$history,'direct'=>'Director',
            'hint'=>'The Field Officer signs when saving the tenant. Each reviewer needs New Tenant Approvals access and the view and review tenant onboarding permissions. The last step approves the tenant and lease.'];
    }
    if (isset($exitVersion)) {
        $flows['exit'] = ['name'=>'Tenant Exit Approval','number'=>$exitVersion['version'],'version'=>$exitVersion['version'],
            'steps'=>$exitVersion['steps'],'url'=>route('tenant-exit-setup.publish'),'history'=>$exitHistory ?? collect(),
            'enabled'=>$exitInstalled,'direct'=>'Director','hint'=>'The last vacancy reviewer releases the unit. The assigned Field Officer then prepares the settlement. Accounts verifies the figures and closes the account.'];
    }
    foreach ($unitVersions ?? [] as $kind=>$config) {
        $flows[$kind]=['name'=>\App\Models\UnitChange::LABELS[$kind],'number'=>$config['version'],'version'=>$config['version'],
            'steps'=>$config['steps'],'url'=>route('unit-changes.publish',$kind),'history'=>($unitHistory ?? collect())->where('kind',$kind),
            'direct'=>$config['direct']?'Director (testing)':'Off','testing'=>$config['direct'],
            'hint'=>$kind==='override'
                ? 'The Field Officer asks for the override on the draft return. Each reviewer needs Unit Change Approvals access. The return is not changed until the last approval; the Field Officer then regenerates the return to apply it.'
                : 'Each reviewer needs Unit Change Approvals access. The final approval applies the request on its effective date.'];
    }
    if ($canManageWorkflows && isset($returnVersion)) {
        $flows['returns']=['name'=>'Client Returns Approval','number'=>$returnVersion->number,'version'=>$returnVersion->id,
            'steps'=>array_slice($returnVersion->steps,1),'url'=>route('return-approval-setup.publish'),'history'=>$returnHistory,
            'direct'=>'Director / Accountant','hint'=>'The assigned Field Officer forwards the return. Reviewers need Returns List access and review_client_returns permission. The last step gives final approval.'];
    }
    $icons=['tenant'=>'user','exit'=>'exit','rent'=>'trending-up','movement'=>'move','claim'=>'receipt','status'=>'home','returns'=>'list','override'=>'list'];
    $editing=old('workflow_key');
    $editing=is_string($editing) && isset($flows[$editing]) ? $editing : null;
@endphp
<div class="page-body uc approval-setup"><div class="container-fluid">
    @include('property.unit-changes.shared')
    <link rel="stylesheet" href="{{ asset('assets/css/approval-setup.css') }}?v={{ filemtime(public_path('assets/css/approval-setup.css')) }}">
    <div class="uc-head">
        <div class="uc-title">
            <span class="uc-mark"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-filter"/></svg></span>
            <div><h1>Approval Setup</h1><p>{{ $canManageWorkflows ? 'Choose who reviews requests and in what order.' : 'View the current approval steps.' }}</p></div>
        </div>
        <span class="as-count">{{ count($flows) }} {{ count($flows)===1?'workflow':'workflows' }}</span>
    </div>
    @if($errors->any() && !$editing)
        <div class="as-notice" role="alert">
            <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-cross"/></svg>
            <div>
                <strong>Changes weren’t published</strong>
                @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        </div>
    @endif
    <section class="uc-panel as-list" aria-label="Approval workflows">
        <div class="as-row as-labels" aria-hidden="true"><span>Workflow</span><span>Approval sequence</span><span>Direct approval</span><span></span></div>
        @foreach($flows as $key=>$flow)
            @php
                $exitFlow=$key==='exit';
                $editable=$canManageWorkflows && ($flow['enabled'] ?? true);
                $sequence=array_merge(['Field Officer'],array_column($flow['steps'],'label'),$exitFlow?['Field Officer','Accounts']:[]);
            @endphp
            <article class="as-row" id="{{ $key==='exit'?'tenant-exit':$key }}-approval">
                <div class="as-title">
                    <span class="uc-mark as-{{ $key }}"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-{{ $icons[$key] }}"/></svg></span>
                    <div><h2>{{ $flow['name'] }}</h2><small>Version {{ $flow['number'] }} &middot; {{ count($sequence) }} steps</small></div>
                </div>
                <ol class="as-path" aria-label="Approval steps">
                    @foreach($sequence as $label)<li>{{ $label }}</li>@endforeach
                </ol>
                <div class="as-direct"><span class="as-mobile">Direct approval &middot; </span><span class="uc-badge {{ isset($flow['testing']) && $flow['testing']?'scheduled':'' }}">{{ $flow['direct'] ?? 'Standard steps' }}</span></div>
                <button type="button" aria-label="{{ $editable?'Edit':'View' }} {{ $flow['name'] }}" class="btn uc-secondary" data-open="{{ $key }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-{{ $editable?'edit':'list' }}"/></svg>{{ $editable?'Edit':'View' }}
                </button>
            </article>
            @include('property.unit-changes.setup')
        @endforeach
    </section>
    @if($canManageWorkflows)
    <p class="as-foot"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-clock"/></svg>Published changes apply to new requests. Existing requests and corrections keep their original steps.</p>
    @if(!isset($returnVersion))<p>Client Returns setup requires the flexible returns approval migration.</p>@endif
    @endif
</div></div>
@include('property.tenant-reviews.setup-script')
@endsection
