<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Confirmation of appointment</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #111; margin: 38px 46px; line-height: 1.55; }
        h1 { font-size: 16px; text-transform: uppercase; letter-spacing: .5px; margin: 22px 0 14px; }
        .company { font-size: 15px; font-weight: bold; }
        .muted { color: #555; }
        .sign { margin-top: 56px; }
        .line { border-top: 1px solid #333; width: 220px; margin-top: 42px; padding-top: 4px; }
        .footer { margin-top: 48px; font-size: 10px; color: #777; }
    </style>
</head>
<body>
    <div class="company">{{ $letter['company'] }}</div>
    <p class="muted">{{ $letter['date']->format('d F Y') }}</p>

    <p>
        {{ $letter['name'] }}<br>
        Staff number: {{ $letter['staff_number'] }}<br>
        {{ $letter['position'] }}
    </p>

    <h1>Confirmation of appointment</h1>

    <p>Dear {{ $letter['name'] }},</p>

    <p>
        Your probation period of {{ $letter['months'] }} {{ (int) $letter['months'] === 1 ? 'month' : 'months' }} as {{ $letter['position'] }},
        which began on {{ $letter['started']?->format('d F Y') }} and ended on {{ $letter['ended']?->format('d F Y') }}, has been reviewed.
    </p>

    <p>
        We are pleased to inform you that your appointment is confirmed with effect from {{ $letter['confirmed_on']?->format('d F Y') }}.
        The terms of your employment contract continue to apply.
    </p>

    <p>We thank you for your contribution so far and look forward to your continued service with {{ $letter['company'] }}.</p>

    <p class="sign">Yours sincerely,</p>
    <div class="line">Human Resource Manager<br>{{ $letter['company'] }}</div>

    <p class="footer">Generated{{ !empty($generatedBy) ? ' by ' . $generatedBy : '' }} on {{ $letter['date']->format('d M Y H:i') }}.</p>
</body>
</html>
