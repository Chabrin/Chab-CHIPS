{{--
    The tax exemption details that go with a Disability answer of YES: the day the certificate expires and the certificate itself.
    Shown under the Disability box only while YES is chosen (public/assets/js/staff-disability.js shows and hides it and marks the
    fields required). The server makes the same rules (App\Services\StaffDisability).

    $disability          the answer on the form now (YES / NO / blank)
    $expiry              the expiry date to show (Y-m-d)
    $requiredAttribute   'required' on Add Staff and the onboarding form, 'data-required' on Edit Staff (the way each form marks a required field)
    $carried             Add Staff: the certificate already held for this form (onboarding or draft): ['name' =>, 'url' =>, 'from' =>] or null
    $document            Edit Staff: the certificate on file (an EmployeeDocument) or null
    $canOpenDocuments    Edit Staff: whether this person may open staff documents
    $storedYes           Edit Staff: the record already says YES (so an older record without the details can still be saved)
    $hadDate             Edit Staff: the record already has an expiry date
    $minToday            true when the date cannot be in the past (a new staff member)
--}}
@php
    $requiredAttribute = $requiredAttribute ?? 'required';
    $carried = $carried ?? null;
    $document = $document ?? null;
    $storedYes = $storedYes ?? false;
    $hadDate = $hadDate ?? false;
    $minToday = $minToday ?? false;
    $isYes = \App\Services\StaffDisability::isYes($disability ?? null);
    $hasFile = $carried !== null || $document !== null;
@endphp
<div class="col-12 {{ $isYes ? '' : 'd-none' }}" id="disabilityFields"
     data-required-attribute="{{ $requiredAttribute }}" data-stored-yes="{{ $storedYes ? '1' : '0' }}" data-had-date="{{ $hadDate ? '1' : '0' }}" data-has-file="{{ $hasFile ? '1' : '0' }}">
    <div class="row">
        <div class="col-md-4 mb-3">
            <label for="disability_exemption_expiry" class="form-label">Tax exemption certificate expiry date</label>
            <input type="date" class="form-control @error('disability_exemption_expiry') is-invalid @enderror" id="disability_exemption_expiry" name="disability_exemption_expiry"
                   value="{{ $expiry }}" @if($minToday) min="{{ now()->toDateString() }}" @endif>
            <small class="text-muted d-block">HR is reminded before it runs out.</small>
            @error('disability_exemption_expiry')
            <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>
        <div class="col-md-8 mb-3">
            <label for="disability_certificate" class="form-label">Tax exemption certificate</label>
            @if($document)
            <div class="d-flex align-items-center justify-content-between mb-2 p-2 bg-white border rounded">
                <div class="text-truncate me-2" style="font-size:0.85rem;" title="{{ $document->file_name }}">
                    <span class="material-symbols-outlined" style="font-size:16px; vertical-align:middle;">description</span>
                    {{ $document->file_name }}
                </div>
                <div class="d-flex gap-1 flex-shrink-0">
                    @if(!empty($canOpenDocuments))
                    <a href="{{ route('documents.view', $document->id) }}" target="_blank" class="btn btn-sm btn-outline-primary">View</a>
                    <a href="{{ route('documents.download', $document->id) }}" class="btn btn-sm btn-outline-success">Download</a>
                    @else
                    <span class="text-muted small">HR only</span>
                    @endif
                </div>
            </div>
            @endif
            <input type="file" class="form-control @error('documents.disability') is-invalid @enderror" id="disability_certificate" name="documents[disability]" accept=".pdf,.png,.jpg,.jpeg">
            @if($carried)<small class="d-block text-success">{{ $carried['from'] }}: {{ $carried['name'] }} <a href="{{ $carried['url'] }}" target="_blank" rel="noopener">Preview</a>. Upload a file only to replace it.</small>@endif
            @if($document)<small class="d-block text-muted">Choose a file only if you want to replace the current one.</small>@endif
            <small class="text-muted d-block">The certificate that shows the tax exemption (PDF or image, up to 5 MB).</small>
            @error('documents.disability')
            <div class="invalid-feedback d-block">{{ $message }}</div>
            @enderror
        </div>
    </div>
</div>
