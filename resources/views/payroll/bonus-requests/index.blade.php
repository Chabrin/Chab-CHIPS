@extends('layouts.main')

@section('content')
@php use App\Models\BonusRequest; use App\Models\BonusWay; @endphp
<div class="page-body" style="padding-top:10px;">
    <div class="container-fluid">

        @if($errors->any() && !old('staff_id'))
            <div class="alert alert-danger py-2">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
        @endif

        <div class="row mb-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header card-no-border d-flex align-items-center flex-wrap gap-2">
                        <div>
                            <h5 class="mb-0">Bonus Requests</h5>
                            <small class="text-muted">A bonus is asked for here, approved by a second person, and then paid with that month's salary.</small>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2 align-items-center">
                            @if($waitingCount > 0)<span class="badge bg-warning text-dark" id="waitingBadge">{{ $waitingCount }} waiting for you</span>@endif
                            @if($canCreate)
                                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bonusModal" id="askButton">Ask for a bonus</button>
                            @endif
                        </div>
                    </div>
                    <div class="card-body">
                        <ul class="nav nav-tabs mb-3">
                            <li class="nav-item"><a class="nav-link {{ $tab === 'requests' ? 'active' : '' }}" href="{{ route('bonus-requests.index') }}">Requests</a></li>
                            <li class="nav-item"><a class="nav-link {{ $tab === 'gratuity' ? 'active' : '' }}" href="{{ route('bonus-requests.index', ['tab' => 'gratuity']) }}">Gratuity/service pay</a></li>
                            <li class="nav-item"><a class="nav-link {{ $tab === 'settings' ? 'active' : '' }}" href="{{ route('bonus-requests.index', ['tab' => 'settings']) }}">Settings</a></li>
                        </ul>

                        @if($tab === 'requests')
                            <form method="GET" action="{{ route('bonus-requests.index') }}" class="row g-2 mb-3 align-items-end">
                                <div class="col-auto">
                                    <label class="form-label small mb-0" for="statusFilter">Show</label>
                                    <select class="form-select form-select-sm" name="status" id="statusFilter">
                                        <option value="open" {{ $status === 'open' ? 'selected' : '' }}>Waiting for approval</option>
                                        <option value="all" {{ $status === 'all' ? 'selected' : '' }}>Everything</option>
                                        @foreach(BonusRequest::STATUS_LABELS as $key => $label)
                                            @continue($key === BonusRequest::WITH_APPROVER)
                                            <option value="{{ $key }}" {{ $status === $key ? 'selected' : '' }}>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-auto">
                                    <label class="form-label small mb-0" for="monthFilter">Pay month</label>
                                    <input type="month" class="form-control form-control-sm" name="month" id="monthFilter" value="{{ $month }}">
                                </div>
                                <div class="col-auto"><button class="btn btn-light btn-sm" type="submit">Filter</button></div>
                            </form>

                            @if($rows->isEmpty())
                                <p class="text-muted mb-0">No requests to show.</p>
                            @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="bonusTable">
                                    <thead><tr><th>Asked</th><th>Staff member</th><th>Pay month</th><th>How it is set</th><th class="text-end">Amount (KES)</th><th>Status</th><th></th></tr></thead>
                                    <tbody>
                                    @foreach($rows as $row)
                                        <tr>
                                            <td>{{ $row->created_at?->format('d M Y') }}</td>
                                            <td>{{ $row->staff?->full_names }}<div class="small text-muted">{{ $row->staff?->staff_number }}</div></td>
                                            <td>{{ $row->payroll_month?->format('M Y') }}<div class="small text-muted">{{ $row->element?->element_name }}</div></td>
                                            <td>{{ $row->basis_label }}@if($row->basis_detail)<div class="small text-muted">{{ $row->basis_detail }}</div>@endif</td>
                                            <td class="text-end">{{ number_format((float) $row->amount, 2) }}</td>
                                            <td><span class="badge bg-{{ $row->status_colour }}">{{ $row->status_label }}</span></td>
                                            <td class="text-end"><a class="btn btn-outline-primary btn-sm" href="{{ route('bonus-requests.show', $row->token) }}">Open</a></td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @endif

                        @elseif($tab === 'gratuity')
                            <p class="text-muted small">Gratuity/service pay is a term of the contract: switch it on, and set the rate, on the contract form. It is earned as the contract runs. It is paid at the end of the contract by asking for it as a bonus ("Gratuity/service pay owed on the contract"), or it is filled in on the final dues when the person leaves. What has already been asked for or paid is never counted twice.</p>

                            <form method="POST" action="{{ route('bonus-requests.gratuity-defaults') }}" id="gratuityDefaultsForm" class="mb-4" style="max-width:640px;">
                                @csrf
                                <fieldset {{ $canManage ? '' : 'disabled' }}>
                                    <h6>What a new contract starts with</h6>
                                    <div class="row g-2">
                                        <div class="col-md-8">
                                            <label class="form-label" for="gratuity_basis">How it is worked out</label>
                                            <select class="form-select" name="gratuity_basis" id="gratuity_basis">
                                                @foreach($gratuityBases as $key => $label)
                                                    <option value="{{ $key }}" {{ old('gratuity_basis', $gratuityDefaults['basis']) === $key ? 'selected' : '' }}>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label" for="gratuity_rate">Rate</label>
                                            <input type="number" step="0.01" min="0.01" max="100" class="form-control" name="gratuity_rate" id="gratuity_rate" value="{{ old('gratuity_rate', $gratuityDefaults['rate']) }}" required>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block mt-1">The rate is a percent for the first way and a number of days for the second. These only fill in the contract form: each contract keeps its own rate once it is saved, and can have a different one.</small>
                                    @if($canManage)<button type="submit" class="btn btn-primary btn-sm mt-2">Save the defaults</button>@endif
                                </fieldset>
                                @unless($canManage)<small class="text-muted d-block mt-2">You can see these but not change them.</small>@endunless
                            </form>

                            <h6>Staff who earn gratuity/service pay on a current contract</h6>
                            @if($gratuityRows->isEmpty())
                                <p class="text-muted mb-0" id="noGratuity">No current contract has gratuity/service pay yet. Switch it on in the contract form.</p>
                            @else
                            <div class="table-responsive">
                                <table class="table table-sm align-middle" id="gratuityTable">
                                    <thead><tr><th>Staff member</th><th>Contract</th><th>Terms</th><th class="text-end">Earned so far (KES)</th><th class="text-end">Asked for or paid (KES)</th><th class="text-end">Owed (KES)</th></tr></thead>
                                    <tbody>
                                    @foreach($gratuityRows as $row)
                                        <tr>
                                            <td>{{ $row['contract']->employee?->full_names }}<div class="small text-muted">{{ $row['contract']->employee?->staff_number }}</div></td>
                                            <td>{{ $row['earned']['from']->format('d M Y') }} to {{ $row['contract']->date_end ? $row['contract']->date_end->format('d M Y') : 'no end date' }}</td>
                                            <td>{{ $row['earned']['terms'] }}</td>
                                            <td class="text-end">{{ number_format($row['earned']['amount'], 2) }}</td>
                                            <td class="text-end">{{ number_format($row['requested'], 2) }}</td>
                                            <td class="text-end fw-semibold">{{ number_format($row['owed'], 2) }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <small class="text-muted">Worked out to today, on each contract's current basic pay.</small>
                            @endif

                        @else
                            {{-- The ways to set the amount: the choices under "How is the amount set?" on the bonus form --}}
                            <div id="waysSection" class="mb-4">
                                <h6>Ways to set the amount</h6>
                                <p class="text-muted small">These are the choices under "How is the amount set?" when a bonus is asked for. Rename them, hide the ones you do not use, put them in the order you want, or add your own. A way you add has its figure set here once (an amount, a share of basic pay or a number of days of basic pay), so whoever asks for the bonus only picks it. The built-in ways can be renamed and hidden but not deleted, and the performance level shares and the limit below still apply to them.</p>
                                @if(!$waysReady)
                                    <div class="alert alert-warning py-2" id="waysNotReady">The list of ways is not available yet: the latest database update has not been run on this system.</div>
                                @else
                                    <form method="POST" action="{{ route('bonus-requests.ways.save') }}" id="waysForm">
                                        @csrf
                                        {{-- Pressing Enter in a box saves the list, never deletes a way --}}
                                        <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Save</button>
                                        <fieldset {{ $canManage ? '' : 'disabled' }}>
                                            <div class="table-responsive">
                                                <table class="table table-sm align-middle" id="waysTable">
                                                    <thead><tr><th style="width:70px" class="text-center" title="The place in the list">Order</th><th style="min-width:210px">Name</th><th style="min-width:170px">How the amount is worked out</th><th style="min-width:170px">Figure</th><th style="min-width:180px">Hint on the form</th><th class="text-center">In use</th><th></th></tr></thead>
                                                    <tbody>
                                                    @foreach($ways as $way)
                                                        <tr data-way="{{ $way->key }}">
                                                            <td class="text-center fw-semibold">{{ min(9, (int) $way->sort_order) }}</td>
                                                            <td><input type="text" class="form-control form-control-sm" name="ways[{{ $way->id }}][label]" value="{{ old('ways.' . $way->id . '.label', $way->label) }}" maxlength="80" required></td>
                                                            <td class="small">{{ BonusWay::METHOD_TEXT[$way->method] ?? $way->method }}@if($way->is_builtin) <span class="badge bg-light text-dark border">Built in</span>@endif</td>
                                                            <td>
                                                                @if($way->needsValue() && !$way->is_builtin)
                                                                    <div class="input-group input-group-sm">
                                                                        <input type="number" step="0.01" min="0.01" class="form-control" name="ways[{{ $way->id }}][value]" value="{{ old('ways.' . $way->id . '.value', $way->value !== null ? rtrim(rtrim(number_format((float) $way->value, 2, '.', ''), '0'), '.') : '') }}" required>
                                                                        <span class="input-group-text">{{ BonusWay::VALUE_UNIT[$way->method] }}</span>
                                                                    </div>
                                                                @else
                                                                    <span class="text-muted small">&ndash;</span>
                                                                @endif
                                                            </td>
                                                            <td><input type="text" class="form-control form-control-sm" name="ways[{{ $way->id }}][help]" value="{{ old('ways.' . $way->id . '.help', $way->help) }}" maxlength="255" placeholder="Optional"></td>
                                                            <td class="text-center">
                                                                <input type="hidden" name="ways[{{ $way->id }}][active]" value="0">
                                                                <input class="form-check-input" type="checkbox" name="ways[{{ $way->id }}][active]" value="1" {{ old('ways.' . $way->id . '.active', $way->active ? 1 : 0) ? 'checked' : '' }} title="Shown on the bonus form">
                                                            </td>
                                                            <td class="text-end">
                                                                @unless($way->is_builtin)
                                                                    <button type="submit" class="btn btn-outline-danger btn-sm" formaction="{{ route('bonus-requests.ways.delete', $way->id) }}" formnovalidate onclick="return confirm('Delete this way?');">Delete</button>
                                                                @endunless
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                            <small class="text-muted d-block mb-2">The order is the place of the way on the bonus form: the ones you add follow the ones before them. A way that was used for a request can be hidden but not deleted. Hiding a way does not change the requests already made with it.</small>
                                            @if($canManage)<button type="submit" class="btn btn-primary btn-sm" id="saveWaysButton">Save the ways</button>@endif
                                        </fieldset>
                                    </form>

                                    @if($canManage)
                                        <h6 class="mt-4">Add a way</h6>
                                        <form method="POST" action="{{ route('bonus-requests.ways.store') }}" id="addWayForm" class="row g-2 align-items-end" style="max-width:860px;">
                                            @csrf
                                            <div class="col-md-4">
                                                <label class="form-label small mb-0" for="newWayLabel">Name</label>
                                                <input type="text" class="form-control form-control-sm" name="label" id="newWayLabel" maxlength="80" placeholder="For example: Christmas bonus" required>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label small mb-0" for="newWayMethod">How the amount is worked out</label>
                                                <select class="form-select form-select-sm" name="method" id="newWayMethod">
                                                    @foreach($wayMethods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                                                </select>
                                            </div>
                                            <div class="col-md-4" id="newWayValueBox">
                                                <label class="form-label small mb-0" for="newWayValue" id="newWayValueLabel">Amount (KES)</label>
                                                <input type="number" step="0.01" min="0.01" class="form-control form-control-sm" name="value" id="newWayValue">
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label small mb-0" for="newWayHelp">Hint on the form (optional)</label>
                                                <input type="text" class="form-control form-control-sm" name="help" id="newWayHelp" maxlength="255" placeholder="Shown under the choices when this way is picked, so whoever asks knows when to use it">
                                            </div>
                                            <div class="col-12"><button type="submit" class="btn btn-outline-primary btn-sm">Add this way</button></div>
                                        </form>
                                        <script>
                                        (function () {
                                            var method = document.getElementById("newWayMethod");
                                            var box = document.getElementById("newWayValueBox");
                                            var label = document.getElementById("newWayValueLabel");
                                            var value = document.getElementById("newWayValue");
                                            var labels = { set_amount: "Amount (KES)", set_percent: "Share of basic pay (%)", set_days: "Days of basic pay" };
                                            function sync() {
                                                var needs = Object.prototype.hasOwnProperty.call(labels, method.value);
                                                box.style.display = needs ? "" : "none";
                                                value.required = needs;
                                                value.disabled = !needs;
                                                if (needs) { label.textContent = labels[method.value]; }
                                            }
                                            method.addEventListener("change", sync);
                                            sync();
                                        })();
                                        </script>
                                    @endif
                                @endif
                            </div>
                            <hr>

                            <form method="POST" action="{{ route('bonus-requests.settings') }}" id="settingsForm" style="max-width:560px;">
                                @csrf
                                <fieldset {{ $canManage ? '' : 'disabled' }}>
                                    <h6>What each performance level earns</h6>
                                    <p class="text-muted small">Used when a bonus is based on a finalised performance review. The share is a percent of the staff member's basic pay for the month. Leave a level blank for no bonus at that level.</p>
                                    @foreach($levels as $key => $level)
                                        <div class="row g-2 align-items-center mb-2">
                                            <div class="col-7"><label class="form-label mb-0" for="level_{{ $key }}">{{ $level['label'] }}@if($key !== 'poor') <span class="text-muted small">(score {{ rtrim(rtrim(number_format($level['min'], 2, '.', ''), '0'), '.') }} and above)</span>@endif</label></div>
                                            <div class="col-5">
                                                <div class="input-group input-group-sm">
                                                    <input type="number" step="0.01" min="0.01" max="500" class="form-control" name="level_percent[{{ $key }}]" id="level_{{ $key }}" value="{{ old('level_percent.' . $key, $settings['levels'][$key]) }}" placeholder="None">
                                                    <span class="input-group-text">% of basic</span>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach

                                    <label class="form-label mt-3" for="max_percent">One bonus may be at most this percent of basic pay</label>
                                    <input type="number" step="0.01" min="0.01" max="500" class="form-control" name="max_percent" id="max_percent" value="{{ old('max_percent', $settings['max_percent']) }}" placeholder="Blank means no limit">
                                    <small class="text-muted">Applies to every bonus whichever way its amount is set.</small>

                                    @if($canManage)<div><button type="submit" class="btn btn-primary mt-3">Save settings</button></div>@endif
                                </fieldset>
                                @unless($canManage)<small class="text-muted d-block mt-2">You can see these settings but not change them.</small>@endunless
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('modals')
@if($canCreate)
<div class="modal fade" id="bonusModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg"><div class="modal-content">
        <form method="POST" action="{{ route('bonus-requests.store') }}" id="bonusForm">
            @csrf
            <div class="modal-header"><h5 class="modal-title">Ask for a bonus</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                {{-- A request the system refused comes back here with its reason, so nothing has to be typed again --}}
                @if(old('staff_id') && $errors->any())
                    <div class="alert alert-danger py-2" id="bonusErrors">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>
                @endif
                @if($earnings->isEmpty())
                    <div class="alert alert-warning py-2" id="noEarnings">There is no one-time earning to pay a bonus as. Add one under Payroll Elements (type Earning, recurrence One-time), then come back.</div>
                @endif
                @if($periods->isEmpty())
                    <div class="alert alert-warning py-2" id="noPeriods">No payroll month is open. A bonus is paid with a month's salary, so the month has to be open and not yet processed.</div>
                @endif

                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label" for="staff_id">Staff member <span class="text-danger">*</span></label>
                        <select class="form-select" name="staff_id" id="staff_id" required>
                            <option value="">Search by name or staff number...</option>
                            @foreach($staffList as $person)<option value="{{ $person->id }}" {{ (string) old('staff_id') === (string) $person->id ? 'selected' : '' }}>{{ $person->full_names }}{{ $person->staff_number ? ' (' . $person->staff_number . ')' : '' }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="period_id">Paid with the pay of <span class="text-danger">*</span></label>
                        <select class="form-select" name="period_id" id="period_id" required>
                            @foreach($periods as $period)<option value="{{ $period->id }}" {{ (string) old('period_id') === (string) $period->id ? 'selected' : '' }}>{{ $period->start_date?->format('F Y') }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="element_id">Paid as <span class="text-danger">*</span></label>
                        <select class="form-select" name="element_id" id="element_id" required>
                            @foreach($earnings as $element)<option value="{{ $element->id }}" {{ (string) old('element_id') === (string) $element->id ? 'selected' : '' }}>{{ $element->element_name }}</option>@endforeach
                        </select>
                    </div>
                </div>

                <label class="form-label mt-3 d-block">How is the amount set? <span class="text-danger">*</span></label>
                @php $oldBasis = old('basis', $formWays->first()?->key); @endphp
                @if($formWays->isEmpty())
                    <div class="alert alert-warning py-2" id="noWays">No way of setting the amount is in use. Turn one on under Settings, Ways to set the amount.</div>
                @endif
                <div class="d-flex flex-wrap gap-3" id="basisChoices">
                    @foreach($formWays as $way)
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="basis" id="basis_{{ $way->key }}" value="{{ $way->key }}" data-method="{{ $way->method }}"
                                   data-hint="{{ trim(($way->valueText() && $way->needsValue() ? ucfirst($way->valueText()) . '. ' : '') . ($way->help ?? '')) }}" {{ $oldBasis === $way->key ? 'checked' : '' }}>
                            <label class="form-check-label" for="basis_{{ $way->key }}">{{ $way->label }}</label>
                        </div>
                    @endforeach
                </div>
                <div class="small text-muted mt-1" id="wayHint"></div>

                <div class="mt-3" id="fixedBox">
                    <label class="form-label" for="amount">Amount (KES)</label>
                    <input type="number" step="0.01" min="0.01" class="form-control" name="amount" id="amount" value="{{ old('amount') }}">
                </div>
                <div class="mt-3" id="percentBox" style="display:none;">
                    <label class="form-label" for="percent">Share of basic pay (%)</label>
                    <input type="number" step="0.01" min="0.01" max="500" class="form-control" name="percent" id="percent" value="{{ old('percent') }}">
                </div>
                <div class="mt-3" id="reviewBox" style="display:none;">
                    <label class="form-label" for="review_id">Performance review</label>
                    <select class="form-select" name="review_id" id="review_id" data-old="{{ old('review_id') }}">
                        <option value="">Choose a staff member first</option>
                    </select>
                    <small class="text-muted">The share comes from the Settings tab, by the level the review ended on. Only finalised reviews can be used, and each one once.</small>
                </div>

                <div class="mt-3" id="gratuityBox" style="display:none;">
                    <label class="form-label" for="contract_id">Contract</label>
                    <select class="form-select" name="contract_id" id="contract_id" data-old="{{ old('contract_id') }}">
                        <option value="">Choose a staff member first</option>
                    </select>
                    <small class="text-muted">The amount is what the contract has earned so far, less what has already been asked for or paid. The terms are set on the contract.</small>
                </div>

                <div class="border rounded p-2 mt-3 small" id="bonusPreview" aria-live="polite" style="min-height:2.2rem; background:#f8f9fa;"></div>

                <label class="form-label mt-3" for="reason">What is the bonus for? <span class="text-danger">*</span></label>
                <textarea class="form-control" name="reason" id="reason" rows="2" minlength="5" maxlength="2000" required>{{ old('reason') }}</textarea>
            </div>
            <div class="modal-footer justify-content-between"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="bonusSubmit">Send for approval</button></div>
        </form>
    </div></div>
</div>
@endif
@endsection

@section('scripts')
@if($canCreate)
<script>
// This runs once the page is ready, because the dialog is printed after the scripts.
jQuery(function () {
    var $modal = jQuery("#bonusModal");
    var form = document.getElementById("bonusForm");
    if (!$modal.length || !form) { return; }
    if (jQuery.fn.select2) {
        jQuery("#staff_id").select2({ width: "100%", placeholder: "Search by name or staff number", dropdownParent: $modal });
    }

    var checkUrl = "{{ route('bonus-requests.check') }}";
    var box = document.getElementById("bonusPreview");
    var reviewSelect = document.getElementById("review_id");
    var contractSelect = document.getElementById("contract_id");
    var timer = null;
    var latest = 0;

    function money(value) {
        return Number(value).toLocaleString("en-KE", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    function basis() {
        var checked = form.querySelector("input[name=basis]:checked");
        return checked ? checked.value : "fixed";
    }
    // What the chosen way needs typed in: the ways HR adds have their figure set already and ask for nothing
    function method() {
        var checked = form.querySelector("input[name=basis]:checked");
        return checked ? checked.getAttribute("data-method") : "";
    }
    function showFields() {
        var chosen = method();
        var checked = form.querySelector("input[name=basis]:checked");
        document.getElementById("fixedBox").style.display = chosen === "typed_amount" ? "" : "none";
        document.getElementById("percentBox").style.display = chosen === "typed_percent" ? "" : "none";
        document.getElementById("reviewBox").style.display = chosen === "review" ? "" : "none";
        document.getElementById("gratuityBox").style.display = chosen === "gratuity" ? "" : "none";
        document.getElementById("wayHint").textContent = checked ? (checked.getAttribute("data-hint") || "") : "";
    }
    function line(text, className) {
        var div = document.createElement("div");
        if (className) { div.className = className; }
        div.textContent = text;
        return div;
    }
    function fillReviews(reviews) {
        var keep = reviewSelect.value || reviewSelect.getAttribute("data-old") || "";
        reviewSelect.innerHTML = "";
        var first = document.createElement("option");
        first.value = "";
        first.textContent = form.elements.staff_id.value ? (reviews.length ? "Choose a review" : "This staff member has no finalised review") : "Choose a staff member first";
        reviewSelect.appendChild(first);
        reviews.forEach(function (row) {
            var option = document.createElement("option");
            option.value = row.id;
            option.textContent = row.label + (row.usable ? " - " + money(row.percent) + "% of basic" : " - not usable: " + row.why);
            option.disabled = !row.usable;
            if (String(row.id) === String(keep) && row.usable) { option.selected = true; }
            reviewSelect.appendChild(option);
        });
    }
    function fillContracts(contracts) {
        var keep = contractSelect.value || contractSelect.getAttribute("data-old") || "";
        var usable = contracts.filter(function (row) { return row.usable; });
        contractSelect.innerHTML = "";
        var first = document.createElement("option");
        first.value = "";
        first.textContent = form.elements.staff_id.value ? (contracts.length ? "Choose a contract" : "This staff member has no gratuity/service pay on a contract") : "Choose a staff member first";
        contractSelect.appendChild(first);
        contracts.forEach(function (row) {
            var option = document.createElement("option");
            option.value = row.id;
            option.textContent = row.label + (row.usable ? " - KES " + money(row.owed) + " owed" : " - nothing owed");
            option.disabled = !row.usable;
            if (String(row.id) === String(keep) && row.usable) { option.selected = true; }
            contractSelect.appendChild(option);
        });
        // One contract to choose from: it is the one
        if (usable.length === 1 && !contractSelect.value) { contractSelect.value = String(usable[0].id); }
    }
    function show(data) {
        box.innerHTML = "";
        if (data.basic !== null && data.basic !== undefined) { box.appendChild(line("Basic pay: KES " + money(data.basic))); }
        if (data.amount !== null && data.amount !== undefined) {
            var strong = line("The bonus would be KES " + money(data.amount));
            strong.className = "fw-semibold";
            box.appendChild(strong);
        }
        if (data.note) { box.appendChild(line(data.note, "text-muted")); }
        (data.problems || []).forEach(function (problem) { box.appendChild(line(problem, "text-danger")); });
        fillReviews(data.reviews || []);
        fillContracts(data.contracts || []);
    }
    function ask() {
        if (!form.elements.staff_id.value) { box.innerHTML = ""; fillReviews([]); fillContracts([]); return; }
        var params = new URLSearchParams({
            staff: form.elements.staff_id.value, period: form.elements.period_id.value, element_id: form.elements.element_id.value,
            basis: basis(), amount: form.elements.amount.value, percent: form.elements.percent.value, review_id: reviewSelect.value, contract_id: contractSelect.value
        });
        var ticket = ++latest;
        fetch(checkUrl + "?" + params.toString(), { headers: { "Accept": "application/json", "X-Requested-With": "XMLHttpRequest" }, credentials: "same-origin" })
            .then(function (response) { return response.json(); })
            .then(function (data) { if (ticket === latest) { show(data); } })
            .catch(function () { box.innerHTML = ""; });
    }
    function soon() {
        showFields();
        clearTimeout(timer);
        timer = setTimeout(ask, 250);
    }

    jQuery(form).on("change input", "select, input", soon);
    showFields();
    if (form.elements.staff_id.value) { ask(); }
    @if(old('staff_id') && $errors->any())
    // The last request was refused: open the dialog again, with what was typed and the reason
    $modal.modal("show");
    @endif
});
</script>
@endif
@endsection
