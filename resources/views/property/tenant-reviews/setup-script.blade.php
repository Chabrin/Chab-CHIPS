<script>
(() => {
    const reviewers = @json($unitReviewers ?? []);
    const open = key => {
        const dialog = document.getElementById('as-'+key);
        if (!dialog) return;
        dialog.showModal();
        dialog.querySelector('.as-body').scrollTop=0;
    };
    document.querySelectorAll('.approval-setup [data-open]').forEach(button=>button.onclick=()=>open(button.dataset.open));
    for (const dialog of document.querySelectorAll('.as-dialog')) {
        const form=dialog.querySelector('form'), list=form.querySelector('[data-steps]');
        const original=list.cloneNode(true);
        const add=form.querySelector('[data-op="add"]');
        const maximum=Number(form.dataset.max);
        function people(row,initial=false) {
            const [role,user]=row.querySelectorAll('select');
            if(!user) return;
            const zone=dialog.id==='as-exit' && role.selectedOptions[0]?.text.replace(/[^a-z]/gi,'').toLowerCase()==='zonemanager';
            const chosen=initial ? user.dataset.user : '';
            user.replaceChildren(new Option(zone?'Assigned Zone Manager':'Eligible staff in this role',''));
            user.disabled=zone;
            if(!zone) {
                for(const person of reviewers) if(person.role_id==role.value)
                    user.add(new Option(person.name,person.id,false,person.id==chosen));
                if(chosen && !user.value) user.add(new Option('Unavailable reviewer - replace',chosen,false,true));
            }
            row.querySelector('[role=status]').hidden=zone || !role.value || user.options.length>1;
        }
        function refresh() {
            if(!add) return;
            add.disabled=list.children.length>=maximum;
            form.querySelectorAll('.as-step>b').forEach((n,i)=>n.textContent=i+1);
            Array.from(list.children).forEach((row,i)=>{
                row.querySelectorAll('select').forEach(s=>s.name='steps['+i+']['+s.dataset.field+']');
                row.querySelector('[data-op=up]').disabled=!row.previousElementSibling;
                row.querySelector('[data-op=down]').disabled=!row.nextElementSibling;
                row.querySelector('[data-op=remove]').disabled=list.children.length===1;
            });
        }
        function init() {
            for(const row of list.children) people(row,true);
            refresh();
        }
        dialog.addEventListener('close',()=>{
            form.reset();
            list.replaceChildren(...original.cloneNode(true).children);
            init();
        });
        form.onchange=e=>{if(e.target.dataset.field==='role_id') people(e.target.closest('.as-step'))};
        dialog.onclick=e=>{
            const btn=e.target.closest('button');
            if(!btn) return;
            if(btn.hasAttribute('data-close')) return dialog.close();
            const row=btn.closest('.as-step');
            switch(btn.dataset.op) {
                case 'add':
                    if(list.children.length>=maximum) return;
                    const item=original.firstElementChild.cloneNode(true);
                    item.querySelector('select').value='';
                    people(item);
                    list.append(item);
                    item.querySelector('select').focus();
                    break;
                case 'up': row.previousElementSibling.before(row);break;
                case 'down': row.nextElementSibling.after(row);break;
                case 'remove': if(list.children.length>1) row.remove();break;
                default: return;
            }
            refresh();
        };
        init();
    }
    @if($errors->any() && $editing) open(@json($editing)); @endif
})();
</script>
