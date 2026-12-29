{{-- The contract's gratuity terms, as a block of the contract form: whether it earns one, how it is worked out and the rate. The rate starts at the
     company default (changed on the Gratuity/service pay tab of Bonus Requests) and can be changed here for this contract alone. $contract: the contract being
     edited (null when adding). Left out on a database that has not been given the gratuity columns yet. --}}
@php
    $gratuityService = app(\App\Services\Gratuity\Gratuity::class);
    $contract = $contract ?? null;
@endphp
@if ($gratuityService->ready())
    @php
        $gratuityDefaults = $gratuityService->defaults();
        $gratuityOn = (bool) old('gratuity_enabled', $contract?->gratuity_enabled);
        $gratuityBasis = old('gratuity_basis', $contract?->gratuity_basis ?: $gratuityDefaults['basis']);
        $gratuityRate = old('gratuity_rate', $contract?->gratuity_rate ?? $gratuityDefaults['rate']);
        // 12.00 is shown as 12 and 15.50 as 15.5 (what was typed is left alone after a refused save)
        if (is_numeric($gratuityRate)) {
            $gratuityRate = rtrim(rtrim(number_format((float) $gratuityRate, 2, '.', ''), '0'), '.');
        }
        $gratuityNow = $contract && $contract->exists ? $gratuityService->position($contract) : null;
    @endphp
    <div class="mb-3 col-12" id="gratuityBlock">
        <input type="hidden" name="gratuity_enabled" value="0">
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="gratuity_enabled" id="gratuity_enabled" value="1" {{ $gratuityOn ? 'checked' : '' }}>
            <label class="form-check-label" for="gratuity_enabled">This contract earns gratuity/service pay</label>
        </div>
        <div class="row mt-2" id="gratuityFields" style="{{ $gratuityOn ? '' : 'display:none;' }}">
            <div class="col-md-8 mb-2">
                <label for="gratuity_basis" class="form-label">How it is worked out</label>
                <select class="form-select @error('gratuity_basis') is-invalid @enderror" name="gratuity_basis" id="gratuity_basis">
                    @foreach (\App\Services\Gratuity\Gratuity::BASES as $key => $label)
                        <option value="{{ $key }}" {{ $gratuityBasis === $key ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
                @error('gratuity_basis')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4 mb-2">
                <label for="gratuity_rate" class="form-label">Rate <span class="text-muted small" id="gratuityRateUnit">{{ $gratuityBasis === 'days' ? '(days for each year)' : '(% of basic pay)' }}</span></label>
                <input type="number" class="form-control @error('gratuity_rate') is-invalid @enderror" name="gratuity_rate" id="gratuity_rate" min="0.01" max="100" step="0.01" value="{{ $gratuityRate }}">
                @error('gratuity_rate')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <small class="text-muted">It is earned as the contract runs and paid at the end of the contract (a bonus request) or in the final dues when the person leaves. The rate can be different on each contract.</small>
                @if ($gratuityNow)
                    <div class="alert alert-info py-2 small mt-2 mb-0" id="gratuityNow">Earned so far: <strong>KES {{ number_format($gratuityNow['earned']['amount'], 2) }}</strong>@if ($gratuityNow['requested'] > 0), of which KES {{ number_format($gratuityNow['requested'], 2) }} has been asked for or paid. Still owed: <strong>KES {{ number_format($gratuityNow['owed'], 2) }}</strong>@endif. <span class="text-muted">{{ $gratuityNow['earned']['text'] }}</span></div>
                @endif
            </div>
        </div>
    </div>
    <script>
    (function () {
        var box = document.getElementById("gratuity_enabled");
        var fields = document.getElementById("gratuityFields");
        var basis = document.getElementById("gratuity_basis");
        var unit = document.getElementById("gratuityRateUnit");
        if (!box || !fields || !basis || !unit) { return; }
        function sync() {
            fields.style.display = box.checked ? "" : "none";
            unit.textContent = basis.value === "days" ? "(days for each year)" : "(% of basic pay)";
        }
        box.addEventListener("change", sync);
        basis.addEventListener("change", sync);
        sync();
    })();
    </script>
@endif
