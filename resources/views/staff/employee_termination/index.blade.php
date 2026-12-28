@extends('layouts.main')
@section('content')
@php
    use App\Services\Exits\StaffExits;
    $show = $filters['show'];
    $openTotal = $counts['open'] ?? 0;
    $allTotal = array_sum($counts);
    $listUrl = route('ajax.employee.termination.list', array_filter($filters, fn ($value) => $value !== null));
@endphp
<style>
    .exit-filters { background: #f7f9fc; border: 1px solid #e3e8ef; border-radius: 8px; padding: 12px; }
    .exit-filters .form-label { font-size: 12px; color: #6b7a8c; margin-bottom: 2px; }
</style>
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Employee Terminations</h5>
                            <small class="text-muted">Start an exit, do the clearance and the exit interview, then complete it once the last working day has passed and that month's payroll is approved.</small>
                        </div>
                        <div class="ms-auto d-flex gap-2">
                            @if($canEditWays ?? false)
                                <a class="btn btn-light btn-sm d-flex align-items-center" href="{{ route('employee.termination.ways') }}" id="waysOfLeaving"
                                   title="Add, rename and switch off the ways of leaving, and set which need notice or documents">
                                    <span class="material-symbols-outlined">tune</span>
                                    <span class="ms-1">Ways of leaving</span>
                                </a>
                            @endif
                            @permission('create_employee_terminations')
                                <a class="btn btn-outline-secondary btn-sm d-flex align-items-center" href="{{ route('employee.termination.create', ['past' => 1]) }}" id="recordPastExit"
                                   title="For someone already marked Terminated whose exit was never recorded">
                                    <span class="material-symbols-outlined">history</span>
                                    <span class="ms-1">Record a past exit</span>
                                </a>
                                <a class="btn btn-primary btn-sm d-flex align-items-center" href="{{ route('employee.termination.create') }}" id="startExit">
                                    <span class="material-symbols-outlined">add_circle</span>
                                    <span class="ms-1">Start an exit</span>
                                </a>
                            @endpermission
                        </div>
                    </div>
                    <div class="card-body pt-2">
                        <form method="GET" action="{{ route('employee.termination.index') }}" class="exit-filters row g-2 align-items-end mb-3 mx-0" id="exitFilters">
                            <div class="col-12 col-md-4 col-xl-3">
                                <label class="form-label" for="filterShow">Show</label>
                                <select class="form-select form-select-sm" name="show" id="filterShow">
                                    <optgroup label="Open exits">
                                        <option value="open" @selected($show === 'open')>All open exits ({{ $openTotal }})</option>
                                        @foreach($openStages as $stage)
                                            <option value="{{ $stage }}" @selected($show === $stage)>{{ StaffExits::STAGES[$stage][0] }} ({{ $stageCounts[$stage] ?? 0 }})</option>
                                        @endforeach
                                    </optgroup>
                                    <optgroup label="Closed">
                                        <option value="completed" @selected($show === 'completed')>Completed ({{ $counts['completed'] ?? 0 }})</option>
                                        <option value="cancelled" @selected($show === 'cancelled')>Cancelled ({{ $counts['cancelled'] ?? 0 }})</option>
                                    </optgroup>
                                    <option value="all" @selected($show === 'all')>Everything ({{ $allTotal }})</option>
                                </select>
                            </div>
                            <div class="col-12 col-md-3 col-xl-3">
                                <label class="form-label" for="filterWay">How they are leaving</label>
                                <select class="form-select form-select-sm" name="way" id="filterWay">
                                    <option value="">Any way</option>
                                    @foreach($types as $number => $label)
                                        <option value="{{ $number }}" @selected($filters['way'] === $number)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="filterFrom">Last working day from</label>
                                <input type="date" class="form-control form-control-sm" name="from" id="filterFrom" value="{{ $filters['from'] }}">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="form-label" for="filterTo">to</label>
                                <input type="date" class="form-control form-control-sm" name="to" id="filterTo" value="{{ $filters['to'] }}">
                            </div>
                            <div class="col-12 col-xl-2 d-flex gap-2">
                                <button type="submit" class="btn btn-primary btn-sm flex-grow-1">Filter</button>
                                @if($filtered)
                                    <a href="{{ route('employee.termination.index') }}" class="btn btn-light btn-sm" id="clearFilters">Clear</a>
                                @endif
                            </div>
                        </form>

                        <div class="table-responsive custom-scrollbar">
                            <table class="display" id="employee_termination_table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Staff</th>
                                        <th>How they are leaving</th>
                                        <th>Last working day</th>
                                        <th>Where it stands</th>
                                        <th>Recorded</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    $(document).ready(function () {
        const escape = function (text) {
            return $('<div>').text(text === null || text === undefined ? '' : String(text)).html();
        };
        // A changed choice applies straight away; the dates wait for the Filter button
        $('#filterShow, #filterWay').on('change', function () {
            $('#exitFilters').trigger('submit');
        });

        $('#employee_termination_table').DataTable({
            processing: true,
            serverSide: false,
            order: [],
            ajax: {
                url: @json($listUrl),
                type: 'GET',
                dataType: 'json',
                dataSrc: 'records'
            },
            language: { emptyTable: 'No exits match the filter.', search: 'Search by name:' },
            columns: [
                { data: null, orderable: false, searchable: false, render: (data, type, row, meta) => meta.row + 1 },
                { data: 'staff', render: (data, type, row) => '<a href="' + escape(row.url) + '" class="fw-semibold">' + escape(data) + '</a>' + (row.staff_number ? '<div class="small text-muted">' + escape(row.staff_number) + '</div>' : '') },
                { data: 'way', render: data => escape(data) },
                { data: 'last_working_day', render: (data, type, row) => type === 'sort' ? (row.last_working_day_sort || '') : (data ? escape(data) : '<span class="text-muted">Not entered</span>') },
                { data: 'stage', render: (data, type, row) => '<span class="badge bg-' + escape(row.colour) + '">' + escape(data) + '</span>' + (row.next ? '<div class="small text-muted mt-1" style="max-width:360px;">' + escape(row.next) + '</div>' : '') },
                { data: 'recorded', render: (data, type, row) => escape(data || '-') + (row.recorded_by ? '<div class="small text-muted">by ' + escape(row.recorded_by) + '</div>' : '') },
                {
                    data: 'id', orderable: false, searchable: false,
                    render: function (id, type, row) {
                        let buttons = '<div class="d-flex gap-1"><a href="' + escape(row.url) + '" class="btn btn-sm btn-outline-primary py-0">Open</a>';
                        if (row.can_update) {
                            buttons += '<a href="' + escape(row.edit_url) + '" class="btn btn-sm btn-light py-0" title="Change the details"><span class="material-symbols-outlined" style="font-size:16px;vertical-align:middle;">edit</span></a>';
                        }
                        return buttons + '</div>';
                    }
                }
            ],
            paging: true,
            info: true,
            lengthChange: true
        });
    });
</script>
@endsection
