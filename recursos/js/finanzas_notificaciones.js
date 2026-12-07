(() => {
    const container=document.getElementById('financeNotifContainer');
    if (!container) return;
    const button=document.getElementById('financeNotifBtn'), badge=document.getElementById('financeNotifBadge'), list=document.getElementById('financeNotifList');
    const categories=[...container.querySelectorAll('[data-category]')];
    let category=categories[0]?.dataset.category || 'gastos';
    const endpoint=()=>`${window.APP_URL}/modulos/finanzas/${category==='gastos'?'notificaciones_gastos.php':'notificaciones_fuentes.php'}`;
    const urlFor=(source,params={})=>`${window.APP_URL}/modulos/finanzas/${source==='gastos'?'notificaciones_gastos.php':'notificaciones_fuentes.php'}?${new URLSearchParams({...params,...(source==='gastos'?{}:{category:source})})}`;
    const paintCategories=()=>categories.forEach(item=>{const active=item.dataset.category===category;item.classList.toggle('btn-primary',active);item.classList.toggle('btn-outline-primary',!active);item.setAttribute('aria-pressed',String(active));});
    paintCategories();
    const form=document.getElementById('financeNotifSearch'), query=document.getElementById('financeNotifQuery');
    const previous=document.getElementById('financeNotifPrevious'), next=document.getElementById('financeNotifNext'), page=document.getElementById('financeNotifPage');
    const pagination=document.getElementById('financeNotifPagination');
    let latest=0, search='', cursors=[0], nextCursor=null, sequence=0, controller=null, statusLoading=false;
    const formatDate=value=>{const [date,time]=(value || '').split(' '); return `${date.split('-').reverse().join('/')} ${(time || '').slice(0,5)}`.trim();};
    const status=async()=>{
        if (statusLoading || document.hidden) return;
        statusLoading=true;
        try {
            const results=await Promise.all(categories.map(async item=>{const response=await fetch(urlFor(item.dataset.category,{status:'1'}),{credentials:'same-origin',cache:'no-store'});return response.ok ? response.json() : null;}));
            let unread=0; results.forEach((data,index)=>{if (!data?.ok) return; unread+=Number(data.unread)||0; if (categories[index].dataset.category===category) latest=Number(data.latest)||0;});
            badge.textContent=unread>99?'99+':String(unread); badge.style.display=unread?'':'none';
        } catch (_) { /* Se reintentará en la próxima actualización. */ }
        finally { statusLoading=false; }
    };
    const load=async()=>{
        controller?.abort(); controller=new AbortController(); const request=++sequence;
        previous.disabled=true; next.disabled=true;
        try {
            const params=new URLSearchParams({q:search,before:String(cursors[cursors.length-1])});
            const response=await fetch(urlFor(category,Object.fromEntries(params)),{credentials:'same-origin',cache:'no-store',signal:controller.signal});
            const data=await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message);
            if (request!==sequence) return;
            latest=Number(data.latest)||0;
            nextCursor=data.has_more ? Number(data.next_before) : null;
            pagination.hidden=cursors.length===1 && !nextCursor;
            pagination.style.display=pagination.hidden ? '' : 'flex';
            previous.disabled=cursors.length===1; next.disabled=!nextCursor; page.textContent=`Página ${cursors.length}`;
            badge.textContent=data.unread>99?'99+':String(data.unread);
            badge.style.display=data.unread?'':'none';
            list.replaceChildren();
            if (!data.events.length) { const empty=document.createElement('div'); empty.className='p-3 text-muted'; empty.textContent=search?'No se encontraron cambios para ese trabajador.':'Aún no hay cambios registrados.'; list.append(empty); }
            data.events.forEach(event=>{
                const item=document.createElement('a');
                item.href=category==='gastos' ? `${window.APP_URL}/modulos/finanzas/gastos_personal.php?${new URLSearchParams({trabajador_id:event.worker_id,periodo:'mes',mes:event.mark_date.slice(0,7),fecha_cambio:event.mark_date,cambio_id:event.id})}` : `${window.APP_URL}/modulos/finanzas/${category==='depositos'?'depositos_personal.php':'pagos_pendientes.php'}?${new URLSearchParams({registro_cambio:event.record_id})}`;
                item.className='d-block p-3 border-bottom text-decoration-none';
                if (Number(event.id)>Number(data.last_seen_id)) item.classList.add('bg-light');
                const line=(label,value,color,weight)=>{
                    const row=document.createElement('div'); row.style.cssText=`font-size:.75rem;line-height:1.45;color:${color};font-weight:${weight}`;
                    const prefix=document.createElement('strong'); prefix.textContent=`${label}: `;
                    row.append(prefix,document.createTextNode(value)); return row;
                };
                item.append(
                    line('Se modificó',(event.fields || []).join(', ') || 'Gastos de personal','#1d4ed8','600'),
                    line(category==='gastos'?'Personal':'Acreedor',event.full_name || event.subject,'#172b4d','600'),
                    line(category==='gastos'?'Fecha del gasto':category==='depositos'?'Fecha del depósito':'Vencimiento',formatDate(event.mark_date || event.event_date),'#475569','400'),
                    line('Modificado por',`${event.actor_name} · ${formatDate(event.created_at)}`,'#64748b','400')
                );
                list.append(item);
            });
        } catch (error) { if (error.name!=='AbortError' && request===sequence) { list.textContent='No se pudieron cargar las notificaciones.'; previous.disabled=cursors.length===1; next.disabled=true; pagination.hidden=cursors.length===1; pagination.style.display=pagination.hidden ? '' : 'flex'; } }
    };
    button.addEventListener('click',async event=>{
        event.stopPropagation(); const open=container.classList.toggle('active'); button.setAttribute('aria-expanded',String(open));
        if (!open) return;
        await status();
        await load();
        if (!latest) return;
        try { const body=new FormData(); body.set('csrf_token',document.querySelector('meta[name="csrf-token"]').content); body.set('last_seen_id',String(latest));
            if (category!=='gastos') body.set('category',category);
            const response=await fetch(endpoint(),{method:'POST',body,credentials:'same-origin'}); if (response.ok) await status();
        } catch (_) { /* Se conservará como pendiente para el siguiente intento. */ }
    });
    document.addEventListener('click',event=>{if (!container.contains(event.target)) {container.classList.remove('active');button.setAttribute('aria-expanded','false');}});
    form.addEventListener('submit',event=>{event.preventDefault(); search=query.value.trim(); cursors=[0]; load();});
    categories.forEach(item=>item.addEventListener('click',async()=>{ category=item.dataset.category; paintCategories(); search=''; query.value=''; cursors=[0]; latest=0; await load(); if (latest) { try { const body=new FormData();body.set('csrf_token',document.querySelector('meta[name="csrf-token"]').content);body.set('last_seen_id',String(latest));if(category!=='gastos') body.set('category',category);await fetch(endpoint(),{method:'POST',body,credentials:'same-origin'});await status(); } catch (_) {} } }));
    previous.addEventListener('click',()=>{if (cursors.length>1) {cursors.pop(); load();}});
    next.addEventListener('click',()=>{if (nextCursor) {cursors.push(nextCursor); load();}});
    document.addEventListener('visibilitychange',()=>{if (!document.hidden) status();});
    status(); setInterval(status,60000);
    const targetId=new URLSearchParams(window.location.search).get('registro_cambio');
    if (/^[1-9]\d*$/.test(targetId || '')) {
        const pathname=window.location.pathname;
        const selector=pathname.endsWith('/depositos_personal.php') ? '#personalDepositRows tr[data-id]' : pathname.endsWith('/pagos_pendientes.php') ? 'tr[data-finance-payment-id]' : '';
        const target=selector ? [...document.querySelectorAll(selector)].find(row=>(row.dataset.id || row.dataset.financePaymentId)===targetId) : null;
        if (target) {
            target.classList.add('finance-notification-highlight');
            target.scrollIntoView({behavior:'smooth',block:'center',inline:'nearest'});
            setTimeout(()=>target.classList.remove('finance-notification-highlight'),8000);
        } else if (selector) {
            const notice=document.createElement('div'); notice.className='alert alert-info mt-2'; notice.textContent='El registro de esta notificación ya no está disponible.';
            document.querySelector('.page-title')?.after(notice);
        }
        const clean=new URL(window.location.href); clean.searchParams.delete('registro_cambio'); history.replaceState(null,'',clean);
    }
})();
