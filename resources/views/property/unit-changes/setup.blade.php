@php
    $staffPicker=$exitFlow || array_key_exists('testing',$flow);
    $roleOptions=$exitFlow ? ($exitRoles ?? []) : ($roles ?? []);
    $submittedVersion=filter_var(old('version'), FILTER_VALIDATE_INT);
    $hasErrors=$editing===$key && $errors->any();
    $sameVersion=$editing===$key && $submittedVersion===(int)$flow['version'];
    $staleVersion=$editing===$key && $submittedVersion!==false && !$sameVersion;
    $steps=$editable && $sameVersion && is_array(old('steps')) ? array_values(old('steps')) : $flow['steps'];
    $maximum=$staffPicker?10:11;
@endphp
<dialog id="as-{{ $key }}" aria-labelledby="as-title-{{ $key }}" @if($hasErrors) aria-describedby="as-notice-{{ $key }}" @endif class="as-dialog">
    <div class="uc-head">
        <div><small>Approval Setup &middot; Version {{ $flow['number'] }}</small><h2 id="as-title-{{ $key }}">{{ $flow['name'] }}</h2></div>
        <button type="button" class="btn uc-gear" data-close aria-label="Close">&times;</button>
    </div>
    <form action="{{ $flow['url'] }}" method="post" data-max="{{ $maximum }}">
        <div class="as-body">
            @if($hasErrors)
                <div id="as-notice-{{ $key }}" class="as-notice{{ $staleVersion ? ' as-notice-warning' : '' }}" role="alert">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-{{ $staleVersion ? 'clock' : 'cross' }}"/></svg>
                    <div>
                        @if($staleVersion)
                            <strong>This workflow has changed</strong>
                            <p>Your changes weren’t published. You’re viewing version {{ $flow['number'] }}. Check Version history before reapplying any changes.</p>
                        @else
                            <strong>Changes weren’t published</strong>
                            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
                        @endif
                    </div>
                </div>
            @endif
            <p>{{ $flow['hint'] }}</p>
            @if($editable)
                @csrf
                <input type="hidden" name="workflow_key" value="{{ $key }}">
                <input type="hidden" name="version" value="{{ $flow['version'] }}">
            @elseif($exitFlow && !($flow['enabled'] ?? true) && $canManageWorkflows)
                <p class="uc-note">Apply the Tenant Exit approval migration to edit this workflow.</p>
            @endif
            <div class="as-step as-fixed"><b>1</b><div><strong>Assigned Field Officer</strong>
                <small>{{ $exitFlow?'Confirms and submits the move-out.':'Signs and submits the request.' }}</small></div></div>
            <div data-steps>
            @foreach($steps as $i=>$step)
                <div class="as-step">
                    <b>{{ $i+2 }}</b>
                    @if($editable)
                    <label>Approver role
                        <select class="form-select" name="steps[{{ $i }}][role_id]" required data-field="role_id">
                            <option value="">Select a role</option>
                            @foreach($roleOptions as $role)
                                <option value="{{ $role->id }}" @selected(($step['role_id'] ?? null)==$role->id)>{{ $role->display_name ?: $role->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    @if($staffPicker)
                    <label>Reviewer
                        <select class="form-select" name="steps[{{ $i }}][user_id]" data-field="user_id" data-user="{{ $step['user_id'] ?? '' }}">
                            <option value="">Eligible staff in this role</option>
                        </select>
                        <small class="text-danger" role="status" hidden>No active reviewer in this role</small>
                    </label>
                    @endif
                    <div class="as-controls">
                        @foreach(['up'=>'Move up','down'=>'Move down','remove'=>'Remove step'] as $op=>$label)
                        <button type="button" data-op="{{ $op }}" aria-label="{{ $label }}" title="{{ $label }}"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="#uc-{{ $op }}"/></svg></button>
                        @endforeach
                    </div>
                    @else
                    <div><strong>{{ $step['label'] }}</strong>@if($exitFlow && $loop->last)<small>Gives final vacancy approval and releases the unit.</small>@endif</div>
                    @endif
                </div>
            @endforeach
            </div>
            @if($editable)
            <button type="button" class="uc-link" data-op="add">+ Add {{ $exitFlow?'vacancy review':'step' }}</button>
            <small class="d-block">Zone Managers follow the property’s assigned zone. {{ $key==='claim'?'The Assistant Auditor may verify and later apply the same claim.':'Each review requires a different person.' }}</small>
            @endif
            @if($exitFlow)
            <div class="as-step as-fixed"><b>{{ count($steps)+2 }}</b><div><strong>Assigned Field Officer</strong><small>Submits the proposed settlement.</small></div></div>
            <div class="as-step as-fixed"><b>{{ count($steps)+3 }}</b>
                <div><strong>Accounts</strong><small>Verifies the settlement and closes the tenant account.</small></div>
                @if($editable)
                <label>Financial reviewer
                    <select class="form-select" name="accountant_id">
                        <option value="">Eligible Accounts staff</option>
                        @php($selectedAccountant = $sameVersion ? old('accountant_id') : $exitVersion['accountant_id'])
                        @if($selectedAccountant && !$exitAccounts->contains('id', $selectedAccountant))
                            <option value="{{ $selectedAccountant }}" selected>Unavailable reviewer - replace</option>
                        @endif
                        @foreach($exitAccounts as $user)
                            <option value="{{ $user->id }}" @selected($selectedAccountant==$user->id)>{{ $user->name }}</option>
                        @endforeach
                    </select>
                </label>
                @endif
            </div>
            <p class="uc-note">A Director can approve the vacancy, prepare settlement and close the account directly. Decisions are recorded in the review history.</p>
            @endif
            @if($editable && array_key_exists('testing',$flow))
            <label class="as-test"><input type="checkbox" name="direct" value="1" @checked($sameVersion?old('direct',false):$flow['testing'])> Allow Director direct approval in local, testing and staging environments</label>
            @endif
            @if($editable)
            <details class="as-history">
                <summary>Version history</summary>
                @forelse($flow['history'] as $previous)
                @php($priorSteps=is_array($previous->steps)?$previous->steps:json_decode($previous->steps,true))
                <div><strong>Version {{ $previous->number ?? $previous->version }}</strong> &middot; {{ $previous->name ?? $previous->author->name ?? 'Initial setup' }} &middot; {{ $previous->created_at }}
                    <small>{{ implode(' → ',array_column($priorSteps,'label')) }}</small>
                    @if(isset($previous->direct))<small>Director testing {{ $previous->direct?'on':'off' }}</small>@endif
                    @if($exitFlow)<small>Accounts &middot; {{ $previous->accountant_id ? ($exitAccounts->firstWhere('id',$previous->accountant_id)?->name ?? '#'.$previous->accountant_id) : 'Eligible Accounts staff' }}</small>@endif
                </div>
                @empty
                <small>Original approval sequence. No changes published yet.</small>
                @endforelse
                @if($exitFlow && $flow['number']>1)<small>Version 1 &middot; Zone Manager → Internal Auditor</small>@endif
            </details>
            @endif
        </div>
        <footer>
            <button type="button" class="btn uc-secondary" data-close>{{ $editable?'Cancel':'Close' }}</button>
            @if($editable)<button type="submit" class="btn btn-primary">Publish New Version</button>@endif
        </footer>
    </form>
</dialog>
