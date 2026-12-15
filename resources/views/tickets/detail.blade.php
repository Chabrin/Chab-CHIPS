@extends('tickets.shell')
@section('workspace')
@php($lead=auth()->user()->hasRole('support_lead'))
<div class="row"><div class="col-lg-8">
<div class="panel"><small class="text-muted">{{ $t->ticket_number }} · {{ $t->user?->name }} · {{ $t->created_at }}</small>
<h5 class="mt-2">{{ $t->subject }}</h5>
<div class="message">{{ $t->description }}</div>
@include('tickets.files',['files'=>$t->attachments])
</div>
@foreach($t->replies as $r)
<div class="panel {{ $r->is_internal_note?'note':'' }}">
<strong>{{ $r->sender?->name??'System' }}</strong> · {{ $r->is_internal_note?'Private developer note':ucfirst($r->sender_role) }} · <small>{{ $r->created_at }}</small>
<div class="message">{{ $r->body }}</div>
@include('tickets.files',['files'=>$r->attachments])
</div>
@endforeach
@if(!$t->isClosed() && ($admin?($lead || $t->assigned_to==auth()->id()):$t->user_id==auth()->id()))
@if(!$admin && $t->isResolved())
<form method="post" action="{{ route('tickets.reply',$t->encrypted_id) }}">
@csrf
<button name="confirm" value="1" class="btn btn-success btn-sm mb-3">Confirm fix and close</button>
</form>
@endif
<form class="panel" method="post" enctype="multipart/form-data" action="{{ route($admin?'tickets.admin.reply':'tickets.reply',$t->encrypted_id) }}">
@csrf
<label>Message<textarea class="form-control" rows="4" name="body" required>{{ old('body') }}</textarea></label>
@include('tickets.upload')
@if($admin)
@if(!$t->isResolved())
<label>Update stage<select class="form-select" name="stage"><option value="">Keep current stage</option>
@foreach(\App\Http\Controllers\TicketController::STAGES as $s)
@if($s!=='Resolved'||$t->stage==='Awaiting deployment')
<option @selected(old('stage')===$s)>{{ $s }}</option>
@endif
@endforeach
</select></label>
@if($t->stage==='Awaiting deployment')<label><input type="checkbox" name="deployed" value="1"> I verified deployment before marking this resolved</label>@endif
@endif
<label>Technical record · developers only<textarea class="form-control" rows="4" name="technical" placeholder="Root cause, fix, branch, commit, test results, deployment date and owner">{{ old('technical',$t->technical) }}</textarea></label>
<button class="btn btn-warning btn-sm" name="internal" value="1">Save private note</button>
@endif
<button class="btn btn-primary btn-sm">{{ !$admin && $t->isResolved()?'Reopen with reply':'Send public reply' }}</button>
</form>
@endif
</div><aside class="col-lg-4">
<div class="panel"><h6>{{ $t->display_stage }}</h6>{{ $t->module }} · {{ $t->category }}<hr>
{{ ucfirst($t->priority) }} priority<br>Developer · {{ $t->assignedTo?->name??'Unassigned' }}
@if($admin)
@if(!$t->isClosed() && !$t->isResolved())
<hr><h6>Internal targets (EAT)</h6>
@if($t->paused_at)<strong>Paused</strong>
@else
@if(!$t->answered_at && $t->response_due)<p>First response due {{ $t->response_due }}</p>@endif
<p>Resolution due {{ $t->resolution_due ?? 'Unscheduled' }}</p>
@endif
@endif
@if(!$t->isClosed() && !$t->isResolved() && ($lead || !$t->assigned_to))
<form method="post" class="mt-3" action="{{ route('tickets.admin.assign',$t->encrypted_id) }}">
@csrf
@method('PATCH')
@if($lead)
<label>Developer<select class="form-select" name="assigned_to" required>@foreach($team as $u)<option value="{{ $u->id }}" @selected($u->id==$t->assigned_to)>{{ $u->name }}</option>@endforeach</select></label>
<label>Priority<select class="form-select" name="priority">@foreach(['urgent','high','medium','low'] as $p)<option @selected($p===$t->priority)>{{ $p }}</option>@endforeach</select></label>
@else
<input type="hidden" name="assigned_to" value="{{ auth()->id() }}"><input type="hidden" name="priority" value="{{ $t->priority }}">
@endif
<button class="btn btn-primary btn-sm">{{ $lead?'Save assignment':'Assign to me' }}</button>
</form>
@endif
<hr><h6>Technical record</h6><div class="message">{{ $t->technical??'No details yet' }}</div>
<hr><h6>Activity</h6>
@foreach($t->activities as $a)<p>{{ $a->description }}<br><small>{{ $a->created_at }} · User #{{ $a->user_id }}</small></p>@endforeach
@endif
</div></aside></div>
@endsection
