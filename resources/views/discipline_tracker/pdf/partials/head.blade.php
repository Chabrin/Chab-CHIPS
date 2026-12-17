{{-- The top of every disciplinary letter. Needs: $company, $case, $title --}}
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; margin: 0; padding: 26px; line-height: 1.45; }
    .company { font-size: 15px; font-weight: bold; }
    .confidential { float: right; font-size: 10px; color: #a00; font-weight: bold; }
    h2 { font-size: 13px; text-transform: uppercase; margin: 18px 0 10px; }
    table.meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
    table.meta td { padding: 2px 6px 2px 0; vertical-align: top; }
    table.list { width: 100%; border-collapse: collapse; }
    table.list th, table.list td { border: 1px solid #bbb; padding: 3px 6px; text-align: left; }
    .box { border: 1px solid #ccc; padding: 8px; white-space: pre-line; }
    .sign { margin-top: 34px; }
    .sign td { width: 50%; padding-top: 26px; }
</style>
<div class="confidential">PRIVATE AND CONFIDENTIAL</div>
<div class="company">{{ $company }}</div>
<table class="meta" style="margin-top:12px;">
    <tr><td style="width:110px;">Date:</td><td>{{ now()->format('d M Y') }}</td></tr>
    <tr><td>Our reference:</td><td>{{ $case->case_number }}</td></tr>
    <tr><td>To:</td><td>{{ $case->staff?->full_names }}@if($case->staff?->staff_number) ({{ $case->staff->staff_number }})@endif</td></tr>
    <tr><td>Position:</td><td>{{ $case->position->position_name ?? '-' }}</td></tr>
</table>
<h2>{{ $title }}</h2>
