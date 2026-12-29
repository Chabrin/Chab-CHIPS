{{--
    The notice to clear. Built the way mail apps need: tables, inline styles, and the logo sent inside the email (a "cid:" picture) so it
    shows even when this site cannot be reached from the recipient's mailbox. Same look as the onboarding invitation.

    $displayName the person's name as it opens the letter (all capitals are written in title case)
    $days       how many days they are given
    $dueText    the last day to clear, in words
    $lastDayText their last recorded working day, in words, or null
    $contact    where to go (the HR office), or null
    $logoSrc    "cid:..." pointing at the logo that is sent inside the email, or null when the file is missing
--}}
@php
    $logo = $logoSrc ?? null;
    $font = "Arial, 'Segoe UI', Helvetica, sans-serif";
    $due = $dueText ?? null;
    $last = $lastDayText ?? null;
@endphp
<!DOCTYPE html>
<html lang="en" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>Notice to clear</title>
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
<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#eef3f9;font-size:1px;line-height:1px;">You are asked to clear with Chabrin Agencies Limited by {{ $due }}.&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;&nbsp;&zwnj;</div>
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#eef3f9" style="background-color:#eef3f9;">
<tr><td align="center" style="padding:28px 12px;">
    <table role="presentation" class="ob-wrap" width="600" cellspacing="0" cellpadding="0" border="0" style="width:600px;max-width:600px;">
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:22px 36px;border-radius:16px 16px 0 0;">
            @if($logo)
            <img src="{{ $logo }}" width="150" height="57" alt="Chabrin Agencies Limited" style="display:block;width:150px;max-width:150px;height:auto;min-height:57px;border:0;outline:none;text-decoration:none;font-family:{!! $font !!};font-size:15px;line-height:1.2;font-weight:bold;letter-spacing:.3px;color:#10275c;">
            @else
            <span style="font-family:{!! $font !!};font-size:20px;font-weight:bold;letter-spacing:1px;color:#10275c;">CHABRIN AGENCIES LIMITED</span>
            @endif
        </td></tr>
        <tr><td bgcolor="#0798cc" height="4" style="background-color:#0798cc;height:4px;line-height:4px;font-size:0;">&nbsp;</td></tr>

        {{-- Headline --}}
        <tr><td class="ob-pad" bgcolor="#10275c" style="background-color:#10275c;padding:34px 36px 38px;">
            <p style="margin:0 0 8px;font-family:{!! $font !!};font-size:12px;font-weight:bold;letter-spacing:2px;text-transform:uppercase;color:#7fd3f1;">Human Resources</p>
            <h1 class="ob-title" style="margin:0 0 10px;font-family:{!! $font !!};font-size:28px;line-height:1.2;font-weight:bold;color:#ffffff;">Notice to clear</h1>
            <p style="margin:0;font-family:{!! $font !!};font-size:16px;line-height:1.55;color:#d6e3f6;">Please clear with the company by {{ $due }}.</p>
        </td></tr>

        {{-- The message --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:32px 36px 8px;">
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">Dear {{ $displayName }},</p>
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">Our records show that you have been absent from work without notice or any reason given.@if($last) Your last recorded working day is {{ $last }}.@endif HR has therefore started the process to close your employment with Chabrin Agencies Limited.</p>
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">Before it is closed, you are asked to clear with the company. Please come to the HR office, return everything that belongs to the company that you hold (such as a laptop, phone, ID card or keys), and hand over your work.</p>
        </td></tr>

        {{-- The date --}}
        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:6px 36px 8px;">
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f3f7fc" style="background-color:#f3f7fc;border:1px solid #dbe4f0;border-radius:12px;">
                <tr><td style="padding:18px 22px;">
                    <p style="margin:0 0 4px;font-family:{!! $font !!};font-size:13px;font-weight:bold;letter-spacing:1px;text-transform:uppercase;color:#5d6b85;">Clear by</p>
                    <p style="margin:0 0 6px;font-family:{!! $font !!};font-size:22px;line-height:1.3;font-weight:bold;color:#10275c;">{{ $due }}</p>
                    <p style="margin:0;font-family:{!! $font !!};font-size:14px;line-height:1.5;color:#5d6b85;">That is {{ $days }} days from the date of this notice.</p>
                </td></tr>
            </table>
        </td></tr>

        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:20px 36px 8px;">
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">If you do not clear by that date, the company will close your exit without your clearance. Company property that has not been returned will then be dealt with in your final dues, in line with your contract and the law.</p>
            <p style="margin:0 0 14px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">If you think this notice was sent by mistake, or you cannot come in person, please reply to this email or contact HR as soon as you can.@if($contact) You can reach HR at: <strong>{{ $contact }}</strong>.@endif</p>
        </td></tr>

        <tr><td class="ob-pad" bgcolor="#ffffff" style="background-color:#ffffff;padding:8px 36px 30px;border-radius:0 0 16px 16px;">
            <p style="margin:0;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:#1b2b4b;">Yours faithfully,<br><strong>Human Resources</strong><br>Chabrin Agencies Limited</p>
        </td></tr>

        <tr><td align="center" style="padding:22px 24px 6px;">
            <p style="margin:0 0 4px;font-family:{!! $font !!};font-size:13px;line-height:1.5;color:#10275c;"><strong>Chabrin Agencies Limited</strong> &middot; Human Resources</p>
            <p style="margin:0;font-family:{!! $font !!};font-size:12px;line-height:1.5;color:#7b8aa3;">You received this email because HR started the exit process for your employment. Please do not forward it.</p>
        </td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
