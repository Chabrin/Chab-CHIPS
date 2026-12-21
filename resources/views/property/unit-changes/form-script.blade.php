<script>
(() => {
    const el = id => document.getElementById('uc-' + id);
    const form = document.getElementById('change-form'), units = el('units');
    const kind = @json($kind), selected = @json($selectedUnits), dest = @json($destinationId);
    const types = @json(\App\Models\UnitChange::TYPES);
    const money = x => Number(x || 0).toLocaleString('en-KE',{minimumFractionDigits:2,maximumFractionDigits:2});
    const unitName = u => u.unit_code || u.unit_name;
    const classification = u => types[u.unit_type_id] || types[1];
    const node = (tag,text,cls='') => {
        const item = document.createElement(tag);
        item.textContent = text;
        item.className = cls;
        return item;
    };
    function facts(items) {
        const list = node('dl','','uc-facts uc-box');
        for (const [label, value] of items) {
            const field = node('div','');
            field.append(node('dt',label),node('dd',value));
            list.append(field);
        }
        el('preview').append(list);
    }
    function rents(records) {
        const input = el('value'), mode = el('mode').value;
        el('value-label').textContent = {exact:'New rent (KES)',flat:'Change (KES)',percent:'Change (%)'}[mode];
        el('reduction').hidden = mode==='exact';
        input.min = mode==='exact' ? '0.01' : '-999999999';
        input.setCustomValidity('');
        if (!records.length) {
            el('preview').append(node('div','Select units to see current and proposed rent.','uc-box'));
            return;
        }
        const table = node('table','','table'), header = table.createTHead().insertRow(), body = table.createTBody();
        for (const label of ['Unit / tenant','Current (KES)','New (KES)','Change (KES)']) header.append(node('th',label));
        let total = 0;
        for (const u of records) {
            const amount = Number(input.value), rent = Number(u.rent_amount);
            const raw = mode==='exact' ? amount : mode==='flat' ? rent+amount : rent*(1+amount/100);
            const next = Math.round((raw + Number.EPSILON * Math.abs(raw))*100)/100;
            const row = body.insertRow();
            row.insertCell().textContent = [unitName(u), u.names].filter(Boolean).join(' · ');
            row.insertCell().textContent = money(rent);
            row.insertCell().textContent = input.value ? money(next) : '—';
            const diff = next-rent;
            total += diff;
            const delta = row.insertCell();
            delta.textContent = input.value ? (diff>0?'+':'') + money(diff) : '—';
            if (input.value && (next<=0 || next===rent || next>999999999.99)) {
                input.setCustomValidity('Each new rent must be positive, different from the current rent and within the rent limit.');
                delta.className = 'text-danger';
                delta.textContent = next===rent ? 'Unchanged' : 'Invalid rent';
            }
        }
        el('preview').append(table);
        el('summary').append(node('strong',records.length + (records.length===1 ? ' unit' : ' units') + ' selected'));
        if (input.value) el('summary').append(node('p',input.validationMessage || 'Monthly change · KES '+(total>0?'+':'')+money(total)));
    }
    function preview() {
        const records = Array.from(units.selectedOptions,o=>o.record).filter(Boolean);
        const u = records[0], summary = el('summary');
        summary.textContent = u ? '' : 'Select a unit to review your request.';
        el('preview')?.replaceChildren();
        if (kind==='rent') {
            rents(records);
            if (units.multiple && units.options.length) {
                const all = document.getElementById('select-units');
                all.textContent = records.length===units.options.length ? 'Clear selection' : 'Select all active units';
                units.setCustomValidity(records.length>200 ? 'Choose up to 200 units per submission.' : '');
            }
        }
        if (u && kind!=='rent') summary.append(node('strong',[unitName(u),u.names].filter(Boolean).join(' · ')));
        if (kind==='movement') {
            const to = el('destination').selectedOptions[0]?.record;
            el('new-rent').textContent = to ? 'KES '+money(to.rent_amount) : 'Select a vacant unit';
            el('end').min = el('effective').value;
            el('end').setCustomValidity(el('end').value && el('end').value<=el('effective').value ? 'The lease must end after the move date.' : '');
            if (u) {
                facts([['Tenant',u.names],['Monthly rent','KES '+money(u.rent_amount)],['Arrears','KES '+money(u.arrears)],['Deposit held','KES '+money(u.deposit)]]);
                summary.append(node('p',to ? 'To '+el('to').selectedOptions[0].text.split(' · ')[0]+' · '+unitName(to)+' · KES '+money(to.rent_amount) : 'Choose the destination property and unit.'));
            }
        }
        if (kind==='status') {
            const type = el('type').value, occupied = type==='2' || type==='3';
            el('occupant').disabled = !occupied;
            el('occupant').required = occupied;
            el('type').setCustomValidity(u && classification(u)===types[type] ? 'Select a different use for this unit.' : '');
            el('impact').textContent = !type ? 'Select how the unit will be used to see the billing effect.' : occupied
                ? types[type].toUpperCase()+' · No monthly invoices. The landlord return shows KES 0.00.'
                : 'Available for rental. Billing starts with an active tenancy.';
            if (u) {
                facts([['Current use',classification(u)],['Unit',unitName(u)]]);
                summary.append(node('p',classification(u)+' → '+(types[type] || 'Select unit use')));
            }
        }
        if (kind==='claim') {
            el('correct').textContent = u ? el('property').selectedOptions[0].text.split(' · ')[0]+' · '+unitName(u) : 'Select a unit';
            el('correct-name').textContent = u?.names || '';
            if (u) summary.append(node('p',(el('reference').value || 'Payment')+' · KES '+money(el('amount').value)));
        }
        if (u && el('effective')?.value) summary.append(node('p','Effective '+new Date(el('effective').value+'T00:00:00').toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'})));
    }
    function refresh(target) {
        if (window.jQuery) jQuery(target).trigger('change.select2');
        preview();
    }
    async function load(source,target,to,restore=false) {
        const property = source.value, info = el(to?'destination-info':'unit-info');
        const all = document.getElementById('select-units');
        if (all) all.hidden = true;
        target.replaceChildren();
        target.setCustomValidity('');
        if (!target.multiple) target.add(new Option(property?'Select unit':'Choose a property first',''));
        info.textContent = property ? 'Loading units…' : '';
        refresh(target);
        if (!property) return;
        try {
            const url = @json(route('unit-changes.units',0)).replace(/0$/,property);
            const res = await fetch(url+'?destination='+(to?1:0),{headers:{Accept:'application/json'}});
            if (!res.ok) throw Error();
            const list = await res.json();
            if (source.value!==property) return;
            let count = 0;
            for (const u of list) {
                if (to ? u.rent_amount<=0 : kind==='status' ? u.lease_id : (!u.lease_id || classification(u)!==types[1])) continue;
                const label = [unitName(u),u.names,kind==='status'?classification(u):'KES '+money(u.rent_amount)].filter(Boolean).join(' · ');
                const opt = new Option(label,u.id);
                opt.record = u;
                target.add(opt);
                opt.selected = restore && (to ? dest==u.id : selected.some(id=>id==u.id));
                count++;
            }
            if (all) all.hidden = !count;
            info.textContent = count ? (target.multiple ? count+' active · Select up to 200' : '') :
                (to ? 'No vacant rentals with rent set. Choose another property.' : kind==='status' ? 'No units without an active lease.' : 'No active rental units at this property.');
        } catch {
            if (source.value!==property) return;
            const retry = node('button','Retry','uc-link');
            retry.type = 'button';
            retry.onclick = () => load(source,target,to,restore);
            info.textContent = 'Unable to load units. ';
            info.append(retry);
        }
        refresh(target);
    }
    function bind(from,to,destination) {
        const source=el(from),target=el(to);
        if (!source) return;
        source.onchange=()=>load(source,target,destination);
        load(source,target,destination,true);
    }
    bind('property','units',false);
    bind('to','destination',true);
    form.addEventListener('input',event=>{
        if (['units[]','value','mode','destination_id','type','effective_on','end','reference','amount'].includes(event.target.name)) preview();
    });
    // Select2 hides the original required field. Show validation beside its visible control.
    for (const field of form.querySelectorAll('select[data-search]')) {
        const warning = node('small','','text-danger d-block');
        warning.setAttribute('role','alert');
        field.parentElement.append(warning);
        field.addEventListener('invalid',event=>{
            if (!field.classList.contains('select2-hidden-accessible')) return;
            event.preventDefault();
            warning.textContent = field.validationMessage;
            if (field===form.querySelector(':invalid')) field.nextElementSibling.querySelector('.select2-selection')?.focus();
        });
        field.addEventListener('input',()=>{warning.textContent='';});
    }
    const testing = el('notes');
    if (testing) {
        form.querySelector('button[value="direct"]').addEventListener('click',()=>{testing.required=true;});
        form.querySelector('button[value="submit"]').addEventListener('click',()=>{testing.required=false;});
    }
    document.getElementById('select-units')?.addEventListener('click',()=>{
        const select = units.selectedOptions.length!==units.options.length;
        for (const o of units.options) o.selected=select;
        refresh(units);
    });
    if (kind==='claim') {
        const fields = ['reference','paid_on','amount','wrong_code'].map(el);
        let timer, version = 0;
        function lookup() {
            const current = ++version, message = el('match');
            clearTimeout(timer);
            el('original').textContent = 'Awaiting payment match';
            el('original-name').textContent = '';
            message.textContent = 'Enter all four details to find the payment automatically.';
            if (!fields.every(field=>field.value.trim() && field.validity.valid)) return;
            message.textContent = 'Checking payment…';
            timer = setTimeout(async()=>{
                const data = new FormData();
                data.append('_token',form.elements._token.value);
                for (const field of fields) data.append(field.name,field.value);
                try {
                    const res = await fetch(@json(route('unit-changes.payment-preview')),{method:'POST',body:data,headers:{Accept:'application/json'}});
                    const match = await res.json();
                    if (current!==version) return;
                    if (!res.ok) {
                        message.textContent = res.status===422 ? match.message : 'Payment lookup unavailable. Check your access or retry shortly.';
                        return;
                    }
                    message.textContent = 'Payment found · KES '+money(match.amount)+'. Check both accounts before submitting.';
                    el('original').textContent = [match.property,match.code].filter(Boolean).join(' · ');
                    el('original-name').textContent = match.tenant || 'Account details unavailable';
                } catch { if (current===version) message.textContent = 'Unable to check payment. Check the connection and re-enter the reference.'; }
            },550);
        }
        fields.forEach(field=>field.addEventListener('input',lookup));
        lookup();
    }
})();
</script>