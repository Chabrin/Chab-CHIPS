@extends('tickets.shell')
@section('workspace')
<div class="row">
<section class="col-xl-7">
<form class="panel" method="post" action="{{ route('tickets.admin.settings.save') }}">
@csrf
<h6>Internal deadlines</h6>
<p>Monday to Friday, Nairobi time. Changes apply to new, reopened and reprioritised requests. Feature requests only have a first response target.</p>
<div class="row">
@foreach(['start'=>'Opening hour (0–22)','end'=>'Closing hour (1–23)','warning'=>'Reminder (minutes)'] as $k=>$label)
<label class="col-sm-4">{{ $label }}<input class="form-control" type="number" name="{{ $k }}" value="{{ old($k,$cfg[$k]) }}" required></label>
@endforeach
</div>
<p class="text-muted">Use 24-hour times. Set reminder to zero to turn off advance notices.</p>
<div class="table-responsive"><table class="table"><thead><tr><th>Priority</th><th>Reply (minutes)</th><th>Resolve (minutes)</th></tr></thead>
<tbody>
@foreach($cfg['targets'] as $key=>$pair)
<tr><td>{{ ucfirst($key) }}</td>
@foreach($pair as $i=>$value)
<td><input class="form-control" type="number" min="1" max="43200" required aria-label="{{ $key }} {{ $i?'resolution':'response' }}" name="targets[{{ $key }}][{{ $i }}]" value="{{ old('targets.'.$key.'.'.$i,$value) }}"></td>
@endforeach
</tr>
@endforeach
</tbody></table></div>
<button class="btn btn-primary btn-sm">Save internal targets</button>
</form></section>
<section class="col-xl-5">
<div class="panel"><h6>Support team</h6>
@foreach($team as $user)
<div class="border-top py-3">
<strong>{{ $user->name }}</strong> {{ $user->id==auth()->id()?'(you)':'' }}
<div>{{ $user->email }}</div>
<small>{{ $user->roles->pluck('display_name')->implode(', ') }} &middot; {{ $user->block?'Suspended':'Active' }}</small>
@if($user->id!=auth()->id() && !$user->staff_id && !$user->staffLink()->exists() && $user->roles->count()===1 && $user->roles->first()->name==='support_lead')
<form class="mt-2" method="post" action="{{ route('tickets.admin.team.toggle',$user->id) }}">
@csrf
@method('PATCH')
<button name="block" value="{{ (int)!$user->block }}" class="btn btn-light btn-sm">{{ $user->block?'Restore login':'Suspend login' }}</button>
</form>
@endif
</div>
@endforeach
</div>
<details class="panel" @if($errors->hasAny(['name','email','password'])) open @endif><summary>Add a System Support Administrator</summary>
<p class="mt-3">Creates a separate login with full ticket and team management access. Share the temporary password securely. No email will be sent.</p>
<form method="post" action="{{ route('tickets.admin.team.create') }}">
@csrf
<label>Full name<input class="form-control" name="name" required value="{{ old('name') }}"></label>
<label>Login email<input type="email" class="form-control" name="email" required value="{{ old('email') }}"></label>
<label>Temporary password (12+ characters)<input type="password" class="form-control" name="password" minlength="12" autocomplete="new-password" required></label>
<label>Confirm password<input type="password" class="form-control" name="password_confirmation" autocomplete="new-password" required></label>
<button class="btn btn-primary btn-sm">Create administrator</button>
</form></details></section></div>
@endsection
