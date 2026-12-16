@extends('tickets.shell')
@section('workspace')
<form class="panel mx-auto" style="max-width:780px" method="post" enctype="multipart/form-data" action="{{ route('tickets.store') }}">
@csrf
<h6 class="mb-3">Report an issue or request a change</h6>
<label>Subject<input required maxlength="150" class="form-control" name="subject" value="{{ old('subject') }}" placeholder="What happened?"></label>
<div class="row"><label class="col-md-6">Module or page<input required class="form-control" name="module" maxlength="150" value="{{ old('module',request('page')) }}"></label>
<label class="col-md-6">Request type<select class="form-select" name="category">@foreach($categories as $c)<option @selected(old('category')===$c)>{{ $c }}</option>@endforeach</select></label></div>
<label>Priority<select class="form-select" name="priority">@foreach(['low'=>'Low','medium'=>'Normal','high'=>'High','urgent'=>'Critical — work blocked'] as $k=>$v)<option value="{{ $k }}" @selected(old('priority','medium')===$k)>{{ $v }}</option>@endforeach</select></label>
<label>Description<textarea class="form-control" name="description" rows="7" required maxlength="3000" placeholder="Include the affected reference, steps to reproduce, expected result and business impact.">{{ old('description') }}</textarea></label>
@include('tickets.upload')
<button class="btn btn-primary btn-sm">Submit ticket</button>
</form>
@endsection
