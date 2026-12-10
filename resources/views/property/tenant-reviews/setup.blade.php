@extends('layouts.main')
@section('content')
<div class="page-body container-fluid">
    <h1>Approval Setup</h1>
    @if($canManageWorkflows)
        <nav class="d-flex gap-2 mb-3" aria-label="Approval setup sections">
            <a href="#tenant-approval" class="btn btn-outline-primary">Tenant onboarding</a>
            <a href="#returns-approval" class="btn btn-outline-primary">Client returns</a>
            <a href="#tenant-exit-approval" class="btn btn-outline-primary">Tenant Exit</a>
        </nav>
    @endif
    @if(session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    <section class="border rounded p-3 mb-4" id="tenant-exit-approval" aria-labelledby="tenant-exit-approval-title">
        <h2 id="tenant-exit-approval-title" class="h5 mb-0">Tenant Exit Approval</h2>
        <ol class="my-3">
            <li><strong>Assigned Field Officer.</strong> Confirms and submits the move-out.</li>
            <li><strong>Assigned Zone Manager.</strong> Reviews the vacancy.</li>
            <li><strong>Internal Auditor.</strong> Gives final vacancy approval and releases the unit.</li>
            <li><strong>Assigned Field Officer.</strong> Submits the proposed settlement.</li>
            <li><strong>Accounts.</strong> Verifies the settlement and closes the tenant account.</li>
        </ol>
        <p class="mb-0">Accounts can see the billing handover as soon as the move-out is submitted. A Director can approve the vacancy directly, prepare the settlement and close the account. Direct decisions are recorded in the review history.</p>
    </section>
    @if($canManageWorkflows)
    <h2 id="tenant-approval">New Tenant Onboarding</h2>
    <p>The preparing Field Officer signs when saving the tenant. Choose the approval roles that follow. The last step gives final approval to the tenant and lease.</p>
    <p>Before adding an approver role, grant it the <strong>New Tenant Approvals</strong> module and the <strong>view_tenant_onboarding</strong> and <strong>review_tenant_onboarding</strong> permissions in Roles. Selecting a role here does not grant those permissions.</p>
    <p>Publishing applies the new sequence to new tenant submissions. Reviews already in progress, including returned corrections, keep their saved version.</p>
    <form id="tenant-workflow-form" action="{{ route('tenant-reviews.publish') }}" method="POST">
        @csrf
        <input type="hidden" name="version" value="{{ $version->id }}">
        <p><strong>First step</strong> · {{ $version->steps[0]['label'] }} · Save and Sign</p>
        <div id="tenant-workflow-steps">
            @foreach(array_slice($version->steps, 1) as $index => $step)
            <div class="workflow-step border rounded p-3 mb-2 d-flex align-items-end flex-wrap gap-2">
                <label class="flex-grow-1">Approver role
                    <select name="steps[{{ $index }}][role_id]" class="form-select" required>
                    @foreach($roles as $role)<option value="{{ $role->id }}" @selected($role->id == $step['role_id'])>{{ $role->display_name ?: $role->name }}</option>@endforeach
                    </select>
                </label>
                <button type="button" class="btn btn-outline-secondary" data-move="up" aria-label="Move step up">Move up</button>
                <button type="button" class="btn btn-outline-secondary" data-move="down" aria-label="Move step down">Move down</button>
                <button type="button" class="btn btn-outline-danger" data-remove>Remove step</button>
            </div>
            @endforeach
        </div>
        <p>Zone Manager steps use the manager assigned to the property's zone. Other steps allow an active account holding the selected role. Each approval needs a different person, and the preparer cannot approve a later step.</p>
        <button type="button" class="btn btn-outline-primary" id="tenant-workflow-add">Add step</button>
        <button class="btn btn-primary">Publish New Version</button>
    </form>
    <h2 class="mt-4">Published tenant versions</h2>
    <div class="table-responsive"><table class="table">
        <thead><tr><th>Version</th><th>Sequence</th><th>Published by</th><th>Published on</th></tr></thead>
        <tbody>@foreach($history as $published)
            <tr><td>{{ $published->number }}</td><td>{{ implode(' → ', array_column($published->steps, 'label')) }}</td><td>{{ $published->author->name ?? 'Initial setup' }}</td><td>{{ $published->created_at }}</td></tr>
        @endforeach</tbody>
    </table></div>

    <section id="returns-approval" class="mt-5 pt-3 border-top" aria-labelledby="returns-approval-heading">
        <h2 id="returns-approval-heading">Client Returns Approval</h2>
        @if($returnVersion ?? null)
        <p>The assigned Field Officer completes Level 1 by forwarding the return. Choose the approval roles that follow. The last configured step gives final return approval.</p>
        <p>Before selecting a role, grant it the <strong>Returns List</strong> module and <strong>review_client_returns</strong> permission in Roles. Selecting a role here does not grant access to generate returns.</p>
        <p>Publishing applies to newly generated returns. Existing returns, including drafts and returned corrections, keep their saved version. Directors and accountants can still give direct final approval at any pending stage.</p>
        <form id="return-workflow-form" action="{{ route('return-approval-setup.publish') }}" method="POST">
            @csrf
            <input type="hidden" name="version" value="{{ $returnVersion->id }}">
            <p><strong>Level 1</strong> &middot; Assigned Field Officer &middot; Forward for approval</p>
            <div id="return-workflow-steps">
                @foreach(array_slice($returnVersion->steps, 1) as $index => $step)
                <div class="workflow-step border rounded p-3 mb-2 d-flex align-items-end flex-wrap gap-2">
                    <label class="flex-grow-1">Approver role
                        <select name="steps[{{ $index }}][role_id]" class="form-select" required>
                        @foreach($roles as $role)<option value="{{ $role->id }}" @selected($role->id == $step['role_id'])>{{ $role->display_name ?: $role->name }}</option>@endforeach
                        </select>
                    </label>
                    <button type="button" class="btn btn-outline-secondary" data-move="up" aria-label="Move return step up">Move up</button>
                    <button type="button" class="btn btn-outline-secondary" data-move="down" aria-label="Move return step down">Move down</button>
                    <button type="button" class="btn btn-outline-danger" data-remove>Remove step</button>
                </div>
                @endforeach
            </div>
            <p>Zone Manager steps use the manager assigned to the property's zone. Other steps use the selected role. Normal approvals require different people; the preparer cannot approve a later step.</p>
            <button type="button" class="btn btn-outline-primary" id="return-workflow-add">Add step</button>
            <button class="btn btn-primary">Publish New Version</button>
        </form>
        <h3 class="mt-4">Published returns versions</h3>
        <div class="table-responsive"><table class="table">
            <thead><tr><th>Version</th><th>Sequence</th><th>Published by</th><th>Published on</th></tr></thead>
            <tbody>@foreach($returnHistory as $published)
                <tr><td>{{ $published->number }}</td><td>{{ implode(' → ', array_column($published->steps, 'label')) }}</td><td>{{ $published->author->name ?? 'Initial setup' }}</td><td>{{ $published->created_at }}</td></tr>
            @endforeach</tbody>
        </table></div>
        @else
        <p>Apply the flexible returns approval migration to enable returns setup. Tenant onboarding setup remains available.</p>
        @endif
    </section>
    @endif
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    function initialiseWorkflow(formId, listId, addId) {
    const form = document.getElementById(formId);
    const list = document.getElementById(listId);
    const add = document.getElementById(addId);
    if (!form || !list || !list.firstElementChild) return;
    const template = list.firstElementChild.cloneNode(true);

    function refreshSteps() {
        const rows = Array.from(list.children);
        rows.forEach(function (row, index) {
            row.querySelector('select').name = 'steps[' + index + '][role_id]';
            row.querySelector('[data-move="up"]').disabled = index === 0;
            row.querySelector('[data-move="down"]').disabled = index === rows.length - 1;
            row.querySelector('[data-remove]').disabled = rows.length === 1;
        });
        add.disabled = rows.length >= 11;
    }

    form.addEventListener('click', function (event) {
        const button = event.target.closest('button');
        if (!button || button.type === 'submit') return;
        if (button === add && list.children.length < 11) {
            list.append(template.cloneNode(true));
        } else {
            const row = button.closest('.workflow-step');
            if (!row) return;
            if (button.hasAttribute('data-remove') && list.children.length > 1) row.remove();
            if (button.dataset.move === 'up' && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
            if (button.dataset.move === 'down' && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
        }
        refreshSteps();
    });
    refreshSteps();
    }
    initialiseWorkflow('tenant-workflow-form', 'tenant-workflow-steps', 'tenant-workflow-add');
    initialiseWorkflow('return-workflow-form', 'return-workflow-steps', 'return-workflow-add');
});
</script>
@endsection
