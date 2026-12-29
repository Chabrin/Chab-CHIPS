@extends('layouts.main')
@section('content')
@php
    // One form to start an exit, to change its details later ($exit is set) and to record a past exit ($past)
    $editing = $exit !== null;
    $past = ($past ?? false) && !$editing;
    $sources = ['last payslip' => 'estimated from the last payslip', 'contract end' => 'estimated from the contract end', 'proposed date' => 'estimated, not confirmed', 'recorded' => 'recorded'];
    $value = fn ($field) => old($field, $prefill[$field] ?? null);
    $way = (int) old('way', $prefill['way'] ?? 0);
    $fieldError = fn ($field) => $errors->first($field);
    $backUrl = $editing ? route('employee.termination.show', \Illuminate\Support\Facades\Crypt::encrypt($exit->id)) : route('employee.termination.index');
@endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row">
            <div class="col-lg-9 col-xl-8">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <h5 class="mb-0">{{ $editing ? 'Change the exit details: ' . ($exit->staff?->full_names ?? 'staff member') : ($past ? 'Record a past exit' : 'Start an exit') }}</h5>
                        <div class="ms-auto">
                            <a href="{{ $backUrl }}" class="btn btn-light btn-sm">{{ $editing ? 'Back to the exit' : 'Back to the list' }}</a>
                        </div>
                    </div>
                    <div class="card-body">
                        @if($errors->any())
                            <div class="alert alert-danger py-2" id="exitFormErrors">Nothing was saved. Please fix what is marked below.
                                @if($errors->has('documents') || collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'documents.')))
                                    <br>{{ collect($errors->getMessages())->filter(fn ($m, $key) => str_starts_with($key, 'documents'))->flatten()->first() }}
                                @endif
                            </div>
                        @endif
                        @if($past)
                            <div class="alert alert-info py-2" id="pastNotice">For someone already marked <strong>Terminated</strong> whose exit was never recorded. It is saved as completed straight away:
                                their exit date goes on the staff record (replacing any estimate), their contract ends on that day and their login is switched off.</div>
                        @endif
                        @if(($prefill['from'] ?? null) === 'probation' && !$editing)
                            <div class="alert alert-info py-2">Filled in from the probation review that recorded the termination: the notice date and the reasons. Check the last working day.</div>
                        @elseif(($prefill['from'] ?? null) === 'contract' && !$editing)
                            <div class="alert alert-info py-2">The last working day is the end of their latest contract. Change it if they stopped working on another day.</div>
                        @endif

                        <form method="POST" enctype="multipart/form-data" id="terminationForm"
                              action="{{ $editing ? route('employee.termination.update', $exit->id) : route('employee.termination.store') }}">
                            @csrf
                <input type="hidden" name="discipline_case" value="{{ old('discipline_case', $prefill['discipline_case'] ?? '') }}">
                            @if($past)<input type="hidden" name="past" value="1">@endif
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="form-label" for="staff_id">{{ $past ? 'Who left' : 'Who is leaving' }} <span class="text-danger">*</span></label>
                                    @if($past)
                                        <select class="form-select @if($fieldError('staff_id')) is-invalid @endif" name="staff_id" id="staff_id" required>
                                            <option value="">Search for the staff member</option>
                                            @foreach($pastOptions as $person)
                                                <option value="{{ $person['id'] }}" data-estimate="{{ $person['clash'] ? '' : $person['estimate'] }}" @selected((int) $value('staff_id') === $person['id'])>{{ $person['name'] }}{{ $person['number'] ? ' (' . $person['number'] . ')' : '' }} · {{ !$person['estimate'] ? 'no exit date' : ($person['clash'] ? 'check the date: a contract starts ' . \Carbon\CarbonImmutable::parse($person['clash'])->format('d M Y') . ', after the estimate of ' . \Carbon\CarbonImmutable::parse($person['estimate'])->format('d M Y') : \Carbon\CarbonImmutable::parse($person['estimate'])->format('d M Y') . ', ' . ($sources[$person['source']] ?? 'estimated')) }}</option>
                                            @endforeach
                                        </select>
                                        @if($fieldError('staff_id'))<div class="invalid-feedback d-block">{{ $fieldError('staff_id') }}</div>@endif
                                        <div class="form-text">Staff marked Terminated with no exit recorded ({{ $pastOptions->count() }}). The date after each name is what the system has now; the estimate is filled in below for you to check.</div>
                                    @elseif($editing)
                                        <div class="form-control-plaintext fw-semibold">{{ $exit->staff?->full_names }} ({{ $exit->staff?->staff_number }})</div>
                                    @else
                                        <select class="form-select @if($fieldError('staff_id')) is-invalid @endif" name="staff_id" id="staff_id" required>
                                            <option value="">Search for the staff member</option>
                                            @foreach($staffOptions as $person)
                                                <option value="{{ $person->id }}" @selected((int) $value('staff_id') === (int) $person->id)>{{ $person->full_names }}{{ $person->staff_number ? ' (' . $person->staff_number . ')' : '' }}</option>
                                            @endforeach
                                        </select>
                                        @if($fieldError('staff_id'))<div class="invalid-feedback d-block">{{ $fieldError('staff_id') }}</div>@endif
                                        <div class="form-text">Only staff who are still employed and have no open exit are listed.</div>
                                    @endif
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label" for="way">{{ $past ? 'How they left' : 'How they are leaving' }} <span class="text-danger">*</span></label>
                                    <select class="form-select @if($fieldError('way')) is-invalid @endif" name="way" id="way" required>
                                        <option value="">Choose</option>
                                        @foreach($types as $number => $label)
                                            <option value="{{ $number }}" @selected($way === $number)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @if($fieldError('way'))<div class="invalid-feedback d-block">{{ $fieldError('way') }}</div>@endif
                                    <div class="form-text" id="wayHint">{{ $hints[$way] ?? '' }}</div>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label" for="notice_date">Date notice was given <span class="text-danger" id="noticeRequired" @if($past || !in_array($way, $withNotice, true)) style="display:none" @endif>*</span></label>
                                    <input type="date" class="form-control @if($fieldError('notice_date')) is-invalid @endif" name="notice_date" id="notice_date"
                                           value="{{ $value('notice_date') }}" max="{{ $today->toDateString() }}">
                                    @if($fieldError('notice_date'))<div class="invalid-feedback d-block">{{ $fieldError('notice_date') }}</div>@endif
                                    <div class="form-text">@if($past)Leave it empty if it is not known.@else{{ $noticeMonths }} {{ $noticeMonths === 1 ? 'month' : 'months' }} of notice is expected ({{ $probationDays }} days for probation). Shorter notice is allowed: it is shown on the exit, so pay in lieu can be agreed.@endif</div>
                                </div>

                                <div class="col-md-6">
                                    <label class="form-label" for="last_working_day">Last working day <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control @if($fieldError('last_working_day')) is-invalid @endif" name="last_working_day" id="last_working_day"
                                           value="{{ $value('last_working_day') }}" @if($past) max="{{ $today->subDay()->toDateString() }}" @endif required>
                                    @if($fieldError('last_working_day'))<div class="invalid-feedback d-block">{{ $fieldError('last_working_day') }}</div>@endif
                                    <div class="form-text">@if($past)Their real last day at work. It becomes their exit date, and any contract still running ends on it.@else Their contract is set to end on this day, so payroll pays them up to it. Their login is switched off the day after.@endif</div>
                                </div>

                                <div class="col-12">
                                    <label class="form-label" for="reason">Reason <span class="text-danger">*</span></label>
                                    <textarea class="form-control @if($fieldError('reason')) is-invalid @endif" name="reason" id="reason" rows="3" maxlength="2000" required
                                              placeholder="In a few words, for example: resigned to join another company.">{{ $value('reason') }}</textarea>
                                    @if($fieldError('reason'))<div class="invalid-feedback d-block">{{ $fieldError('reason') }}</div>@endif
                                </div>

                                <div class="col-12">
                                    <label class="form-label" for="documents">Supporting documents <span class="text-danger" id="documentsRequired" @if(!in_array($way, $withDocuments, true)) style="display:none" @endif>*</span></label>
                                    <input type="file" class="form-control @if($errors->has('documents') || $errors->has('documents.*')) is-invalid @endif" name="documents[]" id="documents" multiple accept=".pdf,.doc,.docx,.png,.jpg,.jpeg">
                                    <div class="form-text">For example the resignation letter or the dismissal letter. PDF, Word or an image, up to 5 MB each.</div>
                                    <div class="form-text text-danger fw-semibold" id="documentsNote" @if(!in_array($way, $withDocuments, true)) style="display:none" @endif>Required for <span id="documentsWay">{{ $types[$way] ?? 'this way of leaving' }}</span>: attach at least one document before saving.</div>
                                    @if($errors->has('documents'))<div class="invalid-feedback d-block">{{ $errors->first('documents') }}</div>@endif
                                    @if($editing && $exit->documentTrackers->isNotEmpty())
                                        <ul class="list-unstyled small mt-2 mb-0" id="existingDocuments">
                                            @foreach($exit->documentTrackers as $doc)
                                                <li class="d-flex align-items-center gap-2 mb-1" data-document="{{ $doc->id }}">
                                                    <a href="{{ asset('storage/' . $doc->params) }}" target="_blank">{{ $doc->documents }}</a>
                                                    <button type="button" class="btn btn-link btn-sm text-danger p-0 delete-document" data-id="{{ $doc->id }}">Remove</button>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>

                                {{-- A way of leaving that sends a notice to clear: say so before it is sent, and where it will go --}}
                                @if(!$past && !($noticeSent ?? false) && !empty($noticeWays))
                                    <div class="col-12" id="noticeToClearNote" style="display:none">
                                        <div class="alert alert-warning py-2 mb-0">
                                            <strong>This sends a notice to clear.</strong> <span id="noticeToClearText"></span>
                                        </div>
                                    </div>
                                @endif
                            </div>

                            @include('partials.form-actions', ['form' => 'terminationForm', 'buttonId' => 'createButton', 'saveLabel' => $editing ? 'Save the changes' : ($past ? 'Record the past exit' : 'Start the exit'), 'cancelUrl' => $backUrl])
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function () {
    const hints = @json($hints);
    const withNotice = @json($past ? [] : $withNotice);
    const withDocuments = @json($withDocuments);
    const wayNames = @json($types);
    const noticeWays = @json(($past || ($noticeSent ?? false)) ? [] : ($noticeWays ?? []));
    const noticeEmails = @json($noticeEmails ?? (object) []);
    const noticeDays = @json($noticeDays ?? 14);
    const fixedStaff = @json($editing ? (int) $exit->staff_id : null);

    if ($('#staff_id').length) {
        $('#staff_id').select2({ placeholder: 'Search for the staff member', allowClear: true, width: '100%' });
    }
    // A past exit: the date the system estimated is filled in to check, unless a date was already typed
    $('#staff_id').on('change', function () {
        const estimate = $(this).find('option:selected').data('estimate');
        if (estimate && !$('#last_working_day').val()) {
            $('#last_working_day').val(estimate);
        }
    });

    function showWay() {
        const way = parseInt($('#way').val(), 10) || 0;
        $('#wayHint').text(hints[way] || '');
        $('#noticeRequired').toggle(withNotice.indexOf(way) !== -1);
        // Some ways of leaving need supporting documents; the file box is required then, unless the exit already has some
        const needs = withDocuments.indexOf(way) !== -1;
        $('#documentsRequired, #documentsNote').toggle(needs);
        $('#documentsWay').text(wayNames[way] || 'this way of leaving');
        $('#documents').prop('required', needs && $('#existingDocuments li').length === 0);
    }
    // A way that sends a notice to clear: say it before the exit is started, and where the email will go
    function showNotice() {
        const way = parseInt($('#way').val(), 10) || 0;
        const applies = noticeWays.indexOf(way) !== -1;
        $('#noticeToClearNote').toggle(applies);
        if (!applies) {
            return;
        }
        const staffId = fixedStaff || parseInt($('#staff_id').val(), 10) || 0;
        const addresses = staffId ? (noticeEmails[staffId] || []) : null;
        let text = 'Saving it emails the person a notice to come and clear with the company within ' + noticeDays + ' days of the day it goes out.';
        if (addresses === null) {
            text += ' Choose who is leaving to see where it will go.';
        } else if (addresses.length) {
            text += ' It will be emailed to ' + addresses.join(' and ') + '.';
        } else {
            text += ' This person has no email address on their staff record, so nothing will be emailed: after saving, record how the notice was given.';
        }
        $('#noticeToClearText').text(text);
    }
    $('#way').on('change', function () { showWay(); showNotice(); });
    $('#staff_id').on('change', showNotice);
    showWay();
    showNotice();

    $('.delete-document').on('click', function () {
        const id = $(this).data('id');
        if (!confirm('Remove this document?')) {
            return;
        }
        $.ajax({
            url: "{{ url('/ajax/hr/employee/termination/document') }}/" + id + '/delete',
            type: 'DELETE',
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
            success: function () {
                $('[data-document="' + id + '"]').remove();
                showWay();
                toastr.success('The document was removed.');
            },
            error: function (xhr) {
                toastr.error((xhr.responseJSON && xhr.responseJSON.error) || 'The document could not be removed.');
            }
        });
    });
});
</script>
@endsection
