@extends('tickets.shell')
@section('workspace')
@if(session('ticket_result.number') === $t->ticket_number && session('ticket_result'))
<div id="ticket-result" role="status" tabindex="-1" class="d-flex flex-wrap align-items-center gap-2 rounded p-3 mb-3"
     style="scroll-margin-top:140px;background:#e9f8ef;color:#155735;border-left:4px solid #218653">
    <strong>{{ $t->ticket_number }} � {{ $t->display_stage }}</strong>
    <span>{{ session('ticket_result.message') }}</span>
    <a class="ms-auto text-decoration-underline" href="{{ route($admin?'tickets.admin.index':'tickets.my') }}">{{ $admin?'Back to ticket queue':'Back to my tickets' }}</a>
</div>
@endif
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
@if(!$t->isClosed() && ($admin?($t->assigned_to && ($lead || $t->assigned_to==auth()->id())):$t->user_id==auth()->id()))
@if(!$admin && $t->isResolved())
<form method="post" action="{{ route('tickets.reply',$t->encrypted_id) }}">
@csrf
<button name="confirm" value="1" class="btn btn-success btn-sm mb-3">Confirm fix and close</button>
</form>
@endif
<div class="panel">
@if($admin)
<div class="bar">
<button class="btn btn-sm btn-primary" type="button" onclick="ticketTab(this,false)">Reply to requester</button>
<button class="btn btn-sm btn-light" type="button" onclick="ticketTab(this,true)">Internal notes</button>
</div>
<script>
function ticketTab(button,privateMode){
    const panel=button.closest('.panel');
    panel.querySelector('[data-private]').hidden=!privateMode;
    panel.querySelector('[data-public]').hidden=privateMode;
    button.parentElement.querySelectorAll('button').forEach(b=>b.className='btn btn-sm '+(b===button?'btn-primary':'btn-light'));
}
</script>
<form hidden data-private method="post" enctype="multipart/form-data" action="{{ route('tickets.admin.reply',$t->encrypted_id) }}">
@csrf
<input type="hidden" name="internal" value="1">
<label>Private note for the support team<textarea class="form-control" required rows="4" maxlength="5000" name="body"></textarea></label>
@include('tickets.upload')
<button class="btn btn-warning btn-sm">Save private note</button>
</form>
@endif
<form data-public method="post" enctype="multipart/form-data" action="{{ route($admin?'tickets.admin.reply':'tickets.reply',$t->encrypted_id) }}">
@csrf
<label>Message<textarea class="form-control" rows="4" maxlength="5000" name="body" required></textarea></label>
@include('tickets.upload')
<button class="btn btn-primary btn-sm">{{ !$admin && $t->isResolved()?'Reopen with reply':'Send public reply' }}</button>
@if($admin && !$t->isResolved())
<button class="btn btn-light btn-sm" name="stage" value="Awaiting information">Request information</button>
@endif
</form>
</div>
@endif
</div><aside class="col-lg-4">
<div class="panel"><h6>{{ $t->display_stage }}</h6>
@if($t->isResolved())
<p>{{ $admin?'Awaiting requester confirmation.':'Confirm the fix below or reply to reopen this ticket.' }}</p>
@endif
{{ $t->module }} · {{ $t->category }}<hr>
{{ ucfirst($t->priority) }} priority<br>Developer · {{ $t->assignedTo?->name??'Unassigned' }}
@if($admin)
@if(!$t->isClosed() && !$t->isResolved())
<hr>
@if(!$t->assigned_to)<p>Assign this ticket to start work.</p>@endif
@include('tickets.actions',['queue'=>false])
<hr><h6>Internal targets (EAT)</h6>
@if($t->paused_at)<strong>Paused</strong>
@else
@if(!$t->answered_at && $t->response_due)<p>First response due {{ $t->response_due }}</p>@endif
<p>Resolution due {{ $t->resolution_due ?? 'Unscheduled' }}</p>
@endif
@endif
<hr><h6>Technical record</h6><div class="message">{{ $t->technical??'No details yet' }}</div>
<hr><h6>Activity</h6>
@foreach($t->activities as $a)<p>{{ $a->description }}<br><small>{{ $a->created_at }} · User #{{ $a->user_id }}</small></p>@endforeach
@endif
</div></aside></div>
@endsection
