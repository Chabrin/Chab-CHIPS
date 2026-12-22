@extends('staff.onboarding.public-layout')
@section('title', 'Onboarding received')

@section('content')
<div class="ob-center" style="margin-top:56px">
    <div class="ob-badge ok" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
    </div>
    <h1>Thank you</h1>
    <p>Your onboarding information has been submitted securely for HR review. This link can no longer be used.</p>

    <ol class="ob-next" aria-label="What happens next">
        <li><span class="ob-dot">1</span><div><strong>HR reviews your details</strong><span class="t">The team checks your information and documents.</span></div></li>
        <li><span class="ob-dot">2</span><div><strong>HR completes your job details</strong><span class="t">Your position, department and contract are added by HR.</span></div></li>
        <li><span class="ob-dot">3</span><div><strong>You hear from us</strong><span class="t">If anything is unclear, HR will contact you directly.</span></div></li>
    </ol>
    <p class="small" style="margin-top:24px">You can safely close this window now.</p>
</div>
@endsection
