@extends('tickets.shell')
@section('workspace')
<form class="panel bar" action="{{ route('tickets.admin.reports') }}">
<label>Created from<input class="form-control" type="date" name="from" required value="{{ $from }}"></label>
<label>Through<input class="form-control" type="date" name="to" value="{{ $to }}" required></label>
<button class="btn btn-primary btn-sm">Apply dates</button>
<button class="btn btn-light btn-sm ms-auto" name="format" value="xlsx">Excel</button>
<button class="btn btn-light btn-sm" name="format" value="pdf">PDF</button>
</form>
@include('tickets.report-body')
@endsection
