<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('requisitos.pmi_individual');
$personalView = is_personal_role();
$pmiWorkerId = $personalView ? (int) (current_user_worker_id() ?? 0) : max(0, (int) ($_GET['worker_id'] ?? 0));
$pmiWorkerLabel = '';
$pmiWorkerCompanyId = 0;
if ($pmiWorkerId) {
    $stmt = db()->prepare("SELECT w.company_id, CONCAT(w.full_name, ' - ', w.document_number, ' - ', COALESCE(c.name, 'Sin empresa')) AS label
        FROM workers w LEFT JOIN companies c ON c.id = w.company_id WHERE w.id = :id");
    $stmt->execute(['id' => $pmiWorkerId]);
    $selectedWorker = $stmt->fetch();
    $pmiWorkerLabel = (string) ($selectedWorker['label'] ?? '');
    $pmiWorkerCompanyId = (int) ($selectedWorker['company_id'] ?? 0);
}
$pmiCompanies = db()->query('SELECT id, name FROM companies ORDER BY name, id')->fetchAll();
$pmiCompanyId = 0;
foreach ($pmiCompanies as $company) {
    if (mb_strtolower(trim((string) $company['name']), 'UTF-8') === 'life maquinarias') {
        $pmiCompanyId = (int) $company['id'];
        break;
    }
}
if (!$pmiCompanyId && $pmiCompanies) $pmiCompanyId = (int) $pmiCompanies[0]['id'];
if ($pmiWorkerLabel !== '' && $pmiWorkerCompanyId) $pmiCompanyId = $pmiWorkerCompanyId;
require __DIR__ . '/../../includes/header.php';
?>
<div class="page-title">
    <div>
        <h1>Requisitos PMI Individual</h1>
        <p>Control documentario por trabajador y puesto.</p>
    </div>
</div>

<div class="work-panel mb-3 pmi-worker-filters">
    <div class="pmi-worker-filter-grid">
        <div class="pmi-worker-filter-field">
            <label class="form-label" for="pmiCompanyFilter">Empresa</label>
            <select class="form-select" id="pmiCompanyFilter" <?= $personalView ? 'disabled' : '' ?>>
                <?php if (!$personalView): ?><option value="todos">Todos</option><?php endif; ?>
                <?php foreach ($pmiCompanies as $company): ?><option value="<?= (int) $company['id'] ?>" <?= $pmiCompanyId === (int) $company['id'] ? 'selected' : '' ?>><?= e($company['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="pmi-worker-filter-field">
            <label class="form-label" for="workerSearch"><?= $personalView ? 'Mi información' : 'Buscar por nombre o DNI / documento' ?></label>
            <div class="d-flex align-items-center gap-2">
                <div class="pmi-worker-search">
                    <select class="form-select" id="workerSearch" <?= $personalView ? 'disabled' : '' ?>><?php if ($pmiWorkerId && $pmiWorkerLabel !== ''): ?><option value="<?= $pmiWorkerId ?>" selected><?= e($pmiWorkerLabel) ?></option><?php endif; ?></select>
                </div>
                <?php if (is_admin()): ?>
                    <button class="btn btn-outline-primary flex-shrink-0" type="button" id="pmiCatalogOrderButton" data-bs-toggle="modal" data-bs-target="#pmiCatalogOrderModal" title="Ordenar requisitos" aria-label="Ordenar requisitos">
                        <i class="fa-solid fa-gear" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 d-none" id="requirementsWorkspace">
    <div class="col-lg-3 col-xl-3 requirements-profile-col">
        <div class="work-panel h-100">
            <div class="worker-card text-center">
                <img id="workerPhoto" src="<?= APP_URL ?>/recursos/imagen_referencial.php" alt="Foto trabajador">
                <div class="d-flex justify-content-center gap-2 mt-2 flex-wrap" aria-label="Descargas del trabajador">
                    <a class="btn btn-sm worker-download-btn disabled" id="downloadWorkerPhoto" href="#" aria-disabled="true" tabindex="-1" title="No hay foto disponible"><i class="fa-solid fa-download me-1" aria-hidden="true"></i>Foto</a>
                    <a class="btn btn-sm worker-download-btn disabled" id="downloadWorkerSignature" href="#" aria-disabled="true" tabindex="-1" title="No hay firma disponible"><i class="fa-solid fa-download me-1" aria-hidden="true"></i>Firma</a>
                </div>
            </div>
            <div class="mt-3">
                <label class="form-label" for="positionSelect">Puesto de trabajo</label>
                <select class="form-select" id="positionSelect"></select>
            </div>
            <dl class="info-list mt-3">
                <dt>Documento</dt><dd id="workerDocument"></dd>
                <dt>Trabajador</dt><dd id="workerName"></dd>
                <dt>Tipo de sangre</dt><dd id="workerBloodType"></dd>
                <dt>Celular</dt><dd id="workerPhone"></dd>
                <dt>Dirección</dt><dd id="workerAddress"></dd>
                <dt>Correo</dt><dd id="workerEmail"></dd>
                <dt>Fecha de nacimiento</dt><dd id="workerBirthDate"></dd>
                <dt>Empresa</dt><dd id="workerCompany"></dd>
                <dt>Puesto de trabajo</dt><dd id="workerPositions"></dd>
                <dt>Cuenta bancaria</dt><dd><span id="workerBankAccountsEmpty">-</span><button class="btn btn-sm btn-outline-primary d-none" type="button" id="workerBankAccountsViewBtn" data-bs-toggle="modal" data-bs-target="#workerBankAccountsViewModal"><i class="fa-solid fa-eye me-1" aria-hidden="true"></i>Ver</button></dd>
            </dl>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" id="workerActive" disabled>
                <label class="form-check-label" for="workerActive">Activo</label>
            </div>
        </div>
    </div>
    <div class="col-lg-9 col-xl-9 requirements-table-col">
        <div class="work-panel h-100">
            <div class="d-flex justify-content-between align-items-start gap-2 mb-3 flex-wrap">
                <h2 class="mb-0">Requisitos</h2>
                <div class="d-flex flex-column align-items-end gap-2">
                    <div class="d-flex gap-2 flex-wrap justify-content-end">
                        <button class="btn btn-outline-primary" type="button" id="downloadSelectedRequirementsBtn"><i class="fa-solid fa-file-zipper me-2"></i>Descargar seleccionados</button>
                        <button class="btn btn-outline-primary" type="button" id="downloadRequirementsBtn"><i class="fa-solid fa-download me-2"></i>Descargar todo</button>
                        <button class="btn btn-outline-primary <?= $personalView ? 'd-none' : '' ?>" type="button" id="createRequirementFolderBtn"><i class="fa-solid fa-folder-plus me-2"></i>Crear carpeta</button>
                        <button class="btn btn-primary <?= $personalView ? 'd-none' : '' ?>" type="button" id="addRequirementBtn"><i class="fa-solid fa-plus me-2"></i>Agregar Requisito</button>
                    </div>
                    <div class="d-flex gap-2 flex-wrap justify-content-end">
                        <button class="btn btn-outline-secondary btn-sm <?= $personalView ? 'd-none' : '' ?>" type="button" id="addRequirementSeparatorBtn" title="Agregar una línea entre registros"><i class="fa-solid fa-minus me-1"></i>Separador</button>
                        <button class="btn btn-outline-danger btn-sm d-none" type="button" id="deleteSelectedRequirementSeparatorBtn"><i class="fa-solid fa-trash me-1"></i>Eliminar separador</button>
                        <button class="btn btn-success btn-sm d-none" type="button" id="saveRequirementSeparatorsBtn" disabled><i class="fa-solid fa-check me-1"></i>Guardar separadores</button>
                        <?php if (is_admin()): ?><button class="btn btn-outline-info" type="button" id="replicateAllRequirementsBtn" disabled><i class="fa-solid fa-copy me-2"></i>Replicar todo</button><?php endif; ?>
                        <?php if (!$personalView): ?><button class="btn btn-outline-danger" type="button" id="deleteAllRequirementsBtn" disabled><i class="fa-solid fa-trash me-2"></i>Borrar todo</button><?php endif; ?>
                    </div>
                </div>
            </div>
            <form id="requirementSearchForm" class="mb-3" role="search">
                <label class="visually-hidden" for="requirementSearchInput">Buscar por requisito</label>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div class="input-group flex-grow-1" style="max-width:420px">
                        <input class="form-control" id="requirementSearchInput" type="search" placeholder="Escriba el nombre del requisito" autocomplete="off" aria-controls="requirementsTable">
                        <button class="btn btn-outline-primary" type="submit"><i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i>Ver</button>
                    </div>
                    <?php if (is_admin()): ?>
                        <button class="btn btn-outline-secondary btn-sm" type="button" id="restoreRequirementOrderBtn" title="Aplicar el orden de la rueda a este puesto" disabled>
                            <i class="fa-solid fa-rotate-left me-1" aria-hidden="true"></i>Restaurar orden
                        </button>
                    <?php endif; ?>
                </div>
                <div class="small text-muted mt-1" id="requirementSearchFeedback" role="status" aria-live="polite"></div>
            </form>
            <div class="table-responsive">
                <table class="table table-hover align-middle" id="requirementsTable">
                    <thead>
                    <tr>
                        <th><input class="form-check-input" type="checkbox" id="selectAllRequirements" aria-label="Seleccionar todos los registros visibles"></th>
                        <th>Requisito</th>
                        <th>F. Registro</th>
                        <th>F. Inicio</th>
                        <th>F. Fin</th>
                        <th>Estado</th>
                        <th>Registrado por</th>
                        <th>Acciones</th>
                    </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if (is_admin()): ?>
<div class="modal fade" id="pmiCatalogOrderModal" tabindex="-1" aria-labelledby="pmiCatalogOrderTitle" aria-hidden="true" data-bs-focus="false">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" id="pmiCatalogOrderForm">
            <div class="modal-header">
                <h5 class="modal-title" id="pmiCatalogOrderTitle"><i class="fa-solid fa-gear me-2 text-primary" aria-hidden="true"></i>Orden de requisitos</h5>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">Arrastre las filas para ordenar los requisitos. El orden se aplica a todos los trabajadores.</p>
                <p class="small mb-2" id="pmiCatalogOrderStatus" role="status"></p>
                <ol class="list-group list-group-numbered" id="pmiCatalogOrderList"></ol>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button>
                <button class="btn btn-primary" type="submit" disabled>Guardar orden</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="workerBankAccountsViewModal" tabindex="-1" aria-labelledby="workerBankAccountsViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="workerBankAccountsViewTitle">Cuentas bancarias</h5>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-striped table-sm align-middle mb-0">
                        <thead><tr><th>Banco</th><th>Número de cuenta</th><th>Moneda</th><th>CCI</th><th>Billetera digital</th></tr></thead>
                        <tbody id="workerBankAccountsViewBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cerrar</button></div>
        </div>
    </div>
</div>

<div class="modal fade" id="requirementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content needs-validation" id="requirementForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="requirementModalTitle">Agregar Requisito</h5>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="id" id="requirementId">
                <input type="hidden" name="worker_id" id="requirementWorkerId">
                <input type="hidden" name="position_id" id="requirementPositionId">
                <div class="row g-3">
                    <div class="col-md-12">
                        <label class="form-label">Requisito</label>
                        <div class="input-group">
                            <select class="form-select" name="requirement_id" id="requirementSelect" required></select>
                        </div>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div class="d-flex">
                            <?php if (current_user_can_manage_scope('requisitos.pmi_individual')): ?>
                                <button class="btn btn-outline-primary" type="button" id="newCatalogRequirementBtn" title="Agregar requisito"><i class="fa-solid fa-plus"></i></button>
                                <button class="btn btn-outline-secondary" type="button" id="editCatalogRequirementBtn" title="Editar nombre del requisito seleccionado" aria-label="Editar nombre del requisito seleccionado"><i class="fa-solid fa-pen"></i></button>
                                <button class="btn btn-outline-danger" type="button" id="deleteCatalogRequirementBtn" title="Eliminar requisito"><i class="fa-solid fa-trash"></i></button>
                            <?php endif; ?>
                            </div>
                            <div id="requirementValidityPresets" class="position-relative" style="top: 13px" role="group" aria-label="Calcular fecha de fin">
                                <div class="d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-outline-secondary" id="requirementStartTodayBtn">Hoy</button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-preset="month" aria-pressed="false">1 mes</button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-preset="3months" aria-pressed="false">3 meses</button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-preset="6months" aria-pressed="false">6 meses</button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-preset="1year" aria-pressed="false">1 año</button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-preset="2years" aria-pressed="false">2 años</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">F. Registro</label>
                        <input class="form-control" type="date" name="registration_date" id="registrationDate" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">F. Inicio</label>
                        <input class="form-control" type="date" name="start_date" id="startDate" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">F. Fin</label>
                        <input class="form-control" type="date" name="end_date" id="endDate" required>
                    </div>
                    <div class="col-md-12" id="requirementObservationBlock">
                        <div class="requirement-observation-heading">
                            <label class="form-label mb-0" id="requirementObservationLabel">Nueva observación</label>
                            <span class="requirement-observation-state d-none" id="requirementObservationState"></span>
                        </div>
                        <textarea class="form-control mt-2" name="observations" id="observations" rows="3" maxlength="3000" placeholder="Escriba una nueva observación..."></textarea>
                        <small class="text-muted d-block mt-1">La nueva observación se agregará al historial sin reemplazar las anteriores.</small>
                        <div class="requirement-audit-box observation-history-box mt-2 d-none" id="requirementAuditBox">
                            <h6 id="requirementObservationHistoryTitle">Historial de observaciones</h6>
                            <div id="requirementAuditList"></div>
                        </div>
                    </div>
                    <div class="col-md-12 d-none" id="requirementDuplicatePositionsBlock">
                        <div class="border rounded p-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-2">
                                <div><strong>Aplicar cambios a otros puestos</strong><small class="d-block text-muted">Solo se actualizarán los registros que seleccione.</small></div>
                                <label class="form-check-label small" for="requirementDuplicateSelectAll"><input class="form-check-input me-1" type="checkbox" id="requirementDuplicateSelectAll"> Marcar todos</label>
                            </div>
                            <div id="requirementDuplicatePositions" class="d-grid gap-2"></div>
                            <small class="text-muted d-block mt-2">Sin selección, se editará únicamente este registro.</small>
                        </div>
                    </div>
                    <div class="col-md-12">
                        <label class="form-label" for="requirementDocumentType">Tipo de documento</label>
                        <select class="form-select" name="document_type" id="requirementDocumentType">
                            <option value="pdf">PDF</option>
                            <option value="pdf_word">PDF y Word</option>
                        </select>
                    </div>
                    <div class="col-md-12" id="requirementPdfBlock">
                        <label class="form-label" for="pdfInput" id="requirementPrimaryFileLabel">Archivo PDF</label>
                        <input class="form-control" type="file" name="pdf" id="pdfInput" accept=".pdf,application/pdf">
                    </div>
                    <div class="col-md-12 d-none" id="requirementWordBlock">
                        <label class="form-label" for="wordInput">Archivo Word</label>
                        <input class="form-control" type="file" name="word" id="wordInput" accept=".doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document">
                    </div>
                    <div class="col-md-12">
                        <div class="file-current mt-2 d-none" id="currentPdf"></div>
                        <div class="upload-progress mt-2 d-none" id="requirementUploadProgress">
                            <div class="progress progress-thin">
                                <div class="progress-bar" role="progressbar" style="width: 0%" aria-valuemin="0" aria-valuemax="100"></div>
                            </div>
                            <small class="text-muted">Subiendo archivo: 0%</small>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button>
                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk me-2"></i>Guardar</button>
            </div>
        </form>
    </div>
</div>
<div class="modal fade" id="requirementFilePreviewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div><h5 class="modal-title" id="requirementFilePreviewTitle">Vista previa del archivo</h5><small class="text-muted" id="requirementFilePreviewName"></small></div>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body requirement-file-preview-body" id="requirementFilePreviewBody"></div>
            <div class="modal-footer">
                <a class="btn btn-outline-primary" id="requirementFilePreviewOpen" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square me-2"></i>Abrir en otra pestaña</a>
                <a class="btn btn-primary" id="requirementFilePreviewDownload" download><i class="fa-solid fa-download me-2"></i>Descargar</a>
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="replicateRequirementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div><h5 class="modal-title"><i class="fa-solid fa-copy me-2 text-primary"></i>Replicar registro</h5><small class="text-muted">Seleccione uno o varios puestos de destino.</small></div>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="replicateRequirementId">
                <div class="replicate-record-summary mb-3" id="replicateRecordSummary"></div>
                <label class="form-label fw-semibold">Puestos de trabajo</label>
                <div class="replicate-position-list" id="replicatePositionList"></div>
                <div class="small text-muted mt-2"><i class="fa-solid fa-circle-info me-1"></i>Los puestos donde el requisito ya existe no pueden seleccionarse.</div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button>
                <button class="btn btn-primary" type="button" id="confirmReplicateRequirementBtn"><i class="fa-solid fa-copy me-2"></i>Replicar registro</button>
            </div>
        </div>
    </div>
</div>
<?php if (is_admin()): ?>
<div class="modal fade" id="replicateAllRequirementsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered replicate-bulk-dialog"><div class="modal-content">
        <div class="modal-header"><h5 class="modal-title"><i class="fa-solid fa-copy me-2 text-info"></i>Replicar requisitos</h5><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <div class="modal-body"><div class="row g-3">
            <div class="col-md-6"><div class="d-flex align-items-center gap-2 mb-2"><strong>1. Requisitos que desea copiar</strong><label class="small mb-0"><input class="form-check-input me-1" type="checkbox" id="replicateAllSourceSelect">Todos</label></div><div class="replicate-position-list replicate-bulk-list" id="replicateAllSourceList"></div></div>
            <div class="col-md-6"><div class="d-flex align-items-center gap-2 mb-2"><strong>2. Puestos que los recibirán</strong><label class="small mb-0"><input class="form-check-input me-1" type="checkbox" id="replicateAllTargetSelect">Todos</label></div><div class="replicate-position-list replicate-bulk-list" id="replicateAllTargetList"></div></div>
        </div></div>
        <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-success text-white" type="button" id="confirmReplicateAllRequirementsBtn" disabled><i class="fa-solid fa-copy me-2"></i>Replicar requisitos</button></div>
    </div></div>
</div>
<?php endif; ?>
<style>
.pmi-worker-filters{background:#fff;border:1px solid #d7e3f2;border-radius:14px;box-shadow:0 4px 14px rgba(25,55,100,.04)}
.pmi-worker-filter-grid{display:grid;grid-template-columns:minmax(210px,.42fr) minmax(0,1fr);gap:1rem;align-items:end}
.pmi-worker-filter-field{min-width:0}
.pmi-worker-search{flex:1;min-width:0}
#pmiCatalogOrderButton{min-height:38px}
#pmiCatalogOrderList .pmi-catalog-order-name{min-width:0;overflow-wrap:anywhere}
#pmiCatalogOrderList .pmi-catalog-move{border:0;background:transparent;color:#2864cb;padding:2px 3px;line-height:1;cursor:pointer}
#pmiCatalogOrderList .pmi-catalog-move:focus-visible{outline:2px solid #2864cb;outline-offset:2px;border-radius:3px}
#pmiCatalogOrderList .requirement-is-dragging{opacity:.45}
#pmiCatalogOrderList .requirement-drop-before{box-shadow:inset 0 2px #8353ee}
#pmiCatalogOrderList .requirement-drop-after{box-shadow:inset 0 -2px #8353ee}
.pmi-worker-filter-field .form-label{display:block;margin-bottom:.4rem;font-size:.81rem;font-weight:700;color:#27436b}
.pmi-worker-filter-field .form-select,.pmi-worker-filter-field .select2-container--bootstrap4 .select2-selection{min-height:38px;border-color:#cbd9ea;border-radius:8px}
.pmi-worker-filter-field .form-select:focus,.pmi-worker-filter-field .select2-container--bootstrap4.select2-container--focus .select2-selection{border-color:#6da1f7;box-shadow:0 0 0 .2rem rgba(47,111,237,.14)}
@media(max-width:700px){.pmi-worker-filter-grid{grid-template-columns:minmax(0,1fr);gap:.8rem}}
#requirementsWorkspace .worker-card .worker-download-btn{border:1px solid transparent!important;color:#fff!important;font-weight:700;box-shadow:0 2px 5px rgba(15,23,42,.13);transition:filter .15s ease,transform .15s ease,box-shadow .15s ease}
#requirementsWorkspace .worker-card #downloadWorkerPhoto{background:#2563eb!important;border-color:#1d4ed8!important}
#requirementsWorkspace .worker-card #downloadWorkerSignature{background:#0d9488!important;border-color:#0f766e!important}
#requirementsWorkspace .worker-card .worker-download-btn:not(.disabled):hover{filter:brightness(.9);transform:translateY(-1px);box-shadow:0 4px 9px rgba(15,23,42,.18)}
#requirementsWorkspace .worker-card .worker-download-btn:focus-visible{outline:3px solid #93c5fd;outline-offset:2px}
#requirementsWorkspace .worker-card .worker-download-btn.disabled{opacity:.5!important;box-shadow:none;cursor:not-allowed}
#requirementsWorkspace .requirements-profile-col,#requirementsWorkspace .requirements-profile-col .work-panel{min-width:0}
#requirementsWorkspace .requirements-profile-col .info-list{max-width:100%;grid-template-columns:minmax(0,96px) minmax(0,1fr)}
#requirementsWorkspace .requirements-profile-col .info-list dt,#requirementsWorkspace .requirements-profile-col .info-list dd{min-width:0;overflow-wrap:anywhere;word-break:break-word}
#requirementsWorkspace .requirement-word-file-btn{color:#2563eb!important;border-color:#93c5fd!important}
#requirementsWorkspace .requirement-word-file-btn i{color:inherit!important}
#requirementsWorkspace .requirement-word-file-btn:hover,#requirementsWorkspace .requirement-word-file-btn:focus-visible{background:#2563eb!important;border-color:#2563eb!important;color:#fff!important}
.requirement-folder-header .requirement-folder-heading{text-align:left!important;width:auto!important;background:#e8f1ff!important;padding:.6rem .85rem!important;border-left:0!important;border-top:1px solid #cbdcff;border-right:1px solid #cbdcff;border-bottom:1px solid #cbdcff}
.requirement-folder-header:not(.is-open) .requirement-folder-heading{border-radius:.6rem}
.requirement-folder-header.is-open .requirement-folder-heading{border-radius:.6rem .6rem 0 0;border-bottom-color:#dce8fb}
.requirement-folder-header .btn-sm:not(:hover):not(:focus-visible){background:#fff}
.requirement-folder-header .btn-outline-success:hover,.requirement-folder-header .btn-outline-success:focus-visible{background:#198754;color:#fff}
.requirement-folder-header .btn-outline-danger:hover,.requirement-folder-header .btn-outline-danger:focus-visible{background:#dc3545;color:#fff}
.requirement-folder-header .btn-outline-success:hover i,.requirement-folder-header .btn-outline-success:focus-visible i,.requirement-folder-header .btn-outline-danger:hover i,.requirement-folder-header .btn-outline-danger:focus-visible i{color:inherit}
.requirement-folder-exit{display:none}#requirementsTable tbody.requirement-dragging-member .requirement-folder-exit{display:table-row}#requirementsTable .requirement-folder-exit>td{padding:18px;text-align:center;border:2px dashed #8da6bf;color:#365772;background:#f0f6fc;font-weight:600}#requirementsTable .requirement-drop-outside>td{background:#fff7ed!important;box-shadow:inset 0 0 0 2px #ea580c}
.requirement-folder-drop-hint{display:none!important}#requirementsTable .requirement-drop-inside>td{background:#dcfce7!important;box-shadow:inset 0 0 0 2px #16a34a}#requirementsTable .requirement-drop-inside .requirement-folder-drop-hint{display:block!important;color:#166534;font-weight:700}
.requirement-drag-handle{cursor:grab;user-select:none}span.requirement-drag-handle{display:inline-block}.requirement-drag-handle:active{cursor:grabbing}#requirementsTable .requirement-is-dragging{opacity:.4}#requirementsTable .requirement-drop-before>td{box-shadow:inset 0 3px #8353ee}#requirementsTable .requirement-drop-after>td{box-shadow:inset 0 -3px #8353ee}#requirementsTable tbody[aria-busy="true"] .requirement-drag-handle{cursor:wait}
.requirement-folder-toggle{display:inline-flex;align-items:center;gap:.65rem;padding:.1rem 0;border:0;background:transparent;color:#173b7a;text-align:left;cursor:pointer}
.requirement-folder-icon{display:inline-grid;place-items:center;flex:none;width:2rem;height:2rem;border-radius:.45rem;background:#d5e4ff;color:#2459bf}
.requirement-folder-label{display:flex;flex-direction:column;gap:.05rem}
.requirement-folder-label strong{font-size:.9rem}
.requirement-folder-label small{font-size:.73rem;color:#49658d}
.requirement-folder-toggle:hover strong{text-decoration:underline}
.requirement-folder-toggle:focus-visible{outline:2px solid #2563eb;outline-offset:3px;border-radius:3px}
.requirement-folder-item>td{background:#f6f9ff!important;border-bottom-color:#dce8fb!important}
.requirement-folder-item:hover>td{background:#edf4ff!important}
.requirement-folder-item>td:first-child{border-left:0}
.requirement-folder-item>td:last-child{border-right:1px solid #cbdcff}
.requirement-folder-item>td:nth-child(2){padding-left:1.1rem!important;font-weight:600;color:#234a83}
.requirement-folder-item.is-last>td{border-bottom:1px solid #cbdcff!important}
.requirement-folder-item.is-last>td:first-child{border-bottom-left-radius:.6rem}
.requirement-folder-item.is-last>td:last-child{border-bottom-right-radius:.6rem}
.requirement-folder-gap>td{height:.3rem;padding:0!important;border:0!important;background:#fff!important}
.requirement-before-separator>td{border-bottom:0!important}.requirement-separator>td{padding:0!important;height:13px;border:0!important;background:#fff!important}.table tbody .requirement-separator:hover td:first-child{box-shadow:none}.requirement-separator-line{display:flex;align-items:center;gap:.35rem;min-height:13px}.requirement-separator-rule{display:block;flex:1;height:7px;padding:0;border:0;border-bottom:4px solid #c79a27;background:transparent}.requirement-separator-move{cursor:pointer}.requirement-separator-move:hover,.requirement-separator-move:focus-visible{border-bottom-color:#a97918;outline:0}
.requirement-separator.is-selected .requirement-separator-rule{border-bottom-color:#a97918;box-shadow:0 2px 0 #f5e8b8}
.requirement-separator-placement>td{padding:.12rem .45rem!important;border:0!important;background:#fff!important}.requirement-separator-place{display:block;width:100%;padding:.16rem;border:1px dashed #f59e0b;border-radius:.3rem;background:#fff4d6;color:#92400e;font-size:.72rem}.requirement-separator-place:hover,.requirement-separator-place:focus-visible{background:#fde68a;color:#78350f}
.requirement-separator-place.is-selected{background:#198754;border-color:#146c43;color:#fff}.requirement-separator-place.is-selected:hover,.requirement-separator-place.is-selected:focus-visible{background:#157347;color:#fff}
.requirement-ungrouped-item:first-of-type>td{border-top-color:#e2e8f0}
.requirement-file-preview-body{min-height:260px;background:#f4f7fb;text-align:center}.requirement-file-preview-body iframe{display:block;width:100%;height:min(72vh,850px);border:0;background:#fff}.requirement-file-preview-body img{display:block;max-width:100%;max-height:72vh;margin:auto;object-fit:contain}
.replicate-record-summary{padding:.75rem .9rem;border:1px solid #cfe0ff;border-radius:.65rem;background:#f3f7ff}.replicate-record-summary strong{display:block;color:#173b7a}.replicate-position-list{display:grid;gap:.5rem}.replicate-position-option{display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.7rem .8rem;border:1px solid #d9e2ef;border-radius:.6rem;background:#fff}.replicate-position-option:has(input:checked){border-color:#4d83f3;background:#eef4ff}.replicate-position-option.is-disabled{background:#f5f6f8;color:#7b8492}.replicate-position-option label{display:flex;align-items:center;gap:.6rem;margin:0;cursor:pointer;flex:1}
.replicate-bulk-dialog{max-width:880px}.replicate-bulk-dialog .modal-header{padding:.5rem .8rem}.replicate-bulk-dialog .modal-header .modal-title{font-size:1.05rem}.replicate-bulk-dialog .modal-body{padding:.55rem .8rem}.replicate-bulk-dialog .modal-body .row{--bs-gutter-y:.35rem}.replicate-bulk-dialog .modal-body .d-flex.mb-2{margin-bottom:.35rem!important}.replicate-bulk-dialog .modal-footer{padding:.18rem .65rem;gap:.35rem;min-height:0}.replicate-bulk-dialog .modal-footer .btn{min-height:28px;padding:.2rem .55rem;font-size:.76rem;line-height:1.2;gap:.2rem}.replicate-bulk-dialog .modal-footer .btn i{margin-right:.2rem!important}.replicate-bulk-dialog .modal-body strong{font-size:.84rem}
.replicate-bulk-dialog .modal-body .row>.col-md-6+.col-md-6{border-left:1px solid #cbd5e1;padding-left:1rem}.replicate-bulk-dialog #confirmReplicateAllRequirementsBtn{background:#198754;border-color:#198754}.replicate-bulk-dialog #confirmReplicateAllRequirementsBtn:hover{background:#157347;border-color:#146c43}
@media(max-width:767.98px){.replicate-bulk-dialog .modal-body .row>.col-md-6+.col-md-6{border-left:0;border-top:1px solid #cbd5e1;padding-left:calc(var(--bs-gutter-x)*.5);padding-top:.6rem}}
.replicate-bulk-list{height:clamp(330px,65dvh,640px);max-height:calc(100dvh - 145px);overflow-y:auto;align-content:start;gap:.25rem}.replicate-bulk-list .replicate-position-option{justify-content:flex-start;align-items:flex-start;cursor:pointer;gap:.45rem;padding:.3rem .5rem;font-size:.82rem;line-height:1.25;border-radius:.45rem}.replicate-bulk-list .replicate-position-option .form-check-input{flex:none;margin-top:.05rem}.replicate-bulk-list .replicate-position-option>span{min-width:0;overflow-wrap:anywhere}.replicate-bulk-list .replicate-target-detail{display:block;color:#52627a;font-size:.72rem;margin-top:.08rem;line-height:1.25;font-weight:400;white-space:normal;overflow-wrap:anywhere}
@media(max-height:450px){.replicate-bulk-list{max-height:calc(100dvh - 160px)}}
</style>
<script>
window.pmiPersonalReadOnly = <?= $personalView ? 'true' : 'false' ?>;
window.pmiCanReplicateRequirement = <?= is_admin() ? 'true' : 'false' ?>;
window.pmiPersonalWorkerId = <?= $pmiWorkerId ?>;
window.canManageRequirementObservations = <?= (is_admin() || is_gestor_role()) ? 'true' : 'false' ?>;
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>




