<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Scheduled deduction - {{ $deduction->staff?->staff_number }} - {{ $deduction->type?->name }}</title>
    <style>
        {{-- dompdf cannot load remote fonts, so this uses Helvetica, a built-in PDF font, like the payslip --}}
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #1c1c1e; padding: 24px; background: #fff; }

        .hdr { display: table; width: 100%; padding-bottom: 12px; margin-bottom: 14px; border-bottom: 1px solid #1c1c1e; }
        .hdr-left { display: table-cell; vertical-align: bottom; }
        .hdr-right { display: table-cell; vertical-align: bottom; text-align: right; }
        .co-name { font-size: 16px; font-weight: bold; }
        .co-sub { font-size: 9px; color: #6b6b70; margin-top: 2px; }
        .doc-label { font-size: 13px; letter-spacing: 2px; text-transform: uppercase; }
        .doc-sub { font-size: 9px; color: #6b6b70; margin-top: 3px; }

        h2 { font-size: 10px; letter-spacing: 1px; text-transform: uppercase; margin: 16px 0 6px; }

        table { width: 100%; border-collapse: collapse; }
        .facts td { padding: 4px 0; vertical-align: top; }
        .lbl { color: #6b6b70; width: 18%; white-space: nowrap; text-transform: uppercase; font-size: 8px; letter-spacing: 0.5px; }
        .val { width: 32%; padding-left: 6px; }

        .grid th { color: #6b6b70; font-size: 8px; font-weight: normal; text-transform: uppercase; letter-spacing: 0.5px; text-align: left; padding: 5px 4px; border-bottom: 1px solid #1c1c1e; }
        .grid td { padding: 5px 4px; border-bottom: 1px solid #dcdcdf; vertical-align: top; }
        .r, .grid th.r { text-align: right; }
        .note { margin: 6px 0; padding: 6px 8px; border: 1px solid #b5b5ba; }
        .muted { color: #6b6b70; }
        .foot { margin-top: 22px; padding-top: 8px; border-top: 1px solid #dcdcdf; font-size: 8px; color: #6b6b70; }
    </style>
</head>
<body>
@php
    use App\Models\ScheduledDeduction as SD;
    $money = fn ($amount) => number_format((float) $amount, 2);
    $taken = $schedule['taken'];
    $takenTotal = (float) $taken->sum('amount');
    $staff = $deduction->staff;
    $open = $deduction->isOpen();
@endphp

<div class="hdr">
    <div class="hdr-left">
        <div class="co-name">CHABRIN AGENCIES LTD</div>
        <div class="co-sub">Currency: Kenya Shillings (KES)</div>
    </div>
    <div class="hdr-right">
        <div class="doc-label">Scheduled deduction</div>
        <div class="doc-sub">Status: {{ $deduction->status_label }} &middot; printed {{ $generatedAt->format('d M Y') }}</div>
    </div>
</div>

<h2>Staff member</h2>
<table class="facts">
    <tr>
        <td class="lbl">Name</td><td class="val">{{ $staff?->full_names ?? 'Unknown' }}</td>
        <td class="lbl">Staff number</td><td class="val">{{ $staff?->staff_number ?? '-' }}</td>
    </tr>
    <tr>
        <td class="lbl">Position</td><td class="val">{{ $staff?->position?->position_name ?? '-' }}</td>
        <td class="lbl">Department</td><td class="val">{{ $staff?->department?->department_name ?? '-' }}</td>
    </tr>
</table>

<h2>The deduction</h2>
<table class="facts">
    <tr>
        <td class="lbl">Type</td><td class="val">{{ $deduction->type?->name ?? '-' }}</td>
        <td class="lbl">What it is for</td><td class="val">{{ $deduction->description ?: '-' }}</td>
    </tr>
    <tr>
        <td class="lbl">Total owed</td><td class="val">KES {{ $money($deduction->total_amount) }}</td>
        <td class="lbl">Taken each month</td><td class="val">KES {{ $money($deduction->monthly_amount) }}</td>
    </tr>
    <tr>
        <td class="lbl">First month</td><td class="val">{{ $deduction->start_month?->format('F Y') }}</td>
        <td class="lbl">Last month</td><td class="val">{{ $open && $schedule['end_month'] ? \Carbon\Carbon::parse($schedule['end_month'] . '-01')->format('F Y') : ($deduction->end_month?->format('F Y') ?? '-') }}</td>
    </tr>
    <tr>
        <td class="lbl">Taken so far</td><td class="val">KES {{ $money($takenTotal) }}</td>
        <td class="lbl">Still owed</td><td class="val"><strong>KES {{ $money($deduction->balance) }}</strong></td>
    </tr>
    <tr>
        <td class="lbl">Added</td><td class="val">{{ $deduction->created_at?->format('d M Y H:i') }}{{ $deduction->creator ? ' by ' . $deduction->creator->name : '' }}</td>
        <td class="lbl">Months left</td><td class="val">{{ $open ? $schedule['months_left'] : 0 }}</td>
    </tr>
</table>

@if($deduction->status === SD::ON_HOLD)
    <div class="note"><strong>On hold.</strong> Nothing is taken from the pay until the signed consent form is added.</div>
@elseif($deduction->status === SD::PAUSED)
    <div class="note"><strong>Paused{{ $deduction->paused_at ? ' on ' . $deduction->paused_at->format('d M Y') : '' }}.</strong> Nothing is taken until it is resumed. Reason: {{ $deduction->pause_reason }}</div>
@elseif($deduction->status === SD::CLOSED)
    <div class="note"><strong>Closed early{{ $deduction->closed_at ? ' on ' . $deduction->closed_at->format('d M Y') : '' }}.</strong> KES {{ $money($deduction->balance) }} was still owed. Reason: {{ $deduction->close_reason }}</div>
@elseif($deduction->status === SD::COMPLETED)
    <div class="note"><strong>Paid off.</strong> Nothing more is taken.</div>
@endif

<h2>Signed consent form</h2>
@if($deduction->hasConsent())
    <p>{{ $deduction->consent_name }}, added {{ $deduction->consent_at?->format('d M Y H:i') }}{{ $deduction->consenter ? ' by ' . $deduction->consenter->name : '' }}.</p>
@elseif($deduction->consent_at)
    <p>The staff member's declaration when applying for the salary advance, on {{ $deduction->consent_at->format('d M Y H:i') }}, stands as their consent.</p>
@else
    <p class="muted">No signed consent form has been added.</p>
@endif

<h2>Schedule</h2>
@if($taken->isEmpty() && empty($schedule['rows']))
    <p class="muted">Nothing is left to take.</p>
@else
    <table class="grid">
        <thead>
            <tr><th>Month</th><th class="r">Amount (KES)</th><th class="r">Still owed after (KES)</th><th>State</th></tr>
        </thead>
        <tbody>
            @foreach($taken as $row)
                <tr>
                    <td>{{ $row->deduction_date->format('M Y') }}</td>
                    <td class="r">{{ $money($row->amount) }}</td>
                    <td class="r">{{ $money($row->balance) }}</td>
                    <td>Taken</td>
                </tr>
            @endforeach
            @foreach($schedule['rows'] as $row)
                <tr>
                    <td>{{ $row['label'] }}</td>
                    <td class="r">{{ $money($row['amount']) }}</td>
                    <td class="r">{{ $money($row['balance']) }}</td>
                    <td class="muted">To come</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<h2>History</h2>
@if($events->isEmpty())
    <p class="muted">Nothing has been done to this deduction yet.</p>
@else
    <table class="grid">
        <thead>
            <tr><th style="width:17%;">When</th><th style="width:20%;">What</th><th>Details</th><th style="width:16%;">By</th></tr>
        </thead>
        <tbody>
            @foreach($events as $event)
                <tr>
                    <td>{{ $event->created_at?->format('d M Y H:i') }}</td>
                    <td>{{ $event->label }}</td>
                    <td>{{ $event->details }}{{ $event->details && $event->reason ? '. ' : '' }}{{ $event->reason ? 'Reason: ' . $event->reason : '' }}</td>
                    <td>{{ $event->user?->name ?? 'The system' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

<div class="foot">Printed {{ $generatedAt->format('d M Y H:i') }}{{ $generatedBy ? ' by ' . $generatedBy : '' }}. This report shows the deduction as it is recorded in the payroll system.</div>
</body>
</html>
