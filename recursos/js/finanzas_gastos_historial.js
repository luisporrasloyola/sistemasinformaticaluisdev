(() => {
    'use strict';
    const modal = document.getElementById('personalExpenseHistoryModal');
    if (!modal) return;
    const content = document.getElementById('personalExpenseHistoryContent');
    const more = document.getElementById('personalExpenseHistoryMore');
    const labels = {amount_override:'Viáticos (importe manual)',honorarios:'Total de honorarios',deposit_adjustment:'Adicional a depósitos',observations:'Observaciones',additional_expense:'Gasto adicional anterior',additional_reason:'Motivo anterior',expenses:'Gastos adicionales y motivos',honorario_items:'Honorarios y motivos',linked_reasons:'Motivos de transferencias vinculadas'};
    const moneyFields = new Set(['amount_override','honorarios','deposit_adjustment','additional_expense']);
    const money = value => `S/ ${Number(value).toLocaleString('es-PE',{minimumFractionDigits:2,maximumFractionDigits:2})}`;
    const dateTime = value => {
        const [date,time] = String(value || '').split(' ');
        return date ? `${date.split('-').reverse().join('/')} ${time || ''}`.trim() : 'Fecha no disponible';
    };
    const valueLabel = (field,value) => {
        if (value === null || value === undefined) return field === 'amount_override' ? 'Automático / sin importe manual' : 'Sin registrar';
        if (moneyFields.has(field)) return money(value);
        if (Array.isArray(value)) return value.length ? value.map((item,index) => `${index+1}. ${item.amount !== undefined ? money(item.amount) : `Transferencia #${item.deposit_id}`} · ${item.reason || 'Sin motivo'}`).join('\n') : 'Sin registros';
        return String(value) || 'Sin texto';
    };
    const node = (tag,text,className='') => {
        const element = document.createElement(tag);
        element.textContent = text;
        element.className = className;
        return element;
    };
    let context = null;
    let controller = null;
    let sequence = 0;
    const load = async (append=false) => {
        if (!context) return;
        controller?.abort();
        controller = new AbortController();
        const requestId = ++sequence;
        if (!append) content.replaceChildren(node('p','Consultando historial…','text-muted'));
        more.hidden = true;
        more.disabled = true;
        try {
            const url = new URL(`${window.APP_URL}/modulos/finanzas/historial_gasto_personal.php`,window.location.origin);
            url.search = new URLSearchParams({worker_id:context.workerId,mark_date:context.date,...(append && context.before ? {before:context.before} : {}),...(!append && context.eventId ? {event_id:context.eventId} : {})});
            const response = await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo consultar el historial.');
            if (requestId !== sequence) return;
            if (!append) content.replaceChildren();
            const ordinaryEvents = data.events.filter(event => !context.eventId || String(event.id) !== String(context.eventId));
            const events = !append && data.selected ? [data.selected, ...ordinaryEvents] : ordinaryEvents;
            events.forEach(event => {
                const card = node('article','','personal-expense-history-event');
                if (context.eventId && String(event.id) === String(context.eventId)) {
                    card.classList.add('is-selected');
                    card.append(node('div','Cambio seleccionado desde la notificación','personal-expense-history-selected-label px-3 pt-3'));
                }
                const heading = node('header','');
                const author = node('div',`Modificado por: ${event.actor_name || 'Usuario no disponible'}`);
                heading.append(author,node('time',dateTime(event.created_at)));
                const table = document.createElement('table');
                const thead = table.createTHead().insertRow();
                ['Campo modificado','Antes','Después'].forEach(label => { const th = node('th',label); th.scope='col'; thead.append(th); });
                const body = table.createTBody();
                Object.entries(event.changes).forEach(([field,change]) => {
                    const row = body.insertRow();
                    row.append(node('td',labels[field] || field),node('td',valueLabel(field,change.before)),node('td',valueLabel(field,change.after)));
                });
                card.append(heading,table);
                content.append(card);
            });
            if (!events.length && !append) {
                content.append(node('div','Aún no hay cambios en el historial. Las próximas modificaciones aparecerán aquí.','alert alert-light border'));
            }
            context.before = data.next_before;
            more.hidden = !data.has_more;
        } catch (error) {
            if (error.name === 'AbortError' || requestId !== sequence) return;
            if (!append) content.replaceChildren();
            content.append(node('p',error.message || 'No se pudo consultar el historial.','alert alert-warning'));
            if (append) more.hidden=false;
        } finally { if (requestId === sequence) more.disabled=false; }
    };
    modal.addEventListener('show.bs.modal',event => {
        const button=event.relatedTarget;
        if (!button) return;
        context={workerId:button.dataset.workerId,date:button.dataset.markDate,before:null,eventId:button.dataset.selectedEvent || ''};
        delete button.dataset.selectedEvent;
        document.getElementById('personalExpenseHistoryContext').textContent=`${button.dataset.workerName} · ${dateTime(context.date)}`;
        load();
    });
    modal.addEventListener('hidden.bs.modal',()=>{ ++sequence; controller?.abort(); context=null; });
    more.addEventListener('click',()=>load(true));
    const params=new URLSearchParams(window.location.search);
    const date=params.get('fecha_cambio'), eventId=params.get('cambio_id');
    if (/^\d{4}-\d{2}-\d{2}$/.test(date || '') && /^[1-9]\d*$/.test(eventId || '')) {
        const buttons=[...document.querySelectorAll('[data-bs-target="#personalExpenseHistoryModal"]')];
        const target=buttons.find(button=>button.dataset.markDate===date && button.dataset.workerId===params.get('trabajador_id'));
        if (target) {
            const row=target.closest('tr');
            row?.classList.add('expense-notification-highlight');
            row?.scrollIntoView({behavior:'smooth',block:'center',inline:'nearest'});
            setTimeout(()=>row?.classList.remove('expense-notification-highlight'),8000);
        }
        params.delete('fecha_cambio'); params.delete('cambio_id');
        const cleanUrl=new URL(window.location.href); cleanUrl.search=params.toString();
        history.replaceState(null,'',cleanUrl);
    }
})();
