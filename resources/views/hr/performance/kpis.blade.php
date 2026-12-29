@extends('layouts.main')

@section('styles')
<style>
    /* Performance Review > KPIs. Scoped to .pk-* so nothing else on the site changes. */
    .pk-hint { font-size: .8125rem; color: #6b7a8c; }
    .pk-positions { max-height: 70vh; overflow-y: auto; }
    .pk-position { cursor: pointer; border-left: 3px solid transparent; }
    .pk-position.active { background: #eef4ff; border-left-color: #2f6fed; color: #212529; }
    .pk-position .pk-count { font-size: .72rem; }
    #pkTable thead th { background: #f6f8fb; color: #5b6b7c; font-size: .72rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; white-space: nowrap; }
    #pkTable tbody td { vertical-align: middle; }
    #pkTable tr.pk-off > td { background: #fafafa; color: #7a8794; }
    .pk-icon-btn { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; padding: 0; }
    .pk-icon-btn .material-symbols-outlined { font-size: 18px; }
    .pk-measure { font-size: .8125rem; }
    .pk-lib-title { font-size: .72rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #5b6b7c; margin: 1rem 0 .5rem; }
    .pk-lib-title:first-child { margin-top: 0; }
    .pk-lib { border: 1px solid #dbe3ec; border-radius: .6rem; padding: .75rem .9rem; margin-bottom: .6rem; background: #fff; }
    .pk-lib.is-suggested { border-left: 4px solid #2f6fed; }
    .pk-sugg { display: inline-block; min-width: 1.9rem; text-align: center; border-radius: 999px; font-weight: 700; padding: 1px 8px; background: #eef2f7; color: #5b6b7c; }
    .pk-sugg.pk-tone-good { background: #e3f6ea; color: #1a7f3c; } .pk-sugg.pk-tone-watch { background: #fff4d6; color: #8a6100; } .pk-sugg.pk-tone-concern { background: #fde4e2; color: #b3261e; }
    .pk-preview-table th { font-size: .7rem; text-transform: uppercase; letter-spacing: .03em; color: #5b6b7c; white-space: nowrap; }
    .pk-share { background: #f6f8fb; border: 1px solid #e3e9f0; border-radius: .5rem; padding: .55rem .75rem; }
    .pk-starter { font-size: .68rem; font-weight: 600; letter-spacing: .02em; text-transform: uppercase; color: #5b6b7c; background: #eef2f7; border: 1px solid #dbe3ec; border-radius: 999px; padding: 1px 8px; margin-left: 6px; vertical-align: middle; }
</style>
@endsection

@section('content')
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">
        <div class="row g-3">
            <div class="col-12 col-lg-4 col-xl-3">
                <div class="card">
                    <div class="card-header card-no-border py-3">
                        <h5 class="mb-1">Positions</h5>
                        <div class="pk-hint">Pick a position to set what it is rated on.</div>
                        <input type="search" class="form-control form-control-sm mt-2" id="pkSearch" placeholder="Search positions" aria-label="Search positions">
                    </div>
                    <div class="list-group list-group-flush pk-positions" id="pkPositions"><div class="list-group-item text-muted">Loading...</div></div>
                </div>
            </div>
            <div class="col-12 col-lg-8 col-xl-9">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-start flex-wrap gap-2 py-3">
                        <div class="me-auto">
                            <h5 class="mb-0" id="pkTitle">KPIs</h5>
                            <div class="pk-hint mt-1" id="pkSubtitle">Choose a position on the left.</div>
                        </div>
                        <div class="d-flex gap-2" id="pkActions" style="display:none !important;">
                            <button type="button" class="btn btn-light btn-sm d-none align-items-center gap-1" id="pkBalance" title="Share the weights of the switched-on criteria out in proportion so they total 100%">
                                <span class="material-symbols-outlined" style="font-size:18px;">balance</span> Balance to 100
                            </button>
                            <button type="button" class="btn btn-outline-primary btn-sm d-none align-items-center gap-1" id="pkStarters">
                                <span class="material-symbols-outlined" style="font-size:18px;">playlist_add_check</span> Switch on the starter criteria
                            </button>
                            <button type="button" class="btn btn-light btn-sm d-inline-flex align-items-center gap-1" id="pkCopy">
                                <span class="material-symbols-outlined" style="font-size:18px;">content_copy</span> Copy from another position
                            </button>
                            <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" id="pkAdd">
                                <span class="material-symbols-outlined" style="font-size:18px;">add_circle</span> Add criterion
                            </button>
                        </div>
                    </div>
                    <div class="card-body pt-0">
                        <div class="table-responsive">
                            <table class="table align-middle" id="pkTable">
                                <thead><tr><th>Order</th><th>Criterion</th><th>Measured by</th><th>Weight (%)</th><th>In next cycle</th><th></th></tr></thead>
                                <tbody><tr><td colspan="6" class="text-center text-muted py-4">No position chosen.</td></tr></tbody>
                            </table>
                        </div>
                        <div class="alert py-2 mb-2 d-none" id="pkTotal" role="status"></div>
                        <div class="pk-hint">Each criterion is rated 1 to 10 by the staff member, their supervisor and HR. The weight is its share of the score: the switched-on weights of a position must total 100% before a cycle can be published. A cycle copies these when it is published, so changes here never alter reviews already made.</div>
                        <div class="pk-hint mt-1">A criterion can also be measured by a figure the system works out for the review period, such as rent collection or occupancy. The reviewer then sees the figure, the target and a suggested rating, and still gives the rating themselves. Starter criteria are loaded switched off for HR to check and switch on.</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="pkModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="pkForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="pkModalTitle">Add criterion</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="pkId" value="">
                <div class="mb-3">
                    <label for="pkName" class="form-label">Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="pkName" maxlength="150" required placeholder="For example Attendance">
                    <div class="invalid-feedback" id="pkNameError"></div>
                </div>
                <div class="mb-3">
                    <label for="pkDescription" class="form-label">What it covers</label>
                    <textarea class="form-control" id="pkDescription" rows="2" maxlength="1000" placeholder="Shown to the person rating, so they know what to think about"></textarea>
                    <div class="invalid-feedback" id="pkDescriptionError"></div>
                </div>
                <div class="row g-3">
                    <div class="col-6">
                        <label for="pkWeight" class="form-label">Weight (%) <span class="text-danger">*</span></label>
                        <input type="number" class="form-control" id="pkWeight" min="0.01" max="100" step="0.01">
                        <div class="invalid-feedback" id="pkWeightError"></div>
                        <div class="pk-hint mt-1">Its share of the score. The switched-on criteria of a position must add up to 100.</div>
                    </div>
                    <div class="col-6">
                        <label for="pkOrder" class="form-label">Order</label>
                        <input type="number" class="form-control" id="pkOrder" min="0" max="65000" step="1" placeholder="Last">
                        <div class="invalid-feedback" id="pkOrderError"></div>
                        <div class="pk-hint mt-1">Where it appears on the review: smaller numbers first. Leave empty to put it last.</div>
                    </div>
                </div>
                <div class="pk-share mt-3 d-none" id="pkRebalanceBox">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="pkRebalance" checked>
                        <label class="form-check-label" for="pkRebalance">Share the rest out so the total stays 100%</label>
                    </div>
                    <div class="pk-hint mt-1" id="pkRebalanceNote"></div>
                </div>
                <div class="mt-3">
                    <label for="pkMeasure" class="form-label">Measured by</label>
                    <select class="form-select" id="pkMeasure"><option value="">Rating only (no system figure)</option></select>
                    <div class="pk-hint mt-1" id="pkMeasureHelp"></div>
                </div>
                <div class="row g-3 mt-0 d-none" id="pkTargetRow">
                    <div class="col-6">
                        <label for="pkTarget" class="form-label">Target</label>
                        <div class="input-group">
                            <input type="number" class="form-control" id="pkTarget" min="0" step="0.1">
                            <span class="input-group-text" id="pkTargetUnit">%</span>
                        </div>
                        <div class="invalid-feedback d-block" id="pkTargetError"></div>
                    </div>
                    <div class="col-6"><div class="pk-hint pt-4" id="pkTargetHint"></div></div>
                </div>
                <div class="mt-2 d-none" id="pkPreviewWrap">
                    <button type="button" class="btn btn-light btn-sm" id="pkPreviewBtn">Preview the figures</button>
                    <div class="mt-2" id="pkPreviewBox"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="pkSave">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="pkLibraryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="pkLibraryTitle">Add a criterion</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="pk-hint mb-3">Pick a criterion the system already knows how to measure. It works the figure out from the records for each person, shows it with a suggested rating, and the reviewer still decides. You set the weight and the target. Press Preview to see the figures for the people in this position first.</div>
                <div id="pkLibraryBody"><div class="text-muted">Loading...</div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light me-auto" id="pkOwn">Write my own criterion</button>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="pkCopyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="pkCopyForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title">Copy criteria</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label for="pkCopyFrom" class="form-label">Copy the active criteria of</label>
                <select class="form-select" id="pkCopyFrom"></select>
                <div class="pk-hint mt-2">They are added to this position. Any it already has by the same name are skipped.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Copy</button>
            </div>
        </form>
    </div>
</div>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/performance-review.js') }}?v={{ filemtime(public_path('assets/js/performance-review.js')) }}"></script>
<script>
    $(function() {
        const esc = window.PerformanceReview.escapeHtml;
        const csrf = $('meta[name="csrf-token"]').attr('content');
        const urls = {
            positions: "{{ route('ajax.performance.positions') }}",
            list: "{{ route('ajax.performance.kpis.list') }}",
            store: "{{ route('ajax.performance.kpis.store') }}",
            copy: "{{ route('ajax.performance.kpis.copy') }}",
            starters: "{{ route('ajax.performance.kpis.switch_on_starters') }}",
            library: "{{ route('ajax.performance.kpis.library') }}",
            preview: "{{ route('ajax.performance.kpis.preview') }}",
            balance: "{{ route('ajax.performance.kpis.balance') }}",
            base: "{{ url('/ajax/hr/performance/kpis') }}"
        };
        const modal = new bootstrap.Modal(document.getElementById('pkModal'));
        const copyModal = new bootstrap.Modal(document.getElementById('pkCopyModal'));
        const libraryModal = new bootstrap.Modal(document.getElementById('pkLibraryModal'));
        const WEIGHT_TOTAL = {{ \App\Models\PerformanceKpi::WEIGHT_TOTAL }};
        let positions = [];
        let current = null;   // the position being edited
        let kpis = [];
        let measures = [];    // the built-in figures a criterion can be measured by
        let library = [];     // the same, as ready-made criteria for the position being edited
        const PLAIN_HELP = "Leave as rating only, or pick a figure the system works out. The reviewer sees it with a suggested rating and still decides the rating.";

        function message(xhr, fallback) {
            const json = xhr.responseJSON || {};
            if (json.errors) return Object.values(json.errors).flat().join(' ');
            return json.error || json.message || fallback;
        }

        function api(method, url, data) {
            return $.ajax({ url: url, type: method, data: data || {}, dataType: 'json', headers: { 'X-CSRF-TOKEN': csrf } });
        }

        function round2(value) { return Math.round(value * 100) / 100; }

        // What is left to share out among the switched-on criteria; negative when they add up to too much
        function weightLeft() {
            return round2(WEIGHT_TOTAL - kpis.reduce(function(sum, kpi) { return sum + (kpi.is_active ? Number(kpi.weight) : 0); }, 0));
        }

        function drawTotal() {
            const $total = $('#pkTotal').removeClass('alert-success alert-warning');
            const anyOn = kpis.some(function(kpi) { return kpi.is_active; });
            // "Balance to 100" only when there is something switched on that does not total 100
            $('#pkBalance').toggleClass('d-none', !(anyOn && weightLeft() !== 0)).toggleClass('d-inline-flex', anyOn && weightLeft() !== 0);
            if (!anyOn) { $total.addClass('d-none'); return; }
            const left = weightLeft();
            const text = 'Switched-on weights total ' + round2(WEIGHT_TOTAL - left) + '%. '
                + (left === 0 ? 'Ready to publish.' : (left > 0 ? left + '% still to share out.' : -left + '% too much.'));
            $total.removeClass('d-none').addClass(left === 0 ? 'alert-success' : 'alert-warning').text(text);
        }

        function drawPositions() {
            const term = $.trim($('#pkSearch').val()).toLowerCase();
            const html = positions.filter(function(position) { return !term || position.name.toLowerCase().indexOf(term) !== -1; }).map(function(position) {
                return '<div class="list-group-item pk-position' + (current && current.id === position.id ? ' active' : '') + '" data-id="' + position.id + '">'
                    + '<div class="fw-semibold">' + esc(position.name) + '</div>'
                    + '<div class="pk-count text-muted">' + position.kpi_count + (position.kpi_count === 1 ? ' criterion' : ' criteria') + ' · ' + position.staff_count + ' active staff'
                    + (position.kpi_count === 0 && position.staff_count > 0 ? ' · <span class="text-danger">not set up</span>' : '')
                    + (position.kpi_count === 0 && position.starter_off > 0 ? ' · <span class="text-primary">' + position.starter_off + ' starter criteria ready</span>' : '')
                    + (position.kpi_count > 0 && position.weight_total !== WEIGHT_TOTAL ? ' · <span class="text-danger">weights ' + position.weight_total + '%</span>' : '') + '</div></div>';
            }).join('');
            $('#pkPositions').html(html || '<div class="list-group-item text-muted">No positions match.</div>');
        }

        function loadPositions(keep) {
            return $.getJSON(urls.positions).done(function(res) {
                positions = res.positions;
                drawPositions();
                if (keep && current) { current = positions.filter(function(position) { return position.id === current.id; })[0] || current; }
            }).fail(function(xhr) { toastr.error(message(xhr, 'The positions could not be loaded.')); });
        }

        function loadKpis() {
            if (!current) return;
            $.getJSON(urls.list, { position_id: current.id }).done(function(res) {
                kpis = res.kpis;
                measures = res.measures || [];
                drawTotal();
                // Starter criteria are loaded switched off; one button switches the whole set on for a position that has nothing on yet
                const waiting = kpis.filter(function(kpi) { return kpi.is_starter && !kpi.is_active; }).length;
                $('#pkStarters').toggleClass('d-none', !(waiting > 0 && !kpis.some(function(kpi) { return kpi.is_active; }))).toggleClass('d-inline-flex', waiting > 0 && !kpis.some(function(kpi) { return kpi.is_active; }));
                $('#pkTitle').text(res.position.name);
                $('#pkSubtitle').html(res.position.reports_to
                    ? 'Rated by the holder of <strong>' + esc(res.position.reports_to) + '</strong> (the position it reports to), then HR.'
                    : 'This position has no "reports to", so HR does the rating after the staff member.');
                $('#pkActions').attr('style', '');
                if (!kpis.length) {
                    $('#pkTable tbody').html('<tr><td colspan="6" class="text-center text-muted py-4">No criteria yet. Staff in this position get no review until you add some.</td></tr>');
                    return;
                }
                $('#pkTable tbody').html(kpis.map(function(kpi) {
                    return '<tr data-id="' + kpi.id + '"' + (kpi.is_active ? '' : ' class="pk-off"') + '>'
                        + '<td>' + esc(kpi.sort_order) + '</td>'
                        + '<td><div class="fw-semibold">' + esc(kpi.name) + (kpi.is_starter ? '<span class="pk-starter">Starter</span>' : '') + '</div>' + (kpi.description ? '<div class="pk-hint">' + esc(kpi.description) + '</div>' : '') + '</td>'
                        + '<td class="pk-measure">' + measuredBy(kpi) + '</td>'
                        + '<td>' + esc(kpi.weight) + '</td>'
                        + '<td class="text-nowrap"><div class="form-check form-switch m-0 d-inline-block"><input class="form-check-input pk-toggle" type="checkbox" role="switch"' + (kpi.is_active ? ' checked' : '') + ' aria-label="Include ' + esc(kpi.name) + ' in the next cycle"></div> <span class="small ' + (kpi.is_active ? 'text-success' : 'text-muted') + '">' + (kpi.is_active ? 'On' : 'Off') + '</span></td>'
                        + '<td class="text-end text-nowrap"><button type="button" class="btn btn-sm btn-outline-primary pk-icon-btn pk-edit" title="Edit" aria-label="Edit ' + esc(kpi.name) + '"><span class="material-symbols-outlined">edit</span></button> '
                        + '<button type="button" class="btn btn-sm btn-outline-danger pk-icon-btn pk-delete" title="Delete" aria-label="Delete ' + esc(kpi.name) + '"><span class="material-symbols-outlined">delete</span></button></td></tr>';
                }).join(''));
            }).fail(function(xhr) { toastr.error(message(xhr, 'The criteria could not be loaded.')); });
        }

        function measureOf(key) { return measures.filter(function(measure) { return measure.key === key; })[0]; }

        // What a criterion is measured by, with its target, or a note that it is a plain rating
        function measuredBy(kpi) {
            const measure = measureOf(kpi.measure_key);
            if (!measure) return '<span class="text-muted">Rating only</span>';
            const unit = measure.unit === 'percent' ? '%' : '';
            return '<div>' + esc(measure.label) + '</div><div class="pk-hint">Target ' + (measure.higher_is_better ? 'at least ' : 'at most ') + esc(kpi.target_value === null ? measure.target : kpi.target_value) + unit + '</div>';
        }

        function fillMeasures(selected) {
            const groups = {};
            measures.forEach(function(measure) { (groups[measure.group] = groups[measure.group] || []).push(measure); });
            let html = '<option value="">Rating only (no system figure)</option>';
            Object.keys(groups).forEach(function(group) {
                html += '<optgroup label="' + esc(group) + '">' + groups[group].map(function(measure) {
                    return '<option value="' + esc(measure.key) + '"' + (measure.key === selected ? ' selected' : '') + '>' + esc(measure.label) + '</option>';
                }).join('') + '</optgroup>';
            });
            $('#pkMeasure').html(html);
        }

        // Shows the target box and what the chosen measure means; a new choice starts from the measure's usual target
        function showMeasure(resetTarget) {
            const measure = measureOf($('#pkMeasure').val());
            $('#pkTargetRow').toggleClass('d-none', !measure);
            $('#pkPreviewWrap').toggleClass('d-none', !measure);
            if (!measure) { $('#pkMeasureHelp').text(PLAIN_HELP); $('#pkPreviewBox').empty(); return; }
            const unit = measure.unit === 'percent' ? '%' : '';
            $('#pkMeasureHelp').text(measure.help);
            $('#pkTargetUnit').text(unit || '#');
            if (resetTarget) $('#pkTarget').val(measure.target);
            $('#pkTargetHint').text((measure.higher_is_better ? 'At or above the target suggests 10; ' + measure.worst + unit + ' or less suggests 1.' : 'At or below the target suggests 10; ' + measure.worst + unit + ' or more suggests 1.'));
        }

        // ── the library and the preview ─────────────────────────────────────

        function previewHtml(res) {
            if (!res.rows.length) return '<div class="pk-hint">Nobody holds this position right now, so there is nothing to show yet.</div>';
            const head = '<div class="pk-hint mb-1">Looking at ' + esc(res.period) + '. ' + (res.shown < res.total ? 'Showing ' + res.shown + ' of ' + res.total + ' people. ' : '')
                + res.with_data + ' of ' + res.shown + (res.shown === 1 ? ' has' : ' have') + ' data.</div>';
            const rows = res.rows.map(function(row) {
                const suggestion = row.suggested === null ? '<span class="text-muted">-</span>' : '<span class="pk-sugg pk-tone-' + esc(row.flag) + '">' + esc(row.suggested) + '</span>';
                return '<tr><td>' + esc(row.name) + '</td><td class="text-nowrap fw-semibold">' + esc(row.display) + '</td><td>' + suggestion + '</td><td class="pk-hint">' + esc(row.note || '') + '</td></tr>';
            }).join('');
            return head + '<div class="table-responsive"><table class="table table-sm mb-0 pk-preview-table"><thead><tr><th>Person</th><th>Figure</th><th>Suggests</th><th>Based on</th></tr></thead><tbody>' + rows + '</tbody></table></div>';
        }

        // Works the figures out for the people who hold the position and shows them in $box (it can take a few seconds)
        function loadPreview($box, $button, key, target) {
            $box.html('<div class="pk-hint">Working the figures out for the people in this position...</div>');
            $button.prop('disabled', true);
            $.getJSON(urls.preview, { position_id: current.id, measure_key: key, target_value: target }).done(function(res) {
                $box.html(previewHtml(res));
            }).fail(function(xhr) {
                $box.html('<div class="text-danger small">' + esc(message(xhr, 'The preview could not be worked out.')) + '</div>');
            }).always(function() { $button.prop('disabled', false); });
        }

        function libraryCard(entry) {
            return '<div class="pk-lib' + (entry.suggested ? ' is-suggested' : '') + '" data-key="' + esc(entry.key) + '">'
                + '<div class="d-flex align-items-start gap-2 flex-wrap">'
                + '<div class="me-auto"><div class="fw-semibold">' + esc(entry.name) + (entry.already_added ? '<span class="pk-starter">Already added</span>' : '') + '</div>'
                + '<div class="pk-hint">' + esc(entry.description) + '</div>'
                + '<div class="pk-hint mt-1"><strong>Pulls from:</strong> ' + esc(entry.pulls_from) + '</div>'
                + '<div class="pk-hint">Measured as ' + esc(entry.label) + ', usual target ' + (entry.higher_is_better ? 'at least ' : 'at most ') + esc(entry.target) + (entry.unit === 'percent' ? '%' : '') + '</div></div>'
                + '<div class="text-nowrap"><button type="button" class="btn btn-sm btn-light pk-lib-preview">Preview</button> <button type="button" class="btn btn-sm btn-primary pk-lib-use">Use this</button></div></div>'
                + '<div class="pk-lib-box mt-2 d-none"></div></div>';
        }

        function drawLibrary(res) {
            library = res.entries;
            const suggested = library.filter(function(entry) { return entry.suggested; });
            const others = library.filter(function(entry) { return !entry.suggested; });
            $('#pkLibraryBody').html(
                (suggested.length ? '<div class="pk-lib-title">Suggested for ' + esc(res.position) + '</div>' + suggested.map(libraryCard).join('') : '')
                + (others.length ? '<div class="pk-lib-title">' + (suggested.length ? 'More criteria' : 'Criteria') + '</div>' + others.map(libraryCard).join('') : ''));
        }

        function libraryEntry(key) { return library.filter(function(entry) { return entry.key === key; })[0]; }

        function openLibrary() {
            $('#pkLibraryTitle').text('Add a criterion to ' + current.name);
            $('#pkLibraryBody').html('<div class="text-muted">Loading...</div>');
            libraryModal.show();
            $.getJSON(urls.library, { position_id: current.id }).done(drawLibrary).fail(function(xhr) {
                $('#pkLibraryBody').html('<div class="text-danger">' + esc(message(xhr, 'The criteria could not be loaded.')) + '</div>');
            });
        }

        function find(id) { return kpis.filter(function(kpi) { return String(kpi.id) === String(id); })[0]; }

        function clearErrors() {
            $('#pkForm .form-control, #pkForm .form-select').removeClass('is-invalid');
            $('#pkForm .invalid-feedback').text('');
        }

        // kpi: the criterion being edited, or null to add one; preset: a library entry to start the new one from
        function openModal(kpi, preset) {
            clearErrors();
            $('#pkModalTitle').text(kpi ? 'Edit ' + kpi.name : 'Add criterion to ' + current.name);
            $('#pkId').val(kpi ? kpi.id : '');
            $('#pkName').val(kpi ? kpi.name : (preset ? preset.name : ''));
            $('#pkDescription').val(kpi ? (kpi.description || '') : (preset ? preset.description : ''));
            $('#pkWeight').val(kpi ? kpi.weight : (weightLeft() > 0 ? weightLeft() : ''));
            $('#pkOrder').val(kpi ? kpi.sort_order : '');
            fillMeasures(kpi ? kpi.measure_key : (preset ? preset.key : ''));
            $('#pkTarget').val(kpi && kpi.target_value !== null ? kpi.target_value : (preset ? preset.target : ''));
            showMeasure(false);
            $('#pkPreviewBox').empty();
            $('#pkRebalance').prop('checked', true);
            showRebalance();
            modal.show();
        }

        // When adding on top of switched-on criteria, offers to share the rest out and shows what each would become
        function showRebalance() {
            const adding = !$('#pkId').val();
            const on = kpis.filter(function(kpi) { return kpi.is_active; });
            const weight = Number($('#pkWeight').val());
            const total = round2(on.reduce(function(sum, kpi) { return sum + Number(kpi.weight); }, 0) + (weight > 0 ? weight : 0));
            const needed = adding && on.length > 0 && weight > 0 && total !== WEIGHT_TOTAL;
            $('#pkRebalanceBox').toggleClass('d-none', !needed);
            if (!needed) return;
            if (!$('#pkRebalance').is(':checked')) {
                $('#pkRebalanceNote').text('The switched-on weights would total ' + total + '%. Change the others yourself before a cycle can be published, or use Balance to 100 afterwards.');
                return;
            }
            if (weight >= WEIGHT_TOTAL) {
                $('#pkRebalanceNote').text('A weight of 100 leaves nothing for the others. Give it less.');
                return;
            }
            const now = on.map(function(kpi) { return Number(kpi.weight); });
            const after = window.PerformanceReview.shareWeights(now, round2(WEIGHT_TOTAL - weight));
            $('#pkRebalanceNote').text('The total would be ' + total + '%. Sharing the rest out in proportion: '
                + on.map(function(kpi, index) { return kpi.name + ' ' + now[index] + ' to ' + after[index]; }).join(', ') + '.');
        }

        $('#pkPositions').on('click', '.pk-position', function() {
            const id = Number($(this).attr('data-id'));
            current = positions.filter(function(position) { return position.id === id; })[0];
            drawPositions();
            loadKpis();
        });
        $('#pkSearch').on('input', drawPositions);
        $('#pkAdd').on('click', openLibrary);
        $('#pkOwn').on('click', function() { libraryModal.hide(); openModal(null); });
        $('#pkLibraryBody').on('click', '.pk-lib-use', function() {
            const entry = libraryEntry($(this).closest('.pk-lib').attr('data-key'));
            if (!entry) return;
            libraryModal.hide();
            openModal(null, entry);
        });
        $('#pkLibraryBody').on('click', '.pk-lib-preview', function() {
            const $card = $(this).closest('.pk-lib');
            const $box = $card.find('.pk-lib-box');
            if (!$box.hasClass('d-none') && $box.data('loaded')) { $box.addClass('d-none'); return; }
            $box.removeClass('d-none').data('loaded', true);
            loadPreview($box, $(this), $card.attr('data-key'), '');
        });
        $('#pkPreviewBtn').on('click', function() {
            loadPreview($('#pkPreviewBox'), $(this), $('#pkMeasure').val(), $('#pkTarget').val());
        });
        $('#pkTarget').on('input', function() { $('#pkPreviewBox').empty(); });
        $('#pkWeight').on('input', showRebalance);
        $('#pkRebalance').on('change', showRebalance);
        $('#pkBalance').on('click', function() {
            if (!confirm('Share the weights of the switched-on criteria out in proportion so they total 100%?')) return;
            api('POST', urls.balance, { position_id: current.id }).done(function(res) {
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) { toastr.error(message(xhr, 'The weights could not be balanced.')); });
        });
        $('#pkMeasure').on('change', function() { showMeasure(true); });
        $('#pkStarters').on('click', function() {
            api('POST', urls.starters, { position_id: current.id }).done(function(res) {
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) { toastr.error(message(xhr, 'The starter criteria could not be switched on.')); });
        });
        $(document).on('click', '.pk-edit', function() { openModal(find($(this).closest('tr').attr('data-id'))); });

        $('#pkForm').on('submit', function(event) {
            event.preventDefault();
            clearErrors();
            const id = $('#pkId').val();
            if ($('#pkWeight').val() === '') {
                $('#pkWeight').addClass('is-invalid');
                $('#pkWeightError').text('Give its share of the score, in percent.');
                return;
            }
            const data = { name: $('#pkName').val(), description: $('#pkDescription').val(), weight: $('#pkWeight').val(), sort_order: $('#pkOrder').val(), measure_key: $('#pkMeasure').val(), target_value: $('#pkMeasure').val() ? $('#pkTarget').val() : '' };
            if (!id) {
                data.position_id = current.id;
                data.rebalance = !$('#pkRebalanceBox').hasClass('d-none') && $('#pkRebalance').is(':checked') ? 1 : 0;
            }
            $('#pkSave').prop('disabled', true);
            api('POST', id ? urls.base + '/' + id : urls.store, data).done(function(res) {
                modal.hide();
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) {
                const errors = (xhr.responseJSON && xhr.responseJSON.errors) || {};
                const fields = { name: 'Name', description: 'Description', weight: 'Weight', sort_order: 'Order', target_value: 'Target', measure_key: 'Measure' };
                let shown = false;
                Object.keys(fields).forEach(function(field) {
                    if (!errors[field]) return;
                    const key = field === 'sort_order' ? 'Order' : fields[field];
                    $('#pk' + key).addClass('is-invalid');
                    $('#pk' + key + 'Error').text(errors[field][0]);
                    shown = true;
                });
                if (!shown) toastr.error(message(xhr, 'The criterion could not be saved.'));
            }).always(function() { $('#pkSave').prop('disabled', false); });
        });

        $(document).on('change', '.pk-toggle', function() {
            const $box = $(this);
            api('POST', urls.base + '/' + $box.closest('tr').attr('data-id') + '/toggle').done(function(res) {
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) {
                $box.prop('checked', !$box.is(':checked'));
                toastr.error(message(xhr, 'The criterion could not be changed.'));
            });
        });

        $(document).on('click', '.pk-delete', function() {
            const kpi = find($(this).closest('tr').attr('data-id'));
            if (!kpi || !confirm('Delete "' + kpi.name + '"? This cannot be undone.')) return;
            api('DELETE', urls.base + '/' + kpi.id).done(function(res) {
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) { toastr.error(message(xhr, 'The criterion could not be deleted.')); });
        });

        $('#pkCopy').on('click', function() {
            const options = positions.filter(function(position) { return current && position.id !== current.id && position.kpi_count > 0; }).map(function(position) {
                return '<option value="' + position.id + '">' + esc(position.name) + ' (' + position.kpi_count + ')</option>';
            });
            if (!options.length) { toastr.info('No other position has criteria to copy yet.'); return; }
            $('#pkCopyFrom').html(options.join(''));
            copyModal.show();
        });

        $('#pkCopyForm').on('submit', function(event) {
            event.preventDefault();
            api('POST', urls.copy, { from_position_id: $('#pkCopyFrom').val(), to_position_id: current.id }).done(function(res) {
                copyModal.hide();
                toastr.success(res.message);
                loadKpis();
                loadPositions(true);
            }).fail(function(xhr) { toastr.error(message(xhr, 'The criteria could not be copied.')); });
        });

        loadPositions();
    });
</script>
@endsection
