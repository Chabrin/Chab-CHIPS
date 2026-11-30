@extends('layouts.main')
@section('styles')
<link rel="stylesheet" href="{{ asset('assets/css/return-workflow.css') }}?v={{ filemtime(public_path('assets/css/return-workflow.css')) }}">
@endsection
@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-sm-12">
                <div class="card">
                    <div class="card-header card-no-border recovery-toolbar">
                        <h5 class="mb-0">Recoveries</h5>
                        <div class="recovery-toolbar-actions">
                            @permission('update_recoveries')
                            <a href="{{ route('property.recoveries.landlord-posting.index') }}" class="btn recovery-quiet btn-sm d-flex align-items-center">
                                <span class="material-symbols-outlined">account_balance</span>
                                <span class="ms-1">Post to Landlord Account</span>
                            </a>
                            @endpermission
                            <button type="button" id="confirmer-setting-btn" class="btn recovery-quiet btn-sm d-flex align-items-center" data-bs-toggle="modal" data-bs-target="#confirmer-modal">
                                <span class="material-symbols-outlined">manage_accounts</span>
                                <span class="ms-1">Confirmation settings</span>
                            </button>
                            <button type="button" id="pending-confirmation-btn" aria-pressed="false" class="btn recovery-quiet btn-sm d-flex align-items-center">
                                <span class="material-symbols-outlined">pending_actions</span>
                                <span class="ms-1">Pending confirmation <span class="badge text-bg-light" id="pending-confirmation-count">0</span></span>
                            </button>
                            <a href="{{ route('property.recovery.create') }}" class="btn btn-primary btn-sm d-flex align-items-center">
                                <span class="material-symbols-outlined">add_circle</span>
                                <span class="ms-1">Add Recovery</span>
                            </a>
                        </div>
                    </div>
                    <div class="card-body">
                        <!-- Preloader -->
                        <div id="recoveries-preloader" class="text-center my-5">
                            <div class="spinner-border text-primary" style="width: 3rem; height: 3rem;" role="status">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <p class="mt-3 text-muted">Loading recoveries...</p>
                        </div>

                        <div class="table-responsive custom-scrollbar">
                            <table class="display recovery-table w-100" id="recoveries-table" style="visibility: hidden;">
                                <thead>
                                    <tr>
                                        <th>Recovery</th>
                                        <th>Property and landlord</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                        <th>Amount</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Data will be loaded via AJAX -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="confirmer-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Who confirms recoveries</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Currently: <strong id="confirmer-current">...</strong></p>
                <p class="text-muted small" id="confirmer-note">The person who recorded a recovery can never confirm it, whatever their role.</p>
                <div id="confirmer-form" class="d-none">
                    <label class="form-label" for="confirmer-role">Role that confirms</label>
                    <select class="form-select" id="confirmer-role"></select>
                    <div id="confirmer-warning" class="text-muted small mt-1 d-none">Saving replaces the current confirmer.</div>
                </div>
                <div id="confirmer-message" class="small mt-2 d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary btn-sm d-none" id="confirmer-save">Save</button>
            </div>
        </div>
    </div>
</div>

<script src="{{ asset('assets/js/datatable/datatables/jquery.dataTables.min.js') }}"></script>
<script>
    $(document).ready(function() {
        var detailBase = @json(url('/property/recovery'));
        function escapeText(value) {
            return $('<span>').text(value == null ? '' : value).html();
        }
        function recoveryUrl(row) {
            return detailBase + '/' + encodeURIComponent(row.encrypted_id);
        }

        // Initialize DataTable
        var table = $('#recoveries-table').DataTable({
            ajax: {
                url: '{{ route('ajax.property.recoveries.list') }}',
                dataSrc: 'data'
            },
            columns: [
                {
                    data: 'ref_number',
                    render: function(data, type, row) {
                        if (type !== 'display') return type === 'filter' ? data + ' ' + row.type : data;
                        return '<a class="recovery-reference" href="' + recoveryUrl(row) + '">' + escapeText(data) + '</a>'
                            + '<span class="recovery-secondary">' + escapeText(row.type) + '</span>';
                    }
                },
                {
                    data: 'property',
                    render: function(data, type, row) {
                        if (type === 'filter') return [data, row.client, row.zone, row.created_by, row.commisionable].join(' ');
                        if (type !== 'display') return data;
                        return '<strong>' + escapeText(data) + '</strong><span class="recovery-secondary">' + escapeText(row.client) + '</span>';
                    }
                },
                {
                    data: 'status',
                    render: function(data, type, row) {
                        if (type !== 'display') return data;
                        var tone = row.status_id == 5 ? ' is-confirmed' : (row.status_id == 41 ? ' is-rejected' : '');
                        return '<span class="recovery-status' + tone + '">' + escapeText(data) + '</span>';
                    }
                },
                {
                    data: 'recovery_date',
                    className: 'recovery-nowrap',
                    render: function(data, type, row) { return type === 'sort' ? row.recovery_date_sort : escapeText(data); }
                },
                {
                    data: 'amount',
                    className: 'recovery-nowrap',
                    render: function(data, type, row) { return type === 'sort' ? row.amount_raw : 'KES ' + escapeText(data); }
                },
                {
                    data: null,
                    orderable: false,
                    searchable: false,
                    render: function(data, type, row) {
                        var link = recoveryUrl(row);
                        return '<div class="d-flex flex-wrap gap-2">'
                            + '<a class="btn recovery-quiet btn-sm text-primary" href="' + link + '">'
                            + (row.can_confirm ? 'Review recovery' : 'View details') + '</a>'
                            + (row.status_id == 1 ? '<a class="btn btn-light btn-sm" href="' + link + '/edit">Edit</a>' : '')
                            + '</div>';
                    }
                }
            ],
            paging: true,
            info: true,
            lengthChange: true,
            searching: true,
            ordering: true,
            order: [[3, 'desc']],
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
            initComplete: function() {
                // Hide preloader and show table
                $('#recoveries-preloader').hide();
                $('#recoveries-table').css('visibility', 'visible');
            }
        });

        // "Pending confirmation": the recoveries this user can confirm now
        var onlyPending = false;
        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
            if (settings.nTable.id !== 'recoveries-table' || !onlyPending) { return true; }
            var row = table.row(dataIndex).data();
            return row && row.can_confirm;
        });
        table.on('xhr.dt draw.dt', function() {
            var rows = table.rows().data().toArray();
            $('#pending-confirmation-count').text(rows.filter(function(r) { return r.can_confirm; }).length);
        });
        $('#pending-confirmation-btn').on('click', function() {
            onlyPending = !onlyPending;
            $(this).toggleClass('active', onlyPending).attr('aria-pressed', onlyPending);
            table.draw();
        });

        // "Who confirms": show the confirmer, and let a user with update_recoveries change the role
        function loadConfirmer() {
            $('#confirmer-message').addClass('d-none');
            $.getJSON('{{ route('ajax.property.recoveries.confirmer') }}', function(setting) {
                $('#confirmer-current').text(setting.label);
                $('#confirmer-warning').toggleClass('d-none', !setting.role_id && !setting.has_named_users);
                if (setting.can_change) {
                    var select = $('#confirmer-role').empty().append('<option value="">Choose a role</option>');
                    setting.roles.forEach(function(role) {
                        select.append($('<option>').val(role.id).text(role.name).prop('selected', role.id == setting.role_id));
                    });
                    $('#confirmer-form, #confirmer-save').removeClass('d-none');
                } else {
                    $('#confirmer-form, #confirmer-save').addClass('d-none');
                    $('#confirmer-note').append(' Only a user with the update recoveries permission can change who confirms.');
                }
            }).fail(function() {
                $('#confirmer-current').text('could not be loaded');
            });
        }
        $('#confirmer-modal').on('show.bs.modal', function() { $('#confirmer-note').text('The person who recorded a recovery can never confirm it, whatever their role.'); loadConfirmer(); });
        $('#confirmer-save').on('click', function() {
            var roleId = $('#confirmer-role').val();
            var message = $('#confirmer-message');
            if (!roleId) { message.text('Choose a role.').removeClass('d-none text-success').addClass('text-danger'); return; }
            message.text('Saving...').removeClass('d-none text-danger text-success').addClass('text-muted');
            var button = $(this).prop('disabled', true);
            $.ajax({
                url: '{{ route('ajax.property.recoveries.confirmer.save') }}',
                method: 'POST',
                data: { role_id: roleId, _token: '{{ csrf_token() }}' },
                dataType: 'json'
            }).done(function(res) {
                // Saved: close the window and say so (the next time it opens it reads the setting afresh)
                message.addClass('d-none');
                var modalElement = document.getElementById('confirmer-modal');
                if (window.bootstrap && bootstrap.Modal) {
                    bootstrap.Modal.getOrCreateInstance(modalElement).hide();
                } else {
                    $(modalElement).modal('hide');
                }
                toastr.success(res.message || 'Saved.');
                table.ajax.reload(null, false);
            }).fail(function(xhr) {
                var text = (xhr.responseJSON && xhr.responseJSON.message) || 'Failed to save.';
                message.text(text).removeClass('d-none text-success text-muted').addClass('text-danger');
            }).always(function() { button.prop('disabled', false); });
        });

    });
</script>
@endsection