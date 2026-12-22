@extends('staff.onboarding.public-layout')
@section('title', 'Link not available')

@section('content')
<div class="ob-center" style="margin-top:56px">
    <div class="ob-badge warn" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7.5V12.5"/><path d="M12 16.2h.01"/></svg>
    </div>
    <h1>This link is no longer available</h1>
    <p>An onboarding link works once and for 72 hours. This one has expired, has already been used, or was cancelled by HR.</p>
    <p>If you still need to complete your onboarding, please ask your HR contact at Chabrin Agencies Limited to send you a new link.</p>
</div>
@endsection
