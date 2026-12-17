@extends('layouts.main')
@section('styles')
<style>
.support-centre{max-width:1320px;margin:auto;padding:16px}
.support-centre .panel{background:white;border:1px solid #e0e6ed;border-radius:9px;padding:18px;margin-bottom:14px;overflow-wrap:anywhere}
.support-centre .bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.support-centre .bar>*{width:auto;max-width:100%}
.support-centre .bar input{flex:1 1 180px;min-width:0}
.support-centre label{display:block;margin-bottom:12px;font-weight:500}
.support-centre .form-control,.support-centre .form-select{font-size:inherit;margin-top:4px}
.support-centre .message{white-space:pre-wrap;line-height:1.65;margin:8px 0}
.support-centre .note{background:#fff7df;border-color:#edda9f}
.support-centre .metric{flex:1;min-width:125px;margin:0;padding:12px 16px}
.support-centre .metric strong{display:block;font-size:1.25rem}
.support-centre .table td{vertical-align:middle;padding:12px}
.support-centre .metric{color:#476078;border-top:3px solid #b8cddd}
.support-centre .metric strong{color:#172e47;margin-top:4px}
.support-centre .metric.is-current,.support-centre .metric:hover{border-color:#2368a4;background:#f3f9ff}
.support-centre .filters select{flex:1 1 140px;min-width:0}
.support-centre .filters .form-control,.support-centre .filters .form-select{margin:0;height:36px}
.support-centre .stage-pill{display:inline-block;border-radius:12px;background:#e9f3fb;color:#24587c;padding:3px 9px;white-space:nowrap}
.support-centre .table thead th{background:#f4f7fa;color:#465a70}
@media(max-width:640px){.support-centre{padding:10px}.support-centre .panel{padding:12px}.support-centre .metric{flex-basis:42%}.support-centre .filters input{flex-basis:100%}}
.ticket-actions{display:flex;gap:6px;flex-wrap:wrap;min-width:130px}
.ticket-actions dialog{width:min(440px,94vw);border:0;border-radius:12px;padding:22px;color:#243b52;white-space:normal;overflow-wrap:anywhere;margin:auto;max-height:90vh}
.ticket-actions dialog::backdrop{background:rgba(12,32,52,.45)}
.ticket-actions form{margin:0}
.support-centre .table td:first-child{white-space:normal;min-width:185px}
</style>
@endsection
@section('content')
<div class="page-body"><main class="support-centre">
<div class="bar">
<h5 class="me-auto mb-0">{{ $admin ?? false ? 'System support' : 'Support Centre' }}</h5>
@if(auth()->user()->hasRole(\App\Services\TicketSupport::CLIENT))
<a href="{{ route('tickets.my') }}">My tickets</a>
@if(auth()->user()->hasRole('directors')) <a href="{{ route('tickets.my',['queue'=>'all']) }}">All tickets</a> @endif
<a class="btn btn-primary btn-sm" href="{{ route('tickets.create') }}">Raise a ticket</a>
@endif
@if(auth()->user()->hasRole(\App\Services\TicketSupport::TEAM))
<a href="{{ route('tickets.admin.index') }}">Ticket queue</a>
@if(auth()->user()->hasRole('support_lead'))
<a href="{{ route('tickets.admin.reports') }}">Reports</a>
<a href="{{ route('tickets.admin.settings') }}">Settings &amp; team</a>
@endif
@endif
</div>
@if(session('support_success'))<div class="alert alert-success">{{ session('support_success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
@yield('workspace')
</main></div>
@endsection
