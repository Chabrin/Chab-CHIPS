@extends('layouts.main')
@section('content')
<style>
    .invite-card { max-width: 720px; }
    .invite-sending-note { display: none; }
    #onboardingInviteForm[data-sending="1"] .invite-sending-note { display: block; }
    #onboardingInviteForm[data-sending="1"] input { background-color: #f4f6f9; }
    .invite-spinner { display: none; width: 1rem; height: 1rem; border: 2px solid rgba(255, 255, 255, .45); border-top-color: #fff; border-radius: 50%; animation: invite-spin .8s linear infinite; vertical-align: -2px; margin-right: 6px; }
    #onboardingInviteForm[data-sending="1"] .invite-spinner { display: inline-block; }
    @keyframes invite-spin { to { transform: rotate(360deg); } }
</style>
<div class="container py-4 invite-card">
    <h3>Invite staff to onboard</h3>
    <p class="text-muted">Send one private, expiring link. The new staff member fills in their personal, contact, banking and document details. After you review and approve them, you complete the company details on the Add Staff form.</p>

    @if(session('error'))<div class="alert alert-danger" role="alert">{{ session('error') }}</div>@endif
    @if($errors->any())
    <div class="alert alert-danger" role="alert" id="onboardingInviteErrors">
        <strong>The invitation was not sent.</strong>
        <ul class="mb-0 mt-1">
            @foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
        </ul>
    </div>
    @endif

    <form method="POST" action="{{ route('staff.onboarding.send') }}" class="card card-body" id="onboardingInviteForm" novalidate>
        @csrf
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="recipient_email">Email to send the link to</label>
                <input type="email" id="recipient_email" name="recipient_email" value="{{ old('recipient_email') }}" class="form-control @error('recipient_email') is-invalid @enderror" autocomplete="off" required>
                @error('recipient_email')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6">
                <label class="form-label" for="recipient_email_confirmation">Confirm email</label>
                <input type="email" id="recipient_email_confirmation" name="recipient_email_confirmation" value="{{ old('recipient_email_confirmation') }}" class="form-control @error('recipient_email_confirmation') is-invalid @enderror" autocomplete="off" required>
                @error('recipient_email_confirmation')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                <div class="text-danger small mt-1 d-none" id="onboardingInviteClientError" role="alert"></div>
            </div>
        </div>
        <div class="alert alert-warning mt-3 mb-0">Confirm the spelling of the recipient address before sending. A link sent to the wrong mailbox could expose the onboarding form.</div>
        <div class="mt-3 d-flex flex-wrap align-items-center gap-2">
            <button class="btn btn-primary" type="submit" id="onboardingInviteSubmit"><span class="invite-spinner" aria-hidden="true"></span><span class="invite-label">Send onboarding link</span></button>
            <a class="btn btn-outline-secondary" href="{{ route('staff.onboarding.index') }}">Invitations</a>
        </div>
        <div class="invite-sending-note small text-muted mt-2" role="status" aria-live="polite" id="onboardingInviteNote">Sending. This can take up to a minute, so please keep this page open. You will be taken to the Invitations list when it is done.</div>
    </form>
</div>
<script>
(function () {
    var form = document.getElementById('onboardingInviteForm');
    if (!form) { return; }
    var button = document.getElementById('onboardingInviteSubmit');
    var label = button.querySelector('.invite-label');
    var note = document.getElementById('onboardingInviteNote');
    var clientError = document.getElementById('onboardingInviteClientError');
    var email = form.elements['recipient_email'];
    var confirmation = form.elements['recipient_email_confirmation'];
    var idleText = label.textContent;
    var giveUp = null;

    function say(message) {
        if (window.toastr) { toastr.error(message); }
    }

    function stopSending() {
        window.clearTimeout(giveUp);
        form.removeAttribute('data-sending');
        button.disabled = false;
        button.removeAttribute('aria-busy');
        label.textContent = idleText;
    }

    function fail(field, message) {
        clientError.textContent = message;
        clientError.classList.remove('d-none');
        field.classList.add('is-invalid');
        field.focus();
        say(message);
    }

    form.addEventListener('submit', function (event) {
        if (form.getAttribute('data-sending') === '1') { event.preventDefault(); return; }

        var first = email.value.trim();
        var second = confirmation.value.trim();
        clientError.classList.add('d-none');
        email.classList.remove('is-invalid');
        confirmation.classList.remove('is-invalid');

        if (first === '') { event.preventDefault(); fail(email, 'Enter the email address to send the link to.'); return; }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(first)) { event.preventDefault(); fail(email, 'Enter a valid email address, for example name@example.com.'); return; }
        if (second === '') { event.preventDefault(); fail(confirmation, 'Type the email address again to confirm it.'); return; }
        if (first.toLowerCase() !== second.toLowerCase()) { event.preventDefault(); fail(confirmation, 'The two email addresses do not match. Check the spelling and try again.'); return; }

        form.setAttribute('data-sending', '1');
        button.setAttribute('aria-busy', 'true');
        label.textContent = 'Sending...';
        // Disabled after the browser has taken the form, so the click still counts
        window.setTimeout(function () { button.disabled = true; }, 0);

        // A mail server that never answers must not leave the button spinning for ever
        giveUp = window.setTimeout(function () {
            stopSending();
            clientError.textContent = 'This is taking longer than expected. Open the Invitations list and check before sending again, so the same person does not get two links.';
            clientError.classList.remove('d-none');
        }, 100000);
    });

    // Coming back with the Back button must not show a form stuck on Sending
    window.addEventListener('pageshow', function (event) { if (event.persisted) { stopSending(); } });

    @if($errors->any())
    document.addEventListener('DOMContentLoaded', function () {
        say(@json($errors->first()));
        var banner = document.getElementById('onboardingInviteErrors');
        if (banner && banner.scrollIntoView) { banner.scrollIntoView({ block: 'center' }); }
    });
    @endif
})();
</script>
@endsection
