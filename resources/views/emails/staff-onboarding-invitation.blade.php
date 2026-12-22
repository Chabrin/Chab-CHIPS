{{--
    The onboarding invitation. Built the way mail apps need: tables, inline styles, a button that also works in Outlook, and the logo
    sent inside the email (a "cid:" picture) so it shows even when this site cannot be reached from the recipient's mailbox.

    $onboardingUrl   the private link
    $expiresAt       when it stops working, or null
    $logoSrc         "cid:..." pointing at the logo that is sent inside the email (see InlineLogoPart), or null when the file is missing
--}}
@php
    $logo = $logoSrc ?? null;
    $expiry = $expiresAt ? $expiresAt->copy()->timezone(config('app.timezone'))->format('l, j F Y \a\t H:i T') : null;
    $font = "Arial, 'Segoe UI', Helvetica, sans-serif";
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>Complete your staff onboarding</title>
<style>
    @media only screen and (max-width: 620px) {
        .ob-wrap { width: 100% !important; }
        .ob-pad { padding-left: 22px !important; padding-right: 22px !important; }
        .ob-title { font-size: 24px !important; }
    }
</style>
</head>
<body style="margin:0;padding:0;background-color:#eef3f9;">
{{-- What the inbox shows beside the subject --}}
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#eef3f9;font-size:1px;line-height:1px;">Your private link to complete your staff onboarding at Chabrin Agencies. It works once{{ $expiry ? ' and expires on ' . $expiry : ' and expires in 72 hours' }}.&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#eef3f9" style="background-color:#eef3f9;">
<tr><td align="center" style="padding:28px 12px;">
    <table role="presentation" class="ob-wrap" width="600" cellspacing="0" cellpadding="0" border="0" style="width:600px;max-width:600px;">
        {{-- The logo, on white, with a navy-to-cyan edge --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:22px 36px;border-radius:16px 16px 0 0;">
            @if($logo)
            {{-- When a mail app blocks pictures (Gmail does in Spam, Outlook by default) this shows the company name, in the same navy, at the same size --}}
            <img src="{{ $logo }}" width="150" height="57" alt="Chabrin Agencies Limited" style="display:block;width:150px;max-width:150px;height:auto;min-height:57px;border:0;outline:none;text-decoration:none;font-family:{!! $font !!};font-size:15px;line-height:1.2;font-weight:bold;letter-spacing:.3px;color:#10275c;">
            @else
            <span style="font-family:{!! $font !!};font-size:20px;font-weight:bold;letter-spacing:1px;color:#10275c;">CHABRIN AGENCIES LIMITED</span>
            @endif
        </td></tr>
        <tr><td bgcolor="#0798cc" height="4" style="background-color:#0798cc;height:4px;line-height:4px;font-size:0;">&nbsp;</td></tr>

        {{-- Welcome --}}
        <tr><td class="ob-pad" bgcolor="#10275c" style="background-color:#10275c;padding:34px 36px 38px;">
            <p style="margin:0 0 8px;font-family:{!! $font !!};font-size:12px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;color:#7fd3f1;">Staff onboarding</p>
            <h1 class="ob-title" style="margin:0 0 10px;font-family:{!! $font !!};font-size:28px;line-height:1.2;font-weight:bold;color:#ffffff;">Welcome to Chabrin Agencies</h1>
            <p style="margin:0;font-family:{!! $font !!};font-size:16px;line-height:1.55;color:#d6e3f6;">Your staff onboarding is ready for you to complete.</p>
        </td></tr>

        {{-- The message and the button --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:32px 36px 8px;">
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">Hello,</p>
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">You have been invited to complete your staff onboarding. Use the private link below within 72 hours. It takes about 10 minutes, and HR will review what you send.</p>
            <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:24px 0 8px;">
                <tr><td align="center" bgcolor="#0798cc" style="background-color:#0798cc;border-radius:10px;mso-padding-alt:15px 34px;">
                    <a href="{{ $onboardingUrl }}" target="_blank" style="display:inline-block;padding:15px 34px;font-family:{!! $font !!};font-size:17px;font-weight:bold;line-height:1.2;color:#ffffff;text-decoration:none;border-radius:10px;">Continue onboarding</a>
                </td></tr>
            </table>
            <p style="margin:12px 0 0;font-family:{!! $font !!};font-size:14px;line-height:1.6;color:#5d6b85;">@if($expiry)This link is private to you, works once, and expires on <strong style="color:#1b2b4b;">{{ $expiry }}</strong>.@else This link is private to you, works once, and expires in 72 hours.@endif</p>
        </td></tr>

        {{-- What to have ready --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:20px 36px 8px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f3f7fc" style="background-color:#f3f7fc;border:1px solid #dbe4f0;border-radius:12px;">
                <tr><td style="padding:18px 22px;">
                    <p style="margin:0 0 8px;font-family:{!! $font !!};font-size:15px;font-weight:bold;color:#10275c;">Have these ready</p>
                    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
                        <tr><td width="24" valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;font-weight:bold;color:#0798cc;">&#10003;</td><td valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;color:#1b2b4b;">Your National ID or passport (a clear copy)</td></tr>
                        <tr><td width="24" valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;font-weight:bold;color:#0798cc;">&#10003;</td><td valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;color:#1b2b4b;">Your KRA PIN certificate</td></tr>
                        <tr><td width="24" valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;font-weight:bold;color:#0798cc;">&#10003;</td><td valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;color:#1b2b4b;">Your bank account details</td></tr>
                        <tr><td width="24" valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;font-weight:bold;color:#0798cc;">&#10003;</td><td valign="top" style="padding:3px 0;font-family:{!! $font !!};font-size:15px;line-height:1.5;color:#1b2b4b;">Your SHA and NSSF numbers</td></tr>
                    </table>
                </td></tr>
            </table>
        </td></tr>

        {{-- If the button does not work --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:20px 36px 30px;border-radius:0 0 16px 16px;">
            <p style="margin:0 0 6px;font-family:{!! $font !!};font-size:13px;line-height:1.6;color:#5d6b85;">If the button does not work, copy this address into your browser:</p>
            <p style="margin:0 0 18px;font-family:{!! $font !!};font-size:13px;line-height:1.5;word-break:break-all;"><a href="{{ $onboardingUrl }}" target="_blank" style="color:#0579aa;text-decoration:underline;">{{ $onboardingUrl }}</a></p>
            <p style="margin:0;font-family:{!! $font !!};font-size:13px;line-height:1.6;color:#5d6b85;">This link is personal. If you were not expecting this message, please contact your HR team.</p>
        </td></tr>

        <tr><td align="center" style="padding:22px 24px 6px;">
            <p style="margin:0 0 4px;font-family:{!! $font !!};font-size:13px;line-height:1.5;color:#10275c;"><strong>Chabrin Agencies Limited</strong> &middot; Human Resources</p>
            <p style="margin:0;font-family:{!! $font !!};font-size:12px;line-height:1.5;color:#7b8aa3;">You received this email because HR invited you to complete your staff onboarding. Please do not forward it.</p>
        </td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
