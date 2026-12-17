@php($lead = auth()->user()->hasRole('support_lead'))
@php($mine = $t->assigned_to == auth()->id())
<div class="ticket-actions">
@if(!$t->isClosed() && !$t->isResolved())
@if(!$t->assigned_to)
<form method="post" action="{{ route('tickets.admin.assign',$t->encrypted_id) }}">
@csrf
@method('PATCH')
<input type="hidden" name="assigned_to" value="{{ auth()->id() }}">
<input type="hidden" name="priority" value="{{ $t->priority }}">
<button class="btn btn-primary btn-sm" name="claim" value="1">Assign to me</button>
</form>
@endif
@if($lead || $mine)
<button type="button" class="btn btn-light btn-sm" onclick="this.nextElementSibling.showModal()">{{ $t->assigned_to?'Update':'Assign' }}</button>
<dialog aria-label="Manage ticket">
<button type="button" class="btn-close float-end" aria-label="Close" onclick="this.closest('dialog').close()"></button>
<h5>{{ $t->assigned_to?'Update ticket':'Assign ticket' }}</h5>
<p>{{ $t->subject }}</p>
@if($t->assigned_to)
<form method="post" action="{{ route('tickets.admin.status',$t->encrypted_id) }}">
@csrf
@method('PATCH')
<label>Status<select name="stage" class="form-select">
<option>In progress</option><option @selected($t->display_stage==='Pending')>Pending</option>
</select></label>
<p class="text-muted">Pending pauses the timer until the requester replies or you resume work.</p>
<button class="btn btn-primary btn-sm">Update status</button>
</form>
<hr>
@endif
@if($lead)
<form method="post" action="{{ route('tickets.admin.assign',$t->encrypted_id) }}">
@csrf
@method('PATCH')
<label>Find developer<input type="search" class="form-control" placeholder="Search by name" oninput="for(const o of this.form.elements.assigned_to.options) o.hidden=!!o.value &amp;&amp; !o.text.toLowerCase().includes(this.value.toLowerCase())"></label>
<label>Developer<select class="form-select" name="assigned_to" required>
<option value="">Select a developer</option>
@foreach($team as $u)
<option value="{{ $u->id }}" @selected($u->id==$t->assigned_to)>{{ $u->name }}</option>
@endforeach
</select></label>
<label>Priority<select class="form-select" name="priority">
@foreach(['urgent','high','medium','low'] as $p)
<option value="{{ $p }}" @selected($p===$t->priority)>{{ ucfirst($p) }}</option>
@endforeach
</select></label>
<button class="btn btn-primary btn-sm">Save assignment</button>
</form>
@endif
</dialog>
@if($t->assigned_to)
<button type="button" class="btn btn-success btn-sm" onclick="this.nextElementSibling.showModal()">Resolve ticket</button>
<dialog aria-label="Resolve ticket">
<h5>Resolve ticket</h5>
<p>{{ $t->subject }}</p>
<form method="post" enctype="multipart/form-data" action="{{ route('tickets.admin.reply',$t->encrypted_id) }}">
@csrf
<input type="hidden" name="stage" value="Resolved">
<label>Resolution summary for the requester<textarea class="form-control" required maxlength="5000" rows="4" name="body"></textarea></label>
<label>Private technical notes (optional)<textarea class="form-control" maxlength="10000" name="technical"></textarea></label>
@include('tickets.upload')
<p>Attachments are visible to the requester.</p>
<button class="btn btn-light btn-sm" type="button" onclick="this.closest('dialog').close()">Cancel</button>
<button type="submit" class="btn btn-success btn-sm">Confirm resolution</button>
<span role="status" class="ms-2"></span>
<script>
(() => {
    const form = document.currentScript.closest('form');
    const submit = form.querySelector('button[type="submit"]');
    const status = form.querySelector('[role="status"]');
    form.addEventListener('submit', event => {
        if (submit.disabled) return event.preventDefault();
        submit.disabled = true;
        status.textContent = 'Saving resolution…';
    });
    window.addEventListener('pageshow', () => {
        submit.disabled = false;
        status.textContent = '';
    });
})();
</script>
</form>
</dialog>
@endif
@endif
@endif
@if($queue && ($t->isClosed() || $t->isResolved() || (!$lead && !$mine && $t->assigned_to)))
<a href="{{ route('tickets.admin.show',$t->encrypted_id) }}">View</a>
@endif
</div>
