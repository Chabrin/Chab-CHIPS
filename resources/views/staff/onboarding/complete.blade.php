@extends('staff.onboarding.public-layout')
@section('title', 'Staff onboarding')

@section('hero')
<section class="ob-hero">
    <div class="ob-hero-inner">
        <div>
            <p class="ob-eyebrow">Staff onboarding</p>
            <h1>Welcome to Chabrin Agencies</h1>
            <p>Please complete your details below. This form is private and will be reviewed by HR. Your job and company details will be added by HR.</p>
            <div class="ob-for">
                <span>Invitation for <strong>{{ $invitation->recipient_email }}</strong></span>
                <span>Link expires <strong>{{ $invitation->expires_at->format('D, d M Y \a\t H:i') }}</strong></span>
            </div>
        </div>
        <div class="ob-ready">
            <h2>Have these ready</h2>
            <ul>
                <li>Your National ID or passport (a clear copy)</li>
                <li>Your KRA PIN certificate</li>
                <li>Your bank account details</li>
                <li>Your SHA and NSSF numbers</li>
            </ul>
        </div>
    </div>
</section>
@endsection

@section('content')
@php
$err = fn ($field) => $errors->has($field) ? '<small class="error">' . e($errors->first($field)) . '</small>' : '';
$sel = fn ($field, $value) => (string) old($field) === (string) $value ? 'selected' : '';
// The sections of the form, in order: key => [title, optional]
$steps = [
    'personal' => ['Personal information', false],
    'contact' => ['Contact and next of kin', false],
    'media' => ['Photo and signature', true],
    'banking' => ['Banking and statutory', false],
    'documents' => ['Documents and HELB', false],
    'consent' => ['Data protection', false],
];
@endphp
<div class="ob-layout">
    <aside class="ob-aside" aria-label="Your progress">
        <div class="ob-progress">
            <div class="ob-progress-top"><span>Your progress</span><strong id="obProgressLabel">0 of 5</strong></div>
            <div class="ob-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="obProgress"><span id="obProgressBar"></span></div>
            <ol class="ob-steps">
                @foreach($steps as $key => [$title, $optional])
                <li><a href="#sec-{{ $key }}" data-step="{{ $key }}"><span class="ob-dot">{{ $loop->iteration }}</span><span>{{ $title }}</span>@if($optional)<span class="ob-opt">Optional</span>@endif</a></li>
                @endforeach
            </ol>
        </div>
    </aside>

    <div>
        @if($errors->any())<div class="alert alert-danger ob-error-summary" role="alert" id="obErrors">Please correct the errors shown below and resubmit. For security, any files you selected must be chosen again.</div>@endif
        <form id="onboardingForm" method="POST" enctype="multipart/form-data" data-file-slots action="{{ route('staff.onboarding.submit', ['token'=>$token]) }}">@csrf

        <section class="ob-card" id="sec-personal" data-section="personal">
            <div class="ob-card-head"><span class="ob-num">1</span><div><h2>Personal information</h2><p>Tell us about yourself. Fields marked * are required.</p></div></div>
            <div class="row">
        <div class="col-md-6"><label class="form-label">Full names</label><input name="full_names" class="form-control" value="{{ old('full_names') }}" required>{!! $err('full_names') !!}</div>
        <div class="col-md-3"><label class="form-label">Gender</label><select name="gender" class="form-select" required><option value="">Select</option>@foreach(['Male','Female'] as $o)<option {{ $sel('gender',$o) }}>{{ $o }}</option>@endforeach</select>{!! $err('gender') !!}</div>
        <div class="col-md-3"><label class="form-label">Date of birth</label><input type="date" name="birth_date" value="{{ old('birth_date') }}" max="{{ now()->subDay()->toDateString() }}" class="form-control" required>{!! $err('birth_date') !!}</div>
        <div class="col-md-4"><label class="form-label">Birth place</label><input name="birth_place" value="{{ old('birth_place') }}" class="form-control">{!! $err('birth_place') !!}</div>
        <div class="col-md-4"><label class="form-label" for="national_id">National ID</label><input id="national_id" name="national_id" value="{{ old('national_id') }}" class="form-control" required>{!! $err('national_id') !!}</div>
        <div class="col-md-4"><label class="form-label" for="passport">Passport (if applicable)</label><input id="passport" name="passport" value="{{ old('passport') }}" class="form-control">{!! $err('passport') !!}</div>
        <div class="col-md-4"><label class="form-label">Marital status</label><select name="marital" class="form-select" required><option value="">Select</option>@foreach(['Single','Married','Divorced','Widowed'] as $o)<option {{ $sel('marital',$o) }}>{{ $o }}</option>@endforeach</select>{!! $err('marital') !!}</div>
        <div class="col-md-4"><label class="form-label">Spouse name (if applicable)</label><input name="spouse_name" value="{{ old('spouse_name') }}" class="form-control">{!! $err('spouse_name') !!}</div>
        @include('staff.partials.citizenship-fields', ['nationality' => old('nationality'), 'residency' => old('residency_status'), 'permitNumber' => old('work_permit_number'), 'permitExpiry' => old('work_permit_expiry'), 'requiredAttribute' => 'required'])
        <div class="col-md-4"><label class="form-label" for="disability">Disability</label><select id="disability" name="disability" class="form-select" required><option value="">Select</option>@foreach(['YES','NO'] as $o)<option {{ $sel('disability',$o) }}>{{ $o }}</option>@endforeach</select>{!! $err('disability') !!}</div>
        @include('staff.partials.disability-fields', ['disability' => old('disability'), 'expiry' => old('disability_exemption_expiry'), 'requiredAttribute' => 'required', 'minToday' => true])
            </div>
        </section>

        <section class="ob-card" id="sec-contact" data-section="contact">
            <div class="ob-card-head"><span class="ob-num">2</span><div><h2>Contact and next of kin</h2><p>How HR can reach you, and who to call in an emergency.</p></div></div>
            <div class="row">
        <div class="col-md-4"><label class="form-label">Mobile number</label><input type="tel" name="mobile_number" value="{{ old('mobile_number') }}" class="form-control" placeholder="+254 7XX XXX XXX" autocomplete="tel" data-mobile-format required><small>Start with the country code, like +254.</small>{!! $err('mobile_number') !!}</div>
        <div class="col-md-4"><label class="form-label">Personal email</label><input type="email" name="personal_email" value="{{ old('personal_email', $invitation->recipient_email) }}" class="form-control" required>{!! $err('personal_email') !!}</div>
        <div class="col-md-4"><label class="form-label">Address</label><input name="address" value="{{ old('address') }}" class="form-control">{!! $err('address') !!}</div>
        <div class="col-md-4"><label class="form-label">District</label><input name="district" value="{{ old('district') }}" class="form-control">{!! $err('district') !!}</div>
        <div class="col-md-4"><label class="form-label">Location</label><input name="location" value="{{ old('location') }}" class="form-control">{!! $err('location') !!}</div>
        <div class="col-md-4"><label class="form-label">Sub location</label><input name="sub_location" value="{{ old('sub_location') }}" class="form-control">{!! $err('sub_location') !!}</div>
                <div class="col-12"><h3 class="ob-subhead">Next of kin</h3></div>
        <div class="col-md-6"><label class="form-label">Next of kin names</label><input id="kins_names" name="kins_names" value="{{ old('kins_names') }}" class="form-control">{!! $err('kins_names') !!}</div>
        <div class="col-md-6"><label class="form-label">Relationship to you</label><select id="kins_relationship" name="kins_relationship" class="form-select"><option value="">Select</option>@foreach(\App\Models\Staff::KIN_RELATIONSHIPS as $o)<option {{ $sel('kins_relationship',$o) }}>{{ $o }}</option>@endforeach</select><small>Needed once you enter a next of kin name.</small>{!! $err('kins_relationship') !!}</div>
        <div class="col-md-4"><label class="form-label">Next of kin Mobile number</label><input type="tel" id="kins_mobile_number" name="kins_mobile_number" value="{{ old('kins_mobile_number') }}" class="form-control" placeholder="+254 7XX XXX XXX" autocomplete="tel" data-mobile-format><small>Their number, starting with the country code, like +254.</small>{!! $err('kins_mobile_number') !!}</div>
            </div>
        </section>

        <section class="ob-card" id="sec-media" data-section="media">
            <div class="ob-card-head"><span class="ob-num">3</span><div><h2>Photo and signature <span class="ob-optional-tag">Optional</span></h2><p>A clear photo and your signature for your staff record. You can skip this and HR will ask later.</p></div></div>
            <div class="row g-3"><div class="col-md-6"><label class="form-label">Profile photo (JPG/PNG, max 2 MB)</label><input type="file" name="staff_photo" class="form-control" accept=".jpg,.jpeg,.png,image/jpeg,image/png"><small>Optional. HR will add this to your staff record.</small>{!! $err('staff_photo') !!}{!! $err('photo') !!}</div></div>
            <h3 class="ob-subhead" style="margin-top:22px">Signature</h3>
            <p class="small text-muted" style="margin:4px 0 12px">Optional. Draw your signature or upload a clear image of it.</p>
            @include('staff.partials.signature-input')
        </section>

        <section class="ob-card" id="sec-banking" data-section="banking">
            <div class="ob-card-head"><span class="ob-num">4</span><div><h2>Banking and statutory details</h2><p>Where your salary will be paid, and your statutory numbers.</p></div></div>
            <div class="row">
        <div class="col-md-4"><label class="form-label">Bank</label><select name="bank_name" class="form-select" required><option value="">Select</option>@foreach($banks as $bank)<option value="{{ $bank->id }}" {{ $sel('bank_name',$bank->id) }}>{{ $bank->bank_name }}</option>@endforeach</select>{!! $err('bank_name') !!}</div>
        <div class="col-md-4"><label class="form-label">Account name</label><input name="account_name" value="{{ old('account_name') }}" class="form-control" required>{!! $err('account_name') !!}</div>
        <div class="col-md-4"><label class="form-label">Account number</label><input name="account_number" value="{{ old('account_number') }}" class="form-control" required>{!! $err('account_number') !!}</div>
        <div class="col-md-4"><label class="form-label">KRA PIN</label><input name="pin_number" value="{{ old('pin_number') }}" class="form-control" required>{!! $err('pin_number') !!}</div>
        <div class="col-md-4"><label class="form-label">SHA number</label><input name="nhif_number" value="{{ old('nhif_number') }}" class="form-control" required>{!! $err('nhif_number') !!}</div>
        <div class="col-md-4"><label class="form-label">NSSF number</label><input name="nssf_number" value="{{ old('nssf_number') }}" class="form-control" required>{!! $err('nssf_number') !!}</div>
            </div>
        </section>

        <section class="ob-card" id="sec-documents" data-section="documents">
            <div class="ob-card-head"><span class="ob-num">5</span><div><h2>Documents and HELB</h2><p>Upload clear copies. Check each file is readable before you submit.</p></div></div>
            <div class="row">
        <div class="col-md-6"><label class="form-label">National ID / Passport copy (PDF/JPG/PNG, max 5 MB)</label><input type="file" name="documents[national_id]" class="form-control" accept=".pdf,.png,.jpg,.jpeg" required>{!! $err('documents.national_id') !!}</div>
        <div class="col-md-6"><label class="form-label">KRA PIN certificate (PDF/JPG/PNG, max 5 MB)</label><input type="file" name="documents[kra_pin]" class="form-control" accept=".pdf,.png,.jpg,.jpeg" required>{!! $err('documents.kra_pin') !!}</div>
        <div class="col-md-6"><label class="form-label">Signed employment contract (optional PDF)</label><input type="file" name="documents[contract]" class="form-control" accept=".pdf">{!! $err('documents.contract') !!}</div>
        <div class="col-md-6"><label class="form-label">CV (optional)</label><input type="file" name="documents[cv]" class="form-control" accept=".pdf,.doc,.docx">{!! $err('documents.cv') !!}</div>
        <div class="col-md-6"><label class="form-label">Academic certificates (optional)</label><input type="file" name="documents[academic]" class="form-control" accept=".pdf,.png,.jpg,.jpeg">{!! $err('documents.academic') !!}</div>
                <div class="col-12"><h3 class="ob-subhead">HELB</h3></div>
        <div class="col-md-6"><label class="form-label">Do you have a HELB loan (are you a HELB beneficiary)?</label><select name="is_helb_beneficiary" class="form-select" required><option value="">Select</option>@foreach(['YES' => 'Yes', 'NO' => 'No'] as $v => $l)<option value="{{ $v }}" {{ $sel('is_helb_beneficiary', $v) }}>{{ $l }}</option>@endforeach</select>{!! $err('is_helb_beneficiary') !!}</div>
        <div class="col-md-6"><label class="form-label">HELB compliance certificate (PDF/JPG/PNG, max 5 MB)</label><input type="file" name="documents[helb]" class="form-control" accept=".pdf,.png,.jpg,.jpeg">{!! $err('documents.helb') !!}<small class="text-muted">If you have it. HR will ask for it if not.</small></div>
            </div>
        </section>

        <section class="ob-card" id="sec-consent" data-section="consent">
            <div class="ob-card-head"><span class="ob-num">6</span><div><h2>Data protection and submit</h2><p>Please read the notice and agree before you submit.</p></div></div>
            @include('staff.partials.data-notice')
    <div class="form-check mt-2">
        <input class="form-check-input" type="checkbox" id="data_notice_agreed" name="data_notice_agreed" value="1" required>
        <label class="form-check-label" for="data_notice_agreed">I have read the notice above and I agree.</label>
        {!! $err('data_notice_agreed') !!}
    </div>
            <div class="alert alert-info mt-4">Submitting this form shares your information with the company HR team to set up your employment and payroll records. Documents are stored privately. Do not use a shared device to complete it.</div>
            <div class="ob-submit-bar">
                <button class="btn btn-primary ob-submit" type="submit" id="obSubmit"><span class="ob-spinner" aria-hidden="true"></span><span class="ob-submit-label">Submit to HR</span></button>
                <p class="ob-submit-note" role="status" aria-live="polite">Submitting. Uploading your documents can take a minute, so please keep this page open.</p>
            </div>
        </section>
        </form>
    </div>
</div>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/staff-contact-format.js') }}?v={{ filemtime(public_path('assets/js/staff-contact-format.js')) }}"></script>
<script src="{{ asset('assets/js/file-slot.js') }}?v={{ filemtime(public_path('assets/js/file-slot.js')) }}"></script>
<script src="{{ asset('assets/js/staff-citizenship.js') }}?v={{ filemtime(public_path('assets/js/staff-citizenship.js')) }}"></script>
<script src="{{ asset('assets/js/staff-disability.js') }}?v={{ filemtime(public_path('assets/js/staff-disability.js')) }}"></script>
<script>
// Choosing the relationship is checked here too, because a rejected form clears the files the staff member picked.
(function () {
    var name = document.getElementById('kins_names'), relationship = document.getElementById('kins_relationship');
    function sync() { relationship.required = name.value.trim() !== ''; }
    name.addEventListener('input', sync);
    sync();
})();
</script>
<script>
// Progress, error markers and the submit state of the form.
(function () {
    var form = document.getElementById('onboardingForm');
    if (!form) { return; }
    var sections = [].slice.call(form.querySelectorAll('[data-section]'));
    var links = {};
    [].forEach.call(document.querySelectorAll('[data-step]'), function (link) { links[link.getAttribute('data-step')] = link; });
    var bar = document.getElementById('obProgressBar');
    var track = document.getElementById('obProgress');
    var label = document.getElementById('obProgressLabel');
    var button = document.getElementById('obSubmit');
    var buttonText = button.querySelector('.ob-submit-label');
    var idleText = buttonText.textContent;

    function visible(field) { return !field.disabled && field.offsetParent !== null; }

    function filled(field) {
        if (field.type === 'checkbox' || field.type === 'radio') { return field.checked; }
        if (field.type === 'file') { return !!(field.files && field.files.length); }
        return String(field.value).trim() !== '';
    }

    // A section is done when every required box that is showing has been filled in. A section with nothing required stays optional.
    function update() {
        var counted = 0, done = 0;
        sections.forEach(function (section) {
            var link = links[section.getAttribute('data-section')];
            var required = [].filter.call(section.querySelectorAll('[required]'), visible);
            var complete = required.length > 0 && required.every(filled);
            if (required.length > 0) { counted++; if (complete) { done++; } }
            if (link) { link.classList.toggle('is-done', complete); }
        });
        var percent = counted ? Math.round(done / counted * 100) : 0;
        bar.style.width = percent + '%';
        track.setAttribute('aria-valuenow', String(percent));
        label.textContent = done + ' of ' + counted;
    }

    function mark(section, on) {
        var link = links[section.getAttribute('data-section')];
        if (link) { link.classList.toggle('has-error', on); }
    }

    // What the server sent back: mark the sections with a problem and take the person to the first one
    function showServerErrors() {
        var problems = form.querySelectorAll('.error, .is-invalid');
        if (!problems.length) { return; }
        sections.forEach(function (section) { mark(section, !!section.querySelector('.error, .is-invalid')); });
        var first = problems[0];
        var field = first.matches('input, select') ? first : (first.parentElement && first.parentElement.querySelector('input, select'));
        (field || first).scrollIntoView({ block: 'center' });
        if (field && field.focus) { field.focus({ preventScroll: true }); }
    }

    // The browser's own check on Submit: mark the sections it stopped on
    form.addEventListener('invalid', function (event) {
        var section = event.target.closest('[data-section]');
        if (section) { mark(section, true); }
    }, true);

    form.addEventListener('input', function (event) {
        var section = event.target.closest('[data-section]');
        if (section && !section.querySelector(':invalid')) { mark(section, false); }
        update();
    });
    form.addEventListener('change', update);

    form.addEventListener('submit', function (event) {
        if (form.getAttribute('data-submitting') === '1') { event.preventDefault(); return; }
        // A link can be used once, so a second click while the first is still uploading must not go through
        form.setAttribute('data-submitting', '1');
        button.setAttribute('aria-busy', 'true');
        buttonText.textContent = 'Submitting...';
        window.setTimeout(function () { button.disabled = true; }, 0);
    });

    // Coming back with the Back button must not show a form stuck on Submitting
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        form.removeAttribute('data-submitting');
        button.disabled = false;
        button.removeAttribute('aria-busy');
        buttonText.textContent = idleText;
    });

    // The section being read lights up in the list
    if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) { return; }
                Object.keys(links).forEach(function (key) { links[key].classList.remove('is-current'); });
                var link = links[entry.target.getAttribute('data-section')];
                if (link) { link.classList.add('is-current'); }
            });
        }, { rootMargin: '-25% 0px -65% 0px' });
        sections.forEach(function (section) { observer.observe(section); });
    }

    // The other scripts show or hide some boxes as the page loads, so count once they have
    update();
    window.setTimeout(update, 250);
    showServerErrors();
})();
</script>
@endsection
