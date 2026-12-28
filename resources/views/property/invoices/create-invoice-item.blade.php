@extends('layouts.main')
@section('content')
@php($postArrears = request()->query('purpose') === 'historical')
<style>
    .invoice-create { max-width: 1220px; margin: auto; }
    .invoice-create .invoice-section { border: 1px solid #e1e6eb; border-radius: 8px; background: var(--bs-body-bg, #fff); padding: 1.25rem; }
    .invoice-create .section-label { font-weight: 600; font-size: 1rem; margin-bottom: .9rem; }
    .invoice-create .search-results { max-height: 360px; overflow-y: auto; }
    .invoice-create .tenancy-result { text-align: left; width: 100%; background: transparent; border: 0; border-bottom: 1px solid #e8ebef; padding: .85rem; display: flex; align-items: center; gap: .75rem; }
    .invoice-create .tenancy-result:last-child { border-bottom: 0; }
    .invoice-create .tenancy-result:hover, .invoice-create .tenancy-result:focus-visible { background: rgba(53,152,219,.09); outline: 2px solid #3598db; outline-offset: -2px; }
    .invoice-create .tenancy-avatar { background: rgba(53,152,219,.12); color: #2879ad; border-radius: 50%; display: grid; place-items: center; width: 39px; height: 39px; flex: 0 0 39px; }
    .invoice-create .tenancy-context { background: var(--bs-tertiary-bg, #f6f8fa); border-radius: 6px; padding: 1rem; }
    .invoice-create .invoice-tile { border-left: 2px solid #e2e7ec; padding-left: .9rem; height: 100%; }
    .invoice-create .invoice-review { background: var(--bs-tertiary-bg, #f6f8fa); border: 1px solid #e1e6eb; border-radius: 6px; padding: 1rem; }
    .invoice-create .amount-display { font-size: 1.5rem; font-weight: 650; font-variant-numeric: tabular-nums; }
    .invoice-create .form-label { font-weight: 600; margin-bottom: .35rem; }
    .invoice-create .icon-inline { font-size: 18px; vertical-align: middle; }
    .invoice-create fieldset:disabled { opacity: .65; }
    .invoice-create .select2-container .select2-selection--single { min-height: 37px; border-color: #dee2e6; border-radius: .375rem; display: flex; align-items: center; }
    .invoice-create .select2-container .select2-selection__arrow { height: 35px; }
</style>
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid invoice-create">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div><h4 class="mb-1">{{ $postArrears ? 'Post Arrears' : 'Create Invoice' }}</h4><div class="text-muted small">{{ $postArrears ? 'Find a tenancy and enter a verified outstanding historical charge.' : 'Find a tenancy, enter the charge and review before saving.' }}</div></div>
            <a href="{{ route($postArrears ? 'tenant.arrears' : 'invoices.tenant.items.index') }}" class="btn btn-outline-secondary btn-sm"><span class="material-symbols-outlined icon-inline">arrow_back</span> {{ $postArrears ? 'Back to arrears' : 'Back to invoices' }}</a>
        </div>
        <div id="invoice-success" class="alert alert-success d-none" role="status">
            <h5 class="alert-heading mb-2">Invoice created successfully</h5>
            <p class="mb-3" id="success-reference"></p>
            <div class="d-flex flex-wrap gap-2">
                <a id="success-view" class="btn btn-success btn-sm">View invoice</a>
                <button type="button" id="create-another" class="btn btn-outline-success btn-sm">Create another invoice</button>
            </div>
        </div>
        <form id="createInvoiceForm">
            @csrf
            <section class="invoice-section mb-3" aria-labelledby="tenant-heading">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h5 class="section-label mb-0" id="tenant-heading">Find a tenant</h5>
                    <button type="button" id="reset-search" class="btn btn-outline-secondary btn-sm">Reset filters</button>
                </div>
                <div id="tenant-search-panel">
                    <div class="row g-3">
                        <div class="col-md-7 col-lg-5">
                            <label for="property_filter" class="form-label">Property</label>
                            <select id="property_filter" class="form-select" aria-describedby="property-search-help">
                                <option value="">All properties</option>
                                @foreach($properties as $property)
                                    <option value="{{ $property->id }}" data-reference="{{ $property->reference_number }}">{{ $property->reference_number ? $property->reference_number.' · ' : '' }}{{ $property->property_name }}</option>
                                @endforeach
                            </select>
                            <div id="property-search-help" class="form-text">Open the list and type a property code (e.g. 455B) or name.</div>
                        </div>
                        <div class="col-lg-5">
                            <label for="tenant_search" id="tenant-search-label" class="form-label">Search by tenant, property or unit</label>
                            <div class="input-group">
                                <span class="input-group-text"><span class="material-symbols-outlined icon-inline">search</span></span>
                                <input id="tenant_search" type="search" class="form-control" autocomplete="off" placeholder="Property code, tenant name, phone or unit" aria-controls="search-results" aria-describedby="search-status">
                            </div>
                            <div class="form-text" id="tenant-search-help">Search across all properties or choose a property first.</div>
                        </div>
                        <div class="col-md-5 col-lg-2">
                            <label for="status_filter" class="form-label">Tenancy status</label>
                            <select id="status_filter" class="form-select">
                                <option value="all">All tenancies</option><option value="active">Active</option><option value="former">Former / vacating</option>
                            </select>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                        <span id="search-scope" class="badge bg-light text-dark border">All properties</span>
                        <button type="button" id="search-all-properties" class="btn btn-link btn-sm p-0 d-none">Search all properties</button>
                    </div>
                    <div id="search-status" class="small text-muted mt-2" role="status" aria-live="polite">Type at least 2 characters, or select a property.</div>
                    <div id="search-results" class="search-results border rounded mt-2 d-none" aria-label="Matching tenancies"></div>
                </div>
                <div id="selected-tenancy" class="d-none">
                    <div class="tenancy-context">
                        <div class="d-flex flex-wrap align-items-center gap-3">
                            <div class="tenancy-avatar"><span class="material-symbols-outlined">person</span></div>
                            <div class="flex-grow-1">
                                <div class="d-flex flex-wrap gap-2 align-items-center"><h5 id="selected-name" class="mb-0"></h5><span id="selected-status" class="badge"></span></div>
                                <p id="selected-property-unit" class="mb-0 text-muted small mt-1"></p>
                                <p id="selected-contact" class="mb-0 text-muted small"></p>
                            </div>
                            <button type="button" id="change-tenant" class="btn btn-outline-primary btn-sm">Change tenancy</button>
                        </div>
                        <hr class="my-3">
                        <div class="row g-3">
                            <div class="col-sm-6 col-lg-3"><div class="invoice-tile"><div class="text-muted small">Lease / tenancy</div><div class="fw-semibold" id="selected-lease"></div><div class="small" id="selected-dates"></div></div></div>
                            <div class="col-sm-6 col-lg-3"><div class="invoice-tile"><div class="text-muted small" id="rent-label">Rent reference</div><div class="fw-semibold" id="selected-rent">—</div></div></div>
                            <div class="col-sm-6 col-lg-3"><div class="invoice-tile"><div class="text-muted small">Unpaid invoices for this unit</div><div class="fw-semibold" id="selected-balance">—</div>
                                @if(\App\Services\TenantReviewAccess::roleHasPage((int) \Illuminate\Support\Facades\DB::table('cb_role_user')->where('user_id', auth()->id())->value('role_id'), '/tenants/statements'))
                                    <a id="view-statement" class="small" target="_blank" rel="noopener">View tenant statement</a>
                                @endif
                            </div></div>
                            <div class="col-sm-6 col-lg-3"><div class="invoice-tile"><div class="text-muted small">Property acquired</div><div class="fw-semibold" id="selected-acquired"></div></div></div>
                        </div>
                    </div>
                </div>
            </section>
            <section class="invoice-section mb-3" aria-labelledby="invoice-heading">
                <h5 class="section-label" id="invoice-heading">Invoice details</h5>
                <fieldset id="invoice-fields" disabled>
                    <div class="mb-3">
                        <label class="form-label d-block">Invoice purpose</label>
                        <div class="d-flex gap-4 flex-wrap">
                            <div class="form-check"><input class="form-check-input" type="radio" name="is_arrear" id="normal_invoice" value="No" @checked(!$postArrears)><label class="form-check-label" for="normal_invoice">Normal invoice</label></div>
                            <div class="form-check"><input class="form-check-input" type="radio" name="is_arrear" id="historical_invoice" value="Yes" @checked($postArrears)><label class="form-check-label" for="historical_invoice">Historical arrears</label></div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6"><label for="item_type_id" class="form-label">Invoice item <span class="text-danger">*</span></label><select id="item_type_id" class="form-select" required><option value="">Select item</option></select></div>
                        <div class="col-md-6"><label for="billing_month" class="form-label">Billing month <span class="text-danger">*</span></label><input id="billing_month" type="month" class="form-control" value="{{ $postArrears ? '' : now()->format('Y-m') }}" aria-describedby="billing-month-help" required><div class="form-text" id="billing-month-help">The month the charge relates to.</div><div class="text-danger small d-none" role="status" id="historical-period-error">Historical rent must relate to an earlier month. Choose a past billing month or select Normal invoice.</div></div>
                        <div class="col-md-6"><label for="date_due" class="form-label"><span id="due-date-label">Due date</span> <span class="text-danger">*</span></label><input id="date_due" type="date" class="form-control" aria-describedby="due-date-help" required><div id="due-date-help" class="form-text">The date the tenant was expected to pay.</div></div>
                        <div class="col-md-6"><label for="total_amount" class="form-label">Amount <span class="text-danger">*</span></label><div class="input-group"><span class="input-group-text">KES</span><input id="total_amount" type="number" class="form-control" min="0" step="0.01" required></div><div class="form-text" id="amount-hint"></div><button type="button" id="use-reference" class="btn btn-link btn-sm px-0 d-none">Use rent reference</button></div>
                        <div class="col-12 d-none" id="arrear-reason-row"><label for="arrear_reason" class="form-label">Reason for historical arrears <span class="text-danger">*</span></label><textarea id="arrear_reason" class="form-control" rows="2" maxlength="1000" placeholder="Explain the outstanding rent or charge"></textarea><div id="historical-hint" class="form-text"></div><div id="historical-return-help" class="alert alert-info py-2 mt-2 mb-0 d-none" role="note"></div></div>
                    </div>
                </fieldset>
            </section>
            <section class="invoice-section mb-3" aria-labelledby="review-heading">
                <h5 class="section-label" id="review-heading">Review invoice</h5>
                <div class="invoice-review d-flex flex-wrap align-items-center gap-3 justify-content-between">
                    <div><div class="text-muted small" id="review-tenancy">Select a tenancy and invoice item</div><div class="fw-semibold mt-1" id="review-narration">—</div><span id="review-arrear" class="badge bg-warning text-dark d-none mt-1">Historical arrears</span></div>
                    <div><div class="text-muted small">Invoice amount</div><div class="amount-display" id="review-amount">KES 0.00</div></div>
                </div>
                <div class="alert alert-warning mt-3 mb-0 d-none" id="duplicate-warning" role="alert"><span id="duplicate-message"></span> <a id="duplicate-link" class="alert-link d-none" target="_blank" rel="noopener">View existing invoice</a></div>
                <div class="alert alert-danger mt-3 mb-0 d-none" id="form-error" role="alert"></div>
                <div id="preview-status" class="small text-muted mt-2" role="status" aria-live="polite"></div>
                <div class="d-flex justify-content-end mt-3">
                    <button type="submit" id="submit_btn" class="btn btn-primary" disabled><span class="material-symbols-outlined icon-inline">save</span> Create invoice</button>
                </div>
            </section>
        </form>
    </div>
</div>
@endsection

@section('scripts')
<script>
$(function () {
    const urls = {
        search: @json(route('invoices.manual.tenancies')),
        preview: @json(route('invoices.manual.preview')),
        items: @json(route('ajax.invoices.invoiceable.items')),
        store: @json(route('ajax.invoices.items.store')),
        statement: @json(route('invoices.tenant.index'))
    };
    const todayMonth = @json(now()->format('Y-m'));
    const params = new URLSearchParams(window.location.search);
    const postArrears = params.get('purpose') === 'historical';
    const prefill = {};
    ['tenant_id','property_id','unit_id','lease_id'].forEach(key => { const value = params.get(key); if (value && /^\d+$/.test(value)) prefill[key] = value; });
    let selected = null, context = null, items = [], searchRequest, previewRequest, timer, previewGood = false, saving = false, succeeded = false;
    let amountEdited = false, dueDateEdited = false;
    if ($.fn.select2) {
        $('#property_filter').select2({width:'100%', minimumResultsForSearch:0, placeholder:'All properties', allowClear:true});
        const selection = $('#property_filter').next('.select2').find('.select2-selection');
        $('label[for="property_filter"]').attr('id','property-filter-label');
        selection.attr('aria-labelledby','property-filter-label '+ selection.attr('aria-labelledby'));
        $('#property_filter').on('select2:open', function () {
            $('.select2-container--open .select2-search__field').attr('placeholder','Type property code or name');
        });
    }
    const money = amount => 'KES ' + Number(amount || 0).toLocaleString('en-KE', {minimumFractionDigits:2, maximumFractionDigits:2});
    const date = value => value ? String(value).slice(0,10) : '—';
    const monthName = month => month ? new Date(month + '-01T12:00:00').toLocaleString('en-GB', { month: 'long', year: 'numeric' }) : '';
    const currentItem = () => items.find(item => String(item.id) === String($('#item_type_id').val()));
    const isRent = () => currentItem()?.billing_code === '0024' || String(currentItem()?.item_name || '').trim().toUpperCase() === 'RENT';
    const isArrear = () => $('input[name=is_arrear]:checked').val() === 'Yes';
    const previousMonth = @json(now()->subMonthNoOverflow()->format('Y-m'));
    function invalidHistoricalPeriod() {
        return isRent() && isArrear() && !!$('#billing_month').val() && $('#billing_month').val() >= todayMonth;
    }
    function suggestDueDate() {
        if (dueDateEdited) return;
        const month = $('#billing_month').val();
        // Existing bulk rent invoicing uses the first of the billing month, not the SLA landlord payout date.
        $('#date_due').val(selected && isRent() && month && !invalidHistoricalPeriod() ? month+'-01' : '');
    }
    const badge = status => status === 'Active' ? 'bg-success' : 'bg-secondary';
    const unit = lease => [lease.unit_code, lease.unit_name && lease.unit_name !== lease.unit_code ? lease.unit_name : ''].filter(Boolean).join(' · ') || 'Unit';
    const showError = msg => $('#form-error').text(msg || '').toggleClass('d-none', !msg);
    function updateButton() {
        $('#submit_btn').prop('disabled', !selected || !previewGood || invalidHistoricalPeriod() || saving || succeeded || !document.getElementById('createInvoiceForm').checkValidity());
    }
    function review() {
        const item = currentItem(), month = $('#billing_month').val();
        const historical = isArrear();
        const historicalRent = historical && isRent();
        const monthInput = document.getElementById('billing_month');
        if (historicalRent) monthInput.max = previousMonth; else monthInput.removeAttribute('max');
        $('#historical-period-error').toggleClass('d-none', !invalidHistoricalPeriod());
        $('#billing-month-help').text(historicalRent ? 'Choose the original rent month, before '+monthName(todayMonth)+'.' : 'The month the charge relates to.');
        $('#due-date-label').text(historical ? 'Original payment due date' : 'Due date');
        const due = $('#date_due').val();
        const dueHelp = isRent() ? (historical ? 'Suggested: the first day of the original rent month, as in monthly billing. Confirm or edit the actual agreed due date.' : 'Suggested: the first day of the billing month. Edit if the agreed payment date differs.') : (historical ? 'Enter the date this charge was originally due.' : 'The date the tenant is expected to pay.');
        $('#due-date-help').text(due && month && due.slice(0,7) !== month ? dueHelp + ' The entered due date is outside the billing month; verify that it is intentional.' : dueHelp);
        $('#historical-return-help').toggleClass('d-none', !historicalRent).text('This invoice adds a debit to the tenant account on the creation date. The original rent month is retained in the narration. Any collection is included as rent arrears in the landlord return for the collection period, not the original rent month.');
        $('#arrear-reason-row').toggleClass('d-none', !historical);
        $('#arrear_reason').prop('required', historical);
        const beforeAcquisition = selected?.acquisition_date && month && month < String(selected.acquisition_date).slice(0,7);
        $('#historical-hint').text(beforeAcquisition ? 'This billing month precedes property acquisition. Confirm that the rent is collectible and explain why.' : 'The invoice retains the selected billing month and today’s creation date.');
        $('#review-tenancy').text(selected ? selected.tenant_name + ' · ' + selected.property_name + ' · ' + unit(selected) : 'Select a tenancy and invoice item');
        $('#review-narration').text(item && month ? item.item_name + ' FOR ' + monthName(month) : '—');
        $('#review-amount').text(money($('#total_amount').val()));
        $('#review-arrear').toggleClass('d-none', !historical);
        updateButton();
    }
    function updateSearchScope() {
        const property = $('#property_filter').val();
        const label = property ? $('#property_filter option:selected').text().trim() : 'All properties';
        $('#search-scope').text(property ? 'Searching in: '+label : label);
        $('#search-all-properties').toggleClass('d-none', !property);
        $('#tenant-search-label').text(property ? 'Search within selected property' : 'Search by tenant, property or unit');
        $('#tenant_search').attr('placeholder', property ? 'Tenant name, phone or unit (or another property code)' : 'Property code, tenant name, phone or unit');
        $('#tenant-search-help').text(property ? 'Type a tenant or unit to narrow results. A different exact property code switches property.' : 'Search across all properties or choose a property first.');
    }
    function renderResults(rows, more, auto) {
        const $results = $('#search-results').empty().toggleClass('d-none', !rows.length);
        if (!rows.length) {
            const property = $('#property_filter').val();
            const filtered = $('#status_filter').val() !== 'all';
            $('#search-status').text(property ? 'No eligible tenancies match in '+$('#property_filter option:selected').text().trim()+'. '+(filtered ? 'Try All tenancies or ' : 'Try ')+'Search all properties.' : 'No eligible tenancies found. Check the property code or name'+(filtered ? ', or select All tenancies.' : '.'));
            return;
        }
        $('#search-status').text((more ? 'Showing the first ' : '') + rows.length + ' matching ' + (rows.length === 1 ? 'tenancy' : 'tenancies') + (more ? ' — narrow your search for more precise results.' : '. Choose the correct tenancy.'));
        rows.forEach(lease => {
            const $button = $('<button>', {type:'button', class:'tenancy-result'});
            const $avatar = $('<span>', {class:'tenancy-avatar'}).append($('<span>', {class:'material-symbols-outlined', text:'person'}));
            const $content = $('<span>', {class:'flex-grow-1'}).append($('<span>', {class:'d-block fw-semibold', text:lease.tenant_name || 'Unnamed tenant'}))
                .append($('<span>', {class:'d-block small text-muted', text:[lease.property_reference, lease.property_name, unit(lease), lease.phone].filter(Boolean).join(' · ')}))
                .append($('<span>', {class:'d-block small text-muted', text:(lease.lease_reference || 'Tenancy') + ' · ' + date(lease.date_start) + ' to ' + (lease.date_end ? date(lease.date_end) : 'open')}));
            $button.append($avatar, $content, $('<span>', {class:'badge '+badge(lease.lease_status), text:lease.lease_status}), $('<span>', {class:'material-symbols-outlined text-muted icon-inline', text:'chevron_right'}));
            $button.on('click', () => selectLease(lease));
            $results.append($button);
        });
        if (auto && rows.length === 1 && !more) selectLease(rows[0]);
    }
    function search(extra = {}, auto = false) {
        if (searchRequest) searchRequest.abort();
        updateSearchScope();
        const q = $('#tenant_search').val().trim(), property = $('#property_filter').val();
        if (q.length < 2 && !property && !Object.keys(extra).length) {
            $('#search-results').empty().addClass('d-none'); $('#search-status').text('Type at least 2 characters, or select a property.'); return;
        }
        $('#search-results').empty().addClass('d-none'); $('#search-status').text('Searching tenancies…');
        searchRequest = $.ajax({url:urls.search, data:{q, property_id:property, status:$('#status_filter').val(), ...extra}, dataType:'json'})
            .done(response => renderResults(response.results || [], response.more, auto))
            .fail((xhr,status) => { if (status !== 'abort') $('#search-status').text('Search unavailable. Check your connection and try again.'); });
    }
    $('#tenant_search').on('input', () => {
        if (searchRequest) searchRequest.abort(); clearTimeout(timer); $('#search-results').empty().addClass('d-none');
        timer = setTimeout(() => {
            const term = $('#tenant_search').val().trim().toLowerCase();
            const matches = $('#property_filter option[data-reference]').filter(function () {
                return term.length >= 2 && String($(this).attr('data-reference')).trim().toLowerCase() === term;
            });
            if (matches.length === 1) {
                $('#property_filter').val(matches.val()).trigger('change.select2');
                $('#tenant_search').val('');
            }
            search();
        }, 280);
    });
    $('#property_filter').on('change', () => { clearTimeout(timer); $('#tenant_search').val(''); search(); });
    $('#status_filter').on('change', () => { clearTimeout(timer); search(); });
    $('#search-all-properties').on('click', () => {
        clearTimeout(timer); $('#property_filter').val('').trigger('change.select2'); search(); $('#tenant_search').trigger('focus');
    });
    $('#reset-search').on('click', () => {
        clearTimeout(timer); $('#tenant_search').val(''); $('#property_filter').val('').trigger('change.select2'); $('#status_filter').val('all'); search(); $('#tenant_search').trigger('focus');
    });
    function selectLease(lease) {
        clearTimeout(timer); if (searchRequest) searchRequest.abort(); if (previewRequest) previewRequest.abort();
        selected = lease; context = null; previewGood = false; amountEdited = false; dueDateEdited = false;
        $('#total_amount').val(''); $('#selected-name').text(lease.tenant_name);
        $('#selected-status').attr('class','badge '+badge(lease.lease_status)).text(lease.lease_status);
        $('#selected-property-unit').text(lease.property_name + ' · ' + unit(lease));
        $('#selected-contact').text([lease.tenant_reference,lease.phone].filter(Boolean).join(' · '));
        $('#selected-lease').text(lease.lease_reference || '—');
        $('#selected-dates').text(date(lease.date_start) + ' to ' + (lease.date_end ? date(lease.date_end) : 'open'));
        $('#selected-acquired').text(date(lease.acquisition_date));
        $('#selected-rent,#selected-balance').text('…');
        $('#view-statement').attr('href', urls.statement + '?' + new URLSearchParams({invoice_lease_id:lease.lease_id}));
        $('#tenant-search-panel').addClass('d-none'); $('#selected-tenancy').removeClass('d-none');
        $('#reset-search').addClass('d-none');
        $('#invoice-fields').prop('disabled', false);
        showError(''); suggestDueDate(); refreshPreview(); review();
    }
    function clearLease() {
        if (previewRequest) previewRequest.abort();
        selected = null; context = null; previewGood = false; amountEdited = false; dueDateEdited = false;
        $('#date_due').val('');
        $('#selected-tenancy').addClass('d-none'); $('#tenant-search-panel').removeClass('d-none'); $('#invoice-fields').prop('disabled', true);
        $('#reset-search').removeClass('d-none');
        $('#duplicate-warning').addClass('d-none'); $('#preview-status').text(''); $('#total_amount').val(''); $('#amount-hint').text(''); $('#use-reference').addClass('d-none');
        showError(''); review(); $('#tenant_search').trigger('focus');
    }
    $('#change-tenant').on('click', clearLease);
    function refreshPreview() {
        if (previewRequest) previewRequest.abort();
        previewGood = false;
        $('#duplicate-warning').addClass('d-none');
        if (!selected) { review(); return; }
        $('#preview-status').text('Checking tenancy and existing invoices…');
        const data = {lease_id:selected.lease_id, item_type_id:$('#item_type_id').val(), billing_month:$('#billing_month').val()};
        const leaseId = selected.lease_id;
        previewRequest = $.ajax({url:urls.preview, data, dataType:'json'}).done(response => {
            if (!selected || selected.lease_id !== leaseId) return;
            context = response;
            $('#rent-label').text(selected.lease_status === 'Active' ? 'Current unit rent' : 'Recorded lease rent');
            $('#selected-rent').text(response.rent_reference == null ? 'Not recorded' : money(response.rent_reference));
            $('#selected-balance').text(money(response.outstanding_invoices));
            const reference = isArrear() || data.billing_month < todayMonth ? response.lease_rent : response.rent_reference;
            $('#amount-hint').text(isRent() && (isArrear() || data.billing_month < todayMonth) ? 'Enter the verified amount owed for the selected month. Today’s unit rent is not assumed.' : '');
            $('#use-reference').toggleClass('d-none', !isRent() || reference == null).data('amount', reference);
            if (!amountEdited && !$('#total_amount').val() && !isArrear() && response.suggested_amount != null) $('#total_amount').val(response.suggested_amount);
            const duplicate = response.duplicate;
            $('#duplicate-warning').toggleClass('d-none', !duplicate);
            $('#duplicate-message').text(duplicate ? 'An invoice already exists for this tenancy, item and month' + (duplicate.reference ? ' ('+duplicate.reference+')' : '') + '.' : '');
            $('#duplicate-link').toggleClass('d-none', !duplicate?.url).attr('href', duplicate?.url || '#');
            previewGood = !!data.item_type_id && !!data.billing_month && !duplicate;
            $('#preview-status').text(duplicate ? 'Resolve the existing invoice before continuing.' : '');
            review();
        }).fail((xhr,status) => { if (status !== 'abort') { $('#preview-status').text('Could not check the invoice.'); showError('Unable to verify this invoice. Change the item or billing month to retry.'); review(); } });
        review();
    }
    function purposeForPeriod() {
        const previous = isRent() && $('#billing_month').val() && $('#billing_month').val() < todayMonth;
        if (previous && !isArrear()) $('#historical_invoice').prop('checked', true);
    }
    $('#item_type_id').on('change', () => { amountEdited=false; $('#total_amount').val(''); purposeForPeriod(); suggestDueDate(); showError(''); refreshPreview(); });
    $('#billing_month').on('change', () => { if (!amountEdited) $('#total_amount').val(''); purposeForPeriod(); suggestDueDate(); showError(''); refreshPreview(); });
    $('input[name=is_arrear]').on('change', () => { purposeForPeriod(); if (!amountEdited) $('#total_amount').val(''); suggestDueDate(); showError(''); refreshPreview(); });
    $('#total_amount').on('input', () => { amountEdited=true; review(); });
    $('#use-reference').on('click', function () { $('#total_amount').val($(this).data('amount')); amountEdited=true; review(); });
    $('#date_due').on('input change', () => { dueDateEdited = !!$('#date_due').val(); review(); });
    $('#arrear_reason').on('input change', review);
    $.ajax({url:urls.items,dataType:'json'}).done(response => {
        items = response.items || [];
        items.forEach(item => $('#item_type_id').append(new Option(item.item_name,item.id)));
    }).fail(() => showError('Could not load invoice items. Reload and try again.'));
    $('#createInvoiceForm').on('submit', function (event) {
        event.preventDefault();
        if (!selected || !previewGood || saving || succeeded || !this.reportValidity()) return;
        if (isRent() && isArrear() && (invalidHistoricalPeriod() || Number($('#total_amount').val()) <= 0)) { showError('Historical rent must be for an earlier month and have a positive amount.'); return; }
        saving = true; showError(''); $('#submit_btn').text('Creating invoice…'); updateButton();
        const payload = {tenant_id:selected.tenant_id, property_id:selected.property_id, unit_id:selected.unit_id, lease_id:selected.lease_id,
            item_type_id:$('#item_type_id').val(), returns_period:$('#billing_month').val()+'-01', date_due:$('#date_due').val(), total_amount:$('#total_amount').val(),
            is_arrear:isArrear()?'Yes':'No', arrear_reason:$('#arrear_reason').val().trim(), _token:@json(csrf_token())};
        $.ajax({url:urls.store,type:'POST',data:payload,dataType:'json'}).done(response => {
            if (!response.success || !response.details_url) { showError(response.message || 'Invoice could not be created.'); return; }
            succeeded = true;
            $('#success-reference').text((response.invoice?.reference_number || 'Invoice saved') + ' · ' + (response.invoice?.narration || '') + ' · ' + money(response.invoice?.total_amount));
            $('#success-view').attr('href',response.details_url); $('#invoice-success').removeClass('d-none'); $('#createInvoiceForm').addClass('d-none');
            document.getElementById('invoice-success').scrollIntoView({block:'start'});
        }).fail(xhr => {
            const errors = xhr.responseJSON?.errors;
            showError(errors ? Object.values(errors).flat().join(' ') : (xhr.responseJSON?.message || 'Invoice could not be created. Check the invoice details and try again.'));
            refreshPreview();
        }).always(() => { saving=false; $('#submit_btn').text('Create invoice'); updateButton(); });
    });
    $('#create-another').on('click', () => {
        succeeded=false; $('#invoice-success').addClass('d-none'); $('#createInvoiceForm').removeClass('d-none')[0].reset();
        $('#billing_month').val(postArrears ? '' : todayMonth); $('#tenant_search').val(''); $('#property_filter').val('').trigger('change.select2'); $('#status_filter').val('all'); clearLease(); search();
        history.replaceState(null,'',window.location.pathname + (postArrears ? '?purpose=historical' : ''));
    });
    if (prefill.property_id) $('#property_filter').val(prefill.property_id).trigger('change.select2');
    updateSearchScope();
    if (Object.keys(prefill).length) search(prefill,true);
    review();
});
</script>
@endsection
