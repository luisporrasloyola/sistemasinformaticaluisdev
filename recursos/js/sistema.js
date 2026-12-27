const BASE_URL = window.APP_URL || window.location.origin;
const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
const personalServiceUrl = (file) => `${window.personalServiceBase || BASE_URL + "/servicios"}/${file}`;

const reportResultMenu = document.getElementById('reportResultMenu');
if (reportResultMenu) {
    const calendarModal = document.getElementById('reportCalendarCorrectionModal');
    const calendarForm = document.getElementById('reportCalendarCorrectionForm');
    const calendarError = calendarForm.querySelector('[data-calendar-error]');
    let trigger;
    let calendarTrigger;

    const request = async (endpoint, body) => {
        body.append('csrf_token', csrf);
        const response = await fetch(`${BASE_URL}/servicios/control_personal/${endpoint}`, {method: 'POST', body});
        const result = await response.json();
        if ((!response.ok || !result.ok) && !result.needs_marks) throw new Error(result.message);
        return result;
    };

    const closeMenu = (restoreFocus = false) => {
        if (!trigger) return;
        const button = trigger;
        trigger = null;
        reportResultMenu.hidden = true;
        button.setAttribute('aria-expanded', 'false');
        if (restoreFocus) button.focus({preventScroll: true});
    };

    const showPanel = (level, previousLevel) => {
        const panel = reportResultMenu.querySelector(`[data-result-panel="${level}"]`);
        reportResultMenu.querySelectorAll('[data-result-panel]').forEach(item => { item.hidden = item !== panel; });
        const anchor = trigger.getBoundingClientRect();
        const {offsetWidth: width, offsetHeight: height} = reportResultMenu;
        reportResultMenu.style.left = `${Math.max(8, Math.min(anchor.left, document.documentElement.clientWidth - width - 8))}px`;
        const top = anchor.bottom + height + 4 <= window.innerHeight ? anchor.bottom + 4 : anchor.top - height - 4;
        reportResultMenu.style.top = `${Math.max(8, top)}px`;
        (panel.querySelector(`[data-result-next="${previousLevel}"]:not([hidden])`) || panel.querySelector('button:not(:disabled)'))
            .focus({preventScroll: true});
    };

    const dateLabel = button => button.dataset.workDate.split('-').reverse().join('/');
    document.querySelectorAll('button.report-result-select').forEach(button => {
        button.addEventListener('click', () => {
            if (trigger === button) return closeMenu(true);
            closeMenu();
            trigger = button;
            button.setAttribute('aria-expanded', 'true');
            reportResultMenu.querySelector('[data-current-status]').textContent = button.dataset.stateLabel;
            reportResultMenu.querySelectorAll('[data-result]').forEach(option => {
                option.disabled = option.dataset.result !== 'falta' && option.dataset.result === button.dataset.currentResult;
            });
            reportResultMenu.querySelectorAll('[data-calendar-type], [data-result-next="rest"]').forEach(option => {
                option.hidden = button.dataset.calendarAllowed !== '1';
            });
            reportResultMenu.hidden = false;
            showPanel('main');
        });
    });

    reportResultMenu.addEventListener('click', async event => {
        const option = event.target.closest('button');
        if (!option || !trigger) return;
        if (option.dataset.resultNext) {
            showPanel(option.dataset.resultNext, option.closest('[data-result-panel]').dataset.resultPanel);
            return;
        }

        const button = trigger;
        closeMenu(true);
        const {workerId, workDate} = button.dataset;
        const {calendarType, restKind, result} = option.dataset;
        if (calendarType) {
            calendarTrigger = button;
            calendarForm.reset();
            calendarError.hidden = true;
            calendarForm.elements.worker_id.value = workerId;
            calendarForm.elements.mark_date.value = workDate;
            calendarForm.elements.calendar_event_type.value = calendarType;
            calendarForm.elements.rest_kind.value = restKind || '';
            document.getElementById('reportCalendarCorrectionTitle').textContent = option.textContent.trim();
            document.getElementById('reportCalendarCorrectionDate').textContent = dateLabel(button);
            document.getElementById('reportCalendarDoubleGroup').hidden = !['holiday', 'non_working'].includes(calendarType);
            bootstrap.Modal.getOrCreateInstance(calendarModal).show();
            return;
        }
        if (result === 'falta') {
            const confirmation = await Swal.fire({
                icon: 'question', title: 'Registrar falta', text: dateLabel(button), showCancelButton: true,
                confirmButtonText: 'Registrar falta', cancelButtonText: 'Cancelar'
            });
            if (!confirmation.isConfirmed) return;
        }
        button.disabled = true;
        try {
            const body = new FormData();
            body.set('worker_id', workerId);
            body.set('work_date', workDate);
            body.set('attendance_result', result);
            const saved = await request('guardar_estado_reporte.php', body);
            if (!saved.needs_marks) {
                window.location.reload();
                return;
            }
            const form = document.getElementById('reportNewAttendanceForm');
            form.reset();
            form.elements.worker_id.value = workerId;
            form.elements.mark_date.value = workDate;
            form.elements.attendance_result.value = result;
            document.getElementById('reportNewAttendanceDate').textContent = dateLabel(button);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('reportNewAttendanceModal')).show();
        } catch (error) {
            await Swal.fire('Atención', error.message || 'No se pudo guardar el estado.', 'warning');
        } finally {
            button.disabled = false;
        }
    });

    document.addEventListener('click', event => {
        if (trigger && !reportResultMenu.contains(event.target) && !trigger.contains(event.target)) closeMenu();
    });
    reportResultMenu.addEventListener('focusout', event => {
        if (!reportResultMenu.contains(event.relatedTarget)) closeMenu();
    });
    reportResultMenu.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeMenu(true);
    });
    window.addEventListener('resize', () => closeMenu(true));
    window.addEventListener('scroll', event => {
        if (!reportResultMenu.contains(event.target)) closeMenu(true);
    }, {capture: true, passive: true});

    calendarModal.addEventListener('shown.bs.modal', () => calendarForm.elements.reason.focus());
    calendarModal.addEventListener('hidden.bs.modal', () => calendarTrigger?.focus({preventScroll: true}));
    calendarForm.addEventListener('submit', async event => {
        event.preventDefault();
        const button = calendarForm.querySelector('button[type="submit"]');
        const body = new FormData(calendarForm);
        body.set('holiday_double_enabled', document.getElementById('reportCalendarDouble').checked ? '1' : '0');
        calendarError.hidden = true;
        button.disabled = true;
        try {
            await request('guardar_calendario_desde_asistencia.php', body);
            window.location.reload();
        } catch (error) {
            calendarError.textContent = error.message || 'No se pudo actualizar el calendario.';
            calendarError.hidden = false;
        } finally {
            button.disabled = false;
        }
    });
}

const reportNewAttendanceForm = document.getElementById('reportNewAttendanceForm');
if (reportNewAttendanceForm) {
    const exit = reportNewAttendanceForm.elements.exit_time;
    const exitLocation = reportNewAttendanceForm.elements.exit_location_id;
    const syncExit = () => { exitLocation.required = !!exit.value; };
    exit.addEventListener('input', syncExit);
    exit.addEventListener('change', syncExit);
    reportNewAttendanceForm.addEventListener('submit', async event => {
        event.preventDefault();
        syncExit();
        if (!reportNewAttendanceForm.reportValidity()) return;
        const button = reportNewAttendanceForm.querySelector('button[type="submit"]');
        const body = new FormData(reportNewAttendanceForm);
        body.append('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_marcacion_manual.php`, {method:'POST',body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo registrar la asistencia.');
            window.location.reload();
        } catch (error) {
            if (window.Swal) await Swal.fire('Atención', error.message || 'No se pudo registrar la asistencia.', 'warning');
            else alert(error.message || 'No se pudo registrar la asistencia.');
            button.disabled = false;
        }
    });
}

// El select nativo no admite varias líneas; la etiqueta refleja su opción actual.
document.querySelectorAll('.attendance-daily-grid .report-daily-project, .attendance-daily-grid .report-segment-project, .attendance-daily-grid .report-daily-location').forEach(select => {
    const wrapper = document.createElement('span');
    wrapper.className = 'report-project-control' + (select.classList.contains('report-daily-location') ? ' report-location-control' : '');
    const label = document.createElement('span');
    label.className = 'report-project-label';
    label.setAttribute('aria-hidden', 'true');
    select.parentNode.insertBefore(wrapper, select);
    wrapper.append(label, select);
    const update = () => { label.textContent = select.selectedOptions[0]?.textContent.trim() || '—'; window.dispatchEvent(new Event('resize')); };
    select.updateProjectLabel = update;
    select.addEventListener('change', update);
    update();
    if (window.Swal) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'report-selector-modal-button';
        const title = select.getAttribute('aria-label') || 'Seleccionar opción';
        button.setAttribute('aria-label', title);
        wrapper.append(button);
        select.classList.add('report-selector-modal-native');
        select.tabIndex = -1;
        button.addEventListener('click', async () => {
            if (select.disabled) return;
            const options = {};
            Array.from(select.options).forEach(option => {
                if (!option.disabled || option.selected) options[option.value] = option.textContent.trim();
            });
            const result = await Swal.fire({
                title, input: 'select', inputOptions: options, inputValue: select.value,
                showCancelButton: true, confirmButtonText: 'Guardar', cancelButtonText: 'Cancelar',
                confirmButtonColor: '#286b35', cancelButtonColor: '#b4ecb5',
                customClass: {popup: 'report-exit-dialog', cancelButton: 'report-exit-dialog-cancel'}
            });
            if (!result.isConfirmed || result.value === select.value) return;
            const chosen = Array.from(select.options).find(option => option.value === result.value && !option.disabled);
            if (!chosen) return;
            select.value = result.value;
            select.dispatchEvent(new Event('change', {bubbles: true}));
        });
    }
});

// Presenta primero las llegadas confirmadas del recorrido, dentro de su tramo.
document.querySelectorAll('.attendance-daily-grid tbody tr').forEach(row => {
    const places = row.querySelectorAll('.report-segment-location.is-entry .report-pair-location');
    const entries = row.querySelectorAll('.report-segment-time.is-entry .report-pair-mark');
    if (places.length !== entries.length) return;
    places.forEach((place, index) => {
        const movements = Array.from(place.querySelectorAll(':scope > .report-route-step'))
            .map(step => {
                const label = step.querySelector('.report-route-arrival');
                const match = label?.textContent.trim().match(/^E:\s*(\d{2}:\d{2})(?:\s*·\s*(\d{2})\/(\d{2})\/(\d{4}))?$/);
                if (!match) return null;
                if (match[2] && `${match[4]}-${match[3]}-${match[2]}` !== row.dataset.editDate) return null;
                return {step, label, time: match[1]};
            }).filter(Boolean).reverse();
        if (!movements.length) return;
        const entry = entries[index];
        const original = document.createElement('span');
        original.className = 'report-original-entry';
        original.append(...Array.from(entry.childNodes));
        entry.classList.add('has-route-entries');
        movements.forEach(({step, label, time}, movementIndex) => {
            step.style.order = String(movementIndex - movements.length);
            label.remove();
            const timeLabel = document.createElement('span');
            timeLabel.className = 'report-route-entry-time';
            const routeButton = step.querySelector('.report-route-edit');
            if (routeButton) {
                const editTime = document.createElement('button');
                editTime.type = 'button';
                editTime.className = 'report-correct-boundary-exit report-route-time-edit';
                editTime.textContent = time;
                editTime.setAttribute('aria-label', `Editar entrada del cambio de lugar: ${time}`);
                ['id', 'kind', 'workerId', 'workDate'].forEach(key => { editTime.dataset[key] = routeButton.dataset[key]; });
                timeLabel.append(editTime);
            } else timeLabel.textContent = time;
            timeLabel.title = 'Entrada registrada al cambiar de lugar';
            entry.append(timeLabel);
        });
        entry.append(original);
    });
});

// Sincroniza la altura de cada tramo entre las cinco columnas del reporte.
(() => {
    const table = document.querySelector('.attendance-daily-grid');
    if (!table) return;
    let pending = false;
    const align = () => {
        pending = false;
        table.querySelectorAll('tbody tr').forEach(row => {
            const groups = [
                row.querySelectorAll('.report-segment-location.is-entry .report-pair-location'),
                row.querySelectorAll('.report-segment-location.is-exit .report-pair-location'),
                row.querySelectorAll('.report-segment-time.is-entry .report-pair-mark'),
                row.querySelectorAll('.report-segment-time.is-exit .report-pair-mark'),
                row.querySelectorAll('.report-segment-duration .report-pair-duration')
            ];
            const projects = row.querySelectorAll('.report-design-project .report-pair-project');
            if (projects.length) groups.push(projects);
            const count = groups[0].length;
            if (count < 1 || groups.some(group => group.length !== count)) return;
            groups.forEach(group => group.forEach(item => { item.style.height = ''; }));
            for (let i = 0; i < count; i++) {
                const steps = groups[0][i].querySelectorAll(':scope > .report-route-step');
                const times = groups[2][i].querySelectorAll(':scope > .report-route-entry-time');
                if (steps.length && steps.length === times.length) {
                    const orderedSteps = Array.from(steps).sort((a, b) => Number(a.style.order) - Number(b.style.order));
                    orderedSteps.forEach((step, n) => { step.style.minHeight = ''; times[n].style.minHeight = ''; });
                    orderedSteps.forEach((step, n) => {
                        const height = Math.ceil(Math.max(step.getBoundingClientRect().height, times[n].getBoundingClientRect().height));
                        step.style.minHeight = `${height}px`;
                        times[n].style.minHeight = `${height}px`;
                    });
                }
                const height = Math.ceil(Math.max(...groups.map(group => group[i].getBoundingClientRect().height)));
                groups.forEach(group => { group[i].style.height = `${height}px`; });
            }
        });
    };
    const schedule = () => { if (!pending) { pending = true; requestAnimationFrame(align); } };
    window.addEventListener('resize', schedule, {passive: true});
    document.fonts?.ready.then(schedule);
    schedule();
})();

document.querySelectorAll('.report-correct-boundary-exit:not(.report-route-time-edit)').forEach(button => {
    button.addEventListener('click', async () => {
        const date = button.dataset.workDate.split('-').reverse().join('/');
        let time;
        if (window.Swal) {
            const result = await Swal.fire({
                title: 'Corregir hora de salida',
                text: `Ingrese la hora real de salida del ${date} (HH:MM). Esto actualiza el tramo y las fechas posteriores.`,
                input: 'text',
                inputAttributes: {placeholder: 'HH:MM', inputmode: 'numeric', maxlength: '5', 'aria-label': 'Hora real de salida'},
                showCancelButton: true,
                confirmButtonText: 'Aceptar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#286b35',
                cancelButtonColor: '#b4ecb5',
                customClass: {popup: 'report-exit-dialog', cancelButton: 'report-exit-dialog-cancel'},
                inputValidator: value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value.trim()) ? undefined : 'Ingrese una hora válida, por ejemplo 18:30.'
            });
            if (!result.isConfirmed) return;
            time = result.value;
        } else {
            time = prompt(`Ingrese la hora real de salida del ${date} (HH:MM). Esto actualiza el tramo y las fechas posteriores.`);
        }
        if (time === null) return;
        if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(time.trim())) {
            alert('Ingrese una hora válida, por ejemplo 18:30.');
            return;
        }
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', button.dataset.workerId);
        body.append('mark_id', button.dataset.markId);
        body.append('work_date', button.dataset.workDate);
        body.append('time', time.trim());
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_hora_reporte.php`, {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo corregir la salida.');
            window.location.reload();
        } catch (error) {
            alert(error.message || 'No se pudo corregir la salida.');
            button.disabled = false;
        }
    });
});

document.querySelectorAll('.report-edit-mark-time').forEach(input => {
    const original = input.value;
    let saving = false;
    const control = document.createElement('span');
    control.className = 'report-time-modal-control';
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.className = 'report-correct-boundary-exit';
    editButton.textContent = original;
    editButton.setAttribute('aria-label', `${input.getAttribute('aria-label')}: ${original}. Clic para editar`);
    input.parentNode.insertBefore(control, input);
    control.append(input, editButton);
    input.hidden = true;
    const saveTime = async () => {
        if (saving) return;
        if (!input.value || input.value === original) { input.value = original; return; }
        saving = true;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', input.dataset.workerId);
        body.append('mark_id', input.dataset.markId);
        body.append('work_date', input.dataset.workDate);
        body.append('time', input.value);
        input.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_hora_reporte.php`, {method:'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar la hora.');
            window.location.reload();
        } catch (error) {
            input.value = original;
            alert(error.message || 'No se pudo guardar la hora.');
            input.disabled = false;
            saving = false;
        }
    };
    editButton.addEventListener('click', async () => {
        const label = input.getAttribute('aria-label') || 'Hora';
        const date = input.dataset.workDate.split('-').reverse().join('/');
        let time;
        if (window.Swal) {
            const result = await Swal.fire({
                title: `Editar ${label.toLowerCase()}`,
                text: `Ingrese la hora del ${date} (HH:MM).`,
                input: 'text', inputValue: input.value,
                inputAttributes: {placeholder: 'HH:MM', inputmode: 'numeric', maxlength: '5', 'aria-label': label},
                showCancelButton: true, confirmButtonText: 'Aceptar', cancelButtonText: 'Cancelar',
                confirmButtonColor: '#286b35', cancelButtonColor: '#b4ecb5',
                customClass: {popup: 'report-exit-dialog', cancelButton: 'report-exit-dialog-cancel'},
                inputValidator: value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value.trim()) ? undefined : 'Ingrese una hora válida, por ejemplo 18:30.'
            });
            if (!result.isConfirmed) return;
            time = result.value.trim();
        } else {
            time = prompt(`Ingrese la ${label.toLowerCase()} del ${date} (HH:MM).`, input.value);
            if (time === null) return;
            time = time.trim();
            if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(time)) { alert('Ingrese una hora válida, por ejemplo 18:30.'); return; }
        }
        input.value = time;
        await saveTime();
    });
});

document.querySelectorAll('.report-route-time-edit').forEach(button => {
    button.addEventListener('click', async () => {
        const date = button.dataset.workDate.split('-').reverse().join('/');
        const result = await Swal.fire({
            title:'Editar entrada del recorrido', text:`Ingrese la hora del ${date} (HH:MM).`,
            input:'text', inputValue:button.textContent.trim(),
            inputAttributes:{placeholder:'HH:MM',inputmode:'numeric',maxlength:'5','aria-label':'Hora de entrada'},
            showCancelButton:true, confirmButtonText:'Guardar', cancelButtonText:'Cancelar',
            confirmButtonColor:'#286b35', cancelButtonColor:'#b4ecb5',
            customClass:{popup:'report-exit-dialog',cancelButton:'report-exit-dialog-cancel'},
            inputValidator:value => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value.trim()) ? undefined : 'Ingrese una hora válida, por ejemplo 18:30.'
        });
        if (!result.isConfirmed || result.value.trim() === button.textContent.trim()) return;
        const body = new FormData();
        body.append('csrf_token',csrf); body.append('worker_id',button.dataset.workerId);
        body.append('work_date',button.dataset.workDate); body.append('id',button.dataset.id);
        body.append('kind',button.dataset.kind); body.append('time',result.value.trim());
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_hora_recorrido_reporte.php`,{method:'POST',body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la hora.');
            window.location.reload();
        } catch (error) { await Swal.fire('Atención',error.message || 'No se pudo guardar la hora.','warning'); button.disabled = false; }
    });
});

document.querySelectorAll('.report-route-edit').forEach(button => {
    button.addEventListener('click', async () => {
        const options = {};
        try { JSON.parse(button.dataset.options || '[]').forEach(item => { options[String(item.id)] = item.name; }); }
        catch (_) { Swal.fire('Atención', 'No se pudieron cargar los lugares.', 'warning'); return; }
        const result = await Swal.fire({title:'Editar lugar del recorrido', input:'select', inputOptions:options, inputValue:button.dataset.locationId || '', inputPlaceholder:'Seleccione un lugar', showCancelButton:true, confirmButtonText:'Guardar', cancelButtonText:'Cancelar', confirmButtonColor:'#286b35', cancelButtonColor:'#b4ecb5', customClass:{popup:'report-exit-dialog',cancelButton:'report-exit-dialog-cancel'}, inputValidator:value => value ? undefined : 'Seleccione un lugar.'});
        if (!result.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', button.dataset.workerId);
        body.append('work_date', button.dataset.workDate);
        body.append('id', button.dataset.id);
        body.append('kind', button.dataset.kind);
        body.append('location_id', result.value);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_lugar_recorrido_reporte.php`, {method:'POST', body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el lugar.');
            window.location.reload();
        } catch (error) { await Swal.fire('Atención', error.message || 'No se pudo guardar el lugar.', 'warning'); button.disabled = false; }
    });
});

document.querySelectorAll('.report-daily-location').forEach(select => {
    let savedValue = select.value;
    select.addEventListener('change', async () => {
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', select.dataset.workerId);
        body.append('work_date', select.dataset.workDate);
        body.append('entry_mark_id', select.dataset.entryMarkId);
        body.append('mark_type', select.dataset.markType);
        body.append('location_id', select.value);
        select.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_lugar_diario_reporte.php`, {method:'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el lugar.');
            savedValue = select.value;
        } catch (error) {
            select.value = savedValue;
            select.updateProjectLabel?.();
            alert(error.message || 'No se pudo guardar el lugar.');
        } finally { select.disabled = false; }
    });
});

document.querySelectorAll('.report-segment-project').forEach(select => {
    let savedValue = select.value;
    select.addEventListener('change', async () => {
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', select.dataset.workerId);
        body.append('work_date', select.dataset.workDate);
        body.append('entry_mark_id', select.dataset.entryMarkId);
        body.append('project_id', select.value);
        select.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_proyecto_tramo_reporte.php`, {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el proyecto.');
            savedValue = select.value;
        } catch (error) {
            select.value = savedValue;
            select.updateProjectLabel?.();
            alert(error.message || 'No se pudo guardar el proyecto.');
        } finally { select.disabled = false; }
    });
});

document.querySelectorAll('.report-daily-project').forEach(select => {
    let savedValue = select.value;
    select.addEventListener('change', async () => {
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', select.dataset.workerId);
        body.append('work_date', select.dataset.workDate);
        body.append('project_id', select.value);
        select.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_proyecto_diario_reporte.php`, {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el proyecto.');
            savedValue = select.value;
        } catch (error) {
            select.value = savedValue;
            select.updateProjectLabel?.();
            alert(error.message || 'No se pudo guardar el proyecto.');
        } finally {
            select.disabled = false;
        }
    });
});

document.querySelectorAll('.save-regime-extra').forEach(button => {
    button.addEventListener('click', async () => {
        const row = button.closest('.regime-overtime-day');
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', row.dataset.workerId);
        body.append('work_date', row.dataset.workDate);
        body.append('allow_entry', row.querySelector('.regime-entry-extra').checked ? '1' : '0');
        body.append('allow_exit', row.querySelector('.regime-exit-extra').checked ? '1' : '0');
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_autorizacion_extras_regimen.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la autorización.');
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la autorización.', 'warning');
            button.disabled = false;
        }
    });
});

const attendanceHempForm = document.getElementById('attendanceHempForm');
const attendanceBuyHoursForm = document.getElementById('attendanceBuyHoursForm');
if (attendanceBuyHoursForm) {
    const quantityInput = attendanceBuyHoursForm.elements.quantity_decimal;
    const unitInput = attendanceBuyHoursForm.elements.purchase_unit;
    const rateInput = attendanceBuyHoursForm.elements.hourly_rate;
    const totalPreview = document.getElementById('attendancePurchaseTotal');
    const purchaseModal = document.getElementById('attendanceBuyHoursModal');
    const quantityLabel = document.getElementById('attendancePurchaseQuantityLabel');
    const rateLabel = document.getElementById('attendancePurchaseRateLabel');
    const unitHint = document.getElementById('attendancePurchaseUnitHint');
    const startInput = document.getElementById('attendancePurchaseDate');
    const endInput = document.getElementById('attendancePurchaseEnd');
    const endWrap = document.getElementById('attendancePurchaseEndWrap');
    const impact = document.getElementById('attendancePurchaseImpact');
    const currentMinutes = Number(document.getElementById('attendancePurchaseCurrentMinutes')?.value || 0);
    let editingPurchase = false;
    const formatBalance = (minutes) => {
        const sign = minutes < 0 ? '-' : '';
        const absolute = Math.abs(minutes);
        return `${sign}${Math.floor(absolute / 60)} h ${String(absolute % 60).padStart(2, '0')} min (${(minutes / 510).toFixed(1)} días)`;
    };
    const updateUnitLabels = () => {
        const days = unitInput.value === 'day';
        document.getElementById('attendancePurchaseDateLabel').textContent = days ? 'Fecha de inicio' : 'Fecha de compra o programación';
        endWrap.classList.toggle('d-none', !days);
        endInput.disabled = !days;
        endInput.required = days;
        quantityInput.readOnly = days;
        if (days) {
            endInput.min = startInput.value;
            const start = Date.parse(`${startInput.value}T00:00:00Z`), end = Date.parse(`${endInput.value}T00:00:00Z`);
            quantityInput.value = Number.isFinite(start) && Number.isFinite(end) && end >= start ? String(Math.floor((end-start)/86400000)+1) : '';
        }
        quantityLabel.textContent = days ? 'Días' : 'Horas (decimal)';
        rateLabel.textContent = days ? 'Precio por día (S/)' : 'Precio por hora (S/)';
        quantityInput.placeholder = days ? '7' : '22.27';
        rateInput.placeholder = days ? '200.00' : '15.00';
        unitHint.textContent = days ? 'Cada día equivale a 8 h 30 min y se descontará del saldo vigente.' : 'El importe se calcula por horas y las horas compradas se descuentan del saldo vigente.';
    };
    const updateTotal = () => {
        const isDayPurchase = unitInput.value === 'day';
        unitHint.textContent = isDayPurchase
            ? 'Se cuentan todos los días del rango, incluidos sus extremos. Cada día equivale a 8 h 30 min. La compra se aplica en la fecha de inicio.'
            : 'Esta compra descontará el saldo en horas y actualizará su equivalente en días.';
        const quantityHundredths = Math.round(Number(quantityInput.value) * 100);
        const rateCents = Math.round(Number(rateInput.value) * 100);
        const hasValues = Number.isFinite(quantityHundredths) && Number.isFinite(rateCents) && quantityHundredths > 0 && rateCents > 0;
        const totalCents = hasValues
            ? Math.round(quantityHundredths * rateCents / 100) : 0;
        totalPreview.textContent = `S/ ${(totalCents / 100).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
        if (!hasValues) { impact.textContent = ''; return; }
        if (editingPurchase) {
            impact.className = 'small mt-2 text-muted';
            impact.textContent = 'Al guardar, esta compra reemplazará la anterior y se recalcularán las horas y los días vigentes.';
            return;
        }
        const purchasedMinutes = Math.round(quantityHundredths * (unitInput.value === 'day' ? 510 : 60) / 100);
        const remaining = currentMinutes - purchasedMinutes;
        const quantityLabelText = unitInput.value === 'day' ? 'día(s)' : 'hora(s)';
        impact.className = `small mt-2 ${remaining < 0 ? 'text-danger' : 'text-success'}`;
        impact.textContent = `Se descontarán ${Number(quantityInput.value).toFixed(2)} ${quantityLabelText} (${formatBalance(purchasedMinutes)}). Saldo resultante: ${formatBalance(remaining)}.`;
    };
    quantityInput.addEventListener('input', updateTotal);
    quantityInput.addEventListener('change', updateTotal);
    rateInput.addEventListener('input', updateTotal);
    rateInput.addEventListener('change', updateTotal);
    unitInput.addEventListener('change', () => { updateUnitLabels(); updateTotal(); });
    [startInput,endInput].forEach(input=>input.addEventListener('change',()=>{ updateUnitLabels(); updateTotal(); }));
    purchaseModal.addEventListener('show.bs.modal', (event) => {
        attendanceBuyHoursForm.reset();
        const edit = event.relatedTarget?.closest('.edit-hour-purchase');
        const title = document.getElementById('attendanceBuyHoursTitle');
        const submit = document.getElementById('attendancePurchaseSubmit');
        const balanceHint = document.getElementById('attendancePurchaseBalanceHint');
        if (edit) {
            editingPurchase = true;
            attendanceBuyHoursForm.elements.purchase_id.value = edit.dataset.id;
            attendanceBuyHoursForm.elements.purchase_date.value = edit.dataset.date;
            endInput.value = edit.dataset.end || '';
            unitInput.value = edit.dataset.unit || 'hour';
            quantityInput.value = edit.dataset.quantity || edit.dataset.hours;
            rateInput.value = edit.dataset.rate;
            title.textContent = 'Editar compra de horas';
            submit.textContent = 'Guardar cambios';
            balanceHint.textContent = 'La compra anterior se reemplazará y el saldo de horas se recalculará.';
        } else {
            editingPurchase = false;
            title.textContent = 'Comprar horas';
            submit.textContent = 'Guardar compra';
            balanceHint.textContent = `Saldo disponible antes de comprar: ${formatBalance(currentMinutes)}.`;
            balanceHint.textContent = `Saldo vigente: ${balanceHint.dataset.current}. Las horas compradas se descontarán de este saldo.`;
        }
        updateUnitLabels();
        if (!editingPurchase) balanceHint.textContent = `Saldo disponible antes de comprar: ${formatBalance(currentMinutes)}.`;
        updateTotal();
    });
    attendanceBuyHoursForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!attendanceBuyHoursForm.reportValidity()) return;
        const button = attendanceBuyHoursForm.querySelector('[type="submit"]');
        const body = new FormData(attendanceBuyHoursForm);
        body.append('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_compra_horas.php`, { method: 'POST', body, credentials: 'same-origin' });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo registrar la compra.');
            window.location.reload();
        } catch (error) {
            Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    });
    document.querySelectorAll('.delete-hour-purchase').forEach((button) => {
        button.addEventListener('click', async () => {
            const confirmation = await Swal.fire({
                title: '¿Eliminar esta compra de horas?',
                text: `Se quitarán ${button.dataset.hours} horas de las compras y se recalculará el saldo.`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, eliminar',
                cancelButtonText: 'Cancelar',
                confirmButtonColor: '#dc3545'
            });
            if (!confirmation.isConfirmed) return;
            const body = new FormData();
            body.set('csrf_token', csrf);
            body.set('action', 'delete');
            body.set('worker_id', attendanceBuyHoursForm.elements.worker_id.value);
            body.set('report_month', attendanceBuyHoursForm.elements.report_month.value);
            body.set('purchase_id', button.dataset.id);
            button.disabled = true;
            try {
                const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_compra_horas.php`, { method: 'POST', body, credentials: 'same-origin' });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo eliminar la compra.');
                window.location.reload();
            } catch (error) {
                Swal.fire('No se pudo eliminar', error.message || 'Inténtelo nuevamente.', 'warning');
                button.disabled = false;
            }
        });
    });
}
const attendanceDiscountForm = document.getElementById('attendanceDiscountForm');
if (attendanceDiscountForm) {
    const discountModal = document.getElementById('attendanceDiscountModal');
    const unitInput = attendanceDiscountForm.elements.discount_unit;
    const quantityInput = attendanceDiscountForm.elements.quantity_decimal;
    const rateInput = attendanceDiscountForm.elements.hourly_rate;
    const totalPreview = document.getElementById('attendanceDiscountTotal');
    const balanceHint = document.getElementById('attendanceDiscountBalanceHint');
    const quantityLabel = document.getElementById('attendanceDiscountQuantityLabel');
    const rateLabel = document.getElementById('attendanceDiscountRateLabel');
    const unitHint = document.getElementById('attendanceDiscountUnitHint');
    const endpoint = `${BASE_URL}/servicios/control_personal/guardar_descuento_horas.php`;
    const updateUnitLabels = () => {
        const isDay = unitInput.value === 'day';
        quantityLabel.textContent = isDay ? 'Días' : 'Cantidad de horas';
        rateLabel.textContent = isDay ? 'Precio por día (S/)' : 'Monto de la hora (S/)';
        unitHint.textContent = isDay
            ? 'Cada día equivale a 8 h 30 min y se sumará ese equivalente al saldo vigente.'
            : 'El importe se calcula por horas y se sumará el equivalente al saldo vigente.';
    };
    const updateTotal = () => {
        const quantityHundredths = Math.round(Number(quantityInput.value) * 100);
        const rateCents = Math.round(Number(rateInput.value) * 100);
        const totalCents = quantityInput.value && rateInput.value && quantityInput.validity.valid && rateInput.validity.valid
            ? Math.round(quantityHundredths * rateCents / 100) : 0;
        totalPreview.textContent = `S/ ${(totalCents / 100).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
    };
    quantityInput.addEventListener('input', updateTotal);
    quantityInput.addEventListener('change', updateTotal);
    rateInput.addEventListener('input', updateTotal);
    rateInput.addEventListener('change', updateTotal);
    unitInput.addEventListener('change', () => { updateUnitLabels(); updateTotal(); });
    discountModal.addEventListener('show.bs.modal', (event) => {
        attendanceDiscountForm.reset();
        const edit = event.relatedTarget?.closest('.edit-hour-discount');
        attendanceDiscountForm.elements.discount_id.value = edit?.dataset.id || '';
        if (edit) {
            attendanceDiscountForm.elements.discount_date.value = edit.dataset.date;
            unitInput.value = edit.dataset.unit || 'hour';
            quantityInput.value = edit.dataset.quantity || edit.dataset.hours;
            rateInput.value = edit.dataset.rate;
        }
        document.getElementById('attendanceDiscountTitle').textContent = edit ? 'Editar descuento' : 'Nuevo descuento';
        document.getElementById('attendanceDiscountSubmit').textContent = edit ? 'Guardar cambios' : 'Guardar descuento';
        balanceHint.textContent = edit ? 'Al guardar se reemplazará este descuento y se recalculará el saldo de horas.' : `Horas extras vigentes: ${balanceHint.dataset.current}.`;
        updateUnitLabels();
        updateTotal();
    });
    attendanceDiscountForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!attendanceDiscountForm.reportValidity()) return;
        const button = attendanceDiscountForm.querySelector('[type="submit"]');
        const body = new FormData(attendanceDiscountForm);
        body.set('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(endpoint, {method: 'POST', body, credentials: 'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el descuento.');
            window.location.reload();
        } catch (error) {
            Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    });
    document.querySelectorAll('.delete-hour-discount').forEach((button) => button.addEventListener('click', async () => {
        const answer = await Swal.fire({title: '¿Eliminar este descuento?', text: 'Las horas de este descuento se quitarán del saldo vigente.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, eliminar', cancelButtonText: 'Cancelar', confirmButtonColor: '#dc3545'});
        if (!answer.isConfirmed) return;
        const body = new FormData();
        body.set('csrf_token', csrf);
        body.set('action', 'delete');
        body.set('worker_id', attendanceDiscountForm.elements.worker_id.value);
        body.set('report_month', attendanceDiscountForm.elements.report_month.value);
        body.set('discount_id', button.dataset.id);
        button.disabled = true;
        try {
            const response = await fetch(endpoint, {method: 'POST', body, credentials: 'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo eliminar el descuento.');
            window.location.reload();
        } catch (error) {
            Swal.fire('No se pudo eliminar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    }));
}
if (attendanceHempForm) {
    const hempDays = document.getElementById('hempDays');
    const hempHours = attendanceHempForm.elements.hours;
    const hempMinutes = attendanceHempForm.elements.minutes;
    hempDays.addEventListener('input', () => {
        if (hempDays.value === '' || !hempDays.validity.valid) return;
        const totalMinutes = Math.round(Number(hempDays.value) * 510);
        hempHours.value = String(Math.floor(totalMinutes / 60));
        hempMinutes.value = String(totalMinutes % 60);
    });
    const updateHempDays = () => {
        if (hempHours.value === '' || hempMinutes.value === '') return;
        hempDays.value = ((Number(hempHours.value) * 60 + Number(hempMinutes.value)) / 510).toFixed(1);
    };
    hempHours.addEventListener('input', updateHempDays);
    hempMinutes.addEventListener('input', updateHempDays);
    attendanceHempForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!attendanceHempForm.reportValidity()) return;
        const button = attendanceHempForm.querySelector('[type="submit"]');
        const body = new FormData(attendanceHempForm);
        body.set('hours', String(Number(attendanceHempForm.elements.hours.value)));
        body.set('minutes', String(Number(attendanceHempForm.elements.minutes.value)));
        body.set('reason', attendanceHempForm.elements.reason.value.trim());
        body.append('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_ajuste_hemp_octubre.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el ajuste.');
            window.location.reload();
        } catch (error) {
            Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    });
}

const earlyOvertimeToolbar = document.getElementById('reportEarlyOvertimeToolbar');
if (earlyOvertimeToolbar) {
    const checkboxes = [...document.querySelectorAll('.early-overtime-day')];
    const selectAll = document.getElementById('selectAllEarlyOvertime');
    const saveButton = document.getElementById('saveEarlyOvertimeSelection');
    const selectionStatus = document.getElementById('earlyOvertimeSelectionStatus');
    const selectedDays = () => checkboxes.filter((checkbox) => checkbox.checked);
    const dateLabel = (date) => `${date.slice(8, 10)}/${date.slice(5, 7)}/${date.slice(0, 4)}`;
    const refreshSelectAll = () => {
        const pendingChanges = selectedDays().length;
        if (selectAll) {
            selectAll.checked = checkboxes.length > 0 && checkboxes.every((checkbox) => checkbox.checked);
            selectAll.indeterminate = checkboxes.some((checkbox) => checkbox.checked) && !selectAll.checked;
            selectAll.disabled = checkboxes.length === 0;
        }
        saveButton.disabled = pendingChanges === 0;
        if (selectionStatus) {
            selectionStatus.textContent = checkboxes.length === 0
                ? 'No hay entradas anteriores al horario en este período; por eso no hay jornadas para seleccionar.'
                : pendingChanges === 0
                    ? `${checkboxes.length} jornada${checkboxes.length === 1 ? '' : 's'} elegible${checkboxes.length === 1 ? '' : 's'}. Marque las fechas que desea autorizar o retirar.`
                    : `${pendingChanges} cambio${pendingChanges === 1 ? '' : 's'} pendiente${pendingChanges === 1 ? '' : 's'} de guardar.`;
        }
    };
    selectAll?.addEventListener('change', () => {
        checkboxes.forEach((checkbox) => { checkbox.checked = selectAll.checked; });
        refreshSelectAll();
    });
    checkboxes.forEach((checkbox) => checkbox.addEventListener('change', refreshSelectAll));
    refreshSelectAll();
    saveButton.addEventListener('click', async () => {
        const changed = selectedDays();
        if (!changed.length) return;
        const toAuthorize = changed.filter((checkbox) => checkbox.dataset.authorized !== '1').map((checkbox) => checkbox.value);
        const toRevoke = changed.filter((checkbox) => checkbox.dataset.authorized === '1').map((checkbox) => checkbox.value);
        const lines = [];
        if (toAuthorize.length) lines.push(`Autorizar entrada anticipada: ${toAuthorize.map(dateLabel).join(', ')}.`);
        if (toRevoke.length) lines.push(`Retirar autorización: ${toRevoke.map(dateLabel).join(', ')}.`);
        lines.push('Solo las jornadas autorizadas contabilizarán el tiempo anterior a su horario de entrada. Las horas extra posteriores a la salida se calculan para todos.');
        const confirmation = await Swal.fire({
            icon: 'question',
            title: 'Confirmar horas extra de entrada',
            text: lines.join('\n\n'),
            showCancelButton: true,
            confirmButtonText: 'Guardar cambios',
            cancelButtonText: 'Revisar selección',
            confirmButtonColor: '#2563eb',
            customClass: { popup: 'report-early-overtime-confirmation' },
        });
        if (!confirmation.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', earlyOvertimeToolbar.dataset.workerId);
        body.append('date_from', earlyOvertimeToolbar.dataset.dateFrom);
        body.append('date_to', earlyOvertimeToolbar.dataset.dateTo);
        body.append('selected_dates', JSON.stringify(checkboxes.filter((checkbox) => (checkbox.dataset.authorized === '1') !== checkbox.checked).map((checkbox) => checkbox.value)));
        body.append('changed_dates', JSON.stringify(changed.map((checkbox) => checkbox.value)));
        saveButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_autorizaciones_horas_extra_entrada.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la selección.');
            await Swal.fire({ icon: 'success', title: 'Selección guardada', text: 'Las jornadas autorizadas quedaron registradas.', timer: 1800, showConfirmButton: false });
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la selección.', 'warning');
            refreshSelectAll();
        }
    });
}

const workedDoubleToolbar = document.getElementById('reportWorkedDoubleToolbar');
if (workedDoubleToolbar) {
    const checks = [...document.querySelectorAll('.worked-double-day')];
    const saveButton = document.getElementById('saveWorkedDoubleSelection');
    const status = document.getElementById('workedDoubleSelectionStatus');
    const pending = () => checks.filter(check => check.checked !== (check.dataset.saved === '1'));
    const refresh = () => {
        const changed = pending();
        saveButton.disabled = changed.length === 0;
        status.textContent = checks.length === 0
            ? 'No hay jornadas completas en esta página.'
            : changed.length === 0
                ? 'Marque o desmarque las fechas para aplicar o retirar la duplicación.'
                : `${changed.length} fecha${changed.length === 1 ? '' : 's'} pendiente${changed.length === 1 ? '' : 's'} de guardar.`;
    };
    checks.forEach(check => check.addEventListener('change', refresh));
    refresh();
    saveButton.addEventListener('click', async () => {
        const changed = pending();
        if (!changed.length) return;
        const enabled = changed.filter(check => check.checked).length;
        const disabled = changed.length - enabled;
        const confirmation = await Swal.fire({
            icon: 'question',
            title: 'Confirmar horas extras ×2',
            text: `Se duplicarán ${enabled} jornada(s) y se quitará la duplicación de ${disabled} jornada(s). La base son las horas extras calculadas de cada fecha; las horas trabajadas mantienen su valor original.`,
            showCancelButton: true,
            confirmButtonText: 'Guardar cambios',
            cancelButtonText: 'Seguir revisando',
            confirmButtonColor: '#15803d',
        });
        if (!confirmation.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', workedDoubleToolbar.dataset.workerId);
        body.append('month', workedDoubleToolbar.dataset.month);
        body.append('changes', JSON.stringify(changed.map(check => ({date: check.value, enabled: check.checked}))));
        saveButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_duplicacion_horas_trabajadas.php`, {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar la duplicación.');
            await Swal.fire({icon: 'success', title: 'Cambios guardados', text: 'Las horas extras del reporte se actualizaron.', timer: 1700, showConfirmButton: false});
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la duplicación.', 'warning');
            refresh();
        }
    });
}

const hourAdjustmentToolbar = document.getElementById('reportHourAdjustmentToolbar');
if (hourAdjustmentToolbar) {
    const checks = [...document.querySelectorAll('.hour-adjustment-day')];
    const button = document.getElementById('saveHourAdjustment');
    const status = document.getElementById('hourAdjustmentStatus');
    const pending = () => checks.filter(check => check.checked !== (check.dataset.saved === '1'));
    const refresh = () => {
        const count = pending().length;
        button.disabled = count === 0;
        status.textContent = count ? `${count} fecha(s) pendiente(s) de guardar.` : 'Marque las fechas a las que desea agregar una hora y guarde los cambios.';
    };
    checks.forEach(check => check.addEventListener('change', refresh));
    refresh();
    button.addEventListener('click', async () => {
        const changes = pending().map(check => ({date: check.value, enabled: check.checked}));
        if (!changes.length) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', hourAdjustmentToolbar.dataset.workerId);
        body.append('month', hourAdjustmentToolbar.dataset.month);
        body.append('changes', JSON.stringify(changes));
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_ajuste_horas_trabajadas.php`, {method: 'POST', body});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el ajuste.');
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar el ajuste.', 'warning');
            refresh();
        }
    });
}

// Copia visual de la cabecera: acompaña al scroll de la página y al horizontal de la tabla.
(() => {
    const wrapper = document.querySelector('.attendance-daily-scroll');
    const table = wrapper?.querySelector('.attendance-daily-grid');
    const header = table?.tHead;
    if (!wrapper || !table || !header) return;
    const floating = document.createElement('div');
    floating.className = 'attendance-daily-floating-header';
    floating.setAttribute('aria-hidden', 'true');
    floating.hidden = true;
    const clone = document.createElement('table');
    clone.className = table.className;
    const columns = document.createElement('colgroup');
    const originalCells = [...header.querySelectorAll('th')];
    originalCells.forEach(() => columns.append(document.createElement('col')));
    clone.append(columns, header.cloneNode(true));
    floating.append(clone);
    document.body.append(floating);
    let scheduled = false;
    const update = () => {
        scheduled = false;
        const box = wrapper.getBoundingClientRect();
        const tableBox = table.getBoundingClientRect();
        const original = header.getBoundingClientRect();
        const left = Math.max(0, box.left, tableBox.left);
        const right = Math.min(window.innerWidth, box.right);
        const visible = original.top < 0 && box.bottom > original.height && right > left;
        floating.hidden = !visible;
        if (!visible) return;
        floating.style.left = `${left}px`;
        floating.style.width = `${right - left}px`;
        clone.style.width = `${tableBox.width}px`;
        clone.style.transform = `translateX(${tableBox.left - left}px)`;
        originalCells.forEach((cell, index) => { columns.children[index].style.width = `${cell.getBoundingClientRect().width}px`; });
    };
    const schedule = () => { if (!scheduled) { scheduled = true; requestAnimationFrame(update); } };
    window.addEventListener('scroll', schedule, {passive: true});
    window.addEventListener('resize', schedule, {passive: true});
    wrapper.addEventListener('scroll', schedule, {passive: true});
    if (window.ResizeObserver) new ResizeObserver(schedule).observe(table);
    schedule();
})();

const attendanceReportNoteForm = document.getElementById('attendanceReportNoteForm');
if (attendanceReportNoteForm) {
    attendanceReportNoteForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = attendanceReportNoteForm.querySelector('button[type="submit"]');
        const body = new FormData(attendanceReportNoteForm);
        body.append('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(`${window.APP_URL}/servicios/control_personal/guardar_observacion_reporte_asistencia.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la observación.');
            await Swal.fire({ icon: 'success', title: 'Observación guardada', text: 'También se mostrará en el PDF.', timer: 1600, showConfirmButton: false });
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la observación.', 'warning');
        } finally {
            button.disabled = false;
        }
    });
}
document.querySelectorAll('.js-close-attendance-month').forEach((button) => {
    button.addEventListener('click', async () => {
        const role = button.dataset.role === 'administrador' ? 'administrador' : 'trabajador';
        const confirmed = await Swal.fire({
            icon: 'warning',
            title: `Cerrar como ${role}`,
            text: `Se registrará su conformidad para el mes ${button.dataset.month}. Si luego se corrige el reporte o ambos acuerdan reabrirlo, será necesario cerrarlo nuevamente.`,
            showCancelButton: true,
            confirmButtonText: 'Sí, cerrar mi parte',
            cancelButtonText: 'Cancelar',
        });
        if (!confirmed.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', button.dataset.workerId);
        body.append('month', button.dataset.month);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/cerrar_reporte_asistencia_mensual.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo cerrar el reporte.');
            await Swal.fire('Cierre registrado', data.message, 'success');
            window.location.reload();
        } catch (error) {
            button.disabled = false;
            Swal.fire('Atención', error.message || 'No se pudo cerrar el reporte.', 'warning');
        }
    });
});
document.querySelectorAll('.js-reopen-attendance-month').forEach((button) => {
    button.addEventListener('click', async () => {
        const requesting = button.dataset.action === 'request';
        const confirmation = await Swal.fire(requesting ? {
            icon: 'question', title: 'Solicitar reapertura',
            text: 'El reporte seguirá cerrado hasta que el trabajador acepte. Indique el motivo de la solicitud.',
            input: 'textarea', inputPlaceholder: 'Motivo de la reapertura', inputAttributes: { maxlength: '500' },
            inputValidator: (value) => value.trim() ? undefined : 'Indique el motivo.',
            showCancelButton: true, confirmButtonText: 'Enviar solicitud', cancelButtonText: 'Cancelar'
        } : {
            icon: 'warning', title: 'Aceptar reapertura',
            text: `El reporte de ${button.dataset.month} volverá a estar abierto y ambos deberán cerrarlo nuevamente.`,
            showCancelButton: true, confirmButtonText: 'Aceptar reapertura', cancelButtonText: 'Cancelar'
        });
        if (!confirmation.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', button.dataset.workerId);
        body.append('month', button.dataset.month);
        body.append('action', requesting ? 'request' : 'approve');
        if (requesting) body.append('reason', confirmation.value.trim());
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/reabrir_reporte_asistencia_mensual.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo tramitar la reapertura.');
            await Swal.fire('Reapertura', data.message, 'success');
            window.location.reload();
        } catch (error) {
            button.disabled = false;
            Swal.fire('Atención', error.message || 'Inténtelo nuevamente.', 'warning');
        }
    });
});
let currentWorkerId = null;
let currentPositionId = null;
let requirementModal = null;
let readOnlyMode = false;
let canObserveCurrentRequirement = true;
let currentWorkerPositions = [];
let replicateRequirementModal = null;
let replicateAllRequirementsModal = null;
let replicateAllExistingPairs = new Set();
let requirementRows = [];
let requirementSearchTerm = '';
let requirementFolders = [];
let openRequirementFolders = new Set();
let requirementSeparators = [];
let separatorPlacementId = null;
let selectedSeparatorSlots = new Set();

function localDateValue(date = new Date()) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return year + '-' + month + '-' + day;
}

function documentAttachmentHeader(row) {
    const path = String(row?.archivo_path || '');
    const fileName = String(row?.archivo_nombre_original || path || 'archivo');
    const isImage = /\.(?:jpe?g|png|webp)$/i.test(fileName);
    const preview = isImage
        ? `<a class="requirement-image-preview" target="_blank" href="${BASE_URL}/${path}"><img src="${BASE_URL}/${path}" alt="Vista previa del adjunto"></a>`
        : '';
    const icon = isImage ? 'fa-file-image text-primary' : 'fa-file-pdf text-danger';
    return `${preview}<i class="fa-solid ${icon} me-2"></i><strong>${escapeHtml(fileName)}</strong>`;
}

function initAttendanceMatrixDetail() {
    const modalElement = document.getElementById('attendanceMatrixDetailModal');
    if (!modalElement) return;

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const laborRegimeForm = document.getElementById('attendanceLaborRegimeForm');
    const laborRegimeSelect = document.getElementById('matrixLaborRegime');
    const laborRegimeReason = document.getElementById('matrixLaborReason');
    let manualInitialSnapshot = '';
    let pendingRegimeChange = null;
    let pairRequestSequence = 0;
    const updateManualFieldHighlights = (pair = null) => {
        document.querySelectorAll('#attendanceManualCorrectionForm .manual-field-highlight').forEach(node => node.classList.remove('manual-field-highlight'));
        let records;
        try { records = JSON.parse(manualForm?._viewedCell?.dataset.fieldHighlights || 'null'); } catch (_) { return; }
        const info = Array.isArray(records) ? records.find(item => Number(item.entry_id) === Number(pair?.entry_mark_id)) : records;
        const daily = Array.isArray(records) ? records.find(item => Number(item.entry_id) === 0) : null;
        if (!pair) return;
        const ids = {entry_time:['matrixManualEntry'], exit_time:['matrixManualExit'], entry_location:['matrixManualEntryLocation'], exit_location:['matrixManualExitLocation'], exit_date:['matrixManualExitDay','matrixManualExitDate'], schedule:['matrixManualScheduleSelect'], project:['matrixManualProject']};
        [...(info?.fields || []), ...(daily?.fields || [])].forEach(field => (ids[field] || []).forEach(id => document.getElementById(id)?.closest('.attendance-mark-input, .attendance-manual-schedule')?.classList.add('manual-field-highlight')));
    };
    const manualSnapshot = () => Array.from(document.getElementById('attendanceManualCorrectionForm')?.elements || [])
        .filter((control) => control.matches('input, select, textarea') && !['worker_id', 'mark_date'].includes(control.name) && control.id !== 'matrixDayType')
        .map((control) => [control.id || control.name, control.value, control.checked, control.disabled]);
    const fields = {
        date: document.getElementById('matrixDetailDate'),
        worker: document.getElementById('matrixDetailWorker'),
        company: document.getElementById('matrixDetailCompany'),
        badge: document.getElementById('matrixDetailBadge'),
        status: document.getElementById('matrixDetailStatus'),
        entry: document.getElementById('matrixDetailEntry'),
        exit: document.getElementById('matrixDetailExit'),
        entryLocation: document.getElementById('matrixDetailEntryLocation'),
        exitLocation: document.getElementById('matrixDetailExitLocation'),
        entrySource: document.getElementById('matrixDetailEntrySource'),
        exitSource: document.getElementById('matrixDetailExitSource'),
        incidents: document.getElementById('matrixDetailIncidents'),
        manualWorkerId: document.getElementById('matrixManualWorkerId'),
        manualDate: document.getElementById('matrixManualDate'),
        manualEntry: document.getElementById('matrixManualEntry'),
        manualExit: document.getElementById('matrixManualExit'),
        manualPairWrap: document.getElementById('matrixManualPairWrap'),
        manualPair: document.getElementById('matrixManualPair'),
        manualEntryMarkId: document.getElementById('matrixManualEntryMarkId'),
        manualExitMarkId: document.getElementById('matrixManualExitMarkId'),
        manualSchedule: document.getElementById('matrixManualSchedule'),
        manualScheduleSelect: document.getElementById('matrixManualScheduleSelect'),
        manualScheduleEditor: document.getElementById('matrixManualScheduleEditor'),
        permitScheduleEdit: document.getElementById('matrixPermitScheduleEdit'),
        manualResultPunctual: document.getElementById('matrixManualResultPunctual'),
        manualResultLate: document.getElementById('matrixManualResultLate'),
        manualResultAbsent: document.getElementById('matrixManualResultAbsent'),
        dayType: document.getElementById('matrixDayType'),
        dayTypeSection: document.getElementById('matrixDayTypeSection'),
        dayTypeHint: document.getElementById('matrixDayTypeHint'),
        manualCalendarType: document.getElementById('matrixManualCalendarType'),
        manualCalendarSection: document.getElementById('matrixManualCalendarSection'),
        holidayInfoButton: document.getElementById('matrixHolidayInfoButton'),
        holidayDoubleWrap: document.getElementById('matrixHolidayDoubleWrap'),
        holidayDoubleEnabled: document.getElementById('matrixHolidayDoubleEnabled'),
        holidayDoubleLabel: document.getElementById('matrixHolidayDoubleLabel'),
        manualRestKind: document.getElementById('matrixManualRestKind'),
        manualRestKindField: document.getElementById('matrixManualRestKindField'),
        manualEntryLocation: document.getElementById('matrixManualEntryLocation'),
        manualExitLocation: document.getElementById('matrixManualExitLocation'),
        manualProject: document.getElementById('matrixManualProject'),
        manualReason: document.getElementById('matrixManualReason'),
        manualAudit: document.getElementById('matrixManualAudit'),
        manualAuditUser: document.getElementById('matrixManualAuditUser'),
        manualAuditDate: document.getElementById('matrixManualAuditDate'),
        manualAuditReason: document.getElementById('matrixManualAuditReason'),
        manualLocked: document.getElementById('matrixManualLocked'),
        manualLockedMessage: document.getElementById('matrixManualLockedMessage'),
        adminMarkOpen: document.getElementById('matrixAdminMarkOpen'),
        addSegmentOpen: document.getElementById('matrixAddSegmentOpen'),
        permitExitEdit: document.getElementById('matrixPermitExitEdit'),
        allowTodayExit: document.getElementById('matrixAllowTodayExit')
    };
    const adminMarkModalElement = document.getElementById('attendanceAdminMarkModal');
    const adminMarkForm = document.getElementById('attendanceAdminMarkForm');
    const adminLaborRegime = document.getElementById('adminMarkLaborRegime');
    const adminLaborReason = document.getElementById('adminMarkLaborReason');
    const syncAdminLaborRegime = () => {
        if (!adminLaborRegime || !adminLaborReason) return;
        const previous = fields.adminMarkOpen?._selectedCell?.dataset.laborRegime === '21x7' ? '21x7' : 'regular';
        const changed = adminLaborRegime.value !== previous;
        document.getElementById('adminMarkLaborReasonGroup')?.classList.toggle('d-none', !changed);
        adminLaborReason.required = changed;
        if (!changed) adminLaborReason.value = '';
    };
    adminLaborRegime?.addEventListener('change', syncAdminLaborRegime);
    const syncAdminMarkResult = () => {
        if (!adminMarkForm) return;
        const typeField = document.getElementById('adminMarkType');
        const isExit = typeField.value === 'salida';
        const absent = !isExit && adminMarkForm.querySelector('[name="attendance_result"]:checked')?.value === 'falta';
        const resultGroup = document.getElementById('adminMarkResultGroup');
        resultGroup.classList.toggle('d-none', isExit);
        resultGroup.querySelectorAll('input').forEach((input) => { input.disabled = isExit; });
        typeField.closest('.mb-3').classList.toggle('d-none', absent);
        typeField.disabled = absent;
        ['adminMarkTime', 'adminMarkSchedule', 'adminMarkLocation', 'adminMarkProject'].forEach((id) => {
            const control = document.getElementById(id);
            control.closest('.col-sm-6').classList.toggle('d-none', absent);
            control.disabled = absent;
        });
        ['adminMarkSchedule', 'adminMarkLocation', 'adminMarkProject'].forEach((id) => {
            const control = document.getElementById(id);
            if (window.jQuery && jQuery.fn.select2 && jQuery(control).hasClass('select2-hidden-accessible')) {
                jQuery(control).trigger('change.select2');
            }
        });
        document.getElementById('adminMarkResultHelp').classList.toggle('d-none', !absent);
        adminMarkForm.querySelector('button[type="submit"]').textContent = absent ? 'Registrar falta' : 'Guardar marcación';
    };
    adminMarkForm?.addEventListener('change', (event) => {
        if (event.target.matches('[name="attendance_result"], #adminMarkType')) syncAdminMarkResult();
    });
    if (fields.adminMarkOpen && adminMarkModalElement && fields.adminMarkOpen.dataset.bound !== '1') {
        fields.adminMarkOpen.dataset.bound = '1';
        fields.adminMarkOpen.addEventListener('click', async () => {
            const cell = fields.adminMarkOpen._selectedCell;
            if (!cell || cell.dataset.manualLock !== 'today') return;
            fields.adminMarkOpen.disabled = true;
            try {
                const locationField = document.getElementById('adminMarkLocation');
                const contextResponse = await fetch(`${window.APP_URL}/servicios/control_personal/contexto_marcacion.php?worker_id=${encodeURIComponent(cell.dataset.workerId || '')}`, { cache: 'no-store' });
                const context = await contextResponse.json();
                if (!contextResponse.ok || !context.ok) throw new Error(context.message || 'No se pudo consultar el estado de la jornada.');
                const hasOpen = !!context.has_open_segment;
                const typeField = document.getElementById('adminMarkType');
                typeField.querySelector('[value="entrada"]').disabled = hasOpen;
                typeField.querySelector('[value="salida"]').disabled = !hasOpen;
                typeField.value = hasOpen ? 'salida' : 'entrada';
                document.getElementById('adminMarkWorkerId').value = cell.dataset.workerId || '';
                const locationsResponse = await fetch(`${window.APP_URL}/servicios/control_personal/listar_lugares_marcacion_trabajador.php?worker_id=${encodeURIComponent(cell.dataset.workerId || '')}`);
                const locationsData = await locationsResponse.json();
                if (!locationsResponse.ok || !locationsData.ok) throw new Error(locationsData.message || 'No se pudieron cargar los lugares autorizados.');
                if (!locationsData.locations.length) throw new Error('Este trabajador no tiene lugares de marcación autorizados. Asígnele uno en Lugares de marcación.');
                const allowedLocationIds = new Set(locationsData.locations.map((location) => String(location.id)));
                locationField.replaceChildren(new Option('Seleccione un lugar', ''));
                locationsData.locations.forEach((location) => {
                    locationField.add(new Option(location.name, String(location.id)));
                });
                document.getElementById('adminMarkDate').value = cell.dataset.dateIso || '';
                document.getElementById('adminMarkWorkerLabel').textContent = `${cell.dataset.worker || ''} · ${cell.dataset.date || ''}`;
                document.getElementById('adminMarkClosedReportWarning')?.classList.toggle('d-none', cell.dataset.reportSigned !== '1');
                document.getElementById('adminMarkTime').value = new Date().toTimeString().slice(0, 5);
                document.getElementById('adminMarkSchedule').value = context.defaults?.schedule_id || cell.dataset.scheduleId || '';
                const suggestedLocationId = String(context.defaults?.location_id || '');
                locationField.value = allowedLocationIds.has(suggestedLocationId) ? suggestedLocationId : '';
                const assignmentProjectId = cell.dataset.assigned === '1' ? (cell.dataset.assignmentProjectId || '') : '';
                document.getElementById('adminMarkProject').value = context.defaults?.project_id || assignmentProjectId;
                document.getElementById('adminMarkReason').value = '';
                adminLaborRegime.value = cell.dataset.laborRegime === '21x7' ? '21x7' : 'regular';
                adminLaborReason.value = '';
                syncAdminLaborRegime();
                adminMarkForm.querySelector('[name="attendance_result"][value="puntual"]').checked = true;
                syncAdminMarkResult();
                document.getElementById('adminMarkStatus').innerHTML = `<span class="badge ${hasOpen ? 'text-bg-primary' : 'text-bg-secondary'}">${hasOpen ? 'Entrada abierta' : 'Puede registrar una entrada'}</span>`;
                modalElement.addEventListener('hidden.bs.modal', () => bootstrap.Modal.getOrCreateInstance(adminMarkModalElement).show(), { once: true });
                modal.hide();
            } catch (error) {
                Swal.fire('No se pudo abrir', error.message || 'Inténtelo nuevamente.', 'warning');
            } finally {
                fields.adminMarkOpen.disabled = false;
            }
        });
    }
    if (adminMarkForm && adminMarkForm.dataset.bound !== '1') {
        adminMarkForm.dataset.bound = '1';
        adminMarkForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!adminMarkForm.reportValidity()) return;
            const button = adminMarkForm.querySelector('button[type="submit"]');
            const body = new FormData(adminMarkForm);
            const previousRegime = fields.adminMarkOpen?._selectedCell?.dataset.laborRegime === '21x7' ? '21x7' : 'regular';
            if (adminLaborRegime?.value === previousRegime) {
                body.delete('labor_regime');
                body.delete('labor_reason');
            }
            body.append('csrf_token', csrf);
            button.disabled = true;
            try {
                const response = await fetch(`${window.APP_URL}/servicios/control_personal/registrar_marcacion_administrativa.php`, { method: 'POST', body });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo registrar la marcación.');
                await Swal.fire(data.status === 'falta' ? 'Falta registrada' : 'Marcación registrada', data.message, 'success');
                window.location.reload();
            } catch (error) {
                Swal.fire('No se pudo registrar', error.message || 'Inténtelo nuevamente.', 'warning');
                button.disabled = false;
            }
        });
    }

    const addSegmentElement = document.getElementById('attendanceAddSegmentModal');
    const addSegmentForm = document.getElementById('attendanceAddSegmentForm');
    const addSegmentModal = addSegmentElement ? bootstrap.Modal.getOrCreateInstance(addSegmentElement) : null;
    fields.addSegmentOpen?.addEventListener('click', () => {
        const cell = fields.addSegmentOpen._selectedCell;
        if (!cell || !addSegmentForm || !addSegmentModal) return;
        addSegmentForm.reset();
        document.getElementById('addSegmentWorkerId').value = cell.dataset.workerId || '';
        document.getElementById('addSegmentWorkDate').value = cell.dataset.dateIso || '';
        document.getElementById('addSegmentWorkerLabel').textContent = `${cell.dataset.worker || ''} · ${cell.dataset.date || ''}`;
        document.getElementById('addSegmentSchedule').value = cell.dataset.markedScheduleId || cell.dataset.scheduleId || '';
        document.getElementById('addSegmentEntryLocation').value = cell.dataset.entryLocationId || '';
        document.getElementById('addSegmentExitLocation').value = cell.dataset.exitLocationId || '';
        document.getElementById('addSegmentProject').value = cell.dataset.markedProjectId || '';
        document.getElementById('addSegmentClosedReportWarning')?.classList.toggle('d-none', cell.dataset.reportSigned !== '1');
        modalElement.addEventListener('hidden.bs.modal', () => addSegmentModal.show(), { once: true });
        modal.hide();
    });
    addSegmentForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!addSegmentForm.reportValidity()) return;
        const button = addSegmentForm.querySelector('button[type="submit"]');
        const body = new FormData(addSegmentForm);
        body.append('csrf_token', csrf);
        button.disabled = true;
        try {
            const response = await fetch(`${window.APP_URL}/servicios/control_personal/agregar_tramo_manual.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo registrar el nuevo tramo.');
            localStorage.setItem('attendance-marks-updated-at', String(Date.now()));
            await Swal.fire('Tramo registrado', data.message, 'success');
            window.location.reload();
        } catch (error) {
            Swal.fire('No se pudo registrar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    });

    const syncManualLocationRequirements = () => {
        const absent = fields.manualResultAbsent?.checked;
        if (fields.manualEntryLocation) fields.manualEntryLocation.setAttribute('aria-required', String(!absent && !!fields.manualEntry?.value));
        if (fields.manualExitLocation) fields.manualExitLocation.setAttribute('aria-required', String(!absent && !!fields.manualExit?.value));
    };
    const setManualAbsenceMode = (isAbsent) => {
        modalElement.querySelectorAll('.attendance-mark-input').forEach((container) => {
            container.classList.toggle('attendance-mark-input-disabled', isAbsent);
            container.querySelectorAll('input, select').forEach((control) => { control.disabled = isAbsent; });
        });
        syncManualLocationRequirements();
        [fields.manualEntryLocation, fields.manualExitLocation, fields.manualProject].forEach((select) => {
            if (select && window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) jQuery(select).trigger('change.select2');
        });
        if (isAbsent) setScheduleEditing(false, fields.adminMarkOpen?._selectedCell);
        const cell = fields.adminMarkOpen?._selectedCell;
        fields.permitScheduleEdit?.classList.toggle('d-none', isAbsent || !(Number(cell?.dataset.markedScheduleId) || Number(cell?.dataset.scheduleId)) || cell.dataset.manualEnabled !== '1');
    };
    const isCalendarWithMarks = (type) => ['holiday', 'non_working'].includes(type);
    const calendarCorrectionCell = () => fields.manualCalendarType?.value === 'non_working'
        ? manualForm?._viewedCell : fields.adminMarkOpen?._selectedCell;
    const isHolidayAttendanceCorrection = () => {
        return fields.manualCalendarType?.value === 'holiday'
            && (fields.manualResultPunctual?.checked || fields.manualResultLate?.checked);
    };
    const syncManualCalendarMode = () => {
        const type = fields.manualCalendarType?.value || '';
        if (type && fields.manualResultAbsent?.checked) fields.manualResultAbsent.checked = false;
        const selectedCell = fields.adminMarkOpen?._selectedCell;
        const allowsMarks = isCalendarWithMarks(type);
        const calendarCell = calendarCorrectionCell();
        const showCalendar = selectedCell?.dataset.manualEnabled === '1';
        fields.manualCalendarSection?.classList.toggle('d-none', !showCalendar);
        fields.holidayInfoButton?.classList.toggle('d-none', !allowsMarks);
        fields.holidayDoubleWrap?.classList.toggle('d-none', !allowsMarks);
        if (fields.holidayDoubleEnabled) {
            fields.holidayDoubleEnabled.disabled = !allowsMarks || selectedCell?.dataset.manualEnabled !== '1';
            fields.holidayDoubleWrap.title = calendarCell?.dataset.calendarType === type
                && (type === 'holiday' || calendarCell?.dataset.nonWorkingEditable === '1')
                ? 'Se guarda al cambiar el interruptor.'
                : 'Se guardará junto con la corrección.';
            fields.holidayDoubleLabel.textContent = fields.holidayDoubleEnabled.checked ? 'Duplicar horas' : 'Sin duplicar';
        }
        const nonWorkingHint = document.getElementById('matrixNonWorkingHint');
        nonWorkingHint?.classList.toggle('d-none', type !== 'non_working');
        document.getElementById('matrixCalendarHint')?.classList.toggle('d-none', type === 'non_working');
        const isCalendar = type !== '' && !isHolidayAttendanceCorrection();
        const isRest = type === 'rest';
        fields.manualRestKindField?.classList.toggle('d-none', !isRest);
        if (fields.manualRestKind) {
            fields.manualRestKind.disabled = !isRest;
            fields.manualRestKind.required = isRest;
            if (!isRest) fields.manualRestKind.value = '';
        }
        modalElement.querySelectorAll('.attendance-result-choice input').forEach((input) => {
            input.required = !isCalendar;
        });
        const hideMarkFields = isCalendar && !allowsMarks;
        if (hideMarkFields) {
            modalElement.querySelectorAll('.attendance-mark-input input, .attendance-mark-input select').forEach((input) => { input.disabled = true; });
            if (fields.manualScheduleSelect) fields.manualScheduleSelect.disabled = true;
            fields.permitScheduleEdit?.classList.add('d-none');
            fields.permitExitEdit?.classList.add('d-none');
        } else {
            setManualAbsenceMode(!!fields.manualResultAbsent?.checked);
            syncTodayEditFields(fields.adminMarkOpen?._selectedCell);
        }
        modalElement.querySelector('.attendance-manual-fields')?.classList.toggle('d-none', hideMarkFields);
    };
    const syncTodayEditFields = (cell) => {
        const sameDayEdit = cell?.dataset.manualLock === 'today' && cell.dataset.manualEnabled === '1';
        [[fields.manualEntry, fields.manualEntryLocation, cell?.dataset.entry], [fields.manualExit, fields.manualExitLocation, cell?.dataset.exit]].forEach(([timeField, locationField, existingTime]) => {
            const isExit = timeField === fields.manualExit;
            const unavailable = fields.manualResultAbsent?.checked || (sameDayEdit && (isExit ? fields.allowTodayExit?.value !== '1' : (!existingTime || existingTime === '-')));
            timeField.disabled = unavailable;
            locationField.disabled = unavailable;
            timeField.closest('.attendance-mark-input').classList.toggle('attendance-mark-input-disabled', unavailable);
            locationField.closest('.attendance-mark-input').classList.toggle('attendance-mark-input-disabled', unavailable);
        });
        syncManualLocationRequirements();
    };
    fields.permitExitEdit?.addEventListener('click', () => {
        const cell = fields.adminMarkOpen?._selectedCell;
        if (!cell || cell.dataset.manualLock !== 'today' || cell.dataset.entry === '-') return;
        const editing = fields.allowTodayExit.value === '1';
        fields.allowTodayExit.value = editing ? '0' : '1';
        if (editing) {
            fields.manualExit.value = cell.dataset.exit && cell.dataset.exit !== '-' ? cell.dataset.exit : '';
            fields.manualExitLocation.value = cell.dataset.exitLocationId || '';
            if (window.jQuery && jQuery.fn.select2 && jQuery(fields.manualExitLocation).hasClass('select2-hidden-accessible')) {
                jQuery(fields.manualExitLocation).trigger('change.select2');
            }
        }
        fields.permitExitEdit.classList.toggle('btn-outline-danger', !editing);
        fields.permitExitEdit.classList.toggle('btn-outline-primary', editing);
        fields.permitExitEdit.innerHTML = editing
            ? '<i class="fa-solid fa-pen me-1"></i>Permitir editar'
            : '<i class="fa-solid fa-xmark me-1"></i>Cancelar edición';
        syncTodayEditFields(cell);
        if (!editing) fields.manualExit.focus();
    });
    const setScheduleEditing = (editing, cell) => {
        fields.manualScheduleEditor?.classList.toggle('d-none', !editing);
        fields.manualSchedule?.classList.toggle('d-none', editing);
        if (fields.manualScheduleSelect) {
            fields.manualScheduleSelect.disabled = !editing;
            if (!editing) fields.manualScheduleSelect.value = Number(cell?.dataset.markedScheduleId) > 0 ? cell.dataset.markedScheduleId : (cell?.dataset.scheduleId || '');
            if (window.jQuery && jQuery.fn.select2 && jQuery(fields.manualScheduleSelect).hasClass('select2-hidden-accessible')) {
                jQuery(fields.manualScheduleSelect).trigger('change.select2');
            }
        }
        if (fields.permitScheduleEdit) fields.permitScheduleEdit.innerHTML = editing
            ? '<i class="fa-solid fa-xmark me-1"></i>Cancelar edición'
            : '<i class="fa-solid fa-pen me-1"></i>Permitir editar';
    };
    fields.permitScheduleEdit?.addEventListener('click', () => {
        const cell = fields.adminMarkOpen?._selectedCell;
        if (!cell) return;
        setScheduleEditing(fields.manualScheduleSelect.disabled, cell);
    });
    const loadCorrectionPairs = async (cell, selectedEntryId = 0) => {
        const requestId = ++pairRequestSequence;
        if (manualForm) manualForm.dataset.pairsReady = '0';
        fields.manualEntryMarkId.value = '';
        fields.manualExitMarkId.value = '';
        const exitDay = document.getElementById('matrixManualExitDay');
        const exitDate = document.getElementById('matrixManualExitDate');
        const exitDateWrap = document.getElementById('matrixManualExitDateWrap');
        if (exitDate) { exitDate.disabled = true; exitDate.value = ''; }
        exitDateWrap?.classList.add('d-none');
        if (exitDay) { exitDay.disabled = false; exitDay.parentElement.classList.remove('d-none'); }
        if (exitDay) exitDay.value = '0';
        fields.manualPairWrap.classList.add('d-none');
        fields.manualPair.replaceChildren();
        if (cell.dataset.manualEnabled !== '1') return;
        try {
            const url = `${window.APP_URL}/servicios/control_personal/listar_tramos_correccion.php?worker_id=${encodeURIComponent(cell.dataset.workerId)}&mark_date=${encodeURIComponent(cell.dataset.dateIso)}`;
            const response = await fetch(url, { cache: 'no-store' });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron cargar los tramos.');
            if (requestId !== pairRequestSequence) return;
            const pairs = data.pairs || [];
            if (!pairs.length) {
                if (manualForm) manualForm.dataset.pairsReady = '1';
                manualInitialSnapshot = JSON.stringify(manualSnapshot()); return;
            }
            pairs.forEach((pair, index) => fields.manualPair.add(new Option(
                `Tramo ${index + 1}: ${pair.entry_time} (${(pair.entry_date || '').split('-').reverse().join('/')}) → ${pair.exit_time || 'sin salida'}${pair.exit_date ? ` (${pair.exit_date.split('-').reverse().join('/')})` : ''}`,
                String(index))));
            const selectedIndex = pairs.findIndex((pair) => Number(pair.entry_mark_id) === Number(selectedEntryId));
            if (selectedIndex >= 0) fields.manualPair.value = String(selectedIndex);
            // Una sola pareja también puede cruzar de fecha: mostrar esa información.
            fields.manualPair.disabled = false;
            fields.manualPairWrap.classList.toggle('d-none', pairs.length < 2 && !pairs.some((pair) => pair.exit_next_day));
            const applyPair = () => {
                const pair = pairs[Number(fields.manualPair.value)] || pairs[0];
                fields.manualEntryMarkId.value = String(pair.entry_mark_id);
                fields.manualExitMarkId.value = pair.exit_mark_id ? String(pair.exit_mark_id) : '';
                const viewedDate = manualForm?._viewedCell?.dataset.dateIso || cell.dataset.dateIso;
                const continuedEntry = !!pair.entry_date && pair.entry_date < viewedDate;
                const continuationNotice = document.getElementById('matrixContinuedSegmentNotice');
                if (continuationNotice) {
                    continuationNotice.classList.toggle('d-none', !continuedEntry);
                    continuationNotice.replaceChildren();
                    if (continuedEntry) {
                        let displayedPairs = [];
                        try { displayedPairs = JSON.parse(manualForm?._viewedCell?.dataset.segmentPairs || '[]'); } catch (_) { /* Sin detalle disponible. */ }
                        const displayedPair = displayedPairs.find(item => Number(item.entry_mark_id) === Number(pair.entry_mark_id));
                        const visibleStart = displayedPair?.visible_start || viewedDate;
                        const startLine = document.createElement('div');
                        startLine.textContent = `Este tramo comenzó: ${visibleStart.split('-').reverse().join('/')}.`;
                        const endLine = document.createElement('div');
                        endLine.textContent = pair.exit_mark_id && pair.exit_date
                            ? `Este tramo finalizó el ${pair.exit_date.split('-').reverse().join('/')} a las ${pair.exit_time}.`
                            : 'Este tramo aún no tiene salida registrada.';
                        continuationNotice.append(startLine, endLine);
                    }
                }
                fields.manualEntry.dataset.actualTime = pair.entry_time || '';
                fields.manualEntry.value = continuedEntry ? '00:00' : (pair.entry_time || '');
                fields.manualEntry.readOnly = continuedEntry;
                fields.manualEntry.title = continuedEntry ? 'Inicio de esta fecha; la entrada real pertenece a un día anterior.' : '';
                const continuedExit = !!pair.exit_date && pair.exit_date > viewedDate;
                fields.manualExit.dataset.actualTime = pair.exit_time || '';
                fields.manualExit.type = continuedExit ? 'text' : 'time';
                fields.manualExit.value = continuedExit ? '24:00' : (pair.exit_time || '');
                fields.manualExit.readOnly = continuedExit;
                fields.manualExit.title = continuedExit ? 'Fin de esta fecha; la salida real pertenece a un día posterior.' : '';
                if (exitDay) exitDay.value = pair.exit_mark_id && pair.exit_next_day ? '1' : '0';
                const tomorrow = new Date(`${pair.entry_date}T12:00:00`);
                tomorrow.setDate(tomorrow.getDate() + 1);
                const multiDay = !!pair.exit_date && new Date(`${pair.exit_date}T12:00:00`) > tomorrow;
                if (exitDay) { exitDay.disabled = multiDay; exitDay.parentElement.classList.toggle('d-none', multiDay); }
                if (exitDate) {
                    exitDate.disabled = !multiDay;
                    exitDate.value = multiDay ? pair.exit_date : '';
                    exitDate.min = pair.entry_date || cell.dataset.dateIso;
                }
                exitDateWrap?.classList.toggle('d-none', !multiDay);
                fields.manualEntryLocation.value = String(pair.entry_location_id || '');
                fields.manualExitLocation.value = String(pair.exit_location_id || '');
                const dayProject = manualForm?._viewedCell?.dataset.dailyProjectId;
                let displayedProjectPairs = [];
                try { displayedProjectPairs = JSON.parse(manualForm?._viewedCell?.dataset.segmentPairs || '[]'); } catch (_) { /* Sin corrección por tramo. */ }
                const displayedProjectPair = displayedProjectPairs.find(item => Number(item.entry_mark_id) === Number(pair.entry_mark_id));
                fields.manualProject.value = displayedProjectPair?.project_corrected
                    ? String(displayedProjectPair.entry_project_id || '')
                    : dayProject !== undefined && dayProject !== ''
                    ? (dayProject === '0' ? '' : dayProject)
                    : String(pair.project_id || '');
                const fullDate = (date) => (date || '').split('-').reverse().join('/');
                fields.entry.textContent = `${pair.entry_time || '-'} · ${fullDate(pair.entry_date)}`;
                fields.exit.textContent = pair.exit_time ? `${pair.exit_time} · ${fullDate(pair.exit_date)}` : 'Sin salida registrada';
                fields.entryLocation.textContent = fields.manualEntryLocation.selectedOptions[0]?.textContent || '-';
                fields.exitLocation.textContent = fields.manualExitLocation.selectedOptions[0]?.textContent || '-';
                if (fields.manualScheduleSelect && fields.manualScheduleSelect.disabled) {
                    fields.manualScheduleSelect.value = String(pair.schedule_id || '');
                }
                [fields.manualEntryLocation, fields.manualExitLocation, fields.manualProject].forEach((select) => {
                    if (window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) jQuery(select).trigger('change.select2');
                });
                syncManualLocationRequirements();
                if (manualForm) manualForm.dataset.pairsReady = '1';
                updateManualFieldHighlights(pair);
                manualInitialSnapshot = JSON.stringify(manualSnapshot());
            };
            fields.manualPair.onchange = applyPair;
            applyPair();
        } catch (error) {
            if (requestId === pairRequestSequence) {
                fields.manualPairWrap.classList.remove('d-none');
                fields.manualPair.replaceChildren(new Option('No se pudieron cargar los tramos; actualice la página', ''));
                fields.manualPair.disabled = true;
            }
        }
    };
    const additionalSegmentsButton = document.getElementById('matrixViewAdditionalSegments');
    const additionalSegmentsElement = document.getElementById('attendanceAdditionalSegmentsModal');
    additionalSegmentsButton?.addEventListener('click', () => {
        const pairs = additionalSegmentsButton._pairs || [];
        const list = document.getElementById('attendanceAdditionalSegmentsList');
        if (!additionalSegmentsElement || !list || pairs.length < 2) return;
        list.replaceChildren();
        const formatStamp = stamp => {
            if (!stamp) return 'Sin salida registrada';
            const [date, time = ''] = stamp.split(' ');
            return `${date.split('-').reverse().join('/')} ${time.slice(0, 5)}`;
        };
        const finalExits = [];
        pairs.slice(1).forEach((pair, index) => {
            const viewedDate = additionalSegmentsButton._date || '';
            const entryDate = (pair.entry_at || '').slice(0, 10);
            const exitDate = (pair.exit_at || '').slice(0, 10);
            const continuedFromEarlier = !!entryDate && entryDate < viewedDate;
            const continuesAfter = !!exitDate && exitDate > viewedDate;
            const dateLabel = viewedDate.split('-').reverse().join('/');
            const entryLabel = continuedFromEarlier ? `${dateLabel} 00:00` : formatStamp(pair.entry_at);
            const exitLabel = continuesAfter ? `${dateLabel} 24:00` : formatStamp(pair.exit_at);
            const column = document.createElement('div');
            column.className = 'col-12 col-md-6';
            const card = document.createElement('div');
            card.className = 'border rounded-3 p-3 h-100';
            const title = document.createElement('strong');
            title.className = 'd-block text-primary mb-2';
            title.textContent = `Tramo ${index + 2}${pair.exit_at ? '' : ' · En curso'}`;
            card.append(title);
            [['Proyecto', pair.entry_project_name || 'Sin proyecto'], ['Entrada', entryLabel], ['Lugar de entrada', pair.entry_location || '-'],
             ['Trabajó hasta', exitLabel], [continuesAfter ? 'Lugar de salida final' : 'Lugar de salida', pair.exit_location || '-']].forEach(([label, value]) => {
                const line = document.createElement('div');
                line.className = 'mb-2';
                const caption = document.createElement('small');
                caption.className = 'd-block text-muted';
                caption.textContent = label;
                const text = document.createElement('span');
                text.textContent = value;
                line.append(caption, text);
                card.append(line);
            });
            if (continuesAfter) {
                finalExits.push(`Salida final: ${formatStamp(pair.exit_at)}`);
            }
            column.append(card);
            list.append(column);
        });
        if (finalExits.length) {
            const column = document.createElement('div');
            column.className = 'col-12';
            const ribbon = document.createElement('div');
            ribbon.className = 'alert alert-primary py-2 px-3 mb-0 small text-center fw-semibold';
            finalExits.forEach(message => {
                const line = document.createElement('div');
                line.textContent = message;
                ribbon.append(line);
            });
            column.append(ribbon);
            list.append(column);
        }
        document.getElementById('attendanceAdditionalSegmentsSubtitle').textContent = additionalSegmentsButton._subtitle || '';
        modalElement.addEventListener('hidden.bs.modal', () => bootstrap.Modal.getOrCreateInstance(additionalSegmentsElement).show(), {once: true});
        additionalSegmentsElement.addEventListener('hidden.bs.modal', () => modal.show(), {once: true});
        modal.hide();
    });
    let detailOpenSequence = 0;
    const openDetail = async (cell, viewedCell = null, selectedEntryId = 0) => {
        const openRequest = ++detailOpenSequence;
        if (!viewedCell && cell.dataset.continuationOnly === '1' && fields.manualWorkerId) {
            try {
                const pairs = JSON.parse(cell.dataset.segmentPairs || '[]');
                const pair = pairs.find((item) => Number(item.entry_mark_id) === Number(selectedEntryId)) || pairs[0];
                if (!pair) throw new Error('No se encontró la marcación de esta fecha. Actualice el dashboard.');
                const sourceDate = pair.work_date || pair.entry_at.slice(0, 10);
                let source = Array.from(document.querySelectorAll('.js-attendance-matrix-cell')).find((item) =>
                    item.dataset.workerId === cell.dataset.workerId && item.dataset.dateIso === sourceDate);
                if (!source) {
                    const url = new URL(window.location.href);
                    url.search = new URLSearchParams({desde:sourceDate,hasta:sourceDate,empresa_id:'0',trabajador_id:cell.dataset.workerId,refresh_totals:'1'}).toString();
                    const response = await fetch(url, {cache:'no-store'});
                    if (!response.ok) throw new Error('No se pudo cargar la jornada de inicio.');
                    const sourceDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                    source = Array.from(sourceDocument.querySelectorAll('.js-attendance-matrix-cell')).find((item) =>
                        item.dataset.workerId === cell.dataset.workerId && item.dataset.dateIso === sourceDate);
                }
                if (openRequest !== detailOpenSequence) return;
                if (!source || source.dataset.manualEnabled !== '1') throw new Error('No se pudo habilitar la corrección de la jornada de inicio.');
                return openDetail(source, cell, pair.entry_mark_id);
            } catch (error) {
                if (openRequest === detailOpenSequence) Swal.fire('Atención', error.message, 'warning');
                return;
            }
        }
        document.getElementById('matrixClosedReportWarning')?.classList.toggle('d-none', cell.dataset.reportSigned !== '1');
        if (laborRegimeForm) {
            laborRegimeForm._selectedCell = cell;
            // Mientras hoy admita una marcación, el régimen se elige allí.
            laborRegimeForm.classList.toggle('d-none', cell.dataset.manualLock === 'today' && (!cell.dataset.exit || cell.dataset.exit === '-'));
            laborRegimeSelect.value = cell.dataset.laborRegime === '21x7' ? '21x7' : 'regular';
            laborRegimeReason.value = '';
            [laborRegimeSelect, laborRegimeReason].forEach(input => input.closest('div')?.classList.toggle('manual-field-highlight', cell.dataset.regimeCorrected === '1'));
        }
        if (fields.adminMarkOpen) fields.adminMarkOpen._selectedCell = cell;
        if (manualForm) manualForm._viewedCell = viewedCell || cell;
        updateManualFieldHighlights();
        fields.date.textContent = (viewedCell || cell).dataset.date || '';
        const continuationNotice = document.getElementById('matrixContinuedSegmentNotice');
        if (continuationNotice) { continuationNotice.classList.add('d-none'); continuationNotice.textContent = ''; }
        fields.worker.textContent = cell.dataset.worker || '';
        fields.company.textContent = cell.dataset.company || 'Sin empresa';
        const detailCell = (viewedCell || cell).dataset.calendarType === 'non_working' ? (viewedCell || cell) : cell;
        const code = detailCell.dataset.code || '-';
        const isExtraDay = /^DE[1-9]\d*$/.test(code);
        const summaryCode = isExtraDay || /^A\d+$/.test(code) ? 'A' : (code === 'ASA' ? 'A' : (code === 'ATSA' ? 'T' : code));
        fields.status.textContent = isExtraDay ? (cell.dataset.status || 'Día Extra') : (({ A: 'Asistió', T: 'Tarde', F: 'Faltó' })[summaryCode] || detailCell.dataset.status || 'Sin marcaciones');
        fields.entry.textContent = cell.dataset.entry || '-';
        fields.exit.textContent = cell.dataset.exit || '-';
        if (additionalSegmentsButton) {
            let additionalPairs = [];
            try { additionalPairs = JSON.parse((viewedCell || cell).dataset.segmentPairs || '[]'); } catch (_) { /* Sin tramos disponibles. */ }
            additionalPairs.sort((a, b) => String(a.entry_at || '').localeCompare(String(b.entry_at || '')) || Number(a.entry_mark_id || 0) - Number(b.entry_mark_id || 0));
            additionalSegmentsButton._pairs = additionalPairs;
            additionalSegmentsButton._date = (viewedCell || cell).dataset.dateIso || '';
            additionalSegmentsButton._subtitle = `${cell.dataset.worker || ''} · ${(viewedCell || cell).dataset.date || ''}`;
            additionalSegmentsButton.classList.toggle('d-none', additionalPairs.filter(pair => pair.entry_at && pair.exit_at).length < 2);
        }
        const segmentsPanel = document.getElementById('matrixDetailSegments');
        if (segmentsPanel) {
            segmentsPanel.replaceChildren();
            let pairs = [];
            try { pairs = JSON.parse((viewedCell || cell).dataset.segmentPairs || '[]'); } catch (_) { /* Sin detalle disponible. */ }
            segmentsPanel.classList.toggle('d-none', !pairs.length);
            const stampLabel = (stamp) => {
                if (!stamp) return 'Sin salida registrada';
                const [date, time] = stamp.split(' ');
                return `${date.split('-').reverse().join('/')} ${(time || '').slice(0, 5)}`;
            };
            if (pairs.length) {
                const heading = document.createElement('strong');
                heading.textContent = 'Tramos que aportan tiempo a esta fecha';
                segmentsPanel.append(heading);
                pairs.forEach((pair, index) => {
                    const line = document.createElement('p');
                    line.className = 'mt-2 mb-1';
                    line.textContent = `${index + 1}. Entrada: ${stampLabel(pair.entry_at)} · Salida: ${stampLabel(pair.exit_at)}`;
                    segmentsPanel.append(line);
                    if (pair.net_minutes_on_date !== null && pair.net_minutes_on_date !== undefined) {
                        const net = document.createElement('small');
                        net.textContent = `Neto en esta fecha: ${Math.floor(pair.net_minutes_on_date / 60)} h ${pair.net_minutes_on_date % 60} min`;
                        segmentsPanel.append(net);
                    }
                });
                if (!viewedCell && cell.dataset.continuationOnly === '1') {
                    fields.entry.textContent = 'Continuación de tramo';
                    fields.exit.textContent = 'Ver fechas del tramo';
                    const hint = document.createElement('p');
                    hint.className = 'text-muted mt-2';
                    hint.textContent = 'Para corregir las marcaciones de este tramo, abra su fecha de entrada. No se registró una nueva entrada en esta fecha.';
                    segmentsPanel.append(hint);
                }
            }
        }
        fields.entryLocation.textContent = cell.dataset.entryLocation || '-';
        fields.exitLocation.textContent = cell.dataset.exitLocation || '-';
        fields.entrySource?.classList.toggle('d-none', cell.dataset.entryAdministrative !== '1');
        fields.exitSource?.classList.toggle('d-none', cell.dataset.exitAdministrative !== '1');
        fields.incidents.textContent = cell.dataset.incidents || 'Sin incidencias';
        if (fields.manualWorkerId) {
            fields.manualWorkerId.value = cell.dataset.workerId || '';
            fields.manualDate.value = cell.dataset.dateIso || '';
            fields.manualEntry.readOnly = false;
            fields.manualEntry.title = '';
            fields.manualEntry.dataset.actualTime = '';
            fields.manualEntry.value = cell.dataset.entry && cell.dataset.entry !== '-' ? cell.dataset.entry : '';
            fields.manualExit.type = 'time';
            fields.manualExit.readOnly = false;
            fields.manualExit.title = '';
            fields.manualExit.dataset.actualTime = '';
            fields.manualExit.value = cell.dataset.exit && cell.dataset.exit !== '-' ? cell.dataset.exit : '';
            fields.manualSchedule.textContent = cell.dataset.markedScheduleLabel || 'Sin horario registrado';
            fields.manualScheduleSelect.value = Number(cell.dataset.markedScheduleId) > 0 ? cell.dataset.markedScheduleId : (cell.dataset.scheduleId || '');
            fields.permitScheduleEdit.classList.toggle('d-none', !(Number(cell.dataset.markedScheduleId) || Number(cell.dataset.scheduleId)) || cell.dataset.manualEnabled !== '1');
            setScheduleEditing(false, cell);
            fields.allowTodayExit.value = '0';
            fields.permitExitEdit.classList.remove('btn-outline-danger');
            fields.permitExitEdit.classList.add('btn-outline-primary');
            fields.permitExitEdit.innerHTML = '<i class="fa-solid fa-pen me-1"></i>Permitir editar';
            const baseCode = cell.dataset.baseCode || cell.dataset.code;
            const isAbsentResult = baseCode === 'F';
            const isLateResult = baseCode === 'T' || baseCode === 'ATSA';
            const hasRegisteredMark = (cell.dataset.entry && cell.dataset.entry !== '-') || (cell.dataset.exit && cell.dataset.exit !== '-');
            const isAttendanceResult = ['A', 'T', 'ASA', 'ATSA'].includes(baseCode)
                || /^A\d+$/.test(baseCode || '') || (/^(M|D[1-7])$/.test(baseCode || '') && hasRegisteredMark);
            fields.manualResultPunctual.checked = isAttendanceResult && !isLateResult;
            fields.manualResultLate.checked = isLateResult;
            const sameDayEdit = cell.dataset.manualLock === 'today' && cell.dataset.manualEnabled === '1';
            fields.manualResultAbsent.checked = isAbsentResult;
            if (fields.dayType) fields.dayType.value = cell.dataset.dayType === 'extra' ? 'extra' : 'regular';
            const isPastEditableDay = cell.dataset.manualEnabled === '1' && cell.dataset.manualLock === '';
            const canChangeDayType = isPastEditableDay && cell.dataset.dayTypeAvailable === '1'
                && cell.dataset.calendarType === ''
                && cell.dataset.manualAbsence !== '1';
            fields.dayTypeSection?.classList.toggle('d-none', !isPastEditableDay);
            if (fields.dayType) fields.dayType.disabled = !canChangeDayType;
            if (fields.dayTypeHint) {
                fields.dayTypeHint.textContent = cell.dataset.dayTypeAvailable !== '1'
                    ? 'Para habilitar Día Extra, ejecute la migración de días extra en esta base de datos.'
                    : cell.dataset.calendarType !== '' ? 'Esta fecha tiene un evento del calendario laboral.'
                    : cell.dataset.manualAbsence === '1' ? 'Esta fecha tiene una falta administrativa.'
                    : 'Se numera por fecha para cada trabajador (DE1, DE2...).';
                fields.dayTypeHint.classList.toggle('d-none', canChangeDayType && fields.dayType?.value !== 'extra');
            }
            setManualAbsenceMode(isAbsentResult);
            syncTodayEditFields(cell);
            const calendarCell = (viewedCell || cell).dataset.calendarType === 'non_working' ? (viewedCell || cell) : cell;
            fields.manualCalendarType.value = ['vacation', 'rest', 'holiday', 'non_working'].includes(calendarCell.dataset.calendarType) ? calendarCell.dataset.calendarType : '';
            if (fields.holidayDoubleEnabled) fields.holidayDoubleEnabled.checked = calendarCell.dataset.holidayDoubleEnabled !== '0';
            fields.manualRestKind.value = cell.dataset.calendarName === 'A cuenta de horas' ? 'hours' : (cell.dataset.calendarName === 'Régimen laboral' ? 'regime' : '');
            syncManualCalendarMode();
            fields.manualEntryLocation.value = cell.dataset.entryLocationId || '';
            fields.manualExitLocation.value = cell.dataset.exitLocationId || '';
            const dailyProject = (viewedCell || cell).dataset.dailyProjectId;
            fields.manualProject.value = dailyProject !== '' && dailyProject !== undefined
                ? (dailyProject === '0' ? '' : dailyProject)
                : (viewedCell ? '' : (cell.dataset.markedProjectId || ''));
            [fields.manualEntryLocation, fields.manualExitLocation, fields.manualProject].forEach((select) => {
                if (window.jQuery && jQuery.fn.select2 && jQuery(select).hasClass('select2-hidden-accessible')) jQuery(select).trigger('change.select2');
            });
            fields.manualReason.value = '';
            const adjustedBy = (cell.dataset.adjustedBy || '').trim();
            const adjustedAt = (cell.dataset.adjustedAt || '').trim();
            if (fields.manualAudit) {
                fields.manualAudit.classList.toggle('d-none', adjustedBy === '');
                fields.manualAuditUser.textContent = adjustedBy;
                fields.manualAuditDate.textContent = adjustedAt ? 'Actualizado el ' + adjustedAt : '';
                if (fields.manualAuditReason) {
                    const reason = (cell.dataset.manualReason || '')
                        .replace(/^(?:(?:Proyecto|Horario)\s+(?:\d+|ninguno)\s*\u2192\s*(?:\d+|ninguno)\.\s*)+/iu, '')
                        .trim();
                    fields.manualAuditReason.textContent = reason ? 'Observación: ' + reason : '';
                    fields.manualAuditReason.classList.toggle('d-none', reason === '');
                }
            }
        }

        const manualAllowed = cell.dataset.manualEnabled === '1';
        if (manualForm) manualForm.classList.toggle('d-none', !manualAllowed);
        fields.permitExitEdit?.classList.toggle('d-none', !(manualAllowed && cell.dataset.manualLock === 'today' && cell.dataset.entry !== '-'));
        fields.adminMarkOpen?.classList.toggle('d-none', cell.dataset.manualLock !== 'today');
        if (fields.addSegmentOpen) {
            fields.addSegmentOpen._selectedCell = cell;
            fields.addSegmentOpen.classList.toggle('d-none', !!viewedCell || !manualAllowed
                || !cell.dataset.entry || cell.dataset.entry === '-'
                || !cell.dataset.exit || cell.dataset.exit === '-');
        }
        if (fields.manualLocked) {
            fields.manualLocked.classList.toggle('d-none', manualAllowed);
            if (!manualAllowed && fields.manualLockedMessage) {
                fields.manualLockedMessage.textContent = cell.dataset.manualLock === 'future'
                    ? 'No se pueden registrar correcciones en fechas futuras.'
                    : cell.dataset.continuationOnly === '1' ? 'Esta fecha corresponde a la continuación de un tramo registrado en otra jornada.'
                    : cell.dataset.manualLock === 'today' ? 'La jornada actual todavía está en curso.'
                    : 'La corrección no está disponible para esta fecha.';
            }
        }
        fields.badge.textContent = isExtraDay ? code : summaryCode;
        fields.badge.className = 'badge attendance-detail-badge';
        if (isExtraDay) fields.badge.classList.add('detail-badge-neutral');
        else if (summaryCode === 'A-NL' || summaryCode === 'A-FER') {
            const suffix = document.createElement('b');
            suffix.textContent = summaryCode.slice(2);
            fields.badge.replaceChildren('A-', suffix);
            fields.badge.classList.add(summaryCode === 'A-FER' ? 'detail-badge-worked-holiday' : 'detail-badge-worked-non-working');
        } else if (summaryCode === 'A') fields.badge.classList.add('detail-badge-ok');
        else if (summaryCode === 'T') fields.badge.classList.add('detail-badge-warning');
        else if (summaryCode === 'F') fields.badge.classList.add('detail-badge-danger');
        else fields.badge.classList.add('detail-badge-neutral');

        manualInitialSnapshot = JSON.stringify(manualSnapshot());
        modal.show();
        if (fields.manualPair && manualAllowed) {
            fields.manualPair.disabled = false;
            loadCorrectionPairs(cell, selectedEntryId);
        }
    };

    const chooseManualAttendance = (isAbsent) => {
        const savedHoliday = fields.adminMarkOpen?._selectedCell?.dataset.calendarType === 'holiday';
        if (fields.manualCalendarType.value !== 'non_working' || isAbsent) {
            fields.manualCalendarType.value = !isAbsent && savedHoliday ? 'holiday' : '';
        }
        syncManualCalendarMode();
        setManualAbsenceMode(isAbsent);
        syncTodayEditFields(fields.adminMarkOpen?._selectedCell);
    };
    fields.manualResultPunctual?.addEventListener('change', () => chooseManualAttendance(false));
    fields.manualResultLate?.addEventListener('change', () => chooseManualAttendance(false));
    fields.manualResultAbsent?.addEventListener('change', () => chooseManualAttendance(true));
    fields.dayType?.addEventListener('change', async () => {
        const cell = fields.adminMarkOpen?._selectedCell;
        if (!cell) return;
        const selectedType = fields.dayType.value;
        fields.dayTypeHint?.classList.toggle('d-none', selectedType !== 'extra');
        fields.dayType.disabled = true;
        const body = new FormData();
        body.set('worker_id', cell.dataset.workerId || '');
        body.set('work_date', cell.dataset.dateIso || '');
        body.set('day_type', selectedType);
        body.set('csrf_token', csrf);
        try {
            const response = await fetch(`${window.APP_URL}/servicios/control_personal/guardar_tipo_dia_asistencia.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el tipo de día.');
            window.location.reload();
        } catch (error) {
            fields.dayType.value = cell.dataset.dayType === 'extra' ? 'extra' : 'regular';
            fields.dayTypeHint?.classList.toggle('d-none', fields.dayType.value !== 'extra');
            fields.dayType.disabled = false;
            Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
        }
    });
    fields.manualCalendarType?.addEventListener('change', () => {
        const type = fields.manualCalendarType.value;
        const cell = calendarCorrectionCell();
        if (isCalendarWithMarks(type) && fields.holidayDoubleEnabled) {
            fields.holidayDoubleEnabled.checked = cell?.dataset.calendarType !== type || cell.dataset.holidayDoubleEnabled !== '0';
        }
        syncManualCalendarMode();
    });
    fields.holidayDoubleEnabled?.addEventListener('change', async () => {
        const cell = calendarCorrectionCell();
        if (!cell) return;
        const type = fields.manualCalendarType.value;
        const enabled = fields.holidayDoubleEnabled.checked;
        fields.holidayDoubleLabel.textContent = enabled ? 'Duplicar horas' : 'Sin duplicar';
        if (cell.dataset.calendarType !== type || (type === 'non_working' && cell.dataset.nonWorkingEditable !== '1')) return;
        fields.holidayDoubleEnabled.disabled = true;
        const body = new FormData();
        body.append('worker_id', cell.dataset.workerId || '');
        body.append('mark_date', cell.dataset.dateIso || '');
        body.append('double_enabled', enabled ? '1' : '0');
        body.append('calendar_event_type', type);
        body.append('csrf_token', csrf);
        try {
            const response = await fetch(`${window.APP_URL}/servicios/control_personal/guardar_duplicacion_feriado.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo actualizar el feriado.');
            cell.dataset.holidayDoubleEnabled = enabled ? '1' : '0';
            localStorage.setItem('attendance-marks-updated-at', String(Date.now()));
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: data.message, timer: 2400, showConfirmButton: false });
        } catch (error) {
            fields.holidayDoubleEnabled.checked = !enabled;
            fields.holidayDoubleLabel.textContent = !enabled ? 'Duplicar horas' : 'Sin duplicar';
            Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
        } finally {
            syncManualCalendarMode();
        }
    });
    fields.holidayInfoButton?.addEventListener('click', () => {
        Swal.fire({
            icon: 'info',
            title: fields.manualCalendarType.value === 'non_working' ? 'No laborable' : 'Feriado',
            html: '<p>El interruptor duplica las horas extras de entrada y salida que correspondan. Las horas trabajadas conservan su cálculo habitual.</p>'
                + '<p>Si el responsable autoriza una entrada anticipada en el reporte, ese tiempo también se duplica. Por ejemplo, entrar a las <strong>7:30 p. m.</strong> para un turno de las <strong>8:00 p. m.</strong> suma <strong>1 hora extra</strong>.</p>'
                + '<p>Para una salida habitual a las <strong>5:30 p. m.</strong>, las horas extra se cuentan si marcas después de las <strong>5:45 p. m.</strong>. Salir a las <strong>7:30 p. m.</strong> equivale a <strong>4 horas extra</strong>.</p>'
                + '<p class="mb-0"><strong>El interruptor «Duplicar horas» está activo por defecto y se configura por trabajador y fecha.</strong></p>',
            confirmButtonText: 'Entendido'
        });
    });
    fields.manualEntry?.addEventListener('change', syncManualLocationRequirements);
    fields.manualExit?.addEventListener('change', syncManualLocationRequirements);
    const manualForm = document.getElementById('attendanceManualCorrectionForm');
    if (manualForm && manualForm.dataset.bound !== '1') {
        manualForm.dataset.bound = '1';
        manualForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (manualForm.dataset.pairsReady === '0') {
                Swal.fire('Atención', 'Espere a que carguen los tramos. Si la carga falla, cierre y vuelva a abrir el detalle.', 'warning');
                return;
            }
            syncManualLocationRequirements();
            const selectedCell = fields.adminMarkOpen?._selectedCell;
            const calendarMode = !!fields.manualCalendarType?.value && !isHolidayAttendanceCorrection();
            const calendarType = fields.manualCalendarType?.value || '';
            const calendarWithMarks = calendarMode && isCalendarWithMarks(calendarType)
                && !!(fields.manualEntry?.value || fields.manualExit?.value);
            const calendarOnlyMode = calendarMode && !calendarWithMarks;
            const scheduleRequired = fields.manualScheduleSelect?.required;
            if (calendarOnlyMode && fields.manualScheduleSelect) fields.manualScheduleSelect.required = false;
            const formValid = manualForm.reportValidity();
            if (fields.manualScheduleSelect) fields.manualScheduleSelect.required = scheduleRequired;
            if (!formValid) return;
            if (!calendarMode && !fields.manualResultAbsent?.checked && selectedCell?.dataset.entry === '-' && selectedCell?.dataset.exit === '-'
                && !fields.manualEntry?.value && !fields.manualExit?.value) {
                Swal.fire('Faltan marcaciones', 'Ingrese al menos una hora de entrada o salida para registrar la asistencia.', 'warning');
                return;
            }
            if (!calendarOnlyMode && !fields.manualResultAbsent?.checked && fields.manualEntry?.value && !fields.manualEntryLocation?.value) {
                Swal.fire('Falta el lugar de entrada', 'Seleccione el lugar de marcación de entrada.', 'warning');
                return;
            }
            if (!calendarOnlyMode && !fields.manualResultAbsent?.checked && fields.manualExit?.value && !fields.manualExitLocation?.value) {
                Swal.fire('Falta el lugar de salida', 'Seleccione el lugar de marcación de salida.', 'warning');
                return;
            }
            if (!calendarOnlyMode && fields.manualScheduleSelect && !fields.manualScheduleSelect.disabled
                && fields.manualScheduleSelect.value !== (Number(selectedCell?.dataset.markedScheduleId) > 0 ? selectedCell.dataset.markedScheduleId : selectedCell?.dataset.scheduleId)) {
                const chosenName = fields.manualScheduleSelect.selectedOptions[0]?.textContent || 'el horario seleccionado';
                const confirmation = await Swal.fire({
                    icon: 'question',
                    title: 'Confirmar cambio de horario',
                    text: `La jornada cambiará de ${selectedCell?.dataset.markedScheduleLabel || 'su horario actual'} a ${chosenName}.`,
                    showCancelButton: true,
                    confirmButtonText: 'Guardar cambio',
                    cancelButtonText: 'Revisar'
                });
                if (!confirmation.isConfirmed) return;
            }
            const button = laborRegimeForm.querySelector('button[type="submit"]');
            const body = new FormData(manualForm);
            // 00:00 solo representa el límite del día, no es una nueva marcación.
            if (!fields.manualEntry.disabled && fields.manualEntry.readOnly && fields.manualEntry.dataset.actualTime) {
                body.set('entry_time', fields.manualEntry.dataset.actualTime);
            }
            if (!fields.manualExit.disabled && fields.manualExit.readOnly && fields.manualExit.dataset.actualTime) {
                body.set('exit_time', fields.manualExit.dataset.actualTime);
            }
            const viewedDate = manualForm._viewedCell?.dataset.dateIso || selectedCell?.dataset.dateIso || '';
            body.set('project_view_date', viewedDate);
            const originalProject = manualInitialSnapshot ? JSON.parse(manualInitialSnapshot).find(item => item[0] === 'matrixManualProject') : null;
            if (originalProject && String(originalProject[1]) !== String(fields.manualProject.value)) body.set('daily_project_changed', '1');
            if (pendingRegimeChange) {
                body.set('labor_regime', pendingRegimeChange.regime);
                body.set('labor_reason', pendingRegimeChange.reason);
            }
            if (calendarOnlyMode) {
                ['entry_time', 'exit_time', 'entry_location_id', 'exit_location_id', 'project_id', 'schedule_id'].forEach((name) => body.delete(name));
                body.delete('daily_project_changed');
            }
            if (calendarWithMarks && calendarType === 'holiday') body.set('attendance_result', 'feriado');
            if (calendarWithMarks && calendarType === 'non_working' && !body.get('attendance_result')) body.set('attendance_result', 'puntual');
            if (calendarOnlyMode && calendarType === 'non_working') body.set('mark_date', viewedDate);
            if (isCalendarWithMarks(calendarType)) {
                body.set('holiday_double_enabled', fields.holidayDoubleEnabled?.checked ? '1' : '0');
            }
            body.append('csrf_token', csrf);
            button.disabled = true;
            try {
                const endpoint = calendarOnlyMode ? 'guardar_calendario_desde_asistencia.php' : 'guardar_marcacion_manual.php';
                const response = await fetch(`${window.APP_URL}/servicios/control_personal/${endpoint}`, { method: 'POST', body });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la corrección.');
                await Swal.fire({ icon: 'success', title: 'Asistencia actualizada', text: data.message, timer: 1800, showConfirmButton: false });
                localStorage.setItem('attendance-marks-updated-at', String(Date.now()));
                window.location.reload();
            } catch (error) {
                Swal.fire('Atención', error.message || 'No se pudo guardar la corrección.', 'warning');
            } finally {
                pendingRegimeChange = null;
                button.disabled = false;
            }
        });
    }
    const openSegments = (cell) => {
        const modalNode = document.getElementById('attendanceSegmentsModal');
        const list = document.getElementById('attendanceSegmentsList');
        if (!modalNode || !list) return;
        let pairs = [];
        try { pairs = JSON.parse(cell.dataset.segmentPairs || '[]'); } catch (_) { return; }
        modalNode.dataset.columns = String(Math.max(1, Math.min(pairs.length, 3)));
        const context = document.getElementById('attendanceSegmentsContext');
        context.textContent = `${cell.dataset.worker} · ${cell.dataset.date} · ${pairs.length} tramo(s)`;
        const hoursLabel = (value) => {
            const minutes = Math.max(0, Number(value) || 0);
            return `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')} min`;
        };
        document.getElementById('attendanceSegmentsTotalLabel').textContent = `Total de horas en este día · ${cell.dataset.date}`;
        document.getElementById('attendanceSegmentsTotal').textContent = hoursLabel(cell.dataset.segmentNetMinutes);
        document.getElementById('attendanceSegmentsGross').textContent = `Acumulado bruto: ${hoursLabel(cell.dataset.segmentGrossMinutes)}`;
        document.getElementById('attendanceSegmentsLunch').textContent = `Almuerzo descontado: ${hoursLabel(cell.dataset.segmentLunchMinutes)}`;
        document.getElementById('attendanceSegmentsPending').classList.toggle('d-none', !pairs.some((pair) => !pair.exit_at));
        list.replaceChildren();
        const append = (parent, tag, text, className = '') => {
            const node = document.createElement(tag);
            node.textContent = text;
            node.className = className;
            parent.append(node);
            return node;
        };
        const stamp = (value) => {
            if (!value) return 'Sin salida registrada';
            const [date, time] = value.split(' ');
            return `${date.split('-').reverse().join('/')} ${(time || '').slice(0, 5)}`;
        };
        pairs.forEach((pair, index) => {
            const card = document.createElement('section');
            card.className = 'attendance-segment-card';
            append(card, 'h6', `Tramo ${index + 1} · ${pair.exit_at ? 'Cerrado' : 'Abierto'}`);
            append(card, 'p', `Entrada: ${stamp(pair.entry_at)}`, 'mb-1 fw-semibold');
            append(card, 'p', `Lugar: ${pair.entry_location || 'No registrado'}`, 'small text-muted mb-2');
            append(card, 'p', `Salida: ${stamp(pair.exit_at)}`, 'mb-1 fw-semibold');
            append(card, 'p', `Lugar: ${pair.exit_location || 'No registrado'}`, 'small text-muted mb-2');
            const net = pair.net_minutes_on_date;
            append(card, 'p', net === null || net === undefined ? 'Horas netas: pendientes de cierre'
                : `Neto del ${cell.dataset.date}: ${Math.floor(net / 60)} h ${net % 60} min`, 'mb-1 text-primary fw-semibold');
            if (pair.entry_at.slice(0, 10) !== cell.dataset.dateIso || (pair.exit_at && pair.exit_at.slice(0, 10) !== cell.dataset.dateIso)) {
                append(card, 'p', 'Este tramo abarca otras fechas.', 'attendance-segment-ribbon');
            }
            list.append(card);
        });
        bootstrap.Modal.getOrCreateInstance(modalNode).show();
    };
    document.querySelectorAll('.js-attendance-matrix-cell').forEach((cell) => {
        if (cell.dataset.detailBound === '1') return;
        cell.dataset.detailBound = '1';
        cell.querySelector('.js-attendance-segments')?.addEventListener('click', (event) => {
            event.stopPropagation();
            openSegments(cell);
        });
        cell.addEventListener('click', () => openDetail(cell));
        cell.addEventListener('keydown', (event) => {
            if (event.target !== cell) return;
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            openDetail(cell);
        });
    });
    laborRegimeForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const cell = laborRegimeForm._selectedCell;
        if (!cell) return;
        const regimeChanged = laborRegimeSelect.value !== (cell.dataset.laborRegime === '21x7' ? '21x7' : 'regular');
        const attendanceChanged = !manualForm?.classList.contains('d-none')
            && JSON.stringify(manualSnapshot()) !== manualInitialSnapshot;
        if (!regimeChanged && !attendanceChanged) {
            Swal.fire('Sin cambios', 'Modifique la asistencia o el régimen antes de guardar.', 'info');
            return;
        }
        if (regimeChanged && !laborRegimeReason.value.trim()) {
            laborRegimeReason.setCustomValidity('Indique el motivo del cambio de régimen.');
            laborRegimeReason.reportValidity();
            laborRegimeReason.setCustomValidity('');
            return;
        }
        if (attendanceChanged) {
            pendingRegimeChange = regimeChanged ? { regime: laborRegimeSelect.value, reason: laborRegimeReason.value.trim() } : null;
            manualForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            return;
        }
        const button = laborRegimeForm.querySelector('button[type="submit"]');
        const body = new FormData(laborRegimeForm);
        body.append('csrf_token', csrf);
        body.append('worker_id', cell.dataset.workerId || '');
        body.append('work_date', cell.dataset.dateIso || '');
        button.disabled = true;
        try {
            const response = await fetch(`${window.APP_URL}/servicios/control_personal/guardar_regimen_laboral.php`, { method: 'POST', body });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el régimen.');
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar el régimen.', 'warning');
        } finally {
            button.disabled = false;
        }
    });
}

function initAttendanceDashboardLiveUpdates() {
    const versionElement = document.getElementById('attendanceLiveKpis');
    if (!versionElement) return;

    const liveSectionIds = ['attendanceLiveKpis', 'attendanceLiveMatrix', 'attendanceLiveSummary'];
    let lastVersion = Number(versionElement.dataset.liveVersion || 0);
    let refreshing = false;

    const refreshDashboardSections = async (detectedVersion) => {
        if (refreshing) return;
        refreshing = true;

        const matrixScrollLeft = document.querySelector('#attendanceLiveMatrix .attendance-matrix-wrap')?.scrollLeft || 0;
        const summaryScrollLeft = document.querySelector('#attendanceLiveSummary .attendance-monthly-summary-wrap')?.scrollLeft || 0;
        const pageScrollY = window.scrollY;

        try {
            const refreshUrl = new URL(window.location.href);
            refreshUrl.searchParams.set('refresh_totals', '1');
            const response = await fetch(refreshUrl, {
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!response.ok) throw new Error('No se pudo actualizar el dashboard.');

            const html = await response.text();
            const freshDocument = new DOMParser().parseFromString(html, 'text/html');
            const replacements = liveSectionIds.map((id) => ({
                current: document.getElementById(id),
                fresh: freshDocument.getElementById(id)
            }));
            if (replacements.some(({ current, fresh }) => !current || !fresh)) {
                throw new Error('La respuesta del dashboard está incompleta.');
            }

            replacements.forEach(({ current, fresh }) => current.replaceWith(fresh));

            const freshVersion = Number(document.getElementById('attendanceLiveKpis')?.dataset.liveVersion || detectedVersion);
            lastVersion = Math.max(detectedVersion, freshVersion);
            const matrixWrap = document.querySelector('#attendanceLiveMatrix .attendance-matrix-wrap');
            const summaryWrap = document.querySelector('#attendanceLiveSummary .attendance-monthly-summary-wrap');
            if (matrixWrap) matrixWrap.scrollLeft = matrixScrollLeft;
            if (summaryWrap) summaryWrap.scrollLeft = summaryScrollLeft;
            window.scrollTo({ top: pageScrollY, behavior: 'auto' });
            initAttendanceMatrixDetail();
        } catch (error) {
            console.warn(error.message || error);
        } finally {
            refreshing = false;
        }
    };

    window.addEventListener('storage', (event) => {
        if (event.key === 'attendance-marks-updated-at' && event.newValue) {
            refreshDashboardSections(lastVersion);
        }
    });
}

function initSidebarActiveLink() {
    const currentPath = decodeURIComponent(window.location.pathname).replace(/\/+$/, '').toLowerCase();

    document.querySelectorAll('#sidebar a.nav-link[href]').forEach((link) => {
        const linkPath = decodeURIComponent(new URL(link.href, window.location.origin).pathname)
            .replace(/\/+$/, '')
            .toLowerCase();
        if (linkPath !== currentPath) return;

        link.classList.add('active');
        link.setAttribute('aria-current', 'page');

        const collapse = link.closest('.collapse');
        if (!collapse?.id) return;
        collapse.classList.add('show');

        const parent = document.querySelector(`#sidebar [data-bs-target="#${collapse.id}"]`);
        parent?.classList.add('active');
        parent?.classList.remove('collapsed');
        parent?.setAttribute('aria-expanded', 'true');
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initSidebarActiveLink();
    initDevelopmentPhaseLinks();
    document.querySelectorAll('.needs-validation').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const puestosValidos = validarPuestosTrabajo(form);
            if (!form.checkValidity() || !puestosValidos) {
                event.preventDefault();
                event.stopPropagation();
            }
            form.classList.add('was-validated');
        });
    });
    document.getElementById('sidebarToggle')?.addEventListener('click', () => {
        const sidebar = document.getElementById('sidebar');
        if (window.innerWidth <= 991) {
            sidebar?.classList.toggle('show');
            const isOpen = sidebar?.classList.contains('show');
            document.body.classList.toggle('sidebar-mobile-open', isOpen);
            if (isOpen && sidebar) {
                sidebar.scrollTop = 0;
            }
            return;
        }

        document.body.classList.remove('sidebar-expanding');
        document.body.classList.toggle('sidebar-collapsed');
    });

    document.getElementById('sidebarBackdrop')?.addEventListener('click', () => {
        document.getElementById('sidebar')?.classList.remove('show');
        document.body.classList.remove('sidebar-mobile-open');
    });

    bindPuestosTrabajo();
    initProgresoPersonal();
    bindProgresoPersonalDelegado();
    bindWorkerFileDelete();
    initPersonalList();
    initPmiMasivo();
    initRequirementsModule();
    initMaquinariaDatos();
    initMaquinariaDocumentos();
    initEmpresaModuloDatos();
    initEmpresaMaquirentaDatos();
    initEmpresaModuloDocumentos();
    initEmpresaSeguridadDocumentos();
    initEmpresaGenericModules();
    initDashboardEjecutivo();
    initUsuariosModule();
    initAttendanceControl();
    initAttendanceMatrixDetail();
    initAttendanceDashboardLiveUpdates();
    initControlPersonalSchedules();
    initPersonnelProgramming();
    initScheduleJourneysCalendar();
    initControlPersonalCalendar();
    initControlPersonalLocations();
    initControlPersonalAssignments();
    initControlPersonalProjects();
    initNotifications();
    initRouteNotifications();
    initObservationNotifications();

    if (window.jQuery && $.fn.DataTable) {
        $('.data-table').DataTable({
            language: { url: `${BASE_URL}/recursos/vendor/datatables/es-ES.json?v=1.13.8` },
            responsive: true
        });
    }

    if (window.jQuery && $.fn.select2) {
        $('.select2-tags').each(function () {
            const $field = $(this);
            const $modal = $field.closest('.modal');
            $field.select2({
                theme: 'bootstrap4',
                tags: true,
                width: '100%',
                dropdownParent: $modal.length ? $modal : $(document.body),
                placeholder: function () {
                    return $(this).data('placeholder') || 'Seleccione o agregue';
                }
            });
        });

        $('.select2-searchable').each(function () {
            const $field = $(this);
            if ($field.hasClass('select2-hidden-accessible')) return;
            const $modal = $field.closest('.modal');
            const $manualLocation = $field.closest('#attendanceMatrixDetailModal .attendance-manual-location');
            const $assignmentField = $field.closest('#assignmentModal .assignment-select-wrap');
            $field.select2({
                theme: 'bootstrap4',
                width: '100%',
                dropdownParent: $assignmentField.length ? $assignmentField
                    : ($manualLocation.length ? $manualLocation : ($modal.length ? $modal : $(document.body))),
                placeholder: $field.data('placeholder') || 'Buscar',
                minimumResultsForSearch: 0,
                templateSelection: (option) => {
                    if ($field.attr('id') !== 'personnelProgramAssignment' || !option.element) return option.text;
                    return $(option.element).data('selection-label') || option.text;
                },
                language: {
                    noResults: () => $field.data('no-results') || 'No se encontraron resultados',
                    searching: () => 'Buscando...'
                }
            });
            $field.on('select2:open', () => {
                document.querySelector('.select2-container--open .select2-search__field')?.focus();
            });
        });
    }
});

function initDevelopmentPhaseLinks() {
    document.querySelectorAll('.js-development-link').forEach((link) => {
        link.setAttribute('aria-disabled', 'true');
        link.addEventListener('click', (event) => {
            event.preventDefault();
            Swal.fire({
                icon: 'info',
                title: 'Funcionalidad en desarrollo',
                text: 'Este submódulo se encuentra en preparación y estará disponible en una próxima fase del sistema.',
                confirmButtonText: 'Entendido'
            });
        });
    });
}

function initPersonnelProgramming() {
    const calendarElement = document.getElementById('personnelProgramCalendar');
    if (!calendarElement || !window.FullCalendar) return;

    const modalElement = document.getElementById('personnelProgramModal');
    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const form = document.getElementById('personnelProgramForm');
    const idField = document.getElementById('personnelProgramId');
    const assignmentField = document.getElementById('personnelProgramAssignment');
    const singleAssignmentField = document.getElementById('personnelProgramSingleAssignment');
    const singleWorkerField = document.getElementById('personnelProgramSingleWorkerField');
    const routeWorkersField = document.getElementById('personnelProgramRouteWorkersField');
    const locationField = document.getElementById('personnelProgramLocation');
    const scheduleField = document.getElementById('personnelProgramSchedule');
    const locationFieldContainer = document.getElementById('personnelProgramLocationField');
    const scheduleFieldContainer = document.getElementById('personnelProgramScheduleField');
    const dateField = document.getElementById('personnelProgramDate');
    const activityField = document.getElementById('personnelProgramActivity');
    const activityFieldContainer = document.getElementById('personnelProgramActivityField');
    const notesField = document.getElementById('personnelProgramNotes');
    const extraEntry = document.getElementById('programExtraEntry');
    const extraAdvance = document.getElementById('programExtraAdvance');
    const extraTolerance = document.getElementById('programExtraTolerance');
    const extraExit = document.getElementById('programExtraExit');
    const scheduleSourceField = document.getElementById('personnelProgramScheduleSource');
    const specialScheduleFields = document.getElementById('extraordinaryScheduleFields');
    const entryRulePreview = document.getElementById('programEntryRulePreview');
    const exitRulePreview = document.getElementById('programExitRulePreview');
    const cancelButton = document.getElementById('cancelProgramBtn');
    const workerFilter = document.getElementById('programWorkerFilter');
    const stopsContainer = document.getElementById('programStopsContainer');
    const stopsEmpty = document.getElementById('programStopsEmpty');
    const addStopButton = document.getElementById('addProgramStopBtn');
    const routeField = document.getElementById('personnelProgramRouteField');
    const scheduleModeField = document.getElementById('personnelProgramScheduleModeField');
    const workersLabel = document.getElementById('personnelProgramWorkersLabel');
    const workersHelp = document.getElementById('personnelProgramWorkersHelp');
    const workersCount = document.getElementById('personnelProgramWorkersCount');
    const notesHelp = document.getElementById('personnelProgramNotesHelp');
    const priorityNotice = document.getElementById('personnelProgramPriorityNotice');
    const modalTitle = modalElement.querySelector('.modal-title');
    const modalSubtitle = modalElement.querySelector('.modal-title + small');
    const csrf = form.querySelector('[name="csrf_token"]').value;
    let editorMode = 'special';

    function configureProgramEditor(mode) {
        editorMode = mode === 'route' ? 'route' : 'special';
        const route = editorMode === 'route';
        singleWorkerField?.classList.toggle('d-none', route);
        routeWorkersField?.classList.toggle('d-none', !route);
        if (singleAssignmentField) singleAssignmentField.required = !route;
        if (assignmentField) assignmentField.required = route;
        routeField?.classList.toggle('d-none', !route);
        locationFieldContainer?.classList.toggle('d-none', route);
        scheduleFieldContainer?.classList.toggle('d-none', route);
        if (locationField) locationField.required = !route;
        if (scheduleField) scheduleField.required = !route;
        activityFieldContainer?.classList.toggle('d-none', route);
        scheduleModeField?.classList.add('d-none');
        if (scheduleSourceField) scheduleSourceField.value = route ? 'template' : 'extraordinary';
        if (modalTitle) modalTitle.textContent = route ? 'Nuevo recorrido de trabajo' : 'Nueva programación especial';
        if (modalSubtitle) modalSubtitle.textContent = route ? 'Organice los lugares y actividades de una misma jornada.' : 'Configure un horario diferente para una fecha específica.';
        if (workersLabel) workersLabel.innerHTML = route ? '<i class="fa-solid fa-users me-1"></i>Trabajadores' : 'Trabajador';
        if (workersHelp) workersHelp.textContent = route
            ? 'Busque por nombre, documento o lugar.'
            : 'Seleccione un trabajador para esta programación especial.';
        notesHelp?.classList.toggle('d-none', route);
        priorityNotice?.classList.toggle('d-none', route);
        updateProgramScheduleMode();
    }

    function addProgramStop(stop = {}) {
        if (!stopsContainer) return;
        const row = document.createElement('div');
        row.className = 'program-stop-row border rounded-3 bg-white p-2';
        const locationOptions = (window.PERSONNEL_PROGRAM_LOCATIONS || []).map(location =>
            `<option value="${Number(location.id)}" ${Number(stop.locationId || 0) === Number(location.id) ? 'selected' : ''}>${escapeHtml(location.name)}</option>`
        ).join('');
        row.innerHTML = `<div class="row g-2 align-items-end">
            <div class="col-md-4"><label class="form-label small mb-1">Siguiente lugar</label><select class="form-select form-select-sm js-program-stop-location" name="stop_location_ids[]" required><option value="">Buscar lugar</option>${locationOptions}</select></div>
            <div class="col-md-4"><label class="form-label small mb-1">Actividad</label><input class="form-control form-control-sm" name="stop_activities[]" maxlength="255" value="${escapeHtml(stop.activity || '')}" placeholder="Ej.: Lavado del camión grúa" required></div>
            <div class="col-md-3"><label class="form-label small mb-1 program-stop-arrival-label">Llegada estimada</label><input class="form-control form-control-sm" type="time" name="stop_estimated_times[]" value="${escapeHtml(stop.estimatedTime || '')}" title="Hora estimada de llegada al lugar"></div>
            <div class="col-md-1 d-grid"><button class="btn btn-sm btn-outline-danger js-remove-program-stop" type="button" title="Quitar lugar"><i class="fa-solid fa-trash-can"></i></button></div>
        </div>`;
        const removeButton = row.querySelector('.js-remove-program-stop');
        // Toda parada cargada al abrir una programación existente ya forma
        // parte del recorrido, incluso si una respuesta antigua no incluyera su id.
        const persistedStop = Number(stop.id || 0) > 0 || (Boolean(idField.value) && Object.keys(stop).length > 0);
        removeButton?.addEventListener('click', async () => {
            const stopTripCount = Number(stop.tripCount || 0);
            const stopCompletionCount = Number(stop.completionCount || 0);
            if (persistedStop && (stopTripCount > 0 || stopCompletionCount > 0)) {
                const reasons = [
                    stopTripCount > 0 ? 'el trabajador ya inició el desplazamiento o confirmó su llegada a este lugar' : '',
                    stopCompletionCount > 0 ? 'ya finalizó un trabajo en este lugar' : ''
                ].filter(Boolean);
                await Swal.fire({
                    icon: 'info',
                    title: 'Este lugar no se puede quitar',
                    html: `<p class="mb-2">${escapeHtml(reasons.join(', '))}.</p><small class="text-muted">Puede actualizar la actividad o la llegada estimada, pero el lugar debe conservarse como parte del historial.</small>`,
                    confirmButtonText: 'Entendido'
                });
                return;
            }
            const locationSelect = row.querySelector('.js-program-stop-location');
            if (window.jQuery && locationSelect && jQuery(locationSelect).hasClass('select2-hidden-accessible')) {
                jQuery(locationSelect).select2('destroy');
            }
            row.remove();
            stopsEmpty?.classList.toggle('d-none', !!stopsContainer.children.length);
        });
        stopsContainer.appendChild(row);
        const locationSelect = row.querySelector('.js-program-stop-location');
        if (window.jQuery && jQuery.fn.select2 && locationSelect) {
            jQuery(locationSelect).select2({
                theme: 'bootstrap4',
                width: '100%',
                dropdownParent: jQuery(modalElement),
                placeholder: 'Buscar lugar',
                minimumResultsForSearch: 0,
                language: {
                    noResults: () => 'No se encontraron lugares',
                    searching: () => 'Buscando...'
                }
            });
        }
        stopsEmpty?.classList.add('d-none');
    }

    function setProgramStops(stops = []) {
        if (!stopsContainer) return;
        stopsContainer.innerHTML = '';
        (Array.isArray(stops) ? stops : []).forEach(addProgramStop);
        stopsEmpty?.classList.toggle('d-none', !!stopsContainer.children.length);
    }

    function scheduleAdvanceMinutes(entryTime, entryStart) {
        const minutes = (value) => { const [h, m] = String(value || '00:00').split(':').map(Number); return h * 60 + m; };
        return (minutes(entryTime) - minutes(entryStart) + 1440) % 1440;
    }

    function programTimeWithOffset(time, offset) {
        const [hours, minutes] = String(time || '').split(':').map(Number);
        if (![hours, minutes].every(Number.isFinite)) return '';
        const total = (((hours * 60 + minutes + offset) % 1440) + 1440) % 1440;
        return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
    }

    function updateProgramRulePreview() {
        const advance = Math.max(0, Number(extraAdvance?.value || 0));
        const tolerance = Math.max(0, Number(extraTolerance?.value || 0));
        if (entryRulePreview) {
            entryRulePreview.textContent = extraEntry?.value
                ? `Puede marcar desde ${programTimeWithOffset(extraEntry.value, -advance)}. Se considera puntual hasta ${programTimeWithOffset(extraEntry.value, tolerance)}.`
                : 'Complete la hora de entrada para calcular la ventana.';
        }
        if (exitRulePreview) {
            exitRulePreview.textContent = extraExit?.value
                ? `Antes de ${extraExit.value} será salida anticipada. Desde ${extraExit.value}, salida normal.`
                : 'Complete la hora de salida.';
        }
    }

    function updateProgramScheduleMode() {
        const special = scheduleSourceField?.value === 'extraordinary';
        specialScheduleFields?.classList.toggle('d-none', !special);
        [extraEntry, extraAdvance, extraTolerance, extraExit].forEach(input => { if (input) input.required = special; });
    }

    function resetProgram(date = '', mode = 'special') {
        form.reset();
        assignmentField?.querySelectorAll('option[data-program-temporary="1"]').forEach(option => option.remove());
        idField.value = '';
        dateField.value = date || localDateValue();
        if (extraAdvance) extraAdvance.value = '30';
        if (extraTolerance) extraTolerance.value = '0';
        configureProgramEditor(mode);
        updateProgramScheduleMode();
        updateProgramRulePreview();
        setProgramStops([]);
        cancelButton.classList.add('d-none');
        if (window.jQuery) {
            jQuery(assignmentField).val([]).trigger('change');
            jQuery(singleAssignmentField).val('').trigger('change');
            jQuery(locationField).val('').trigger('change');
            jQuery(scheduleField).val('').trigger('change');
        }
    }

    function ensureEditedProgramWorkerOption(props) {
        if (!assignmentField || !props.assignmentId) return;
        const assignmentId = String(props.assignmentId);
        assignmentField.querySelectorAll('option[data-program-temporary="1"]').forEach(option => {
            if (option.value !== assignmentId) option.remove();
        });
        if (Array.from(assignmentField.options).some(option => option.value === assignmentId)) return;

        // El recorrido puede seguir asociado a una asignación histórica que ya
        // no forma parte del listado de asignaciones activas. La representamos
        // únicamente durante la edición para conservar su vínculo original.
        const option = new Option(
            `${props.worker || 'Trabajador'} · ${props.location || 'Lugar no disponible'}`,
            assignmentId,
            false,
            false
        );
        option.dataset.workerId = String(props.workerId || '');
        option.dataset.selectionLabel = `${props.worker || 'Trabajador'} · ${props.location || 'Lugar no disponible'}`;
        option.dataset.locationId = String(props.locationId || '');
        option.dataset.scheduleId = String(props.scheduleId || '');
        option.dataset.programTemporary = '1';
        assignmentField.appendChild(option);
    }

    function openProgramEvent(event) {
        const props = event.extendedProps || {};
        configureProgramEditor((props.stops || []).length ? 'route' : 'special');
        if (modalTitle) modalTitle.textContent = editorMode === 'route' ? 'Editar recorrido de trabajo' : 'Editar programación especial';
        idField.value = event.id;
        dateField.value = event.startStr.slice(0, 10);
        activityField.value = props.activity || '';
        notesField.value = props.notes || '';
        cancelButton.dataset.hasProgramMarks = props.hasProgramMarks ? '1' : '0';
        cancelButton.dataset.hasProgramTrips = props.hasProgramTrips ? '1' : '0';
        cancelButton.dataset.hasWorkCompletions = props.hasWorkCompletions ? '1' : '0';
        cancelButton.dataset.programMarksCount = String(Number(props.programMarksCount || 0));
        cancelButton.dataset.programTripsCount = String(Number(props.programTripsCount || 0));
        cancelButton.dataset.workCompletionsCount = String(Number(props.workCompletionsCount || 0));
        setProgramStops(props.stops || []);
        if (extraEntry) extraEntry.value = props.entryTime || '';
        if (extraExit) extraExit.value = props.exitTime || '';
        if (extraTolerance) extraTolerance.value = String(props.tolerance || 0);
        if (extraAdvance) extraAdvance.value = String(scheduleAdvanceMinutes(props.entryTime, props.entryStart));
        if (scheduleSourceField) scheduleSourceField.value = props.scheduleSource || 'template';
        updateProgramScheduleMode();
        updateProgramRulePreview();
        ensureEditedProgramWorkerOption(props);
        if (window.jQuery) {
            if (editorMode === 'route') {
                // El selector individual está oculto en recorridos. No debe
                // dispararse porque una asignación histórica podría no existir
                // allí y terminaría limpiando la selección múltiple.
                jQuery(singleAssignmentField).val('').trigger('change.select2');
                const assignmentId = String(props.assignmentId || '');
                Array.from(assignmentField.options).forEach(option => {
                    option.selected = option.value === assignmentId;
                });
                // Actualiza únicamente la interfaz de Select2. Los efectos del
                // cambio se ejecutan explícitamente para evitar que otro campo
                // oculto vuelva a borrar al trabajador seleccionado.
                jQuery(assignmentField).trigger('change.select2');
                useAssignmentDefaults();
                updateSelectedWorkersCount();
            } else {
                jQuery(singleAssignmentField).val(String(props.assignmentId || '')).trigger('change');
            }
            jQuery(locationField).val(String(props.locationId || '')).trigger('change');
            jQuery(scheduleField).val(String(props.scheduleId || '')).trigger('change');
        } else {
            if (editorMode === 'route') {
                Array.from(assignmentField.options).forEach(option => { option.selected = option.value === String(props.assignmentId || ''); });
                updateSelectedWorkersCount();
            } else if (singleAssignmentField) {
                singleAssignmentField.value = String(props.assignmentId || '');
            }
            locationField.value = props.locationId || '';
            scheduleField.value = props.scheduleId || '';
        }
        cancelButton.classList.remove('d-none');
        modal.show();
    }

    const calendar = new FullCalendar.Calendar(calendarElement, {
        locale: 'es',
        initialView: 'dayGridMonth',
        firstDay: 1,
        height: 'auto',
        selectable: true,
        dayMaxEvents: true,
        displayEventTime: false,
        headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,listMonth' },
        buttonText: { today: 'Hoy', month: 'Mes', week: 'Semana', list: 'Lista' },
        events: window.PERSONNEL_PROGRAM_EVENTS || [],
        dateClick(info) {
            // Un clic sobre una zona libre crea una programación nueva para la
            // fecha seleccionada, sin heredar al trabajador del último evento.
            resetProgram(info.dateStr, 'special');
            modal.show();
        },
        eventClick(info) {
            // Evitar que el clic sobre el nombre/evento llegue también a la celda
            // y vuelva a abrir el formulario como si fuera una programación nueva.
            info.jsEvent?.preventDefault();
            info.jsEvent?.stopPropagation();
            openProgramEvent(info.event);
        },
        eventDidMount(info) {
            const p = info.event.extendedProps || {};
            info.el.title = `${p.worker || ''}\n${p.schedule || ''} · ${p.location || ''}`;
        },
    });
    calendar.render();

    const routesCalendarElement = document.getElementById('personnelRoutesCalendar');
    let routesCalendar = null;
    if (routesCalendarElement) {
        routesCalendar = new FullCalendar.Calendar(routesCalendarElement, {
            locale: 'es', initialView: 'dayGridMonth', firstDay: 1, height: 'auto', selectable: true,
            dayMaxEvents: true, displayEventTime: false,
            headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,listMonth' },
            buttonText: { today: 'Hoy', month: 'Mes', week: 'Semana', list: 'Lista' },
            events: window.PERSONNEL_ROUTE_EVENTS || [],
            dateClick(info) { resetProgram(info.dateStr, 'route'); modal.show(); },
            eventClick(info) { info.jsEvent?.preventDefault(); info.jsEvent?.stopPropagation(); openProgramEvent(info.event); },
            eventDidMount(info) { const p=info.event.extendedProps||{}; info.el.title=`${p.worker||''}\n${p.location||''} · ${(p.stops||[]).length} lugares adicionales`; }
        });
        routesCalendar.render();
    }

    [extraEntry, extraAdvance, extraTolerance, extraExit].forEach((input) => input?.addEventListener('input', updateProgramRulePreview));
    scheduleSourceField?.addEventListener('change', updateProgramScheduleMode);
    addStopButton?.addEventListener('click', () => addProgramStop());

    function useAssignmentDefaults() {
        const option = assignmentField?.selectedOptions?.[0];
        if (!option || !option.value) return;
        const locationId = option.dataset.locationId || '';
        const scheduleId = option.dataset.scheduleId || '';
        if (window.jQuery) {
            jQuery(locationField).val(locationId).trigger('change');
            jQuery(scheduleField).val(scheduleId).trigger('change');
        } else {
            locationField.value = locationId;
            scheduleField.value = scheduleId;
        }
    }

    function updateSelectedWorkersCount() {
        if (!workersCount) return;
        const count = Array.from(assignmentField?.selectedOptions || []).length;
        workersCount.textContent = count ? `${count} ${count === 1 ? 'seleccionado' : 'seleccionados'}` : 'Ninguno seleccionado';
    }

    // Select2 administra su propio ciclo de eventos. Vincular mediante jQuery
    // garantiza que los valores habituales se carguen tanto al buscar como al
    // seleccionar al trabajador con teclado o mouse.
    if (window.jQuery) {
        jQuery(assignmentField).off('change.personnelProgramDefaults').on('change.personnelProgramDefaults', () => { useAssignmentDefaults(); updateSelectedWorkersCount(); });
        jQuery(singleAssignmentField).off('change.personnelProgramSingle').on('change.personnelProgramSingle', () => {
            const value = singleAssignmentField.value || '';
            jQuery(assignmentField).val(value ? [value] : []).trigger('change');
        });
    } else {
        assignmentField?.addEventListener('change', () => { useAssignmentDefaults(); updateSelectedWorkersCount(); });
        singleAssignmentField?.addEventListener('change', () => {
            Array.from(assignmentField.options).forEach(option => { option.selected = option.value === singleAssignmentField.value; });
            useAssignmentDefaults();
        });
    }

    document.getElementById('newProgramBtn')?.addEventListener('click', () => { resetProgram('', 'special'); modal.show(); });
    document.getElementById('newRouteProgramBtn')?.addEventListener('click', () => { resetProgram('', 'route'); modal.show(); });
    const applyProgramWorkerFilter = () => {
        const workerId = String(workerFilter.value || '');
        let visibleCount = 0;
        calendar.getEvents().forEach(event => {
            const visible = !workerId || workerId === 'all' || String(event.extendedProps.workerId) === workerId;
            event.setProp('display', visible ? 'block' : 'none');
            if (visible) visibleCount += 1;
        });
        const count = document.querySelector('#specialProgramsCount span');
        if (count) count.textContent = `${visibleCount} ${visibleCount === 1 ? 'programación especial' : 'programaciones especiales'}`;
    };
    const routeWorkerFilter = document.getElementById('routeWorkerFilter');
    const applyRouteWorkerFilter = () => {
        const workerId=String(routeWorkerFilter?.value||'');
        let visibleCount = 0;
        routesCalendar?.getEvents().forEach(item => {
            const visible = !workerId || workerId === 'all' || String(item.extendedProps.workerId) === workerId;
            item.setProp('display', visible ? 'block' : 'none');
            if (visible) visibleCount += 1;
        });
        const count = document.querySelector('#routeProgramsCount span');
        if (count) count.textContent = `${visibleCount} ${visibleCount === 1 ? 'recorrido' : 'recorridos'}`;
    };
    if (window.jQuery) {
        jQuery(workerFilter).off('change.programWorkerFilter').on('change.programWorkerFilter', applyProgramWorkerFilter);
        jQuery(routeWorkerFilter).off('change.routeWorkerFilter').on('change.routeWorkerFilter', applyRouteWorkerFilter);
    } else {
        workerFilter?.addEventListener('change', applyProgramWorkerFilter);
        routeWorkerFilter?.addEventListener('change', applyRouteWorkerFilter);
    }
    applyProgramWorkerFilter();
    applyRouteWorkerFilter();

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        try {
            const assignmentIds = Array.from(assignmentField.selectedOptions).map(option => option.value).filter(Boolean);
            if (!assignmentIds.length) throw new Error('Seleccione al menos un trabajador.');
            if (editorMode === 'special' && assignmentIds.length > 1) throw new Error('La programación especial se aplica a un trabajador. Para varios trabajadores utilice Recorridos de trabajo.');
            if (editorMode === 'route' && !stopsContainer?.children.length && !idField.value) throw new Error('Agregue al menos un lugar al recorrido.');
            let lastMessage = '';
            const targets = idField.value ? [assignmentIds[0]] : assignmentIds;
            for (const assignmentId of targets) {
                const body = new FormData(form);
                body.set('assignment_id', assignmentId);
                const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_programacion.php`, { method: 'POST', body });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la programación.');
                lastMessage = data.message || '';
            }
            const message = targets.length > 1 ? `Se crearon ${targets.length} programaciones con el mismo recorrido.` : lastMessage;
            await Swal.fire('Programación guardada', message, 'success');
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || String(error), 'warning');
        } finally { button.disabled = false; }
    });

    cancelButton.addEventListener('click', async () => {
        const hasMarks = cancelButton.dataset.hasProgramMarks === '1';
        const hasTrips = cancelButton.dataset.hasProgramTrips === '1';
        const hasCompletions = cancelButton.dataset.hasWorkCompletions === '1';
        if (hasMarks || hasTrips || hasCompletions) {
            const marksCount = Number(cancelButton.dataset.programMarksCount || 0);
            const tripsCount = Number(cancelButton.dataset.programTripsCount || 0);
            const completionsCount = Number(cancelButton.dataset.workCompletionsCount || 0);
            const records = [
                hasMarks ? `<li><strong>${marksCount}</strong> ${marksCount === 1 ? 'marcación registrada' : 'marcaciones registradas'}</li>` : '',
                hasTrips ? `<li><strong>${tripsCount}</strong> ${tripsCount === 1 ? 'desplazamiento iniciado' : 'desplazamientos iniciados'}</li>` : '',
                hasCompletions ? `<li><strong>${completionsCount}</strong> ${completionsCount === 1 ? 'trabajo finalizado' : 'trabajos finalizados'}</li>` : ''
            ].filter(Boolean);
            await Swal.fire({
                icon: 'info',
                title: editorMode === 'route' ? 'No se puede eliminar el recorrido' : 'No se puede eliminar la programación',
                html: `<p class="mb-2">Este registro ya fue utilizado por el trabajador:</p><ul class="text-start mb-2">${records.join('')}</ul><small class="text-muted">Debe conservarse para no alterar su asistencia ni el historial laboral.</small>`,
                confirmButtonText: 'Entendido'
            });
            return;
        }
        const answer = await Swal.fire({
            icon: 'warning',
            title: editorMode === 'route' ? '¿Eliminar recorrido de trabajo?' : '¿Eliminar programación especial?',
            html: `<p class="mb-2">${editorMode === 'route' ? 'Este recorrido' : 'Esta programación'} todavía no tiene registros propios y será retirado del calendario.</p><small class="text-muted">Las marcaciones realizadas en el horario habitual no se modificarán.</small>`,
            showCancelButton: true,
            confirmButtonText: '<i class="fa-solid fa-trash-can me-2"></i>Sí, eliminar',
            cancelButtonText: 'Volver',
            confirmButtonColor: '#dc3545'
        });
        if (!answer.isConfirmed) return;
        const body = new FormData(); body.append('csrf_token', csrf); body.append('id', idField.value);
        const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_programacion.php`, { method:'POST', body });
        const data = await response.json();
        if (!data.ok) return Swal.fire(data.title || 'Atención', data.message, 'warning');
        await Swal.fire('Programación eliminada', data.message, 'success');
        window.location.reload();
    });
}

function bindWorkerFileDelete() {
    document.querySelectorAll('.js-delete-worker-file').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar archivo?');
            if (!ok) return;
            const form = new FormData();
            form.append('csrf_token', csrf);
            form.append('id', button.dataset.id);
            form.append('type', button.dataset.type);
            const response = await fetch(personalServiceUrl('eliminar_archivo_personal.php'), { method: 'POST', body: form });
            const data = await response.json();
            if (data.ok) {
                window.location.reload();
            }
        });
    });
}

function initPersonalList() {
    const table = document.getElementById('personalTable');
    if (!table) return;

    if (window.jQuery && $.fn.DataTable && table.dataset.companyFilterBound !== '1') {
        table.dataset.companyFilterBound = '1';
        const hasSelectionColumn = !!table.querySelector('.js-worker-replica');
        const companyColumn = hasSelectionColumn ? 1 : 0;
        const normalizeSearchValue = (value) => String(value || '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();
        const companyNames = new Set(
            [...table.tBodies[0].rows].map(row => normalizeSearchValue(row.cells[companyColumn]?.textContent))
        );

        $.fn.dataTable.ext.search.push((settings, rowData) => {
            if (settings.nTable !== table) return true;
            const query = normalizeSearchValue(settings.oPreviousSearch?.sSearch);
            if (!query || !companyNames.has(query)) return true;
            const company = normalizeSearchValue($('<div>').html(rowData[companyColumn] || '').text());
            return company === query;
        });

        $(table).on('init.dt', () => {
            $(`#${table.id}_filter input`).attr('placeholder', 'Empresa, personal o DNI');
        });
    }

    table.querySelectorAll('.js-eliminar-personal').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar personal?');
            if (!ok) return;

            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id);

            const response = await fetch(personalServiceUrl('eliminar_personal.php'), { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                window.location.reload();
                return;
            }
            Swal.fire('Atención', data.message || 'No se pudo eliminar el personal.', 'warning');
        });
    });
}
function bindProgresoPersonalDelegado() {
    document.addEventListener('input', (event) => {
        const form = event.target.closest?.('#personalForm');
        if (form) actualizarProgresoPersonal(form);
    });

    document.addEventListener('change', (event) => {
        const form = event.target.closest?.('#personalForm');
        if (form) actualizarProgresoPersonal(form);
    });
}
function initProgresoPersonal() {
    const form = document.getElementById('personalForm');
    if (!form) return;

    const watched = form.querySelectorAll('input[name], select[name], .puesto-check, .personal-file');
    watched.forEach((field) => {
        field.addEventListener('input', () => actualizarProgresoPersonal(form));
        field.addEventListener('change', () => actualizarProgresoPersonal(form));
    });

    if (window.jQuery) {
        $(form).find('select[name="company_id"]').on('select2:select select2:clear change', () => actualizarProgresoPersonal(form));
    }

    actualizarProgresoPersonal(form);
}

function actualizarProgresoPersonal(form) {
    if (!form || form.id !== 'personalForm') return;

    const fields = [
        'company_id', 'full_name', 'document_number', 'blood_type',
        'address', 'phone', 'email', 'birth_date'
    ];
    let done = 0;

    fields.forEach((name) => {
        const field = form.querySelector(`[name="${name}"]`);
        if (field && String(field.value || '').trim() !== '') {
            done++;
        }
    });

    const recordId = String(form.querySelector('input[name="id"]')?.value || '0');
    const documentType = form.querySelector('[name="document_type"]');
    const documentNumber = form.querySelector('[name="document_number"]');
    if (documentType && String(documentType.value || '').trim() !== '' && (recordId !== '0' || String(documentNumber?.value || '').trim() !== '')) {
        done++;
    }

    if (tieneArchivoPersonal(form, 'photo')) done++;
    if (tieneArchivoPersonal(form, 'signature')) done++;
    if (form.querySelectorAll('.puesto-check:checked').length > 0) done++;

    const total = fields.length + 4;
    const progress = Math.round((done / total) * 100);
    const active = progress === 100;
    const box = form.querySelector('.estado-calculado-box');
    const badge = box?.querySelector('.badge');
    const label = box?.querySelector('small');
    const status = form.querySelector('input[name="status"]');

    box?.classList.toggle('estado-activo', active);
    box?.classList.toggle('estado-inactivo', !active);
    badge?.classList.toggle('text-bg-success', active);
    badge?.classList.toggle('text-bg-danger', !active);
    if (badge) badge.textContent = active ? 'Activo' : 'Inactivo';
    if (label) label.textContent = `Progreso: ${progress}%`;
    if (status) status.value = active ? '1' : '0';
}

function tieneArchivoPersonal(form, name) {
    const field = form.querySelector(`input[type="file"][name="${name}"]`);
    if (!field) return false;
    return field.files.length > 0 || field.dataset.existing === '1';
}
function bindPuestosTrabajo() {
    const control = document.querySelector('.puestos-control');
    if (!control) return;

    const input = document.getElementById('nuevoPuestoInput');
    const button = document.getElementById('agregarPuestoBtn');
    const grid = control.querySelector('.puestos-grid');

    control.addEventListener('change', () => {
        const form = control.closest('form');
        validarPuestosTrabajo(form);
        actualizarProgresoPersonal(form);
    });
    button?.addEventListener('click', () => agregarPuestoTrabajo(input, grid, control));
    control.addEventListener('click', (event) => {
        const deleteButton = event.target.closest?.('.js-eliminar-puesto');
        if (deleteButton) {
            event.preventDefault();
            event.stopPropagation();
            eliminarPuestoTrabajo(deleteButton, control);
        }
    });
    input?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            agregarPuestoTrabajo(input, grid, control);
        }
    });
}

async function agregarPuestoTrabajo(input, grid, control) {
    const nombre = (input?.value || '').trim();
    if (!nombre) return;

    const existe = Array.from(grid.querySelectorAll('.puesto-chip span')).some((span) => {
        return span.textContent.trim().toLowerCase() === nombre.toLowerCase();
    });

    if (existe) {
        Swal.fire('Atención', 'El puesto ya existe.', 'warning');
        return;
    }

    const form = control.closest('form');
    const body = new FormData();
    body.append('csrf_token', form?.querySelector('input[name="csrf_token"]')?.value || csrf);
    body.append('name', nombre);

    const button = document.getElementById('agregarPuestoBtn');
    if (button) button.disabled = true;

    try {
        const response = await fetch(personalServiceUrl('guardar_puesto.php'), { method: 'POST', body });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el puesto.', 'warning');
            return;
        }

        const id = `puesto_${data.id}`;
        if (document.getElementById(id)) {
            document.getElementById(id).checked = true;
        } else {
            grid.insertAdjacentHTML('beforeend', `
                <div class="puesto-item" data-position-id="${data.id}">
                    <input class="btn-check puesto-check" type="checkbox" name="positions[]" id="${id}" value="${data.id}" checked>
                    <label class="puesto-chip" for="${id}">
                        <i class="fa-solid fa-check"></i>
                        <span>${escapeHtml(data.text)}</span>
                    </label>
                    <button class="btn btn-sm btn-outline-danger puesto-delete-btn js-eliminar-puesto" type="button" data-id="${data.id}" data-name="${escapeHtml(data.text)}" title="Eliminar puesto">
                        <i class="fa-solid fa-trash"></i>
                    </button>
                </div>
            `);
        }

        input.value = '';
        validarPuestosTrabajo(form);
        actualizarProgresoPersonal(form);
        Swal.fire({ icon: 'success', title: 'Puesto guardado', timer: 1000, showConfirmButton: false });
    } catch (error) {
        Swal.fire('Atención', 'No se pudo guardar el puesto.', 'warning');
    } finally {
        if (button) button.disabled = false;
    }
}

async function eliminarPuestoTrabajo(button, control) {
    const item = button.closest('.puesto-item');
    const id = String(button.dataset.id || '').trim();
    const name = String(button.dataset.name || item?.querySelector('.puesto-chip span')?.textContent || 'puesto').trim();

    if (!id || !/^\d+$/.test(id)) {
        item?.remove();
        const form = control.closest('form');
        validarPuestosTrabajo(form);
        actualizarProgresoPersonal(form);
        return;
    }

    const result = await Swal.fire({
        title: '¿Eliminar puesto?',
        text: `Solo se eliminará "${name}" si no está asignado ni configurado en requisitos.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    });
    if (!result.isConfirmed) return;

    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('id', id);

    const response = await fetch(personalServiceUrl('eliminar_puesto.php'), { method: 'POST', body });
    const data = await response.json();
    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo eliminar el puesto.', 'warning');
        return;
    }

    item?.remove();
    const form = control.closest('form');
    validarPuestosTrabajo(form);
    actualizarProgresoPersonal(form);
    Swal.fire({ icon: 'success', title: 'Puesto eliminado', timer: 1200, showConfirmButton: false });
}
function validarPuestosTrabajo(form) {
    const control = form?.querySelector('.puestos-control');
    if (!control) return true;

    const ok = control.querySelectorAll('.puesto-check:checked').length > 0;
    control.classList.toggle('is-invalid', !ok);
    control.querySelector('.puestos-error')?.classList.toggle('d-none', ok);
    return ok;
}

function initPmiMasivo() {
    const form = document.getElementById('pmiMasivoForm');
    if (!form) return;

    const rows = Array.from(form.querySelectorAll('tbody tr'));
    const filtro = document.getElementById('filtroMasivo');
    rows.forEach((row) => bindMasivoRow(row));
    bindBulkRequirements(form, rows);

    filtro?.addEventListener('input', () => filtrarPmiMasivo(rows, filtro.value, form));

    document.getElementById('seleccionarTodosMasivo')?.addEventListener('click', () => {
        const visibleRows = rows.filter((row) => !row.classList.contains('d-none'));
        if (!visibleRows.length) {
            Swal.fire('Atención', 'No hay registros visibles para seleccionar.', 'warning');
            return;
        }

        const shouldCheck = visibleRows.some((row) => !row.querySelector('.masivo-check')?.checked);
        visibleRows.forEach((row) => {
            const check = row.querySelector('.masivo-check');
            if (check) {
                check.checked = shouldCheck;
                toggleMasivoRow(row, shouldCheck);
            }
        });
        updateBulkMode(form, rows);
    });

    form.addEventListener('submit', guardarPmiMasivo);
}


function bindBulkRequirements(form, rows) {
    form.querySelectorAll('.bulk-requirement-check').forEach((check) => {
        check.addEventListener('change', () => {
            const file = check.closest('.bulk-requirement-item')?.querySelector('.bulk-requirement-file');
            if (file) {
                file.disabled = !check.checked;
                file.required = check.checked;
                if (!check.checked) file.value = '';
            }
            updateBulkMode(form, rows);
        });
    });
}

function bulkRequirementsActive(form) {
    return Array.from(form.querySelectorAll('.bulk-requirement-check')).some((check) => check.checked);
}

function updateBulkMode(form, rows) {
    const bulkActive = bulkRequirementsActive(form);
    rows.forEach((row) => {
        const selected = !!row.querySelector('.masivo-check')?.checked;
        row.querySelectorAll('.masivo-bypass-bulk').forEach((field) => {
            field.disabled = bulkActive || !selected;
            field.required = !bulkActive;
            if (bulkActive && field.type === 'file') {
                field.value = '';
                row.querySelector('.quitar-documento-masivo')?.classList.add('d-none');
            }
        });
    });
}

function validateBulkRequirements(form) {
    const checked = Array.from(form.querySelectorAll('.bulk-requirement-check:checked'));
    if (!checked.length) {
        Swal.fire('Atención', 'Seleccione SCTR o VIDA LEY en la aplicación masiva.', 'warning');
        return false;
    }

    for (const check of checked) {
        const file = check.closest('.bulk-requirement-item')?.querySelector('.bulk-requirement-file');
        const label = check.closest('.bulk-requirement-item')?.querySelector('.form-check-label')?.textContent?.trim() || 'requisito';
        if (!file || !file.files.length) {
            Swal.fire('Atención', `Adjunte el documento PDF para ${label}.`, 'warning');
            return false;
        }
    }
    return true;
}
function validateBulkDates(form) {
    const registrationDate = form.querySelector('[name="registration_date"]')?.value || '';
    const startDate = form.querySelector('[name="start_date"]')?.value || '';
    const endDate = form.querySelector('[name="end_date"]')?.value || '';

    if (!registrationDate || !startDate || !endDate) {
        Swal.fire('Atención', 'Complete F. Registro, F. Inicio y F. Fin en la aplicación masiva.', 'warning');
        return false;
    }

    if (endDate < startDate) {
        Swal.fire('Atención', 'F. Fin no puede ser menor a F. Inicio.', 'warning');
        return false;
    }

    return true;
}
function filtrarPmiMasivo(rows, value, form = null) {
    const terminos = normalizarTexto(value).split(/\s+/).filter(Boolean);

    rows.forEach((row) => {
        const texto = normalizarTexto(row.dataset.filter || row.textContent || '');
        const visible = terminos.every((term) => texto.includes(term));
        row.classList.toggle('d-none', !visible);

        if (!visible) {
            const check = row.querySelector('.masivo-check');
            if (check?.checked) {
                check.checked = false;
                toggleMasivoRow(row, false);
            }
        }
    });

    if (form) updateBulkMode(form, rows);
}

function normalizarTexto(value) {
    return String(value || '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .trim();
}
function bindMasivoRow(row) {
    const check = row.querySelector('.masivo-check');
    const file = row.querySelector('.masivo-file');
    const removeFile = row.querySelector('.quitar-documento-masivo');

    check?.addEventListener('change', () => {
        toggleMasivoRow(row, check.checked);
        const form = row.closest('form');
        if (form) updateBulkMode(form, Array.from(form.querySelectorAll('tbody tr')));
    });
    file?.addEventListener('change', () => {
        removeFile?.classList.toggle('d-none', !file.files.length);
    });
    removeFile?.addEventListener('click', () => {
        file.value = '';
        removeFile.classList.add('d-none');
    });
}

function toggleMasivoRow(row, enabled) {
    row.classList.toggle('table-active', enabled);
    row.querySelectorAll('.masivo-required').forEach((field) => {
        field.disabled = !enabled;
        if (!enabled && field.type === 'file') {
            field.value = '';
            row.querySelector('.quitar-documento-masivo')?.classList.add('d-none');
        }
    });
}


function resetPmiMasivoForm(form) {
    form.reset();
    form.classList.remove('was-validated');
    form.querySelectorAll('.is-valid, .is-invalid').forEach((field) => {
        field.classList.remove('is-valid', 'is-invalid');
    });

    const today = localDateValue();
    const registrationDate = document.getElementById('bulkRegistrationDate');
    const startDate = document.getElementById('bulkStartDate');
    const endDate = document.getElementById('bulkEndDate');
    if (registrationDate) registrationDate.value = today;
    if (startDate) startDate.value = today;
    if (endDate) endDate.value = '';

    const filtro = document.getElementById('filtroMasivo');
    if (filtro) filtro.value = '';

    const rows = Array.from(form.querySelectorAll('tbody tr'));
    rows.forEach((row) => {
        row.classList.remove('d-none', 'table-active');
        row.querySelector('.masivo-check').checked = false;
        row.querySelectorAll('.masivo-required').forEach((field) => {
            field.disabled = true;
            field.required = true;
            if (field.type === 'file') field.value = '';
        });
        row.querySelector('.quitar-documento-masivo')?.classList.add('d-none');
    });

    form.querySelectorAll('.bulk-requirement-check').forEach((check) => {
        check.checked = false;
    });
    form.querySelectorAll('.bulk-requirement-file').forEach((field) => {
        field.value = '';
        field.disabled = true;
        field.required = false;
    });

    updateBulkMode(form, rows);
}
async function guardarPmiMasivo(event) {
    event.preventDefault();

    const form = event.currentTarget;
    const selectedRows = Array.from(form.querySelectorAll('.masivo-check:checked')).map((check) => check.closest('tr'));
    if (!selectedRows.length) {
        Swal.fire('Atención', 'Seleccione al menos un registro.', 'warning');
        return;
    }

    if (!validateBulkRequirements(form)) return;
    if (!validateBulkDates(form)) return;

    for (const row of selectedRows) {
        const invalid = Array.from(row.querySelectorAll(bulkRequirementsActive(form) ? '.masivo-required:not(.masivo-bypass-bulk)' : '.masivo-required')).some((field) => !field.value);
        if (invalid) {
            Swal.fire('Atención', 'Complete todos los campos obligatorios de los registros seleccionados.', 'warning');
            return;
        }
    }

    const response = await fetch(`${BASE_URL}/servicios/guardar_requisitos_masivos.php`, {
        method: 'POST',
        body: new FormData(form)
    });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo guardar la carga masiva.', 'warning');
        return;
    }

    const extra = data.errors?.length ? `<br><small>${data.errors.join('<br>')}</small>` : '';
    const selectedCount = selectedRows.length;
    await Swal.fire('Guardado', `Se guardaron ${selectedCount} registro(s).${extra}`, 'success');
    resetPmiMasivoForm(form);
}

function initRequirementsModule() {
    const workerSearch = $('#workerSearch');
    if (!workerSearch.length) return;
    const companyFilter = document.getElementById('pmiCompanyFilter');
    if (companyFilter) {
        $(companyFilter).select2({
            theme: 'bootstrap4',
            width: '100%',
            minimumResultsForSearch: 0,
            placeholder: 'Buscar empresa'
        });
    }

    requirementModal = new bootstrap.Modal(document.getElementById('requirementModal'));
    bindPmiCatalogOrder();
    const replicateModalElement = document.getElementById('replicateRequirementModal');
    if (replicateModalElement) {
        replicateRequirementModal = new bootstrap.Modal(replicateModalElement);
        document.getElementById('confirmReplicateRequirementBtn')?.addEventListener('click', confirmReplicateRequirement);
    }
    const replicateAllModalElement = document.getElementById('replicateAllRequirementsModal');
    if (replicateAllModalElement) {
        replicateAllRequirementsModal = new bootstrap.Modal(replicateAllModalElement);
        document.getElementById('replicateAllRequirementsBtn').addEventListener('click', openReplicateAllRequirements);
        document.getElementById('confirmReplicateAllRequirementsBtn').addEventListener('click', confirmReplicateAllRequirements);
        ['replicateAllSourceList', 'replicateAllTargetList'].forEach(id => document.getElementById(id).addEventListener('change', updateReplicateAllSelection));
        [['replicateAllSourceSelect', '.replicate-all-source'], ['replicateAllTargetSelect', '.replicate-all-target']].forEach(([id, selector]) => {
            document.getElementById(id).addEventListener('change', event => {
                document.querySelectorAll(selector).forEach(input => { input.checked = event.target.checked; });
                updateReplicateAllSelection();
            });
        });
    }

    workerSearch.select2({
        theme: 'bootstrap4',
        width: '100%',
        placeholder: 'Escriba nombre o documento',
        ajax: {
            url: personalServiceUrl('buscar_personal.php'),
            dataType: 'json',
            delay: 250,
            data: (params) => ({ q: params.term || '', empresa_id: companyFilter?.value || '' })
        }
    });

    workerSearch.on('select2:select', (event) => loadWorker(event.params.data.id));
    $(companyFilter).on('change', () => {
        workerSearch.select2('close');
        workerSearch.empty().val(null).trigger('change');
        currentWorkerId = null;
        currentPositionId = null;
        document.getElementById('requirementsWorkspace').classList.add('d-none');
        renderWorkerBankAccounts([]);
        const url = new URL(window.location.href);
        ['worker_id', 'puesto_id', 'requisito_id', 'requisito_nombre', 'requisito_registro_id'].forEach(key => url.searchParams.delete(key));
        window.history.replaceState(null, '', url);
    });
    document.getElementById('positionSelect').addEventListener('change', (event) => {
        currentPositionId = event.target.value;
        openRequirementFolders.clear();
        requirementSearchTerm = '';
        const requirementSearchInput = document.getElementById('requirementSearchInput');
        if (requirementSearchInput) requirementSearchInput.value = '';
        loadRequirements();
    });
    document.getElementById('requirementSearchForm')?.addEventListener('submit', (event) => {
        event.preventDefault();
        requirementSearchTerm = document.getElementById('requirementSearchInput').value.trim();
        separatorPlacementId = null;
        selectedSeparatorSlots.clear();
        renderRequirements();
    });

    $('#requirementSelect').select2({
        theme: 'bootstrap4',
        dropdownParent: $('#requirementModal'),
        width: '100%',
        placeholder: 'Buscar requisito',
        ajax: {
            url: personalServiceUrl('catalogo_requisitos.php'),
            dataType: 'json',
            delay: 200,
            data: (params) => ({ q: params.term || '', puesto_id: currentPositionId || 0 })
        }
    });

    document.getElementById('addRequirementBtn').addEventListener('click', openAddRequirement);
    document.getElementById('downloadRequirementsBtn').addEventListener('click', downloadRequirementsBundle);
    document.getElementById('downloadSelectedRequirementsBtn')?.addEventListener('click', downloadSelectedRequirementsBundle);
    document.getElementById('deleteAllRequirementsBtn')?.addEventListener('click', deleteAllRequirements);
    document.getElementById('createRequirementFolderBtn')?.addEventListener('click', createRequirementFolderWithSelection);
    document.getElementById('restoreRequirementOrderBtn')?.addEventListener('click', restoreRequirementOrder);
    document.getElementById('addRequirementSeparatorBtn')?.addEventListener('click', () => {
        if (separatorPlacementId !== null) { separatorPlacementId = null; selectedSeparatorSlots.clear(); renderRequirements(); return; }
        startRequirementSeparatorPlacement(0);
    });
    document.getElementById('saveRequirementSeparatorsBtn')?.addEventListener('click', saveSelectedRequirementSeparators);
    document.getElementById('deleteSelectedRequirementSeparatorBtn')?.addEventListener('click', () => {
        if (separatorPlacementId > 0) deleteRequirementSeparator(separatorPlacementId);
    });
    document.querySelector('#requirementsTable tbody')?.addEventListener('click', (event) => {
        const place = event.target.closest('.requirement-separator-place');
        if (place) {
            if (separatorPlacementId) saveRequirementSeparatorPlacement(separatorPlacementId, place.dataset.scopeType, Number(place.dataset.scopeId), Number(place.dataset.afterItemId));
            else {
                const key = `${place.dataset.scopeType}:${Number(place.dataset.scopeId)}:${Number(place.dataset.afterItemId)}`;
                if (selectedSeparatorSlots.has(key)) selectedSeparatorSlots.delete(key); else selectedSeparatorSlots.add(key);
                renderRequirements();
            }
            return;
        }
        const moveSeparator = event.target.closest('.requirement-separator-move');
        if (moveSeparator) { startRequirementSeparatorPlacement(Number(moveSeparator.dataset.separatorId)); return; }
        const toggle = event.target.closest('.requirement-folder-toggle');
        if (!toggle) return;
        const id = String(toggle.dataset.folderId);
        if (openRequirementFolders.has(id)) openRequirementFolders.delete(id);
        else openRequirementFolders.add(id);
        renderRequirements();
    });
    document.getElementById('selectAllRequirements')?.addEventListener('change', (event) => {
        document.querySelectorAll('.requirement-download-check').forEach((input) => { input.checked = event.target.checked; });
    });
    document.getElementById('requirementForm').addEventListener('submit', saveRequirement);
    const requirementPresets = document.getElementById('requirementValidityPresets');
    const requirementStart = document.getElementById('startDate');
    const requirementEnd = document.getElementById('endDate');
    const presetButtons = [...requirementPresets.querySelectorAll('[data-preset]')];
    const presetEnd = (value, preset) => {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return '';
        const [year, month, day] = value.split('-').map(Number);
        const start = new Date(year, month - 1, day, 12);
        if (start.getFullYear() !== year || start.getMonth() !== month - 1 || start.getDate() !== day) return '';
        let end;
        if (preset === 'month' || preset === '3months') {
            const targetMonth = new Date(year, month - 1 + (preset === 'month' ? 1 : 3), 1, 12);
            const lastDay = new Date(targetMonth.getFullYear(), targetMonth.getMonth() + 1, 0, 12).getDate();
            end = new Date(targetMonth.getFullYear(), targetMonth.getMonth(), Math.min(day, lastDay), 12);
        }
        else if (preset === 'year') end = new Date(year, 11, 31, 12);
        else {
            const months = preset === '6months' ? 6 : preset === '1year' ? 12 : 24;
            const targetMonth = new Date(year, month - 1 + months, 1, 12);
            const lastDay = new Date(targetMonth.getFullYear(), targetMonth.getMonth() + 1, 0, 12).getDate();
            end = new Date(targetMonth.getFullYear(), targetMonth.getMonth(), Math.min(day, lastDay), 12);
            end.setDate(end.getDate() - 1);
        }
        return localDateValue(end);
    };
    const syncPresets = () => {
        const match = presetButtons.find(button => requirementEnd.value && presetEnd(requirementStart.value, button.dataset.preset) === requirementEnd.value);
        presetButtons.forEach(button => {
            const selected = button === match;
            button.classList.toggle('btn-primary', selected);
            button.classList.toggle('btn-outline-primary', !selected);
            button.setAttribute('aria-pressed', String(selected));
        });
    };
    presetButtons.forEach(button => button.addEventListener('click', () => {
        if (!requirementStart.value) { requirementStart.reportValidity(); return; }
        requirementEnd.value = presetEnd(requirementStart.value, button.dataset.preset);
        syncPresets();
    }));
    document.getElementById('requirementStartTodayBtn')?.addEventListener('click', () => {
        requirementStart.value = localDateValue();
        requirementStart.dispatchEvent(new Event('input', { bubbles: true }));
        requirementStart.dispatchEvent(new Event('change', { bubbles: true }));
    });
    requirementStart.addEventListener('input', syncPresets);
    requirementEnd.addEventListener('input', syncPresets);
    document.getElementById('requirementModal').addEventListener('show.bs.modal', syncPresets);
    document.getElementById('requirementDocumentType')?.addEventListener('change', updateRequirementDocumentFields);
    document.getElementById('requirementDuplicateSelectAll')?.addEventListener('change', (event) => {
        document.querySelectorAll('.requirement-duplicate-check').forEach((input) => { input.checked = event.target.checked; });
    });
    document.getElementById('requirementDuplicatePositions')?.addEventListener('change', () => {
        const inputs = [...document.querySelectorAll('.requirement-duplicate-check')];
        document.getElementById('requirementDuplicateSelectAll').checked = inputs.length > 0 && inputs.every(input => input.checked);
    });
    document.getElementById('newCatalogRequirementBtn')?.addEventListener('click', addCatalogRequirement);
    document.getElementById('editCatalogRequirementBtn')?.addEventListener('click', editCatalogRequirement);
    document.getElementById('deleteCatalogRequirementBtn')?.addEventListener('click', deleteCatalogRequirement);
    document.getElementById('quickPhotoInput')?.addEventListener('change', uploadQuickPhoto);

    if (window.pmiPersonalWorkerId) loadWorker(window.pmiPersonalWorkerId);
}

async function loadWorker(id) {
    currentWorkerId = id;
    renderWorkerBankAccounts([]);
    requirementSearchTerm = '';
    const requirementSearchInput = document.getElementById('requirementSearchInput');
    if (requirementSearchInput) requirementSearchInput.value = '';
    separatorPlacementId = null;
    selectedSeparatorSlots.clear();
    const replicateAllButton = document.getElementById('replicateAllRequirementsBtn');
    if (replicateAllButton) replicateAllButton.disabled = true;
    const deleteAllButton = document.getElementById('deleteAllRequirementsBtn');
    if (deleteAllButton) deleteAllButton.disabled = true;
    requirementRows = [];
    openRequirementFolders.clear();
    const response = await fetch(`${personalServiceUrl('perfil_personal.php')}?id=${id}`);
    const data = await response.json();
    if (!data.ok) return;
    if (currentWorkerId !== id) return;

    const worker = data.worker;
    document.getElementById('requirementsWorkspace').classList.remove('d-none');
    document.getElementById('workerPhoto').src = worker.photo_path ? `${BASE_URL}/${worker.photo_path}` : `${BASE_URL}/recursos/imagen_referencial.php`;
    setWorkerImageDownload('downloadWorkerPhoto', id, 'foto', Boolean(worker.photo_path));
    setWorkerImageDownload('downloadWorkerSignature', id, 'firma', Boolean(worker.signature_path));
    document.getElementById('workerDocument').textContent = `${worker.document_type}: ${worker.document_number}`;
    document.getElementById('workerName').textContent = worker.full_name;
    const workerBloodType = document.getElementById('workerBloodType');
    const workerPhone = document.getElementById('workerPhone');
    const workerAddress = document.getElementById('workerAddress');
    const workerEmail = document.getElementById('workerEmail');
    if (workerBloodType) workerBloodType.textContent = worker.blood_type || '—';
    if (workerPhone) workerPhone.textContent = worker.phone || '—';
    if (workerAddress) workerAddress.textContent = worker.address || '—';
    if (workerEmail) workerEmail.textContent = worker.email || '—';
    const birthDate = worker.birth_date && /^\d{4}-\d{2}-\d{2}$/.test(worker.birth_date) ? worker.birth_date.split('-').reverse().join('/') : '—';
    const workerBirthDate = document.getElementById('workerBirthDate');
    if (workerBirthDate) workerBirthDate.textContent = birthDate;
    document.getElementById('workerCompany').textContent = worker.company || '';
    document.getElementById('workerPositions').textContent = data.positions.map((p) => p.name).join(', ');
    renderWorkerBankAccounts(data.bank_accounts || [], worker.full_name);
    currentWorkerPositions = data.positions || [];
    document.getElementById('workerActive').checked = Number(worker.status) === 1;

    const select = document.getElementById('positionSelect');
    select.innerHTML = data.positions.map((p) => `<option value="${p.id}">${escapeHtml(p.name)}</option>`).join('');
    const linkedPosition = new URLSearchParams(location.search).get('puesto_id');
    if (linkedPosition && [...select.options].some(option => option.value === linkedPosition)) select.value = linkedPosition;
    currentPositionId = select.value || null;
    await loadRequirements();
    const linkedParams = new URLSearchParams(location.search);
    const highlightedId = linkedParams.get('resaltar_requisito');
    if (/^[1-9]\d*$/.test(highlightedId || '')) {
        const target = requirementRows.find(row => String(row.id) === highlightedId);
        if (target) {
            if (target.folder_id) { openRequirementFolders.add(String(target.folder_id)); renderRequirements(); }
            const item = [...document.querySelectorAll('#requirementsTable tbody tr[data-requirement-row-id]')]
                .find(row => row.dataset.requirementRowId === highlightedId);
            if (item) {
                item.classList.add('requirement-origin-highlight');
                item.scrollIntoView({behavior: 'smooth', block: 'center', inline: 'nearest'});
                setTimeout(() => item.classList.remove('requirement-origin-highlight'), 8000);
            }
        } else {
            const notice = document.createElement('div');
            notice.className = 'alert alert-info mt-2';
            notice.textContent = 'El requisito no está disponible para este trabajador y puesto.';
            document.getElementById('requirementsWorkspace').prepend(notice);
        }
        const clean = new URL(location.href);
        clean.searchParams.delete('resaltar_requisito');
        history.replaceState(null, '', clean);
    }
    const linkedRequirement = Number(linkedParams.get('requisito_registro_id'));
    if (linkedRequirement && requirementRows.some(row => Number(row.id) === linkedRequirement) && window.pmiPersonalReadOnly !== true) {
        openEditRequirement(linkedRequirement);
    } else if (!linkedRequirement && window.pmiPersonalReadOnly !== true) {
        const catalogId = Number(linkedParams.get('requisito_id'));
        const catalogName = linkedParams.get('requisito_nombre');
        if (catalogId > 0 && catalogName) {
            openAddRequirement();
            $('#requirementSelect').append(new Option(catalogName, catalogId, true, true)).trigger('change');
        }
    }
}

function renderWorkerBankAccounts(accounts, workerName = '') {
    const empty = document.getElementById('workerBankAccountsEmpty');
    const button = document.getElementById('workerBankAccountsViewBtn');
    const body = document.getElementById('workerBankAccountsViewBody');
    if (!empty || !button || !body) return;

    body.replaceChildren();
    const hasAccounts = Array.isArray(accounts) && accounts.length > 0;
    empty.classList.toggle('d-none', hasAccounts);
    button.classList.toggle('d-none', !hasAccounts);
    if (!hasAccounts) return;

    document.getElementById('workerBankAccountsViewTitle').textContent = `Cuentas bancarias de ${workerName}`;
    accounts.forEach(account => {
        const row = body.insertRow();
        [account.bank_name, account.account_number, account.currency === 'USD' ? 'Dólares (USD)' : 'Soles (PEN)', account.cci].forEach(value => {
            row.insertCell().textContent = value || '-';
        });
        const walletCell = row.insertCell();
        if (account.wallets?.length) {
            account.wallets.forEach(wallet => {
                const line = document.createElement('div');
                line.textContent = `${wallet.name}: ${wallet.number}`;
                walletCell.append(line);
            });
        } else {
            walletCell.textContent = '—';
        }
    });
}

function setWorkerImageDownload(elementId, workerId, type, available) {
    const link = document.getElementById(elementId);
    if (!link) return;
    link.href = available ? `${personalServiceUrl('descargar_archivo_personal.php')}?worker_id=${encodeURIComponent(workerId)}&tipo=${type}` : '#';
    link.classList.toggle('disabled', !available);
    link.setAttribute('aria-disabled', available ? 'false' : 'true');
    link.tabIndex = available ? 0 : -1;
    link.title = available ? `Descargar ${type}` : `No hay ${type} disponible`;
}

function bindPmiCatalogOrder() {
    const modal = document.getElementById('pmiCatalogOrderModal');
    if (!modal) return;
    const form = document.getElementById('pmiCatalogOrderForm');
    const list = document.getElementById('pmiCatalogOrderList');
    const status = document.getElementById('pmiCatalogOrderStatus');
    const save = form.querySelector('[type="submit"]');
    const endpoint = personalServiceUrl('orden_catalogo_requisitos_pmi.php');
    let version = '';
    let request = null;
    let dragged = null;
    let dropTarget = null;

    const clearDrop = () => {
        dropTarget?.classList.remove('requirement-drop-before', 'requirement-drop-after');
        dropTarget = null;
    };
    modal.addEventListener('show.bs.modal', async () => {
        request?.abort();
        const controller = new AbortController();
        request = controller;
        version = '';
        save.disabled = true;
        list.replaceChildren();
        status.textContent = 'Cargando requisitos…';
        try {
            const response = await fetch(endpoint, {signal: controller.signal});
            const data = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !data.ok) throw new Error(data.message);
            version = data.version;
            list.innerHTML = data.rows.map(row => `
                <li class="list-group-item d-flex align-items-center gap-2 py-2 requirement-drag-handle" draggable="true" data-catalog-id="${Number(row.id)}">
                    <button type="button" class="pmi-catalog-move" title="Mover a otra posición" aria-label="Mover ${escapeHtml(row.name)} a otra posición"><i class="fa-solid fa-arrow-up-short-wide" aria-hidden="true"></i></button>
                    <span class="pmi-catalog-order-name flex-grow-1">${escapeHtml(row.name)}</span>
                </li>`).join('');
            status.textContent = data.rows.length ? '' : 'El catálogo está vacío.';
            save.disabled = data.rows.length === 0;
        } catch (error) {
            if (!controller.signal.aborted) status.textContent = error instanceof SyntaxError ? 'No se pudo cargar el catálogo.' : error.message || 'No se pudo cargar el catálogo.';
        }
    });
    modal.addEventListener('hide.bs.modal', event => {
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        request?.abort();
    });
    list.addEventListener('click', async event => {
        const button = event.target.closest('.pmi-catalog-move');
        if (!button || save.disabled) return;
        const row = button.closest('li[data-catalog-id]');
        const rows = Array.from(list.children);
        const current = rows.indexOf(row) + 1;
        const result = await Swal.fire({
            title: 'Mover requisito',
            text: row.querySelector('.pmi-catalog-order-name').textContent,
            input: 'number',
            inputLabel: `Nueva posición (1–${rows.length})`,
            inputValue: current,
            inputAttributes: {min: 1, max: rows.length, step: 1},
            didOpen: () => Swal.getInput()?.select(),
            showCancelButton: true,
            confirmButtonText: 'Mover',
            cancelButtonText: 'Cancelar',
            inputValidator: value => {
                const position = Number(value);
                if (!value || !Number.isInteger(position) || position < 1 || position > rows.length) {
                    return `Ingrese una posición entre 1 y ${rows.length}.`;
                }
            }
        });
        if (!result.isConfirmed) return;
        const position = Number(result.value);
        if (position < current) rows[position - 1].before(row);
        else if (position > current) rows[position - 1].after(row);
        row.scrollIntoView({block: 'nearest'});
    });
    list.addEventListener('dragstart', event => {
        const row = event.target.closest('li[data-catalog-id]');
        if (!row || save.disabled) {
            event.preventDefault();
            return;
        }
        dragged = row;
        event.dataTransfer.setData('text/plain', dragged.dataset.catalogId);
        event.dataTransfer.effectAllowed = 'move';
        dragged.classList.add('requirement-is-dragging');
    });
    list.addEventListener('dragover', event => {
        const target = event.target.closest('li');
        clearDrop();
        if (!dragged || !target || target === dragged) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        const rect = target.getBoundingClientRect();
        target.classList.add(event.clientY < rect.top + rect.height / 2 ? 'requirement-drop-before' : 'requirement-drop-after');
        dropTarget = target;
    });
    list.addEventListener('drop', event => {
        if (!dragged || !dropTarget || event.target.closest('li') !== dropTarget) return;
        event.preventDefault();
        const placement = dropTarget.classList.contains('requirement-drop-before') ? 'before' : 'after';
        dropTarget[placement](dragged);
        clearDrop();
    });
    list.addEventListener('dragend', () => {
        dragged?.classList.remove('requirement-is-dragging');
        dragged = null;
        clearDrop();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled) return;
        save.disabled = true;
        form.setAttribute('aria-busy', 'true');
        status.textContent = 'Guardando orden…';
        const order = Array.from(list.children, row => Number(row.dataset.catalogId));
        const body = new URLSearchParams({csrf_token: csrf, order: JSON.stringify(order), version});
        try {
            const response = await fetch(endpoint, {method: 'POST', body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message);
            form.removeAttribute('aria-busy');
            bootstrap.Modal.getInstance(modal).hide();
        } catch (error) {
            status.textContent = error instanceof SyntaxError ? 'No se pudo guardar el orden.' : error.message || 'No se pudo guardar el orden.';
            return;
        } finally {
            form.removeAttribute('aria-busy');
            save.disabled = false;
        }
        try {
            await loadRequirements();
        } catch {
            Swal.fire('Orden guardado', 'Actualice la página para ver el nuevo orden.', 'info');
        }
    });
}

async function loadRequirements() {
    const workerId = currentWorkerId;
    const positionId = currentPositionId;
    if (!workerId || !positionId) return;
    const response = await fetch(`${personalServiceUrl('listar_requisitos.php')}?trabajador_id=${workerId}&puesto_id=${positionId}&t=${Date.now()}`);
    const data = await response.json();
    if (workerId !== currentWorkerId || positionId !== currentPositionId) return;
    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudieron cargar los requisitos.', 'warning');
        return;
    }
    requirementRows = data.rows || [];
    const replicateAllButton = document.getElementById('replicateAllRequirementsBtn');
    if (replicateAllButton) replicateAllButton.disabled = !requirementRows.some(row => row.can_modify === true) || !currentWorkerPositions.some(position => Number(position.id) !== Number(currentPositionId));
    const deleteAllButton = document.getElementById('deleteAllRequirementsBtn');
    if (deleteAllButton) deleteAllButton.disabled = !requirementRows.length || !requirementRows.every(row => row.can_modify === true);
    requirementFolders = data.folders || [];
    requirementSeparators = data.separators || [];
    const validFolderIds = new Set(requirementFolders.map(folder => String(folder.id)));
    openRequirementFolders.forEach(id => { if (!validFolderIds.has(id)) openRequirementFolders.delete(id); });
    renderRequirements();
}

function renderRequirements() {
    const search = requirementSearchTerm.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const restoreButton = document.getElementById('restoreRequirementOrderBtn');
    if (restoreButton) restoreButton.disabled = requirementOrderSaving || !requirementRows.length;
    const separatorButton = document.getElementById('addRequirementSeparatorBtn');
    if (separatorButton) {
        separatorButton.innerHTML = separatorPlacementId !== null ? '<i class="fa-solid fa-xmark me-1"></i>Cancelar' : '<i class="fa-solid fa-minus me-1"></i>Separador';
        separatorButton.disabled = !!search;
    }
    const deleteAllButton = document.getElementById('deleteAllRequirementsBtn');
    if (deleteAllButton) deleteAllButton.disabled = !!search || !requirementRows.length || !requirementRows.every(row => row.can_modify === true);
    const replicateAllButton = document.getElementById('replicateAllRequirementsBtn');
    if (replicateAllButton) replicateAllButton.disabled = !!search || !requirementRows.some(row => row.can_modify === true) || !currentWorkerPositions.some(position => Number(position.id) !== Number(currentPositionId));
    document.getElementById('deleteSelectedRequirementSeparatorBtn')?.classList.toggle('d-none', !(separatorPlacementId > 0));
    const saveSeparatorsButton = document.getElementById('saveRequirementSeparatorsBtn');
    if (saveSeparatorsButton) {
        saveSeparatorsButton.classList.toggle('d-none', separatorPlacementId !== 0);
        saveSeparatorsButton.disabled = selectedSeparatorSlots.size === 0;
        saveSeparatorsButton.innerHTML = `<i class="fa-solid fa-check me-1"></i>Guardar ${selectedSeparatorSlots.size || ''} separador${selectedSeparatorSlots.size === 1 ? '' : 'es'}`;
    }
    const selectAllRequirements = document.getElementById('selectAllRequirements');
    if (selectAllRequirements) selectAllRequirements.checked = false;
    const tbody = document.querySelector('#requirementsTable tbody');
    tbody.innerHTML = '';
    const orderCompare = (left, right, field) => {
        const leftOrder = Number(left[field]) || Number.MAX_SAFE_INTEGER;
        const rightOrder = Number(right[field]) || Number.MAX_SAFE_INTEGER;
        return leftOrder - rightOrder || String(left.requirement || left.name).localeCompare(String(right.requirement || right.name), 'es') || Number(left.id) - Number(right.id);
    };
    const catalogOrderCompare = (left, right) =>
        (Number(left.pmi_catalog_order) || Number.MAX_SAFE_INTEGER) - (Number(right.pmi_catalog_order) || Number.MAX_SAFE_INTEGER);
    const canDragOrder = !search && separatorPlacementId === null && window.pmiCanReplicateRequirement === true && window.pmiPersonalReadOnly !== true;
    const orderAttributes = (kind, id, folderId = 0) => canDragOrder ? `data-order-kind="${kind}" data-order-id="${Number(id)}" data-order-scope="${Number(folderId) || 0}"` : '';
    const orderCellAttributes = canDragOrder ? 'class="requirement-drag-handle" draggable="true" title="Arrastrar para ordenar"' : '';
    bindRequirementOrderDrag(tbody);
    const visibleFolders = requirementFolders.filter(folder => requirementRows.some(row => String(row.folder_id) === String(folder.id))).sort((a, b) => orderCompare(a, b, 'sort_order'));
    const ungrouped = requirementRows.filter(row => !row.folder_id).sort((a, b) => orderCompare(a, b, 'sort_order'));
    const topLevel = [...visibleFolders.map(folder => ({kind: 'folder', item: folder})), ...ungrouped.map(row => ({kind: 'record', item: row}))]
        .sort((a, b) => (Number(a.item.sort_order) || Number.MAX_SAFE_INTEGER) - (Number(b.item.sort_order) || Number.MAX_SAFE_INTEGER)
            || (a.kind === b.kind ? 0 : a.kind === 'folder' ? -1 : 1)
            || orderCompare(a.item, b.item, 'sort_order'));
    // Keep folder positions while applying the catalog order to loose records.
    ungrouped.sort(catalogOrderCompare);
    let recordIndex = 0;
    topLevel.forEach(entry => {
        if (entry.kind === 'record') entry.item = ungrouped[recordIndex++];
    });
    const renderSeparatorSlot = (scopeType, scopeId, afterItemId, showPlacement = true) => {
        const existing = requirementSeparators.find(item => item.scope_type === scopeType && Number(item.scope_id) === Number(scopeId) && Number(item.after_item_id) === Number(afterItemId));
        if (existing) {
            tbody.lastElementChild?.classList.add('requirement-before-separator');
            tbody.insertAdjacentHTML('beforeend', `<tr class="requirement-separator${Number(existing.id) === Number(separatorPlacementId) ? ' is-selected' : ''}"><td colspan="8"><div class="requirement-separator-line">${window.pmiPersonalReadOnly === true ? '<span class="requirement-separator-rule"></span>' : `<button class="requirement-separator-rule requirement-separator-move" type="button" data-separator-id="${Number(existing.id)}" title="Seleccionar separador" aria-label="Seleccionar separador" aria-pressed="${Number(existing.id) === Number(separatorPlacementId)}"></button>`}</div></td></tr>`);
        }
        if (separatorPlacementId !== null && showPlacement && !existing) {
            const key = `${scopeType}:${Number(scopeId)}:${Number(afterItemId)}`;
            const selected = selectedSeparatorSlots.has(key);
            tbody.insertAdjacentHTML('beforeend', `<tr class="requirement-separator-placement"><td colspan="8"><button class="requirement-separator-place${selected ? ' is-selected' : ''}" type="button" data-scope-type="${scopeType}" data-scope-id="${Number(scopeId)}" data-after-item-id="${Number(afterItemId)}" aria-pressed="${selected}"><i class="fa-solid fa-${selected ? 'check' : 'plus'} me-1"></i>${selected ? 'Seleccionado' : 'Colocar separador aquí'}</button></td></tr>`);
        }
    };
    const groupHeader = (folder, count, index) => {
        const expanded = openRequirementFolders.has(String(folder.id));
        tbody.insertAdjacentHTML('beforeend', `<tr class="requirement-folder-header ${expanded ? 'is-open' : ''}" ${orderAttributes('folder', folder.id)}><td colspan="8" class="requirement-folder-heading${canDragOrder ? ' requirement-drag-handle' : ''}" ${canDragOrder ? 'draggable="true" title="Arrastrar para ordenar"' : ''}><div class="d-flex align-items-center justify-content-between gap-2 flex-wrap"><div class="d-flex align-items-center gap-2"><button class="requirement-folder-toggle" type="button" draggable="false" data-folder-id="${Number(folder.id)}" aria-expanded="${expanded}" aria-label="${expanded ? 'Contraer' : 'Desplegar'} carpeta"><span class="requirement-folder-icon"><i class="fa-solid fa-${expanded ? 'folder-open' : 'folder-closed'}"></i></span></button><span class="requirement-folder-label"><strong>${escapeHtml(folder.name)}</strong><small>${count} requisito${count === 1 ? '' : 's'} dentro de la carpeta</small><small class="requirement-folder-drop-hint"><i class="fa-solid fa-folder-plus me-1" aria-hidden="true"></i>Soltar para agregar a esta carpeta</small></span><button class="requirement-folder-toggle" type="button" draggable="false" data-folder-id="${Number(folder.id)}" aria-expanded="${expanded}" aria-label="${expanded ? 'Contraer' : 'Desplegar'} carpeta"><i class="fa-solid fa-chevron-${expanded ? 'up' : 'down'} ms-2" aria-hidden="true"></i></button></div>${window.pmiPersonalReadOnly === true ? '' : `<span class="d-flex gap-2">${window.pmiCanReplicateRequirement === true && count ? `<button class="btn btn-sm btn-outline-success" type="button" onclick="replicateRequirementFolder(${Number(folder.id)})" title="Replicar carpeta y requisitos" aria-label="Replicar carpeta y requisitos"><i class="fa-solid fa-copy"></i></button>` : ''}<button class="btn btn-sm btn-outline-primary" type="button" onclick="editRequirementFolder(${Number(folder.id)})" title="Modificar registros de la carpeta"><i class="fa-solid fa-pen"></i></button><button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteRequirementFolder(${Number(folder.id)})" title="Eliminar carpeta"><i class="fa-solid fa-trash"></i></button></span>`}</div></td></tr>`);

    };
    const renderRow = (row, inFolder = false, isLast = false, index = 0, groupLength = 1) => {
        const hasAttachment = !!(row.file_path || row.word_file_path || row.image_file_path);
        const fileButtons = [
            { path: row.file_path, label: /\.(?:jpe?g|png|webp)$/i.test(row.file_path || '') ? 'imagen' : 'PDF', icon: /\.(?:jpe?g|png|webp)$/i.test(row.file_path || '') ? 'fa-file-image' : 'fa-file-pdf', color: /\.(?:jpe?g|png|webp)$/i.test(row.file_path || '') ? 'primary' : 'danger' },
            { path: row.word_file_path, label: 'Word', icon: 'fa-file-word', color: 'primary' },
            { path: row.image_file_path, label: 'imagen', icon: 'fa-file-image', color: 'primary' },
        ].filter(file => file.path).map(file => `<a class="btn btn-sm btn-outline-${file.color}${file.label === 'Word' ? ' requirement-word-file-btn' : ''}" href="${BASE_URL}/${encodeURI(file.path)}" download="${escapeHtml(requirementAttachmentDownloadName(row, file.path, file.label))}" title="Descargar ${file.label}" aria-label="Descargar ${file.label}"><i class="fa-solid ${file.icon}" aria-hidden="true"></i></a>`).join('');
        const personalReadOnly = window.pmiPersonalReadOnly === true;
        const canModify = !personalReadOnly && row.can_modify === true;
        const editButton = canModify ? `<button class="btn btn-sm btn-outline-primary" onclick="openEditRequirement(${row.id})"><i class="fa-solid fa-pen"></i></button>` : '';
        const viewButton = `<button class="btn btn-sm btn-outline-secondary" type="button" onclick="openViewRequirement(${row.id})" ${hasAttachment ? '' : 'disabled'} title="${hasAttachment ? 'Vista previa del archivo' : 'Sin archivo adjunto'}" aria-label="${hasAttachment ? 'Vista previa del archivo' : 'Sin archivo adjunto'}"><i class="fa-solid fa-eye"></i></button>`;
        const deleteButton = canModify ? `<button class="btn btn-sm btn-outline-danger" onclick="deleteRequirement(${row.id})" title="Eliminar requisito y archivo" aria-label="Eliminar requisito y archivo"><i class="fa-solid fa-trash"></i></button>` : '';
        const replicateEnabled = canModify && currentWorkerPositions.length > 1;
        const replicateButton = window.pmiCanReplicateRequirement === true && canModify && document.getElementById('replicateRequirementModal')
            ? `<button class="btn btn-sm btn-outline-info" type="button" onclick="openReplicateRequirement(${row.id})" ${replicateEnabled ? '' : 'disabled'} title="${replicateEnabled ? 'Replicar a otro puesto' : 'El trabajador no tiene otro puesto'}"><i class="fa-solid fa-copy"></i></button>`
            : '';
        const removeFromFolderButton = !personalReadOnly && row.folder_id ? `<button class="btn btn-sm btn-outline-warning" type="button" onclick="removeRequirementFromFolder(${Number(row.id)})" title="Quitar de la carpeta sin borrar el requisito"><i class="fa-solid fa-folder-minus"></i></button>` : '';
        tbody.insertAdjacentHTML('beforeend', `
            <tr class="${inFolder ? `requirement-folder-item${isLast ? ' is-last' : ''}` : 'requirement-ungrouped-item'}" data-requirement-row-id="${Number(row.id)}" ${orderAttributes('record', row.id, row.folder_id)}>
                <td class="text-center">
                    <input class="form-check-input requirement-download-check" type="checkbox" value="${row.id}" data-has-attachment="${hasAttachment ? '1' : '0'}" title="Seleccionar registro">
                </td>
                <td ${orderCellAttributes}>${escapeHtml(row.requirement)}</td>
                <td ${orderCellAttributes}>${row.registration_date}</td>
                <td ${orderCellAttributes}>${row.start_date}</td>
                <td ${orderCellAttributes}>${row.end_date}</td>
                <td ${orderCellAttributes}><span class="badge ${row.status.class}">${row.status.label}</span></td>
                <td ${orderCellAttributes}>${escapeHtml(row.registered_by || '')}</td>
                <td class="text-nowrap">
                    ${editButton}
                    ${viewButton}
                    ${fileButtons}
                    ${deleteButton}
                    ${removeFromFolderButton}
                    ${replicateButton}
                </td>
            </tr>
        `);
    };
    if (search) {
        const matches = requirementRows.filter(row => String(row.requirement || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(search));
        matches.sort((a, b) => catalogOrderCompare(a, b) || String(a.requirement).localeCompare(String(b.requirement), 'es'));
        matches.forEach((row, index) => renderRow(row, false, false, index, matches.length));
        if (!matches.length) tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No se encontraron requisitos con esa búsqueda.</td></tr>';
        const requirementSearchFeedback = document.getElementById('requirementSearchFeedback');
        if (requirementSearchFeedback) requirementSearchFeedback.textContent = `${matches.length} requisito${matches.length === 1 ? '' : 's'} encontrado${matches.length === 1 ? '' : 's'}`;
        return;
    }
    const requirementSearchFeedback = document.getElementById('requirementSearchFeedback');
    if (requirementSearchFeedback) requirementSearchFeedback.textContent = '';
    topLevel.forEach(({kind, item}, index) => {
        if (kind === 'folder') {
            const folder = item;
            const rows = requirementRows.filter(row => String(row.folder_id) === String(folder.id))
                .sort((a, b) => catalogOrderCompare(a, b) || orderCompare(a, b, 'folder_item_order'));
            groupHeader(folder, rows.length, index);
            if (openRequirementFolders.has(String(folder.id))) {
                renderSeparatorSlot('folder', folder.id, 0);
                rows.forEach((row, rowIndex) => { renderRow(row, true, rowIndex === rows.length - 1, rowIndex, rows.length); renderSeparatorSlot('folder', folder.id, row.id, rowIndex < rows.length - 1); });
            }
            tbody.insertAdjacentHTML('beforeend', '<tr class="requirement-folder-gap" aria-hidden="true"><td colspan="8"></td></tr>');
            renderSeparatorSlot('folders', 0, folder.id, index < topLevel.length - 1);
        } else {
            renderRow(item, false, false, index, topLevel.length);
            renderSeparatorSlot('ungrouped', 0, item.id, index < topLevel.length - 1);
        }
    });
    if (canDragOrder && requirementRows.some(row => row.folder_id)) tbody.insertAdjacentHTML('beforeend', '<tr class="requirement-folder-exit" data-order-root-drop="true"><td colspan="8"><i class="fa-solid fa-folder-minus me-2" aria-hidden="true"></i>Soltar aqu&iacute; para sacar de la carpeta</td></tr>');
    if (!requirementRows.length && !requirementFolders.length) tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No hay requisitos registrados para este puesto.</td></tr>';
}

function startRequirementSeparatorPlacement(separatorId = 0) {
    if (!requirementRows.length) { Swal.fire('Sin registros', 'Agregue un requisito antes de colocar el separador.', 'info'); return; }
    separatorPlacementId = Number(separatorId);
    selectedSeparatorSlots.clear();
    requirementFolders.forEach(folder => openRequirementFolders.add(String(folder.id)));
    renderRequirements();
}

async function saveSelectedRequirementSeparators() {
    if (separatorPlacementId !== 0 || !selectedSeparatorSlots.size) return;
    const button = document.getElementById('saveRequirementSeparatorsBtn');
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', currentWorkerId);
    body.append('position_id', currentPositionId);
    selectedSeparatorSlots.forEach(key => body.append('positions[]', key));
    button.disabled = true;
    try {
        const response = await fetch(`${BASE_URL}/servicios/guardar_separadores_requisito.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron guardar los separadores.');
        separatorPlacementId = null;
        selectedSeparatorSlots.clear();
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
        button.disabled = false;
    }
}

async function saveRequirementSeparatorPlacement(separatorId, scopeType, scopeId, afterItemId) {
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', currentWorkerId);
    body.append('position_id', currentPositionId);
    body.append('action', separatorId ? 'move' : 'create');
    if (separatorId) body.append('separator_id', separatorId);
    body.append('scope_type', scopeType);
    body.append('scope_id', scopeId);
    body.append('after_item_id', afterItemId);
    try {
        const response = await fetch(`${BASE_URL}/servicios/gestionar_separadores_requisito.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el separador.');
        separatorPlacementId = null;
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
    }
}

async function deleteRequirementSeparator(separatorId) {
    const answer = await Swal.fire({ title: '¿Eliminar separador?', icon: 'question', showCancelButton: true, confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar', confirmButtonColor: '#dc3545' });
    if (!answer.isConfirmed) return;
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', currentWorkerId);
    body.append('position_id', currentPositionId);
    body.append('action', 'delete');
    body.append('separator_id', separatorId);
    try {
        const response = await fetch(`${BASE_URL}/servicios/gestionar_separadores_requisito.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el separador.');
        separatorPlacementId = null;
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
    }
}

function requirementAttachmentDownloadName(row, path, label = '') {
    const worker = document.getElementById('workerName')?.textContent?.trim() || 'Trabajador';
    const requirement = String(row.requirement || 'Requisito').trim();
    const extension = String(path || '').match(/\.([a-z0-9]+)$/i)?.[1]?.toLowerCase() || 'bin';
    const suffix = row.image_file_path && path === row.image_file_path && row.file_path ? ' - Imagen' : '';
    const name = `${worker} - ${requirement}${suffix}`.replace(/[\\/:*?"<>|\x00-\x1f]/g, '_').replace(/\s+/g, ' ').trim();
    return `${name}.${extension}`;
}

async function postRequirementFolder(action, values = {}) {
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('action', action);
    body.append('worker_id', currentWorkerId);
    body.append('position_id', currentPositionId);
    Object.entries(values).forEach(([key, value]) => {
        if (Array.isArray(value)) value.forEach(item => body.append(`${key}[]`, item));
        else body.append(key, value);
    });
    const response = await fetch(personalServiceUrl('gestionar_carpetas_requisito.php'), { method: 'POST', body });
    const data = await response.json();
    if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la carpeta.');
    return data;
}

function pmiFolderRecordChoices(rows, selectedIds = new Set()) {
    return rows.map(row => `<label class="d-flex align-items-center gap-2 border rounded p-2 text-start"><input class="form-check-input pmi-folder-record" type="checkbox" value="${Number(row.id)}" ${selectedIds.has(String(row.id)) ? 'checked' : ''}><span>${escapeHtml(row.requirement)}</span></label>`).join('');
}

function pmiFolderSelectionModal(title, choices, withName = false, folder = null) {
    const editing = folder !== null;
    return Swal.fire({
        titleText: title, width: 600,
        html: `${withName ? `<label class="form-label w-100 text-start" for="pmiFolderName">Nombre de la carpeta</label><input id="pmiFolderName" class="swal2-input w-100 m-0 mb-3" maxlength="120" placeholder="Ej.: CE">` : ''}<div class="d-flex justify-content-between align-items-center mb-2"><strong>Registros que se mostrarán</strong><label class="small"><input type="checkbox" id="pmiFolderSelectAll"> Marcar todos</label></div><div class="d-grid gap-2" style="max-height:300px;overflow:auto">${choices}</div>`,
        showCancelButton: true, confirmButtonText: editing ? 'Guardar cambios' : 'Crear carpeta',
        didOpen: () => {
            if (editing) document.getElementById('pmiFolderName').value = folder.name;
            const all = document.getElementById('pmiFolderSelectAll');
            const inputs = [...document.querySelectorAll('.pmi-folder-record')];
            all.checked = inputs.length > 0 && inputs.every(input => input.checked);
            all.addEventListener('change', () => inputs.forEach(input => { input.checked = all.checked; }));
            inputs.forEach(input => input.addEventListener('change', () => { all.checked = inputs.every(item => item.checked); }));
        },
        preConfirm: () => {
            const name = withName ? document.getElementById('pmiFolderName').value.trim() : '';
            const ids = [...document.querySelectorAll('.pmi-folder-record:checked')].map(input => input.value);
            if (withName && !name) { Swal.showValidationMessage('Escriba el nombre de la carpeta.'); return false; }
            if (withName && requirementFolders.some(item => Number(item.id) !== Number(folder?.id) && item.name.toLocaleLowerCase() === name.toLocaleLowerCase())) { Swal.showValidationMessage('Ya existe una carpeta con ese nombre.'); return false; }
            if (!ids.length) { Swal.showValidationMessage('Seleccione al menos un registro.'); return false; }
            return { name, ids };
        }
    });
}

async function createRequirementFolderWithSelection() {
    const available = requirementRows.filter(row => !row.folder_id);
    if (!available.length) return Swal.fire('Sin registros disponibles', 'Todos los requisitos de este puesto ya están en carpetas. Agregue un requisito nuevo o quite uno de su carpeta.', 'info');
    const selected = new Set([...document.querySelectorAll('.requirement-download-check:checked')].map(input => input.value));
    const answer = await pmiFolderSelectionModal('Crear carpeta de requisitos', pmiFolderRecordChoices(available, selected), true);
    if (!answer.isConfirmed) return;
    try {
        const saved = await postRequirementFolder('create', { name: answer.value.name, record_ids: answer.value.ids });
        openRequirementFolders.add(String(saved.folder_id));
        await loadRequirements();
        Swal.fire('Carpeta guardada', `Se mostrarán ${answer.value.ids.length} registros bajo ese título.`, 'success');
    } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
}

async function editRequirementFolder(folderId) {
    const folder = requirementFolders.find(item => Number(item.id) === Number(folderId));
    if (!folder) return;
    const selected = new Set(requirementRows.filter(row => Number(row.folder_id) === Number(folderId)).map(row => String(row.id)));
    const available = requirementRows.filter(row => !row.folder_id || Number(row.folder_id) === Number(folderId));
    const answer = await pmiFolderSelectionModal(`Editar carpeta ${folder.name}`, pmiFolderRecordChoices(available, selected), true, folder);
    if (!answer.isConfirmed) return;
    try {
        await postRequirementFolder('replace', { folder_id: folderId, name: answer.value.name, record_ids: answer.value.ids });
        openRequirementFolders.add(String(folderId));
        await loadRequirements();
        Swal.fire('Carpeta actualizada', 'Se guardó la selección de registros.', 'success');
    } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
}

async function removeRequirementFromFolder(recordId) {
    try {
        await postRequirementFolder('move', { folder_id: 0, record_ids: [recordId] });
        await loadRequirements();
    } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
}

async function deleteRequirementFolder(folderId) {
    const folder = requirementFolders.find(item => Number(item.id) === Number(folderId));
    if (!folder) return;
    const answer = await Swal.fire({ titleText: `Eliminar carpeta ${folder.name}`, text: 'Los requisitos y sus archivos se conservarán en la lista general.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Eliminar carpeta', cancelButtonText: 'Cancelar' });
    if (!answer.isConfirmed) return;
    try {
        await postRequirementFolder('delete', { folder_id: folderId });
        await loadRequirements();
        Swal.fire('Carpeta eliminada', 'Los requisitos permanecen disponibles.', 'success');
    } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
}

function openAddRequirement() {
    readOnlyMode = false;
    canObserveCurrentRequirement = window.canManageRequirementObservations === true;
    const form = document.getElementById('requirementForm');
    form.reset();
    document.getElementById('requirementDocumentType')?.querySelector('option[value="legacy"]')?.remove();
    ['pdfInput', 'wordInput'].forEach(inputId => { const input = document.getElementById(inputId); if (input) input.dataset.existing = '0'; });
    updateRequirementDocumentFields();
    resetRequirementFileInput();
    form.classList.remove('was-validated');
    setRequirementReadonly(false);
    setRequirementObservationVisibility(false);
    document.getElementById('requirementModalTitle').textContent = 'Agregar Requisito';
    document.getElementById('requirementId').value = '';
    document.getElementById('requirementWorkerId').value = currentWorkerId;
    document.getElementById('requirementPositionId').value = currentPositionId;
    document.getElementById('registrationDate').value = localDateValue();
    document.getElementById('startDate').value = localDateValue();
    $('#requirementSelect').val(null).trigger('change');
    renderCurrentPdf(null);
    renderRequirementAudit(null, []);
    renderRequirementObservationState(null);
    renderRequirementDuplicatePositions([]);
    requirementModal.show();
}

async function openEditRequirement(id) {
    readOnlyMode = false;
    await fillRequirementModal(id);
    setRequirementReadonly(false);
    setRequirementObservationVisibility(false);
    document.getElementById('requirementModalTitle').textContent = 'Editar Requisito';
    requirementModal.show();
}

async function openViewRequirement(id) {
    try {
        const response = await fetch(`${personalServiceUrl('obtener_requisito.php')}?id=${encodeURIComponent(id)}`);
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo consultar el requisito.');
        const row = data.row;
        const attachments = [
            { path: row.file_path, name: row.original_file_name, label: /\.(?:jpe?g|png|webp)$/i.test(row.file_path || '') ? 'Imagen' : 'PDF' },
            { path: row.word_file_path, name: row.word_original_file_name, label: 'Word' },
            { path: row.image_file_path, name: row.image_original_file_name, label: 'Imagen' },
        ].filter(item => item.path);
        if (!attachments.length) {
            readOnlyMode = true;
            await fillRequirementModal(id);
            setRequirementReadonly(true);
            setRequirementObservationVisibility(true);
            document.getElementById('requirementModalTitle').textContent = 'Visualizar Requisito · Sin archivo adjunto';
            requirementModal.show();
            return;
        }
        const body = document.getElementById('requirementFilePreviewBody');
        document.getElementById('requirementFilePreviewTitle').textContent = row.requirement || 'Vista previa del archivo';
        const selector = document.createElement('div');
        selector.className = 'd-flex gap-2 flex-wrap p-2 border-bottom';
        const previewArea = document.createElement('div');
        body.replaceChildren(selector, previewArea);
        const showAttachment = (attachment, button) => {
            const path = String(attachment.path).replace(/\\/g, '/');
            if (!/^archivos\/[A-Za-z0-9_./-]+\.(?:pdf|docx?|jpe?g|png|webp)$/i.test(path) || path.includes('..')) throw new Error('La ruta del archivo no es válida.');
            const url = `${BASE_URL}/${path.split('/').map(encodeURIComponent).join('/')}`;
            selector.querySelectorAll('button').forEach(item => item.classList.toggle('btn-primary', item === button));
            document.getElementById('requirementFilePreviewName').textContent = attachment.name || path.split('/').pop();
            document.getElementById('requirementFilePreviewOpen').href = url;
            const download = document.getElementById('requirementFilePreviewDownload');
            download.href = url;
            download.download = requirementAttachmentDownloadName(row, path, attachment.label);
            previewArea.replaceChildren();
            if (/\.pdf$/i.test(path) || /\.(?:jpe?g|png|webp)$/i.test(path)) {
                const preview = document.createElement(/\.pdf$/i.test(path) ? 'iframe' : 'img');
                preview.src = url;
                preview.title = `Vista previa de ${attachment.label}`;
                if (preview.tagName === 'IMG') preview.alt = `Imagen adjunta de ${row.requirement}`;
                previewArea.append(preview);
            } else {
                const message = document.createElement('p');
                message.className = 'text-muted p-4 mb-0';
                message.textContent = 'El archivo Word se abre o descarga desde los botones inferiores.';
                previewArea.append(message);
            }
        };
        attachments.forEach((attachment, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-primary';
            button.textContent = attachment.label;
            button.addEventListener('click', () => showAttachment(attachment, button));
            selector.append(button);
            if (index === 0) showAttachment(attachment, button);
        });
        const modalElement = document.getElementById('requirementFilePreviewModal');
        modalElement.addEventListener('hidden.bs.modal', () => body.replaceChildren(), { once: true });
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    } catch (error) {
        Swal.fire('Vista previa no disponible', error.message || 'No se pudo abrir el archivo.', 'warning');
    }
}

async function fillRequirementModal(id) {
    resetRequirementFileInput();
    const response = await fetch(`${personalServiceUrl('obtener_requisito.php')}?id=${id}`);
    const data = await response.json();
    const row = data.row;
    canObserveCurrentRequirement = data.can_observe === true;
    document.getElementById('requirementId').value = row.id;
    document.getElementById('requirementWorkerId').value = row.worker_id;
    document.getElementById('requirementPositionId').value = row.position_id;
    document.getElementById('registrationDate').value = row.registration_date;
    document.getElementById('startDate').value = row.start_date;
    document.getElementById('endDate').value = row.end_date;
    document.getElementById('endDate').dispatchEvent(new Event('input'));
    document.getElementById('pdfInput').dataset.existing = row.file_path && /\.pdf$/i.test(row.file_path) ? 'pdf' : (row.file_path ? 'legacy' : '0');
    const wordInput = document.getElementById('wordInput');
    if (wordInput) wordInput.dataset.existing = row.word_file_path ? '1' : '0';
    const documentTypeSelect = document.getElementById('requirementDocumentType');
    if (documentTypeSelect) {
        documentTypeSelect.querySelector('option[value="legacy"]')?.remove();
        if (!row.document_type || row.document_type === 'legacy') {
            documentTypeSelect.add(new Option('Adjunto anterior (PDF o imagen)', 'legacy'), 0);
        }
        documentTypeSelect.value = row.document_type === 'pdf_word_image' ? 'pdf_word' : (row.document_type || 'legacy');
    }
    updateRequirementDocumentFields();
    document.getElementById('observations').value = '';
    const option = new Option(row.requirement, row.requirement_id, true, true);
    $('#requirementSelect').append(option).trigger('change');
    renderCurrentPdf(row);
    renderRequirementAudit(row, data.activity || []);
    renderRequirementObservationState(row.observation_status);
    renderRequirementDuplicatePositions(data.duplicate_positions || []);
}

function renderRequirementDuplicatePositions(positions) {
    const block = document.getElementById('requirementDuplicatePositionsBlock');
    const list = document.getElementById('requirementDuplicatePositions');
    const selectAll = document.getElementById('requirementDuplicateSelectAll');
    if (!block || !list || !selectAll) return;
    selectAll.checked = false;
    block.classList.toggle('d-none', !positions.length || readOnlyMode);
    list.innerHTML = positions.map((position) => `
        <label class="d-flex align-items-center gap-2 border rounded bg-white px-3 py-2 m-0">
            <input class="form-check-input requirement-duplicate-check m-0" type="checkbox" name="duplicate_requirement_ids[]" value="${Number(position.id)}">
            <span>${escapeHtml(position.position_name)}</span>
        </label>
    `).join('');
}

function resetRequirementFileInput() {
    ['pdfInput', 'wordInput'].forEach(id => {
        const input = document.getElementById(id);
        if (input) input.value = '';
    });
}

function updateRequirementDocumentFields() {
    const documentTypeSelect = document.getElementById('requirementDocumentType');
    if (!documentTypeSelect) return;
    const type = documentTypeSelect.value || 'legacy';
    document.getElementById('requirementWordBlock')?.classList.toggle('d-none', type !== 'pdf_word');
    const primaryLabel = document.getElementById('requirementPrimaryFileLabel');
    if (primaryLabel) {
        primaryLabel.textContent = type === 'legacy' ? 'Adjunto (PDF o imagen)' : 'Archivo PDF';
        primaryLabel.classList.toggle('visually-hidden', type === 'legacy');
    }
    document.getElementById('pdfInput').accept = type === 'legacy' ? '.pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp' : '.pdf,application/pdf';
    document.getElementById('pdfInput').required = type !== 'legacy' && document.getElementById('pdfInput').dataset.existing !== 'pdf';
    const wordInput = document.getElementById('wordInput');
    if (wordInput) {
        wordInput.required = type === 'pdf_word' && wordInput.dataset.existing !== '1';
        if (type !== 'pdf_word') wordInput.value = '';
    }
}

function renderRequirementAudit(row, activity) {
    const box = document.getElementById('requirementAuditBox');
    const list = document.getElementById('requirementAuditList');
    const title = document.getElementById('requirementObservationHistoryTitle');
    if (!box || !list) return;

    const entries = (activity || [])
        .filter((entry) => entry.action_type === 'observacion_registrada')
        .map((entry) => ({
            author: entry.user_name || 'Usuario',
            role: requirementObservationRole(entry.user_role),
            date: entry.created_at,
            content: cleanRequirementObservation(entry.description)
        }))
        .filter((entry) => entry.content !== '');

    if (!entries.length && row?.observations) {
        entries.push({
            author: row.observation_by || 'Usuario',
            role: requirementObservationRole(row.observation_by_role),
            date: row.observation_at,
            content: cleanRequirementObservation(row.observations)
        });
    }

    if (!entries.length) {
        box.classList.add('d-none');
        list.innerHTML = '';
        return;
    }

    box.classList.remove('d-none');
    if (title) title.textContent = `Historial de acotaciones (${entries.length})`;
    list.innerHTML = `<div class="observation-timeline">${entries.map((entry) => `
        <article class="observation-entry">
            <div class="observation-entry-header">
                <span class="observation-avatar"><i class="fa-solid fa-user"></i></span>
                <div class="observation-author">
                    <strong>${escapeHtml(entry.author)}</strong>
                    <span>${escapeHtml(entry.role)}</span>
                </div>
                <time>${escapeHtml(formatAuditDate(entry.date))}</time>
            </div>
            <p>${escapeHtml(entry.content)}</p>
        </article>
    `).join('')}</div>`;
}

function cleanRequirementObservation(value) {
    return String(value || '')
        .trim()
        .replace(/^(?:Administrador|Gestor) .+ tiene esta observaci[oó]n:\s*/iu, '')
        .trim();
}

function requirementObservationRole(role) {
    const normalized = String(role || '').trim().toLowerCase();
    if (normalized === 'admin' || normalized === 'administrador') return 'Administrador';
    if (normalized === 'gestor') return 'Gestor';
    return 'Responsable';
}

function formatAuditDate(value) {
    if (!value) return '';
    const date = parseAuditDate(value);
    if (!date) return value;
    return date.toLocaleString('es-PE', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit'
    });
}

function parseAuditDate(value) {
    if (!value) return null;
    const date = new Date(String(value).replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? null : date;
}

function normalizeAuditActivityText(value) {
    let text = String(value || '').trim();
    if (!text) return 'actividad registrada.';
    text = text
        .replace(/^modificó observaciones;\s*/i, '')
        .replace(/;\s*modificó observaciones\.?$/i, '.')
        .replace(/;\s*modificó observaciones;\s*/i, '; ');
    return text.charAt(0).toLowerCase() + text.slice(1);
}

function renderCurrentPdf(row) {
    const box = document.getElementById('currentPdf');
    if (!row || ![row.file_path, row.word_file_path, row.image_file_path].some(Boolean)) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    const attachments = [
        { kind: 'primary', path: row.file_path, name: row.original_file_name, label: /\.(?:jpe?g|png|webp)$/i.test(row.file_path || '') ? 'Imagen existente' : 'PDF / adjunto' },
        { kind: 'word', path: row.word_file_path, name: row.word_original_file_name, label: 'Word' },
        { kind: 'image', path: row.image_file_path, name: row.image_original_file_name, label: 'Imagen' },
    ].filter(file => file.path);
    box.classList.remove('d-none');
    box.innerHTML = attachments.map(file => `<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><span><strong>${file.label}:</strong> ${escapeHtml(file.name || file.path)}</span><span class="d-flex gap-1"><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="${BASE_URL}/${encodeURI(file.path)}">Abrir</a><a class="btn btn-sm btn-outline-success" href="${BASE_URL}/${encodeURI(file.path)}" download="${escapeHtml(requirementAttachmentDownloadName(row, file.path, file.label))}">Descargar</a>${readOnlyMode || window.pmiPersonalReadOnly === true ? '' : `<button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteRequirementPdf(${Number(row.id)}, '${file.kind}')">Eliminar</button>`}</span></div>`).join('');
}

function setRequirementReadonly(state) {
    document.querySelectorAll('#requirementForm input, #requirementForm textarea, #requirementForm select').forEach((el) => {
        if (el.name === 'csrf_token' || el.type === 'hidden') return;
        el.disabled = state;
    });
    document.querySelector('#requirementForm button[type="submit"]').classList.toggle('d-none', state);
    ['requirementPdfBlock', 'requirementWordBlock'].forEach(id => {
        if (state) document.getElementById(id)?.classList.add('d-none');
    });
    if (!state) updateRequirementDocumentFields();
    document.getElementById('newCatalogRequirementBtn')?.classList.toggle('d-none', state);
    document.getElementById('editCatalogRequirementBtn')?.classList.toggle('d-none', state);
    document.getElementById('deleteCatalogRequirementBtn')?.classList.toggle('d-none', state);
    document.getElementById('requirementValidityPresets')?.classList.toggle('d-none', state);
    document.getElementById('requirementDuplicatePositionsBlock')?.classList.toggle('d-none', state || !document.querySelector('.requirement-duplicate-check'));
}

function setRequirementObservationVisibility(viewMode) {
    const block = document.getElementById('requirementObservationBlock');
    const observations = document.getElementById('observations');
    const label = document.getElementById('requirementObservationLabel');
    if (!block || !observations) return;

    const canManage = window.canManageRequirementObservations === true && canObserveCurrentRequirement;
    const visible = canManage || viewMode || document.getElementById('requirementId')?.value === '';
    block.classList.toggle('d-none', !visible);
    observations.disabled = readOnlyMode || !canManage || !visible;
    observations.classList.toggle('observation-input-locked', observations.disabled);
    observations.placeholder = canManage
        ? 'Escriba una nueva acotación...'
        : 'No tiene autorización para agregar acotaciones a este requisito.';
    if (label) {
        label.textContent = 'Acotaciones';
    }
}

function renderRequirementObservationState(status) {
    const badge = document.getElementById('requirementObservationState');
    if (!badge) return;
    const normalized = status === 'corrected' ? 'observed' : String(status || 'none');
    badge.className = 'requirement-observation-state';
    if (normalized === 'observed') {
        badge.classList.add('is-observed');
        badge.textContent = 'Observado';
        return;
    }
    if (normalized === 'approved') {
        badge.classList.add('is-approved');
        badge.textContent = 'Conforme';
        return;
    }
    badge.classList.add('d-none');
    badge.textContent = '';
}

async function saveRequirementLegacy(event) {
    event.preventDefault();
    if (readOnlyMode || !event.currentTarget.checkValidity()) return;
    const response = await fetch(personalServiceUrl('guardar_requisito.php'), {
        method: 'POST',
        body: new FormData(event.currentTarget)
    });
    const data = await response.json();
    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo guardar.', 'warning');
        return;
    }
    resetRequirementFileInput();
    requirementModal.hide();
    loadRequirements();
}

async function saveRequirement(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (readOnlyMode || !form.reportValidity()) return;

    const submitButton = form.querySelector('button[type="submit"]');
    const progressBox = document.getElementById('requirementUploadProgress');
    const progressBar = progressBox?.querySelector('.progress-bar');
    const progressLabel = progressBox?.querySelector('small');

    function renderProgress(percent) {
        if (!progressBox || !progressBar || !progressLabel) return;
        progressBox.classList.remove('d-none');
        progressBar.style.width = `${percent}%`;
        progressBar.setAttribute('aria-valuenow', String(percent));
        progressLabel.textContent = percent < 100 ? `Subiendo archivo: ${percent}%` : 'Procesando archivo...';
    }

    submitButton.disabled = true;
    renderProgress(0);

    try {
        const data = await postFormWithProgress(
            personalServiceUrl('guardar_requisito.php'),
            new FormData(form),
            renderProgress
        );

        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar.', 'warning');
            return;
        }
        resetRequirementFileInput();
        requirementModal.hide();
        loadRequirements();
        if (Number(data.updated_duplicates) > 0) {
            Swal.fire({ icon: 'success', title: 'Cambios aplicados', text: `Se actualizaron ${data.updated_duplicates} puesto(s) adicional(es).`, timer: 2000, showConfirmButton: false });
        }
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudo guardar.', 'warning');
    } finally {
        submitButton.disabled = false;
        progressBox?.classList.add('d-none');
        if (progressBar) progressBar.style.width = '0%';
        if (progressLabel) progressLabel.textContent = 'Subiendo archivo: 0%';
    }
}

async function deleteAllRequirements() {
    if (!currentWorkerId || !currentPositionId || !requirementRows.length || !requirementRows.every(row => row.can_modify === true)) return;
    const workerId = currentWorkerId;
    const positionId = currentPositionId;
    const count = requirementRows.length;
    const positionName = document.getElementById('positionSelect')?.selectedOptions[0]?.textContent?.trim() || 'este puesto';
    const result = await Swal.fire({
        icon: 'warning',
        title: `¿Borrar ${count} requisito${count === 1 ? '' : 's'}?`,
        html: `Se eliminarán los registros del puesto <strong>${escapeHtml(positionName)}</strong>, incluidos los que estén en carpetas. Las copias en otros puestos permanecerán intactas.`,
        showCancelButton: true,
        confirmButtonText: `Sí, borrar ${count}`,
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#dc3545'
    });
    if (!result.isConfirmed || Number(currentWorkerId) !== Number(workerId) || Number(currentPositionId) !== Number(positionId)) return;
    const button = document.getElementById('deleteAllRequirementsBtn');
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', workerId);
    body.append('position_id', positionId);
    body.append('expected_count', count);
    button.disabled = true;
    try {
        const response = await fetch(personalServiceUrl('eliminar_requisitos_puesto.php'), { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron borrar los requisitos.');
        await loadRequirements();
        Swal.fire({ icon: 'success', title: 'Requisitos eliminados', text: `Se borraron ${data.deleted} registros de ${positionName}.`, timer: 2200, showConfirmButton: false });
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudieron borrar los requisitos.', 'warning');
        button.disabled = false;
    }
}

async function deleteRequirement(id) {
    const ok = await confirmAction('¿Eliminar requisito?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    try {
        const response = await fetch(personalServiceUrl('eliminar_requisito.php'), { method: 'POST', body: form });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el requisito.');
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudo eliminar el requisito.', 'warning');
    }
}

async function deleteRequirementPdf(id, kind = 'primary') {
    const ok = await confirmAction('¿Eliminar PDF?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    form.append('kind', kind);
    const response = await fetch(personalServiceUrl('eliminar_pdf_requisito.php'), { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) {
        resetRequirementFileInput();
        await fillRequirementModal(id);
        loadRequirements();
    }
}

async function addCatalogRequirement() {
    const focusTrap = requirementModal?._focustrap;
    focusTrap?.deactivate?.();

    let value = null;
    try {
        const result = await Swal.fire({
            title: 'Nuevo requisito',
            input: 'text',
            inputPlaceholder: 'Nombre del requisito',
            showCancelButton: true,
            confirmButtonText: 'Agregar',
            cancelButtonText: 'Cancelar',
            didOpen: () => Swal.getInput()?.focus()
        });
        value = result.value;
    } finally {
        setTimeout(() => focusTrap?.activate?.(), 0);
    }

    if (!value) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('name', value);
    form.append('position_id', currentPositionId || 0);
    const response = await fetch(personalServiceUrl('guardar_catalogo_requisito.php'), { method: 'POST', body: form });
    const data = await response.json();
    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo agregar.', 'warning');
        return;
    }
    const option = new Option(data.text, data.id, true, true);
    $('#requirementSelect').append(option).trigger('change');
}
async function editCatalogRequirement() {
    const select = $('#requirementSelect');
    const id = select.val();
    const currentName = select.find('option:selected').text().trim();
    const focusTrap = requirementModal?._focustrap;
    focusTrap?.deactivate?.();
    try {
        if (!id) {
            await Swal.fire('Seleccione un requisito', 'Primero elija el requisito cuyo nombre desea editar.', 'info');
            return;
        }
        const result = await Swal.fire({
            title: 'Editar requisito',
            text: 'El nuevo nombre se mostrará en todos los registros asociados.',
            input: 'text', inputValue: currentName, inputAttributes: {maxlength: '150'},
            showCancelButton: true, confirmButtonText: 'Guardar nombre', cancelButtonText: 'Cancelar',
            inputValidator: value => value.trim() ? undefined : 'Ingrese el nombre del requisito.'
        });
        if (!result.isConfirmed || result.value.trim() === currentName) return;
        const form = new FormData();
        form.append('csrf_token', csrf);
        form.append('id', id);
        form.append('name', result.value.trim());
        const response = await fetch(personalServiceUrl('guardar_catalogo_requisito.php'), {method: 'POST', body: form});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo editar el requisito.');
        // Reemplazar la opción también renueva los datos internos de Select2.
        select.find('option:selected').remove();
        select.append(new Option(data.text, String(data.id), true, true)).trigger('change');
        await loadRequirements();
        await Swal.fire({icon: 'success', title: 'Nombre actualizado', timer: 1500, showConfirmButton: false});
    } catch (error) {
        await Swal.fire('Atención', error.message || 'No se pudo editar el requisito.', 'warning');
    } finally {
        if (document.getElementById('requirementModal')?.classList.contains('show')) focusTrap?.activate?.();
    }
}
async function deleteCatalogRequirement() {
    const select = $('#requirementSelect');
    const requirementId = select.val();
    const requirementText = select.find('option:selected').text().trim();

    if (!requirementId) {
        Swal.fire('Atención', 'Seleccione un requisito para eliminar.', 'warning');
        return;
    }

    const result = await Swal.fire({
        title: '¿Eliminar requisito?',
        text: `Se quitará "${requirementText}" del catálogo si no tiene documentos registrados.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    });

    if (!result.isConfirmed) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', requirementId);

    const response = await fetch(personalServiceUrl('eliminar_catalogo_requisito.php'), { method: 'POST', body: form });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo eliminar el requisito.', 'warning');
        return;
    }

    select.find(`option[value="${requirementId}"]`).remove();
    select.val(null).trigger('change');
    Swal.fire('Eliminado', data.message || 'Requisito eliminado.', 'success');
}
async function downloadSelectedRequirementsBundle() {
    if (!currentWorkerId || !currentPositionId) {
        Swal.fire('Atención', 'Seleccione un trabajador y un puesto de trabajo.', 'warning');
        return;
    }

    const selectedIds = Array.from(document.querySelectorAll('.requirement-download-check:checked[data-has-attachment="1"]')).map((check) => check.value);
    if (!selectedIds.length) {
        Swal.fire('Atención', 'Seleccione al menos un documento para descargar.', 'warning');
        return;
    }

    await downloadRequirementsZip(selectedIds);
}
async function downloadRequirementsBundle() {
    if (!currentWorkerId || !currentPositionId) {
        Swal.fire('Atención', 'Seleccione un trabajador y un puesto de trabajo.', 'warning');
        return;
    }

    await downloadRequirementsZip();
}

async function downloadRequirementsZip(selectedIds = []) {
    const params = new URLSearchParams({
        trabajador_id: currentWorkerId,
        puesto_id: currentPositionId,
    });

    if (selectedIds.length) {
        params.set('ids', selectedIds.join(','));
    }

    const response = await fetch(`${personalServiceUrl('descargar_requisitos.php')}?${params.toString()}`);

    if (!response.ok) {
        const data = await response.json().catch(() => ({ message: 'No se pudo generar la descarga.' }));
        Swal.fire('Atención', data.message || 'No se pudo generar la descarga.', 'warning');
        return;
    }

    const blob = await response.blob();
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="([^"]+)"/);
    const fileName = match ? match[1] : 'documentos_requisitos.zip';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);

    if (selectedIds.length) {
        document.querySelectorAll('.requirement-download-check:checked').forEach((check) => {
            check.checked = false;
        });
    }
}

async function uploadQuickPhoto(event) {
    const file = event.target.files[0];
    if (!file || !currentWorkerId) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('worker_id', currentWorkerId);
    form.append('photo', file);
    const response = await fetch(personalServiceUrl('subir_foto_personal.php'), { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) {
        document.getElementById('workerPhoto').src = data.path;
        setWorkerImageDownload('downloadWorkerPhoto', currentWorkerId, 'foto', true);
    } else {
        Swal.fire('Atención', data.message || 'No se pudo cambiar la foto.', 'warning');
    }
}

let requirementOrderSaving = false;

async function restoreRequirementOrder() {
    if (requirementOrderSaving || !currentWorkerId || !currentPositionId || !requirementRows.length) return;
    const workerId = currentWorkerId;
    const positionId = currentPositionId;
    const button = document.getElementById('restoreRequirementOrderBtn');
    requirementOrderSaving = true;
    button.disabled = true;
    const body = new URLSearchParams({
        csrf_token: csrf,
        worker_id: workerId,
        position_id: positionId,
        action: 'restore_catalog_order'
    });

    try {
        const response = await fetch(`${BASE_URL}/servicios/ordenar_requisitos_pmi.php`, {method: 'POST', body});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo restaurar el orden.');
        if (workerId === currentWorkerId && positionId === currentPositionId) {
            await loadRequirements();
        }
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudo restaurar el orden.', 'warning');
    } finally {
        requirementOrderSaving = false;
        button.disabled = !requirementRows.length;
    }
}

function bindRequirementOrderDrag(tbody) {
    if (tbody.dataset.orderDragBound) return;
    tbody.dataset.orderDragBound = '1';
    let dragging = null, originWorker = null, originPosition = null;
    let startedOnControl = false;
    const isControl = target => !!target.closest('button,a,input,select,textarea,[contenteditable="true"]');
    tbody.addEventListener('mousedown', event => { startedOnControl = isControl(event.target); });
    const clearTargets = () => tbody.querySelectorAll('.requirement-drop-before,.requirement-drop-after,.requirement-drop-inside,.requirement-drop-outside').forEach(row => row.classList.remove('requirement-drop-before', 'requirement-drop-after', 'requirement-drop-inside', 'requirement-drop-outside'));
    const dropPlacement = (target, event) => {
        if (dragging?.dataset.orderKind === 'record' && dragging.dataset.orderScope !== '0' && (target.hasAttribute('data-order-root-drop') || target.dataset.orderScope === '0')) return 'outside';
        const box = target.getBoundingClientRect();
        const relativeY = event.clientY - box.top;
        if (dragging?.dataset.orderKind === 'record' && dragging.dataset.orderScope === '0' && target.dataset.orderKind === 'folder' && relativeY > box.height * 0.22 && relativeY < box.height * 0.78) return 'inside';
        return relativeY < box.height / 2 ? 'before' : 'after';
    };
    const validTarget = event => {
        const target = event.target.closest('tr[data-order-id],tr[data-order-root-drop]');
        if (!dragging || !target || target === dragging) return null;
        const member = dragging.dataset.orderKind === 'record' && dragging.dataset.orderScope !== '0';
        if (target.hasAttribute('data-order-root-drop')) return member ? target : null;
        if (member && target.dataset.orderScope === '0') {
            if (target.dataset.orderKind === 'folder') {
                const box = target.getBoundingClientRect(), y = event.clientY - box.top;
                if (y > box.height * 0.22 && y < box.height * 0.78) return null;
            }
            return target;
        }
        return target.dataset.orderScope === dragging.dataset.orderScope ? target : null;
    };
    tbody.addEventListener('dragstart', event => {
        const handle = event.target.closest('.requirement-drag-handle');
        if (!handle || requirementOrderSaving || startedOnControl || isControl(event.target)) { event.preventDefault(); return; }
        dragging = handle.closest('tr[data-order-id]');
        if (!dragging) { event.preventDefault(); return; }
        originWorker = currentWorkerId;
        originPosition = currentPositionId;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', dragging.dataset.orderKind + ':' + dragging.dataset.orderId);
        dragging.classList.add('requirement-is-dragging');
        tbody.classList.toggle('requirement-dragging-member', dragging.dataset.orderKind === 'record' && dragging.dataset.orderScope !== '0');
    });
    tbody.addEventListener('dragover', event => {
        const target = validTarget(event);
        clearTargets();
        if (!target) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        target.classList.add('requirement-drop-' + dropPlacement(target, event));
    });
    tbody.addEventListener('drop', async event => {
        const target = validTarget(event);
        if (!target || requirementOrderSaving) return;
        event.preventDefault();
        const move = {kind: dragging.dataset.orderKind, record_id: dragging.dataset.orderId, target_kind: target.dataset.orderKind || 'root', target_id: target.dataset.orderId || '0', placement: dropPlacement(target, event)};
        if (move.placement === 'outside') {
            const box = target.getBoundingClientRect();
            move.outside_placement = target.hasAttribute('data-order-root-drop') ? 'end' : (event.clientY < box.top + box.height / 2 ? 'before' : 'after');
        }
        const workerId = originWorker, positionId = originPosition;
        dragging.classList.remove('requirement-is-dragging');
        dragging = null;
        tbody.classList.remove('requirement-dragging-member');
        clearTargets();
        if (Number(currentWorkerId) !== Number(workerId) || Number(currentPositionId) !== Number(positionId)) return;
        requirementOrderSaving = true;
        tbody.setAttribute('aria-busy', 'true');
        const restoreButton = document.getElementById('restoreRequirementOrderBtn');
        if (restoreButton) restoreButton.disabled = true;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('worker_id', workerId);
        body.append('position_id', positionId);
        Object.entries(move).forEach(([key, value]) => body.append(key, value));
        try {
            const response = await fetch(`${BASE_URL}/servicios/ordenar_requisitos_pmi.php`, {method: 'POST', body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el orden.');
            if (Number(currentWorkerId) === Number(workerId) && Number(currentPositionId) === Number(positionId)) {
                if (move.placement === 'inside') openRequirementFolders.add(String(move.target_id));
                await loadRequirements();
            }
        } catch (error) {
            Swal.fire('Atenci\u00f3n', error.message || 'No se pudo guardar el orden.', 'warning');
        } finally {
            requirementOrderSaving = false;
            tbody.removeAttribute('aria-busy');
            if (restoreButton) restoreButton.disabled = !requirementRows.length;
        }
    });
    tbody.addEventListener('dragend', () => {
        dragging?.classList.remove('requirement-is-dragging');
        dragging = null;
        tbody.classList.remove('requirement-dragging-member');
        clearTargets();
    });
}

async function replicateRequirementFolder(folderId) {
    const folder = requirementFolders.find(item => Number(item.id) === Number(folderId));
    const records = requirementRows.filter(row => Number(row.folder_id) === Number(folderId));
    const targets = currentWorkerPositions.filter(position => Number(position.id) !== Number(currentPositionId));
    if (!folder || !records.length) return;
    if (!targets.length) {
        Swal.fire('Sin puestos de destino', 'El trabajador no tiene otros puestos.', 'info');
        return;
    }
    if (records.length > 100 || targets.length > 30 || records.length * targets.length > 1000) {
        Swal.fire('Carpeta demasiado grande', 'El límite es de 100 requisitos, 30 puestos y 1000 combinaciones por operación.', 'warning');
        return;
    }
    const workerId = currentWorkerId;
    const positionId = currentPositionId;
    let pendingTargets;
    try {
        const response = await fetch(`${BASE_URL}/servicios/obtener_replicas_requisitos_puesto.php?worker_id=${encodeURIComponent(workerId)}&source_position_id=${encodeURIComponent(positionId)}&folder_id=${encodeURIComponent(folderId)}`);
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron consultar los puestos de destino.');
        const pendingIds = new Set((data.pending_positions || []).map(Number));
        pendingTargets = targets.filter(position => pendingIds.has(Number(position.id)));
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
        return;
    }
    if (!pendingTargets.length) {
        Swal.fire('Carpeta al día', 'Todos sus requisitos ya están registrados u organizados en los otros puestos.', 'info');
        return;
    }
    const answer = await Swal.fire({
        title: `Replicar carpeta: ${escapeHtml(folder.name)}`,
        html: `<p class="text-start small">Se copiará la carpeta con sus ${records.length} requisito${records.length === 1 ? '' : 's'}. Los requisitos existentes se conservarán; si no están en otra carpeta, se agregarán a esta.</p><div class="text-start fw-semibold mb-2">Puestos de destino pendientes</div><div class="replicate-position-list" style="max-height:50vh;overflow-y:auto">${pendingTargets.map(position => `<label class="replicate-position-option"><span><input class="form-check-input me-2 replicate-folder-target" type="checkbox" value="${Number(position.id)}" checked>${escapeHtml(position.name)}</span></label>`).join('')}</div>`,
        showCancelButton: true,
        confirmButtonText: 'Replicar carpeta',
        cancelButtonText: 'Cancelar',
        confirmButtonColor: '#198754',
        preConfirm: () => {
            const ids = [...Swal.getPopup().querySelectorAll('.replicate-folder-target:checked')].map(input => input.value);
            if (!ids.length) { Swal.showValidationMessage('Seleccione al menos un puesto.'); return false; }
            return ids;
        }
    });
    if (!answer.isConfirmed || Number(currentWorkerId) !== Number(workerId) || Number(currentPositionId) !== Number(positionId)) return;
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', workerId);
    body.append('source_position_id', positionId);
    body.append('folder_id', folderId);
    records.forEach(row => body.append('requirement_ids[]', row.id));
    answer.value.forEach(id => body.append('target_position_ids[]', id));
    try {
        const response = await fetch(`${BASE_URL}/servicios/replicar_requisitos_puesto.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo replicar la carpeta.');
        const created = Number(data.created) || 0;
        const linked = Number(data.linked) || 0;
        const skipped = Number(data.skipped) || 0;
        const message = created === 0
            ? linked > 0
                ? `${linked} requisito${linked === 1 ? '' : 's'} existente${linked === 1 ? '' : 's'} ${linked === 1 ? 'se incorporó' : 'se incorporaron'} a la carpeta.`
                : 'La carpeta ya estaba organizada en los puestos seleccionados. No se duplicó ningún requisito.'
            : `${created} requisito${created === 1 ? '' : 's'} copiado${created === 1 ? '' : 's'} en la carpeta.${linked ? ` ${linked} existente${linked === 1 ? '' : 's'} ${linked === 1 ? 'se incorporó' : 'se incorporaron'} a ella.` : ''}${skipped > linked ? ` ${skipped - linked} ya estaba${skipped - linked === 1 ? '' : 'n'} registrado${skipped - linked === 1 ? '' : 's'} en otra carpeta.` : ''}`;
        await Swal.fire({ icon: 'success', title: created === 0 && linked > 0 ? 'Solo se replicó la carpeta' : 'Carpeta replicada', text: message, confirmButtonText: 'Aceptar' });
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
    }
}

async function openReplicateAllRequirements() {
    if (!replicateAllRequirementsModal || !currentWorkerId || !currentPositionId) return;
    const sources = requirementRows.filter(row => row.can_modify === true);
    const targets = currentWorkerPositions.filter(position => Number(position.id) !== Number(currentPositionId));
    if (!sources.length || !targets.length) return;
    const workerId = currentWorkerId;
    const positionId = currentPositionId;
    const sourceList = document.getElementById('replicateAllSourceList');
    const targetList = document.getElementById('replicateAllTargetList');
    sourceList.innerHTML = '<div class="text-muted p-2">Consultando requisitos pendientes...</div>';
    targetList.innerHTML = '';
    document.getElementById('confirmReplicateAllRequirementsBtn').disabled = true;
    replicateAllRequirementsModal.show();
    try {
        const response = await fetch(`${BASE_URL}/servicios/obtener_replicas_requisitos_puesto.php?worker_id=${encodeURIComponent(workerId)}&source_position_id=${encodeURIComponent(positionId)}`);
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron consultar los registros ya replicados.');
        if (Number(currentWorkerId) !== Number(workerId) || Number(currentPositionId) !== Number(positionId)) return;
        replicateAllExistingPairs = new Set(data.existing.map(pair => `${Number(pair.source_id)}:${Number(pair.target_position_id)}`));
        const pendingSources = sources.filter(row => targets.some(position => !replicateAllExistingPairs.has(`${Number(row.id)}:${Number(position.id)}`)));
        const pendingTargets = targets.filter(position => pendingSources.some(row => !replicateAllExistingPairs.has(`${Number(row.id)}:${Number(position.id)}`)));
        sourceList.innerHTML = pendingSources.length
            ? pendingSources.map(row => `<label class="replicate-position-option"><input class="form-check-input replicate-all-source" type="checkbox" value="${Number(row.id)}" checked><span>${escapeHtml(row.requirement)}</span></label>`).join('')
            : '<div class="alert alert-success mb-0">Todos los requisitos ya están registrados en los demás puestos.</div>';
        targetList.innerHTML = pendingTargets.map(position => `<label class="replicate-position-option"><input class="form-check-input replicate-all-target" type="checkbox" value="${Number(position.id)}" checked><span><strong>${escapeHtml(position.name)}</strong><small class="replicate-target-detail"></small></span></label>`).join('');
        updateReplicateAllSelection();
    } catch (error) {
        sourceList.innerHTML = `<div class="alert alert-danger mb-0">${escapeHtml(error.message)}</div>`;
    }
}

function updateReplicateAllSelection() {
    const sources = [...document.querySelectorAll('.replicate-all-source')];
    const targets = [...document.querySelectorAll('.replicate-all-target')];
    const checkedSources = sources.filter(input => input.checked);
    let copies = 0;
    targets.forEach(input => {
        const pending = checkedSources.filter(source => !replicateAllExistingPairs.has(`${source.value}:${input.value}`));
        const hasPending = !checkedSources.length || pending.length > 0;
        input.closest('.replicate-position-option').classList.toggle('d-none', !hasPending);
        if (!hasPending) input.checked = false;
        const detail = input.closest('.replicate-position-option').querySelector('.replicate-target-detail');
        if (detail) {
            const names = pending.map(source => source.closest('label').querySelector('span').textContent.trim());
            detail.textContent = pending.length ? `${pending.length} pendiente${pending.length === 1 ? '' : 's'}: ${names.join(' · ')}` : 'Seleccione requisitos para ver los pendientes';
            detail.title = names.join(', ');
        }
        if (input.checked) copies += pending.length;
    });
    const visibleTargets = targets.filter(input => !input.closest('.replicate-position-option').classList.contains('d-none'));
    document.getElementById('replicateAllSourceSelect').checked = sources.length > 0 && sources.every(input => input.checked);
    document.getElementById('replicateAllTargetSelect').checked = visibleTargets.length > 0 && visibleTargets.every(input => input.checked);
    const confirm = document.getElementById('confirmReplicateAllRequirementsBtn');
    confirm.disabled = !copies;
    confirm.innerHTML = `<i class="fa-solid fa-copy me-2"></i>Replicar ${copies} registro${copies === 1 ? '' : 's'}`;
}

async function confirmReplicateAllRequirements() {
    const sources = [...document.querySelectorAll('.replicate-all-source:checked')].map(input => input.value);
    const targets = [...document.querySelectorAll('.replicate-all-target:checked')].map(input => input.value);
    if (!sources.length || !targets.length) return;
    if (sources.length > 100 || targets.length > 30 || sources.length * targets.length > 1000) {
        Swal.fire('Selección demasiado grande', 'Seleccione hasta 100 requisitos, 30 puestos y 1000 combinaciones por operación.', 'warning');
        return;
    }
    const button = document.getElementById('confirmReplicateAllRequirementsBtn');
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('worker_id', currentWorkerId);
    body.append('source_position_id', currentPositionId);
    sources.forEach(id => body.append('requirement_ids[]', id));
    targets.forEach(id => body.append('target_position_ids[]', id));
    button.disabled = true;
    try {
        const response = await fetch(`${BASE_URL}/servicios/replicar_requisitos_puesto.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron replicar los requisitos.');
        replicateAllRequirementsModal.hide();
        await Swal.fire({ icon: 'success', title: 'Réplica terminada', text: `${data.created} registro(s) creados; ${data.skipped} ya existían.`, confirmButtonText: 'Aceptar' });
        await loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
    } finally {
        updateReplicateAllSelection();
    }
}

async function openReplicateRequirement(id) {
    if (!replicateRequirementModal || currentWorkerPositions.length <= 1) return;
    const list = document.getElementById('replicatePositionList');
    const summary = document.getElementById('replicateRecordSummary');
    const confirm = document.getElementById('confirmReplicateRequirementBtn');
    list.innerHTML = '<div class="text-center py-3 text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Cargando puestos...</div>';
    summary.innerHTML = '';
    confirm.disabled = true;
    document.getElementById('replicateRequirementId').value = id;
    replicateRequirementModal.show();
    try {
        const response = await fetch(`${BASE_URL}/servicios/obtener_destinos_replica_requisito.php?id=${id}`);
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron cargar los puestos.');
        summary.innerHTML = `<strong>${escapeHtml(data.record.requirement)}</strong><span class="small text-muted">Puesto actual: ${escapeHtml(data.record.source_position)}</span>`;
        if (!data.positions.length) {
            list.innerHTML = '<div class="alert alert-secondary mb-0">El trabajador no tiene otros puestos de trabajo.</div>';
            return;
        }
        list.innerHTML = data.positions.map(position => `<div class="replicate-position-option ${Number(position.already_exists) ? 'is-disabled' : ''}"><label><input class="form-check-input replicate-target-position" type="checkbox" value="${position.id}" ${Number(position.already_exists) ? 'disabled' : 'checked'}><span>${escapeHtml(position.name)}</span></label>${Number(position.already_exists) ? '<span class="badge text-bg-secondary">Ya registrado</span>' : '<span class="badge text-bg-primary">Disponible</span>'}</div>`).join('');
        const update = () => { confirm.disabled = !list.querySelector('.replicate-target-position:checked'); };
        list.onchange = update;
        update();
    } catch (error) {
        list.innerHTML = `<div class="alert alert-danger mb-0">${escapeHtml(error.message)}</div>`;
    }
}

async function confirmReplicateRequirement() {
    const id = document.getElementById('replicateRequirementId')?.value;
    const positions = [...document.querySelectorAll('.replicate-target-position:checked')].map(input => input.value);
    if (!id || !positions.length) return;
    const button = document.getElementById('confirmReplicateRequirementBtn');
    const body = new FormData();
    body.append('csrf_token', csrf);
    body.append('id', id);
    positions.forEach(positionId => body.append('position_ids[]', positionId));
    button.disabled = true;
    try {
        const response = await fetch(`${BASE_URL}/servicios/replicar_requisito_puesto.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo replicar el registro.');
        replicateRequirementModal.hide();
        await Swal.fire({ icon: 'success', title: 'Registro replicado', text: `Se replicó correctamente a ${data.created} puesto(s).`, timer: 1800, showConfirmButton: false });
        loadRequirements();
    } catch (error) {
        Swal.fire('Atención', error.message, 'warning');
    } finally {
        button.disabled = false;
    }
}
async function confirmAction(title) {
    const result = await Swal.fire({
        title,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí',
        cancelButtonText: 'Cancelar'
    });
    return result.isConfirmed;
}

function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = value ?? '';
    return div.innerHTML;
}

function postFormWithProgress(url, formData, onProgress) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', url);

        xhr.upload.addEventListener('progress', (event) => {
            if (!event.lengthComputable || typeof onProgress !== 'function') return;
            onProgress(Math.round((event.loaded / event.total) * 100));
        });

        xhr.addEventListener('load', () => {
            let data = {};
            let isJson = false;
            try {
                if (xhr.responseText) {
                    data = JSON.parse(xhr.responseText);
                    isJson = true;
                }
            } catch (e) {
                // Si no es JSON, capturar el texto de error como mensaje
                data = { ok: false, message: xhr.responseText || 'No se pudo procesar la solicitud.' };
            }

            if (xhr.status >= 200 && xhr.status < 300) {
                resolve(isJson ? data : { ok: true, data });
                return;
            }
            resolve(data.ok === false ? data : { ok: false, message: data.message || 'No se pudo procesar la solicitud.' });
        });

        xhr.addEventListener('error', () => reject(new Error('No se pudo conectar con el servidor.')));
        xhr.addEventListener('abort', () => reject(new Error('La subida fue cancelada.')));
        xhr.send(formData);
    });
}


let currentMachineId = null;
let machineDocumentModal = null;
let machineReadOnlyMode = false;
let machineDocumentRows = [];
let machineDocumentSearchTerm = '';

function initMaquinariaDatos() {
    const table = document.getElementById('maquinariaTable');
    const form = document.getElementById('maquinariaForm');
    if (!table && !form) return;

    if (table) {
        const photoModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('maquinariaFotoModal'));
    document.querySelectorAll('.js-eliminar-maquinaria').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('\u00bfEliminar maquinaria?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id);
            const response = await fetch(`${BASE_URL}/servicios/eliminar_maquinaria.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) window.location.reload();
            else Swal.fire('Atenci\u00f3n', data.message || 'No se pudo eliminar.', 'warning');
        });
    });

    document.querySelectorAll('.js-ver-foto-maquinaria').forEach((button) => {
        button.addEventListener('click', () => {
            if (!button.dataset.foto) return;
            document.getElementById('maquinariaFotoModalImg').src = `${BASE_URL}/${button.dataset.foto}`;
            photoModal.show();
        });
    });

    }

    if (!form) return;
    const contactsList = document.getElementById('machineContacts');
    const addContactButton = document.getElementById('addMachineContact');
    const contactFields = [
        ['name', 'Nombre', 'text', 150],
        ['phone', 'Celular', 'tel', 40]
    ];
    const renumberContacts = () => {
        contactsList.querySelectorAll('.machine-contact-card').forEach((card, index) => {
            card.querySelector('.machine-contact-title').textContent = `Contacto ${index + 1}`;
        });
    };
    const addContact = (contact = {}, optionalEmpty = false) => {
        const card = document.createElement('div');
        card.className = 'card mb-3 machine-contact-card';
        if (optionalEmpty) card.dataset.optionalEmpty = 'true';
        const body = document.createElement('div');
        body.className = 'card-body';
        const heading = document.createElement('div');
        heading.className = 'd-flex justify-content-between align-items-center mb-3';
        const title = document.createElement('strong');
        title.className = 'machine-contact-title';
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-outline-danger remove-machine-contact';
        remove.setAttribute('aria-label', 'Quitar contacto');
        remove.innerHTML = '<i class="fa-solid fa-trash" aria-hidden="true"></i>';
        heading.append(title, remove);
        const row = document.createElement('div');
        row.className = 'row g-3';
        contactFields.forEach(([key, labelText, type, maxLength]) => {
            const column = document.createElement('div');
            column.className = 'col-md-6';
            const label = document.createElement('label');
            label.className = 'form-label d-block w-100';
            label.textContent = labelText;
            const input = document.createElement('input');
            input.className = 'form-control';
            input.type = type;
            input.name = `contact_${key}[]`;
            input.maxLength = maxLength;
            input.value = contact[key] || '';
            input.required = !optionalEmpty;
            label.append(input);
            column.append(label);
            row.append(column);
        });
        body.append(heading, row);
        card.append(body);
        if (optionalEmpty) {
            card.addEventListener('input', () => {
                const inputs = [...card.querySelectorAll('input')];
                const hasData = inputs.some(input => input.value.trim() !== '');
                inputs.forEach(input => { input.required = hasData; });
            });
        }
        contactsList.append(card);
        renumberContacts();
        return card;
    };
    addContactButton?.addEventListener('click', () => addContact({}).querySelector('input').focus());
    contactsList?.addEventListener('click', event => {
        const button = event.target.closest('.remove-machine-contact');
        if (button) {
            button.closest('.machine-contact-card').remove();
            renumberContacts();
        }
    });

    if (window.machineInitialContacts?.length) {
        window.machineInitialContacts.forEach(contact => addContact(contact));
    } else {
        addContact({}, true);
    }
    renderMaquinariaFotoActual(window.machineCurrentPhoto || null);
    document.getElementById('maquinariaFoto')?.addEventListener('change', event => {
        const file = event.target.files[0];
        if (!file || !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) return;
        const preview = document.getElementById('maquinariaFotoPreview');
        const url = URL.createObjectURL(file);
        const image = document.createElement('img');
        image.src = url;
        image.alt = 'Vista previa de maquinaria';
        image.onload = () => URL.revokeObjectURL(url);
        preview.replaceChildren(image);
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        form.classList.add('was-validated');
        const emptyInputs = [...contactsList.querySelectorAll('.machine-contact-card')]
            .filter(card => card.dataset.optionalEmpty === 'true' && [...card.querySelectorAll('input')].every(input => input.value.trim() === ''))
            .flatMap(card => [...card.querySelectorAll('input')]);
        emptyInputs.forEach(input => { input.disabled = true; });
        const valid = form.checkValidity();
        const payload = valid ? new FormData(form) : null;
        emptyInputs.forEach(input => { input.disabled = false; });
        if (!valid) { form.reportValidity(); return; }
        const saveButton = form.querySelector('button[type="submit"]');
        saveButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/guardar_maquinaria.php`, { method: 'POST', body: payload });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la maquinaria.');
            window.location.href = `${BASE_URL}/modulos/maquinaria/datos_generales.php`;
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la maquinaria.', 'warning');
            saveButton.disabled = false;
        }
    });
    initMachineCompanyQuickActions();
    const equipmentSelect = document.getElementById('maquinariaEquipo');
    const currentEquipment = equipmentSelect?.value || '';
    const equipmentRequest = async (action, name) => {
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('action', action);
        body.append('name', name);
        const response = await fetch(`${BASE_URL}/servicios/maquinaria_tipos_equipo.php`, {method: 'POST', body});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo actualizar el catálogo.');
        return data;
    };
    document.getElementById('addMachineType')?.addEventListener('click', async () => {
        const result = await Swal.fire({title: 'Agregar equipo', input: 'text', inputLabel: 'Nombre del equipo', inputAttributes: {maxlength: '150'}, showCancelButton: true, confirmButtonText: 'Agregar', cancelButtonText: 'Cancelar', inputValidator: value => value.trim() ? undefined : 'Ingrese el nombre del equipo.'});
        if (!result.isConfirmed) return;
        try {
            const data = await equipmentRequest('add', result.value.trim());
            let option = Array.from(equipmentSelect.options).find(item => item.value === data.name);
            if (!option) { option = new Option(data.name, data.name); equipmentSelect.add(option); }
            delete option.dataset.legacy;
            equipmentSelect.value = data.name;
            equipmentSelect.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
    });
    document.getElementById('deleteMachineType')?.addEventListener('click', async () => {
        const option = equipmentSelect?.selectedOptions[0];
        if (!option || !option.value || option.dataset.legacy) { Swal.fire('Atención', 'Seleccione un equipo agregado al catálogo.', 'info'); return; }
        const result = await Swal.fire({title: '¿Eliminar equipo?', text: `Se quitará «${option.textContent}» del catálogo. Las maquinarias existentes conservarán su equipo.`, icon: 'warning', showCancelButton: true, confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar', confirmButtonColor: '#d33'});
        if (!result.isConfirmed) return;
        try {
            await equipmentRequest('delete', option.value);
            if (option.value === currentEquipment) option.dataset.legacy = '1';
            else { option.remove(); equipmentSelect.value = ''; }
            equipmentSelect.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
    });
    const brandSelect = document.getElementById('maquinariaMarca');
    const currentBrand = brandSelect?.value || '';
    const brandRequest = async (action, name) => {
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('action', action);
        body.append('name', name);
        const response = await fetch(`${BASE_URL}/servicios/maquinaria_marcas.php`, {method: 'POST', body});
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo actualizar el catálogo.');
        return data;
    };
    document.getElementById('addMachineBrand')?.addEventListener('click', async () => {
        const result = await Swal.fire({title: 'Agregar marca', input: 'text', inputLabel: 'Nombre de la marca', inputAttributes: {maxlength: '150'}, showCancelButton: true, confirmButtonText: 'Agregar', cancelButtonText: 'Cancelar', inputValidator: value => value.trim() ? undefined : 'Ingrese el nombre de la marca.'});
        if (!result.isConfirmed) return;
        try {
            const data = await brandRequest('add', result.value.trim());
            let option = Array.from(brandSelect.options).find(item => item.value === data.name);
            if (!option) { option = new Option(data.name, data.name); brandSelect.add(option); }
            delete option.dataset.legacy;
            brandSelect.value = data.name;
            brandSelect.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
    });
    document.getElementById('deleteMachineBrand')?.addEventListener('click', async () => {
        const option = brandSelect?.selectedOptions[0];
        if (!option || !option.value || option.dataset.legacy) { Swal.fire('Atención', 'Seleccione una marca del catálogo.', 'info'); return; }
        const result = await Swal.fire({title: '¿Eliminar marca?', text: `Se quitará «${option.textContent}» del catálogo. Las maquinarias existentes conservarán su marca.`, icon: 'warning', showCancelButton: true, confirmButtonText: 'Eliminar', cancelButtonText: 'Cancelar', confirmButtonColor: '#d33'});
        if (!result.isConfirmed) return;
        try {
            await brandRequest('delete', option.value);
            if (option.value === currentBrand) option.dataset.legacy = '1';
            else { option.remove(); brandSelect.value = ''; }
            brandSelect.dispatchEvent(new Event('change', {bubbles: true}));
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); }
    });
}

function setMachineCompanyValue(value) {
    const companySelect = document.getElementById('maquinariaEmpresa');
    if (!companySelect) return;
    if (window.jQuery && $.fn.select2) {
        jQuery(companySelect).val(value || null).trigger('change');
        return;
    }
    companySelect.value = value;
    companySelect.dispatchEvent(new Event('change', { bubbles: true }));
}

function initMachineCompanyQuickActions() {
    const companySelect = document.getElementById('maquinariaEmpresa');
    const quickModalElement = document.getElementById('machineCompanyQuickModal');
    const quickForm = document.getElementById('machineCompanyQuickForm');
    const quickName = document.getElementById('machineCompanyQuickName');
    const openButton = document.getElementById('openMachineCompanyModalBtn');
    const deleteButton = document.getElementById('deleteMachineCompanyBtn');
    const quickModal = quickModalElement ? bootstrap.Modal.getOrCreateInstance(quickModalElement) : null;

    if (!companySelect || !quickModal || !quickForm) return;

    openButton?.addEventListener('click', () => {
        quickForm.reset();
        quickForm.classList.remove('was-validated');
        quickModal.show();
        setTimeout(() => quickName?.focus(), 180);
    });

    quickForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!quickForm.checkValidity()) {
            quickForm.classList.add('was-validated');
            return;
        }

        const submitButton = quickForm.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await fetch(personalServiceUrl('guardar_empresa.php'), {
                method: 'POST',
                body: new FormData(quickForm)
            });
            const data = await response.json();
            if (!data.ok) {
                Swal.fire('Atenci\u00f3n', data.message || 'No se pudo guardar la empresa.', 'warning');
                return;
            }

            const existing = Array.from(companySelect.options).find((option) => option.value === String(data.id));
            if (existing) {
                existing.textContent = data.text;
            } else {
                companySelect.append(new Option(data.text, data.id, false, false));
            }
            setMachineCompanyValue(String(data.id));
            quickModal.hide();
            Swal.fire({ icon: 'success', title: 'Empresa agregada', timer: 1200, showConfirmButton: false });
        } catch (error) {
            Swal.fire('Atenci\u00f3n', 'No se pudo guardar la empresa.', 'warning');
        } finally {
            submitButton.disabled = false;
        }
    });

    deleteButton?.addEventListener('click', async () => {
        const value = String(companySelect.value || '');
        if (!value || !/^\d+$/.test(value)) {
            Swal.fire('Atenci\u00f3n', 'Seleccione una empresa guardada para eliminar.', 'warning');
            return;
        }

        const result = await Swal.fire({
            title: '\u00bfEliminar empresa?',
            text: 'Solo se eliminara si no esta asignada a ningun personal ni maquinaria.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Si, eliminar',
            cancelButtonText: 'Cancelar'
        });
        if (!result.isConfirmed) return;

        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('id', value);

        const response = await fetch(personalServiceUrl('eliminar_empresa.php'), { method: 'POST', body });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atenci\u00f3n', data.message || 'No se pudo eliminar la empresa.', 'warning');
            return;
        }

        Array.from(companySelect.options).find((option) => option.value === value)?.remove();
        setMachineCompanyValue('');
        Swal.fire({ icon: 'success', title: 'Empresa eliminada', timer: 1200, showConfirmButton: false });
    });
}

function renderMaquinariaFotoActual(path) {
    const box = document.getElementById('maquinariaFotoActual');
    if (!box) return;
    if (!path) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    box.classList.remove('d-none');
    box.innerHTML = `<i class="fa-solid fa-image text-primary me-2"></i><a target="_blank" href="${BASE_URL}/${path}">Ver foto actual</a>`;
}

function initMaquinariaDocumentos() {
    const machineSearchElement = document.getElementById('machineSearch');
    if (!machineSearchElement) return;

    machineDocumentModal = new bootstrap.Modal(document.getElementById('machineDocumentModal'));

    if (window.jQuery && $.fn.select2) {
        $('#machineSearch').select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: 'Escriba equipo, marca, serie o placa',
            ajax: {
                url: `${BASE_URL}/servicios/buscar_maquinaria.php`,
                dataType: 'json',
                delay: 250,
                data: (params) => ({ q: params.term || '' })
            }
        });

        $('#machineSearch').on('select2:select', (event) => loadMachine(event.params.data.id));

        $('#machineDocumentSelect').select2({
            theme: 'bootstrap4',
            dropdownParent: $('#machineDocumentModal'),
            width: '100%',
            placeholder: 'Buscar documento',
            ajax: {
                url: `${BASE_URL}/servicios/catalogo_documentos_maquinaria.php`,
                dataType: 'json',
                delay: 200,
                data: (params) => ({ q: params.term || '' })
            }
        });
    }

    machineSearchElement.addEventListener('change', (event) => {
        if (event.target.value) loadMachine(event.target.value);
    });
    document.getElementById('machineDocumentSearchForm').addEventListener('submit', (event) => {
        event.preventDefault();
        machineDocumentSearchTerm = document.getElementById('machineDocumentSearchInput').value.trim();
        renderMachineDocuments();
    });

    if (machineSearchElement.value) {
        loadMachine(machineSearchElement.value).then(() => {
            const recordId = Number(window.initialMachineDocumentRecordId || 0);
            if (recordId > 0) window.setTimeout(() => openEditMachineDocument(recordId), 150);
            else if (window.initialMachineDocumentCatalog) window.setTimeout(() => {
                openAddMachineDocument();
                const catalog = window.initialMachineDocumentCatalog;
                $('#machineDocumentSelect').append(new Option(catalog.name, catalog.id, true, true)).trigger('change');
            }, 150);
        });
    }

    document.getElementById('downloadMachineDocumentsBtn')?.addEventListener('click', downloadMachineDocumentsBundle);
    document.getElementById('downloadSelectedMachineDocumentsBtn')?.addEventListener('click', downloadSelectedMachineDocumentsBundle);
    document.getElementById('addMachineDocumentBtn')?.addEventListener('click', openAddMachineDocument);
    document.getElementById('changeMachinePhotoBtn')?.addEventListener('click', () => {
        if (!currentMachineId) {
            Swal.fire('Atención', 'Seleccione una maquinaria.', 'warning');
            return;
        }
        document.getElementById('machinePhotoInput')?.click();
    });
    document.getElementById('machinePhotoInput')?.addEventListener('change', uploadMachinePhoto);
    document.getElementById('machineDocumentForm')?.addEventListener('submit', saveMachineDocument);
    document.getElementById('newMachineCatalogDocumentBtn')?.addEventListener('click', addMachineCatalogDocument);
    document.getElementById('deleteMachineCatalogDocumentBtn')?.addEventListener('click', deleteMachineCatalogDocument);
}
async function uploadMachinePhoto(event) {
    const input = event.currentTarget;
    const file = input.files?.[0];
    if (!file || !currentMachineId) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('maquinaria_id', currentMachineId);
    form.append('foto', file);

    const response = await fetch(`${BASE_URL}/servicios/subir_foto_maquinaria.php`, { method: 'POST', body: form });
    const data = await response.json();
    input.value = '';

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo cambiar la foto.', 'warning');
        return;
    }

    document.getElementById('machinePhoto').src = `${data.path}?v=${Date.now()}`;
    Swal.fire('Actualizado', 'Foto de maquinaria actualizada.', 'success');
}
async function loadMachine(id) {
    currentMachineId = id;
    machineDocumentSearchTerm = '';
    document.getElementById('machineDocumentSearchInput').value = '';
    const response = await fetch(`${BASE_URL}/servicios/perfil_maquinaria.php?id=${id}`);
    const data = await response.json();
    if (!data.ok) return;

    const machine = data.maquinaria;
    document.getElementById('machineDocumentsWorkspace').classList.remove('d-none');
    document.getElementById('machinePhoto').src = machine.foto_path ? `${BASE_URL}/${machine.foto_path}` : `${BASE_URL}/recursos/imagen_referencial.php`;
    document.getElementById('machineEquipo').textContent = machine.equipo || '';
    document.getElementById('machineMarca').textContent = machine.marca || '-';
    const contacts = machine.contactos || [];
    document.getElementById('machineContacto').innerHTML = contacts.length
        ? contacts.map(contact => `<div class="mb-2"><strong>${escapeHtml(contact.name || '')}</strong>${[contact.position, contact.phone, contact.email].filter(Boolean).map(value => `<div>${escapeHtml(value)}</div>`).join('')}</div>`).join('')
        : '-';
    document.getElementById('machineEmpresa').textContent = machine.empresa || '';
    document.getElementById('machineSerie').textContent = machine.serie_placa || '';
    document.getElementById('machineAnio').textContent = machine.anio_equipo || '';
    loadMachineDocuments();
}

async function loadMachineDocuments() {
    if (!currentMachineId) return;
    const response = await fetch(`${BASE_URL}/servicios/listar_documentos_maquinaria.php?maquinaria_id=${currentMachineId}&t=${Date.now()}`);
    const data = await response.json();
    machineDocumentRows = data.rows || [];
    renderMachineDocuments();
}

function machineDocumentDownloadName(row) {
    const clean = value => String(value || '').replace(/[<>:"/\\|?*\u0000-\u001f\u007f]/g, ' ').replace(/\s+/g, ' ').trim().replace(/[. ]+$/, '');
    const original = String(row.archivo_nombre_original || row.archivo_path || '');
    const extension = original.match(/\.([a-zA-Z0-9]+)$/)?.[1] || 'pdf';
    return [clean(row.documento) || 'Documento', clean(document.getElementById('machineSerie')?.textContent) || 'Sin placa o serie', clean(document.getElementById('machineEquipo')?.textContent) || 'Equipo'].join(' - ') + '.' + extension;
}

function renderMachineDocuments() {
    const tbody = document.querySelector('#machineDocumentsTable tbody');
    tbody.innerHTML = '';
    const search = machineDocumentSearchTerm.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const rows = search ? machineDocumentRows.filter(row => String(row.documento || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(search)) : machineDocumentRows;
    document.getElementById('machineDocumentSearchFeedback').textContent = search ? `${rows.length} documento${rows.length === 1 ? '' : 's'} encontrado${rows.length === 1 ? '' : 's'}` : '';
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${search ? 'No se encontraron documentos con esa búsqueda.' : 'No hay documentos registrados para este equipo.'}</td></tr>`;
        return;
    }
    rows.forEach((row) => {
        const hasPdf = !!row.archivo_path;
        const downloadName = escapeHtml(machineDocumentDownloadName(row));
        const downloadButton = hasPdf
            ? `<a class="btn btn-sm btn-outline-success" href="${BASE_URL}/${row.archivo_path}" download="${downloadName}" title="Descargar documento"><i class="fa-solid fa-download"></i></a>`
            : '';
        tbody.insertAdjacentHTML('beforeend', `
            <tr>
                <td class="text-center">
                    <input class="form-check-input machine-document-download-check" type="checkbox" value="${row.id}" ${hasPdf ? '' : 'disabled'} title="${hasPdf ? 'Seleccionar archivo' : 'Sin archivo adjunto'}">
                </td>
                <td>${escapeHtml(row.documento)}</td>
                <td>${row.fecha_registro}</td>
                <td>${row.fecha_inicio}</td>
                <td>${row.fecha_fin}</td>
                <td><span class="badge ${row.status.class}">${row.status.label}</span></td>
                <td>${escapeHtml(row.registered_by || '')}</td>
                <td class="text-nowrap">
                    <button class="btn btn-sm btn-outline-primary" type="button" onclick="openEditMachineDocument(${row.id})"><i class="fa-solid fa-pen"></i></button>
                    <button class="btn btn-sm btn-outline-secondary" type="button" onclick="openViewMachineDocument(${row.id})"><i class="fa-solid fa-eye"></i></button>
                    <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteMachineDocument(${row.id})"><i class="fa-solid fa-trash"></i></button>
                    ${downloadButton}
                </td>
            </tr>
        `);
    });
}

let machineCanObserveCurrentDocument = false;

function openAddMachineDocument() {
    if (!currentMachineId) {
        Swal.fire('Atenci\u00f3n', 'Seleccione una maquinaria.', 'warning');
        return;
    }
    machineReadOnlyMode = false;
    machineCanObserveCurrentDocument = window.canManageMachineDocumentObservations === true;
    const form = document.getElementById('machineDocumentForm');
    form.reset();
    resetMachineDocumentFileInput();
    form.classList.remove('was-validated');
    setMachineDocumentReadonly(false);
    document.getElementById('machineDocumentModalTitle').textContent = 'Agregar documentos';
    document.getElementById('machineDocumentId').value = '';
    document.getElementById('machineDocumentMachineId').value = currentMachineId;
    renderMachineObservationAudit(null, []);
    renderMachineObservationState(null);
    setMachineObservationVisibility(false);
    const today = localDateValue();
    document.getElementById('machineRegistrationDate').value = today;
    document.getElementById('machineStartDate').value = '';
    $('#machineDocumentSelect').val(null).trigger('change');
    renderMachineCurrentPdf(null);
    machineDocumentModal.show();
}

async function openEditMachineDocument(id) {
    machineReadOnlyMode = false;
    const data = await fillMachineDocumentModal(id);
    const canEdit = data?.can_edit === true;
    machineReadOnlyMode = !canEdit;
    setMachineDocumentReadonly(!canEdit);
    setMachineObservationVisibility(!canEdit);
    document.getElementById('machineDocumentModalTitle').textContent = canEdit ? 'Editar documentos' : 'Visualizar documentos';
    machineDocumentModal.show();
}
async function openViewMachineDocument(id) {
    machineReadOnlyMode = true;
    await fillMachineDocumentModal(id);
    setMachineDocumentReadonly(true);
    setMachineObservationVisibility(true);
    document.getElementById('machineDocumentModalTitle').textContent = 'Visualizar documentos';
    machineDocumentModal.show();
}

async function fillMachineDocumentModal(id) {
    resetMachineDocumentFileInput();
    const response = await fetch(`${BASE_URL}/servicios/obtener_documento_maquinaria.php?id=${id}`);
    const data = await response.json();
    const row = data.row;
    machineCanObserveCurrentDocument = data.can_observe === true;
    document.getElementById('machineDocumentId').value = row.id;
    document.getElementById('machineDocumentMachineId').value = row.maquinaria_id;
    document.getElementById('machineRegistrationDate').value = row.fecha_registro;
    document.getElementById('machineStartDate').value = row.fecha_inicio;
    document.getElementById('machineEndDate').value = row.fecha_fin;
    document.getElementById('machineObservations').value = '';
    renderMachineObservationAudit(row, data.activity || []);
    renderMachineObservationState(row.observation_status);
    const option = new Option(row.documento, row.documento_id, true, true);
    $('#machineDocumentSelect').append(option).trigger('change');
    renderMachineCurrentPdf(row);
    return data;
}

function setMachineObservationVisibility(viewMode) {
    const block = document.getElementById('machineObservationBlock');
    const input = document.getElementById('machineObservations');
    if (!block || !input) return;
    const canManage = window.canManageMachineDocumentObservations === true && machineCanObserveCurrentDocument;
    const visible = canManage || viewMode || document.getElementById('machineDocumentId')?.value === '';
    block.classList.toggle('d-none', !visible);
    input.disabled = machineReadOnlyMode || !canManage || !visible;
    input.classList.toggle('observation-input-locked', input.disabled);
    input.placeholder = canManage ? 'Escriba una nueva observación...' : 'No tiene autorización para agregar observaciones a este documento.';
}

function renderMachineObservationState(status) {
    const badge = document.getElementById('machineObservationState');
    if (!badge) return;
    const normalized = String(status || 'none');
    badge.className = 'requirement-observation-state';
    if (normalized === 'observed') { badge.classList.add('is-observed'); badge.textContent = 'Observado'; return; }
    if (normalized === 'approved') { badge.classList.add('is-approved'); badge.textContent = 'Conforme'; return; }
    badge.classList.add('d-none'); badge.textContent = '';
}

function renderMachineObservationAudit(row, activity) {
    const box = document.getElementById('machineObservationAuditBox');
    const list = document.getElementById('machineObservationAuditList');
    const title = document.getElementById('machineObservationHistoryTitle');
    if (!box || !list) return;
    const entries = (activity || []).filter(entry => entry.action_type === 'observacion_registrada').map(entry => ({author: entry.user_name || 'Usuario', role: requirementObservationRole(entry.user_role), date: entry.created_at, content: cleanRequirementObservation(entry.description)})).filter(entry => entry.content !== '');
    if (!entries.length && row?.review_observation) entries.push({author: row.observation_by || 'Usuario', role: requirementObservationRole(row.observation_by_role), date: row.observation_at, content: cleanRequirementObservation(row.review_observation)});
    if (!entries.length) { box.classList.add('d-none'); list.innerHTML = ''; return; }
    box.classList.remove('d-none');
    title.textContent = `Historial de observaciones (${entries.length})`;
    list.innerHTML = `<div class="observation-timeline">${entries.map(entry => `<article class="observation-entry"><div class="observation-entry-header"><span class="observation-avatar"><i class="fa-solid fa-user"></i></span><div class="observation-author"><strong>${escapeHtml(entry.author)}</strong><span>${escapeHtml(entry.role)}</span></div><time>${escapeHtml(formatAuditDate(entry.date))}</time></div><p>${escapeHtml(entry.content)}</p></article>`).join('')}</div>`;
}

function resetMachineDocumentFileInput() {
    const input = document.getElementById('machinePdfInput');
    if (!input) return;
    input.value = '';
    input.classList.remove('is-valid', 'is-invalid');
}

function renderMachineCurrentPdf(row) {
    const box = document.getElementById('machineCurrentPdf');
    if (!box) return;
    if (!row || !row.archivo_path) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    box.classList.remove('d-none');
    box.innerHTML = `
        ${documentAttachmentHeader(row)}
        <div class="d-flex gap-2 mt-2">
            <a class="btn btn-sm btn-outline-primary" target="_blank" href="${BASE_URL}/${row.archivo_path}"><i class="fa-solid fa-up-right-from-square me-1"></i>Abrir</a>
            <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteMachineDocumentPdf(${row.id})"><i class="fa-solid fa-trash me-1"></i>Eliminar</button>
        </div>`;
}

function setMachineDocumentReadonly(state) {
    document.querySelectorAll('#machineDocumentForm input, #machineDocumentForm textarea, #machineDocumentForm select').forEach((el) => {
        if (el.name === 'csrf_token' || el.type === 'hidden') return;
        el.disabled = state;
    });
    document.querySelector('#machineDocumentForm button[type="submit"]')?.classList.toggle('d-none', state);
    document.getElementById('machinePdfInput')?.classList.toggle('d-none', state);
    document.getElementById('newMachineCatalogDocumentBtn')?.classList.toggle('d-none', state);
    document.getElementById('deleteMachineCatalogDocumentBtn')?.classList.toggle('d-none', state);
}

async function addMachineCatalogDocument() {
    const focusTrap = machineDocumentModal?._focustrap;
    focusTrap?.deactivate?.();

    let value = null;
    try {
        const result = await Swal.fire({
            title: 'Nuevo documento',
            input: 'text',
            inputPlaceholder: 'Nombre del documento',
            showCancelButton: true,
            confirmButtonText: 'Agregar',
            cancelButtonText: 'Cancelar',
            didOpen: () => Swal.getInput()?.focus()
        });
        value = result.value;
    } finally {
        setTimeout(() => focusTrap?.activate?.(), 0);
    }

    if (!value) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('nombre', value);

    const response = await fetch(`${BASE_URL}/servicios/guardar_catalogo_documento_maquinaria.php`, { method: 'POST', body: form });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo agregar el documento.', 'warning');
        return;
    }

    const option = new Option(data.text, data.id, true, true);
    $('#machineDocumentSelect').append(option).trigger('change');
}

async function deleteMachineCatalogDocument() {
    const select = $('#machineDocumentSelect');
    const documentId = select.val();
    const documentText = select.find('option:selected').text().trim();

    if (!documentId) {
        Swal.fire('Atención', 'Seleccione un documento para eliminar.', 'warning');
        return;
    }

    const result = await Swal.fire({
        title: '¿Eliminar documento?',
        text: `Se quitará "${documentText}" del catálogo si no tiene registros asociados.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    });

    if (!result.isConfirmed) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', documentId);

    const response = await fetch(`${BASE_URL}/servicios/eliminar_catalogo_documento_maquinaria.php`, { method: 'POST', body: form });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo eliminar el documento.', 'warning');
        return;
    }

    select.find(`option[value="${documentId}"]`).remove();
    select.val(null).trigger('change');
    Swal.fire('Eliminado', data.message || 'Documento eliminado.', 'success');
}
async function saveMachineDocument(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (machineReadOnlyMode || !form.checkValidity()) return;

    const submitButton = form.querySelector('button[type="submit"]');
    const progressBox = document.getElementById('machineUploadProgress');
    const progressBar = progressBox?.querySelector('.progress-bar');
    const progressLabel = progressBox?.querySelector('small');

    function renderProgress(percent) {
        if (!progressBox || !progressBar || !progressLabel) return;
        progressBox.classList.remove('d-none');
        progressBar.style.width = `${percent}%`;
        progressBar.setAttribute('aria-valuenow', String(percent));
        progressLabel.textContent = percent < 100 ? `Subiendo archivo: ${percent}%` : 'Procesando archivo...';
    }

    submitButton.disabled = true;
    renderProgress(0);

    try {
        const data = await postFormWithProgress(
            `${BASE_URL}/servicios/guardar_documento_maquinaria.php`,
            new FormData(form),
            renderProgress
        );

        if (!data.ok) {
            Swal.fire('Atenci\u00f3n', data.message || 'No se pudo guardar.', 'warning');
            return;
        }
        machineDocumentModal.hide();
        loadMachineDocuments();
    } catch (error) {
        Swal.fire('Atenci\u00f3n', error.message || 'No se pudo guardar.', 'warning');
    } finally {
        submitButton.disabled = false;
        progressBox?.classList.add('d-none');
        if (progressBar) progressBar.style.width = '0%';
        if (progressLabel) progressLabel.textContent = 'Subiendo archivo: 0%';
    }
}

async function deleteMachineDocument(id) {
    const ok = await confirmAction('\u00bfEliminar documento?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/eliminar_documento_maquinaria.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) loadMachineDocuments();
}

async function deleteMachineDocumentPdf(id) {
    const ok = await confirmAction('\u00bfEliminar PDF?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/eliminar_pdf_documento_maquinaria.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) {
        renderMachineCurrentPdf(null);
        loadMachineDocuments();
    }
}

async function downloadSelectedMachineDocumentsBundle() {
    if (!currentMachineId) {
        Swal.fire('Atención', 'Seleccione una maquinaria.', 'warning');
        return;
    }

    const selectedIds = Array.from(document.querySelectorAll('.machine-document-download-check:checked')).map((check) => check.value);
    if (!selectedIds.length) {
        Swal.fire('Atención', 'Seleccione al menos un documento para descargar.', 'warning');
        return;
    }

    await downloadMachineDocumentsZip(selectedIds);
}

async function downloadMachineDocumentsBundle() {
    if (!currentMachineId) {
        Swal.fire('Atención', 'Seleccione una maquinaria.', 'warning');
        return;
    }

    await downloadMachineDocumentsZip();
}

async function downloadMachineDocumentsZip(selectedIds = []) {
    const params = new URLSearchParams({ maquinaria_id: currentMachineId });

    if (selectedIds.length) {
        params.set('ids', selectedIds.join(','));
    }

    const response = await fetch(`${BASE_URL}/servicios/descargar_documentos_maquinaria.php?${params.toString()}`);

    if (!response.ok) {
        const data = await response.json().catch(() => ({ message: 'No se pudo generar la descarga.' }));
        Swal.fire('Atención', data.message || 'No se pudo generar la descarga.', 'warning');
        return;
    }

    const blob = await response.blob();
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="([^"]+)"/);
    const fileName = match ? match[1] : 'documentos_maquinaria.zip';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);

    if (selectedIds.length) {
        document.querySelectorAll('.machine-document-download-check:checked').forEach((check) => {
            check.checked = false;
        });
    }
}

let currentCompanyModuleId = null;
let companyDocumentModal = null;
let companyDocumentRows = [];
let companyDocumentSearchTerm = '';

function initEmpresaModuloDatos() {
    const table = document.getElementById('empresaModuloTable');
    if (!table) return;

    const form = document.getElementById('empresaModuloForm');
    const modal = new bootstrap.Modal(document.getElementById('empresaModuloModal'));
    const photoModal = new bootstrap.Modal(document.getElementById('empresaModuloFotoModal'));

    document.getElementById('nuevaEmpresaModuloBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('empresaModuloId').value = '';
        document.getElementById('empresaModuloRazonSocial').value = 'Life Maquinarias';
        document.getElementById('empresaModuloModalTitle').textContent = 'Nueva empresa';
        renderEmpresaModuloFotoActual(null);
        modal.show();
    });

    document.querySelectorAll('.js-editar-empresa-modulo').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('empresaModuloId').value = button.dataset.id || '';
            document.getElementById('empresaModuloRazonSocial').value = button.dataset.razonSocial || '';
            document.getElementById('empresaModuloRuc').value = button.dataset.ruc || '';
            document.getElementById('empresaModuloDireccion').value = button.dataset.direccion || '';
            document.getElementById('empresaModuloModalTitle').textContent = 'Editar empresa';
            renderEmpresaModuloFotoActual(button.dataset.foto || null);
            modal.show();
        });
    });

    document.querySelectorAll('.js-ver-foto-empresa-modulo').forEach((button) => {
        button.addEventListener('click', () => {
            if (!button.dataset.foto) return;
            document.getElementById('empresaModuloFotoModalImg').src = `${BASE_URL}/${button.dataset.foto}`;
            photoModal.show();
        });
    });

    document.querySelectorAll('.js-eliminar-empresa-modulo').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar empresa?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_empresa_modulo.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) window.location.reload();
            else Swal.fire('Atención', data.message || 'No se pudo eliminar la empresa.', 'warning');
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const response = await fetch(`${BASE_URL}/servicios/empresa/guardar_empresa_modulo.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar la empresa.', 'warning');
            return;
        }
        modal.hide();
        window.location.reload();
    });
}

function renderEmpresaModuloFotoActual(path) {
    const box = document.getElementById('empresaModuloFotoActual');
    if (!box) return;
    if (!path) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    box.classList.remove('d-none');
    box.innerHTML = `<i class="fa-solid fa-image text-primary me-2"></i><a target="_blank" href="${BASE_URL}/${path}">Ver foto actual</a>`;
}

function initEmpresaMaquirentaDatos() {
    const table = document.getElementById('empresaMaquirentaTable');
    if (!table) return;

    const form = document.getElementById('empresaMaquirentaForm');
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('empresaMaquirentaModal'));
    const photoModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('empresaMaquirentaFotoModal'));
    const currentPhoto = document.getElementById('empresaMaquirentaFotoActual');

    const renderCurrentPhoto = (path) => {
        if (!path) {
            currentPhoto.classList.add('d-none');
            currentPhoto.innerHTML = '';
            return;
        }
        currentPhoto.classList.remove('d-none');
        currentPhoto.innerHTML = `<i class="fa-solid fa-image text-primary me-2"></i><a target="_blank" href="${BASE_URL}/${path}">Ver foto actual</a>`;
    };

    document.getElementById('nuevaEmpresaMaquirentaBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('empresaMaquirentaId').value = '';
        document.getElementById('empresaMaquirentaModalTitle').textContent = 'Nueva empresa Maquirenta';
        renderCurrentPhoto(null);
        modal.show();
    });

    document.querySelectorAll('.js-editar-empresa-maquirenta').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('empresaMaquirentaId').value = button.dataset.id || '';
            document.getElementById('empresaMaquirentaRazonSocial').value = button.dataset.razonSocial || '';
            document.getElementById('empresaMaquirentaRuc').value = button.dataset.ruc || '';
            document.getElementById('empresaMaquirentaDireccion').value = button.dataset.direccion || '';
            document.getElementById('empresaMaquirentaModalTitle').textContent = 'Editar empresa Maquirenta';
            renderCurrentPhoto(button.dataset.foto || null);
            modal.show();
        });
    });

    document.querySelectorAll('.js-ver-foto-empresa-maquirenta').forEach((button) => {
        button.addEventListener('click', () => {
            if (!button.dataset.foto) return;
            document.getElementById('empresaMaquirentaFotoModalImg').src = `${BASE_URL}/${button.dataset.foto}`;
            photoModal.show();
        });
    });

    document.querySelectorAll('.js-eliminar-empresa-maquirenta').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar empresa Maquirenta?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            const response = await fetch(`${BASE_URL}/servicios/empresa_maquirenta/eliminar_empresa.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) window.location.reload();
            else Swal.fire('Atención', data.message || 'No se pudo eliminar la empresa Maquirenta.', 'warning');
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const submitButton = form.querySelector('[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/empresa_maquirenta/guardar_empresa.php`, { method: 'POST', body: new FormData(form) });
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar la empresa Maquirenta.');
            modal.hide();
            window.location.reload();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo guardar la empresa Maquirenta.', 'warning');
        } finally {
            submitButton.disabled = false;
        }
    });
}

function initEmpresaModuloDocumentos() {
    const companySearchElement = document.getElementById('companyModuleSearch');
    if (!companySearchElement) return;

    companyDocumentModal = new bootstrap.Modal(document.getElementById('companyDocumentModal'));

    if (window.jQuery && $.fn.select2) {
        $('#companyModuleSearch').select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: 'Escriba razon social o RUC'
        });
        $('#companyModuleSearch').on('select2:select', (event) => loadCompanyModule(event.params.data.id));
        $('#companyDocumentSelect').select2({
            theme: 'bootstrap4',
            dropdownParent: $('#companyDocumentModal'),
            width: '100%',
            placeholder: 'Buscar documento'
        });
    }

    companySearchElement.addEventListener('change', (event) => {
        if (event.target.value) loadCompanyModule(event.target.value);
    });
    document.getElementById('companyDocumentSearchForm').addEventListener('submit', (event) => {
        event.preventDefault();
        companyDocumentSearchTerm = document.getElementById('companyDocumentSearchInput').value.trim();
        renderCompanyDocuments();
    });

    document.getElementById('downloadCompanyDocumentsBtn')?.addEventListener('click', downloadCompanyDocumentsBundle);
    document.getElementById('downloadSelectedCompanyDocumentsBtn')?.addEventListener('click', downloadSelectedCompanyDocumentsBundle);
    document.getElementById('addCompanyDocumentBtn')?.addEventListener('click', openAddCompanyDocument);
    document.getElementById('companyDocumentForm')?.addEventListener('submit', saveCompanyDocument);
    document.getElementById('newCompanyCatalogDocumentBtn')?.addEventListener('click', addCompanyCatalogDocument);
    document.getElementById('deleteCompanyCatalogDocumentBtn')?.addEventListener('click', deleteCompanyCatalogDocument);
    document.getElementById('changeCompanyModulePhotoBtn')?.addEventListener('click', () => {
        if (!currentCompanyModuleId) {
            Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            return;
        }
        document.getElementById('companyModulePhotoInput')?.click();
    });
    document.getElementById('companyModulePhotoInput')?.addEventListener('change', uploadCompanyModulePhoto);
}

async function uploadCompanyModulePhoto(event) {
    const input = event.currentTarget;
    const file = input.files?.[0];
    if (!file || !currentCompanyModuleId) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('empresa_id', currentCompanyModuleId);
    form.append('foto', file);

    const response = await fetch(`${BASE_URL}/servicios/empresa/subir_foto_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    input.value = '';

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo cambiar la foto.', 'warning');
        return;
    }

    document.getElementById('companyModulePhoto').src = `${data.path}?v=${Date.now()}`;
    Swal.fire('Actualizado', 'Foto de empresa actualizada.', 'success');
}

async function loadCompanyModule(id) {
    currentCompanyModuleId = id;
    companyDocumentSearchTerm = '';
    document.getElementById('companyDocumentSearchInput').value = '';
    const response = await fetch(`${BASE_URL}/servicios/empresa/perfil_empresa.php?id=${id}`);
    const data = await response.json();
    if (!data.ok) return;

    const company = data.empresa;
    document.getElementById('companyDocumentsWorkspace').classList.remove('d-none');
    document.getElementById('companyModulePhoto').src = company.foto_path ? `${BASE_URL}/${company.foto_path}` : `${BASE_URL}/recursos/imagen_referencial.php`;
    document.getElementById('companyModuleName').textContent = company.razon_social || '';
    document.getElementById('companyModuleRuc').textContent = company.ruc || '';
    document.getElementById('companyModuleAddress').textContent = company.direccion || '';
    loadCompanyDocuments();
}

async function loadCompanyDocuments() {
    if (!currentCompanyModuleId) return;
    const response = await fetch(`${BASE_URL}/servicios/empresa/listar_documentos_empresa.php?empresa_id=${currentCompanyModuleId}&t=${Date.now()}`);
    const data = await response.json();
    companyDocumentRows = data.rows || [];
    renderCompanyDocuments();
}

function renderCompanyDocuments() {
    const tbody = document.querySelector('#companyDocumentsTable tbody');
    tbody.innerHTML = '';
    const search = companyDocumentSearchTerm.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const rows = search ? companyDocumentRows.filter(row => String(row.documento || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(search)) : companyDocumentRows;
    document.getElementById('companyDocumentSearchFeedback').textContent = search ? `${rows.length} documento${rows.length === 1 ? '' : 's'} encontrado${rows.length === 1 ? '' : 's'}` : '';
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${search ? 'No se encontraron documentos con esa búsqueda.' : 'No hay documentos registrados para esta empresa.'}</td></tr>`;
        return;
    }
    rows.forEach((row) => {
        const hasPdf = !!row.archivo_path;
        const downloadName = escapeHtml(row.archivo_nombre_original || `${row.documento}.pdf`);
        const downloadButton = hasPdf
            ? `<a class="btn btn-sm btn-outline-success" href="${BASE_URL}/${row.archivo_path}" download="${downloadName}" title="Descargar documento"><i class="fa-solid fa-download"></i></a>`
            : '';
        tbody.insertAdjacentHTML('beforeend', `
            <tr>
                <td class="text-center">
                    <input class="form-check-input company-document-download-check" type="checkbox" value="${row.id}" ${hasPdf ? '' : 'disabled'} title="${hasPdf ? 'Seleccionar archivo' : 'Sin archivo adjunto'}">
                </td>
                <td>${escapeHtml(row.documento)}</td>
                <td>${row.fecha_registro}</td>
                <td>${row.fecha_inicio}</td>
                <td>${row.fecha_fin}</td>
                <td><span class="badge ${row.status.class}">${row.status.label}</span></td>
                <td>${escapeHtml(row.registered_by || '')}</td>
                <td class="text-nowrap">
                    <button class="btn btn-sm btn-outline-primary" type="button" onclick="openEditCompanyDocument(${row.id})"><i class="fa-solid fa-pen"></i></button>
                    <button class="btn btn-sm btn-outline-secondary" type="button" onclick="openViewCompanyDocument(${row.id})"><i class="fa-solid fa-eye"></i></button>
                    <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteCompanyDocument(${row.id})"><i class="fa-solid fa-trash"></i></button>
                    ${downloadButton}
                </td>
            </tr>
        `);
    });
}

function openAddCompanyDocument() {
    if (!currentCompanyModuleId) {
        Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
        return;
    }
    const form = document.getElementById('companyDocumentForm');
    form.reset();
    resetCompanyDocumentFileInput();
    form.classList.remove('was-validated');
    setCompanyDocumentReadonly(false);
    document.getElementById('companyDocumentModalTitle').textContent = 'Agregar documentos';
    document.getElementById('companyDocumentId').value = '';
    document.getElementById('companyDocumentCompanyId').value = currentCompanyModuleId;
    document.getElementById('companyRegistrationDate').value = localDateValue();
    if (window.jQuery && $.fn.select2) {
        $('#companyDocumentSelect').val('').trigger('change');
    }
    renderCompanyCurrentPdf(null);
    companyDocumentModal.show();
}

async function openEditCompanyDocument(id) {
    await fillCompanyDocumentModal(id);
    setCompanyDocumentReadonly(false);
    document.getElementById('companyDocumentModalTitle').textContent = 'Editar documentos';
    companyDocumentModal.show();
}

async function openViewCompanyDocument(id) {
    await fillCompanyDocumentModal(id);
    setCompanyDocumentReadonly(true);
    document.getElementById('companyDocumentModalTitle').textContent = 'Visualizar documentos';
    companyDocumentModal.show();
}

async function fillCompanyDocumentModal(id) {
    resetCompanyDocumentFileInput();
    const response = await fetch(`${BASE_URL}/servicios/empresa/obtener_documento_empresa.php?id=${id}`);
    const data = await response.json();
    const row = data.row;
    document.getElementById('companyDocumentId').value = row.id;
    document.getElementById('companyDocumentCompanyId').value = row.empresa_id;
    document.getElementById('companyDocumentSelect').value = row.documento_id;
    if (window.jQuery && $.fn.select2) {
        $('#companyDocumentSelect').trigger('change');
    }
    document.getElementById('companyRegistrationDate').value = row.fecha_registro;
    document.getElementById('companyStartDate').value = row.fecha_inicio;
    document.getElementById('companyEndDate').value = row.fecha_fin;
    document.getElementById('companyObservations').value = row.observaciones || '';
    renderCompanyCurrentPdf(row);
}

function resetCompanyDocumentFileInput() {
    const input = document.getElementById('companyPdfInput');
    if (!input) return;
    input.value = '';
    input.classList.remove('is-valid', 'is-invalid');
}

function renderCompanyCurrentPdf(row) {
    const box = document.getElementById('companyCurrentPdf');
    if (!box) return;
    if (!row || !row.archivo_path) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    box.classList.remove('d-none');
    box.innerHTML = `
        ${documentAttachmentHeader(row)}
        <div class="d-flex gap-2 mt-2">
            <a class="btn btn-sm btn-outline-primary" target="_blank" href="${BASE_URL}/${row.archivo_path}"><i class="fa-solid fa-up-right-from-square me-1"></i>Abrir</a>
            <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteCompanyDocumentPdf(${row.id})"><i class="fa-solid fa-trash me-1"></i>Eliminar</button>
        </div>`;
}

function setCompanyDocumentReadonly(state) {
    document.querySelectorAll('#companyDocumentForm input, #companyDocumentForm textarea, #companyDocumentForm select').forEach((el) => {
        if (el.name === 'csrf_token' || el.type === 'hidden') return;
        el.disabled = state;
    });
    document.querySelector('#companyDocumentForm button[type="submit"]')?.classList.toggle('d-none', state);
    document.getElementById('companyPdfInput')?.classList.toggle('d-none', state);
    document.getElementById('newCompanyCatalogDocumentBtn')?.classList.toggle('d-none', state);
    document.getElementById('deleteCompanyCatalogDocumentBtn')?.classList.toggle('d-none', state);
}

async function addCompanyCatalogDocument() {
    const focusTrap = companyDocumentModal?._focustrap;
    focusTrap?.deactivate?.();

    let value = null;
    try {
        const result = await Swal.fire({
            title: 'Nuevo documento',
            input: 'text',
            inputPlaceholder: 'Nombre del documento',
            showCancelButton: true,
            confirmButtonText: 'Agregar',
            cancelButtonText: 'Cancelar',
            didOpen: () => Swal.getInput()?.focus()
        });
        value = result.value;
    } finally {
        setTimeout(() => focusTrap?.activate?.(), 0);
    }

    if (!value) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('nombre', value);

    const response = await fetch(`${BASE_URL}/servicios/empresa/guardar_catalogo_documento_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo agregar el documento.', 'warning');
        return;
    }

    const select = document.getElementById('companyDocumentSelect');
    const existing = Array.from(select.options).find((option) => option.value === String(data.id));
    if (existing) {
        existing.textContent = data.text;
    } else {
        select.append(new Option(data.text, data.id, false, false));
    }
    select.value = String(data.id);
    if (window.jQuery && $.fn.select2) {
        $('#companyDocumentSelect').trigger('change');
    }
}

async function deleteCompanyCatalogDocument() {
    const select = document.getElementById('companyDocumentSelect');
    const documentId = select?.value || '';
    const documentText = select?.selectedOptions?.[0]?.textContent?.trim() || '';

    if (!documentId) {
        Swal.fire('Atención', 'Seleccione un documento para eliminar.', 'warning');
        return;
    }

    const result = await Swal.fire({
        title: '¿Eliminar documento?',
        text: `Se quitará "${documentText}" del catálogo si no tiene registros asociados.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, eliminar',
        cancelButtonText: 'Cancelar'
    });

    if (!result.isConfirmed) return;

    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', documentId);

    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_catalogo_documento_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();

    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo eliminar el documento.', 'warning');
        return;
    }

    Array.from(select.options).find((option) => option.value === String(documentId))?.remove();
    select.value = '';
    if (window.jQuery && $.fn.select2) {
        $('#companyDocumentSelect').trigger('change');
    }
    Swal.fire('Eliminado', data.message || 'Documento eliminado.', 'success');
}

async function saveCompanyDocument(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!form.checkValidity()) {
        form.classList.add('was-validated');
        return;
    }
    const submitButton = form.querySelector('button[type="submit"]');
    const progressBox = document.getElementById('companyUploadProgress');
    const progressBar = progressBox?.querySelector('.progress-bar');
    const progressLabel = progressBox?.querySelector('small');

    function renderProgress(percent) {
        if (!progressBox || !progressBar || !progressLabel) return;
        progressBox.classList.remove('d-none');
        progressBar.style.width = `${percent}%`;
        progressBar.setAttribute('aria-valuenow', String(percent));
        progressLabel.textContent = percent < 100 ? `Subiendo archivo: ${percent}%` : 'Procesando archivo...';
    }

    submitButton.disabled = true;
    renderProgress(0);
    try {
        const data = await postFormWithProgress(`${BASE_URL}/servicios/empresa/guardar_documento_empresa.php`, new FormData(form), renderProgress);
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar.', 'warning');
            return;
        }
        companyDocumentModal.hide();
        loadCompanyDocuments();
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudo guardar.', 'warning');
    } finally {
        submitButton.disabled = false;
        progressBox?.classList.add('d-none');
        if (progressBar) progressBar.style.width = '0%';
        if (progressLabel) progressLabel.textContent = 'Subiendo archivo: 0%';
    }
}

async function deleteCompanyDocument(id) {
    const ok = await confirmAction('¿Eliminar documento?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_documento_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) loadCompanyDocuments();
}

async function deleteCompanyDocumentPdf(id) {
    const ok = await confirmAction('¿Eliminar PDF?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_pdf_documento_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) {
        renderCompanyCurrentPdf(null);
        loadCompanyDocuments();
    }
}

async function downloadSelectedCompanyDocumentsBundle() {
    if (!currentCompanyModuleId) {
        Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
        return;
    }
    const selectedIds = Array.from(document.querySelectorAll('.company-document-download-check:checked')).map((check) => check.value);
    if (!selectedIds.length) {
        Swal.fire('Atención', 'Seleccione al menos un documento para descargar.', 'warning');
        return;
    }
    await downloadCompanyDocumentsZip(selectedIds);
}

async function downloadCompanyDocumentsBundle() {
    if (!currentCompanyModuleId) {
        Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
        return;
    }
    await downloadCompanyDocumentsZip();
}

async function downloadCompanyDocumentsZip(selectedIds = []) {
    const params = new URLSearchParams({ empresa_id: currentCompanyModuleId });
    if (selectedIds.length) {
        params.set('ids', selectedIds.join(','));
    }
    const response = await fetch(`${BASE_URL}/servicios/empresa/descargar_documentos_empresa.php?${params.toString()}`);
    if (!response.ok) {
        const data = await response.json().catch(() => ({ message: 'No se pudo generar la descarga.' }));
        Swal.fire('Atención', data.message || 'No se pudo generar la descarga.', 'warning');
        return;
    }
    const blob = await response.blob();
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="([^"]+)"/);
    const fileName = match ? match[1] : 'documentos_empresa.zip';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);

    if (selectedIds.length) {
        document.querySelectorAll('.company-document-download-check:checked').forEach((check) => {
            check.checked = false;
        });
    }
}

let currentCompanySecurityId = null;
let companySecurityModal = null;
let companySecurityRows = [];
let companySecuritySearchTerm = '';

function initEmpresaSeguridadDocumentos() {
    const companySearchElement = document.getElementById('companySecuritySearch');
    if (!companySearchElement) return;

    companySecurityModal = new bootstrap.Modal(document.getElementById('companySecurityModal'));

    if (window.jQuery && $.fn.select2) {
        $('#companySecuritySearch').select2({ theme: 'bootstrap4', width: '100%', placeholder: 'Escriba razon social o RUC' });
        $('#companySecuritySearch').on('select2:select', (event) => loadCompanySecurity(event.params.data.id));
        $('#companySecuritySelect').select2({
            theme: 'bootstrap4',
            dropdownParent: $('#companySecurityModal'),
            width: '100%',
            placeholder: 'Buscar documento'
        });
    }

    companySearchElement.addEventListener('change', (event) => {
        if (event.target.value) loadCompanySecurity(event.target.value);
    });
    document.getElementById('companySecuritySearchForm').addEventListener('submit', (event) => {
        event.preventDefault();
        companySecuritySearchTerm = document.getElementById('companySecuritySearchInput').value.trim();
        renderCompanySecurityRows();
    });
    document.getElementById('downloadCompanySecurityBtn')?.addEventListener('click', downloadCompanySecurityBundle);
    document.getElementById('downloadSelectedCompanySecurityBtn')?.addEventListener('click', downloadSelectedCompanySecurityBundle);
    document.getElementById('addCompanySecurityBtn')?.addEventListener('click', openAddCompanySecurity);
    document.getElementById('companySecurityForm')?.addEventListener('submit', saveCompanySecurity);
    document.getElementById('newCompanySecurityCatalogBtn')?.addEventListener('click', addCompanySecurityCatalog);
    document.getElementById('deleteCompanySecurityCatalogBtn')?.addEventListener('click', deleteCompanySecurityCatalog);
    document.getElementById('changeCompanySecurityPhotoBtn')?.addEventListener('click', () => {
        if (!currentCompanySecurityId) {
            Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            return;
        }
        document.getElementById('companySecurityPhotoInput')?.click();
    });
    document.getElementById('companySecurityPhotoInput')?.addEventListener('change', uploadCompanySecurityPhoto);
}

async function loadCompanySecurity(id) {
    currentCompanySecurityId = id;
    companySecuritySearchTerm = '';
    document.getElementById('companySecuritySearchInput').value = '';
    const response = await fetch(`${BASE_URL}/servicios/empresa/perfil_empresa.php?id=${id}`);
    const data = await response.json();
    if (!data.ok) return;
    const company = data.empresa;
    document.getElementById('companySecurityWorkspace').classList.remove('d-none');
    document.getElementById('companySecurityPhoto').src = company.foto_path ? `${BASE_URL}/${company.foto_path}` : `${BASE_URL}/recursos/imagen_referencial.php`;
    document.getElementById('companySecurityName').textContent = company.razon_social || '';
    document.getElementById('companySecurityRuc').textContent = company.ruc || '';
    document.getElementById('companySecurityAddress').textContent = company.direccion || '';
    loadCompanySecurityRows();
}

async function uploadCompanySecurityPhoto(event) {
    const input = event.currentTarget;
    const file = input.files?.[0];
    if (!file || !currentCompanySecurityId) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('empresa_id', currentCompanySecurityId);
    form.append('foto', file);
    const response = await fetch(`${BASE_URL}/servicios/empresa/subir_foto_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    input.value = '';
    if (!data.ok) {
        Swal.fire('Atención', data.message || 'No se pudo cambiar la foto.', 'warning');
        return;
    }
    document.getElementById('companySecurityPhoto').src = `${data.path}?v=${Date.now()}`;
    Swal.fire('Actualizado', 'Foto de empresa actualizada.', 'success');
}

async function loadCompanySecurityRows() {
    if (!currentCompanySecurityId) return;
    const response = await fetch(`${BASE_URL}/servicios/empresa/listar_seguridad_empresa.php?empresa_id=${currentCompanySecurityId}&t=${Date.now()}`);
    const data = await response.json();
    companySecurityRows = data.rows || [];
    renderCompanySecurityRows();
}

function renderCompanySecurityRows() {
    const tbody = document.querySelector('#companySecurityTable tbody');
    tbody.innerHTML = '';
    const search = companySecuritySearchTerm.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const rows = search ? companySecurityRows.filter(row => String(row.documento || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(search)) : companySecurityRows;
    document.getElementById('companySecuritySearchFeedback').textContent = search ? `${rows.length} documento${rows.length === 1 ? '' : 's'} encontrado${rows.length === 1 ? '' : 's'}` : '';
    if (!rows.length) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${search ? 'No se encontraron documentos con esa búsqueda.' : 'No hay documentos de seguridad registrados para esta empresa.'}</td></tr>`;
        return;
    }
    rows.forEach((row) => {
        const hasPdf = !!row.archivo_path;
        const downloadName = escapeHtml(row.archivo_nombre_original || `${row.documento}.pdf`);
        const downloadButton = hasPdf ? `<a class="btn btn-sm btn-outline-success" href="${BASE_URL}/${row.archivo_path}" download="${downloadName}" title="Descargar documento"><i class="fa-solid fa-download"></i></a>` : '';
        tbody.insertAdjacentHTML('beforeend', `
            <tr>
                <td class="text-center"><input class="form-check-input company-security-download-check" type="checkbox" value="${row.id}" ${hasPdf ? '' : 'disabled'}></td>
                <td>${escapeHtml(row.documento)}</td>
                <td>${row.fecha_registro}</td>
                <td>${row.fecha_inicio}</td>
                <td>${row.fecha_fin}</td>
                <td><span class="badge ${row.status.class}">${row.status.label}</span></td>
                <td>${escapeHtml(row.registered_by || '')}</td>
                <td class="text-nowrap">
                    <button class="btn btn-sm btn-outline-primary" type="button" onclick="openEditCompanySecurity(${row.id})"><i class="fa-solid fa-pen"></i></button>
                    <button class="btn btn-sm btn-outline-secondary" type="button" onclick="openViewCompanySecurity(${row.id})"><i class="fa-solid fa-eye"></i></button>
                    <button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteCompanySecurity(${row.id})"><i class="fa-solid fa-trash"></i></button>
                    ${downloadButton}
                </td>
            </tr>
        `);
    });
}

function openAddCompanySecurity() {
    if (!currentCompanySecurityId) {
        Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
        return;
    }
    const form = document.getElementById('companySecurityForm');
    form.reset();
    resetCompanySecurityFileInput();
    form.classList.remove('was-validated');
    setCompanySecurityReadonly(false);
    document.getElementById('companySecurityModalTitle').textContent = 'Agregar documentos';
    document.getElementById('companySecurityId').value = '';
    document.getElementById('companySecurityCompanyId').value = currentCompanySecurityId;
    document.getElementById('companySecurityRegistrationDate').value = localDateValue();
    if (window.jQuery && $.fn.select2) {
        $('#companySecuritySelect').val('').trigger('change');
    }
    renderCompanySecurityPdf(null);
    companySecurityModal.show();
}

async function openEditCompanySecurity(id) {
    await fillCompanySecurityModal(id);
    setCompanySecurityReadonly(false);
    document.getElementById('companySecurityModalTitle').textContent = 'Editar documentos';
    companySecurityModal.show();
}

async function openViewCompanySecurity(id) {
    await fillCompanySecurityModal(id);
    setCompanySecurityReadonly(true);
    document.getElementById('companySecurityModalTitle').textContent = 'Visualizar documentos';
    companySecurityModal.show();
}

async function fillCompanySecurityModal(id) {
    resetCompanySecurityFileInput();
    const response = await fetch(`${BASE_URL}/servicios/empresa/obtener_seguridad_empresa.php?id=${id}`);
    const data = await response.json();
    const row = data.row;
    document.getElementById('companySecurityId').value = row.id;
    document.getElementById('companySecurityCompanyId').value = row.empresa_id;
    document.getElementById('companySecuritySelect').value = row.documento_id;
    if (window.jQuery && $.fn.select2) {
        $('#companySecuritySelect').trigger('change');
    }
    document.getElementById('companySecurityRegistrationDate').value = row.fecha_registro;
    document.getElementById('companySecurityStartDate').value = row.fecha_inicio;
    document.getElementById('companySecurityEndDate').value = row.fecha_fin;
    document.getElementById('companySecurityObservations').value = row.observaciones || '';
    renderCompanySecurityPdf(row);
}

function resetCompanySecurityFileInput() {
    const input = document.getElementById('companySecurityPdfInput');
    if (!input) return;
    input.value = '';
    input.classList.remove('is-valid', 'is-invalid');
}

function renderCompanySecurityPdf(row) {
    const box = document.getElementById('companySecurityCurrentPdf');
    if (!box) return;
    if (!row || !row.archivo_path) {
        box.classList.add('d-none');
        box.innerHTML = '';
        return;
    }
    box.classList.remove('d-none');
    box.innerHTML = `${documentAttachmentHeader(row)}<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-outline-primary" target="_blank" href="${BASE_URL}/${row.archivo_path}"><i class="fa-solid fa-up-right-from-square me-1"></i>Abrir</a><button class="btn btn-sm btn-outline-danger" type="button" onclick="deleteCompanySecurityPdf(${row.id})"><i class="fa-solid fa-trash me-1"></i>Eliminar</button></div>`;
}

function setCompanySecurityReadonly(state) {
    document.querySelectorAll('#companySecurityForm input, #companySecurityForm textarea, #companySecurityForm select').forEach((el) => {
        if (el.name === 'csrf_token' || el.type === 'hidden') return;
        el.disabled = state;
    });
    document.querySelector('#companySecurityForm button[type="submit"]')?.classList.toggle('d-none', state);
    document.getElementById('companySecurityPdfInput')?.classList.toggle('d-none', state);
    document.getElementById('newCompanySecurityCatalogBtn')?.classList.toggle('d-none', state);
    document.getElementById('deleteCompanySecurityCatalogBtn')?.classList.toggle('d-none', state);
}

async function saveCompanySecurity(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (!form.checkValidity()) {
        form.classList.add('was-validated');
        return;
    }
    const submitButton = form.querySelector('button[type="submit"]');
    const progressBox = document.getElementById('companySecurityUploadProgress');
    const progressBar = progressBox?.querySelector('.progress-bar');
    const progressLabel = progressBox?.querySelector('small');
    function renderProgress(percent) {
        if (!progressBox || !progressBar || !progressLabel) return;
        progressBox.classList.remove('d-none');
        progressBar.style.width = `${percent}%`;
        progressLabel.textContent = percent < 100 ? `Subiendo archivo: ${percent}%` : 'Procesando archivo...';
    }
    submitButton.disabled = true;
    renderProgress(0);
    try {
        const data = await postFormWithProgress(`${BASE_URL}/servicios/empresa/guardar_seguridad_empresa.php`, new FormData(form), renderProgress);
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar.', 'warning');
            return;
        }
        companySecurityModal.hide();
        loadCompanySecurityRows();
    } catch (error) {
        Swal.fire('Atención', error.message || 'No se pudo guardar.', 'warning');
    } finally {
        submitButton.disabled = false;
        progressBox?.classList.add('d-none');
        if (progressBar) progressBar.style.width = '0%';
        if (progressLabel) progressLabel.textContent = 'Subiendo archivo: 0%';
    }
}

async function addCompanySecurityCatalog() {
    const focusTrap = companySecurityModal?._focustrap;
    focusTrap?.deactivate?.();

    let value = null;
    try {
        const result = await Swal.fire({
            title: 'Nuevo documento',
            input: 'text',
            inputPlaceholder: 'Nombre del documento',
            showCancelButton: true,
            confirmButtonText: 'Agregar',
            cancelButtonText: 'Cancelar',
            didOpen: () => Swal.getInput()?.focus()
        });
        value = result.value;
    } finally {
        setTimeout(() => focusTrap?.activate?.(), 0);
    }

    if (!value) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('nombre', value);
    const response = await fetch(`${BASE_URL}/servicios/empresa/guardar_catalogo_seguridad_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo agregar el documento.', 'warning');
    const select = document.getElementById('companySecuritySelect');
    const existing = Array.from(select.options).find((option) => option.value === String(data.id));
    if (existing) existing.textContent = data.text;
    else select.append(new Option(data.text, data.id, false, false));
    select.value = String(data.id);
    if (window.jQuery && $.fn.select2) {
        $('#companySecuritySelect').trigger('change');
    }
}

async function deleteCompanySecurityCatalog() {
    const select = document.getElementById('companySecuritySelect');
    const documentId = select?.value || '';
    const documentText = select?.selectedOptions?.[0]?.textContent?.trim() || '';
    if (!documentId) return Swal.fire('Atención', 'Seleccione un documento para eliminar.', 'warning');
    const result = await Swal.fire({ title: '¿Eliminar documento?', text: `Se quitará "${documentText}" del catálogo si no tiene registros asociados.`, icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, eliminar', cancelButtonText: 'Cancelar' });
    if (!result.isConfirmed) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', documentId);
    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_catalogo_seguridad_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo eliminar el documento.', 'warning');
    Array.from(select.options).find((option) => option.value === String(documentId))?.remove();
    select.value = '';
    if (window.jQuery && $.fn.select2) {
        $('#companySecuritySelect').trigger('change');
    }
    Swal.fire('Eliminado', data.message || 'Documento eliminado.', 'success');
}

async function deleteCompanySecurity(id) {
    const ok = await confirmAction('¿Eliminar documento?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_seguridad_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) loadCompanySecurityRows();
}

async function deleteCompanySecurityPdf(id) {
    const ok = await confirmAction('¿Eliminar PDF?');
    if (!ok) return;
    const form = new FormData();
    form.append('csrf_token', csrf);
    form.append('id', id);
    const response = await fetch(`${BASE_URL}/servicios/empresa/eliminar_pdf_seguridad_empresa.php`, { method: 'POST', body: form });
    const data = await response.json();
    if (data.ok) {
        renderCompanySecurityPdf(null);
        loadCompanySecurityRows();
    }
}

async function downloadSelectedCompanySecurityBundle() {
    if (!currentCompanySecurityId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
    const selectedIds = Array.from(document.querySelectorAll('.company-security-download-check:checked')).map((check) => check.value);
    if (!selectedIds.length) return Swal.fire('Atención', 'Seleccione al menos un documento para descargar.', 'warning');
    await downloadCompanySecurityZip(selectedIds);
}

async function downloadCompanySecurityBundle() {
    if (!currentCompanySecurityId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
    await downloadCompanySecurityZip();
}

async function downloadCompanySecurityZip(selectedIds = []) {
    const params = new URLSearchParams({ empresa_id: currentCompanySecurityId });
    if (selectedIds.length) params.set('ids', selectedIds.join(','));
    const response = await fetch(`${BASE_URL}/servicios/empresa/descargar_seguridad_empresa.php?${params.toString()}`);
    if (!response.ok) {
        const data = await response.json().catch(() => ({ message: 'No se pudo generar la descarga.' }));
        return Swal.fire('Atención', data.message || 'No se pudo generar la descarga.', 'warning');
    }
    const blob = await response.blob();
    const disposition = response.headers.get('Content-Disposition') || '';
    const match = disposition.match(/filename="([^"]+)"/);
    const fileName = match ? match[1] : 'seguridad_empresa.zip';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = fileName;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
    if (selectedIds.length) {
        document.querySelectorAll('.company-security-download-check:checked').forEach((check) => { check.checked = false; });
    }
}

function initEmpresaGenericModules() {
    document.querySelectorAll('.company-generic-module').forEach((root) => {
        const module = root.dataset.companyModule;
        const moduleTitle = root.dataset.moduleTitle || 'Documentos';
        const search = root.querySelector('.js-company-generic-search');
        const workspace = root.querySelector('.js-company-generic-workspace');
        const photo = root.querySelector('.js-company-generic-photo');
        const modalElement = root.querySelector('.js-company-generic-modal');
        const modal = modalElement ? new bootstrap.Modal(modalElement) : null;
        const form = root.querySelector('.js-company-generic-form');
        const select = root.querySelector('.js-company-generic-select');
        const pdfInput = root.querySelector('.js-company-generic-pdf-input');
        const documentSearchForm = root.querySelector('.js-company-generic-document-search');
        const documentSearchInput = root.querySelector('.js-company-generic-document-search-input');
        let currentCompanyId = null;
        let documentRows = [];
        let documentSearchTerm = '';

        if (!module || !search || !modal || !form || !select) return;

        if (window.jQuery && $.fn.select2) {
            $(search).select2({ theme: 'bootstrap4', width: '100%', placeholder: 'Escriba razon social o RUC' });
            $(search).on('select2:select', (event) => loadCompany(event.params.data.id));
            $(select).select2({ theme: 'bootstrap4', dropdownParent: $(modalElement), width: '100%', placeholder: 'Buscar documento' });
        }

        search.addEventListener('change', (event) => {
            if (event.target.value) loadCompany(event.target.value);
        });
        documentSearchForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            documentSearchTerm = documentSearchInput.value.trim();
            renderRows();
        });

        root.querySelector('.js-company-generic-photo-btn')?.addEventListener('click', () => {
            if (!currentCompanyId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            root.querySelector('.js-company-generic-photo-input')?.click();
        });
        root.querySelector('.js-company-generic-photo-input')?.addEventListener('change', uploadPhoto);
        root.querySelector('.js-company-generic-add')?.addEventListener('click', openAdd);
        root.querySelector('.js-company-generic-download-all')?.addEventListener('click', () => downloadZip());
        root.querySelector('.js-company-generic-download-selected')?.addEventListener('click', downloadSelected);
        root.querySelector('.js-company-generic-new-catalog')?.addEventListener('click', addCatalog);
        root.querySelector('.js-company-generic-delete-catalog')?.addEventListener('click', deleteCatalog);
        form.addEventListener('submit', saveDocument);

        async function loadCompany(id) {
            currentCompanyId = id;
            documentSearchTerm = '';
            if (documentSearchInput) documentSearchInput.value = '';
            const response = await fetch(`${BASE_URL}/servicios/empresa/perfil_empresa.php?id=${id}`);
            const data = await response.json();
            if (!data.ok) return;
            const company = data.empresa;
            workspace?.classList.remove('d-none');
            if (photo) photo.src = company.foto_path ? `${BASE_URL}/${company.foto_path}` : `${BASE_URL}/recursos/imagen_referencial.php`;
            root.querySelector('.js-company-generic-name').textContent = company.razon_social || '';
            root.querySelector('.js-company-generic-ruc').textContent = company.ruc || '';
            root.querySelector('.js-company-generic-address').textContent = company.direccion || '';
            loadRows();
        }

        async function uploadPhoto(event) {
            const input = event.currentTarget;
            const file = input.files?.[0];
            if (!file || !currentCompanyId) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('empresa_id', currentCompanyId);
            body.append('foto', file);
            const response = await fetch(`${BASE_URL}/servicios/empresa/subir_foto_empresa.php`, { method: 'POST', body });
            const data = await response.json();
            input.value = '';
            if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo cambiar la foto.', 'warning');
            if (photo) photo.src = `${data.path}?v=${Date.now()}`;
            Swal.fire('Actualizado', 'Foto de empresa actualizada.', 'success');
        }

        async function loadRows() {
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=list&module=${module}&empresa_id=${currentCompanyId}&t=${Date.now()}`);
            const data = await response.json();
            documentRows = data.rows || [];
            renderRows();
        }

        function renderRows() {
            const tbody = root.querySelector('.js-company-generic-tbody');
            tbody.innerHTML = '';
            const searchTerm = documentSearchTerm.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
            const rows = searchTerm ? documentRows.filter(row => String(row.documento || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().includes(searchTerm)) : documentRows;
            const feedback = root.querySelector('.js-company-generic-document-search-feedback');
            if (feedback) feedback.textContent = searchTerm ? `${rows.length} documento${rows.length === 1 ? '' : 's'} encontrado${rows.length === 1 ? '' : 's'}` : '';
            if (!rows.length) {
                tbody.innerHTML = `<tr><td colspan="8" class="text-center text-muted py-4">${searchTerm ? 'No se encontraron documentos con esa búsqueda.' : 'No hay documentos registrados para esta empresa.'}</td></tr>`;
                return;
            }
            rows.forEach((row) => {
                const hasPdf = !!row.archivo_path;
                const downloadName = escapeHtml(row.archivo_nombre_original || `${row.documento}.pdf`);
                const downloadButton = hasPdf ? `<a class="btn btn-sm btn-outline-success" href="${BASE_URL}/${row.archivo_path}" download="${downloadName}" title="Descargar documento"><i class="fa-solid fa-download"></i></a>` : '';
                tbody.insertAdjacentHTML('beforeend', `
                    <tr>
                        <td class="text-center"><input class="form-check-input js-company-generic-check" type="checkbox" value="${row.id}" ${hasPdf ? '' : 'disabled'}></td>
                        <td>${escapeHtml(row.documento)}</td>
                        <td>${row.fecha_registro}</td>
                        <td>${row.fecha_inicio}</td>
                        <td>${row.fecha_fin}</td>
                        <td><span class="badge ${row.status.class}">${row.status.label}</span></td>
                        <td>${escapeHtml(row.registered_by || '')}</td>
                        <td class="text-nowrap">
                            <button class="btn btn-sm btn-outline-primary js-generic-edit" type="button" data-id="${row.id}"><i class="fa-solid fa-pen"></i></button>
                            <button class="btn btn-sm btn-outline-secondary js-generic-view" type="button" data-id="${row.id}"><i class="fa-solid fa-eye"></i></button>
                            <button class="btn btn-sm btn-outline-danger js-generic-delete" type="button" data-id="${row.id}"><i class="fa-solid fa-trash"></i></button>
                            ${downloadButton}
                        </td>
                    </tr>`);
            });
            tbody.querySelectorAll('.js-generic-edit').forEach((button) => button.addEventListener('click', () => openEdit(button.dataset.id)));
            tbody.querySelectorAll('.js-generic-view').forEach((button) => button.addEventListener('click', () => openView(button.dataset.id)));
            tbody.querySelectorAll('.js-generic-delete').forEach((button) => button.addEventListener('click', () => deleteDocument(button.dataset.id)));
        }

        function openAdd() {
            resetGenericFileInput();
            if (!currentCompanyId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            form.reset();
            form.classList.remove('was-validated');
            setReadonly(false);
            root.querySelector('.js-company-generic-modal-title').textContent = 'Agregar documentos';
            root.querySelector('.js-company-generic-id').value = '';
            root.querySelector('.js-company-generic-company-id').value = currentCompanyId;
            root.querySelector('.js-company-generic-registration').value = localDateValue();
            $(select).val('').trigger('change');
            renderPdf(null);
            modal.show();
        }

        async function openEdit(id) {
            await fillModal(id);
            setReadonly(false);
            root.querySelector('.js-company-generic-modal-title').textContent = 'Editar documentos';
            modal.show();
        }

        async function openView(id) {
            await fillModal(id);
            setReadonly(true);
            root.querySelector('.js-company-generic-modal-title').textContent = 'Visualizar documentos';
            modal.show();
        }

        async function fillModal(id) {
            resetGenericFileInput();
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=get&module=${module}&id=${id}`);
            const data = await response.json();
            const row = data.row;
            root.querySelector('.js-company-generic-id').value = row.id;
            root.querySelector('.js-company-generic-company-id').value = row.empresa_id;
            select.value = row.documento_id;
            $(select).trigger('change');
            root.querySelector('.js-company-generic-registration').value = row.fecha_registro;
            root.querySelector('.js-company-generic-start').value = row.fecha_inicio;
            root.querySelector('.js-company-generic-end').value = row.fecha_fin;
            root.querySelector('.js-company-generic-observations').value = row.observaciones || '';
            renderPdf(row);
        }

        function resetGenericFileInput() {
            if (!pdfInput) return;
            pdfInput.value = '';
            pdfInput.classList.remove('is-valid', 'is-invalid');
        }

        function renderPdf(row) {
            const box = root.querySelector('.js-company-generic-current-pdf');
            if (!box) return;
            if (!row || !row.archivo_path) {
                box.classList.add('d-none');
                box.innerHTML = '';
                return;
            }
            box.classList.remove('d-none');
            box.innerHTML = `${documentAttachmentHeader(row)}<div class="d-flex gap-2 mt-2"><a class="btn btn-sm btn-outline-primary" target="_blank" href="${BASE_URL}/${row.archivo_path}"><i class="fa-solid fa-up-right-from-square me-1"></i>Abrir</a><button class="btn btn-sm btn-outline-danger js-delete-current-pdf" type="button"><i class="fa-solid fa-trash me-1"></i>Eliminar</button></div>`;
            box.querySelector('.js-delete-current-pdf')?.addEventListener('click', () => deletePdf(row.id));
        }

        function setReadonly(state) {
            form.querySelectorAll('input, textarea, select').forEach((el) => {
                if (el.name === 'csrf_token' || el.type === 'hidden') return;
                el.disabled = state;
            });
            form.querySelector('button[type="submit"]')?.classList.toggle('d-none', state);
            root.querySelector('.js-company-generic-pdf-input')?.classList.toggle('d-none', state);
            root.querySelector('.js-company-generic-new-catalog')?.classList.toggle('d-none', state);
            root.querySelector('.js-company-generic-delete-catalog')?.classList.toggle('d-none', state);
        }

        async function saveDocument(event) {
            event.preventDefault();
            if (!form.checkValidity()) {
                form.classList.add('was-validated');
                return;
            }
            const submitButton = form.querySelector('button[type="submit"]');
            const progressBox = root.querySelector('.js-company-generic-progress');
            const progressBar = progressBox?.querySelector('.progress-bar');
            const progressLabel = progressBox?.querySelector('small');
            const renderProgress = (percent) => {
                if (!progressBox || !progressBar || !progressLabel) return;
                progressBox.classList.remove('d-none');
                progressBar.style.width = `${percent}%`;
                progressLabel.textContent = percent < 100 ? `Subiendo archivo: ${percent}%` : 'Procesando archivo...';
            };
            submitButton.disabled = true;
            renderProgress(0);
            try {
                const data = await postFormWithProgress(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=save`, new FormData(form), renderProgress);
                if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo guardar.', 'warning');
                modal.hide();
                loadRows();
            } catch (error) {
                Swal.fire('Atención', error.message || 'No se pudo guardar.', 'warning');
            } finally {
                submitButton.disabled = false;
                progressBox?.classList.add('d-none');
                if (progressBar) progressBar.style.width = '0%';
                if (progressLabel) progressLabel.textContent = 'Subiendo archivo: 0%';
            }
        }

        async function deleteDocument(id) {
            const ok = await confirmAction('¿Eliminar documento?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('module', module);
            body.append('id', id);
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=delete`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) loadRows();
        }

        async function deletePdf(id) {
            const ok = await confirmAction('¿Eliminar PDF?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('module', module);
            body.append('id', id);
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=delete_pdf`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                renderPdf(null);
                loadRows();
            }
        }

        async function addCatalog() {
            const focusTrap = modal?._focustrap;
            focusTrap?.deactivate?.();

            let value = null;
            try {
                const result = await Swal.fire({
                    title: 'Nuevo documento',
                    input: 'text',
                    inputPlaceholder: 'Nombre del documento',
                    showCancelButton: true,
                    confirmButtonText: 'Agregar',
                    cancelButtonText: 'Cancelar',
                    didOpen: () => Swal.getInput()?.focus()
                });
                value = result.value;
            } finally {
                setTimeout(() => focusTrap?.activate?.(), 0);
            }

            if (!value) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('module', module);
            body.append('nombre', value);
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=catalog_save`, { method: 'POST', body });
            const data = await response.json();
            if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo agregar el documento.', 'warning');
            const existing = Array.from(select.options).find((option) => option.value === String(data.id));
            if (existing) existing.textContent = data.text;
            else select.append(new Option(data.text, data.id, false, false));
            $(select).val(String(data.id)).trigger('change');
        }

        async function deleteCatalog() {
            const documentId = select.value || '';
            const documentText = select.selectedOptions?.[0]?.textContent?.trim() || '';
            if (!documentId) return Swal.fire('Atención', 'Seleccione un documento para eliminar.', 'warning');
            const result = await Swal.fire({ title: '¿Eliminar documento?', text: `Se quitará "${documentText}" del catálogo si no tiene registros asociados.`, icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, eliminar', cancelButtonText: 'Cancelar' });
            if (!result.isConfirmed) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('module', module);
            body.append('id', documentId);
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?action=catalog_delete`, { method: 'POST', body });
            const data = await response.json();
            if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo eliminar el documento.', 'warning');
            Array.from(select.options).find((option) => option.value === String(documentId))?.remove();
            $(select).val('').trigger('change');
            Swal.fire('Eliminado', data.message || 'Documento eliminado.', 'success');
        }

        async function downloadSelected() {
            if (!currentCompanyId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            const selectedIds = Array.from(root.querySelectorAll('.js-company-generic-check:checked')).map((check) => check.value);
            if (!selectedIds.length) return Swal.fire('Atención', 'Seleccione al menos un documento para descargar.', 'warning');
            await downloadZip(selectedIds);
        }

        async function downloadZip(selectedIds = []) {
            if (!currentCompanyId) return Swal.fire('Atención', 'Seleccione una empresa.', 'warning');
            const params = new URLSearchParams({ action: 'download', module, empresa_id: currentCompanyId });
            if (selectedIds.length) params.set('ids', selectedIds.join(','));
            const response = await fetch(`${BASE_URL}/servicios/empresa/documentos_genericos_empresa.php?${params.toString()}`);
            if (!response.ok) {
                const data = await response.json().catch(() => ({ message: 'No se pudo generar la descarga.' }));
                return Swal.fire('Atención', data.message || 'No se pudo generar la descarga.', 'warning');
            }
            const blob = await response.blob();
            const disposition = response.headers.get('Content-Disposition') || '';
            const match = disposition.match(/filename="([^"]+)"/);
            const fileName = match ? match[1] : `${moduleTitle}_empresa.zip`;
            const objectUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = objectUrl;
            link.download = fileName;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(objectUrl);
            if (selectedIds.length) {
                root.querySelectorAll('.js-company-generic-check:checked').forEach((check) => { check.checked = false; });
            }
        }
    });
}
function initDashboardEjecutivo() {
    const table = document.getElementById('dashboardPersonalTable');
    if (!table) return;

    const tbody = table.querySelector('tbody');
    const pagination = document.getElementById('dashboardPagination');
    const paginationInfo = document.getElementById('dashboardPaginationInfo');

    const filters = {
        company: document.getElementById('dashboardEmpresaFilter'),
        name: document.getElementById('dashboardNombreFilter'),
        position: document.getElementById('dashboardPuestoFilter'),
        requirement: document.getElementById('dashboardRequisitoFilter'),
        state: document.getElementById('dashboardEstadoFilter'),
        observationState: document.getElementById('dashboardObservationStateFilter'),
    };

    let currentPage = 1;
    const limit = 10;

    const fetchTableData = async (page = 1) => {
        currentPage = page;
        if (tbody) {
            tbody.innerHTML = '<tr><td colspan="7" class="text-muted text-center py-4"><i class="fa-solid fa-spinner fa-spin me-2"></i>Cargando registros...</td></tr>';
        }

        const params = new URLSearchParams({
            page: String(currentPage),
            limit: String(limit),
            company: filters.company?.value === '__all__' ? '' : (filters.company?.value || ''),
            name: filters.name?.value || '',
            position: filters.position?.value || '',
            requirement: filters.requirement?.value || '',
            state: filters.state?.value || '',
            observation_state: filters.observationState?.value || '',
        });

        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/get_dashboard_table.php?${params.toString()}`);
            const data = await response.json();
            if (!data.ok) {
                if (tbody) tbody.innerHTML = `<tr><td colspan="7" class="text-danger text-center py-4">${escapeHtml(data.message || 'Error al cargar los datos')}</td></tr>`;
                return;
            }

            if (tbody) tbody.innerHTML = data.html;

            // Render pagination info
            if (paginationInfo) {
                paginationInfo.textContent = `Mostrando ${data.start_record} a ${data.end_record} de ${data.total_records} registros`;
            }

            // Render pagination buttons
            renderPagination(data.total_pages, data.current_page);

        } catch (error) {
            if (tbody) tbody.innerHTML = '<tr><td colspan="7" class="text-danger text-center py-4">No se pudo conectar con el servidor.</td></tr>';
        }
    };

    const renderPagination = (totalPages, currentPage) => {
        if (!pagination) return;
        pagination.innerHTML = '';

        if (totalPages <= 1) return;

        const maxVisiblePages = 5;
        let startPage = Math.max(1, currentPage - Math.floor(maxVisiblePages / 2));
        let endPage = Math.min(totalPages, startPage + maxVisiblePages - 1);

        if (endPage - startPage + 1 < maxVisiblePages) {
            startPage = Math.max(1, endPage - maxVisiblePages + 1);
        }

        // Prev page button
        const prevLi = document.createElement('li');
        prevLi.className = `page-item ${currentPage === 1 ? 'disabled' : ''}`;
        prevLi.innerHTML = `<button class="page-link" type="button" aria-label="Anterior"><span aria-hidden="true">&laquo;</span></button>`;
        if (currentPage > 1) {
            prevLi.querySelector('button').addEventListener('click', () => fetchTableData(currentPage - 1));
        }
        pagination.appendChild(prevLi);

        // Page number buttons
        for (let i = startPage; i <= endPage; i++) {
            const li = document.createElement('li');
            li.className = `page-item ${i === currentPage ? 'active' : ''}`;
            li.innerHTML = `<button class="page-link" type="button">${i}</button>`;
            li.querySelector('button').addEventListener('click', () => fetchTableData(i));
            pagination.appendChild(li);
        }

        // Next page button
        const nextLi = document.createElement('li');
        nextLi.className = `page-item ${currentPage === totalPages ? 'disabled' : ''}`;
        nextLi.innerHTML = `<button class="page-link" type="button" aria-label="Siguiente"><span aria-hidden="true">&raquo;</span></button>`;
        if (currentPage < totalPages) {
            nextLi.querySelector('button').addEventListener('click', () => fetchTableData(currentPage + 1));
        }
        pagination.appendChild(nextLi);
    };

    let debounceTimeout = null;
    const triggerSearch = () => {
        clearTimeout(debounceTimeout);
        debounceTimeout = setTimeout(() => fetchTableData(1), 300);
    };

    Object.values(filters).forEach((field) => {
        if (field?.tagName === 'INPUT') {
            field.addEventListener('input', triggerSearch);
        } else {
            field?.addEventListener('change', () => fetchTableData(1));
        }
    });

    if (window.jQuery) {
        [filters.company, filters.position, filters.requirement].forEach((field) => {
            if (!field) return;
            jQuery(field)
                .off('.dashboardPersonalFilters')
                .on('select2:select.dashboardPersonalFilters select2:clear.dashboardPersonalFilters change.dashboardPersonalFilters', () => fetchTableData(1));
        });
    }

    fetchTableData(1);

    if (!window.Chart || !window.dashboardEjecutivoData) return;

    // Configuración global de fuentes y colores de Chart.js para look serio corporativo
    Chart.defaults.font.family = "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
    Chart.defaults.color = '#334155';
    Chart.defaults.font.weight = '500';

    const allDashboardData = window.dashboardEjecutivoData;
    const initialCompany = filters.company?.value === '__all__' ? '' : (filters.company?.value || '');
    let data = initialCompany ? (allDashboardData.byCompany?.[initialCompany] || allDashboardData) : allDashboardData;
    const colors = {
        green: '#198754',      // Verde original
        yellow: '#ffc107',     // Amarillo original
        red: '#dc3545',        // Rojo original
        blue: '#2563eb',       // Azul corporativo principal
        blueHover: '#1d4ed8',  // Hover de azul
        blueLight: '#3b82f6',  // Azul claro corporativo para puestos principales
        gridLine: 'rgba(148, 163, 184, 0.12)' // Rejilla muy sutil
    };

    // Colores corporativos únicos por cada empresa (serio y premium)
    const companyColors = [
        '#2563eb', // Azul
        '#7c3aed', // Púrpura
        '#0ea5e9', // Celeste
        '#10b981', // Verde esmeralda
        '#f59e0b', // Ámbar/Naranja
        '#6366f1'  // Índigo
    ];

    // Colores corporativos únicos por cada puesto principal (serio y premium)
    const positionColors = [
        '#3b82f6', // Celeste
        '#6366f1', // Índigo
        '#0d9488', // Verde azulado / Teal
        '#7c3aed', // Violeta
        '#0ea5e9', // Azul brillante
        '#10b981', // Verde
        '#f59e0b', // Naranja/Ámbar
        '#ef4444'  // Rojo
    ];

    const statusCanvas = document.getElementById('statusChart');
    if (statusCanvas) {
        new Chart(statusCanvas, {
            type: 'doughnut',
            data: {
                labels: data.status.labels,
                datasets: [{
                    data: data.status.values,
                    backgroundColor: [colors.green, colors.yellow, colors.red],
                    borderColor: '#ffffff',
                    borderWidth: 2,
                }]
            },
            plugins: [{
                id: 'centerText',
                beforeDraw(chart) {
                    const { ctx } = chart;
                    ctx.save();
                    
                    const dataset = chart.data.datasets[0];
                    const values = dataset.data;
                    const total = values.reduce((sum, val) => sum + Number(val || 0), 0);
                    const greenValue = Number(values[0] || 0);
                    const greenPercent = total ? Math.round((greenValue / total) * 100) : 0;
                    
                    const meta = chart.getDatasetMeta(0);
                    const chartArea = chart.chartArea;
                    const centerX = meta.data[0] ? meta.data[0].x : (chartArea ? (chartArea.left + chartArea.right) / 2 : chart.width / 2);
                    const centerY = meta.data[0] ? meta.data[0].y : (chartArea ? (chartArea.top + chartArea.bottom) / 2 : chart.height / 2);
                    
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'middle';
                    
                    // Draw "%" (bold, 34px, Inter)
                    ctx.font = 'bold 34px Inter, sans-serif';
                    ctx.fillStyle = '#0f172a';
                    ctx.fillText(`${greenPercent}%`, centerX, centerY - 10);
                    
                    // Draw "Documentos" (bold, 11px, Inter)
                    ctx.font = 'bold 11px Inter, sans-serif';
                    ctx.fillStyle = '#475569';
                    ctx.fillText('Documentos', centerX, centerY + 16);
                    
                    // Draw "aptos"
                    ctx.fillText('aptos', centerX, centerY + 28);
                    
                    ctx.restore();
                }
            }],
            options: {
                cutout: '72%',
                rotation: 0,
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 10,
                            boxHeight: 10,
                            usePointStyle: true,
                            pointStyle: 'rect',
                            padding: 16,
                            color: '#1e293b',
                            font: { size: 11, weight: '700' },
                            generateLabels(chart) {
                                const values = chart.data.datasets[0].data;
                                const total = values.reduce((sum, value) => sum + Number(value || 0), 0);
                                return chart.data.labels.map((label, index) => {
                                    const value = Number(values[index] || 0);
                                    const percent = total ? Math.round((value / total) * 100) : 0;
                                    const meta = chart.getDatasetMeta(0);
                                    const style = meta.controller.getStyle(index);
                                    return {
                                        text: `${label}: ${percent}%`,
                                        fillStyle: style.backgroundColor,
                                        strokeStyle: style.backgroundColor,
                                        lineWidth: 0,
                                        hidden: !chart.getDataVisibility(index),
                                        index,
                                        fontColor: '#1e293b',
                                        pointStyle: 'rect'
                                    };
                                });
                            }
                        }
                    },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        titleColor: '#ffffff',
                        bodyColor: '#ffffff',
                        bodyFont: { weight: '600' },
                        padding: 10,
                        cornerRadius: 6,
                        callbacks: {
                            label(context) {
                                const values = context.dataset.data;
                                const total = values.reduce((sum, value) => sum + Number(value || 0), 0);
                                const value = Number(context.raw || 0);
                                const percent = total ? Math.round((value / total) * 100) : 0;
                                return ` ${context.label}: ${percent}% (${value})`;
                            }
                        }
                    }
                },
                responsive: true,
                maintainAspectRatio: false
            }
        });
    }

    const companyCanvas = document.getElementById('companyChart');
    if (companyCanvas) {
        new Chart(companyCanvas, {
            type: 'bar',
            data: {
                labels: data.companies.labels,
                datasets: [{
                    label: 'Personal',
                    data: data.companies.values,
                    backgroundColor: companyColors,
                    hoverBackgroundColor: companyColors,
                    borderRadius: 6,
                    barPercentage: 0.55,
                    maxBarThickness: 50
                }]
            },
            plugins: [{
                id: 'companyBarLabels',
                afterDatasetsDraw(chart) {
                    const { ctx, data } = chart;
                    ctx.save();
                    ctx.font = 'bold 12px Inter, sans-serif';
                    ctx.fillStyle = '#0f172a';
                    ctx.textAlign = 'center';
                    ctx.textBaseline = 'bottom';
                    
                    chart.getDatasetMeta(0).data.forEach((bar, index) => {
                        const value = data.datasets[0].data[index];
                        if (value > 0) {
                            ctx.fillText(value, bar.x, bar.y - 6);
                        }
                    });
                    ctx.restore();
                }
            }],
            options: {
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        titleColor: '#ffffff',
                        bodyColor: '#ffffff',
                        padding: 10,
                        cornerRadius: 6
                    }
                },
                scales: { 
                    y: { 
                        beginAtZero: true,
                        suggestedMax: Math.max(...data.companies.values) + 2,
                        ticks: { 
                            precision: 0,
                            stepSize: 2,
                            color: '#000000', 
                            font: { size: 11, weight: '600' } 
                        },
                        grid: { color: colors.gridLine, drawBorder: false }
                    },
                    x: {
                        ticks: { color: '#000000', font: { size: 10, weight: '600' } },
                        grid: { display: false }
                    }
                },
                responsive: true,
                maintainAspectRatio: false
            }
        });
    }

    const positionCanvas = document.getElementById('positionChart');
    if (positionCanvas) {
        const positionWrapper = positionCanvas.closest('.dashboard-chart-wrapper');
        const positionPanel = positionCanvas.closest('.dashboard-chart-panel');
        const dynamicHeight = Math.max(220, (data.positions.labels.length || 1) * 34);
        if (positionWrapper) positionWrapper.style.setProperty('height', `${dynamicHeight}px`, 'important');
        if (positionPanel) positionPanel.style.setProperty('height', 'auto', 'important');

        const mappedPositionColors = data.positions.labels.map((_, i) => {
            const colorsList = [
                '#2563eb', // Azul
                '#7c3aed', // Púrpura
                '#10b981', // Verde
                '#3b82f6', // Índigo/Azul claro
                '#0ea5e9', // Celeste
                '#f59e0b', // Ámbar
                '#ef4444'  // Rojo
            ];
            return colorsList[i % colorsList.length];
        });

        new Chart(positionCanvas, {
            type: 'bar',
            data: {
                labels: data.positions.labels.map(label => {
                    if (label.includes(' de ')) {
                        const parts = label.split(' de ');
                        return [parts[0] + ' de', parts.slice(1).join(' de ')];
                    }
                    return label;
                }),
                datasets: [{
                    label: 'Personal',
                    data: data.positions.values,
                    backgroundColor: mappedPositionColors,
                    hoverBackgroundColor: mappedPositionColors,
                    borderRadius: 6,
                    barPercentage: 0.55,
                    maxBarThickness: 24
                }]
            },
            plugins: [{
                id: 'positionBarLabels',
                afterDatasetsDraw(chart) {
                    const { ctx, data } = chart;
                    ctx.save();
                    ctx.font = 'bold 12px Inter, sans-serif';
                    ctx.fillStyle = '#0f172a';
                    ctx.textAlign = 'left';
                    ctx.textBaseline = 'middle';
                    
                    chart.getDatasetMeta(0).data.forEach((bar, index) => {
                        const value = data.datasets[0].data[index];
                        if (value > 0) {
                            ctx.fillText(value, bar.x + 8, bar.y);
                        }
                    });
                    ctx.restore();
                }
            }],
            options: {
                indexAxis: 'y',
                plugins: { 
                    legend: { display: false },
                    tooltip: {
                        backgroundColor: '#0f172a',
                        titleColor: '#ffffff',
                        bodyColor: '#ffffff',
                        padding: 10,
                        cornerRadius: 6,
                        callbacks: {
                            title(items) {
                                const index = items?.[0]?.dataIndex ?? 0;
                                return data.positions.labels[index] || '';
                            },
                            label(item) {
                                return `Personal: ${item.parsed.x}`;
                            }
                        }
                    }
                },
                scales: { 
                    x: { 
                        beginAtZero: true, 
                        suggestedMax: Math.max(...data.positions.values) + 1,
                        ticks: { 
                            precision: 0,
                            stepSize: 2,
                            color: '#000000', 
                            font: { size: 11, weight: '600' } 
                        },
                        grid: { color: colors.gridLine, drawBorder: false }
                    },
                    y: {
                        ticks: { color: '#000000', font: { size: 10, weight: '600' } },
                        grid: { display: false }
                    }
                },
                responsive: true,
                maintainAspectRatio: false
            }
        });
    }

    const updateVisualsForCompany = () => {
        const company = filters.company?.value === '__all__' ? '' : (filters.company?.value || '');
        data = company ? (allDashboardData.byCompany?.[company] || {
            status: { labels: allDashboardData.status.labels, values: [0, 0, 0], total: 0 },
            companies: { labels: [company], values: [0] },
            positions: { labels: [], values: [] }
        }) : allDashboardData;

        ['dashboardCountGreen', 'dashboardCountYellow', 'dashboardCountRed'].forEach((id, index) => {
            const element = document.getElementById(id);
            if (element) element.textContent = String(data.status.values[index] || 0);
        });

        const statusChart = statusCanvas ? Chart.getChart(statusCanvas) : null;
        if (statusChart) {
            statusChart.data.datasets[0].data = [...data.status.values];
            statusChart.update();
        }

        const companyChart = companyCanvas ? Chart.getChart(companyCanvas) : null;
        if (companyChart) {
            companyChart.data.labels = [...data.companies.labels];
            companyChart.data.datasets[0].data = [...data.companies.values];
            companyChart.data.datasets[0].backgroundColor = data.companies.labels.map((_, index) => companyColors[index % companyColors.length]);
            companyChart.options.scales.y.suggestedMax = Math.max(0, ...data.companies.values) + 2;
            companyChart.update();
        }

        const positionChart = positionCanvas ? Chart.getChart(positionCanvas) : null;
        if (positionChart) {
            positionChart.data.labels = data.positions.labels.map(label => label.includes(' de ') ? [label.split(' de ')[0] + ' de', label.split(' de ').slice(1).join(' de ')] : label);
            positionChart.data.datasets[0].data = [...data.positions.values];
            positionChart.data.datasets[0].backgroundColor = data.positions.labels.map((_, index) => positionColors[index % positionColors.length]);
            positionChart.options.scales.x.suggestedMax = Math.max(0, ...data.positions.values) + 1;
            const wrapper = positionCanvas.closest('.dashboard-chart-wrapper');
            if (wrapper) wrapper.style.setProperty('height', `${Math.max(220, (data.positions.labels.length || 1) * 34)}px`, 'important');
            positionChart.resize();
            positionChart.update();
        }
    };
    filters.company?.addEventListener('change', updateVisualsForCompany);
    if (window.jQuery && filters.company) {
        jQuery(filters.company).on('select2:select.dashboardVisuals select2:clear.dashboardVisuals', updateVisualsForCompany);
    }
    updateVisualsForCompany();
}
function initUsuariosModule() {
    const table = document.getElementById('usuariosTable');
    if (!table) return;

    const form = document.getElementById('usuarioForm');
    const modal = new bootstrap.Modal(document.getElementById('usuarioModal'));
    const password = document.getElementById('usuarioPassword');
    const passwordHelp = document.getElementById('usuarioPasswordHelp');
    const roleSelect = document.getElementById('usuarioRole');
    const workerGroup = document.getElementById('usuarioWorkerGroup');
    const workerSelect = document.getElementById('usuarioWorkerId');
    const nameInput = document.getElementById('usuarioName');
    const emailInput = document.getElementById('usuarioEmail');

    function fillUserFromSelectedWorker(force = false) {
        if (!workerSelect || roleSelect?.value !== 'Personal') return;
        const option = workerSelect.selectedOptions?.[0];
        if (!option || !option.value) return;
        if (nameInput && (force || !nameInput.value.trim())) nameInput.value = option.dataset.name || '';
        if (emailInput && (force || !emailInput.value.trim())) emailInput.value = option.dataset.email || '';
    }

    function toggleUserWorkerField() {
        const isPersonal = roleSelect?.value === 'Personal';
        workerGroup?.classList.remove('d-none');
        if (workerSelect) {
            workerSelect.required = isPersonal;

            if (isPersonal) fillUserFromSelectedWorker();
        }
    }

    document.getElementById('nuevoUsuarioBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('usuarioId').value = '';
        document.getElementById('usuarioModalTitle').textContent = 'Nuevo usuario';
        password.required = true;
        toggleUserWorkerField();
        passwordHelp.textContent = 'Mínimo 8 caracteres.';
        modal.show();
    });

    document.querySelectorAll('.js-editar-usuario').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('usuarioId').value = button.dataset.id || '';
            document.getElementById('usuarioName').value = button.dataset.name || '';
            document.getElementById('usuarioEmail').value = button.dataset.email || '';
            document.getElementById('usuarioRole').value = button.dataset.role || 'Administrador';
            if (workerSelect) workerSelect.value = button.dataset.workerId || '';
            document.getElementById('usuarioModalTitle').textContent = 'Editar usuario';
            password.required = false;
            toggleUserWorkerField();
            passwordHelp.textContent = 'Dejar vacío para mantener la contraseña actual.';
            modal.show();
        });
    });

    roleSelect?.addEventListener('change', toggleUserWorkerField);
    workerSelect?.addEventListener('change', () => fillUserFromSelectedWorker(true));

    document.querySelectorAll('.js-eliminar-usuario').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar usuario?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id);
            const response = await fetch(`${BASE_URL}/servicios/eliminar_usuario.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                window.location.reload();
                return;
            }
            Swal.fire('Atención', data.message || 'No se pudo eliminar el usuario.', 'warning');
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const response = await fetch(`${BASE_URL}/servicios/guardar_usuario.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el usuario.', 'warning');
            return;
        }
        modal.hide();
        window.location.reload();
    });
}

function initUsuariosModule() {
    const table = document.getElementById('usuariosTable');
    if (!table) return;

    const form = document.getElementById('usuarioForm');
    const modal = new bootstrap.Modal(document.getElementById('usuarioModal'));
    const password = document.getElementById('usuarioPassword');
    const passwordHelp = document.getElementById('usuarioPasswordHelp');
    const roleSelect = document.getElementById('usuarioRole');
    const workerGroup = document.getElementById('usuarioWorkerGroup');
    const workerSelect = document.getElementById('usuarioWorkerId');
    const nameInput = document.getElementById('usuarioName');
    const emailInput = document.getElementById('usuarioEmail');
    const selectAllModules = document.getElementById('usuarioSelectAllModules');
    const permissionNote = document.getElementById('usuarioPermissionNote');
    const moduleChecks = Array.from(document.querySelectorAll('.usuario-module-permission'));
    const viewChecks = Array.from(document.querySelectorAll('.usuario-document-view'));
    const uploadChecks = Array.from(document.querySelectorAll('.usuario-document-upload'));
    const manageChecks = Array.from(document.querySelectorAll('.usuario-document-manage'));
    const scopeAllChecks = Array.from(document.querySelectorAll('.usuario-document-scope-all'));
    const permissionData = window.usuarioPermisos || { users: {} };
    const allModuleKeys = moduleChecks.map((check) => check.value);
    const personalPmiModalElement = document.getElementById('personalPmiPermissionsModal');
    const personalPmiModal = personalPmiModalElement ? bootstrap.Modal.getOrCreateInstance(personalPmiModalElement) : null;
    const personalPmiList = document.getElementById('personalPmiPermissionsList');
    let reopenUserModalAfterPmi = false;

    document.querySelectorAll('.js-open-personal-pmi-permissions').forEach((button) => {
        button.addEventListener('click', () => {
            const scope = button.dataset.scope || '';
            const catalog = permissionData.catalogs?.[scope];
            if (!personalPmiModal || !personalPmiList || !catalog) return;
            document.getElementById('personalPmiPermissionsTitle').textContent = scope === 'requisitos.pmi_individual'
                ? 'PMI Individual - Requisitos visibles'
                : 'Empresa Maquirenta - PMI Individual';
            personalPmiList.innerHTML = '';
            (catalog.items || []).forEach((item) => {
                const sourceCheck = viewChecks.find((check) => check.dataset.scope === scope && check.dataset.catalogId === String(item.id));
                const row = document.createElement('label');
                row.className = 'list-group-item d-flex align-items-center gap-3 py-3';
                row.innerHTML = `<input class="form-check-input flex-shrink-0 personal-pmi-modal-check" type="checkbox" ${sourceCheck?.checked ? 'checked' : ''}><span>${escapeHtml(item.name)}</span>`;
                row.querySelector('input').addEventListener('change', (event) => {
                    if (sourceCheck) sourceCheck.checked = event.currentTarget.checked;
                    syncScopeAll(scope);
                });
                personalPmiList.appendChild(row);
            });
            reopenUserModalAfterPmi = true;
            modal.hide();
            setTimeout(() => personalPmiModal.show(), 180);
        });
    });
    personalPmiModalElement?.addEventListener('hidden.bs.modal', () => {
        if (!reopenUserModalAfterPmi) return;
        reopenUserModalAfterPmi = false;
        modal.show();
        setTimeout(() => bootstrap.Tab.getOrCreateInstance(document.getElementById('usuarioPermisosTab'))?.show(), 120);
    });

    function fillUserFromSelectedWorker(force = false) {
        if (!workerSelect || roleSelect?.value !== 'Personal') return;
        const option = workerSelect.selectedOptions?.[0];
        if (!option || !option.value) return;
        if (nameInput && (force || !nameInput.value.trim())) nameInput.value = option.dataset.name || '';
        if (emailInput && (force || !emailInput.value.trim())) emailInput.value = option.dataset.email || '';
    }

    function buildAllDocumentPermissions() {
        const permissions = {};
        viewChecks.forEach((check) => {
            const scope = check.dataset.scope;
            const id = check.dataset.catalogId;
            permissions[scope] = permissions[scope] || {};
            permissions[scope][id] = { view: true, upload: true, manage: true };
        });
        return permissions;
    }

    function buildPersonalDocumentPermissions() {
        const permissions = {};
        const allowedScopes = new Set(['requisitos.pmi_individual', 'empresa_maquirenta.pmi_individual']);
        const allowedNames = new Set(['contrato de trabajo', 'camo', 'dni', 'sctr', 'vida ley', 'boleta firmada']);
        viewChecks.forEach((check) => {
            if (!allowedScopes.has(check.dataset.scope)) return;
            const rowName = (check.closest('tr')?.querySelector('td')?.textContent || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase().replace(/[^a-z0-9]+/g, ' ');
            if (!allowedNames.has(rowName)) return;
            permissions[check.dataset.scope] = permissions[check.dataset.scope] || {};
            permissions[check.dataset.scope][check.dataset.catalogId] = { view: true, upload: false, manage: false };
        });
        return permissions;
    }
    function permissionsForUserPayload(userId, role) {
        if (role === 'Administrador') {
            return defaultPermissionsForRole('Administrador');
        }
        return permissionData.users?.[String(userId)] || defaultPermissionsForRole(role);
    }

    function defaultPermissionsForRole(role) {
        if (role === 'Administrador') {
            return { modules: allModuleKeys, documents: buildAllDocumentPermissions() };
        }
        if (role === 'Personal') {
            return { modules: ['control_personal', 'control_personal.control_asistencia', 'control_personal.dashboard', 'control_personal.reporte_asistencias', 'cobranzas', 'cobranzas.valorizacion', 'requisitos', 'control_personal.personal', 'requisitos.pmi_individual', 'empresa_maquirenta', 'empresa_maquirenta.personal', 'empresa_maquirenta.pmi_individual'], documents: buildPersonalDocumentPermissions() };
        }
        return { modules: [], documents: {} };
    }

    function setPermissionsEnabled(enabled) {
        moduleChecks.forEach((check) => { check.disabled = !enabled; });
        viewChecks.forEach((check) => { check.disabled = !enabled; });
        uploadChecks.forEach((check) => { check.disabled = !enabled; });
        manageChecks.forEach((check) => { check.disabled = !enabled; });
        scopeAllChecks.forEach((check) => { check.disabled = !enabled; });
        if (selectAllModules) selectAllModules.disabled = !enabled;
    }

    function syncSelectAllModules() {
        if (!selectAllModules) return;
        selectAllModules.checked = moduleChecks.length > 0 && moduleChecks.every((check) => check.checked);
    }

    function syncScopeAll(scope) {
        const scopeViews = viewChecks.filter((check) => check.dataset.scope === scope);
        const scopeUploads = uploadChecks.filter((check) => check.dataset.scope === scope);
        const scopeManages = manageChecks.filter((check) => check.dataset.scope === scope);
        const scopeAll = scopeAllChecks.find((check) => check.dataset.scope === scope);
        if (!scopeAll) return;
        const allChecks = scopeViews.concat(scopeUploads, scopeManages);
        scopeAll.checked = allChecks.length > 0 && allChecks.every((check) => check.checked);
    }

    function syncAllScopeToggles() {
        scopeAllChecks.forEach((check) => syncScopeAll(check.dataset.scope));
    }

    function applyPermissions(payload) {
        const selectedModules = new Set(payload?.modules || []);
        moduleChecks.forEach((check) => {
            check.checked = selectedModules.has(check.value);
        });
        moduleChecks.forEach((check) => {
            if (!check.checked || check.value === check.dataset.parent) return;
            const parent = moduleChecks.find((item) => item.value === check.dataset.parent);
            if (parent) parent.checked = true;
        });
        viewChecks.forEach((check) => {
            const scope = check.dataset.scope;
            const id = check.dataset.catalogId;
            check.checked = !!payload?.documents?.[scope]?.[id]?.view;
        });
        uploadChecks.forEach((check) => {
            const scope = check.dataset.scope;
            const id = check.dataset.catalogId;
            check.checked = !!payload?.documents?.[scope]?.[id]?.upload;
            if (check.checked) {
                const view = viewChecks.find((item) => item.dataset.scope === scope && item.dataset.catalogId === id);
                if (view) view.checked = true;
            }
        });
        manageChecks.forEach((check) => {
            const scope = check.dataset.scope;
            const id = check.dataset.catalogId;
            check.checked = !!payload?.documents?.[scope]?.[id]?.manage;
            if (check.checked) {
                const view = viewChecks.find((item) => item.dataset.scope === scope && item.dataset.catalogId === id);
                const upload = uploadChecks.find((item) => item.dataset.scope === scope && item.dataset.catalogId === id);
                if (view) view.checked = true;
                if (upload) upload.checked = true;
            }
        });
        syncSelectAllModules();
        syncAllScopeToggles();
    }

    function syncParentModules(changedCheck) {
        const parentKey = changedCheck.dataset.parent;
        const parent = moduleChecks.find((check) => check.value === parentKey);
        if (parent && changedCheck.value !== parentKey && changedCheck.checked) {
            parent.checked = true;
        }
        if (parent && changedCheck.value === parentKey && changedCheck.checked) {
            moduleChecks.filter((check) => check.dataset.parent === parentKey && check.value !== parentKey).forEach((child) => {
                child.checked = true;
            });
        }
        if (parent && changedCheck.value === parentKey && !changedCheck.checked) {
            moduleChecks.filter((check) => check.dataset.parent === parentKey && check.value !== parentKey).forEach((child) => {
                child.checked = false;
            });
        }
        syncSelectAllModules();
    }

    function toggleUserWorkerField() {
        const role = roleSelect?.value || 'Administrador';
        const isPersonal = role === 'Personal';
        document.querySelectorAll('#usuarioDocumentPermissions .accordion-item').forEach((item) => item.classList.remove('d-none'));
        workerGroup?.classList.remove('d-none');
        if (workerSelect) {
            workerSelect.required = isPersonal;

            if (isPersonal) fillUserFromSelectedWorker();
        }
        if (!permissionNote) return;
        if (role === 'Administrador') {
            permissionNote.className = 'permission-role-note mb-3 alert alert-primary';
            permissionNote.textContent = 'Administrador tiene acceso total al sistema. Los permisos quedan seleccionados por defecto.';
            setPermissionsEnabled(false);
            return;
        }
        if (role === 'Personal') {
            permissionNote.className = 'permission-role-note mb-3 alert alert-info';
            permissionNote.textContent = 'Personal tiene acceso completo a Cobranzas > Valorización. En los demás módulos se mantienen los permisos propios del rol; seleccione abajo los requisitos visibles en PMI Individual.';
            setPermissionsEnabled(false);
            const personalModules = new Set(['control_personal.dashboard', 'control_personal.reporte_asistencias', 'control_personal.personal', 'requisitos.pmi_individual', 'empresa_maquirenta.personal', 'empresa_maquirenta.pmi_individual']);
            moduleChecks.forEach((check) => { check.disabled = !personalModules.has(check.value); });
            const personalScopes = new Set(['requisitos.pmi_individual', 'empresa_maquirenta.pmi_individual']);
            viewChecks.forEach((check) => { check.disabled = !personalScopes.has(check.dataset.scope); });
            document.querySelectorAll('#usuarioDocumentPermissions .accordion-item').forEach((item) => {
                const scope = item.querySelector('.usuario-document-view')?.dataset.scope || '';
                item.classList.toggle('d-none', !personalScopes.has(scope));
            });
            return;
        }
        permissionNote.className = 'permission-role-note mb-3 alert alert-warning';
        permissionNote.textContent = 'Gestor usa permisos personalizados por modulo y por tipo de requisito/documento.';
        setPermissionsEnabled(true);
    }

    document.getElementById('nuevoUsuarioBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('usuarioId').value = '';
        if (roleSelect) roleSelect.disabled = false;
        document.getElementById('usuarioModalTitle').textContent = 'Nuevo usuario';
        password.required = true;
        applyPermissions(defaultPermissionsForRole(roleSelect?.value || 'Administrador'));
        toggleUserWorkerField();
        bootstrap.Tab.getOrCreateInstance(document.getElementById('usuarioDatosTab'))?.show();
        passwordHelp.textContent = 'Minimo 8 caracteres.';
        modal.show();
    });

    document.querySelectorAll('.js-editar-usuario').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('usuarioId').value = button.dataset.id || '';
            document.getElementById('usuarioName').value = button.dataset.name || '';
            document.getElementById('usuarioEmail').value = button.dataset.email || '';
            document.getElementById('usuarioRole').disabled = false;
            document.getElementById('usuarioRole').value = button.dataset.role || 'Administrador';
            if (workerSelect) workerSelect.value = button.dataset.workerId || '';
            document.getElementById('usuarioModalTitle').textContent = 'Editar usuario';
            password.required = false;
            applyPermissions(permissionsForUserPayload(button.dataset.id || '', button.dataset.role || 'Administrador'));
            toggleUserWorkerField();
            if (button.dataset.self === '1' && button.dataset.role === 'Administrador') roleSelect.disabled = true;
            bootstrap.Tab.getOrCreateInstance(document.getElementById('usuarioDatosTab'))?.show();
            passwordHelp.textContent = 'Dejar vacio para mantener la contrasena actual.';
            modal.show();
        });
    });

    roleSelect?.addEventListener('change', () => {
        applyPermissions(defaultPermissionsForRole(roleSelect.value));
        toggleUserWorkerField();
    });
    workerSelect?.addEventListener('change', () => fillUserFromSelectedWorker(true));
    selectAllModules?.addEventListener('change', () => {
        moduleChecks.forEach((check) => { check.checked = selectAllModules.checked; });
    });
    moduleChecks.forEach((check) => {
        check.addEventListener('change', () => syncParentModules(check));
    });
    uploadChecks.forEach((check) => {
        check.addEventListener('change', () => {
            const view = viewChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
            if (check.checked && view) view.checked = true;
            if (!check.checked) {
                const manage = manageChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
                if (manage) manage.checked = false;
            }
            syncScopeAll(check.dataset.scope);
        });
    });
    viewChecks.forEach((check) => {
        check.addEventListener('change', () => {
            const upload = uploadChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
            if (!check.checked && upload) upload.checked = false;
            if (!check.checked) {
                const manage = manageChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
                if (manage) manage.checked = false;
            }
            syncScopeAll(check.dataset.scope);
        });
    });
    manageChecks.forEach((check) => {
        check.addEventListener('change', () => {
            const view = viewChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
            const upload = uploadChecks.find((item) => item.dataset.scope === check.dataset.scope && item.dataset.catalogId === check.dataset.catalogId);
            if (check.checked) {
                if (view) view.checked = true;
                if (upload) upload.checked = true;
            }
            syncScopeAll(check.dataset.scope);
        });
    });
    scopeAllChecks.forEach((check) => {
        check.addEventListener('change', () => {
            const scope = check.dataset.scope;
            viewChecks.filter((item) => item.dataset.scope === scope).forEach((item) => { item.checked = check.checked; });
            uploadChecks.filter((item) => item.dataset.scope === scope).forEach((item) => { item.checked = check.checked; });
            manageChecks.filter((item) => item.dataset.scope === scope).forEach((item) => { item.checked = check.checked; });
        });
    });

    document.querySelectorAll('.js-eliminar-usuario').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('Eliminar usuario?');
            if (!ok) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id);
            const response = await fetch(`${BASE_URL}/servicios/eliminar_usuario.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                window.location.reload();
                return;
            }
            Swal.fire('Atencion', data.message || 'No se pudo eliminar el usuario.', 'warning');
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const payload = new FormData(form);
        if (roleSelect?.disabled) payload.set('role', roleSelect.value);
        const response = await fetch(`${BASE_URL}/servicios/guardar_usuario.php`, { method: 'POST', body: payload });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atencion', data.message || 'No se pudo guardar el usuario.', 'warning');
            return;
        }
        modal.hide();
        window.location.reload();
    });
}

function initAttendanceControl() {
    const table = document.getElementById('attendanceTable');
    if (!table) return;

    const attendanceModal = new bootstrap.Modal(document.getElementById('attendanceModal'));
    const importModal = new bootstrap.Modal(document.getElementById('attendanceImportModal'));
    const form = document.getElementById('attendanceForm');
    const importForm = document.getElementById('attendanceImportForm');
    const filtersForm = document.getElementById('attendanceFiltersForm');
    let filterTimer = null;
    document.querySelectorAll('.attendance-filter').forEach((field) => {
        const isTextSearch = field.tagName === 'INPUT' && (field.type === 'text' || !field.type);
        const submitFilters = () => {
            if (!filtersForm) return;
            window.clearTimeout(filterTimer);
            filterTimer = window.setTimeout(() => filtersForm.requestSubmit(), isTextSearch ? 450 : 0);
        };
        field.addEventListener(isTextSearch ? 'input' : 'change', submitFilters);
    });
    document.getElementById('attendancePerPage')?.addEventListener('change', (event) => {
        event.currentTarget.form?.requestSubmit();
    });
    document.getElementById('newAttendanceBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('attendanceId').value = '';
        document.getElementById('attendanceModalTitle').textContent = 'Nuevo registro';
        document.getElementById('attendanceDate').value = localDateValue();
        attendanceModal.show();
    });

    document.getElementById('importAttendanceBtn')?.addEventListener('click', () => {
        importForm.reset();
        importForm.classList.remove('was-validated');
        importModal.show();
    });

    document.querySelectorAll('.js-edit-attendance').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('attendanceId').value = button.dataset.id || '';
            document.getElementById('attendanceDate').value = button.dataset.fecha || '';
            document.getElementById('attendanceName').value = button.dataset.nombre || '';
            document.getElementById('attendanceActivity').value = button.dataset.actividad || '';
            document.getElementById('attendanceCompany').value = button.dataset.empresa || '';
            document.getElementById('attendancePosition').value = button.dataset.puesto || '';
            document.getElementById('attendanceModalTitle').textContent = 'Editar registro';
            attendanceModal.show();
        });
    });

    document.querySelectorAll('.js-delete-attendance').forEach((button) => {
        button.addEventListener('click', async () => {
            const ok = await confirmAction('¿Eliminar registro de asistencia?');
            if (!ok) return;

            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');

            const response = await fetch(`${BASE_URL}/servicios/eliminar_asistencia.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                window.location.reload();
                return;
            }
            Swal.fire('Atención', data.message || 'No se pudo eliminar el registro.', 'warning');
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }

        const response = await fetch(`${BASE_URL}/servicios/guardar_asistencia.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el registro.', 'warning');
            return;
        }

        attendanceModal.hide();
        window.location.reload();
    });

    importForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!importForm.checkValidity()) {
            importForm.classList.add('was-validated');
            return;
        }

        const response = await fetch(`${BASE_URL}/servicios/importar_asistencia.php`, { method: 'POST', body: new FormData(importForm) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo importar el archivo.', 'warning');
            return;
        }

        const errors = data.errors?.length ? `<br><small>${data.errors.slice(0, 8).join('<br>')}</small>` : '';
        await Swal.fire('Importación finalizada', `Importados: ${data.inserted || 0}<br>Omitidos: ${data.skipped || 0}${errors}`, 'success');
        importModal.hide();
        window.location.reload();
    });
}
function initNotifications() {
    const container = document.getElementById('notifContainer');
    const bellBtn = document.getElementById('notifBellBtn');
    const badge = document.getElementById('notifBadge');
    const list = document.getElementById('notifList');
    const searchInput = document.getElementById('notifSearchInput');

    if (!container || !bellBtn || !badge || !list) return;

    let notificationsData = [];
    let currentSearchQuery = '';

    // Helper to format date: DD/MM/YYYY HH:mm
    function formatNotifDate(dateStr) {
        if (!dateStr) return '';
        const t = dateStr.split(/[- :]/);
        if (t.length < 3) return dateStr;
        const time = t.length >= 5 ? ` - ${t[3]}:${t[4]}` : '';
        return `${t[2]}/${t[1]}/${t[0]}${time}`;
    }

    // Load notifications from server
    async function loadNotifications() {
        try {
            // Append timestamp parameter to force cache busting
            const response = await fetch(`${BASE_URL}/servicios/get_notifications.php?t=${Date.now()}`);
            const data = await response.json();
            if (data.ok) {
                notificationsData = data.notifications || [];
                updateBadge(data.unread_count);
                renderNotifications(currentSearchQuery);
            }
        } catch (e) {
            console.error('Error fetching notifications:', e);
        }
    }

    // Update the unread badge (always persistent)
    function updateBadge(count) {
        if (count > 0) {
            badge.textContent = count > 99 ? '99+' : count;
            badge.style.display = 'flex';
        } else {
            badge.style.display = 'none';
        }
    }

    // Render notifications in dropdown list
    function renderNotifications(query = '') {
        const queryLower = query.toLowerCase().trim();
        const filtered = queryLower
            ? notificationsData.filter(notif => {
                const name = (notif.full_name || '').toLowerCase();
                const missing = (notif.missing_fields || '').toLowerCase();
                const title = (notif.title || '').toLowerCase();
                const body = (notif.body || '').toLowerCase();
                return name.includes(queryLower) || missing.includes(queryLower) || title.includes(queryLower) || body.includes(queryLower);
              })
            : notificationsData;

        if (filtered.length === 0) {
            list.innerHTML = `
                <div class="notif-empty">
                    <i class="fa-regular fa-bell-slash"></i>
                    <span>${queryLower ? 'No se encontraron resultados' : 'No hay notificaciones recientes'}</span>
                </div>
            `;
            return;
        }

        list.innerHTML = filtered.map(notif => {
            // Unified smaller bell icon
            const isWorkCompletion = notif.type === 'work_location_completed';
            const iconHTML = isWorkCompletion ? '<i class="fa-solid fa-circle-check"></i>' : '<i class="fa-solid fa-bell"></i>';

            // Clean, structured styling
            const nameHTML = escapeHTML(notif.full_name || '');
            const missingHTML = escapeHTML(notif.missing_fields || '');
            
            const bodyHTML = isWorkCompletion
                ? `<strong>${escapeHTML(notif.title || 'Trabajo finalizado')}</strong><br><span>${escapeHTML(notif.body || '')}</span>`
                : `<strong>Nombre del personal:</strong> <span class="notif-worker-name">${nameHTML}</span> <span class="notif-missing-fields">(Falta: ${missingHTML})</span>`;

            return `
                <div class="notif-item unread" data-id="${notif.id}" data-notification-id="${Number(notif.notification_id || 0)}" data-worker-id="${Number(notif.worker_id || 0)}" data-type="${escapeHTML(notif.type || '')}">
                    <div class="notif-icon-container">
                        ${iconHTML}
                    </div>
                    <div class="notif-content">
                        <div class="notif-body">${bodyHTML}</div>
                        <div class="notif-time">
                            <span>${formatNotifDate(notif.created_at)}</span>
                        </div>
                    </div>
                </div>
            `;
    }).join('');
    }

    list.addEventListener('click', async (event) => {
        const item = event.target.closest('.notif-item[data-type="work_location_completed"]');
        if (!item) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('notification_id', item.dataset.notificationId || '');
        try {
            await fetch(`${BASE_URL}/servicios/mark_notifications_read.php`, { method:'POST', body });
        } catch (error) {
            // La navegación al control de asistencia sigue disponible aunque falle la actualización visual.
        }
        const workerId = item.dataset.workerId || '';
        window.location.href = `${BASE_URL}/modulos/control_personal/control_asistencia.php${workerId ? `?worker_id=${encodeURIComponent(workerId)}` : ''}`;
    });

    // Helper to escape HTML to prevent XSS
    function escapeHTML(str) {
        if (!str) return '';
        return str
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Bind search filter event
    if (searchInput) {
        searchInput.addEventListener('input', (e) => {
            currentSearchQuery = e.target.value;
            renderNotifications(currentSearchQuery);
        });

        // Prevent clicking inside the search box from toggling the dropdown
        searchInput.addEventListener('click', (e) => {
            e.stopPropagation();
        });
    }

    // Toggle dropdown visibility (does not mark read, preserves count)
    bellBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        document.getElementById('routeNotifContainer')?.classList.remove('active');
        document.getElementById('obsNotifContainer')?.classList.remove('active');
        container.classList.toggle('active');
        if (container.classList.contains('active') && searchInput) {
            // Auto focus search input when opened
            setTimeout(() => searchInput.focus(), 50);
        }
    });

    // Close dropdown when clicking outside
    document.addEventListener('click', (e) => {
        if (!container.contains(e.target)) {
            container.classList.remove('active');
        }
    });

    // Load initially and start polling
    loadNotifications();
    setInterval(loadNotifications, 20000); // Poll every 20 seconds
}

function initRouteNotifications() {
    const container=document.getElementById('routeNotifContainer');
    const button=document.getElementById('routeNotifBtn');
    const badge=document.getElementById('routeNotifBadge');
    const list=document.getElementById('routeNotifList');
    const search=document.getElementById('routeNotifSearchInput');
    if(!container||!button||!badge||!list)return;
    let rows=[];
    let query='';

    const overtimeText=(minutes)=>{
        const value=Math.max(0,Number(minutes||0));
        const hours=Math.floor(value/60);
        const rest=value%60;
        return hours ? `${hours} h ${rest} min` : `${rest} min`;
    };
    const formatDateTime=(value)=>{
        if(!value)return '-';
        const parts=String(value).split(/[- :]/);
        return parts.length>=5 ? `${parts[2]}/${parts[1]}/${parts[0]} · ${parts[3]}:${parts[4]}` : value;
    };
    const setBadge=(count)=>{
        badge.textContent=count>99?'99+':String(count||0);
        badge.style.display=count>0?'flex':'none';
    };
    const render=()=>{
        const needle=query.trim().toLowerCase();
        const filtered=needle?rows.filter(row=>`${row.full_name||''} ${row.location||''} ${row.activity||''} ${row.title||''} ${row.body||''}`.toLowerCase().includes(needle)):rows;
        if(!filtered.length){
            list.innerHTML=`<div class="notif-empty"><i class="fa-solid fa-route"></i><span>${needle?'No se encontraron recorridos':'No hay alertas de recorridos pendientes'}</span></div>`;
            return;
        }
        list.innerHTML=filtered.map(row=>{
            if(row.type==='temporary_trip_exception'){
                return `<div class="notif-item unread route-notif-item" data-notification-id="${Number(row.notification_id||0)}" data-worker-id="${Number(row.worker_id||0)}" data-needs-assignment="0">
                    <div class="notif-icon-container route-notif-icon text-warning"><i class="fa-solid fa-triangle-exclamation"></i></div>
                    <div class="notif-content">
                        <div class="notif-title">${escapeHtml(row.title||'Regreso con incidencia')}</div>
                        <div class="notif-body">${escapeHtml(row.body||'')}</div>
                        <div class="notif-time"><span>${escapeHtml(formatDateTime(row.completed_at))}</span></div>
                    </div>
                </div>`;
            }
            const hasSchedule=row.entry_time&&row.exit_time;
            const schedule=hasSchedule?`Jornada: ${escapeHtml(row.entry_time)} a ${escapeHtml(row.exit_time)}`:'Horario no disponible';
            const completedParts=String(row.completed_at||'').split(/[- :]/);
            const completedHour=completedParts.length>=5?`${completedParts[3]}:${completedParts[4]}`:'hora no disponible';
            const overtime=row.is_overtime
                ? `<div class="route-notif-overtime"><i class="fa-solid fa-clock"></i> Horas extras: ${escapeHtml(overtimeText(row.overtime_minutes))}</div>`
                : '';
            return `<div class="notif-item unread route-notif-item" data-notification-id="${Number(row.notification_id||0)}" data-worker-id="${Number(row.worker_id||0)}" data-needs-assignment="${row.needs_assignment?'1':'0'}">
                <div class="notif-icon-container route-notif-icon"><i class="fa-solid fa-location-dot"></i></div>
                <div class="notif-content">
                    <div class="notif-title">Trabajo finalizado</div>
                    <div class="notif-body route-notif-message"><strong class="route-notif-worker">${escapeHtml(row.full_name||'El trabajador')}</strong> terminó su trabajo en <strong class="route-notif-place">${escapeHtml(row.location||'el lugar registrado')}</strong> a las <strong class="route-notif-hour">${escapeHtml(completedHour)}</strong>.</div>
                    <div class="route-notif-activity"><span>Actividad:</span> ${escapeHtml(row.activity||'Sin actividad especificada')}</div>
                    <div class="route-notif-schedule"><i class="fa-regular fa-clock"></i> ${schedule}</div>
                    ${row.needs_assignment?'<div class="route-notif-assignment"><i class="fa-solid fa-location-arrow"></i> Asignar siguiente destino</div>':''}
                    ${overtime}
                    <div class="notif-time"><span>${escapeHtml(formatDateTime(row.completed_at))}</span></div>
                </div>
            </div>`;
        }).join('');
    };
    const load=async()=>{
        try{
            const response=await fetch(`${BASE_URL}/servicios/get_route_notifications.php?t=${Date.now()}`);
            const data=await response.json();
            if(!data.ok)return;
            rows=data.notifications||[];
            setBadge(data.unread_count||0);
            render();
        }catch(error){console.error('Error fetching route notifications:',error);}
    };
    search?.addEventListener('input',event=>{query=event.target.value||'';render();});
    search?.addEventListener('click',event=>event.stopPropagation());
    button.addEventListener('click',event=>{
        event.stopPropagation();
        document.getElementById('notifContainer')?.classList.remove('active');
        document.getElementById('obsNotifContainer')?.classList.remove('active');
        container.classList.toggle('active');
        if(container.classList.contains('active'))setTimeout(()=>search?.focus(),50);
    });
    list.addEventListener('click',async event=>{
        const item=event.target.closest('.route-notif-item');
        if(!item)return;
        const body=new FormData();
        body.append('csrf_token',csrf);
        body.append('notification_id',item.dataset.notificationId||'');
        try{await fetch(`${BASE_URL}/servicios/mark_notifications_read.php`,{method:'POST',body});}catch(error){}
        const workerId=encodeURIComponent(item.dataset.workerId||'');
        window.location.href=item.dataset.needsAssignment==='1'
            ? `${BASE_URL}/modulos/control_personal/programacion_personal.php?worker_id=${workerId}#recorridos-trabajo`
            : `${BASE_URL}/modulos/control_personal/control_asistencia.php?worker_id=${workerId}`;
    });
    document.addEventListener('click',event=>{if(!container.contains(event.target))container.classList.remove('active');});
    load();
    setInterval(load,20000);
}

function initObservationNotifications() {
    const container = document.getElementById('obsNotifContainer');
    const button = document.getElementById('obsNotifBtn');
    const badge = document.getElementById('obsNotifBadge');
    const list = document.getElementById('obsNotifList');
    const searchInput = document.getElementById('obsNotifSearchInput');

    if (!container || !button || !badge || !list) return;

    let rows = [];
    let query = '';
    let source = 'all';
    const sourceButtons = container.querySelectorAll('[data-obs-source]');

    function formatDate(dateStr) {
        if (!dateStr) return '';
        const parts = String(dateStr).split(/[- :]/);
        if (parts.length < 3) return dateStr;
        const time = parts.length >= 5 ? ` - ${parts[3]}:${parts[4]}` : '';
        return `${parts[2]}/${parts[1]}/${parts[0]}${time}`;
    }

    function setBadge(count) {
        if (count > 0) {
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.style.display = 'flex';
            return;
        }
        badge.style.display = 'none';
    }

    function render() {
        const term = query.toLowerCase().trim();
        const filtered = rows.filter((row) => {
            const matchesSource = source === 'all' || row.source === source;
            const matchesTerm = !term || [row.source_label, row.full_name, row.series, row.requirement, row.observation, row.status_label, row.observed_by]
                .some((value) => String(value || '').toLowerCase().includes(term));
            return matchesSource && matchesTerm;
        });

        if (!filtered.length) {
            list.innerHTML = `
                <div class="notif-empty">
                    <i class="fa-regular fa-comment-dots"></i>
                    <span>${term ? 'No se encontraron observaciones' : 'No hay observaciones pendientes'}</span>
                </div>
            `;
            return;
        }

        list.innerHTML = filtered.map((row) => {
            const statusClass = 'obs-status-observed';
            const observedBy = row.observed_by || row.registered_by || 'Usuario';
            return `
                <div class="notif-item unread observation-notif-item" data-id="${escapeHtml(row.id)}" data-source="${escapeHtml(row.source || 'personal')}">
                    <div class="notif-icon-container ${statusClass}">
                        <i class="fa-solid fa-comment-dots"></i>
                    </div>
                    <div class="notif-content">
                        <div class="notif-body">
                            <span class="obs-source-badge obs-source-${escapeHtml(row.source || 'personal')}">${escapeHtml(row.source_label || 'PERSONAL')}</span>
                            <strong>${row.source === 'maquinaria' ? 'Equipo:' : 'Nombre de personal:'}</strong> <span class="notif-worker-name">${escapeHtml(row.full_name || '')}</span>
                            ${row.source === 'maquinaria' ? `<span class="d-block">Serie o placa: ${escapeHtml(row.series || '')}</span>` : ''}
                            <span class="notif-missing-fields d-block">${row.source === 'maquinaria' ? 'Documento' : 'Requisito'}: ${escapeHtml(row.requirement || '')}</span>
                            <span class="notif-observation-text d-block">Observación: ${escapeHtml(row.observation || '')}</span>
                        </div>
                        <div class="notif-time">
                            <span>Observado por: ${escapeHtml(observedBy)} - ${escapeHtml(formatDate(row.created_at))}</span>
                        </div>
                    </div>
                </div>
            `;
        }).join('');
    }

    async function load() {
        try {
            const response = await fetch(`${BASE_URL}/servicios/get_observation_notifications.php?t=${Date.now()}`);
            const data = await response.json();
            if (!data.ok) return;
            rows = data.notifications || [];
            setBadge(data.unread_count || 0);
            render();
        } catch (error) {
            console.error('Error fetching observation notifications:', error);
        }
    }

    searchInput?.addEventListener('input', (event) => {
        query = event.target.value || '';
        render();
    });
    searchInput?.addEventListener('click', (event) => event.stopPropagation());
    sourceButtons.forEach((filterButton) => filterButton.addEventListener('click', (event) => {
        event.stopPropagation();
        source = filterButton.dataset.obsSource || 'all';
        sourceButtons.forEach((item) => item.classList.toggle('active', item === filterButton));
        render();
    }));
    list.addEventListener('click', (event) => {
        const item = event.target.closest('.observation-notif-item');
        if (!item || item.dataset.source !== 'maquinaria') return;
        window.location.href = `${BASE_URL}/modulos/maquinaria/dashboard.php?observation_id=${encodeURIComponent(item.dataset.id || '')}#detalle-maquinaria`;
    });

    button.addEventListener('click', (event) => {
        event.stopPropagation();
        document.getElementById('notifContainer')?.classList.remove('active');
        document.getElementById('routeNotifContainer')?.classList.remove('active');
        container.classList.toggle('active');
        if (container.classList.contains('active')) {
            setTimeout(() => searchInput?.focus(), 50);
        }
    });

    document.addEventListener('click', (event) => {
        if (!container.contains(event.target)) {
            container.classList.remove('active');
        }
    });

    load();
    setInterval(load, 20000);
}

function initScheduleJourneysCalendar() {
    const calendarView = document.getElementById('journeysCalendarView');
    const extraordinaryView = document.getElementById('extraordinaryProgrammingView');
    const routesView = document.getElementById('routesProgrammingView');
    if (!calendarView || !extraordinaryView || !routesView) return;

    const tabs = Array.from(document.querySelectorAll('[data-journey-module-view]'));
    const calendarElement = document.getElementById('scheduleJourneysCalendar');
    const scheduleFilter = document.getElementById('journeysScheduleFilter');
    const workerFilter = document.getElementById('journeysWorkerFilter');
    const detailElement = document.getElementById('scheduleJourneyDetailModal');
    const detailModal = detailElement ? bootstrap.Modal.getOrCreateInstance(detailElement) : null;
    const excludeButton = document.getElementById('excludeJourneyDateBtn');
    const restoreButton = document.getElementById('restoreJourneyDateBtn');
    let calendar = null;
    let selectedEvent = null;
    let eventsRequestSequence = 0;

    const setText = (id, value) => {
        const element = document.getElementById(id);
        if (element) element.textContent = value || '-';
    };
    const dateLabel = (value) => new Date(`${value}T12:00:00`).toLocaleDateString('es-PE', {
        weekday: 'long', day: '2-digit', month: 'long', year: 'numeric'
    });

    function activateView(view) {
        const showCalendar = view === 'calendar';
        calendarView.classList.toggle('d-none', !showCalendar);
        extraordinaryView.classList.toggle('d-none', view !== 'extraordinary');
        routesView.classList.toggle('d-none', view !== 'routes');
        tabs.forEach((tab) => {
            const active = tab.dataset.journeyModuleView === view;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        if (showCalendar) {
            window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#calendario`);
            window.setTimeout(() => calendar?.updateSize(), 80);
        } else if (view === 'extraordinary') {
            window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#programacion-especial`);
            window.setTimeout(() => window.dispatchEvent(new Event('resize')), 80);
        } else {
            window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#recorridos-trabajo`);
            window.setTimeout(() => window.dispatchEvent(new Event('resize')), 80);
        }
    }
    tabs.forEach((tab) => tab.addEventListener('click', () => activateView(tab.dataset.journeyModuleView || 'calendar')));

    if (calendarElement && window.FullCalendar) {
        calendar = new FullCalendar.Calendar(calendarElement, {
            locale: 'es', initialView: 'dayGridMonth', firstDay: 1, height: 'auto', dayMaxEvents: true,
            headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,listMonth' },
            buttonText: { today: 'Hoy', month: 'Mes', list: 'Lista' },
            events(info, success, failure) {
                const requestSequence = ++eventsRequestSequence;
                const url = new URL(`${BASE_URL}/servicios/control_personal/listar_calendario_jornadas.php`);
                if (scheduleFilter?.value && scheduleFilter.value !== 'all') url.searchParams.set('schedule_id', scheduleFilter.value);
                url.searchParams.set('start', info.startStr.slice(0, 10));
                url.searchParams.set('end', info.endStr.slice(0, 10));
                if (workerFilter?.value && workerFilter.value !== 'all') url.searchParams.set('worker_id', workerFilter.value);
                fetch(url, { cache: 'no-store' }).then((response) => response.json().then((data) => ({ response, data })))
                    .then(({ response, data }) => {
                        if (requestSequence !== eventsRequestSequence) return;
                        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron cargar las jornadas.');
                        success(data.events || []);
                    }).catch((error) => {
                        if (requestSequence !== eventsRequestSequence) return;
                        failure(error);
                        Swal.fire('Atención', error.message || 'No se pudieron cargar las jornadas.', 'warning');
                    });
            },
            eventClick(info) {
                selectedEvent = info.event;
                const props = selectedEvent.extendedProps || {};
                const date = selectedEvent.startStr.slice(0, 10);
                const kindLabels = { regular: 'Horario habitual', program: 'Programación especial', special: 'Calendario laboral' };
                setText('journeyDetailDate', dateLabel(date));
                setText('journeyDetailWorker', props.worker);
                setText('journeyDetailSchedule', props.schedule || (props.kind === 'special' ? props.name : '-'));
                setText('journeyDetailHours', props.entry && props.exit ? `${props.entry} - ${props.exit}` : '-');
                setText('journeyDetailLocation', props.location);
                setText('journeyDetailActivity', props.activity || props.name);
                const status = document.getElementById('journeyDetailStatus');
                if (status) {
                    status.className = `journey-detail-status is-${props.kind || 'special'}`;
                    status.textContent = props.kind === 'route' ? 'Recorrido de trabajo' : (kindLabels[props.kind] || 'Jornada');
                }
                setText('journeyDetailHelp', props.kind === 'regular'
                    ? (props.canExclude
                        ? 'Puede excluir únicamente esta fecha. La plantilla semanal y los demás días permanecerán sin cambios.'
                        : 'La fecha pertenece al historial y se mantiene protegida contra modificaciones.')
                    : props.kind === 'route'
                        ? `Este recorrido mantiene la jornada laboral y comprende ${props.routePlaceCount || 1} lugares en el orden asignado.`
                    : props.kind === 'program'
                        ? 'Esta programación especial reemplaza el horario habitual únicamente en esta fecha.'
                        : 'Esta fecha está definida desde Calendario laboral y tiene prioridad sobre la plantilla semanal.');
                excludeButton?.classList.toggle('d-none', props.kind !== 'regular' || !props.canExclude);
                restoreButton?.classList.toggle('d-none', !props.canRestore);
                detailModal?.show();
            },
            eventDidMount(info) {
                const props = info.event.extendedProps || {};
                info.el.title = `${props.worker || ''}\n${props.location || props.name || ''}`;
            }
        });
        calendar.render();
        const applyCalendarFilters = () => calendar?.refetchEvents();
        scheduleFilter?.addEventListener('change', applyCalendarFilters);
        workerFilter?.addEventListener('change', applyCalendarFilters);
        if (window.jQuery) {
            jQuery(scheduleFilter).on('select2:select select2:clear', applyCalendarFilters);
            jQuery(workerFilter).on('select2:select select2:clear', applyCalendarFilters);
        }
        window.addEventListener('pageshow', () => window.setTimeout(applyCalendarFilters, 120), { once: true });
    }

    excludeButton?.addEventListener('click', async () => {
        const props = selectedEvent?.extendedProps || {};
        if (props.kind !== 'regular' || !props.canExclude) return;
        const answer = await Swal.fire({
            icon: 'warning', title: '¿Excluir esta jornada?',
            html: '<p class="mb-2">El trabajador no tendrá jornada laboral en esta fecha.</p><p class="mb-2"><strong>No podrá registrar entrada ni salida y el día se considerará descanso.</strong></p><small>Solo se excluirá esta fecha; la plantilla y las demás jornadas no serán modificadas.</small>',
            showCancelButton: true, confirmButtonText: 'Sí, excluir fecha', cancelButtonText: 'Cancelar', confirmButtonColor: '#dc3545'
        });
        if (!answer.isConfirmed) return;
        const body = new FormData();
        body.append('csrf_token', csrf); body.append('assignment_id', String(props.assignmentId || ''));
        body.append('date', selectedEvent.startStr.slice(0, 10));
        const response = await fetch(`${BASE_URL}/servicios/control_personal/excluir_jornada_fecha.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) return Swal.fire('Atención', data.message || 'No se pudo excluir la jornada.', 'warning');
        detailModal?.hide(); calendar?.refetchEvents();
        Swal.fire({ icon: 'success', title: 'Jornada excluida', text: data.message, timer: 1800, showConfirmButton: false });
    });

    restoreButton?.addEventListener('click', async () => {
        const props = selectedEvent?.extendedProps || {};
        if (!props.canRestore || !props.calendarId) return;
        const answer = await Swal.fire({
            icon: 'question', title: '¿Restaurar la jornada habitual?', showCancelButton: true,
            confirmButtonText: 'Sí, restaurar', cancelButtonText: 'Cancelar'
        });
        if (!answer.isConfirmed) return;
        const body = new FormData(); body.append('csrf_token', csrf); body.append('id', String(props.calendarId));
        const response = await fetch(`${BASE_URL}/servicios/control_personal/restaurar_jornada_fecha.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) return Swal.fire('Atención', data.message || 'No se pudo restaurar la jornada.', 'warning');
        detailModal?.hide(); calendar?.refetchEvents();
        Swal.fire({ icon: 'success', title: 'Jornada restaurada', timer: 1500, showConfirmButton: false });
    });

    activateView(window.location.hash === '#programacion-especial' ? 'extraordinary' : (window.location.hash === '#recorridos-trabajo' ? 'routes' : 'calendar'));
}

function initControlPersonalSchedules() {
    const form = document.getElementById('scheduleForm');
    if (!form) return;

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('scheduleModal'));
    const dayForm = document.getElementById('scheduleDayForm');
    const dayModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('scheduleDayModal'));
    const entryTimeInput = document.getElementById('entryTime');
    const entryAdvanceInput = document.getElementById('entryAdvanceMinutes');
    const toleranceInput = document.getElementById('toleranceMinutes');
    const exitTimeInput = document.getElementById('exitTime');
    const entryRulePreview = document.getElementById('entryRulePreview');
    const exitRulePreview = document.getElementById('exitRulePreview');

    const scheduleSelector = document.getElementById('scheduleSelector');
    if (scheduleSelector && window.jQuery && jQuery.fn.select2) {
        const $scheduleSelector = jQuery(scheduleSelector);
        $scheduleSelector.select2({
            theme: 'bootstrap4',
            width: '100%',
            placeholder: scheduleSelector.dataset.placeholder || 'Buscar horario',
            minimumResultsForSearch: 0,
            language: {
                noResults: () => 'No se encontraron horarios',
                searching: () => 'Buscando...'
            }
        });
        $scheduleSelector.on('select2:open', () => {
            document.querySelector('.select2-container--open .select2-search__field')?.focus();
        });
        $scheduleSelector.on('change.scheduleSelector', () => scheduleSelector.form?.submit());
    } else {
        scheduleSelector?.addEventListener('change', () => scheduleSelector.form?.submit());
    }

    const timeWithOffset = (time, offset) => {
        const [hours, minutes] = String(time || '').split(':').map(Number);
        if (![hours, minutes].every(Number.isFinite)) return '';
        const total = (((hours * 60 + minutes + offset) % 1440) + 1440) % 1440;
        return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
    };

    const updateScheduleRulePreview = () => {
        const advance = Math.max(0, Number(entryAdvanceInput?.value || 0));
        const tolerance = Math.max(0, Number(toleranceInput?.value || 0));
        if (entryRulePreview) {
            entryRulePreview.textContent = entryTimeInput?.value
                ? `Puede marcar desde ${timeWithOffset(entryTimeInput.value, -advance)}. Se considera puntual hasta ${timeWithOffset(entryTimeInput.value, tolerance)}.`
                : 'Complete la hora de entrada para calcular la ventana.';
        }
        if (exitRulePreview) {
            exitRulePreview.textContent = exitTimeInput?.value
                ? `Antes de ${exitTimeInput.value} será salida anticipada. Desde ${exitTimeInput.value}, salida normal.`
                : 'Complete la hora de salida.';
        }
    };

    [entryTimeInput, entryAdvanceInput, toleranceInput, exitTimeInput].forEach((input) => {
        input?.addEventListener('input', updateScheduleRulePreview);
    });

    document.getElementById('newScheduleBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('scheduleId').value = '';
        document.getElementById('scheduleModalTitle').textContent = 'Nuevo horario';
        modal.show();
    });

    document.querySelectorAll('.js-edit-schedule').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('scheduleId').value = button.dataset.id || '';
            document.getElementById('scheduleName').value = button.dataset.name || '';
            document.getElementById('scheduleModalTitle').textContent = 'Editar horario';
            modal.show();
        });
    });

    document.querySelectorAll('.js-visibility-schedule').forEach((button) => {
        button.addEventListener('click', async () => {
            const restoring = button.dataset.action === 'restore';
            const decision = await Swal.fire({
                icon: restoring ? 'question' : 'warning',
                title: restoring ? '¿Restaurar horario?' : '¿Ocultar horario?',
                text: restoring ? 'El horario volverá a estar disponible.' : 'El horario dejará de estar disponible. Sus asignaciones, marcaciones, fotos e historial se conservarán.',
                showCancelButton: true,
                confirmButtonText: restoring ? 'Restaurar' : 'Ocultar',
                cancelButtonText: 'Cancelar'
            });
            if (!decision.isConfirmed) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            body.append('action', button.dataset.action || '');
            button.disabled = true;
            try {
                const response = await fetch(`${BASE_URL}/servicios/control_personal/cambiar_visibilidad_horario.php`, { method: 'POST', body });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo actualizar el horario.');
                await Swal.fire('Completado', data.message, 'success');
                window.location.href = `${BASE_URL}/modulos/control_personal/horarios.php${restoring ? '?view=hidden' : ''}`;
            } catch (error) {
                Swal.fire('Atención', error.message, 'warning');
                button.disabled = false;
            }
        });
    });

    document.querySelectorAll('.js-delete-schedule').forEach((button) => {
        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                const impactResponse = await fetch(`${BASE_URL}/servicios/control_personal/impacto_eliminar_horario.php?id=${encodeURIComponent(button.dataset.id || '')}&_=${Date.now()}`, { cache: 'no-store' });
                const impact = await impactResponse.json();
                if (!impactResponse.ok || !impact.ok) throw new Error(impact.message || 'No se pudo calcular el impacto.');
                const labels = [
                    ['days', 'Días configurados'], ['assignments', 'Asignaciones'], ['marks', 'Marcaciones'],
                    ['photos', 'Fotos y evidencias'], ['programs', 'Programaciones'], ['program_stops', 'Lugares programados'],
                    ['trips', 'Desplazamientos'], ['trip_stops', 'Paradas de desplazamientos'],
                    ['completions', 'Trabajos finalizados'], ['adjustments', 'Correcciones manuales'],
                    ['overrides', 'Configuraciones de jornada']
                ];
                const rows = labels.filter(([key]) => Number(impact.counts?.[key] || 0) > 0);
                const list = rows.length ? `<p>Se eliminarán definitivamente:</p><ul>${rows.map(([key, label]) => `<li><strong>${Number(impact.counts[key])}</strong> ${escapeHtml(label)}</li>`).join('')}</ul>` : '<p>Este horario no tiene registros relacionados.</p>';
                const decision = await Swal.fire({
                    icon: 'error',
                    title: `Eliminar ${escapeHtml(impact.schedule?.name || 'horario')}`,
                    html: `<div class="text-start">${list}<div class="alert alert-danger mb-0"><strong>Esta acción no se puede deshacer.</strong> Los reportes e historiales perderán estos registros.</div></div>`,
                    input: 'text', inputLabel: 'Escriba ELIMINAR para confirmar', inputPlaceholder: 'ELIMINAR',
                    showCancelButton: true, confirmButtonText: 'Eliminar definitivamente', cancelButtonText: 'Cancelar', confirmButtonColor: '#dc3545',
                    preConfirm: (value) => {
                        if (String(value || '').trim().toUpperCase() !== 'ELIMINAR') {
                            Swal.showValidationMessage('Debe escribir ELIMINAR exactamente.');
                            return false;
                        }
                        return value;
                    }
                });
                if (!decision.isConfirmed) return;
                const body = new FormData();
                body.append('csrf_token', csrf);
                body.append('id', button.dataset.id || '');
                body.append('confirmation', 'ELIMINAR');
                const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_horario.php`, { method: 'POST', body });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el horario.');
                await Swal.fire('Eliminación completada', data.message, 'success');
                window.location.href = `${BASE_URL}/modulos/control_personal/horarios.php`;
            } catch (error) {
                Swal.fire('No se pudo eliminar', error.message, 'warning');
            } finally {
                button.disabled = false;
            }
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_horario.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el horario.', 'warning');
            return;
        }
        window.location.href = `${BASE_URL}/modulos/control_personal/horarios.php?id=${data.id}`;
    });

    document.querySelectorAll('.js-config-schedule-day').forEach((button) => {
        button.addEventListener('click', () => {
            dayForm.reset();
            dayForm.classList.remove('was-validated');
            document.getElementById('scheduleDayModalTitle').textContent = `Configurar ${button.dataset.dayLabel || 'día'}`;
            document.getElementById('scheduleDayScheduleId').value = button.dataset.scheduleId || '';
            document.getElementById('scheduleDayNumber').value = button.dataset.day || '';
            document.getElementById('entryTime').value = button.dataset.entryTime || '';
            document.getElementById('entryAdvanceMinutes').value = button.dataset.entryAdvance || '0';
            document.getElementById('toleranceMinutes').value = button.dataset.tolerance || '0';
            document.getElementById('exitTime').value = button.dataset.exitTime || '';
            updateScheduleRulePreview();
            dayModal.show();
        });
    });

    dayForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!dayForm.checkValidity()) {
            dayForm.classList.add('was-validated');
            return;
        }
        const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_horario_dia.php`, { method: 'POST', body: new FormData(dayForm) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el día.', 'warning');
            return;
        }
        window.location.reload();
    });

    document.getElementById('clearScheduleDayBtn')?.addEventListener('click', async () => {
        if (!await confirmAction('¿Quitar horario de este día?')) return;
        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('schedule_id', document.getElementById('scheduleDayScheduleId')?.value || '');
        body.append('day_of_week', document.getElementById('scheduleDayNumber')?.value || '');
        const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_horario_dia.php`, { method: 'POST', body });
        const data = await response.json();
        if (data.ok) window.location.reload();
        else Swal.fire('Atención', data.message || 'No se pudo quitar el día.', 'warning');
    });
}

function initControlPersonalCalendar() {
    const form = document.getElementById('calendarDayForm');
    if (!form) return;

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('calendarDayModal'));
    const typeField = document.getElementById('calendarEventType');
    const scopeField = document.getElementById('calendarScopeType');
    const workerField = document.getElementById('calendarWorkerId');
    const startDateField = document.getElementById('calendarDate');
    const endDateField = document.getElementById('calendarEndDate');
    const nameField = document.getElementById('calendarDayName');
    const nameWrapper = document.getElementById('calendarDayNameField');
    const modalityWrapper = document.getElementById('calendarRestModalityField');
    const modalityFields = Array.from(form.querySelectorAll('input[type="radio"][name="name"]'));
    let workerChecks = [];
    let workersLoaded = false;
    const workersField = document.getElementById('calendarWorkersField');
    const workersGrid = document.getElementById('calendarWorkersGrid');
    const workersError = document.getElementById('calendarWorkersError');
    const selectAllWorkers = document.getElementById('calendarSelectAllWorkers');
    const workerSearch = document.getElementById('calendarWorkerSearch');

    async function ensureCalendarWorkersLoaded() {
        if (workersLoaded) return;
        const response = await fetch(`${BASE_URL}/servicios/control_personal/listar_personal_calendario_laboral.php`, { cache: 'no-store' });
        if (!response.ok) throw new Error('No se pudo cargar el personal.');
        const data = await response.json();
        if (!data.ok || !Array.isArray(data.workers)) throw new Error(data.message || 'No se pudo cargar el personal.');

        const options = document.createDocumentFragment();
        const labels = document.createDocumentFragment();
        data.workers.forEach((worker) => {
            const name = String(worker.full_name || '');
            const documentNumber = String(worker.document_number || '');
            const company = String(worker.company || '');
            const label = `${name} - ${documentNumber}${company ? ` - ${company}` : ''}`;

            options.appendChild(new Option(label, String(worker.id)));
            const item = document.createElement('label');
            item.className = 'assignment-worker-option calendar-worker-option';
            item.dataset.search = label.toLocaleLowerCase();
            const checkbox = document.createElement('input');
            checkbox.className = 'form-check-input calendar-worker-check';
            checkbox.type = 'checkbox';
            checkbox.name = 'worker_ids[]';
            checkbox.value = String(worker.id);
            checkbox.addEventListener('change', () => workersError?.classList.add('d-none'));
            const text = document.createElement('span');
            text.textContent = label;
            item.append(checkbox, text);
            labels.appendChild(item);
        });
        workerField.appendChild(options);
        workersGrid.replaceChildren(labels);
        workerChecks = Array.from(workersGrid.querySelectorAll('.calendar-worker-check'));
        workersLoaded = true;
    }

    function syncFields() {
        const isRest = typeField.value === 'rest';
        nameWrapper.classList.toggle('d-none', isRest);
        modalityWrapper.classList.toggle('d-none', !isRest);
        nameField.disabled = isRest;
        nameField.required = !isRest;
        modalityFields.forEach((field) => {
            field.disabled = !isRest;
            field.required = isRest;
        });
        if (!isRest && (!nameField.value.trim() || ['Vacaciones', 'Descanso'].includes(nameField.value.trim()))) {
            nameField.value = typeField.value === 'vacation' ? 'Vacaciones' : '';
        }
        if (!endDateField.value) endDateField.value = startDateField.value;
        document.getElementById('calendarDateLabel').textContent = 'Fecha inicial';
        endDateField.disabled = false;
        endDateField.required = true;
        endDateField.min = startDateField.value || '';

        const isWorker = scopeField.value === 'worker';
        const isSelected = scopeField.value === 'selected';
        document.getElementById('calendarWorkerField')?.classList.toggle('d-none', !isWorker);
        workersField?.classList.toggle('d-none', !isSelected);
        workerField.disabled = !isWorker;
        workerField.required = isWorker;
        workerChecks.forEach((check) => { check.disabled = !isSelected; });
        workersError?.classList.add('d-none');
    }

    function setValue(id, value) {
        const field = document.getElementById(id);
        if (field) field.value = value || '';
    }

    async function openCalendarModal(data = {}) {
        try {
            await ensureCalendarWorkersLoaded();
        } catch (error) {
            Swal.fire('Atención', error.message || 'No se pudo cargar el personal.', 'warning');
            return;
        }
        form.reset();
        form.classList.remove('was-validated');
        setValue('calendarDayId', data.id);
        setValue('calendarDate', data.date || localDateValue());
        setValue('calendarEndDate', data.endDate || data.date || localDateValue());
        setValue('calendarEventType', data.eventType || 'holiday');
        setValue('calendarDayName', data.name);
        modalityFields.forEach((field) => { field.checked = field.value === data.name; });
        setValue('calendarScopeType', data.scopeType || 'all');
        setValue('calendarWorkerId', data.workerId);
        if (window.jQuery && jQuery(workerField).hasClass('select2-hidden-accessible')) {
            jQuery(workerField).val(data.workerId || '').trigger('change');
        }
        workerChecks.forEach((check) => { check.checked = false; });
        if (selectAllWorkers) selectAllWorkers.checked = false;
        document.querySelectorAll('.calendar-worker-option').forEach((option) => option.classList.remove('d-none'));
        if (workerSearch) workerSearch.value = '';
        document.getElementById('calendarDayModalTitle').textContent = data.id ? 'Editar dia especial' : 'Nuevo dia especial';
        syncFields();
        modal.show();
    }

    typeField.addEventListener('change', syncFields);
    scopeField.addEventListener('change', syncFields);
    selectAllWorkers?.addEventListener('change', () => {
        workerChecks.forEach((check) => {
            if (!check.closest('.calendar-worker-option')?.classList.contains('d-none')) check.checked = selectAllWorkers.checked;
        });
        workersError?.classList.add('d-none');
    });
    workerSearch?.addEventListener('input', () => {
        const query = normalizarTexto(workerSearch.value);
        document.querySelectorAll('.calendar-worker-option').forEach((option) => {
            option.classList.toggle('d-none', query !== '' && !normalizarTexto(option.dataset.search || '').includes(query));
        });
    });
    startDateField.addEventListener('change', () => {
        if (!endDateField.value || endDateField.value < startDateField.value) {
            endDateField.value = startDateField.value;
        }
        syncFields();
    });
    document.getElementById('newCalendarDayBtn')?.addEventListener('click', () => openCalendarModal());
    document.querySelectorAll('.js-edit-calendar-day').forEach((button) => {
        button.addEventListener('click', () => openCalendarModal(button.dataset));
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        syncFields();
        if (scopeField.value === 'selected' && !workerChecks.some((check) => check.checked)) {
            workersError?.classList.remove('d-none');
            return;
        }
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }

        const submitButton = form.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_calendario_laboral.php`, {
                method: 'POST',
                body: new FormData(form)
            });
            const data = await response.json();
            if (!data.ok) {
                Swal.fire('Atencion', data.message || 'No se pudo guardar el dia.', 'warning');
                return;
            }
            const month = String(document.getElementById('calendarDate').value || '').slice(0, 7);
            window.location.href = `${BASE_URL}/modulos/control_personal/calendario_laboral.php?mes=${encodeURIComponent(month)}`;
        } catch (error) {
            Swal.fire('Atencion', 'No se pudo guardar el dia.', 'warning');
        } finally {
            submitButton.disabled = false;
        }
    });

    document.querySelectorAll('.js-delete-calendar-day').forEach((button) => {
        button.addEventListener('click', async () => {
            if (!await confirmAction('\u00bfEliminar dia del calendario?')) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_calendario_laboral.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) window.location.reload();
            else Swal.fire('Atencion', data.message || 'No se pudo eliminar el dia.', 'warning');
        });
    });

    syncFields();
}

function initControlPersonalProjects() {
    const table = document.getElementById('projectsTable');
    const form = document.getElementById('projectForm');
    const modalElement = document.getElementById('projectModal');
    if (!table || !form || !modalElement) return;

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);
    const idField = document.getElementById('projectId');
    const nameField = document.getElementById('projectName');
    const rucField = document.getElementById('projectRuc');
    const title = document.getElementById('projectModalTitle');

    document.getElementById('newProjectBtn')?.addEventListener('click', () => {
        form.reset();
        form.classList.remove('was-validated');
        idField.value = '';
        title.textContent = 'Nuevo proyecto';
        modal.show();
        modalElement.addEventListener('shown.bs.modal', () => nameField.focus(), { once: true });
    });

    document.querySelectorAll('.js-edit-project').forEach((button) => {
        button.addEventListener('click', () => {
            form.reset();
            form.classList.remove('was-validated');
            idField.value = button.dataset.id || '';
            nameField.value = button.dataset.name || '';
            rucField.value = button.dataset.ruc || '';
            title.textContent = 'Editar proyecto';
            modal.show();
            modalElement.addEventListener('shown.bs.modal', () => nameField.focus(), { once: true });
        });
    });

    document.querySelectorAll('.js-delete-project').forEach((button) => {
        button.addEventListener('click', async () => {
            const confirmed = await confirmAction('¿Eliminar proyecto?');
            if (!confirmed) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_proyecto.php`, { method: 'POST', body });
            const data = await response.json();
            if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo eliminar el proyecto.', 'warning');
            window.location.reload();
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const submitButton = form.querySelector('[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_proyecto.php`, { method: 'POST', body: new FormData(form) });
            const data = await response.json();
            if (!data.ok) return Swal.fire('Atención', data.message || 'No se pudo guardar el proyecto.', 'warning');
            modal.hide();
            window.location.reload();
        } finally {
            submitButton.disabled = false;
        }
    });
}
function initControlPersonalLocations() {
    const form = document.getElementById('locationForm');
    const locationsTable = document.getElementById('locationsTable');
    if (!form || !window.bootstrap || form.dataset.locationActionsBound === '1') return;
    form.dataset.locationActionsBound = '1';

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('locationModal'));
    const radius = document.getElementById('locationRadius');
    const radiusLabel = document.getElementById('locationRadiusLabel');
    const latInput = document.getElementById('locationLatitude');
    const lngInput = document.getElementById('locationLongitude');
    const addressInput = document.getElementById('locationAddress');
    const referenceInput = document.getElementById('locationReference');
    let map = null;
    let marker = null;
    let circle = null;
    let reverseAddressTimer = null;
    let reverseAddressRequest = 0;
    let reverseAddressController = null;

    function updateRadiusLabel() {
        if (radiusLabel && radius) radiusLabel.textContent = `${radius.value} metros`;
    }

    function setMapPoint(lat, lng, focusPoint = false, fitRadius = false) {
        if (!window.L || !map || !Number.isFinite(lat) || !Number.isFinite(lng)) return;
        const point = [lat, lng];
        if (!marker) marker = L.marker(point).addTo(map);
        marker.setLatLng(point);
        if (!circle) circle = L.circle(point, { radius: Number(radius?.value || 100), color: '#1457d9', weight: 2, opacity: 0.9, fill: false, interactive: false }).addTo(map);
        circle.setLatLng(point);
        circle.setRadius(Number(radius?.value || 100));
        if (fitRadius) map.fitBounds(circle.getBounds(), { padding: [24, 24], maxZoom: 16, animate: false });
        else if (focusPoint) map.setView(point, 14);
        else map.panTo(point, { animate: false });
    }

    function normalizeCoordinate(input) {
        if (!input || String(input.value).trim() === '') return null;
        const value = Number(String(input.value).trim().replace(',', '.'));
        if (!Number.isFinite(value)) return null;
        input.value = value.toFixed(8);
        return value;
    }

    async function reverseAddress(lat, lng) {
        if (!addressInput || !Number.isFinite(lat) || !Number.isFinite(lng)
            || lat < -90 || lat > 90 || lng < -180 || lng > 180) return;
        const requestId = ++reverseAddressRequest;
        reverseAddressController?.abort();
        reverseAddressController = new AbortController();
        const previousPlaceholder = addressInput.placeholder;
        addressInput.placeholder = 'Buscando dirección para las coordenadas...';
        addressInput.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&accept-language=es&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}`, {
                signal: reverseAddressController.signal,
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) throw new Error('No se pudo consultar la dirección.');
            const data = await response.json();
            if (requestId !== reverseAddressRequest) return;
            addressInput.value = String(data.display_name || '').trim();
            if (!addressInput.value) addressInput.placeholder = 'No se encontró una dirección; puede escribirla manualmente.';
        } catch (error) {
            if (error.name !== 'AbortError' && requestId === reverseAddressRequest) {
                addressInput.placeholder = 'No se pudo obtener la dirección; puede escribirla manualmente.';
            }
        } finally {
            if (requestId === reverseAddressRequest) {
                addressInput.removeAttribute('aria-busy');
                if (addressInput.value) addressInput.placeholder = previousPlaceholder;
            }
        }
    }

    function syncCoordinatesAndAddress(delay = 500) {
        const lat = normalizeCoordinate(latInput);
        const lng = normalizeCoordinate(lngInput);
        if (lat === null || lng === null || lat < -90 || lat > 90 || lng < -180 || lng > 180) return;
        setMapPoint(lat, lng);
        clearTimeout(reverseAddressTimer);
        reverseAddressTimer = setTimeout(() => reverseAddress(lat, lng), delay);
    }

    function initMap() {
        if (!window.L) return;
        if (!map) {
            map = L.map('locationMap', {
                minZoom: 8,
                maxZoom: 19,
                zoomDelta: 0.5,
                zoomSnap: 0.5,
                wheelPxPerZoomLevel: 100
            }).setView([-12.0464, -77.0428], 14);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; OpenStreetMap'
            }).addTo(map);
            map.on('click', (event) => {
                const lat = Number(event.latlng.lat.toFixed(8));
                const lng = Number(event.latlng.lng.toFixed(8));
                latInput.value = lat;
                lngInput.value = lng;
                addressInput.value = '';
                setMapPoint(lat, lng);
                reverseAddress(lat, lng);
            });
        }
        setTimeout(() => {
            map.invalidateSize();
            const lat = Number(latInput.value || -12.0464);
            const lng = Number(lngInput.value || -77.0428);
            setMapPoint(lat, lng, true);
        }, 250);
    }

    function openLocationModal(data = {}) {
        form.reset();
        form.classList.remove('was-validated');
        document.getElementById('locationId').value = data.id || '';
        document.getElementById('locationName').value = data.name || '';
        latInput.value = data.latitude || '';
        lngInput.value = data.longitude || '';
        addressInput.value = data.address || '';
        if (referenceInput) referenceInput.value = data.reference || '';
        radius.value = data.radius || '100';
        updateRadiusLabel();
        document.getElementById('locationModalTitle').textContent = data.id ? 'Editar lugar de marcación' : 'Nuevo lugar de marcación';
        modal.show();
        initMap();
    }

    document.getElementById('newLocationBtn')?.addEventListener('click', () => openLocationModal());
    locationsTable?.addEventListener('click', (event) => {
        const button = event.target.closest('.js-edit-location');
        if (!button || !locationsTable.contains(button)) return;
        event.preventDefault();
        openLocationModal(button.dataset);
    });

    radius?.addEventListener('input', () => {
        updateRadiusLabel();
        const lat = normalizeCoordinate(latInput);
        const lng = normalizeCoordinate(lngInput);
        const center = lat !== null && lng !== null ? { lat, lng } : (map?.getCenter() || { lat: -12.0464, lng: -77.0428 });
        setMapPoint(center.lat, center.lng, false, true);
    });
    [latInput, lngInput].forEach((input) => {
        input?.addEventListener('input', () => syncCoordinatesAndAddress(650));
        input?.addEventListener('change', () => syncCoordinatesAndAddress(0));
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        normalizeCoordinate(latInput);
        normalizeCoordinate(lngInput);
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_punto_marcacion.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar el punto.', 'warning');
            return;
        }
        window.location.reload();
    });

    async function changeLocationVisibility(button, action) {
        const restoring = action === 'restore';
        const name = button.dataset.name || 'este lugar';
        const confirmation = await Swal.fire({
            icon: restoring ? 'question' : 'warning',
            title: restoring ? '¿Restaurar lugar?' : '¿Ocultar lugar?',
            text: restoring
                ? `${name} volverá a estar disponible en Control de asistencia.`
                : `${name} dejará de aparecer para marcar asistencia. Sus asignaciones, marcaciones, programaciones, fotos e historial no se eliminarán.`,
            showCancelButton: true,
            confirmButtonText: restoring ? 'Sí, restaurar' : 'Sí, ocultar',
            cancelButtonText: 'Cancelar',
            confirmButtonColor: restoring ? '#198754' : '#d99a00'
        });
        if (!confirmation.isConfirmed) return;

        const body = new FormData();
        body.append('csrf_token', csrf);
        body.append('id', button.dataset.id || '');
        body.append('action', action);
        button.disabled = true;
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/cambiar_visibilidad_punto_marcacion.php`, {
                method: 'POST', body, headers: { Accept: 'application/json' }
            });
            const raw = await response.text();
            let data;
            try { data = JSON.parse(raw); }
            catch (_) { throw new Error('El servidor devolvió una respuesta inválida.'); }
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo actualizar el lugar.');
            await Swal.fire(restoring ? 'Lugar restaurado' : 'Lugar ocultado', data.message, 'success');
            window.location.reload();
        } catch (error) {
            await Swal.fire('No se pudo completar', error.message || 'Inténtelo nuevamente.', 'warning');
            button.disabled = false;
        }
    }

    locationsTable?.addEventListener('click', (event) => {
        const hideButton = event.target.closest('.js-hide-location');
        const restoreButton = event.target.closest('.js-restore-location');
        const button = hideButton || restoreButton;
        if (!button || !locationsTable.contains(button)) return;
        event.preventDefault();
        changeLocationVisibility(button, hideButton ? 'hide' : 'restore');
    });
    locationsTable?.addEventListener('click', async (event) => {
        const button = event.target.closest('.js-delete-location');
        if (!button || !locationsTable.contains(button)) return;
        event.preventDefault();
            button.disabled = true;
            try {
                const impactResponse = await fetch(`${BASE_URL}/servicios/control_personal/impacto_eliminar_punto_marcacion.php?id=${encodeURIComponent(button.dataset.id || '')}&_=${Date.now()}`, {
                    cache: 'no-store', headers: { Accept: 'application/json' }
                });
                const impactRaw = await impactResponse.text();
                let impact;
                try { impact = JSON.parse(impactRaw); }
                catch (_) { throw new Error('No se pudo obtener el impacto de la eliminación.'); }
                if (!impactResponse.ok || !impact.ok) throw new Error(impact.message || 'No se pudo obtener el impacto.');

                const counts = impact.counts || {};
                const rows = [
                    ['Asignaciones', counts.assignments], ['Marcaciones', counts.marks],
                    ['Fotos de marcación y evidencias', counts.photos], ['Programaciones especiales o recorridos de trabajo', counts.programs],
                    ['Lugares adicionales programados', counts.program_stops], ['Desplazamientos laborales', counts.trips],
                    ['Lugares registrados durante desplazamientos', counts.trip_stops], ['Trabajos finalizados', counts.completions],
                    ['Correcciones manuales de asistencia', counts.adjustments], ['Configuraciones realizadas desde Calendario laboral', counts.overrides],
                    ['Trabajadores autorizados', counts.personnel]
                ].filter(([, count]) => Number(count || 0) > 0);
                const impactHtml = rows.length
                    ? `<div class="text-start"><p class="mb-2">Se eliminarán definitivamente:</p><ul class="mb-3">${rows.map(([label,count]) => `<li><strong>${Number(count)}</strong> ${escapeHtml(label)}</li>`).join('')}</ul><div class="alert alert-danger mb-0"><strong>Esta acción no se puede deshacer.</strong> Los reportes e historiales perderán estos registros.</div></div>`
                    : '<div class="alert alert-warning mb-0">El lugar no tiene registros relacionados, pero su eliminación será definitiva.</div>';

                const confirmation = await Swal.fire({
                    icon: 'error',
                    title: `Eliminar ${escapeHtml(impact.location?.name || 'lugar')}`,
                    html: impactHtml,
                    input: 'text',
                    inputLabel: 'Escriba ELIMINAR para confirmar',
                    inputPlaceholder: 'ELIMINAR',
                    showCancelButton: true,
                    confirmButtonText: 'Eliminar definitivamente',
                    cancelButtonText: 'Cancelar',
                    confirmButtonColor: '#dc3545',
                    preConfirm: (value) => {
                        if (String(value || '').trim().toUpperCase() !== 'ELIMINAR') {
                            Swal.showValidationMessage('Debe escribir ELIMINAR exactamente.');
                            return false;
                        }
                        return value;
                    }
                });
                if (!confirmation.isConfirmed) return;

                const body = new FormData();
                body.append('csrf_token', csrf);
                body.append('id', button.dataset.id || '');
                body.append('confirmation', 'ELIMINAR');
                const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_punto_marcacion.php`, {
                    method: 'POST', body, headers: { Accept: 'application/json' }
                });
                const raw = await response.text();
                let data;
                try { data = JSON.parse(raw); }
                catch (_) { throw new Error('El servidor devolvió una respuesta inválida.'); }
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el lugar.');
                await Swal.fire('Eliminación completada', data.message, 'success');
                window.location.reload();
            } catch (error) {
                await Swal.fire('No se pudo eliminar', error.message || 'Inténtelo nuevamente.', 'warning');
            } finally {
                button.disabled = false;
            }
    });
}

function initControlPersonalAssignments() {
    const form = document.getElementById('assignmentForm');
    if (!form) return;

    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('assignmentModal'));
    const scopeField = document.getElementById('assignmentScopeType');
    const workerField = document.getElementById('assignmentWorkerId');
    const workerFieldBox = document.getElementById('assignmentWorkerField');
    const workersFieldBox = document.getElementById('assignmentWorkersField');
    const workerChecks = Array.from(document.querySelectorAll('.assignment-worker-check'));
    const selectAllWorkers = document.getElementById('assignmentSelectAllWorkers');
    const workerSearch = document.getElementById('assignmentWorkerSearch');
    const workersError = document.getElementById('assignmentWorkersError');
    const availabilitySummary = document.getElementById('assignmentAvailabilitySummary');
    const availabilityTitle = document.getElementById('assignmentAvailabilityTitle');
    const availabilityDetail = document.getElementById('assignmentAvailabilityDetail');
    const availableWorkersBtn = document.getElementById('assignmentAvailableWorkersBtn');
    const conflictField = document.getElementById('assignmentConflictField');
    const conflictHeading = document.getElementById('assignmentConflictHeading');
    const conflictPolicy = document.getElementById('assignmentConflictPolicy');
    const conflictChoices = Array.from(document.querySelectorAll('input[name="assignment_conflict_choice"]'));
    const skipDetail = document.getElementById('assignmentSkipDetail');
    const replaceDetail = document.getElementById('assignmentReplaceDetail');
    const dayTypeField = document.getElementById('assignmentDayType');
    const dayTypeOnlyFields = ['assignmentLocationId', 'assignmentScheduleId', 'assignmentProjectId',
        'assignmentLaborRegime', 'assignmentActivity', 'assignmentInstructions']
        .map((id) => document.getElementById(id)).filter(Boolean);
    const activeAssignmentPeriods = Array.isArray(window.assignmentActivePeriods) ? window.assignmentActivePeriods : [];
    const workerDirectory = new Map(workerChecks.map((check) => {
        const option = check.closest('.assignment-worker-option');
        return [Number(check.value), {
            id: Number(check.value),
            name: option?.dataset.name || 'Trabajador',
            document: option?.dataset.document || 'Sin documento',
            company: option?.dataset.company || 'Sin empresa registrada'
        }];
    }));
    let availableWorkers = [];
    const validFrom = document.getElementById('assignmentValidFrom');
    const validUntil = document.getElementById('assignmentValidUntil');
    const noEnd = document.getElementById('assignmentNoEnd');
    const groupSearch = document.getElementById('assignmentGroupSearch');
    const assignmentGroups = Array.from(document.querySelectorAll('.assignment-group'));
    const assignmentSearchEmpty = document.getElementById('assignmentSearchEmpty');
    let dayTypeChoiceTouched = false;

    function syncConflictChoice(value = 'skip') {
        if (conflictPolicy) conflictPolicy.value = value;
        conflictChoices.forEach((choice) => { choice.checked = choice.value === value; });
        const dayTypeOnly = value === 'day_type_only';
        dayTypeOnlyFields.forEach((field) => {
            field.disabled = dayTypeOnly;
            field.closest('.col-md-6, .col-md-12, .col-12')?.classList.toggle('d-none', dayTypeOnly);
        });
        if (noEnd) {
            if (dayTypeOnly && noEnd.checked) {
                noEnd.checked = false;
                if (!validUntil.value) validUntil.value = validFrom.value;
                syncNoEnd();
            }
            noEnd.disabled = dayTypeOnly;
        }
        document.querySelectorAll('#assignmentModal .js-validity-preset').forEach((button) => {
            button.disabled = dayTypeOnly;
        });
    }

    conflictChoices.forEach((choice) => choice.addEventListener('change', () => {
        if (choice.checked) {
            dayTypeChoiceTouched = true;
            if (choice.value === 'day_type_only' && dayTypeField) dayTypeField.value = 'extra';
            syncConflictChoice(choice.value);
            refreshConflictVisibility();
        }
    }));
    syncConflictChoice();

    function refreshConflictVisibility() {
        if (!conflictField || document.getElementById('assignmentId')?.value) return;
        const scope = scopeField?.value || 'all';
        const allWorkerIds = workerChecks.map((check) => Number(check.value)).filter(Boolean);
        const selectedIds = scope === 'worker'
            ? [Number(workerField?.value || 0)].filter(Boolean)
            : (scope === 'selected'
                ? workerChecks.filter((check) => check.checked).map((check) => Number(check.value))
                : allWorkerIds);
        const awaitingSelection = scope !== 'all' && selectedIds.length === 0;
        const targetIds = [...new Set(awaitingSelection ? allWorkerIds : selectedIds)];
        if (targetIds.length === 0) {
            availableWorkers = [];
            availabilitySummary?.classList.add('d-none');
            conflictField.classList.add('d-none');
            syncConflictChoice('skip');
            return;
        }
        const rangeStart = validFrom?.value || localDateValue();
        const rangeEnd = noEnd?.checked ? '9999-12-31' : (validUntil?.value || rangeStart);
        const conflictingWorkers = new Set();

        activeAssignmentPeriods.forEach((assignment) => {
            const workerId = Number(assignment.worker_id || 0);
            if (!targetIds.includes(workerId)) return;
            const currentEnd = assignment.valid_until || '9999-12-31';
            if (assignment.valid_from <= rangeEnd && currentEnd >= rangeStart) conflictingWorkers.add(workerId);
        });

        const hasConflicts = conflictingWorkers.size > 0;
        const availableCount = Math.max(0, targetIds.length - conflictingWorkers.size);
        const canChangeExistingDayType = scope === 'selected' && availableCount === 0 && hasConflicts && !awaitingSelection;
        conflictField.querySelector('.is-day-type')?.classList.toggle('d-none', !canChangeExistingDayType);
        if (conflictPolicy?.value === 'day_type_only'
            && (!canChangeExistingDayType || dayTypeField?.value === 'regular')) {
            dayTypeChoiceTouched = false;
            syncConflictChoice('skip');
        }
        availableWorkers = targetIds.filter((workerId) => !conflictingWorkers.has(workerId)).map((workerId) => workerDirectory.get(workerId)).filter(Boolean);
        availabilitySummary?.classList.remove('d-none');
        const availabilityCard = availabilitySummary?.querySelector('.assignment-availability-card');
        availabilityCard?.classList.toggle('has-conflicts', hasConflicts && availableCount > 0);
        availabilityCard?.classList.toggle('none-available', availableCount === 0);
        availableWorkersBtn?.classList.toggle('d-none', availableCount === 0);
        if (availabilityTitle) {
            availabilityTitle.textContent = awaitingSelection && availableCount > 0
                ? `${availableCount} ${availableCount === 1 ? 'trabajador disponible' : 'trabajadores disponibles'} para seleccionar`
                : availableCount === 0
                ? 'No hay personal disponible para esta vigencia'
                : `${availableCount} ${availableCount === 1 ? 'trabajador disponible' : 'trabajadores disponibles'} para asignar`;
        }
        if (availabilityDetail) {
            const targetLabel = targetIds.length === 1 ? 'trabajador' : 'trabajadores';
            availabilityDetail.textContent = awaitingSelection
                ? 'Consulta la lista y luego selecciona el personal que deseas asignar.'
                : hasConflicts
                ? `De ${targetIds.length} ${targetLabel}, ${conflictingWorkers.size} ya ${conflictingWorkers.size === 1 ? 'tiene' : 'tienen'} una asignación.`
                : `${targetIds.length === 1 ? 'El' : 'Los'} ${targetIds.length} ${targetLabel} ${targetIds.length === 1 ? 'puede' : 'pueden'} recibir esta asignación.`;
        }
        conflictField.classList.toggle('d-none', awaitingSelection || !hasConflicts);
        if (awaitingSelection || !hasConflicts) syncConflictChoice('skip');
        else if (!dayTypeChoiceTouched && scope === 'selected' && dayTypeField?.value === 'extra'
            && availableCount === 0 && conflictPolicy?.value === 'skip') {
            syncConflictChoice('day_type_only');
        }
        if (conflictPolicy?.value === 'day_type_only') {
            if (availabilityTitle) availabilityTitle.textContent = `${conflictingWorkers.size} ${conflictingWorkers.size === 1 ? 'trabajador con asignación' : 'trabajadores con asignación'}`;
            if (availabilityDetail) availabilityDetail.textContent = 'Se cambiará solo el tipo de día en las fechas elegidas.';
        }
        availabilityCard?.classList.toggle('day-type-mode', conflictPolicy?.value === 'day_type_only');
        if (conflictHeading && hasConflicts && !awaitingSelection) {
            const count = conflictingWorkers.size;
            conflictHeading.textContent = count === 1
                ? '1 trabajador ya tiene asignación'
                : `${count} trabajadores ya tienen asignación`;
        }
        if (skipDetail) skipDetail.textContent = `${availableCount} ${availableCount === 1 ? 'recibirá' : 'recibirán'} la nueva; ${conflictingWorkers.size} ${conflictingWorkers.size === 1 ? 'conservará' : 'conservarán'} la actual.`;
        if (replaceDetail) replaceDetail.textContent = `${targetIds.length === 1 ? 'El' : 'Los'} ${targetIds.length} ${targetIds.length === 1 ? 'trabajador recibirá' : 'trabajadores recibirán'} la nueva asignación.`;
    }

    availableWorkersBtn?.addEventListener('click', () => {
        if (!availableWorkers.length) return;
        const rows = availableWorkers.map((worker) => `
            <div class="assignment-available-worker">
                <span><i class="fa-solid fa-user-check"></i></span>
                <div><strong>${escapeHtml(worker.name)}</strong><small>${escapeHtml(worker.document)} · ${escapeHtml(worker.company)}</small></div>
            </div>
        `).join('');
        Swal.fire({
            title: `${availableWorkers.length} ${availableWorkers.length === 1 ? 'trabajador disponible' : 'trabajadores disponibles'}`,
            html: `<div class="assignment-available-workers-list">${rows}</div>`,
            icon: 'success',
            width: 560,
            confirmButtonText: 'Cerrar'
        });
    });

    groupSearch?.addEventListener('input', () => {
        const query = normalizarTexto(groupSearch.value);
        let visibleGroups = 0;

        assignmentGroups.forEach((group) => {
            const rows = Array.from(group.querySelectorAll('.assignment-member-row'));
            const matchesGroup = query !== '' && normalizarTexto(group.dataset.groupSearch || '').includes(query);
            let visibleRows = 0;

            rows.forEach((row) => {
                const matchesRow = query === '' || matchesGroup || normalizarTexto(row.dataset.search || '').includes(query);
                row.classList.toggle('d-none', !matchesRow);
                if (matchesRow) visibleRows++;
            });

            const matches = query === '' || matchesGroup || visibleRows > 0;
            group.classList.toggle('d-none', !matches);
            if (matches) visibleGroups++;

            const bulkbar = group.querySelector('.assignment-group-bulkbar');
            bulkbar?.classList.toggle('d-none', query !== '' && !matchesGroup);

            const count = group.querySelector('.assignment-group-count');
            if (count) {
                const shown = query === '' || matchesGroup ? rows.length : visibleRows;
                count.innerHTML = `<b>${shown}</b> ${shown === 1 ? 'trabajador' : 'trabajadores'}`;
            }

            if (query && matches) {
                const body = group.querySelector('.collapse');
                if (body) bootstrap.Collapse.getOrCreateInstance(body, { toggle: false }).show();
            }
        });

        assignmentSearchEmpty?.classList.toggle('d-none', visibleGroups > 0 || query === '');
    });
    document.getElementById('expandAssignmentGroups')?.addEventListener('click', () => {
        assignmentGroups.filter((group) => !group.classList.contains('d-none')).forEach((group) => {
            const body = group.querySelector('.collapse');
            if (body) bootstrap.Collapse.getOrCreateInstance(body, { toggle: false }).show();
        });
    });
    document.getElementById('collapseAssignmentGroups')?.addEventListener('click', () => {
        assignmentGroups.forEach((group) => {
            const body = group.querySelector('.collapse');
            if (body) bootstrap.Collapse.getOrCreateInstance(body, { toggle: false }).hide();
        });
    });

    const assignmentCalendarElement = document.getElementById('assignmentCalendar');
    const assignmentCalendarModalElement = document.getElementById('assignmentCalendarModal');
    const assignmentCalendarModal = assignmentCalendarModalElement
        ? bootstrap.Modal.getOrCreateInstance(assignmentCalendarModalElement)
        : null;
    const assignmentCalendarContext = document.getElementById('assignmentCalendarContext');
    const journeyDetailModalElement = document.getElementById('journeyDateDetailModal');
    const journeyDetailModal = journeyDetailModalElement ? bootstrap.Modal.getOrCreateInstance(journeyDetailModalElement) : null;
    const journeyDetailForm = document.getElementById('journeyDateDetailForm');
    const resetJourneyDetail = document.getElementById('resetJourneyDateDetail');
    let assignmentCalendar = null;
    let assignmentCalendarWorkerId = '';

    function openJourneyDateDetail(event) {
        const props = event.extendedProps || {};
        if (!['regular', 'program', 'route'].includes(props.kind) || !props.assignmentId || !props.date) return;
        journeyDetailForm?.reset();
        journeyDetailForm?.classList.remove('was-validated');
        document.getElementById('journeyDetailAssignmentId').value = props.assignmentId;
        document.getElementById('journeyDetailDate').value = props.date;
        document.getElementById('journeyDetailWorker').value = props.worker || '';
        document.getElementById('journeyDetailLocation').value = props.location || '';
        document.getElementById('journeyDetailSchedule').value = `${props.entry || '--:--'} - ${props.exit || '--:--'} · ${props.schedule || ''}`;
        document.getElementById('journeyDetailDateLabel').value = new Date(`${props.date}T12:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
        document.getElementById('journeyDetailActivity').value = props.activity || '';
        document.getElementById('journeyDetailInstructions').value = props.instructions || '';
        const unifiedSummary = document.getElementById('journeyUnifiedSummary');
        const routeStops = Array.isArray(props.stops) ? props.stops : [];
        if (unifiedSummary) {
            const places = [{ destination: props.location || '-', activity: props.activity || '', initial: true }, ...routeStops];
            unifiedSummary.innerHTML = `<div class="journey-unified-schedule">
                <span><i class="fa-regular fa-clock"></i>Jornada laboral</span>
                <strong>${escapeHtml(props.entry || '--:--')} - ${escapeHtml(props.exit || '--:--')}</strong>
                <small>${escapeHtml(props.schedule || '')}</small>
            </div><div class="journey-unified-route">
                <div class="journey-unified-route-title"><i class="fa-solid fa-route"></i>${routeStops.length ? 'Lugares programados' : 'Lugar de la jornada'}</div>
                <div class="journey-unified-places">${places.map((place, index) => {
                    const activity = String(place.activity || '').trim();
                    const estimated = String(place.estimatedTime || '').trim();
                    const content = `<span class="journey-unified-place-number">${index + 1}</span><span><strong>${escapeHtml(place.destination || '-')}</strong>${activity ? `<small>${escapeHtml(activity)}</small>` : ''}${estimated ? `<small><i class="fa-regular fa-clock"></i> Llegada estimada: ${escapeHtml(estimated)}</small>` : ''}</span><i class="fa-solid fa-pen journey-unified-edit-icon"></i>`;
                    return place.initial
                        ? `<button class="journey-unified-place" type="button" data-edit-initial-place>${content}</button>`
                        : `<a class="journey-unified-place" href="${BASE_URL}/modulos/control_personal/programacion_personal.php?worker_id=${encodeURIComponent(props.workerId || '')}#recorridos-trabajo" title="Editar recorrido">${content}</a>`;
                }).join('')}</div>
            </div>`;
            unifiedSummary.classList.remove('d-none');
            unifiedSummary.querySelector('[data-edit-initial-place]')?.addEventListener('click', () => {
                const activityField = document.getElementById('journeyDetailActivity');
                activityField?.focus();
                activityField?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                activityField?.classList.add('is-editing-highlight');
                window.setTimeout(() => activityField?.classList.remove('is-editing-highlight'), 1200);
            });
        }
        const context = document.getElementById('journeyDateDetailContext');
        if (context) context.textContent = `Personalización exclusiva del ${document.getElementById('journeyDetailDateLabel').value}`;
        resetJourneyDetail?.classList.toggle('d-none', !props.customized);
        journeyDetailModal?.show();
    }

    function ensureAssignmentCalendar() {
        if (assignmentCalendar || !assignmentCalendarElement || !window.FullCalendar) return;
        assignmentCalendar = new FullCalendar.Calendar(assignmentCalendarElement, {
            locale: 'es',
            initialView: 'dayGridMonth',
            firstDay: 1,
            height: 'auto',
            dayMaxEvents: 3,
            headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,listMonth' },
            buttonText: { today: 'Hoy', month: 'Mes', list: 'Lista' },
            events(info, success, failure) {
                const url = new URL(`${BASE_URL}/servicios/control_personal/listar_calendario_jornadas.php`);
                url.searchParams.set('start', info.startStr.slice(0, 10));
                url.searchParams.set('end', info.endStr.slice(0, 10));
                url.searchParams.set('worker_id', assignmentCalendarWorkerId);
                fetch(url, { cache: 'no-store' })
                    .then((response) => response.json().then((data) => ({ response, data })))
                    .then(({ response, data }) => {
                        if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron cargar las jornadas.');
                        success(data.events || []);
                    })
                    .catch(failure);
            },
            eventDidMount(info) {
                info.el.title = info.event.title || 'Jornada programada';
            },
            eventClick(info) { openJourneyDateDetail(info.event); }
        });
        assignmentCalendar.render();
    }

    document.querySelectorAll('.js-assignment-calendar').forEach((button) => {
        button.addEventListener('click', () => {
            assignmentCalendarWorkerId = button.dataset.workerId || '';
            if (assignmentCalendarContext) {
                assignmentCalendarContext.textContent = `${button.dataset.workerName || 'Trabajador'} · Todas sus asignaciones y jornadas`;
            }
            assignmentCalendarModal?.show();
        });
    });
    assignmentCalendarModalElement?.addEventListener('shown.bs.modal', () => {
        ensureAssignmentCalendar();
        assignmentCalendar?.refetchEvents();
        window.setTimeout(() => assignmentCalendar?.updateSize(), 80);
    });

    journeyDetailModalElement?.addEventListener('shown.bs.modal', () => {
        journeyDetailModalElement.style.zIndex = '1070';
        const backdrops = document.querySelectorAll('.modal-backdrop');
        if (backdrops.length) backdrops[backdrops.length - 1].style.zIndex = '1065';
    });
    journeyDetailModalElement?.addEventListener('hidden.bs.modal', () => {
        if (assignmentCalendarModalElement?.classList.contains('show')) document.body.classList.add('modal-open');
    });
    journeyDetailForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!journeyDetailForm.checkValidity()) return journeyDetailForm.classList.add('was-validated');
        try {
            const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_detalle_jornada.php`, { method: 'POST', body: new FormData(journeyDetailForm) });
            const rawResponse = await response.text();
            let data;
            try {
                data = JSON.parse(rawResponse);
            } catch (error) {
                throw new Error('El servidor no pudo procesar la solicitud.');
            }
            if (!response.ok || !data.ok) throw new Error(data.message || 'Revise los datos ingresados.');
            journeyDetailModal?.hide();
            assignmentCalendar?.refetchEvents();
            await Swal.fire('Jornada actualizada', data.message, 'success');
        } catch (error) {
            await Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
        }
    });
    resetJourneyDetail?.addEventListener('click', async () => {
        const confirmation = await Swal.fire({ icon: 'question', title: '¿Restablecer esta jornada?', text: 'Volverá a utilizar la actividad y las indicaciones definidas en la asignación.', showCancelButton: true, confirmButtonText: 'Sí, restablecer', cancelButtonText: 'Cancelar' });
        if (!confirmation.isConfirmed) return;
        const body = new FormData(journeyDetailForm);
        body.set('action', 'reset');
        const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_detalle_jornada.php`, { method: 'POST', body });
        const data = await response.json();
        if (!response.ok || !data.ok) return Swal.fire('No se pudo restablecer', data.message || 'Inténtelo nuevamente.', 'warning');
        journeyDetailModal?.hide();
        assignmentCalendar?.refetchEvents();
        await Swal.fire('Valores restablecidos', data.message, 'success');
    });

    const groupValidityForm = document.getElementById('groupValidityForm');
    const groupValidityModalElement = document.getElementById('groupValidityModal');
    const groupValidityModal = groupValidityModalElement
        ? bootstrap.Modal.getOrCreateInstance(groupValidityModalElement)
        : null;
    const groupValidityIds = document.getElementById('groupValidityAssignmentIds');
    const groupValidityContext = document.getElementById('groupValidityContext');
    const groupValidFrom = document.getElementById('groupValidFrom');
    const groupValidUntil = document.getElementById('groupValidUntil');
    const groupNoEnd = document.getElementById('groupNoEnd');
    let groupValidityCount = 0;

    function syncGroupNoEnd() {
        if (!groupValidUntil || !groupNoEnd) return;
        groupValidUntil.disabled = groupNoEnd.checked;
        groupValidUntil.required = !groupNoEnd.checked;
        if (groupNoEnd.checked) groupValidUntil.value = '';
    }
    groupNoEnd?.addEventListener('change', syncGroupNoEnd);
    document.querySelectorAll('.js-group-validity').forEach((button) => {
        button.addEventListener('click', () => {
            groupValidityForm?.reset();
            groupValidityForm?.classList.remove('was-validated');
            groupValidityCount = Number(button.dataset.count || 0);
            if (groupValidityIds) groupValidityIds.value = button.dataset.assignmentIds || '';
            if (groupValidityContext) {
                const mixedLabel = button.dataset.uniform === '1' ? '' : ' · Vigencias actuales diferentes';
                groupValidityContext.textContent = `${button.dataset.location || 'Lugar'} · ${button.dataset.schedule || 'Horario'} · ${groupValidityCount} trabajador(es)${mixedLabel}`;
            }
            if (groupValidFrom) groupValidFrom.value = button.dataset.validFrom || '';
            if (groupValidUntil) groupValidUntil.value = button.dataset.validUntil || '';
            if (groupNoEnd) groupNoEnd.checked = button.dataset.uniform === '1' && Boolean(button.dataset.validFrom) && !button.dataset.validUntil;
            syncGroupNoEnd();
            groupValidityModal?.show();
        });
    });
    groupValidityForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!groupValidityForm.checkValidity()) {
            groupValidityForm.classList.add('was-validated');
            return;
        }
        const confirmation = await Swal.fire({
            icon: 'question',
            title: '¿Actualizar la vigencia del grupo?',
            text: `El nuevo periodo se aplicará a ${groupValidityCount} trabajador(es). Sus marcaciones e historial se conservarán.`,
            showCancelButton: true,
            confirmButtonText: 'Sí, aplicar',
            cancelButtonText: 'Cancelar'
        });
        if (!confirmation.isConfirmed) return;
        const response = await fetch(`${BASE_URL}/servicios/control_personal/actualizar_vigencia_asignaciones.php`, {
            method: 'POST', body: new FormData(groupValidityForm)
        });
        const data = await response.json();
        if (!response.ok || !data.ok) {
            Swal.fire('No se pudo actualizar', data.message || 'Revise el periodo seleccionado.', 'warning');
            return;
        }
        await Swal.fire('Vigencia actualizada', data.message || 'El periodo se aplicó correctamente.', 'success');
        window.location.reload();
    });

    const localIsoDate = (date) => {
        const offset = date.getTimezoneOffset();
        return new Date(date.getTime() - offset * 60000).toISOString().slice(0, 10);
    };
    function setValidityDefaults() {
        const start = new Date();
        validFrom.value = localIsoDate(start);
        validUntil.value = '';
        noEnd.checked = true;
        validUntil.disabled = true;
        validUntil.required = false;
    }
    function syncNoEnd() {
        validUntil.disabled = noEnd.checked;
        validUntil.required = !noEnd.checked;
        if (noEnd.checked) validUntil.value = '';
    }
    noEnd?.addEventListener('change', () => {
        if (!noEnd.checked && !validUntil.value) {
            const start = new Date(`${validFrom.value || localIsoDate(new Date())}T12:00:00`);
            validUntil.value = `${start.getFullYear()}-12-31`;
        }
        syncNoEnd();
    });
    const validityPresetButtons = Array.from(document.querySelectorAll('.js-validity-preset'));
    function selectValidityPreset(selectedButton) {
        validityPresetButtons.forEach((presetButton) => {
            const isSelected = presetButton === selectedButton;
            presetButton.classList.toggle('btn-primary', isSelected);
            presetButton.classList.toggle('btn-outline-primary', !isSelected);
            presetButton.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        });
    }
    function getValidityPresetEnd(startValue, preset) {
        if (!startValue) return '';
        const start = new Date(`${startValue}T12:00:00`);
        if (Number.isNaN(start.getTime())) return '';
        let end = new Date(start);
        if (preset === 'month') end = new Date(start.getFullYear(), start.getMonth() + 1, 0, 12);
        if (preset === 'year') end = new Date(start.getFullYear(), 11, 31, 12);
        if (preset === '6months') { end.setMonth(end.getMonth() + 6); end.setDate(end.getDate() - 1); }
        if (preset === '1year') { end.setFullYear(end.getFullYear() + 1); end.setDate(end.getDate() - 1); }
        if (preset === '2years') { end.setFullYear(end.getFullYear() + 2); end.setDate(end.getDate() - 1); }
        return localIsoDate(end);
    }
    function syncValidityPresetFromDates() {
        if (noEnd?.checked || !validFrom?.value || !validUntil?.value) {
            selectValidityPreset(null);
            return;
        }
        const matchingButton = validityPresetButtons.find((button) => (
            getValidityPresetEnd(validFrom.value, button.dataset.preset) === validUntil.value
        ));
        selectValidityPreset(matchingButton || null);
    }
    validityPresetButtons.forEach((button) => button.addEventListener('click', () => {
        const startValue = validFrom.value || localIsoDate(new Date());
        noEnd.checked = false;
        validUntil.value = getValidityPresetEnd(startValue, button.dataset.preset);
        syncNoEnd();
        selectValidityPreset(button);
        refreshConflictVisibility();
    }));
    validFrom?.addEventListener('input', () => { syncValidityPresetFromDates(); refreshConflictVisibility(); });
    validUntil?.addEventListener('input', () => { syncValidityPresetFromDates(); refreshConflictVisibility(); });
    noEnd?.addEventListener('change', () => { syncValidityPresetFromDates(); refreshConflictVisibility(); });

    function syncAssignmentScope() {
        const isWorker = scopeField.value === 'worker';
        const isSelected = scopeField.value === 'selected';
        workerFieldBox?.classList.toggle('d-none', !isWorker);
        workersFieldBox?.classList.toggle('d-none', !isSelected);
        workerField.disabled = !isWorker;
        workerField.required = isWorker;
        workerChecks.forEach((check) => {
            check.disabled = !isSelected;
        });
        workersError?.classList.add('d-none');
        refreshConflictVisibility();
    }

    function updateAssignmentSelectAll() {
        const visibleChecks = workerChecks.filter((check) => !check.closest('.assignment-worker-option')?.classList.contains('d-none'));
        selectAllWorkers.checked = visibleChecks.length > 0 && visibleChecks.every((check) => check.checked);
        selectAllWorkers.indeterminate = visibleChecks.some((check) => check.checked) && !selectAllWorkers.checked;
    }

    scopeField.addEventListener('change', syncAssignmentScope);
    selectAllWorkers?.addEventListener('change', () => {
        workerChecks.forEach((check) => {
            if (!check.closest('.assignment-worker-option')?.classList.contains('d-none')) {
                check.checked = selectAllWorkers.checked;
            }
        });
        workersError?.classList.add('d-none');
        refreshConflictVisibility();
    });
    workerChecks.forEach((check) => check.addEventListener('change', () => {
        updateAssignmentSelectAll();
        workersError?.classList.add('d-none');
        refreshConflictVisibility();
    }));
    workerField?.addEventListener('change', refreshConflictVisibility);
    dayTypeField?.addEventListener('change', refreshConflictVisibility);
    workerSearch?.addEventListener('input', () => {
        const query = normalizarTexto(workerSearch.value);
        document.querySelectorAll('.assignment-worker-option').forEach((option) => {
            option.classList.toggle('d-none', query !== '' && !normalizarTexto(option.dataset.search).includes(query));
        });
        updateAssignmentSelectAll();
    });
    syncAssignmentScope();

    document.getElementById('newAssignmentBtn')?.addEventListener('click', () => {
        dayTypeChoiceTouched = false;
        form.reset();
        document.getElementById('assignmentProjectId').value = '';
        document.getElementById('assignmentLaborRegime').value = 'regular';
        document.getElementById('assignmentDayType').value = 'regular';
        if (window.jQuery && jQuery('#assignmentProjectId').hasClass('select2-hidden-accessible')) {
            jQuery('#assignmentProjectId').val('').trigger('change');
        }
        setValidityDefaults();
        selectValidityPreset(null);
        if (window.jQuery && jQuery(workerField).hasClass('select2-hidden-accessible')) {
            jQuery(workerField).val('').trigger('change');
        }
        form.classList.remove('was-validated');
        document.getElementById('assignmentId').value = '';
        scopeField.disabled = false;
        scopeField.value = 'all';
        syncConflictChoice('skip');
        conflictField?.classList.add('d-none');
        workerChecks.forEach((check) => { check.checked = false; });
        if (selectAllWorkers) {
            selectAllWorkers.checked = false;
            selectAllWorkers.indeterminate = false;
        }
        if (workerSearch) workerSearch.value = '';
        document.querySelectorAll('.assignment-worker-option').forEach((option) => option.classList.remove('d-none'));
        syncAssignmentScope();
        refreshConflictVisibility();
        document.getElementById('assignmentModalTitle').textContent = 'Nueva asignación';
        modal.show();
    });

    document.querySelectorAll('.js-edit-assignment').forEach((button) => {
        button.addEventListener('click', () => {
            dayTypeChoiceTouched = false;
            syncConflictChoice('skip');
            form.reset();
            form.classList.remove('was-validated');
            document.getElementById('assignmentId').value = button.dataset.id || '';
            scopeField.value = 'worker';
            scopeField.disabled = true;
            conflictField?.classList.add('d-none');
            workerField.value = button.dataset.workerId || '';
            if (window.jQuery && jQuery(workerField).hasClass('select2-hidden-accessible')) {
                jQuery(workerField).val(button.dataset.workerId || '').trigger('change');
            }
            document.getElementById('assignmentLocationId').value = button.dataset.locationId || '';
            document.getElementById('assignmentScheduleId').value = button.dataset.scheduleId || '';
            document.getElementById('assignmentProjectId').value = button.dataset.projectId || '';
            document.getElementById('assignmentLaborRegime').value = button.dataset.laborRegime === '21x7' ? '21x7' : 'regular';
            document.getElementById('assignmentDayType').value = button.dataset.dayType === 'extra' ? 'extra' : 'regular';
            if (window.jQuery && jQuery('#assignmentProjectId').hasClass('select2-hidden-accessible')) {
                jQuery('#assignmentProjectId').val(button.dataset.projectId || '').trigger('change');
            }
            document.getElementById('assignmentActivity').value = button.dataset.activity || '';
            document.getElementById('assignmentInstructions').value = button.dataset.instructions || '';
            validFrom.value = button.dataset.validFrom || localIsoDate(new Date());
            validUntil.value = button.dataset.validUntil || '';
            noEnd.checked = !button.dataset.validUntil;
            syncNoEnd();
            syncValidityPresetFromDates();
            syncAssignmentScope();
            document.getElementById('assignmentModalTitle').textContent = 'Editar asignación';
            modal.show();
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!document.getElementById('assignmentId').value && scopeField.value === 'selected'
            && workerChecks.some((check) => check.checked)
            && conflictPolicy?.value === 'skip' && availableWorkers.length === 0) {
            Swal.fire('Seleccione cómo continuar',
                'El personal seleccionado ya tiene asignación. Elija «Cambiar solo el tipo de día» para modificar esas fechas o «Reemplazar asignaciones» para crear una nueva.',
                'warning');
            return;
        }
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            return;
        }
        if (!noEnd.checked && validUntil.value < validFrom.value) {
            Swal.fire('Revise la vigencia', 'La fecha de finalización no puede ser anterior a la fecha de inicio.', 'warning');
            return;
        }
        if (scopeField.value === 'selected' && !workerChecks.some((check) => check.checked)) {
            workersError?.classList.remove('d-none');
            workersFieldBox?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            return;
        }
        const isMultipleAssignment = !document.getElementById('assignmentId').value && ['all', 'selected'].includes(scopeField.value);
        if (isMultipleAssignment) {
            const selectedCount = workerChecks.filter((check) => check.checked).length;
            const willReplace = conflictPolicy?.value === 'replace';
            const dayTypeOnly = conflictPolicy?.value === 'day_type_only';
            const confirmed = await Swal.fire({
                title: dayTypeOnly ? 'Confirmar tipo de día' : (willReplace ? 'Confirmar cambio de asignaciones' : 'Confirmar asignación segura'),
                text: dayTypeOnly
                    ? `Se aplicará ${dayTypeField.value === 'extra' ? 'Día Extra' : 'Día Regular'} a las fechas elegidas. Se conservarán las asignaciones actuales.`
                    : willReplace
                    ? 'Las asignaciones activas involucradas se finalizarán y se crearán nuevas. El historial anterior permanecerá disponible.'
                    : (scopeField.value === 'all'
                        ? 'La nueva asignación se aplicará al personal disponible. Quienes ya tengan otra asignación dentro de las fechas elegidas serán omitidos sin modificar sus datos actuales.'
                        : `Se revisarán ${selectedCount} trabajador(es). La nueva asignación se aplicará solo a quienes estén disponibles en esas fechas; los demás conservarán su asignación actual.`),
                icon: willReplace ? 'warning' : 'question',
                showCancelButton: true,
                confirmButtonText: dayTypeOnly ? 'Sí, cambiar tipo de día' : (willReplace ? 'Sí, finalizar y crear' : 'Sí, asignar'),
                cancelButtonText: 'Cancelar'
            });
            if (!confirmed.isConfirmed) return;
        }
        const response = await fetch(`${BASE_URL}/servicios/control_personal/guardar_asignacion.php`, { method: 'POST', body: new FormData(form) });
        const data = await response.json();
        if (!data.ok) {
            Swal.fire('Atención', data.message || 'No se pudo guardar la asignación.', 'warning');
            return;
        }
        if (data.mode === 'day_type_only') {
            await Swal.fire('Tipo de día actualizado', data.message, 'success');
            window.location.reload();
            return;
        }

        if ((data.skipped_count || 0) > 0 && Array.isArray(data.skipped_conflicts) && data.skipped_conflicts.length > 0) {
            const requested = data.requested_assignment || {};
            const formatDateOnly = (value) => {
                if (!value) return 'Sin fecha final';
                const parts = String(value).slice(0, 10).split('-');
                return parts.length === 3 ? `${parts[2]}/${parts[1]}/${parts[0]}` : String(value);
            };
            const requestedPeriod = `${formatDateOnly(requested.valid_from)} - ${formatDateOnly(requested.valid_until)}`;
            const comparisons = data.skipped_conflicts.map((conflict) => `
                <article class="assignment-conflict-comparison">
                    <header>
                        <i class="fa-solid fa-user-clock"></i>
                        <div><strong>${escapeHtml(conflict.full_name || 'Trabajador')}</strong><small>Documento: ${escapeHtml(conflict.document_number || 'No registrado')}</small></div>
                    </header>
                    <div class="assignment-conflict-columns">
                        <section class="is-current">
                            <span class="assignment-conflict-label">Asignación que ya tiene</span>
                            <b>${escapeHtml(conflict.schedule_name || 'Sin horario')}</b>
                            <small><i class="fa-solid fa-location-dot"></i>${escapeHtml(conflict.location_name || 'Sin lugar')}</small>
                            <small><i class="fa-regular fa-calendar"></i>${formatDateOnly(conflict.valid_from)} - ${formatDateOnly(conflict.valid_until)}</small>
                            <small><i class="fa-solid fa-briefcase"></i>${escapeHtml(conflict.activity || 'Sin actividad especificada')}</small>
                        </section>
                        <span class="assignment-conflict-versus"><i class="fa-solid fa-arrow-right"></i></span>
                        <section class="is-requested">
                            <span class="assignment-conflict-label">Nueva asignación solicitada</span>
                            <b>${escapeHtml(requested.schedule_name || 'Sin horario')}</b>
                            <small><i class="fa-solid fa-location-dot"></i>${escapeHtml(requested.location_name || 'Sin lugar')}</small>
                            <small><i class="fa-regular fa-calendar"></i>${requestedPeriod}</small>
                            <small><i class="fa-solid fa-briefcase"></i>${escapeHtml(requested.activity || 'Sin actividad especificada')}</small>
                        </section>
                    </div>
                    <p><i class="fa-solid fa-circle-info"></i>No se aplicó la nueva porque ambas asignaciones coinciden dentro del periodo seleccionado.</p>
                </article>
            `).join('');
            const assignedCount = Number(data.assigned_count || 0);
            await Swal.fire({
                title: assignedCount > 0 ? 'Asignación aplicada parcialmente' : 'No se creó la nueva asignación',
                html: `<div class="assignment-conflict-summary">${assignedCount > 0
                    ? `<p><strong>${assignedCount}</strong> trabajador(es) recibieron la nueva asignación. Los siguientes no fueron modificados:</p>`
                    : '<p>El trabajador ya tiene una asignación dentro de las mismas fechas. Compare los datos:</p>'}${comparisons}</div>`,
                icon: 'info',
                width: 780,
                confirmButtonText: 'Entendido'
            });
            window.location.reload();
            return;
        }

        const details = [`${data.assigned_count || 0} asignación(es) creada(s).`];
        if ((data.skipped_count || 0) > 0) {
            details.push(`${data.skipped_count} trabajador(es) no recibieron la nueva asignación porque ya tenían otra dentro de las fechas seleccionadas; sus datos actuales no fueron modificados.`);
        }
        if ((data.replaced_count || 0) > 0) {
            details.push(`${data.replaced_count} asignación(es) anterior(es) conservada(s) en el historial.`);
        }
        await Swal.fire('Asignaciones actualizadas', details.join(' '), 'success');
        window.location.reload();
    });

    document.querySelectorAll('.js-delete-assignment').forEach((button) => {
        button.addEventListener('click', async () => {
            const confirmation = await Swal.fire({
                title: '¿Desactivar asignación?',
                text: 'Se finalizará la asignación actual conservando el horario, lugar y todas sus marcaciones. El trabajador podrá recibir una nueva asignación.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Sí, desactivar',
                cancelButtonText: 'Cancelar'
            });
            if (!confirmation.isConfirmed) return;
            const body = new FormData();
            body.append('csrf_token', csrf);
            body.append('id', button.dataset.id || '');
            const response = await fetch(`${BASE_URL}/servicios/control_personal/eliminar_asignacion.php`, { method: 'POST', body });
            const data = await response.json();
            if (data.ok) {
                await Swal.fire('Asignación desactivada', data.message || 'El historial se conservó correctamente.', 'success');
                window.location.reload();
            }
            else Swal.fire('Atención', data.message || 'No se pudo desactivar la asignación.', 'warning');
        });
    });

    const historyModalElement = document.getElementById('assignmentHistoryModal');
    const historyModal = historyModalElement ? bootstrap.Modal.getOrCreateInstance(historyModalElement) : null;
    const historyWorker = document.getElementById('assignmentHistoryWorker');
    const historyList = document.getElementById('assignmentHistoryList');
    const formatAssignmentDate = (value) => {
        if (!value) return 'No disponible';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleString('es-PE', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    };
    document.querySelectorAll('.js-assignment-history').forEach((button) => {
        button.addEventListener('click', async () => {
            if (!historyModal || !historyList) return;
            if (historyWorker) historyWorker.textContent = button.dataset.workerName || '';
            historyList.innerHTML = '<div class="text-center text-muted py-4">Cargando historial...</div>';
            historyModal.show();
            try {
                const response = await fetch(`${BASE_URL}/servicios/control_personal/listar_historial_asignaciones.php?worker_id=${encodeURIComponent(button.dataset.workerId || '')}`);
                const data = await response.json();
                if (!data.ok) throw new Error(data.message || 'No se pudo cargar el historial.');
                const rows = data.history || [];
                historyList.innerHTML = rows.length ? rows.map((row) => {
                    const todayKey = localIsoDate(new Date());
                    const enabled = Number(row.status) === 1;
                    const upcoming = enabled && row.valid_from > todayKey;
                    const active = enabled && !upcoming && (!row.valid_until || row.valid_until >= todayKey);
                    const statusLabel = active ? 'Vigente' : (upcoming ? 'Próxima' : 'Finalizada');
                    return `
                        <article class="assignment-history-item ${active ? 'is-active' : 'is-finished'}">
                            <div class="assignment-history-head">
                                <div>
                                    <strong>${escapeHtml(row.schedule_name || '-')}</strong>
                                    <span><i class="fa-solid fa-location-dot"></i> ${escapeHtml(row.location_name || '-')}</span>
                                </div>
                                <span class="assignment-history-status">${statusLabel}</span>
                            </div>
                            <div class="assignment-history-meta">
                                <span><b>Actividad:</b> ${escapeHtml(row.activity || 'Sin actividad')}</span>
                                <span><b>Vigencia:</b> ${escapeHtml(row.valid_from || '-')} ${row.valid_until ? `al ${escapeHtml(row.valid_until)}` : 'sin fecha final'}</span>
                                <span><b>Inicio:</b> ${escapeHtml(formatAssignmentDate(row.created_at))}</span>
                                <span><b>Registrada por:</b> ${escapeHtml(row.created_by || 'No disponible')}</span>
                                <span><b>Finalización:</b> ${active ? '—' : escapeHtml(formatAssignmentDate(row.deactivated_at))}</span>
                                <span><b>Desactivada por:</b> ${active ? '—' : escapeHtml(row.deactivated_by || 'No disponible')}</span>
                            </div>
                        </article>
                    `;
                }).join('') : '<div class="text-center text-muted py-4">No existen asignaciones registradas.</div>';
            } catch (error) {
                historyList.innerHTML = `<div class="alert alert-warning mb-0">${escapeHtml(error.message || 'No se pudo cargar el historial.')}</div>`;
            }
        });
    });
}
