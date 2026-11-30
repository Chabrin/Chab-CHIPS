@extends('layouts.main')
@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-lg-5">
                <div class="card">
                    <div class="card-header card-no-border">
                        <h5 class="mb-0">Akiba Deductions Upload</h5>
                        <small class="text-muted">Upload the sheet Akiba sent for a payroll month. Every row is checked and shown to you first. Nothing is applied until you confirm.</small>
                    </div>
                    <div class="card-body">
                        <p class="mb-3">
                            <a href="{{ route('akiba.template') }}" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center">
                                <span class="material-symbols-outlined me-1" style="font-size:18px;">download</span> Download the Excel template
                            </a>
                            <small class="text-muted d-block mt-1">Give this sheet to Akiba so theirs matches it: Staff Number, Staff Name, Type and Amount for the month.</small>
                        </p>

                        @permission('create_akiba_uploads')
                        <form method="POST" action="{{ route('akiba.store') }}" enctype="multipart/form-data" autocomplete="off">
                            @csrf
                            <div class="mb-3">
                                <label for="period_id" class="form-label">Payroll month <span class="text-danger">*</span></label>
                                <select class="form-select" name="period_id" id="period_id" required>
                                    <option value="">Choose the month</option>
                                    @foreach($periods as $period)
                                        <option value="{{ $period['id'] }}"
                                            {{ (string) old('period_id', $defaultPeriod) === (string) $period['id'] ? 'selected' : '' }}
                                            {{ $period['locked'] ? 'disabled' : '' }}>
                                            {{ $period['label'] }}{{ $period['locked'] ? ' (payroll approved, locked)' : ($period['current'] ? ' (has an upload: a new one replaces it)' : '') }}
                                        </option>
                                    @endforeach
                                </select>
                                @error('period_id')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            </div>
                            <div class="mb-3">
                                <label for="file" class="form-label">Akiba sheet <span class="text-danger">*</span></label>
                                <input type="file" class="form-control" name="file" id="file" accept=".xlsx,.xls,.csv" required>
                                <small class="text-muted">An Excel sheet (.xlsx or .xls) or a .csv, up to 5 MB.</small>
                                @error('file')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            </div>
                            <button type="submit" class="btn btn-primary">Check the file</button>
                        </form>
                        @else
                        <p class="text-muted mb-0">You can see the uploads but not add one.</p>
                        @endpermission
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="card">
                    <div class="card-header card-no-border"><h5 class="mb-0">Uploads</h5></div>
                    <div class="card-body">
                        @if($uploads->isEmpty())
                            <p class="text-muted mb-0">Nothing has been uploaded yet.</p>
                        @else
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr><th>Month</th><th>Uploaded</th><th class="text-end">Staff</th><th class="text-end">Total (KES)</th><th>Status</th><th></th></tr>
                                </thead>
                                <tbody>
                                    @foreach($uploads as $upload)
                                        <tr>
                                            <td>{{ $upload->period ? \App\Services\AkibaUploads::monthLabel($upload->period) : '-' }}</td>
                                            <td>{{ $upload->created_at?->format('d M Y H:i') }}<br><small class="text-muted">{{ $upload->uploader?->name ?? 'Unknown' }}</small></td>
                                            <td class="text-end">{{ $upload->staff_count }}</td>
                                            <td class="text-end">{{ number_format((float) $upload->total_amount, 2) }}</td>
                                            <td>
                                                <span class="badge bg-{{ $upload->status_colour }}">{{ $upload->status_label }}</span>
                                                @if($upload->problems_count > 0)<br><small class="text-danger">{{ $upload->problems_count }} row(s) with a problem</small>@endif
                                            </td>
                                            <td class="text-end text-nowrap">
                                                <a href="{{ route('akiba.show', \Illuminate\Support\Facades\Crypt::encrypt($upload->id)) }}" class="btn btn-outline-primary btn-sm">Open</a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
