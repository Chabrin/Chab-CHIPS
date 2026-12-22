<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Certificate of Service - {{ $certificate['name'] }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #333; margin: 0; padding: 40px; }
        .letterhead { text-align: center; margin-bottom: 25px; }
        .letterhead img { max-height: 70px; }
        .letterhead .company { font-size: 15px; font-weight: bold; margin-top: 6px; }
        .letterhead .contact { font-size: 10px; color: #666; }
        h2 { text-align: center; font-size: 18px; margin: 10px 0 30px; color: #2c3e50; text-transform: uppercase; letter-spacing: 1px; }
        .content { line-height: 1.8; font-size: 13px; }
        .meta-grid { width: 100%; border-collapse: collapse; margin: 20px 0; }
        .meta-grid td { padding: 6px 8px; font-size: 12px; }
        .meta-grid .label { color: #888; width: 180px; }
        .meta-grid .val { font-weight: bold; }
        .footer { margin-top: 60px; font-size: 11px; }
        .signature-line { margin-top: 50px; border-top: 1px solid #333; width: 250px; padding-top: 4px; font-size: 10px; color: #666; }
    </style>
</head>
<body>

<div class="letterhead">
    <div class="company">{{ $company }}</div>
</div>

<h2>Certificate of Service</h2>

<div class="content">This is to certify that:</div>

<table class="meta-grid">
    <tr><td class="label">Name:</td><td class="val">{{ $certificate['name'] }}</td></tr>
    <tr><td class="label">Staff number:</td><td class="val">{{ $certificate['number'] ?: '—' }}</td></tr>
    <tr><td class="label">Position(s) held:</td><td class="val">{{ $certificate['positions'] ? implode(', ', $certificate['positions']) : '—' }}</td></tr>
    <tr><td class="label">Date of engagement:</td><td class="val">{{ $certificate['start']?->format('d M Y') ?? '—' }}</td></tr>
    <tr><td class="label">Last day of service:</td><td class="val">{{ $certificate['last']?->format('d M Y') ?? '—' }}</td></tr>
    <tr><td class="label">Length of service:</td><td class="val">{{ $certificate['service'] ?? '—' }}</td></tr>
</table>

<div class="content">
    was employed by {{ $company }} for the period stated above. This certificate is issued in accordance with the
    Employment Act to confirm the period of service.
</div>

<div class="signature-line">Authorised signature and stamp</div>

<div class="footer">Issued on {{ now()->format('d M Y') }}.</div>

</body>
</html>
