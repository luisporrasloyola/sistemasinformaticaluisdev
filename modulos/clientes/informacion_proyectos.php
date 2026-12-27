<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('clientes.informacion_proyectos');

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$search = mb_substr($search, 0, 100, 'UTF-8');
$passFilter = is_string($_GET['pase'] ?? null) ? $_GET['pase'] : '';
if (!in_array($passFilter, ['', 'con', 'sin'], true)) $passFilter = '';
$dateFrom = is_string($_GET['desde'] ?? null) ? trim($_GET['desde']) : '';
$dateTo = is_string($_GET['hasta'] ?? null) ? trim($_GET['hasta']) : '';
$registrationDate = is_string($_GET['registro'] ?? null) ? trim($_GET['registro']) : '';
$dateError = '';
foreach ([$dateFrom, $dateTo, $registrationDate] as $dateValue) {
    if ($dateValue === '') continue;
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateValue);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $dateValue) $dateError = 'Ingrese fechas válidas.';
}
if (!$dateError && $dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) $dateError = 'La fecha desde no puede ser posterior a la fecha hasta.';
$page = max(1, (int) ($_GET['pagina'] ?? 1));
$perPage = 25;
// La misma condición se utiliza para buscar personal y para mostrar sus filas.
$requirementsTotal = "(SELECT COUNT(*) FROM client_pmi_general_position_requirements pr JOIN requirements_catalog rc ON rc.id=pr.requirement_id WHERE pr.client_id=h.client_id AND pr.project_id=h.project_id AND pr.position_id=pos.id)";
$requirementsComplete = "(SELECT COUNT(*) FROM client_pmi_general_position_requirements pr JOIN requirements_catalog rc ON rc.id=pr.requirement_id JOIN worker_requirements wr ON wr.id=(SELECT latest.id FROM worker_requirements latest WHERE latest.worker_id=h.subject_id AND latest.position_id=pr.position_id AND latest.requirement_id=pr.requirement_id ORDER BY latest.registration_date DESC,latest.id DESC LIMIT 1) WHERE pr.client_id=h.client_id AND pr.project_id=h.project_id AND pr.position_id=pos.id AND wr.end_date IS NOT NULL AND wr.end_date <> '0000-00-00')";
$formatsTotal = "(SELECT COUNT(DISTINCT fc.id) FROM client_pmi_format_documents fd JOIN client_pmi_format_catalog fc ON fc.id=fd.catalog_id AND fc.client_id=fd.client_id AND fc.project_id=fd.project_id WHERE fd.client_id=h.client_id AND fd.project_id=h.project_id)";
$formatsComplete = "(SELECT COUNT(DISTINCT fc.id) FROM client_pmi_format_documents fd JOIN client_pmi_format_catalog fc ON fc.id=fd.catalog_id AND fc.client_id=fd.client_id AND fc.project_id=fd.project_id JOIN client_pmi_habilitation_formats hf ON hf.habilitation_id=h.id AND hf.catalog_id=fc.id WHERE fd.client_id=h.client_id AND fd.project_id=h.project_id AND hf.end_date IS NOT NULL AND hf.end_date <> '0000-00-00')";
$customTotal = "(SELECT COUNT(*) FROM client_pmi_custom_requirements r JOIN client_pmi_custom_requirement_positions rp ON rp.requirement_id=r.id WHERE r.client_id=h.client_id AND r.project_id=h.project_id AND rp.position_id=pos.id AND rp.active=1)";
$customComplete = "(SELECT COUNT(*) FROM client_pmi_custom_requirements r JOIN client_pmi_custom_requirement_positions rp ON rp.requirement_id=r.id JOIN client_pmi_custom_requirement_records cr ON cr.requirement_id=r.id AND cr.position_id=rp.position_id AND cr.habilitation_id=h.id WHERE r.client_id=h.client_id AND r.project_id=h.project_id AND rp.position_id=pos.id AND rp.active=1 AND cr.end_date IS NOT NULL AND cr.end_date <> '0000-00-00')";
$totalDocs = "($requirementsTotal + $formatsTotal + $customTotal)";
$completeDocs = "($requirementsComplete + $formatsComplete + $customComplete)";
$today = date('Y-m-d');
// Un pase vencido excluye la habilitación de esta vista, incluso con documentos completos.
// Los pases históricos sin fecha de fin siguen disponibles hasta registrar una.
$hasPass = "(COALESCE(h.has_pass,0)=1 AND h.pass_file_path IS NOT NULL AND h.pass_file_path <> '')";
$passNotExpired = "(h.pass_end_date IS NULL OR h.pass_end_date = '0000-00-00' OR h.pass_end_date >= " . db()->quote($today) . ")";
// La vigencia de la habilitación también debe seguir vigente, aunque tenga pase cargado.
$validityNotExpired = "(h.end_date IS NULL OR h.end_date = '0000-00-00' OR h.end_date >= " . db()->quote($today) . ")";
$eligible = "($validityNotExpired AND (NOT $hasPass OR $passNotExpired) AND ($hasPass OR ($totalDocs > 0 AND 200 * $completeDocs >= 199 * $totalDocs)))";
$positionsJoin = " LEFT JOIN (SELECT hp.habilitation_id, p.id, p.name
    FROM client_pmi_habilitation_positions hp
    JOIN client_pmi_habilitations ph ON ph.id=hp.habilitation_id AND ph.area='personal'
    JOIN worker_positions wp ON wp.worker_id=ph.subject_id AND wp.position_id=hp.position_id
    JOIN client_pmi_general_positions gp ON gp.client_id=ph.client_id AND gp.project_id=ph.project_id AND gp.position_id=hp.position_id
    JOIN positions p ON p.id=hp.position_id) pos ON pos.habilitation_id=h.id";
$passCondition = $passFilter === 'con' ? "(COALESCE(h.has_pass,0)=1 AND h.pass_file_path IS NOT NULL AND h.pass_file_path <> '')"
    : ($passFilter === 'sin' ? "(COALESCE(h.has_pass,0)<>1 OR h.pass_file_path IS NULL OR h.pass_file_path='')" : '1=1');
$dateCondition = '1=1';
if ($dateError !== '') {
    $dateCondition = '1=0';
} elseif ($dateFrom !== '' || $dateTo !== '') {
    // Se incluyen vigencias que se cruzan con el rango, no solo las que comienzan dentro de él.
    $dateCondition = "(h.start_date IS NOT NULL AND h.end_date IS NOT NULL AND h.start_date <> '0000-00-00' AND h.end_date <> '0000-00-00'";
    if ($dateFrom !== '') $dateCondition .= ' AND h.end_date >= ' . db()->quote($dateFrom);
    if ($dateTo !== '') $dateCondition .= ' AND h.start_date <= ' . db()->quote($dateTo);
    $dateCondition .= ')';
}
if ($dateError === '' && $registrationDate !== '') $dateCondition .= ' AND h.registration_date = ' . db()->quote($registrationDate);
$where = ' WHERE EXISTS (SELECT 1 FROM client_project_assignments a WHERE a.project_id=p.id)';
$params = [];
if ($search !== '') {
    $term = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $where .= " AND (p.name LIKE :project ESCAPE '!' OR ap.ruc LIKE :ruc ESCAPE '!'
        OR EXISTS (SELECT 1 FROM client_pmi_habilitations h JOIN workers w ON w.id=h.subject_id
                   JOIN clients c ON c.id=h.client_id
                   JOIN client_project_assignments a ON a.client_id=h.client_id AND a.project_id=h.project_id
                   $positionsJoin WHERE h.project_id=p.id AND h.area='personal' AND h.is_hidden=0 AND $eligible AND $passCondition AND $dateCondition
                   AND (c.business_name LIKE :client ESCAPE '!' OR w.full_name LIKE :worker ESCAPE '!' OR w.document_number LIKE :document ESCAPE '!'
                        OR pos.name LIKE :position ESCAPE '!')))";
    $params = [':project' => $term, ':ruc' => $term, ':client' => $term, ':worker' => $term, ':document' => $term, ':position' => $term];
}
if ($passFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $registrationDate !== '' || $dateError !== '') {
    $where .= " AND EXISTS (SELECT 1 FROM client_pmi_habilitations h JOIN client_project_assignments a ON a.client_id=h.client_id AND a.project_id=h.project_id $positionsJoin WHERE h.project_id=p.id AND h.area='personal' AND h.is_hidden=0 AND $eligible AND $passCondition AND $dateCondition)";
}
$from = ' FROM client_project_catalog p LEFT JOIN attendance_projects ap ON ap.name=p.name';
$count = db()->prepare('SELECT COUNT(*)' . $from . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$query = db()->prepare('SELECT p.id,p.name,ap.id AS attendance_project_id,ap.ruc' . $from . $where . ' ORDER BY p.name,p.id LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $query->bindValue($key, $value, PDO::PARAM_STR);
$query->bindValue(':limit', $perPage, PDO::PARAM_INT);
$query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$query->execute();
$projects = $query->fetchAll();
$projectClients = [];
if ($projects) {
    $projectIds = array_map('intval', array_column($projects, 'id'));
    $clientQuery = db()->prepare('SELECT a.project_id,c.id,c.business_name FROM client_project_assignments a JOIN clients c ON c.id=a.client_id WHERE a.project_id IN (' . implode(',', array_fill(0, count($projectIds), '?')) . ') ORDER BY c.business_name,c.id');
    $clientQuery->execute($projectIds);
    foreach ($clientQuery as $row) $projectClients[(int) $row['project_id']][] = ['id'=>(int) $row['id'], 'name'=>$row['business_name']];
}
$expandedProjectId = max(0, (int) ($_GET['detalle'] ?? 0));
if (($search !== '' || $passFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $registrationDate !== '') && !isset($_GET['detalle']) && count($projects) === 1) $expandedProjectId = (int) $projects[0]['id'];
$detailsPage = max(1, (int) ($_GET['detalle_pagina'] ?? 1));
$detailsPages = 1;
$detailsTotal = 0;
$personnel = [];
if ($expandedProjectId && in_array($expandedProjectId, array_map('intval', array_column($projects, 'id')), true)) {
    // El avance es el mismo que muestra PMI: requisitos del puesto y formatos con fecha de fin.
    $detailFrom = " FROM client_pmi_habilitations h JOIN workers w ON w.id=h.subject_id JOIN clients c ON c.id=h.client_id
        JOIN client_project_assignments a ON a.client_id=h.client_id AND a.project_id=h.project_id
        $positionsJoin
        WHERE h.project_id=:project AND h.area='personal' AND h.is_hidden=0";
    $detailFrom .= " AND $eligible AND $passCondition AND $dateCondition";
    $detailParams = ['project' => $expandedProjectId];
    if ($search !== '') {
        $currentProject = current(array_filter($projects, static fn(array $item): bool => (int) $item['id'] === $expandedProjectId));
        $projectMatches = mb_stripos((string) $currentProject['name'], $search, 0, 'UTF-8') !== false
            || mb_stripos((string) ($currentProject['ruc'] ?? ''), $search, 0, 'UTF-8') !== false;
        if (!$projectMatches) {
            $detailFrom .= " AND (w.full_name LIKE :detail_worker ESCAPE '!' OR w.document_number LIKE :detail_document ESCAPE '!' OR c.business_name LIKE :detail_client ESCAPE '!' OR pos.name LIKE :detail_position ESCAPE '!')";
            $detailParams['detail_worker'] = $term;
            $detailParams['detail_document'] = $term;
            $detailParams['detail_client'] = $term;
            $detailParams['detail_position'] = $term;
        }
    }
    $detailCount = db()->prepare('SELECT COUNT(*)' . $detailFrom);
    $detailCount->execute($detailParams);
    $detailsTotal = (int) $detailCount->fetchColumn();
    $detailsPages = max(1, (int) ceil($detailsTotal / 10));
    $detailsPage = min($detailsPage, $detailsPages);
    $detailQuery = db()->prepare('SELECT h.id,h.client_id,h.project_id,h.subject_id,h.has_pass,h.pass_file_path,h.pass_end_date,h.has_validity,h.registration_date,h.start_date,h.end_date,w.full_name,w.document_number,c.business_name,pos.id AS position_id,pos.name AS position_name' . $detailFrom . ' ORDER BY w.full_name,h.id DESC,pos.name,pos.id LIMIT :limit OFFSET :offset');
    foreach ($detailParams as $key => $value) $detailQuery->bindValue(':' . $key, $value, $key === 'project' ? PDO::PARAM_INT : PDO::PARAM_STR);
    $detailQuery->bindValue(':limit', 10, PDO::PARAM_INT);
    $detailQuery->bindValue(':offset', ($detailsPage - 1) * 10, PDO::PARAM_INT);
    $detailQuery->execute();
    $personnel = $detailQuery->fetchAll();
}
$canManageProjects = current_user_can_module('control_personal.proyectos');
$canManageCatalog = current_user_can_module('clientes.informacion');
$canViewPmi = current_user_can_module('clientes.pmi');
$projectListUrl = static fn(array $extra = []): string => '?' . http_build_query(array_merge(['q'=>$search, 'pase'=>$passFilter, 'desde'=>$dateFrom, 'hasta'=>$dateTo, 'registro'=>$registrationDate, 'pagina'=>$page], $extra));
require __DIR__ . '/../../includes/header.php';
?>
<style>
.project-personnel-list { overflow-x: auto; }
.project-personnel-row { display: grid; grid-template-columns: minmax(190px,1.25fr) minmax(180px,1.15fr) minmax(155px,1fr) minmax(255px,1.65fr) minmax(180px,1.1fr); align-items: stretch; min-width: 960px; background: #f3f8fd; border-radius: 6px; margin-bottom: 5px; color: #173253; font-size: .66rem; line-height: 1.25; }
.project-personnel-row + .project-personnel-row { border-top: 1px solid #cbd5e1; }
.project-personnel-cell { min-width: 0; padding: 5px 7px; align-self: center; overflow-wrap: break-word; }
.project-personnel-cell + .project-personnel-cell { position: relative; }
.project-personnel-cell + .project-personnel-cell::before { content: ''; position: absolute; left: 0; top: 50%; height: 22px; width: 1px; background: #ccdae9; transform: translateY(-50%); }
.project-personnel-person { display: flex; align-items: center; flex-wrap: wrap; gap: 3px 5px; }
.project-personnel-person > small { flex-basis: 100%; }
.project-personnel-position-label { display: block; margin-bottom: 2px; }
.project-personnel-row .badge { max-width: 100%; font-size: .61rem; line-height: 1.15; white-space: normal; overflow-wrap: break-word; text-align: left; vertical-align: middle; }
.project-personnel-vigencia { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 6px; }
.project-personnel-action { text-align: center; }
.project-personnel-actions-wrap { display:flex; align-items:center; gap:5px; }
.project-personnel-actions-wrap .project-personnel-action { flex:1; min-width:0; }
.project-remove-position { flex:0 0 auto; padding:2px 5px; font-size:.68rem; line-height:1.2; }
.project-personnel-action .btn, .project-personnel-action > .badge { width: 100%; font-size: .63rem; white-space: normal; }
.project-personnel-row .project-personnel-action > .badge { text-align: center; }
.project-personnel-action .project-pass-download { display: flex; justify-content: center; align-items: center; min-height: 20px; padding: 2px 4px; border: 0; border-radius: 999px; background: #81c82b; color: #102f08; font-size: .5rem; font-weight: 700; text-align: center; line-height: 1.1; white-space: nowrap; text-decoration: none; }
.project-personnel-action .project-pass-download:hover, .project-personnel-action .project-pass-download:focus-visible { background: #70b51c; color: #102f08; }
.table tbody tr.project-details-row:hover td:first-child { box-shadow: none !important; }
.project-information-table { width: 100%; table-layout: fixed; }
.project-information-table .project-heading-name { width: 48%; }
.project-information-table .project-heading-ruc { width: 32%; }
.project-information-table .project-heading-actions { width: 20%; text-align: right; }
.project-information-table .project-main-actions { text-align: right; }
@media (min-width: 1600px) {
    .project-personnel-person > small { flex-basis: auto; }
    .project-personnel-position-label { display: inline; margin-bottom: 0; }
}
</style>
<div class="page-title"><div><h1>Información de proyectos</h1><p>Proyectos asociados a clientes.</p></div></div>
<div class="work-panel">
    <form class="d-flex justify-content-end align-items-center gap-2 flex-wrap mb-3" method="get" role="search">
        <label class="small text-muted" for="projectRegistrationDate">Registro</label>
        <input class="form-control form-control-sm" style="width:auto" id="projectRegistrationDate" name="registro" type="date" value="<?= e($registrationDate) ?>" aria-label="Fecha de registro de la habilitación">
        <label class="small text-muted" for="projectDateFrom">Desde</label>
        <input class="form-control form-control-sm" style="width:auto" id="projectDateFrom" name="desde" type="date" value="<?= e($dateFrom) ?>" aria-label="Vigencia desde">
        <label class="small text-muted" for="projectDateTo">Hasta</label>
        <input class="form-control form-control-sm" style="width:auto" id="projectDateTo" name="hasta" type="date" value="<?= e($dateTo) ?>" aria-label="Vigencia hasta">
        <label class="visually-hidden" for="projectPassFilter">Filtrar por pase</label>
        <select class="form-select form-select-sm" style="width:auto" id="projectPassFilter" name="pase" aria-label="Filtrar por pase">
            <option value="" <?= $passFilter === '' ? 'selected' : '' ?>>Todos los pases</option>
            <option value="con" <?= $passFilter === 'con' ? 'selected' : '' ?>>Con pase</option>
            <option value="sin" <?= $passFilter === 'sin' ? 'selected' : '' ?>>Sin pase</option>
        </select>
        <label class="visually-hidden" for="projectClientSearch">Buscar proyecto, cliente, RUC, personal o puesto</label>
        <input class="form-control form-control-sm" style="width:min(320px,100%)" id="projectClientSearch" name="q" type="search" maxlength="100" value="<?= e($search) ?>" placeholder="Proyecto, cliente, RUC, personal o puesto">
        <button class="btn btn-success btn-sm" type="submit">Buscar</button>
    </form>
    <?php if ($dateError !== ''): ?><div class="alert alert-warning py-2" role="alert"><?= e($dateError) ?></div><?php endif; ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 project-information-table">
        <thead><tr><th class="project-heading-name">Razón social</th><th class="project-heading-ruc">RUC</th><th class="project-heading-actions">Acciones</th></tr></thead><tbody>
        <?php foreach ($projects as $project): ?>
            <?php $isExpanded = $expandedProjectId === (int) $project['id']; ?>
            <tr><td><a class="text-decoration-none text-dark" href="<?= e($projectListUrl($isExpanded ? [] : ['detalle'=>(int) $project['id']])) ?>" aria-expanded="<?= $isExpanded ? 'true' : 'false' ?>"><i class="fa-solid <?= $isExpanded ? 'fa-caret-down' : 'fa-caret-right' ?> me-2" aria-hidden="true"></i><?= e($project['name']) ?></a></td><td><?= e(trim((string) ($project['ruc'] ?? '')) ?: '-') ?></td>
                <td class="text-nowrap project-main-actions"><?php if ($canManageProjects && !empty($project['attendance_project_id'])): ?><button type="button" class="btn btn-sm btn-outline-primary js-info-project-edit" data-id="<?= (int) $project['attendance_project_id'] ?>" data-name="<?= e($project['name']) ?>" data-ruc="<?= e($project['ruc'] ?? '') ?>" title="Editar proyecto" aria-label="Editar <?= e($project['name']) ?>"><i class="fa-solid fa-pen-to-square"></i></button><?php endif; ?>
                    <?php if ($canManageCatalog && ($canManageProjects || empty($project['attendance_project_id']))): ?><button type="button" class="btn btn-sm btn-outline-danger js-info-project-delete" data-id="<?= (int) $project['id'] ?>" data-name="<?= e($project['name']) ?>" title="Eliminar proyecto" aria-label="Eliminar <?= e($project['name']) ?>"><i class="fa-solid fa-trash"></i></button><?php endif; ?>
                    <?php if ($canViewPmi): ?><button type="button" class="btn btn-sm btn-outline-secondary js-project-documents" data-id="<?= (int) $project['id'] ?>" data-name="<?= e($project['name']) ?>" data-clients="<?= e(json_encode($projectClients[(int) $project['id']] ?? [], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>" title="Configurar requisitos y formatos" aria-label="Configurar requisitos y formatos de <?= e($project['name']) ?>"><i class="fa-solid fa-gear" aria-hidden="true"></i></button><?php endif; ?>
                    <?php if (!$canManageCatalog && !$canManageProjects): ?>—<?php endif; ?></td></tr>
            <?php if ($isExpanded): ?><tr class="project-details-row"><td colspan="3" class="p-2 bg-light">
                <div class="project-personnel-list">
                <?php foreach ($personnel as $person): $personId=(int) $person['id']; $passExpired=!empty($person['pass_end_date']) && $person['pass_end_date'] < $today; $passAvailable=(int) $person['has_pass'] === 1 && !empty($person['pass_file_path']) && !$passExpired; $positionName = $person['position_name']; ?>
                    <div class="project-personnel-row">
                        <div class="project-personnel-cell project-personnel-person"><span class="badge text-bg-success">PERSONAL</span><strong><?= e($person['full_name']) ?></strong><small class="text-muted"><?= e($person['document_number'] ?: '-') ?></small></div>
                        <div class="project-personnel-cell"><?= e($person['business_name']) ?></div>
                        <div class="project-personnel-cell"><span class="text-muted project-personnel-position-label">Puesto:</span> <?php if ($positionName !== null): ?><span class="badge text-bg-primary me-1"><?= e($positionName) ?></span><?php else: ?>—<?php endif; ?></div>
                        <div class="project-personnel-cell project-personnel-vigencia"><strong>Vigencia</strong> <span><span class="text-muted">Registro:</span> <?= !empty($person['registration_date']) ? e(date('d/m/Y', strtotime($person['registration_date']))) : '-' ?></span> <span><span class="text-muted">Inicio:</span> <?= !empty($person['start_date']) ? e(date('d/m/Y', strtotime($person['start_date']))) : '-' ?></span> <span><span class="text-muted">Fin:</span> <?= !empty($person['end_date']) ? e(date('d/m/Y', strtotime($person['end_date']))) : '-' ?></span></div>
                        <div class="project-personnel-cell project-personnel-actions-wrap"><div class="project-personnel-action"><?php if ($passAvailable && $canViewPmi): ?><a class="btn project-pass-download" href="<?= e(APP_URL . '/modulos/clientes/pmi_habilitaciones_pase_archivo.php?' . http_build_query(['cliente_id'=>(int) $person['client_id'],'proyecto_id'=>(int) $person['project_id'],'habilitacion_id'=>$personId,'descargar'=>1])) ?>">HABILITADO - descargar pase</a><?php elseif ($passAvailable): ?><span class="badge text-bg-secondary">Pase disponible</span><?php elseif ($passExpired && !empty($person['pass_file_path'])): ?><span class="badge text-bg-light border text-dark">Pase vencido</span><?php else: ?><span class="badge text-bg-light border text-dark">Sin pase cargado</span><?php endif; ?></div><?php if ($canViewPmi && !empty($person['position_id'])): ?><button class="btn btn-outline-danger project-remove-position js-remove-habilitation-position" type="button" data-client="<?= (int)$person['client_id'] ?>" data-project="<?= (int)$person['project_id'] ?>" data-habilitation="<?= $personId ?>" data-position="<?= (int)$person['position_id'] ?>" data-worker="<?= e($person['full_name']) ?>" data-position-name="<?= e($positionName) ?>" title="Quitar puesto de la habilitación" aria-label="Quitar <?= e($positionName) ?> de <?= e($person['full_name']) ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button><?php endif; ?></div>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php if (!$personnel): ?><div class="text-muted small p-2">No hay personal con avance completo o pase cargado para este proyecto.</div><?php endif; ?>
                <?php if ($detailsPages > 1): ?><nav class="d-flex justify-content-end align-items-center gap-2 small" aria-label="Páginas de personal"><span>Página <?= $detailsPage ?> de <?= $detailsPages ?> · <?= $detailsTotal ?> registros</span><?php if ($detailsPage > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($projectListUrl(['detalle'=>$expandedProjectId,'detalle_pagina'=>$detailsPage-1])) ?>">Anterior</a><?php endif; ?><?php if ($detailsPage < $detailsPages): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($projectListUrl(['detalle'=>$expandedProjectId,'detalle_pagina'=>$detailsPage+1])) ?>">Siguiente</a><?php endif; ?></nav><?php endif; ?>
            </td></tr><?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$projects): ?><tr><td colspan="3" class="text-center text-muted py-4"><?= ($search !== '' || $passFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $registrationDate !== '') ? 'No se encontraron proyectos para estos filtros.' : 'No hay proyectos asociados a clientes.' ?></td></tr><?php endif; ?>
        </tbody></table></div>
    <?php if ($pages > 1): ?><nav class="d-flex justify-content-end align-items-center gap-2 mt-3" aria-label="Páginas de proyectos"><span class="small text-muted">Página <?= $page ?> de <?= $pages ?> · <?= $total ?> proyectos</span><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q'=>$search,'pase'=>$passFilter,'desde'=>$dateFrom,'hasta'=>$dateTo,'registro'=>$registrationDate,'pagina'=>$page-1])) ?>">Anterior</a><?php endif; ?><?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q'=>$search,'pase'=>$passFilter,'desde'=>$dateFrom,'hasta'=>$dateTo,'registro'=>$registrationDate,'pagina'=>$page+1])) ?>">Siguiente</a><?php endif; ?></nav><?php endif; ?>
</div>
<?php if ($canViewPmi): ?>
<div class="modal fade" id="projectDocumentsModal" tabindex="-1" aria-labelledby="projectDocumentsTitle" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="projectDocumentsTitle">Requisitos y formatos</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
    <div class="modal-body"><label class="form-label" for="projectDocumentsClient">Cliente</label><select class="form-select mb-3" id="projectDocumentsClient"></select><iframe id="projectDocumentsFrame" title="Administrar requisitos y formatos" style="width:100%;height:65vh;border:0" loading="lazy"></iframe></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cerrar</button></div>
</div></div></div>
<?php endif; ?>
<?php if ($canManageProjects): ?>
<div class="modal fade" id="infoProjectEditModal" tabindex="-1" aria-labelledby="infoProjectEditTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="infoProjectEditForm">
    <div class="modal-header"><h2 class="modal-title fs-5" id="infoProjectEditTitle">Editar proyecto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
    <div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" id="infoProjectEditId"><label class="form-label" for="infoProjectEditName">Nombre del proyecto</label><input class="form-control" id="infoProjectEditName" name="name" maxlength="180" required><label class="form-label mt-3" for="infoProjectEditRuc">RUC <span class="text-muted">(opcional)</span></label><input class="form-control" id="infoProjectEditRuc" name="ruc"></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">Guardar</button></div>
</form></div></div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.js-remove-habilitation-position').forEach(button => button.addEventListener('click', async () => {
        const result = await Swal.fire({icon:'warning',title:'¿Quitar este puesto?',text:'Se quitará «' + button.dataset.positionName + '» de la habilitación de ' + button.dataset.worker + '. Los demás puestos y archivos se conservarán.',showCancelButton:true,confirmButtonText:'Sí, quitar',cancelButtonText:'Cancelar',confirmButtonColor:'#dc3545'});
        if (!result.isConfirmed) return;
        button.disabled = true;
        const body = new FormData();
        body.set('csrf_token', <?= json_encode(csrf_token()) ?>); body.set('client_id',button.dataset.client); body.set('proyecto_id',button.dataset.project); body.set('habilitation_id',button.dataset.habilitation); body.set('position_id',button.dataset.position);
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/modulos/clientes/pmi_quitar_puesto.php') ?>,{method:'POST',body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo quitar el puesto.');
            location.reload();
        } catch (error) { button.disabled=false; Swal.fire('Atención',error.message,'warning'); }
    }));
    const documentsModal = document.getElementById('projectDocumentsModal');
    const documentsClient = document.getElementById('projectDocumentsClient');
    const documentsFrame = document.getElementById('projectDocumentsFrame');
    let documentsProject = '';
    function loadProjectDocuments() {
        if (!documentsClient?.value) { documentsFrame.removeAttribute('src'); return; }
        const url = new URL(<?= json_encode(APP_URL . '/modulos/clientes/pmi.php') ?>, location.origin);
        url.search = new URLSearchParams({cliente_id: documentsClient.value, proyecto_id: documentsProject, gestion_proyecto: '1', tab: 'requisitos'}).toString();
        documentsFrame.src = url.href;
    }
    document.querySelectorAll('.js-project-documents').forEach(button => button.addEventListener('click', () => {
        documentsProject = button.dataset.id;
        document.getElementById('projectDocumentsTitle').textContent = 'Requisitos y formatos · ' + button.dataset.name;
        documentsClient.replaceChildren();
        JSON.parse(button.dataset.clients || '[]').forEach(client => documentsClient.add(new Option(client.name, client.id)));
        loadProjectDocuments();
        bootstrap.Modal.getOrCreateInstance(documentsModal).show();
    }));
    documentsClient?.addEventListener('change', loadProjectDocuments);
    documentsModal?.addEventListener('hidden.bs.modal', () => { documentsFrame.removeAttribute('src'); location.reload(); });
    const editElement = document.getElementById('infoProjectEditModal');
    const editForm = document.getElementById('infoProjectEditForm');
    document.querySelectorAll('.js-info-project-edit').forEach(button => button.addEventListener('click', () => {
        if (!editElement || !editForm) return;
        document.getElementById('infoProjectEditId').value = button.dataset.id || '';
        document.getElementById('infoProjectEditName').value = button.dataset.name || '';
        document.getElementById('infoProjectEditRuc').value = button.dataset.ruc || '';
        bootstrap.Modal.getOrCreateInstance(editElement).show();
    }));
    editForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editForm.reportValidity()) return;
        const button = editForm.querySelector('[type="submit"]');
        button.disabled = true;
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/servicios/control_personal/guardar_proyecto.php') ?>, {method:'POST', body:new FormData(editForm)});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el proyecto.');
            window.location.reload();
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); button.disabled = false; }
    });
    document.querySelectorAll('.js-info-project-delete').forEach(button => button.addEventListener('click', async () => {
        const result = await Swal.fire({icon:'warning', title:'¿Eliminar proyecto?', text:'El proyecto «' + button.dataset.name + '» se eliminará de Clientes y Control de personal.', showCancelButton:true, confirmButtonText:'Sí, eliminar', cancelButtonText:'Cancelar', confirmButtonColor:'#dc3545'});
        if (!result.isConfirmed) return;
        button.disabled = true;
        const body = new FormData();
        body.append('csrf_token', <?= json_encode(csrf_token()) ?>);
        body.append('action', 'delete');
        body.append('project_id', button.dataset.id);
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/modulos/clientes/proyectos_catalogo.php') ?>, {method:'POST', body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el proyecto.');
            window.location.reload();
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); button.disabled = false; }
    }));
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
