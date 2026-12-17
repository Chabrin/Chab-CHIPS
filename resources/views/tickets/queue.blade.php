@extends('tickets.shell')
@section('workspace')
<div class="bar">
@foreach(['New','In progress','Pending','Resolved','Closed','Reopened'] as $label)
<a class="panel metric {{ request('stage')===$label?'is-current':'' }}" href="{{ request()->url().'?'.http_build_query(['stage'=>$label,'queue'=>request('queue')==='all'?'all':null]) }}">{{ $label }}<strong>{{ $stats[$label]??0 }}</strong></a>
@endforeach
</div>
@if($admin)
<div class="bar">
@foreach([''=>'All','mine'=>'Assigned to me','unassigned'=>'Unassigned','overdue'=>'Overdue'] as $key=>$label)
<a class="btn btn-sm {{ (string)request('queue')===$key?'btn-primary':'btn-light' }}" href="?queue={{ $key }}">{{ $label }}</a>
@endforeach
<a class="ms-auto" href="{{ route('tickets.admin.export',request()->query()) }}">Export CSV</a>
</div>
@endif
<div class="panel">
<form class="bar filters">
@if(request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
<input type="hidden" name="queue" value="{{ request('queue') }}">
<input name="search" class="form-control" placeholder="Subject or ticket number" value="{{ request('search') }}">
<select class="form-select" name="priority"><option value="">All priorities</option>@foreach(['urgent','high','medium','low'] as $p)<option value="{{ $p }}" @selected(request('priority')===$p)>{{ ucfirst($p) }}</option>@endforeach</select>
<select class="form-select" name="stage"><option value="">All statuses</option>@foreach(['New',...\App\Http\Controllers\TicketController::STAGES,'Reopened','Closed'] as $s)<option @selected(request('stage')===$s)>{{ $s }}</option>@endforeach</select>
@if($admin)<select class="form-select" name="assigned_to"><option value="">All developers</option>@foreach($team as $u)<option value="{{ $u->id }}" @selected(request('assigned_to')==$u->id)>{{ $u->name }}</option>@endforeach</select>@endif
<button class="btn btn-sm btn-primary">Filter</button>
<a href="{{ request()->url().'?queue='.urlencode((string)request('queue')) }}">Reset</a>
</form>
<div class="table-responsive"><table class="table table-hover"><thead><tr><th>Request · {{ $tickets->total() }}</th><th>Priority</th><th>Status</th><th>Developer</th>@if($admin)<th>Next target (EAT)</th>@endif<th>Updated</th>@if($admin)<th>Actions</th>@endif</tr></thead><tbody>
@forelse($tickets as $t)
<tr><td><a href="{{ route($admin?'tickets.admin.show':'tickets.show',$t->encrypted_id) }}">{{ $t->subject }}</a><br><small class="text-muted">{{ $t->ticket_number }} · {{ $t->module ?: $t->category }} · {{ $t->user?->name }}</small></td>
<td class="{{ $t->priority==='urgent'?'text-danger fw-bold':'' }}">{{ ucfirst($t->priority) }}</td><td><span class="stage-pill">{{ $t->display_stage }}</span></td><td>{{ $t->assignedTo?->name??'Unassigned' }}</td>@if($admin)
@php($due = $t->answered_at ? $t->resolution_due : ($t->response_due ?? $t->resolution_due))
<td>
@if($t->isClosed() || $t->isResolved()) &mdash;
@elseif($t->paused_at) Paused
@elseif($due)
<span class="{{ now()->gte($due)?'text-danger fw-bold':'' }}">{{ now()->gte($due)?'Overdue ':'' }}{{ $t->answered_at?'Resolve':'Reply' }}<br>{{ \Illuminate\Support\Carbon::parse($due)->format('d M H:i') }}</span>
@else Unscheduled
@endif
</td>
@endif
<td>{{ $t->updated_at->diffForHumans() }}</td>
@if($admin)<td>@include('tickets.actions',['queue'=>true])</td>@endif
</tr>
@empty
<tr><td colspan="{{ $admin?7:5 }}" class="text-center py-4">No tickets in this view.</td></tr>
@endforelse
</tbody></table></div>{{ $tickets->links('pagination::bootstrap-5') }}</div>
@endsection
