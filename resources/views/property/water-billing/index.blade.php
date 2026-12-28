@extends('layouts.main')
@section('content')
<div class="page-body"><div class="container-fluid">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3 gap-2">
        <div><h4 class="mb-1">Water Billing</h4><p class="text-muted mb-0">Find a property to manage water invoices and billing settings.</p></div>
        @if($clientId)<a class="btn btn-outline-secondary btn-sm" href="{{ route('water-billing.index',['month'=>$month]) }}">All properties</a>@endif
    </div>
    <div class="card">
        <div class="card-body pb-2">
            <form method="get" action="{{ route('water-billing.index') }}" class="row g-2 align-items-end" role="search">
                @if($clientId)<input type="hidden" name="client" value="{{ $clientId }}">@endif
                <input type="hidden" name="month" value="{{ $month }}">
                <div class="col-md-6 col-lg-5">
                    <label for="property-search" class="form-label">Find property</label>
                    <div class="input-group"><span class="input-group-text bg-white"><i class="fa fa-search" aria-hidden="true"></i></span><input id="property-search" class="form-control" name="q" type="search" value="{{ $search }}" placeholder="Property name or reference, e.g. 259E" maxlength="120" autocomplete="off"></div>
                </div>
                <div class="col-auto"><button type="submit" class="btn btn-primary">Search</button></div>
                @if($search!=='')<div class="col-auto"><a class="btn btn-light" href="{{ route('water-billing.index',array_filter(['client'=>$clientId,'month'=>$month])) }}">Clear</a></div>@endif
            </form>
            <div class="d-flex flex-wrap align-items-center justify-content-between pt-3 pb-2 gap-2">
                <span class="text-muted small">{{ number_format($properties->total()) }} {{ \Illuminate\Support\Str::plural('property',$properties->total()) }}{{ $search!==''?' found':'' }}{{ $clientId?' · Selected client':'' }}</span>
                <span class="small text-muted">Showing {{ $properties->firstItem() ?? 0 }}–{{ $properties->lastItem() ?? 0 }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead><tr><th>Property name</th><th>Reference</th><th class="text-end">Action</th></tr></thead>
                    <tbody>@forelse($properties as $property)
                        <tr><td class="fw-semibold py-2"><a class="text-body" href="{{ route('water-billing.show',['id'=>$property->id,'month'=>$month]) }}">{{ $property->property_name }}</a></td><td>{{ $property->reference_number }}</td><td class="text-end"><a class="btn btn-sm btn-outline-primary" href="{{ route('water-billing.show',['id'=>$property->id,'month'=>$month]) }}">Manage billing</a></td></tr>
                    @empty<tr><td colspan="3" class="text-center text-muted py-4">No matching properties. Try another name or reference.</td></tr>@endforelse</tbody>
                </table>
            </div>
            @if($properties->hasPages())<div class="pt-3">{{ $properties->links('pagination::bootstrap-5') }}</div>@endif
        </div>
    </div>
</div></div>
@endsection
