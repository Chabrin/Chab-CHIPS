@extends('layouts.main')
@section('content')
<div class="page-body uc"><div class="container-fluid">
    @include('property.unit-changes.shared')
    @include('property.unit-changes.messages')
    <a class="uc-back" href="{{ route('property.escalations.index') }}"><svg aria-hidden="true" viewBox="0 0 24 24"><use href="#uc-back"/></svg>Back to Rent Review</a>
    <div class="uc-head">
        <div><h1>Rent Review &middot; {{ $review->reference_number }}</h1>
        <p>{{ $review->property?->property_name }} / {{ $review->unit?->unit_code ?? 'All units' }}</p></div>
        <span class="uc-badge">{{ $review->status_label }}</span>
    </div>
    <div class="uc-panel">
        <div class="uc-compare">
            @foreach(['Previous rent'=>$review->previous_amount,'New rent'=>$review->new_amount] as $title=>$rent)
            <div class="uc-box {{ $loop->last?'uc-next':'' }}"><span class="uc-caption">{{ $title }}</span><strong>{{ is_numeric($rent)?'KES '.number_format($rent,2):'—' }}</strong></div>
            @endforeach
        </div>
        <dl class="row">
            @foreach(['Landlord'=>$review->client?->names,'Lease'=>$review->leaseAgreement?->ref_number,
                'Requested by'=>$review->createdBy?->name,'Effective date'=>$review->effective_date?->format('d M Y'),
                'Adjustment'=>$review->escalation_value.($review->escalation_type==='percentage'?'%':' KES'),
                'Notes'=>$review->notes] as $label=>$value)
                <div class="col-md-4 mb-3"><dt>{{ $label }}</dt><dd>{{ $value ?? '-' }}</dd></div>
            @endforeach
        </dl>
        </div><div class="uc-panel"><h2>Decision history</h2>
        <div class="table-responsive"><table class="table">
            <thead><tr><th>Stage</th><th>Staff</th><th>Action</th><th>Date</th><th>Notes</th></tr></thead>
            <tbody>@forelse($review->approvals as $decision)
                <tr><td>{{ $decision->step_label }}</td><td>{{ $decision->user?->name }}</td>
                    <td>{{ ucfirst($decision->action) }}</td><td>{{ $decision->date_time }}</td>
                    <td>{{ $decision->comments }}
                    @foreach(array_filter(explode(',',(string)$decision->documents)) as $path)
                        <a href="{{ asset('storage/'.$path) }}">Document {{ $loop->iteration }}</a>
                    @endforeach</td></tr>
            @empty<tr><td colspan="5">No decisions recorded.</td></tr>@endforelse</tbody>
        </table></div>
        @if($review->isPending() || $review->isApprovedPendingEffective())
            <p>This request started under the earlier approval process. Its original steps still apply.</p>
            @if($canReview || $canCancel)
            <form id="rent-action" method="post" enctype="multipart/form-data">
                @csrf
                <label class="w-100 mb-2">Decision notes<textarea name="comments" class="form-control" maxlength="2000"></textarea></label>
                @if($canReview)
                    <label class="w-100 mb-3">Supporting documents<input type="file" name="documents[]" multiple class="form-control"></label>
                    <button class="btn btn-primary" formnovalidate formaction="{{ route('property.escalations.approve',$review->id) }}">Approve</button>
                    <button class="btn btn-outline-danger" formaction="{{ route('property.escalations.reject',$review->id) }}">Reject</button>
                @else
                    <button class="btn btn-outline-danger" formaction="{{ route('property.escalations.cancel',$review->id) }}">Cancel review</button>
                @endif
                <p role="alert" class="mt-2 text-danger"></p>
            </form>
            <script>
            document.getElementById('rent-action').onsubmit = async function(event) {
                event.preventDefault();
                if(!event.submitter || this.dataset.busy) return;
                this.dataset.busy='1';
                try {
                    const res=await fetch(event.submitter.formAction,{method:'POST',body:new FormData(this),headers:{Accept:'application/json'}});
                    const data=await res.json();
                    if(!res.ok || data.error) throw Error(data.error || data.message);
                    location.reload();
                } catch(error) {
                    this.querySelector('[role=alert]').textContent=error.message || 'Refresh and check the current stage.';
                    delete this.dataset.busy;
                }
            };
            </script>
            @endif
        @endif
    </div></div>
</div>
@endsection
