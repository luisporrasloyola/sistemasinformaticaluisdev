'use strict';

function initQuickAttendanceMarking() {
    const quickBaseUrl = window.APP_URL || window.location.origin;
    const quickCsrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const quickEscapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (character) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'
    })[character]);
    const worker = document.getElementById('markWorkerId');
    const location = document.getElementById('markLocationSelect');
    const schedule = document.getElementById('markScheduleSelect');
    const project = document.getElementById('markProjectSelect');
    const laborRegime = document.getElementById('markLaborRegime');
    const laborCycleHint = document.getElementById('markLaborCycleHint');
    laborRegime?.addEventListener('change', () => {
        if (!laborCycleHint || !state?.labor_cycle_code) return;
        laborCycleHint.textContent = laborRegime.value === '21x7'
            ? `Continúas en el régimen 21×7. Hoy corresponde ${state.labor_cycle_code}.`
            : 'Al guardar con Regular, se interrumpirá el ciclo 21×7 desde hoy.';
    });
    const entryButton = document.getElementById('markEntryBtn');
    const exitButton = document.getElementById('markExitBtn');
    const segmentExitButton = document.getElementById('markSegmentExitBtn');
    const changeSelectionButton = document.getElementById('markChangeSelectionBtn');
    const statusPanel = document.getElementById('markStatusPanel');
    const holidayInfoButton = document.getElementById('markHolidayInfoBtn');
    const help = document.getElementById('markPermissionHelp');
    const camera = document.getElementById('markCamera');
    const canvas = document.getElementById('markCanvas');
    const cameraEmpty = document.getElementById('markCameraEmpty');
    const photoPreview = document.getElementById('markPhotoPreview');
    const mapElement = document.getElementById('markMap');
    const mapEmpty = document.getElementById('markMapEmpty');
    const marksPagination = document.getElementById('recentMarksPagination');
    if (!worker || !location || !schedule || !project || !entryButton || !exitButton || !changeSelectionButton || !camera || !canvas || !mapElement) return;

    let state = null;
    let allowedLocationCount = 0;
    let locationsLoading = false;
    let locationRequestSequence = 0;
    let activeWorkerId = String(worker.value || '').trim();
    let stream = null;
    let map = null;
    let locationMarker = null;
    let radiusCircle = null;
    let currentMarker = null;
    let editingSelection = true;
    let marksPage = 1;
    let marking = false;
    let stateLoading = false;
    let stateRequestSequence = 0;

    const selectElements = [location, schedule, project];
    const searchableSelects = new Map();
    const selectedValues = new Map();
    const searchConfig = new Map([
        [location, { placeholder: 'Buscar lugar de marcación', input: 'Escriba el nombre del lugar...', empty: 'No se encontraron lugares' }],
        [schedule, { placeholder: 'Buscar horario', input: 'Escriba el nombre del horario...', empty: 'No se encontraron horarios' }],
        [project, { placeholder: 'Buscar proyecto', input: 'Escriba el nombre del proyecto...', empty: 'No se encontraron proyectos' }]
    ]);

    if (window.jQuery && window.jQuery.fn.select2) {
        if (worker.tagName === 'SELECT' && !window.jQuery(worker).hasClass('select2-hidden-accessible')) {
            const workerSearch = window.jQuery(worker).select2({
                theme: 'bootstrap4',
                width: '100%',
                placeholder: worker.dataset.placeholder || 'Buscar trabajador',
                allowClear: true,
                minimumResultsForSearch: 0,
                language: {
                    noResults: () => 'No se encontraron trabajadores',
                    searching: () => 'Buscando...'
                }
            });
            workerSearch.on('select2:open.quickAttendance', () => {
                const searchField = document.querySelector('.select2-container--open .select2-search__field');
                if (searchField) {
                    searchField.placeholder = 'Escriba nombre, documento o empresa...';
                    searchField.focus();
                }
            });
            workerSearch.on('select2:select.quickAttendance.worker', (event) => {
                activeWorkerId = String(event.params?.data?.id || '').trim();
                worker.value = activeWorkerId;
                marksPage = 1;
                loadState(true);
            });
            workerSearch.on('select2:clear.quickAttendance.worker', () => {
                activeWorkerId = '';
                worker.value = '';
                loadState(true);
            });
        }
        selectElements.forEach((select) => {
            const config = searchConfig.get(select);
            try {
                const searchable = window.jQuery(select).select2({
                    theme: 'bootstrap4',
                    width: '100%',
                    placeholder: select.dataset.placeholder || config.placeholder,
                    allowClear: true,
                    minimumResultsForSearch: 0,
                    language: {
                        noResults: () => config.empty,
                        searching: () => 'Buscando...'
                    }
                });
                searchable.on('select2:open', () => {
                    const searchField = document.querySelector('.select2-container--open .select2-search__field');
                    if (searchField) {
                        searchField.placeholder = config.input;
                        searchField.focus();
                    }
                });
                searchable.on('select2:select.quickAttendance', (event) => {
                    const selectedId = String(event.params?.data?.id || '');
                    selectedValues.set(select, selectedId);
                    select.value = selectedId;
                    renderStatus();
                    if (select === location) updateMap();
                });
                searchable.on('select2:clear.quickAttendance', () => {
                    selectedValues.set(select, '');
                    select.value = '';
                    renderStatus();
                    if (select === location) updateMap();
                });
                searchableSelects.set(select, searchable);
            } catch (error) {
                searchableSelects.delete(select);
            }
        });
    }
    function selectedWorkerValue() {
        return String(activeWorkerId || worker.value || '').trim();
    }
    function selectValue(select) {
        const explicitValue = selectedValues.get(select);
        const jqueryValue = searchableSelects.has(select) ? searchableSelects.get(select).val() : null;
        return String(explicitValue || select.value || jqueryValue || '').trim();
    }
    function setSelect(select, value) {
        const normalizedValue = value ? String(value) : '';
        selectedValues.set(select, normalizedValue);
        select.value = normalizedValue;
        const searchable = searchableSelects.get(select);
        if (searchable) searchable.val(normalizedValue).trigger('change.select2');
    }
    function replaceLocationOptions(rows) {
        const previousValue = selectValue(location);
        location.replaceChildren(new Option('', ''));
        (Array.isArray(rows) ? rows : []).forEach((place) => {
            const option = new Option(String(place.name || ''), String(place.id || ''));
            option.dataset.latitude = String(place.latitude ?? '');
            option.dataset.longitude = String(place.longitude ?? '');
            option.dataset.radius = String(place.radius_meters || 100);
            location.add(option);
        });
        allowedLocationCount = Math.max(0, location.options.length - 1);
        const canPreserve = previousValue && Array.from(location.options).some((option) => option.value === previousValue);
        setSelect(location, canPreserve ? previousValue : '');
        updateMap();
    }
    async function loadAllowedLocations(workerId) {
        const requestId = ++locationRequestSequence;
        locationsLoading = true;
        renderStatus();
        try {
            const response = await fetch(`${quickBaseUrl}/servicios/control_personal/listar_lugares_marcacion_trabajador.php?worker_id=${encodeURIComponent(workerId)}&_=${Date.now()}`, {
                cache: 'no-store',
                headers: { Accept: 'application/json' }
            });
            const raw = await response.text();
            let data;
            try {
                data = JSON.parse(raw);
            } catch (_) {
                throw new Error(response.redirected || /<!doctype|<html/i.test(raw)
                    ? 'La sesión venció o el servidor devolvió una página de error. Actualice la página e inténtelo nuevamente.'
                    : `El servidor devolvió una respuesta inválida (HTTP ${response.status}).`);
            }
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudieron cargar los lugares autorizados.');
            if (requestId !== locationRequestSequence || selectedWorkerValue() !== String(workerId)) return false;
            replaceLocationOptions(data.locations || []);
            return true;
        } finally {
            if (requestId === locationRequestSequence) {
                locationsLoading = false;
                renderStatus();
            }
        }
    }
    function selectedLocation() {
        const locationId = selectValue(location);
        const option = Array.from(location.options).find((item) => item.value === locationId);
        if (!option?.value) return null;
        return { id:Number(option.value), name:option.textContent.trim(), latitude:Number(option.dataset.latitude), longitude:Number(option.dataset.longitude), radius:Number(option.dataset.radius || 100) };
    }
    function syncCurrentLocationOption() {
        Array.from(location.options).forEach((option) => { option.disabled = false; });
        if (state?.has_open_segment === true && editingSelection) {
            const lastEntry = [...(state.marks || [])].reverse().find((mark) => mark.mark_type === 'entrada');
            const currentOption = lastEntry
                ? Array.from(location.options).find((option) => Number(option.value) === Number(lastEntry.location_id))
                : null;
            if (currentOption) currentOption.disabled = true;
        }
        searchableSelects.get(location)?.trigger('change.select2');
    }

    function renderStatus() {
        holidayInfoButton?.classList.toggle('d-none', state?.holiday_today !== true);
        const requiresWorkerSelection = worker.tagName === 'SELECT';
        const locationValue = selectValue(location);
        const scheduleValue = selectValue(schedule);
        const projectValue = selectValue(project);
        const workerValue = selectedWorkerValue();
        const complete = !!locationValue && !!scheduleValue && !!projectValue && (!requiresWorkerSelection || !!workerValue);
        const noAuthorizedLocations = !!workerValue && !locationsLoading && allowedLocationCount === 0;
        const closed = state?.has_exit === true;
        const started = state?.has_open_segment === true;
        const closingPreviousSegment = !!segmentExitButton && started && state?.can_close_previous_segment === true;
        const selectionLocked = started && !editingSelection;
        const busy = marking || stateLoading;
        const unavailable = busy || !state?.state_token || !!state?.state_problem;

        selectElements.forEach((select) => {
            select.disabled = busy || selectionLocked || (select === location && (locationsLoading || noAuthorizedLocations));
        });
        if (worker.tagName === 'SELECT') {
            worker.disabled = marking;
            if (window.jQuery) window.jQuery(worker).prop('disabled', marking).trigger('change.select2');
        }
        if (laborRegime) laborRegime.disabled = busy || !!state?.regime_locked;
        searchableSelects.forEach((searchable, select) => {
            searchable.prop('disabled', busy || selectionLocked || (select === location && (locationsLoading || noAuthorizedLocations))).trigger('change.select2');
        });
        entryButton.classList.toggle('d-none', selectionLocked);
        changeSelectionButton.classList.toggle('d-none', !selectionLocked);
        entryButton.disabled = unavailable || !complete || selectionLocked;
        changeSelectionButton.disabled = unavailable;
        const exitUnavailable = unavailable || !complete || !started || editingSelection;
        exitButton.classList.toggle('d-none', closingPreviousSegment);
        exitButton.disabled = exitUnavailable || closingPreviousSegment;
        if (segmentExitButton) {
            segmentExitButton.classList.toggle('d-none', !closingPreviousSegment);
            segmentExitButton.disabled = exitUnavailable;
        }

        statusPanel.innerHTML = noAuthorizedLocations
            ? '<span class="badge text-bg-warning text-dark">Sin lugares autorizados</span>'
            : [
                `<span class="badge ${started ? 'text-bg-primary' : 'text-bg-secondary'}">${started ? 'Entrada abierta' : (closed ? 'Tramo cerrado' : 'Sin marcación de entrada')}</span>`,
                `<span class="badge ${closed ? 'text-bg-primary' : 'text-bg-secondary'}">${closed ? 'Salida registrada' : 'Salida no registrada'}</span>`
            ].join('');

        if (marking) {
            help.textContent = 'Registrando marcación...';
        } else if (stateLoading || locationsLoading) {
            help.textContent = 'Cargando lugares autorizados...';
        } else if (state?.state_problem) {
            help.textContent = state.state_problem;
        } else if (noAuthorizedLocations) {
            help.textContent = 'No tiene lugares de marcación habilitados. Comuníquese con el administrador.';
        } else if (!state?.state_token) {
            help.textContent = 'Seleccione un trabajador o actualice la página para consultar sus marcaciones.';
        } else if (closed && !started) {
            help.textContent = 'Salida registrada. Puede registrar otra entrada cuando vuelva a trabajar.';
        } else if (selectionLocked) {
            help.textContent = 'Puede marcar salida o cambiar de lugar y cliente dentro del mismo tramo.';
        } else if (complete) {
            help.textContent = started ? 'Revise las nuevas opciones y registre su marcación.' : 'Revise las opciones y registre su primera marcación.';
        } else {
            const missing = [];
            if (!locationValue) missing.push('lugar de marcación');
            if (!scheduleValue) missing.push('horario');
            if (!projectValue) missing.push('proyecto');
            if (requiresWorkerSelection && !workerValue) missing.push('trabajador');
            help.textContent = `Seleccione ${missing.join(', ')} para registrar su asistencia.`;
        }
    }
    function updateMap() {
        const place = selectedLocation();
        if (!place || !Number.isFinite(place.latitude) || !Number.isFinite(place.longitude)) {
            mapElement.classList.add('d-none'); mapEmpty?.classList.remove('d-none'); return;
        }
        mapElement.classList.remove('d-none'); mapEmpty?.classList.add('d-none');
        if (!window.L) return;
        if (!map) { map=L.map(mapElement).setView([place.latitude,place.longitude],16); L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap'}).addTo(map); }
        const point=[place.latitude,place.longitude];
        if (!locationMarker) locationMarker=L.marker(point).addTo(map); else locationMarker.setLatLng(point);
        locationMarker.bindPopup(place.name);
        if (!radiusCircle) radiusCircle=L.circle(point,{radius:place.radius,color:'#2563eb',fillColor:'#2563eb',fillOpacity:.12}).addTo(map); else {radiusCircle.setLatLng(point);radiusCircle.setRadius(place.radius);}
        map.setView(point,16); setTimeout(()=>map.invalidateSize(),100);
    }
    function renderMarkStatus(status) {
        const normalized = String(status || '').trim().toLowerCase();
        const labels = {
            puntual: 'Puntual',
            tardanza: 'Tardanza',
            salida_valida: 'Salida válida',
            salida_anticipada: 'Salida anticipada',
            dentro_del_radio: 'Dentro del radio',
            fuera_del_radio: 'Fuera del radio'
        };
        const classes = {
            puntual: 'text-bg-success',
            tardanza: 'text-bg-warning text-dark',
            salida_valida: 'text-bg-primary',
            salida_anticipada: 'text-bg-early-exit',
            dentro_del_radio: 'text-bg-success',
            fuera_del_radio: 'text-bg-danger'
        };
        const label = labels[normalized] || (normalized ? normalized.replaceAll('_', ' ').replace(/^./, (letter) => letter.toUpperCase()) : 'Pendiente');
        return `<span class="badge ${classes[normalized] || 'text-bg-secondary'}">${quickEscapeHtml(label)}</span>`;
    }
    function renderPagination(container, pagination, pageType) {
        if (!container || !pagination) return;
        const page = Number(pagination.page || 1);
        const pages = Number(pagination.pages || 1);
        const total = Number(pagination.total || 0);
        container.innerHTML = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3">
            <small class="text-muted">${total} registro${total === 1 ? '' : 's'} · Página ${page} de ${pages}</small>
            <div class="btn-group btn-group-sm" role="group" aria-label="Paginación">
                <button type="button" class="btn btn-outline-secondary" data-page-type="${pageType}" data-page="${page - 1}" ${page <= 1 ? 'disabled' : ''}>Anterior</button>
                <button type="button" class="btn btn-outline-secondary" data-page-type="${pageType}" data-page="${page + 1}" ${page >= pages ? 'disabled' : ''}>Siguiente</button>
            </div>
        </div>`;
    }
    async function loadRecent() {
        const marksBody = document.getElementById('recentAttendanceMarks');
        if (!selectedWorkerValue()) return;

        try {
            const response = await fetch(`${quickBaseUrl}/servicios/control_personal/listar_marcaciones_recientes.php?worker_id=${encodeURIComponent(selectedWorkerValue())}&marks_page=${marksPage}&_=${Date.now()}`, { cache: 'no-store' });
            const data = await response.json();
            if (!data.ok) throw new Error(data.message || 'No se pudo cargar la actividad reciente.');

            const journeyMarks = data.journey_marks || [];

            if (marksBody) {
                marksBody.innerHTML = journeyMarks.length
                    ? journeyMarks.map((mark) => `<tr>
                        <td>${quickEscapeHtml(mark.date)}${mark.work_date && mark.work_date !== mark.date ? `<small class="d-block text-muted">Jornada del ${quickEscapeHtml(mark.work_date)}</small>` : ''}</td>
                        <td>${quickEscapeHtml(mark.time || '-')}</td>
                        <td class="fw-semibold ${mark.type === 'Entrada' ? 'text-success' : 'text-primary'}">${mark.type}${mark.pair_number ? `<small class="d-block text-muted">Tramo ${Number(mark.pair_number)}</small>` : ''}${mark.administrative ? '<small class="d-block text-primary">Administrativa</small>' : ''}</td>
                        <td>${quickEscapeHtml(mark.worker || '-')}</td>
                        <td>${quickEscapeHtml(mark.location || '-')}</td>
                        <td>${quickEscapeHtml(mark.project || '-')}</td>
                        <td>${renderMarkStatus(mark.status)}</td>
                        <td>${mark.photo_path ? `<a class="btn btn-sm btn-outline-success" target="_blank" href="${quickBaseUrl}/${quickEscapeHtml(mark.photo_path)}"><i class="fa-regular fa-image"></i></a>` : '-'}</td>
                    </tr>`).join('')
                    : '<tr><td colspan="8" class="text-center text-muted py-4">Sin entradas ni salidas recientes.</td></tr>';
            }

            marksPage = Number(data.pagination?.marks?.page || 1);
            renderPagination(marksPagination, data.pagination?.marks, 'marks');
        } catch (error) {
            if (marksBody) marksBody.innerHTML = '<tr><td colspan="8" class="text-center text-danger py-4">No se pudo cargar el historial.</td></tr>';
        }
    }
    async function loadState(resetSelections=false) {
        const sequence = ++stateRequestSequence;
        stateLoading = true;
        renderStatus();
        try {
        if (resetSelections) {
            selectElements.forEach((item) => setSelect(item, ''));
            if (laborRegime) laborRegime.value = 'regular';
            state = null;
            editingSelection = true;
            syncCurrentLocationOption();
            renderStatus();
            updateMap();
        }
        if (!selectedWorkerValue()) {
            state = null;
            replaceLocationOptions([]);
            renderStatus();
            return;
        }

        const requestedWorkerId = selectedWorkerValue();
        try {
            const locationsLoaded = await loadAllowedLocations(requestedWorkerId);
            if (!locationsLoaded) return;
        } catch (error) {
            if (selectedWorkerValue() !== requestedWorkerId) return;
            replaceLocationOptions([]);
            state = null;
            renderStatus();
            return Swal.fire('No se pudieron cargar los lugares', error.message || 'Actualice la página e inténtelo nuevamente.', 'warning');
        }
        if (selectedWorkerValue() !== requestedWorkerId || sequence !== stateRequestSequence) return;
        const response = await fetch(`${quickBaseUrl}/servicios/control_personal/contexto_marcacion.php?worker_id=${encodeURIComponent(requestedWorkerId)}&_=${Date.now()}`, { cache: 'no-store' });
        const data = await response.json();
        if (selectedWorkerValue() !== requestedWorkerId || sequence !== stateRequestSequence) return;
        if (!data.ok) {
            state = null;
            renderStatus();
            return Swal.fire('Atención', data.message || 'No se pudo consultar la jornada.', 'warning');
        }

        state = data;
        if (laborRegime) laborRegime.value = data.labor_regime === '21x7' ? '21x7' : 'regular';
        if (laborCycleHint) laborCycleHint.textContent = data.labor_cycle_code
            ? `Continúas en el régimen 21×7. Hoy corresponde ${data.labor_cycle_code}${data.labor_cycle_code.startsWith('D') ? ' (descanso; si marcas, se contabilizará)' : ''}.`
            : '';
        editingSelection = !data.has_open_segment;
        const defaults = data.defaults || {};
        if (data.has_open_segment) {
            setSelect(location, defaults.location_id);
            setSelect(schedule, defaults.schedule_id);
            setSelect(project, defaults.project_id);
        }
        if (!selectValue(location) && Number(defaults.location_id) > 0 && Array.from(location.options).some((option) => Number(option.value) === Number(defaults.location_id))) setSelect(location, defaults.location_id);
        if (!selectValue(schedule) && Number(defaults.schedule_id) > 0) setSelect(schedule, defaults.schedule_id);
        if (!selectValue(project) && Number(defaults.project_id) > 0) setSelect(project, defaults.project_id);
        syncCurrentLocationOption();
        renderStatus();
        updateMap();
        loadRecent();
        } catch (error) {
            if (sequence !== stateRequestSequence) return;
            state = null;
            await Swal.fire('No se pudo consultar la jornada', error.message || 'Actualice la página.', 'warning');
        } finally {
            if (sequence === stateRequestSequence) {
                stateLoading = false;
                renderStatus();
            }
        }
    }
    async function cameraPhoto() {
        if(!window.isSecureContext)throw new Error('La cámara y el GPS requieren una conexión HTTPS segura.');
        if(!stream){stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:'user'},audio:false});camera.srcObject=stream;await camera.play();cameraEmpty?.classList.add('d-none');}
        canvas.width=camera.videoWidth||640;canvas.height=camera.videoHeight||480;canvas.getContext('2d').drawImage(camera,0,0,canvas.width,canvas.height);const data=canvas.toDataURL('image/jpeg',.86);if(photoPreview){photoPreview.src=data;photoPreview.classList.remove('d-none');}return data;
    }
    function stopCamera() {
        if (stream) {
            stream.getTracks().forEach((track) => track.stop());
            stream = null;
        }
        camera.pause();
        camera.srcObject = null;
        camera.removeAttribute('src');
        camera.load();
        cameraEmpty?.classList.remove('d-none');
        if (photoPreview) {
            photoPreview.classList.add('d-none');
            photoPreview.removeAttribute('src');
        }
    }
    function gps() { return new Promise((resolve,reject)=>navigator.geolocation?navigator.geolocation.getCurrentPosition(resolve,()=>reject(new Error('No se pudo obtener la ubicación GPS. Verifique los permisos.')),{enableHighAccuracy:true,timeout:20000,maximumAge:0}):reject(new Error('Este dispositivo no admite GPS.'))); }
    async function mark(type, closePreviousSegment = false) {
        if (marking || stateLoading || !state?.state_token || state.state_problem) return;
        if (closePreviousSegment && !state.can_close_previous_segment) return;
        const locationValue=selectValue(location),scheduleValue=selectValue(schedule),projectValue=selectValue(project);
        if(!locationValue||!scheduleValue||!projectValue)return Swal.fire('Datos incompletos','Seleccione lugar de marcación, horario y proyecto.','info');
        const eventKind = type === 'salida' ? 'exit' : (state.has_open_segment ? 'movement' : 'entry');
        if ((eventKind === 'exit' && (!state.has_open_segment || editingSelection)) || (eventKind === 'movement' && !editingSelection)) return;
        const snapshot = { worker: selectedWorkerValue(), token: state.state_token, entry: state.open_entry_mark_id || '', regime: laborRegime?.value || 'regular' };
        marking = true;
        renderStatus();
        const button = closePreviousSegment ? segmentExitButton : (type === 'entrada' ? entryButton : exitButton);
        const original = button.innerHTML;
        try {
        let segmentExitTime;
        const segmentExitDate = state.today;
        if (closePreviousSegment) {
            const currentTime = new Intl.DateTimeFormat('en-GB', {
                hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: state.time_zone
            }).format(new Date());
            const answer = await Swal.fire({
                title: 'Marcar salida del tramo',
                text: 'Fecha de salida: ' + segmentExitDate.split('-').reverse().join('/'),
                input: 'text',
                inputValue: currentTime,
                inputAttributes: { 'aria-label': 'Hora de salida en formato HH:MM', maxlength: '5' },
                inputValidator: (value) => /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value.trim())
                    ? undefined : 'Ingrese una hora válida en formato HH:MM.',
                showCancelButton: true,
                confirmButtonText: 'Marcar salida',
                cancelButtonText: 'Cancelar',
                reverseButtons: true
            });
            if (!answer.isConfirmed) return;
            segmentExitTime = answer.value.trim();
        } else if(type==='salida'){const answer=await Swal.fire({icon:'question',title:'¿Registrar salida?',text:'Cerrará este tramo de trabajo. Podrá registrar otra entrada cuando vuelva a trabajar.',showCancelButton:true,confirmButtonText:'Sí, marcar salida',cancelButtonText:'Cancelar',reverseButtons:true});if(!answer.isConfirmed)return;}
        button.innerHTML='<i class="fa-solid fa-spinner fa-spin me-2"></i>Registrando...';
        const results=await Promise.allSettled([gps(),cameraPhoto()]);const failure=results.find(result=>result.status==='rejected');if(failure)throw failure.reason;const [position,photo]=results.map(result=>result.value);const place=selectedLocation();if(map&&place){const current=[position.coords.latitude,position.coords.longitude];if(!currentMarker)currentMarker=L.marker(current).addTo(map);else currentMarker.setLatLng(current);map.fitBounds(L.latLngBounds([[place.latitude,place.longitude],current]).pad(.3));}
            const body=new FormData();body.append('csrf_token',quickCsrf);body.append('worker_id',snapshot.worker);body.append('mark_type',type);body.append('event_kind',eventKind);body.append('state_token',snapshot.token);body.append('entry_mark_id',snapshot.entry);body.append('location_id',locationValue);body.append('schedule_id',scheduleValue);body.append('project_id',projectValue);body.append('labor_regime',snapshot.regime);body.append('latitude',position.coords.latitude);body.append('longitude',position.coords.longitude);body.append('accuracy',position.coords.accuracy);body.append('photo_data',photo);body.append('observations','');
            if (closePreviousSegment) {
                body.append('segment_exit_date', segmentExitDate);
                body.append('segment_exit_time', segmentExitTime);
            }
            const response=await fetch(`${quickBaseUrl}/servicios/control_personal/registrar_marcacion.php`,{method:'POST',body});const data=await response.json();if(!data.ok)throw new Error(data.message||'No se pudo registrar la marcación.');stopCamera();marksPage=1;await loadState(false);await Swal.fire('Marcación registrada',data.message,'success');
        } catch(error){await loadState(false);await Swal.fire('No se pudo registrar',error.message||String(error),'warning');} finally {stopCamera();button.innerHTML=original;marking=false;renderStatus();}
    }
    function handlePaginationClick(event) {
        const button = event.target.closest('button[data-page-type][data-page]');
        if (!button || button.disabled) return;
        const nextPage = Math.max(1, Number(button.dataset.page || 1));
        if (button.dataset.pageType === 'marks') marksPage = nextPage;
        loadRecent();
    }
    marksPagination?.addEventListener('click', handlePaginationClick);
    worker.addEventListener('change',()=>{ activeWorkerId=String(worker.value||'').trim(); marksPage=1; loadState(true); });
    selectElements.forEach(select=>select.addEventListener('change',()=>{selectedValues.set(select,String(select.value||''));renderStatus();if(select===location)updateMap();}));
    changeSelectionButton.addEventListener('click',()=>{
        if (marking || stateLoading || !state?.has_open_segment) return;
        editingSelection = true;
        setSelect(location, '');
        syncCurrentLocationOption();
        renderStatus();
        const locationSearch = searchableSelects.get(location);
        if (locationSearch) locationSearch.select2('open'); else location.focus();
    });
    entryButton.addEventListener('click',()=>mark('entrada'));
    exitButton.addEventListener('click',()=>mark('salida'));
    segmentExitButton?.addEventListener('click', () => mark('salida', true));
    renderStatus();if(selectedWorkerValue())loadState(true);
}
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initQuickAttendanceMarking, { once: true });
} else {
    initQuickAttendanceMarking();
}
