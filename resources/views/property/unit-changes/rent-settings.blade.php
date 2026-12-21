<dialog id="uc-settings-dialog" aria-labelledby="uc-settings-title">
    <div class="uc-head">
        <h2 id="uc-settings-title">Rent review reminders and cancellation</h2>
        <button type="button" class="btn uc-gear" aria-label="Close" onclick="this.closest('dialog').close()">&times;</button>
    </div>
    <form class="row g-3 mt-1" id="review-settings" action="{{ route('property.escalations.notification-settings.save') }}" method="post">
        @csrf
        <p class="text-muted small my-1">Reminders are sent 30 days before the effective date, or 10 days before for shorter notice. Approval steps are managed in Approval Setup.</p>
        @foreach(['notify_roles'=>'Roles to notify','cancel_roles'=>'Roles that can cancel a scheduled review'] as $field=>$title)
            <label class="col-md-6">{{ $title }}
                <select name="{{ $field }}[]" class="form-select" multiple size="5" required>
                    @foreach($rentRoles as $role)
                    <option value="{{ $role->name }}" @selected(in_array($role->name,$rentSettings?->$field ?? []))>{{ $role->display_name ?: $role->name }}</option>
                    @endforeach
                </select>
            </label>
        @endforeach
        <div class="col-12">
            <button class="btn btn-sm btn-primary">Save settings</button>
            <span role="status" class="ms-2"></span>
        </div>
    </form>
</dialog>
<script>
document.getElementById('review-settings').onsubmit=async function(event) {
    event.preventDefault();
    const status=this.querySelector('[role=status]'), button=this.querySelector('button');
    button.disabled=true;
    try {
        const res=await fetch(this.action,{method:'POST',body:new FormData(this),headers:{Accept:'application/json'}});
        const data=await res.json();
        status.textContent=data.error || data.message || 'Please check the selected roles.';
    } catch { status.textContent='Could not save these settings. Refresh and try again.'; }
    finally { button.disabled=false; }
};
</script>
