@php
    $expiry = $expiresAt ? $expiresAt->copy()->timezone(config('app.timezone'))->format('l, j F Y \a\t H:i T') : null;
@endphp
WELCOME TO CHABRIN AGENCIES
Your staff onboarding is ready for you to complete.

Hello,

You have been invited to complete your staff onboarding. Use the private link below within 72 hours. It takes about 10 minutes, and HR will review what you send.

Continue onboarding:
{!! $onboardingUrl !!}

@if($expiry)
This link is private to you, works once, and expires on {{ $expiry }}.
@else
This link is private to you, works once, and expires in 72 hours.
@endif

Have these ready:
- Your National ID or passport (a clear copy)
- Your KRA PIN certificate
- Your bank account details
- Your SHA and NSSF numbers

This link is personal. If you were not expecting this message, please contact your HR team.

Chabrin Agencies Limited - Human Resources
You received this email because HR invited you to complete your staff onboarding. Please do not forward it.
