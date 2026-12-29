@extends('layouts.main')
@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center">
                        <h5 class="mb-0">Department Settings</h5>
                        <div class="ms-auto d-flex gap-2">
                            @permission('create_departments')
                            <button class="btn btn-primary btn-sm d-flex align-items-center" data-bs-toggle="modal" data-bs-target="#addDepartmentModal">
                                <span class="material-symbols-outlined">add_circle</span>
                                <span class="ms-1">Add Department</span>
                            </button>
                            @endpermission
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-warning d-none" id="noHeadAlert" role="alert"></div>
                        <div class="table-responsive custom-scrollbar">
                            {{-- toastr will be used for notifications --}}
                            <table class="display" id="department-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>Department Name</th>
                                        <th>Head of department</th>
                                        <th>Alternate</th>
                                        <th>Date/Time</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Data loaded via DataTables AJAX -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<!-- Add/Edit Department Modal -->
<div class="modal fade" id="addDepartmentModal" tabindex="-1" aria-labelledby="addDepartmentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-md">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addDepartmentModalLabel">Add Department</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form id="departmentForm">
                    <input type="hidden" name="id" id="departmentId">
                    <div class="mb-3">
                        <label for="department_name" class="form-label">Department Name <span style="color:red">*</span></label>
                        <input type="text" class="form-control" name="department_name" id="department_name" required placeholder="Enter department name">
                    </div>
                    <p class="text-muted small" id="departmentHeadHint">Save the department first, then edit it to choose its head.</p>
                    <div id="departmentHeadFields" class="d-none">
                        <hr>
                        <p class="text-muted small mb-2">Disciplinary cases about staff in this department go to its head first. With no head selected, they go straight to HR.</p>
                        <div class="mb-3">
                            <label for="head_staff_id" class="form-label">Head of department</label>
                            <select class="form-select" name="head_staff_id" id="head_staff_id" disabled>
                                <option value="">Not selected (cases go to HR)</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="alternate_staff_id" class="form-label">Alternate</label>
                            <select class="form-select" name="alternate_staff_id" id="alternate_staff_id" disabled>
                                <option value="">No alternate</option>
                            </select>
                            <div class="form-text">Takes a case when the head is the person it is about, reported it, or is a witness.</div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-light d-flex align-items-center" data-bs-dismiss="modal">
                            <span class="material-symbols-outlined">close</span>
                            <span class="ms-1">Cancel</span>
                        </button>
                        @permission('create_departments')
                        <button type="submit" class="btn btn-primary btn-sm d-flex align-items-center" id="saveDepartmentBtn">
                            <span class="material-symbols-outlined">check_circle</span>
                            <span class="ms-1">Save</span>
                        </button>
                        @endpermission
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
    // use toastr for notifications
    $(document).ready(function() {
        let table = $('#department-table').DataTable({
            processing: true,
            serverSide: false,
            ajax: {
                url: "{{ url('/ajax/hr/department/list') }}",
                type: 'GET',
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                dataType: 'json',
                dataSrc: 'departments'
            },
            columns: [{
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row, meta) {
                        return meta.row + 1;
                    }
                },
                {
                    data: 'department_name'
                },
                {
                    data: 'head_name',
                    render: function(data, type, row) {
                        if (data) {
                            return $('<div>').text(data).html();
                        }
                        return '<span class="badge bg-warning text-dark" title="Cases about this department go straight to HR">' + $('<div>').text(row.head_problem || 'No head selected').html() + '</span>';
                    }
                },
                {
                    data: 'alternate_name',
                    render: function(data) {
                        return data ? $('<div>').text(data).html() : '-';
                    }
                },
                {
                    data: 'date_time',
                    render: function(data) {
                        return data ? new Date(data).toLocaleString() : '-';
                    }
                },
                {
                    data: 'id',
                    orderable: false,
                    searchable: false,
                    render: function(id, type, row) {
                        let buttons = '<div class="d-flex flex-row gap-1">';

                        if (row.can_update) {
                            buttons += `
                                <button class="btn btn-xs btn-light edit-department" 
                                    data-id="${row.id}" 
                                    data-department_name="${row.department_name}" 
                                    style="padding:1px 2px;">
                                    <span class="material-symbols-outlined" style="font-size:18px;">edit_document</span>
                                </button>`;
                        }

                        if (row.can_delete) {
                            buttons += `
                                <button class="btn btn-xs btn-light delete-department" 
                                    data-id="${row.id}" style="padding:1px 2px;">
                                    <span class="material-symbols-outlined spin" style="font-size:18px;display:none;">sync</span>
                                    <span class="material-symbols-outlined" style="font-size:18px;">delete_sweep</span>
                                </button>`;
                        }

                        buttons += '</div>';
                        return buttons;
                    }
                }
            ],
            paging: true,
            info: true,
            lengthChange: true
        });

        // Say which departments have no usable head, so HR knows where cases will go straight to HR
        table.on('xhr.dt', function(e, settings, json) {
            let missing = ((json && json.departments) || []).filter(function(d) {
                return !d.head_name;
            }).map(function(d) {
                return d.department_name;
            });
            if (missing.length) {
                $('#noHeadAlert').text(missing.length + (missing.length === 1 ? ' department has' : ' departments have') + ' no usable head selected (' + missing.join(', ') + '). Disciplinary cases about their staff go straight to HR until one is chosen.').removeClass('d-none');
            } else {
                $('#noHeadAlert').addClass('d-none');
            }
        });

        // The alternate cannot be the head, and there is no alternate without a head
        function syncAlternate() {
            let head = $('#head_staff_id').val();
            let $alt = $('#alternate_staff_id');
            $alt.find('option').prop('disabled', false);
            if (head) {
                $alt.find('option[value="' + head + '"]').prop('disabled', true);
                if ($alt.val() === head) {
                    $alt.val('');
                }
            } else {
                $alt.val('');
            }
            $alt.prop('disabled', !head);
        }

        function fillHeadFields(row) {
            let $head = $('#head_staff_id');
            let $alt = $('#alternate_staff_id');
            $head.find('option:not(:first)').remove();
            $alt.find('option:not(:first)').remove();
            (row.staff_options || []).forEach(function(person) {
                let label = person.name + (person.position ? ' (' + person.position + ')' : '');
                $head.append($('<option>').val(person.id).text(label));
                $alt.append($('<option>').val(person.id).text(label));
            });
            $head.val(row.head_name ? String(row.head_staff_id) : '').prop('disabled', false);
            $alt.val(row.alternate_name ? String(row.alternate_staff_id) : '');
            syncAlternate();
            $('#departmentHeadFields').removeClass('d-none');
            $('#departmentHeadHint').addClass('d-none');
        }

        $('#head_staff_id').on('change', syncAlternate);

        $('#departmentForm').on('submit', function(e) {
            e.preventDefault();
            var id = $('#departmentId').val();
            var url = id ? "{{ url('/ajax/hr/department') }}/" + id : "{{ url('/ajax/hr/department') }}";
            var method = 'POST';
            var formData = $(this).serialize() + '&_token={{ csrf_token() }}';
            var $btn = $('#saveDepartmentBtn');
            var $icon = $btn.find('.material-symbols-outlined');
            var origText = $btn.find('span.ms-1').text();

            $icon.addClass('spin');
            $btn.find('span.ms-1').text('Processing...');
            $btn.prop('disabled', true);

            $.ajax({
                url: url,
                type: method,
                data: formData,
                success: function(res) {
                    $icon.removeClass('spin');
                    $btn.find('span.ms-1').text(origText);
                    $btn.prop('disabled', false);

                    if (res.success) {
                        toastr.success('Saved successfully');
                        $('#addDepartmentModal').modal('hide');
                        $('#departmentForm')[0].reset();
                        $('#departmentId').val('');
                        table.ajax.reload(null, false);
                    } else {
                        toastr.error(res.error || 'Error saving');
                    }
                },
                error: function(xhr) {
                    $icon.removeClass('spin');
                    $btn.find('span.ms-1').text(origText);
                    $btn.prop('disabled', false);

                    let msg = 'Validation error';
                    if (xhr.responseJSON && xhr.responseJSON.errors) {
                        msg = Object.values(xhr.responseJSON.errors).join('<br>');
                    } else if (xhr.responseJSON && xhr.responseJSON.error) {
                        msg = xhr.responseJSON.error;
                    }
                    toastr.error(msg);
                }
            });
        });

        $(document).on('click', '.edit-department', function() {
            $('#departmentId').val($(this).data('id'));
            $('#department_name').val($(this).data('department_name'));
            fillHeadFields(table.row($(this).closest('tr')).data() || {});
            $('#addDepartmentModalLabel').text('Edit Department');
            $('#addDepartmentModal').modal('show');
        });

        $(document).on('click', '.delete-department', function() {
            var $btn = $(this);
            var $icon = $btn.find('.material-symbols-outlined').first();

            if (!confirm('Are you sure you want to delete this department?')) {
                return;
            }

            $icon.show();
            $btn.find('.material-symbols-outlined').last().hide();
            $btn.prop('disabled', true);

            $.ajax({
                url: "{{ url('/ajax/hr/department') }}/" + $btn.data('id'),
                type: 'DELETE',
                data: {
                    _token: '{{ csrf_token() }}'
                },
                success: function(res) {
                    $icon.hide();
                    $btn.find('.material-symbols-outlined').last().show();
                    $btn.prop('disabled', false);

                    if (res.success) {
                        toastr.success('Deleted');
                        table.ajax.reload(null, false);
                    } else {
                        toastr.error(res.error || 'Error deleting');
                    }
                },
                error: function(xhr) {
                    $icon.hide();
                    $btn.find('.material-symbols-outlined').last().show();
                    $btn.prop('disabled', false);

                    let msg = 'Delete error';
                    if (xhr.responseJSON && xhr.responseJSON.error) {
                        msg = xhr.responseJSON.error;
                    }
                    toastr.error(msg);
                }
            });
        });

        $('#addDepartmentModal').on('hidden.bs.modal', function() {
            $('#departmentForm')[0].reset();
            $('#departmentId').val('');
            $('#addDepartmentModalLabel').text('Add Department');
            $('#departmentHeadFields').addClass('d-none').find('select').prop('disabled', true);
            $('#departmentHeadHint').removeClass('d-none');
        });
    });
</script>
@endsection
