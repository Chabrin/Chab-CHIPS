@php
    $additional = collect(old('billing', $d['billing'] ?? []))->reject(fn ($row) => ($row['code'] ?? '') === '0024')->values();
    $chargeItems = $billing['items']->reject(fn ($item) => $item->billing_code === '0024');
    $monthly = $billing['cycles']->search(fn ($name) => strtolower(trim($name)) === 'monthly');
@endphp
<fieldset class="col-12">
    <legend class="float-none d-flex align-items-center gap-2 mb-3"><span class="uc-num">{{ $section }}</span>Replacement lease charges</legend>
    <div class="border rounded p-3">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <strong>Monthly rent <span id="uc-new-rent" aria-live="polite">Select a vacant unit</span></strong>
            <button type="button" class="btn btn-sm btn-outline-primary" id="uc-add-charge">Add charge</button>
        </div>
        <small class="text-muted">Rent follows the destination unit. Leave service charge out to use the property agreement. Adding a charge records it on the lease and does not issue an invoice.</small>
        <div id="uc-charges"></div>
    </div>
</fieldset>
<template id="uc-charge-line">
    <div class="row g-2 align-items-end mt-1">
        <label class="col-md-4">Item
            <select required class="form-select" data-field="item">
                <option value="">Select charge</option>
                @foreach($chargeItems as $item)
                <option value="{{ $item->id }}" data-cycle="{{ $item->default_cycle_id }}" data-code="{{ $item->billing_code }}">{{ $item->item_name }}</option>
                @endforeach
            </select>
        </label>
        <label class="col-md-3">Amount (KES)
            <input class="form-control" data-field="amount" type="number" step="0.01" min="0.01" required>
        </label>
        <label class="col-md-3">Billing cycle
            <select class="form-select" data-field="cycle" required>
                <option value="">Select cycle</option>
                @foreach($billing['cycles'] as $id=>$name)
                <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <div class="col-md-2"><button type="button" class="btn btn-outline-danger btn-sm">Remove</button></div>
    </div>
</template>
<script>
(() => {
    const container = document.getElementById('uc-charges');
    let index = 0;
    function add(saved = {}) {
        const row = document.getElementById('uc-charge-line').content.firstElementChild.cloneNode(true);
        for (const input of row.querySelectorAll('[data-field]')) {
            input.name = 'billing[' + index + '][' + input.dataset.field + ']';
            input.value = saved[input.dataset.field] ?? '';
        }
        index++;
        const [item,cycle] = row.querySelectorAll('select');
        function setCycle(reset) {
            const selected = item.selectedOptions[0]?.dataset;
            const service = selected?.code === '2001';
            for (const option of cycle.options) option.disabled = service && option.value !== String(@json($monthly));
            if (service || reset) cycle.value = service ? String(@json($monthly)) : selected?.cycle || '';
        }
        item.onchange = () => setCycle(true);
        row.querySelector('button').onclick = () => row.remove();
        container.append(row);
        setCycle(false);
    }
    for (const saved of @json($additional)) add(saved);
    document.getElementById('uc-add-charge').onclick = () => add();
})();
</script>
