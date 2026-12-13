<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/status_alerts.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
$projectManagement = ($_GET['gestion_proyecto'] ?? '') === '1';
if ($projectManagement) require_module_access('clientes.informacion_proyectos');

$clientId = max(0, (int) ($_GET['cliente_id'] ?? 0));
$requestedTab = $_GET['tab'] ?? 'requisitos';
$activeTab = in_array($requestedTab, ['requisitos', 'formatos', 'personal'], true) ? $requestedTab : 'requisitos';
if ($projectManagement && $activeTab === 'personal') $activeTab = 'requisitos';
$client = null;
$contacts = [];
$clientProjects = [];
$projectId = 0;
$general = ['personal' => [], 'equipos' => []];
$positionRequirements = [];
$customPositionRequirements = [];
$customRequirementCatalog = [];
$equipmentRequirements = [];
$activeEquipmentId = 0;
$legacyEquipmentDocuments = [];
$activePositionId = 0;
$activeGeneralCategory = ($_GET['categoria'] ?? '') === 'equipos' ? 'equipos' : 'personal';
$baseDocuments = [];
$baseFolders = [];
$formatDocuments = [];
$formatFolders = [];
if ($clientId) {
    $stmt = db()->prepare('SELECT id, business_name, ruc, photo_path FROM clients WHERE id = :id');
    $stmt->execute(['id' => $clientId]);
    $client = $stmt->fetch();
    if (!$client) { http_response_code(404); exit('Cliente no encontrado.'); }
    $projectStmt = db()->prepare('SELECT p.id, p.name FROM client_project_assignments a JOIN client_project_catalog p ON p.id = a.project_id WHERE a.client_id = ? ORDER BY p.name, p.id');
    $projectStmt->execute([$clientId]);
    $clientProjects = $projectStmt->fetchAll();
    try { $projectId = pmi_project_id($clientId, $_GET); }
    catch (DomainException $error) { http_response_code(404); exit(e($error->getMessage())); }
    if ($activeTab === 'personal') require __DIR__ . '/pmi_habilitaciones_data.php';
    $stmt = db()->prepare('SELECT name, position, phone, email FROM client_contacts WHERE client_id = :id ORDER BY sort_order, id');
    $stmt->execute(['id' => $clientId]);
    $contacts = $stmt->fetchAll();
    if ($activeTab === 'requisitos') {
    $stmt = db()->prepare('SELECT gp.position_id AS source_id, p.name AS personal_name FROM client_pmi_general_positions gp JOIN positions p ON p.id = gp.position_id WHERE gp.client_id = :id AND gp.project_id = :project_id ORDER BY p.name, p.id');
    $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
    $general['personal'] = $stmt->fetchAll();
    $availablePositionIds = array_map('intval', array_column($general['personal'], 'source_id'));
    $requestedPositionId = (int) ($_GET['puesto_id'] ?? 0);
    $activePositionId = in_array($requestedPositionId, $availablePositionIds, true) ? $requestedPositionId : ($availablePositionIds[0] ?? 0);
    $stmt = db()->prepare('SELECT pr.position_id, pr.requirement_id, rc.name FROM client_pmi_general_position_requirements pr JOIN requirements_catalog rc ON rc.id = pr.requirement_id WHERE pr.client_id = :id AND pr.project_id = :project_id ORDER BY pr.position_id, CASE WHEN pr.sort_order = 0 THEN 2147483647 ELSE pr.sort_order END, rc.name, rc.id');
    $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
    foreach ($stmt as $row) $positionRequirements[(int) $row['position_id']][] = $row;
    $stmt = db()->prepare('SELECT id,name FROM client_pmi_custom_requirements WHERE client_id=? AND project_id=? ORDER BY name,id');
    $stmt->execute([$clientId,$projectId]); $customRequirementCatalog = $stmt->fetchAll();
    $stmt = db()->prepare('SELECT rp.position_id,r.id,r.name FROM client_pmi_custom_requirements r JOIN client_pmi_custom_requirement_positions rp ON rp.requirement_id=r.id WHERE r.client_id=? AND r.project_id=? AND rp.active=1 ORDER BY CASE WHEN rp.sort_order=0 THEN 2147483647 ELSE rp.sort_order END,r.name,r.id');
    $stmt->execute([$clientId,$projectId]);
    foreach ($stmt as $row) $customPositionRequirements[(int) $row['position_id']][] = $row;
    $stmt = db()->prepare("SELECT gi.category, gi.source_id, dc.nombre AS equipment_document_name
        FROM client_pmi_general_items gi
        JOIN maquinaria_documentos_catalogo dc ON dc.id = gi.source_id
        WHERE gi.client_id = :id AND gi.project_id = :project_id AND gi.category = 'equipos' ORDER BY dc.nombre, gi.source_id");
    $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
    foreach ($stmt->fetchAll() as $row) if ($row['equipment_document_name'] !== null) $legacyEquipmentDocuments[] = $row;
    $stmt = db()->prepare('SELECT ge.equipment_id AS source_id, m.equipo, m.serie_placa FROM client_pmi_general_equipment ge JOIN maquinarias m ON m.id=ge.equipment_id WHERE ge.client_id=? AND ge.project_id=? ORDER BY m.equipo,m.serie_placa,m.id');
    $stmt->execute([$clientId, $projectId]);
    $general['equipos'] = $stmt->fetchAll();
    $equipmentIds = array_map('intval', array_column($general['equipos'], 'source_id'));
    $requestedEquipmentId = (int) ($_GET['equipo_id'] ?? 0);
    $activeEquipmentId = in_array($requestedEquipmentId, $equipmentIds, true) ? $requestedEquipmentId : ($equipmentIds[0] ?? 0);
    $stmt = db()->prepare('SELECT er.equipment_id, er.document_id, dc.nombre FROM client_pmi_general_equipment_requirements er JOIN maquinaria_documentos_catalogo dc ON dc.id=er.document_id WHERE er.client_id=? AND er.project_id=? ORDER BY er.equipment_id, er.sort_order,dc.nombre,dc.id');
    $stmt->execute([$clientId, $projectId]);
    foreach ($stmt as $row) $equipmentRequirements[(int) $row['equipment_id']][] = $row;
    $stmt = db()->prepare('SELECT d.id, d.name, bc.id AS catalog_id, d.registration_date, d.start_date, d.end_date, d.file_path, d.created_at, COALESCE(u.name, \'—\') AS registered_by, fi.folder_id FROM client_pmi_base_documents d LEFT JOIN users u ON u.id = d.registered_by_user_id LEFT JOIN client_pmi_base_folder_items fi ON fi.document_id = d.id LEFT JOIN client_pmi_base_catalog bc ON bc.client_id = d.client_id AND bc.project_id = d.project_id AND bc.name = d.name WHERE d.client_id = :id AND d.project_id = :project_id ORDER BY d.name, d.id');
    $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
    $baseDocuments = $stmt->fetchAll();
    $stmt = db()->prepare('SELECT id, name FROM client_pmi_base_folders WHERE client_id = :id AND project_id = :project_id ORDER BY name, id');
    $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
    $baseFolders = $stmt->fetchAll();
    }
    if ($activeTab === 'formatos') {
    try {
        $stmt = db()->prepare("SELECT d.id, d.catalog_id, c.name, d.registration_date, d.start_date, d.end_date, d.file_path, d.link_url, d.created_at, COALESCE(u.name, '—') AS registered_by, fi.folder_id FROM client_pmi_format_documents d JOIN client_pmi_format_catalog c ON c.id = d.catalog_id AND c.project_id = d.project_id LEFT JOIN users u ON u.id = d.registered_by_user_id LEFT JOIN client_pmi_format_folder_items fi ON fi.document_id = d.id WHERE d.client_id = :id AND d.project_id = :project_id ORDER BY c.name, d.id");
        $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
        $formatDocuments = $stmt->fetchAll();
        $stmt = db()->prepare('SELECT id, name FROM client_pmi_format_folders WHERE client_id = :id AND project_id = :project_id ORDER BY name, id');
        $stmt->execute(['id' => $clientId, 'project_id' => $projectId]);
        $formatFolders = $stmt->fetchAll();
    } catch (PDOException $e) {
        // La sección permanece vacía hasta ejecutar database/pmi_clientes_formatos.sql.
    }
    }
}
require __DIR__ . '/../../includes/header.php';
?>
<?php if ($projectManagement): ?>
<style>
.sidebar,.sidebar-backdrop,.topbar,.page-title,.pmi-client-selector,.pmi-client-profile-column,.client-pmi-tabs [data-tab="personal"] {display:none!important}
.app-main{margin:0!important;width:100%!important;min-width:0!important;padding:0!important}
.pmi-work-column{width:100%!important;max-width:100%!important;flex:0 0 100%!important}
</style>
<?php elseif ($activeTab !== 'personal'): ?>
<style>
.client-pmi-general-add,.client-pmi-position-add,#createBaseFolder,#addBaseDocument,#createFormatFolder,#addFormatDocument,.edit-base-document,.edit-format-document,.edit-base-folder,.edit-format-folder,
.client-pmi-view form[action*="pmi_guardar.php"],.client-pmi-view form[action*="pmi_formatos_guardar.php"] {display:none!important}
.client-pmi-draggable-requirement {cursor:default!important}
</style>
<?php endif; ?>
<style>
.client-pmi-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}
.client-pmi-tabs button{min-height:34px;border-radius:18px;font-weight:700;font-size:.74rem;letter-spacing:.015em;padding:6px 15px;background:#fff;transition:background .15s ease,box-shadow .15s ease,transform .15s ease}
.client-pmi-tabs button:hover{transform:translateY(-1px);box-shadow:0 3px 9px rgba(29,61,117,.1)}
.client-pmi-tabs button:focus-visible{outline:3px solid #9cc5ff;outline-offset:2px}
.client-pmi-tabs button[data-tab="requisitos"]{border:1.5px solid #8955ff;color:#743adf}.client-pmi-tabs button[data-tab="formatos"]{border:1.5px solid #21a6fa;color:#1286d4}.client-pmi-tabs button[data-tab="personal"]{border:1.5px solid #198b66;color:#147655}
.client-pmi-tabs button.active[data-tab="requisitos"]{background:#8353ee;color:white}.client-pmi-tabs button.active[data-tab="formatos"]{background:#1495e0;color:white}.client-pmi-tabs button.active[data-tab="personal"]{background:#168764;color:white}
.client-pmi-heading{background:#f3f6fb;color:#284672;font-size:.82rem;font-weight:750;letter-spacing:.045em;padding:11px 14px;border-left:3px solid #9bb7e8;border-radius:7px;margin:20px 0 12px}
.client-pmi-profile{min-width:0;overflow:hidden}
.client-pmi-profile-photo{display:block;width:auto;height:auto;max-width:100%;max-height:150px;margin-inline:auto;object-fit:contain;border-radius:10px;border:1px solid #d1dbea;background:#eef2f8;cursor:pointer}.client-pmi-profile-photo:focus-visible{outline:3px solid #2563eb;outline-offset:3px}
.client-pmi-photo-actions{display:flex;flex-direction:column;align-items:center;gap:.4rem;margin:.5rem 0 .9rem}.client-pmi-photo-actions .btn{font-size:.78rem;font-weight:700}.client-pmi-photo-actions .btn-primary{background:#2563eb;border-color:#2563eb}.client-pmi-photo-actions .btn-primary:hover{background:#1d4ed8;border-color:#1d4ed8}
.client-pmi-details{margin:0;display:grid;gap:11px}
.client-pmi-details>div{min-width:0;display:grid;grid-template-columns:minmax(82px,41%) minmax(0,1fr);align-items:start;gap:8px}
.client-pmi-details dt{min-width:0;color:#536783;font-size:.77rem;font-weight:650;line-height:1.38}
.client-pmi-details dd{min-width:0;margin:0;color:#142742;font-size:.8rem;font-weight:700;line-height:1.38;overflow-wrap:anywhere}
.client-pmi-project-field{margin-top:15px;margin-bottom:16px}
.client-pmi-project-field .form-label{margin-bottom:5px;color:#536783;font-size:.77rem;font-weight:700}
.client-pmi-project-field .form-select{min-height:34px;font-size:.8rem;color:#142742}
.client-pmi-contacts-section{margin-top:17px;padding-top:14px;border-top:1px solid #dfe8f3}
.client-pmi-contacts-label{padding:8px 10px;border-radius:6px;background:#eaf7f2}
.client-pmi-contacts-label dt{color:#166b55}
.client-pmi-contact-list{display:grid;gap:9px;min-width:0;margin-top:10px}
.client-pmi-contact{min-width:0;border:1px solid #d7e9e2;border-radius:9px;padding:11px;background:#fff;box-shadow:0 2px 6px rgba(22,107,85,.04);overflow-wrap:anywhere;transition:border-color .15s ease,box-shadow .15s ease}
.client-pmi-contact:hover{border-color:#9ccdbd;box-shadow:0 4px 11px rgba(22,107,85,.08)}
.client-pmi-contact-head{min-width:0;margin-bottom:8px}
.client-pmi-contact-name{min-width:0;line-height:1.3}
.client-pmi-contact strong{display:block;color:#185d4b;font-size:.8rem;font-weight:750;overflow-wrap:anywhere}
.client-pmi-contact-role{display:block;margin-top:2px;color:#657994;font-size:.72rem;overflow-wrap:anywhere}
.client-pmi-contact-line{display:flex;align-items:flex-start;gap:7px;margin-top:4px;color:#4c627f;font-size:.74rem;line-height:1.35;overflow-wrap:anywhere}
.client-pmi-contact-line i{flex:0 0 12px;margin-top:2px;color:#5eaa91;font-size:.68rem}
.client-pmi-contact-line span{min-width:0;overflow-wrap:anywhere}
.client-pmi-base-toolbar{display:flex;justify-content:flex-end;align-items:center;flex-wrap:wrap;gap:7px;margin:0 0 10px}
.client-pmi-base-toolbar .btn{min-height:36px;padding:6px 10px;font-size:.76rem;font-weight:650;white-space:nowrap}
.client-pmi-general-section,.client-pmi-base-section{margin:20px 0 16px;border:1px solid #dce6f2;border-radius:11px;overflow:hidden;background:#fff;box-shadow:0 2px 8px rgba(36,65,105,.04)}
.work-panel .client-pmi-general-section .client-pmi-heading,.work-panel .client-pmi-base-section .client-pmi-heading{margin:0!important;padding:8px 15px;border:0;border-bottom:1px solid #e0e8f2;border-radius:0}
.client-pmi-general-inner{padding:10px 15px 12px}
.client-pmi-base-section{margin-top:16px}
.client-pmi-base-inner{padding:10px 15px 12px}
.client-pmi-base-inner .table{margin-bottom:0}
.client-pmi-general-tabs{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.client-pmi-general-tab-group{display:inline-flex;align-items:stretch;border:1.5px solid #8c78a3;border-radius:18px;overflow:hidden;background:#fff;color:#67547d}
.client-pmi-general-tab-group[data-category="equipos"]{border-color:#eb9b51;color:#b7621f}
.client-pmi-general-tab-group.is-active{background:#f1edf6}.client-pmi-general-tab-group.is-active[data-category="equipos"]{background:#fff4e9}
.client-pmi-general-tab,.client-pmi-general-add{border:0;background:transparent;color:inherit;font-size:.78rem;font-weight:700;line-height:1.2}
.client-pmi-general-tab{padding:8px 13px}.client-pmi-general-add{padding:8px 11px;border-left:1px solid currentColor}
.client-pmi-general-tab:hover,.client-pmi-general-add:hover{background:rgba(100,82,157,.09)}
.client-pmi-general-tab:focus-visible,.client-pmi-general-add:focus-visible{outline:2px solid #2563eb;outline-offset:-2px}
.client-pmi-general-panel{min-height:118px;padding:4px 13px 12px;border:1px solid #e0e7f1;border-radius:10px;background:#fff}
.client-pmi-general-content ul{list-style:none;margin:0;padding:0}.client-pmi-general-content li{display:flex;align-items:flex-start;gap:9px;padding:7px 3px;color:#334a68;font-size:.84rem;font-weight:550;line-height:1.35;border-bottom:1px solid #f0f3f8}
.client-pmi-general-content li:last-child{border-bottom:0}
.client-pmi-general-content li::before{content:"";width:6px;height:6px;flex:0 0 6px;border-radius:50%;background:#8c78a3;margin-top:.42em}
.client-pmi-general-content[data-category-body="equipos"] li::before{background:#e6a86f}
.client-pmi-general-content[hidden],.client-pmi-view[hidden]{display:none!important}
.client-pmi-position-list{display:flex;align-items:flex-start;flex-wrap:wrap;gap:12px;padding:8px 0}
.client-pmi-position{min-width:0;max-width:100%}
.client-pmi-position-group{display:inline-flex;align-items:stretch;max-width:100%;border:1.5px solid #8c78a3;border-radius:18px;overflow:hidden;background:#f1edf6;color:#67547d}
.client-pmi-position-name{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;padding:8px 13px;font-size:.78rem;font-weight:700;line-height:1.2}
.client-pmi-position-add{flex:none;padding:8px 11px;border:0;border-left:1px solid currentColor;background:transparent;color:inherit;font-size:.78rem;line-height:1.2}
.client-pmi-position-add:hover{background:rgba(100,82,157,.09)}
.client-pmi-position-add:focus-visible{outline:2px solid #2563eb;outline-offset:-2px}
.client-pmi-position-requirements{display:flex;flex-direction:column;align-items:flex-start;gap:5px;margin-top:7px}
.client-pmi-position-requirements .client-pmi-draggable-requirement{cursor:grab;user-select:none}.client-pmi-position-requirements .client-pmi-draggable-requirement:active{cursor:grabbing}.client-pmi-draggable-requirement.is-dragging{opacity:.4}.client-pmi-draggable-requirement.is-drop-target{outline:2px solid #8353ee;outline-offset:2px}
.client-pmi-position-group.is-active{background:#7853ad;border-color:#7853ad;color:#fff}
.client-pmi-position-group.is-active .client-pmi-position-add{border-left-color:rgba(255,255,255,.7)}
.client-pmi-position-group.is-active .client-pmi-position-add:hover,.client-pmi-position-group.is-active .client-pmi-position-tab:hover{background:rgba(255,255,255,.14)}
.client-pmi-position-tab{min-width:0;padding:8px 13px;border:0;background:transparent;color:inherit;font-size:.78rem;font-weight:700;line-height:1.2;text-align:left}
.client-pmi-position-panel{padding:5px 0 3px}
.client-pmi-position-panel[hidden]{display:none!important}
.client-pmi-pick-list{max-height:360px;overflow:auto}.client-pmi-pick-row{display:flex;gap:9px;align-items:center;padding:8px 10px;border-bottom:1px solid #edf1f7;cursor:pointer}
.client-pmi-pick-row[hidden]{display:none}
.client-pmi-folder-dialog{max-width:600px}
.client-pmi-folder-modal .modal-content{border:0;border-radius:7px;padding:24px 28px 22px}
.client-pmi-folder-modal .modal-title{text-align:center;color:#555;font-size:1.75rem;font-weight:700;margin-bottom:20px}
.client-pmi-folder-modal .form-label{font-weight:700;color:#344259}
.client-pmi-folder-modal .form-control{min-height:48px}
.client-pmi-folder-select-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:16px 0 8px;color:#555;font-size:1.1rem;font-weight:700}
.client-pmi-folder-select-heading label{font-size:.9rem;font-weight:400;white-space:nowrap}
.client-pmi-folder-list{display:grid;gap:8px;max-height:280px;overflow:auto}
.client-pmi-folder-choice{display:flex;align-items:center;gap:9px;border:1px solid #d9e1eb;border-radius:6px;padding:8px 10px;cursor:pointer;color:#555}
.client-pmi-folder-choice:hover{border-color:#a9bce0;background:#f8faff}
.client-pmi-folder-choice[hidden]{display:none!important}
.client-pmi-folder-choice .form-check-input{margin:0;flex:none}
.client-pmi-folder-actions{display:flex;justify-content:center;gap:10px;margin-top:24px}
.client-pmi-folder-actions .btn{min-height:42px;font-weight:650}
.client-pmi-folder-actions .btn-primary{background:#7060df;border-color:#7060df}
.client-pmi-folder-header .client-pmi-folder-heading{background:#e8f1ff!important;padding:.6rem .85rem!important;border-left:4px solid #3b6fec;border-top:1px solid #cbdcff;border-right:1px solid #cbdcff;border-bottom:1px solid #cbdcff;border-radius:.6rem}
.client-pmi-folder-header.is-open .client-pmi-folder-heading{border-radius:.6rem .6rem 0 0}
.client-pmi-folder-toggle{display:inline-flex;align-items:center;gap:.65rem;padding:0;border:0;background:transparent;color:#173b7a;text-align:left}
.client-pmi-folder-icon{display:inline-grid;place-items:center;flex:none;width:2rem;height:2rem;border-radius:.45rem;background:#d5e4ff;color:#2459bf}
.client-pmi-folder-label{display:flex;flex-direction:column;gap:.05rem}
.client-pmi-folder-label strong{font-size:.9rem}.client-pmi-folder-label small{font-size:.73rem;color:#49658d}
.client-pmi-folder-toggle:hover strong{text-decoration:underline}
.client-pmi-folder-item>td{background:#f6f9ff!important;border-bottom-color:#dce8fb!important}
.client-pmi-folder-item>td:first-child{border-left:4px solid #3b6fec}
.client-pmi-folder-item>td:last-child{border-right:1px solid #cbdcff}
.client-pmi-folder-item.is-last>td{border-bottom:1px solid #cbdcff!important}
.client-pmi-folder-gap>td{height:.65rem;padding:0!important;border:0!important;background:#fff!important}
#clientBaseTable .client-pmi-folder-header:hover>td:first-child,#clientBaseTable .client-pmi-folder-item:hover>td:first-child,#clientFormatTable .client-pmi-folder-header:hover>td:first-child,#clientFormatTable .client-pmi-folder-item:hover>td:first-child{box-shadow:none!important}
#clientBaseTable tr[hidden],#clientFormatTable tr[hidden]{display:none!important}
.client-pmi-preview-body{min-height:260px;background:#f4f7fb;text-align:center}
.client-pmi-preview-body iframe{display:block;width:100%;height:min(72vh,850px);border:0;background:#fff}
.client-pmi-preview-body img{display:block;max-width:100%;max-height:72vh;margin:auto;object-fit:contain}
.habilitation-position-row[hidden]{display:none!important}
.habilitation-card{--habilitation-bg:#f3f9ff;--habilitation-header:#e7f3ff;--habilitation-border:#cfe2f4;background:var(--habilitation-bg);border-color:var(--habilitation-border)!important;box-shadow:0 2px 9px rgba(34,63,97,.05)}
.habilitation-card-tone-1{--habilitation-bg:#f7f5ff;--habilitation-header:#eeeaff;--habilitation-border:#ddd5f3}
.habilitation-card-tone-2{--habilitation-bg:#f2faf6;--habilitation-header:#e3f4eb;--habilitation-border:#cde8da}
.habilitation-card-tone-3{--habilitation-bg:#fff9f2;--habilitation-header:#fff0e1;--habilitation-border:#f1ddca}
.habilitation-card-header{background:var(--habilitation-header)}
.habilitation-group-card{border-color:#d9d2f0!important;background:#fff;box-shadow:0 3px 12px rgba(66,45,112,.06)}
.habilitation-group-header{background:#eeeaff;color:#30234f}
.habilitation-group-complete{border-color:#72bb92!important}
.habilitation-group-complete .habilitation-group-header{background:#bcebcf;color:#14532d}
.habilitation-card.habilitation-individual-complete{--habilitation-header:#bcebcf;--habilitation-border:#72bb92;border-color:#72bb92!important}
.habilitation-individual-complete .habilitation-card-header{color:#14532d}
.habilitation-group-header strong{font-size:.9rem}
.habilitation-group-names{margin-top:5px;color:#625979;font-size:.76rem;line-height:1.35}
.habilitation-group-members{padding:8px 12px 2px;background:#faf9ff}
.habilitation-group-members[hidden]{display:none!important}
.habilitation-group-member{margin:0!important;border:0!important;border-bottom:1px solid #e2def0!important;border-radius:0!important;box-shadow:none!important}
.habilitation-group-member:last-child{border-bottom:0!important}
.habilitation-group-member .habilitation-card-header{background:#fff}
.habilitation-group-member .habilitation-card-header .badge{display:none}
.habilitation-card.habilitation-expired{--habilitation-bg:#e5e7eb;--habilitation-header:#9ca3af;--habilitation-border:#6b7280;border-color:#6b7280!important}
.habilitation-card.habilitation-expired .habilitation-card-header{background:#9ca3af;color:#111827}
.habilitation-group-card.habilitation-group-expired{border-color:#6b7280!important}
.habilitation-group-card.habilitation-group-expired .habilitation-group-header{background:#9ca3af;color:#111827}
.habilitation-group-card.habilitation-group-expired .habilitation-group-names{color:#1f2937}
.habilitation-records[hidden]{display:none!important}
.habilitation-toggle{min-width:30px}
.habilitation-toggle[aria-expanded="true"]{background:#e6f0ff;color:#1755a8}
.habilitation-card .habilitation-info-panel{background:rgba(255,255,255,.66);border-color:var(--habilitation-border)}
.habilitation-card .habilitation-download-toolbar{background:transparent;border-top-color:var(--habilitation-border)}
.habilitation-card .habilitation-doc-table{--bs-table-bg:var(--habilitation-bg);--bs-table-hover-bg:rgba(255,255,255,.8);table-layout:fixed;min-width:760px}
.habilitation-card .habilitation-doc-table th:nth-child(1){width:5%}
.habilitation-card .habilitation-doc-table th:nth-child(2){width:18%}
.habilitation-card .habilitation-doc-table th:nth-child(3),.habilitation-card .habilitation-doc-table th:nth-child(4),.habilitation-card .habilitation-doc-table th:nth-child(5),.habilitation-card .habilitation-doc-table th:nth-child(6){width:12%}
.habilitation-card .habilitation-doc-table th:nth-child(7),.habilitation-card .habilitation-doc-table th:nth-child(8){width:14.5%}
.habilitation-card .habilitation-doc-table thead th{background:var(--habilitation-header);border-bottom-color:var(--habilitation-border)}
.habilitation-formats{margin:0 0 14px;border:0;border-radius:0;background:transparent}
.habilitation-formats-title{margin:0;padding:9px 12px;border:0;background:transparent;color:#284672;font-size:.82rem;font-weight:750;letter-spacing:.035em}
.habilitation-info-panel{margin:9px 13px 10px;padding:10px 12px;background:#eff8ff;border:1px solid #d8eafa;border-radius:9px}
.habilitation-info-panel:has(.habilitation-info-side){display:grid;grid-template-columns:minmax(0,1fr) minmax(155px,190px);align-items:center;gap:12px}
.habilitation-info-details{min-width:0}
.habilitation-info-side{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:8px;min-height:74px;padding-left:12px;border-left:1px solid #cbdff1}
.habilitation-progress-item{display:flex;align-items:center;gap:8px;--ring-color:#e0a12a}
.habilitation-progress-item[hidden]{display:none!important}
.habilitation-progress-item.is-complete{--ring-color:#159461}
.habilitation-progress-item.is-empty{--ring-color:#94a3b8}
.habilitation-progress-ring{position:relative;display:grid;place-items:center;flex:none;width:58px;height:58px;border-radius:50%;background:conic-gradient(var(--ring-color) var(--progress),#dce7f0 0)}
.habilitation-progress-ring:before{content:"";position:absolute;inset:6px;border-radius:50%;background:#fff}
.habilitation-progress-ring span{position:relative;color:var(--ring-color);font-size:.92rem;font-weight:800}
.habilitation-progress-caption{display:flex;flex-direction:column;gap:1px;color:#405a73;font-size:.72rem;line-height:1.2}
.habilitation-progress-caption strong{color:var(--ring-color);font-size:.76rem}
.habilitation-progress-caption small{font-size:.66rem}
.habilitation-info-panel .habilitation-info-side .habilitation-pass-actions{justify-content:center;margin-top:0;flex-wrap:wrap}
.habilitation-info-details>.habilitation-validity:first-child{margin-top:0;padding-top:0;border-top:0}
@media(max-width:700px){.habilitation-info-panel:has(.habilitation-info-side){grid-template-columns:1fr}.habilitation-info-side{border-left:0;border-top:1px solid #cbdff1;padding:9px 0 0;flex-direction:row;justify-content:space-between;flex-wrap:wrap}}
.habilitation-position-tabs{column-gap:6px!important;row-gap:6px!important}
.habilitation-position-tabs .habilitation-position-tab{height:27px;min-height:27px;max-width:100%;padding:3px 8px!important;font-size:.7rem!important;font-weight:650!important;line-height:19px;white-space:nowrap;text-align:center;overflow:hidden;text-overflow:ellipsis;flex:0 0 auto}
.habilitation-validity{display:flex;align-items:center;flex-wrap:wrap;column-gap:14px;row-gap:4px;margin-top:9px;padding-top:8px;border-top:1px solid #d8eafa;color:#526b83;font-size:.75rem;line-height:1.35}
.habilitation-validity strong{color:#275273;font-weight:700;margin-right:2px}.habilitation-validity b{color:#31475e;font-weight:600}
.habilitation-info-panel>.habilitation-validity:first-child{margin-top:0;padding-top:0;border-top:0}
.habilitation-download-toolbar{padding-top:7px;border-top:1px solid #edf2f7;background:#fbfdff}
.habilitation-download-toolbar .btn{min-height:31px;padding:4px 9px;font-size:.73rem;font-weight:650}
.habilitation-doc-table thead th{background:#f5f8fc;color:#344762;font-size:.75rem;font-weight:700;border-bottom:1px solid #d8e3f0}
.habilitation-doc-table tbody td{border-bottom-color:#e5edf6}
.work-panel .client-pmi-base-section .client-pmi-habilitation-heading{display:flex;align-items:center;justify-content:space-between;gap:10px;min-height:39px;padding:4px 12px!important}
.work-panel .client-pmi-habilitation-heading h2{margin:0!important;font-size:1.1rem!important;font-weight:600!important;letter-spacing:-.01em!important;line-height:1.2;color:#000!important}
.client-pmi-habilitation-heading .btn{min-height:27px;padding:3px 9px;font-size:.72rem;line-height:19px;letter-spacing:0;white-space:nowrap}
.habilitation-heading-actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;min-width:0;margin-left:auto}
.habilitation-search{display:flex;align-items:center;height:27px;margin:0;border:1px solid #2563eb;border-radius:6px;overflow:hidden;background:#fff}
.habilitation-area-filters{display:flex;align-items:center;gap:7px;padding:10px 12px 3px}
.habilitation-area-chip{display:inline-flex;align-items:center;justify-content:center;min-width:82px;min-height:28px;padding:4px 13px;border:1px solid #8dacf0;border-radius:999px;background:#fff;color:#2455aa;font-size:.76rem;font-weight:700;text-decoration:none;transition:background .15s,color .15s,box-shadow .15s}
.habilitation-area-chip:hover{background:#eaf2ff;color:#17458e}
.habilitation-area-chip.is-active{border-color:#176aaf;background:#2264cf;color:#fff;box-shadow:0 2px 6px rgba(34,100,207,.2)}
.habilitation-area-chip:focus-visible{outline:2px solid #17458e;outline-offset:2px}
.habilitation-order-button{background:#f3e8ff;border:1px solid #c4a7ed;color:#60329a;font-weight:700}
.habilitation-order-button:hover{background:#e8d5fa;border-color:#a579d4;color:#4e237f}
.habilitation-order-button.is-active,.habilitation-order-button.is-active:hover{background:#7540a8;border-color:#7540a8;color:#fff}
.habilitation-order-button:focus-visible{outline:2px solid #7540a8;outline-offset:2px}
.habilitation-search button{display:grid;place-items:center;flex:0 0 29px;width:29px;height:25px;padding:0;border:0;background:#eaf2ff;color:#3265ad}
.habilitation-search button:hover{color:#194da0;background:#dceaff}
.habilitation-search button:focus-visible{outline:2px solid #2563eb;outline-offset:1px}
.habilitation-search button i{font-size:.72rem}
.habilitation-search .form-control{width:191px;max-width:100%;height:25px;min-height:25px;padding:3px 7px;font-size:.72rem;line-height:19px;border:0;border-radius:0;background:#fff;box-shadow:none}
.habilitation-search .form-control:focus{border:0;box-shadow:none;outline:none}
.habilitation-card[hidden],#habilitationNoResults[hidden]{display:none!important}
.habilitation-form-modal .modal-content{border:1px solid #d8e4f2;border-radius:14px;box-shadow:0 18px 50px rgba(15,36,69,.18);overflow:hidden}
.habilitation-form-modal .modal-header{padding:16px 20px;background:#f7faff;border-bottom-color:#e2eaf5}
.habilitation-form-modal .modal-body{padding:20px}
.habilitation-form-modal .modal-footer{padding:12px 20px;background:#fbfcff;border-top-color:#e2eaf5}
.habilitation-form-modal .form-label{margin-bottom:6px;color:#304463;font-size:.8rem;font-weight:700}
.habilitation-positions-box{padding:14px 16px;border:1px solid #cbdcf4;border-radius:11px;background:linear-gradient(135deg,#f2f7ff,#f9fbff);box-shadow:0 3px 12px rgba(44,92,168,.06)}
.habilitation-positions-heading{display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:9px 16px;margin-bottom:12px}
.habilitation-positions-title{display:flex;align-items:center;flex-wrap:wrap;gap:7px;color:#143968;font-size:.9rem}
.habilitation-positions-title i{display:grid;place-items:center;width:27px;height:27px;border-radius:7px;background:#dceafe;color:#2162b5;font-size:.73rem}
.habilitation-positions-count{padding:3px 8px;border-radius:999px;background:#e6efff;color:#2458a5;font-size:.68rem;font-weight:700}
.habilitation-positions-heading p{margin:4px 0 0;color:#5d7190;font-size:.73rem}
.habilitation-positions-select-all{display:flex;align-items:center;gap:7px;margin:0;padding:6px 9px;border:1px solid #b9d1f4;border-radius:7px;background:#fff;color:#235193;font-size:.73rem;font-weight:700;cursor:pointer;white-space:nowrap}
.habilitation-positions-select-all:hover{background:#eaf3ff}
.habilitation-positions-select-all .form-check-input{margin:0;cursor:pointer}
.habilitation-positions-list{display:flex;flex-wrap:wrap;gap:8px;min-height:36px;align-items:center;color:#6c7d95;font-size:.78rem}
#habilitationMembersList{display:block;min-height:60px}
.habilitation-member-card{padding:11px 12px;margin-bottom:8px;border:1px solid #d4e1f2;border-radius:9px;background:#fff}
.habilitation-member-card:has(.member-check:checked){border-color:#74a8ed;background:#f5f9ff}
.habilitation-member-name{display:flex;align-items:center;gap:9px;margin-bottom:8px;color:#183b69;font-size:.8rem;font-weight:700;cursor:pointer}
.habilitation-member-name .form-check-input{flex:none;margin:0}
.habilitation-member-positions{display:flex;flex-wrap:wrap;gap:6px;padding-left:23px;color:#8190a5;font-size:.73rem}
.habilitation-member-positions .habilitation-position-option{padding:5px 8px;font-size:.72rem}
.habilitation-member-unavailable{opacity:.68}
.habilitation-position-option{display:inline-flex;align-items:center;gap:7px;max-width:100%;padding:8px 10px;border:1px solid #ccdaeb;border-radius:8px;background:#fff;color:#31445e;font-size:.77rem;font-weight:600;line-height:1.25;cursor:pointer;transition:background .15s,border-color .15s,box-shadow .15s}
.habilitation-position-option:hover{border-color:#89b4ef;background:#f5f9ff}
.habilitation-position-option:has(input:checked){border-color:#4387e8;background:#e9f2ff;color:#154684;box-shadow:0 0 0 1px rgba(67,135,232,.13)}
.habilitation-position-option:has(input:focus-visible){outline:2px solid #2563eb;outline-offset:2px}
.habilitation-position-option .form-check-input{flex:none;margin:0;cursor:pointer}
.habilitation-positions-error{display:block;margin-top:9px;color:#b42332;font-size:.75rem;font-weight:600}
.habilitation-form-modal .modal-dialog{max-width:720px}
.habilitation-form-modal .modal-content{border-radius:16px;box-shadow:0 24px 70px rgba(13,33,65,.24)}
.habilitation-form-modal .modal-header{padding:17px 24px;background:#fff}
.habilitation-form-modal .modal-title{font-size:1.08rem;font-weight:800;color:#142c4d}
.habilitation-form-modal .modal-body{padding:22px 24px 24px;background:#fff}
.habilitation-form-modal .modal-body>.row{--bs-gutter-y:18px}
.habilitation-form-modal .modal-footer{padding:14px 24px;background:#f7faff}
.habilitation-form-modal .modal-footer .btn{min-height:38px;padding-inline:16px;font-weight:700}
.habilitation-form-modal .form-label{font-size:.78rem;letter-spacing:.01em}
.habilitation-form-modal .form-select,.habilitation-form-modal .form-control{min-height:38px;border-color:#cbd8e9;border-radius:8px}
.habilitation-form-modal .form-select:focus,.habilitation-form-modal .form-control:focus{border-color:#5b95e8;box-shadow:0 0 0 3px rgba(37,99,235,.12)}
.habilitation-form-modal #habilitationSource{display:block;margin-top:6px;font-size:.72rem}
.habilitation-form-modal .habilitation-positions-box{padding:16px;border-color:#d2e1f5;background:#f5f9ff;box-shadow:none}
.habilitation-form-modal .habilitation-positions-heading{align-items:center;margin-bottom:14px}
.habilitation-form-modal .habilitation-positions-heading p{margin:5px 0 0;font-size:.75rem}
.habilitation-form-modal .habilitation-positions-select-all{min-height:32px;padding:6px 10px;border-radius:8px}
.habilitation-form-modal .habilitation-positions-count{font-size:.7rem}
.habilitation-form-modal #habilitationMembersSearch{margin-bottom:11px!important;background:#fff}
.habilitation-form-modal #habilitationMembersList{display:grid;gap:8px;max-height:min(38vh,330px);min-height:50px;padding:2px 5px 2px 1px;overflow-y:auto;align-items:stretch;scrollbar-width:thin;scrollbar-color:#b8c9dd transparent}
.habilitation-form-modal .habilitation-member-card{margin:0;padding:12px 13px;border-color:#d3dfed;border-radius:10px;box-shadow:0 1px 2px rgba(20,45,79,.04);transition:border-color .15s,background .15s,box-shadow .15s}
.habilitation-form-modal .habilitation-member-card:hover{border-color:#8eb8ed}
.habilitation-form-modal .habilitation-member-card:has(.member-check:checked){border-color:#4e91e8;background:#eef6ff;box-shadow:0 0 0 1px rgba(78,145,232,.12)}
.habilitation-form-modal .habilitation-member-name{margin-bottom:9px;font-size:.82rem}
.habilitation-form-modal .habilitation-member-positions{gap:7px;padding-left:24px}
.habilitation-form-modal .habilitation-member-positions .habilitation-position-option{padding:6px 9px;border-radius:7px;font-size:.73rem}
.habilitation-form-modal .habilitation-member-unavailable{background:#f9fbfd;opacity:.75}
.habilitation-form-modal .habilitation-member-unavailable .habilitation-member-name{margin-bottom:3px}
.habilitation-form-modal #habilitationPositionsList{align-items:stretch;min-height:34px}
.habilitation-form-modal #habilitationPositionsList .habilitation-position-option{padding:8px 11px}
.habilitation-form-modal #habilitationConditionsPanel>div{gap:10px!important;padding:14px 16px;border:1px solid #dce6f2;border-radius:10px;background:#fbfcff}
.habilitation-form-modal #habilitationConditionsPanel>div>div{min-height:28px;gap:8px!important}
.habilitation-form-modal #habilitationConditionsPanel>div>div>span{min-width:120px!important;color:#254364;font-size:.78rem}
.habilitation-form-modal #habilitationConditionsPanel label{justify-content:center;min-width:55px;padding:5px 9px;border:1px solid #d3deeb;border-radius:7px;background:#fff;color:#415772;font-size:.75rem;cursor:pointer}
.habilitation-form-modal #habilitationConditionsPanel label:has(input:checked){border-color:#4c8ee3;background:#eaf3ff;color:#174b91;font-weight:700}
.habilitation-form-modal #habilitationConditionsPanel .form-check-input{order:-1;cursor:pointer}
.habilitation-form-modal .habilitation-dates-heading{padding-top:2px;border-top:1px solid #e4ebf4;color:#1d3d66;font-size:.85rem}
.habilitation-form-modal .habilitation-dates-heading strong{display:block;padding-top:16px}
.habilitation-form-modal .modal-dialog{width:min(960px,calc(100vw - 36px));max-width:960px}
.habilitation-form-modal .modal-body{padding:20px 24px}
.habilitation-main-grid{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(285px,.75fr);align-items:start;gap:22px}
.habilitation-main-left,.habilitation-main-right{display:flex;flex-direction:column;gap:16px;min-width:0}
.habilitation-main-left>.col-12,.habilitation-main-right>.col-12,.habilitation-main-right>.col-md-4{width:100%;padding:0}
.habilitation-main-right{padding:16px;border:1px solid #dce6f2;border-radius:12px;background:#f8fbff}
.habilitation-main-right #habilitationConditionsPanel>div{padding:0;border:0;background:transparent}
.habilitation-main-right .habilitation-dates-heading{margin-top:3px;padding-top:0;border-top:1px solid #dce6f2}
.habilitation-main-right .habilitation-dates-heading strong{padding-top:17px}
.habilitation-main-right .form-control{background:#fff}
.habilitation-main-grid.is-equipment{grid-template-columns:1fr}
.habilitation-main-grid.is-equipment .habilitation-main-right{padding:0;border:0;background:transparent}
.habilitation-form-modal #habilitationMembersList{max-height:min(45vh,410px)}
.habilitation-form-modal .habilitation-member-card{padding:11px 13px}
.habilitation-form-modal .habilitation-positions-heading{gap:8px}
.habilitation-form-modal .modal-content{border-color:#b9d0f0;box-shadow:0 28px 75px rgba(9,33,84,.3)}
.habilitation-form-modal .modal-header{background:linear-gradient(105deg,#123d83 0%,#245ed4 62%,#417df0 100%);border-bottom:0}
.habilitation-form-modal .modal-title{color:#fff;letter-spacing:.01em}
.habilitation-form-modal .modal-header .btn-close{filter:brightness(0) invert(1);opacity:.9}
.habilitation-form-modal .modal-header .btn-close:hover{opacity:1}
.habilitation-form-modal .modal-body{background:linear-gradient(135deg,#f5f9ff 0%,#fff 54%,#f5f8ff 100%)}
.habilitation-form-modal .habilitation-main-left{padding:17px;border:1px solid #d9e5f5;border-radius:12px;background:rgba(255,255,255,.88);box-shadow:0 5px 18px rgba(35,86,164,.06)}
.habilitation-form-modal #habilitationTypePanel{padding:11px 12px;border:1px solid #ded6fa;border-radius:9px;background:linear-gradient(90deg,#f5f1ff,#fff)}
.habilitation-form-modal #habilitationTypePanel .form-label{color:#6546aa}
.habilitation-form-modal .form-label{color:#24456e}
.habilitation-form-modal .form-select,.habilitation-form-modal .form-control{background-color:#fff}
.habilitation-form-modal .habilitation-positions-box{border-color:#bbd4fc;background:linear-gradient(145deg,#eaf3ff,#f5f9ff 72%);box-shadow:inset 3px 0 0 #4b8df2}
.habilitation-form-modal .habilitation-positions-title{color:#174a93}
.habilitation-form-modal .habilitation-positions-title i{background:#cfe3ff;color:#1355b8}
.habilitation-form-modal .habilitation-positions-count{background:#d9e9ff;color:#1955aa}
.habilitation-form-modal .habilitation-positions-select-all{border-color:#9bc3fa;color:#1c59af}
.habilitation-form-modal .habilitation-positions-select-all:has(input:checked){background:#ddecff;border-color:#3f84e6}
.habilitation-form-modal .habilitation-position-option:has(input:checked){background:#dcecff;border-color:#3581e7;color:#144a97}
.habilitation-form-modal .habilitation-member-card{border-color:#c9dcf2}
.habilitation-form-modal .habilitation-member-card:has(.member-check:checked){background:linear-gradient(90deg,#e6f2ff,#f7fbff);border-color:#367fe4;box-shadow:inset 3px 0 0 #367fe4,0 2px 9px rgba(34,99,190,.1)}
.habilitation-form-modal .habilitation-member-unavailable{background:#f3f6fa;border-color:#e2e9f2}
.habilitation-form-modal .habilitation-main-right{border-color:#baded8;background:linear-gradient(155deg,#eefaf7,#f6fbff 68%);box-shadow:inset 3px 0 0 #26a68c}
.habilitation-form-modal .habilitation-main-right .habilitation-dates-heading{border-top-color:#cbe5de;color:#126654}
.habilitation-form-modal #habilitationConditionsPanel>div>div>span{color:#176754}
.habilitation-form-modal #habilitationConditionsPanel label{border-color:#bdded4}
.habilitation-form-modal #habilitationConditionsPanel label:has(input:checked){border-color:#159874;background:#dff7ee;color:#0b7155}
.habilitation-form-modal .modal-footer{background:linear-gradient(90deg,#eef4ff,#f8fbff);border-top-color:#d8e4f4}
.habilitation-form-modal .modal-footer .btn-primary{border-color:#1d5fd7;background:linear-gradient(105deg,#1e64df,#347af2);box-shadow:0 4px 12px rgba(30,100,223,.2)}
.habilitation-form-modal .modal-footer .btn-primary:hover{background:linear-gradient(105deg,#1957c9,#266de5)}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{padding:16px;border:1px solid #baded8;border-radius:10px;background:#eefaf7}
@media(max-width:800px){.habilitation-form-modal .modal-dialog{width:min(600px,calc(100vw - 24px));max-width:600px}.habilitation-main-grid{grid-template-columns:1fr;gap:18px}.habilitation-main-right{padding:15px}.habilitation-form-modal #habilitationMembersList{max-height:260px}}
@media(max-width:680px){.habilitation-form-modal .modal-dialog{max-width:none}.habilitation-form-modal .modal-header,.habilitation-form-modal .modal-body,.habilitation-form-modal .modal-footer{padding-inline:16px}.habilitation-form-modal #habilitationMembersList{max-height:32vh}.habilitation-form-modal .habilitation-positions-heading{align-items:flex-start}.habilitation-form-modal #habilitationConditionsPanel>div>div>span{min-width:102px!important}}
@media(max-width:680px){.habilitation-form-modal .modal-body{padding:16px}.habilitation-positions-box{padding:12px}.habilitation-positions-heading{align-items:stretch}.habilitation-positions-select-all{width:max-content}}
@media(max-width:680px){.work-panel .client-pmi-base-section .client-pmi-habilitation-heading{flex-wrap:wrap}.habilitation-heading-actions{width:100%;justify-content:space-between}.habilitation-search{flex:1;min-width:0}.habilitation-search .form-control{width:100%}}
.habilitation-form-modal .modal-dialog{width:min(1080px,calc(100vw - 36px));max-width:1080px}
.habilitation-form-modal .habilitation-main-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));column-gap:18px;row-gap:20px;align-items:start}
.habilitation-form-modal .habilitation-main-left{display:contents}
.habilitation-form-modal #habilitationTypePanel{grid-column:1;grid-row:1;padding:0;border:0;background:transparent}
.habilitation-form-modal #habilitationAreaPanel{grid-column:2;grid-row:1}
.habilitation-form-modal #habilitationSubjectPanel{grid-column:3;grid-row:1}
.habilitation-form-modal #habilitationMembersPanel,.habilitation-form-modal #habilitationPositionsPanel{grid-column:1 / span 2;grid-row:2;min-width:0}
.habilitation-form-modal .habilitation-main-right{grid-column:3;grid-row:2;min-width:0;box-shadow:none}
.habilitation-form-modal .habilitation-positions-box{box-shadow:none}
.habilitation-form-modal .habilitation-member-card:has(.member-check:checked){box-shadow:0 2px 9px rgba(34,99,190,.1)}
.habilitation-form-modal .habilitation-main-grid:has(#habilitationSubjectPanel[hidden]) #habilitationAreaPanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-grid.is-equipment{grid-template-columns:repeat(3,minmax(0,1fr))}
.habilitation-form-modal .habilitation-main-grid.is-equipment #habilitationAreaPanel{grid-column:1}
.habilitation-form-modal .habilitation-main-grid.is-equipment #habilitationSubjectPanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:1 / -1;grid-row:2;box-shadow:none}
@media(max-width:850px){.habilitation-form-modal .modal-dialog{width:min(620px,calc(100vw - 24px));max-width:620px}.habilitation-form-modal .habilitation-main-grid,.habilitation-form-modal .habilitation-main-grid.is-equipment{display:grid;grid-template-columns:1fr;gap:16px}.habilitation-form-modal .habilitation-main-left{display:flex;flex-direction:column;gap:16px;padding:0;border:0;background:transparent;box-shadow:none}.habilitation-form-modal #habilitationTypePanel,.habilitation-form-modal #habilitationAreaPanel,.habilitation-form-modal #habilitationSubjectPanel,.habilitation-form-modal #habilitationMembersPanel,.habilitation-form-modal #habilitationPositionsPanel,.habilitation-form-modal .habilitation-main-grid:has(#habilitationSubjectPanel[hidden]) #habilitationAreaPanel,.habilitation-form-modal .habilitation-main-grid.is-equipment #habilitationAreaPanel,.habilitation-form-modal .habilitation-main-grid.is-equipment #habilitationSubjectPanel{grid-column:auto;grid-row:auto}.habilitation-form-modal .habilitation-main-right,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:1;grid-row:2}.habilitation-form-modal #habilitationMembersList{max-height:260px}}
.habilitation-form-modal .habilitation-main-grid{grid-template-columns:minmax(0,1.8fr) minmax(300px,1fr);gap:18px}
.habilitation-form-modal .habilitation-fields-card{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));grid-column:1 / -1;grid-row:1;gap:16px;padding:17px 18px;border:1px solid #d7e3f3;border-radius:12px;background:#fff;box-shadow:0 4px 14px rgba(35,86,164,.05)}
.habilitation-form-modal .habilitation-fields-card>#habilitationTypePanel,.habilitation-form-modal .habilitation-fields-card>#habilitationAreaPanel,.habilitation-form-modal .habilitation-fields-card>#habilitationSubjectPanel{grid-column:auto;grid-row:auto;min-width:0}
.habilitation-form-modal .habilitation-fields-card>#habilitationTypePanel{padding:0;border:0;background:transparent}
.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationAreaPanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-left{display:flex;grid-column:1;grid-row:2;flex-direction:column;gap:16px;padding:0;border:0;background:transparent;box-shadow:none}
.habilitation-form-modal .habilitation-main-right{grid-column:2;grid-row:2;box-shadow:none}
.habilitation-form-modal .habilitation-main-grid.is-equipment{grid-template-columns:1fr}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card{grid-column:1;grid-template-columns:repeat(2,minmax(0,1fr))}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-left{display:none}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:1;grid-row:2}
@media(max-width:850px){.habilitation-form-modal .habilitation-main-grid,.habilitation-form-modal .habilitation-main-grid.is-equipment{grid-template-columns:1fr}.habilitation-form-modal .habilitation-fields-card{grid-column:1;grid-template-columns:1fr;gap:14px;padding:15px}.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationAreaPanel{grid-column:1}.habilitation-form-modal .habilitation-main-left,.habilitation-form-modal .habilitation-main-right,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:1;grid-row:auto}.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card{grid-template-columns:1fr}}
.habilitation-form-modal .habilitation-main-grid,.habilitation-form-modal .habilitation-main-grid.is-equipment{display:grid;grid-template-columns:minmax(0,1.8fr) minmax(310px,1fr);gap:18px;align-items:start}
.habilitation-form-modal .habilitation-main-left,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-left{display:flex;grid-column:1;grid-row:1;flex-direction:column;gap:18px;min-width:0;padding:18px;border:1px solid #d7e3f3;border-radius:12px;background:#fff;box-shadow:0 4px 14px rgba(35,86,164,.05)}
.habilitation-form-modal .habilitation-fields-card,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));grid-column:auto;grid-row:auto;gap:12px;min-width:0;padding:0;border:0;border-radius:0;background:transparent;box-shadow:none}
.habilitation-form-modal .habilitation-fields-card>#habilitationTypePanel,.habilitation-form-modal .habilitation-fields-card>#habilitationAreaPanel,.habilitation-form-modal .habilitation-fields-card>#habilitationSubjectPanel{grid-column:auto;grid-row:auto;min-width:0}
.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationAreaPanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationAreaPanel{grid-column:1}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationSubjectPanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-right,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:2;grid-row:1;box-shadow:none}
@media(max-width:850px){.habilitation-form-modal .habilitation-main-grid,.habilitation-form-modal .habilitation-main-grid.is-equipment{grid-template-columns:1fr}.habilitation-form-modal .habilitation-main-left,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-left{grid-column:1;grid-row:1;padding:15px}.habilitation-form-modal .habilitation-main-right,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-main-right{grid-column:1;grid-row:2}.habilitation-form-modal .habilitation-fields-card,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card{grid-template-columns:1fr;gap:14px}.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationAreaPanel,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationAreaPanel,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationSubjectPanel{grid-column:1}}
.habilitation-form-modal .habilitation-member-tools{display:flex;align-items:center;gap:9px;margin-bottom:9px}
.habilitation-form-modal .habilitation-member-tools .form-control{flex:1;min-width:0}
.habilitation-form-modal .habilitation-member-filter{display:flex;align-items:center;gap:6px;flex:none;margin:0;color:#2e5d91;font-size:.72rem;font-weight:700;white-space:nowrap;cursor:pointer}
.habilitation-form-modal .habilitation-member-filter .form-check-input{margin:0;cursor:pointer}
.habilitation-form-modal.is-group .modal-dialog{height:calc(100dvh - 24px);max-height:calc(100dvh - 24px);margin:12px auto}
.habilitation-form-modal.is-group .modal-content{height:100%;max-height:100%}
.habilitation-form-modal.is-group .modal-header,.habilitation-form-modal.is-group .modal-footer{flex:none}
.habilitation-form-modal.is-group .modal-body{flex:1;min-height:0;overflow:hidden}
.habilitation-form-modal.is-group .habilitation-main-grid{height:100%;min-height:0;align-items:stretch}
.habilitation-form-modal.is-group .habilitation-main-left{min-height:0}
.habilitation-form-modal.is-group #habilitationMembersPanel{display:flex;flex:1;min-height:0}
.habilitation-form-modal.is-group #habilitationMembersPanel .habilitation-positions-box{display:flex;flex:1;flex-direction:column;min-height:0}
.habilitation-form-modal.is-group #habilitationMembersList{display:block;flex:1;min-height:0;max-height:none;overflow-y:auto}
.habilitation-form-modal.is-group .habilitation-member-card{display:grid;grid-template-columns:minmax(145px,175px) minmax(0,1fr);align-items:center;gap:8px;margin-bottom:6px;padding:8px 10px}
.habilitation-form-modal.is-group .habilitation-member-name{margin:0;font-size:.78rem}
.habilitation-form-modal.is-group .habilitation-member-positions{padding:0;gap:5px}
.habilitation-form-modal.is-group .habilitation-member-positions .habilitation-position-option{padding:5px 7px;font-size:.7rem}
.habilitation-form-modal.is-group .habilitation-member-unavailable{min-height:42px}
@media(max-width:850px){.habilitation-form-modal.is-group .modal-body{overflow-y:auto}.habilitation-form-modal.is-group .habilitation-main-grid{height:auto}.habilitation-form-modal.is-group #habilitationMembersPanel,.habilitation-form-modal.is-group #habilitationMembersPanel .habilitation-positions-box{display:block}.habilitation-form-modal.is-group #habilitationMembersList{max-height:42vh}.habilitation-form-modal.is-group .habilitation-member-card{grid-template-columns:1fr;gap:5px}.habilitation-form-modal.is-group .habilitation-member-positions{padding-left:24px}}
@media(max-height:650px){.habilitation-form-modal.is-group .modal-body{overflow-y:auto}.habilitation-form-modal.is-group .habilitation-main-grid{height:auto}.habilitation-form-modal.is-group #habilitationMembersPanel,.habilitation-form-modal.is-group #habilitationMembersPanel .habilitation-positions-box{display:block}.habilitation-form-modal.is-group #habilitationMembersList{max-height:230px}}
.habilitation-form-modal .habilitation-fields-card>#habilitationAreaPanel{grid-column:1}
.habilitation-form-modal .habilitation-fields-card>#habilitationTypePanel{grid-column:2}
.habilitation-form-modal .habilitation-fields-card>#habilitationSubjectPanel{grid-column:3}
.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationAreaPanel{grid-column:1}
.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationTypePanel{grid-column:2 / span 2}
.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationSubjectPanel{grid-column:2 / span 2}
@media(max-width:850px){.habilitation-form-modal .habilitation-fields-card>#habilitationAreaPanel,.habilitation-form-modal .habilitation-fields-card>#habilitationTypePanel,.habilitation-form-modal .habilitation-fields-card>#habilitationSubjectPanel,.habilitation-form-modal .habilitation-fields-card:has(#habilitationSubjectPanel[hidden])>#habilitationTypePanel,.habilitation-form-modal .habilitation-main-grid.is-equipment .habilitation-fields-card>#habilitationSubjectPanel{grid-column:1}}
.habilitation-pass-actions{display:flex;align-items:center;gap:5px;margin-left:auto}
.habilitation-pass-form{margin:0}
.habilitation-pass-actions .btn{min-height:29px;padding:4px 10px;border-radius:7px;font-size:.73rem;font-weight:700;white-space:nowrap}
.habilitation-pass-missing{border:1px solid #e2a331;background:#fff1cf;color:#805100}
.habilitation-pass-missing:hover{border-color:#c58110;background:#ffdf94;color:#5e3b00}
.habilitation-pass-ready{border:1px solid #18946b;background:#d9f7e9;color:#086b4b}
.habilitation-pass-ready:hover{border-color:#087755;background:#bbefd7;color:#07543d}
.habilitation-pass-open{border:1px solid #83bfa7;background:#fff;color:#087755}
.habilitation-pass-open:hover{background:#e4f8ef;color:#07543d}
.habilitation-info-panel .habilitation-pass-actions{justify-content:flex-end;margin-top:7px}
.habilitation-no-validity{margin-top:8px;padding-top:8px;border-top:1px solid #d8eafa;color:#526b83;font-size:.75rem}
.habilitation-no-validity b{color:#31475e}
</style>
<div class="page-title"><div><h1>Requisitos PMI Clientes</h1><p>Control documentario por cliente.</p></div></div>
<div class="work-panel mb-3 pmi-client-selector">
    <label class="form-label" for="clientSearch">Buscar por razón social o RUC</label>
    <select class="form-select" id="clientSearch" aria-label="Buscar cliente por razón social o RUC">
        <option></option>
        <?php if ($client): ?><option value="<?= (int) $client['id'] ?>" selected><?= e($client['business_name'] . ' - ' . $client['ruc']) ?></option><?php endif; ?>
    </select>
</div>
<?php if ($client): ?>
<div class="row g-3">
    <div class="col-lg-3 pmi-client-profile-column">
        <div class="work-panel h-100 client-pmi-profile">
            <div class="text-center"><img class="client-pmi-profile-photo" id="clientPmiPhoto" src="<?= $client['photo_path'] ? e(APP_URL . '/' . $client['photo_path']) : APP_URL . '/recursos/imagen_referencial.php' ?>" alt="Foto del cliente" role="button" tabindex="0" aria-label="Cambiar foto del cliente" title="Cambiar foto"></div>
            <div class="client-pmi-photo-actions">
                <a class="btn btn-sm btn-primary <?= $client['photo_path'] ? '' : 'disabled' ?>" id="downloadClientPmiPhoto" href="<?= $client['photo_path'] ? e(APP_URL . '/' . $client['photo_path']) : '#' ?>" download="<?= e($client['business_name'] . ' - Foto.' . ($client['photo_path'] ? pathinfo($client['photo_path'], PATHINFO_EXTENSION) : 'jpg')) ?>" <?= $client['photo_path'] ? '' : 'aria-disabled="true"' ?>><i class="fa-solid fa-download me-1" aria-hidden="true"></i>Foto</a>
                <input class="d-none" type="file" id="clientPmiPhotoInput" accept="image/jpeg,image/png,image/webp" aria-label="Seleccionar foto del cliente">
            </div>
            <div class="client-pmi-project-field"><label class="form-label" for="clientProjectSelect">Proyecto</label><select class="form-select" id="clientProjectSelect"><option value="0" <?= $projectId === 0 ? 'selected' : '' ?>>Cliente</option><?php foreach ($clientProjects as $project): ?><option value="<?= (int) $project['id'] ?>" <?= $projectId === (int) $project['id'] ? 'selected' : '' ?>><?= e($project['name']) ?></option><?php endforeach; ?></select></div>
            <dl class="client-pmi-details"><div><dt>Razón social</dt><dd><?= e($client['business_name']) ?></dd></div><div><dt>RUC</dt><dd><?= e($client['ruc']) ?></dd></div></dl>
            <div class="client-pmi-contacts-section">
                <dl class="client-pmi-details"><div class="client-pmi-contacts-label"><dt>Contactos</dt></div></dl>
                <div class="client-pmi-contact-list">
            <?php foreach ($contacts as $contact): ?>
                <div class="client-pmi-contact">
                    <div class="client-pmi-contact-head"><div class="client-pmi-contact-name"><strong><?= e($contact['name']) ?></strong><span class="client-pmi-contact-role"><?= e($contact['position']) ?></span></div></div>
                    <div class="client-pmi-contact-line"><i class="fa-solid fa-phone" aria-hidden="true"></i><span><?= e($contact['phone']) ?></span></div>
                    <div class="client-pmi-contact-line"><i class="fa-solid fa-envelope" aria-hidden="true"></i><span><?= e($contact['email']) ?></span></div>
                </div>
            <?php endforeach; ?>
            <?php if (!$contacts): ?><p class="small text-muted">Sin contactos registrados.</p><?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-9 pmi-work-column">
        <div class="work-panel h-100">
            <div class="client-pmi-tabs" role="tablist" aria-label="Secciones PMI del cliente">
                <button type="button" class="<?= $activeTab === 'requisitos' ? 'active' : '' ?>" data-tab="requisitos" role="tab" aria-selected="<?= $activeTab === 'requisitos' ? 'true' : 'false' ?>">REQUISITOS</button>
                <button type="button" class="<?= $activeTab === 'formatos' ? 'active' : '' ?>" data-tab="formatos" role="tab" aria-selected="<?= $activeTab === 'formatos' ? 'true' : 'false' ?>">FORMATOS</button>
                <button type="button" class="<?= $activeTab === 'personal' ? 'active' : '' ?>" data-tab="personal" role="tab" aria-selected="<?= $activeTab === 'personal' ? 'true' : 'false' ?>">HABILITACIONES</button>
            </div>
            <?php if ($activeTab === 'requisitos'): ?>
            <section class="client-pmi-view" data-view="requisitos">
                <div class="client-pmi-general-section">
                <h2 class="client-pmi-heading h6">DOCUMENTOS GENERALES</h2>
                <div class="client-pmi-general-inner">
                <div class="client-pmi-general-tabs" aria-label="Tipo de documento general">
                <?php foreach (['personal' => 'Personal', 'equipos' => 'Equipos'] as $category => $label): ?>
                <div class="client-pmi-general-tab-group <?= $activeGeneralCategory === $category ? 'is-active' : '' ?>" data-category="<?= $category ?>">
                    <button class="client-pmi-general-tab" type="button" data-category-tab="<?= $category ?>" aria-pressed="<?= $activeGeneralCategory === $category ? 'true' : 'false' ?>"><?= $label ?></button>
                    <button class="client-pmi-general-add" type="button" data-open-picker="<?= $category ?>" title="Agregar <?= strtolower($label) ?>" aria-label="Agregar <?= strtolower($label) ?>"><i class="fa-solid fa-plus"></i></button>
                </div>
                <?php endforeach; ?>
                </div>
                <div class="client-pmi-general-panel">
                <?php foreach (['personal' => 'Personal', 'equipos' => 'Equipos'] as $category => $label): ?>
                    <div class="client-pmi-general-content" data-category-body="<?= $category ?>" <?= $activeGeneralCategory === $category ? '' : 'hidden' ?>>
                        <?php if ($general[$category]): ?>
                            <?php if ($category === 'personal'): ?>
                                <div class="client-pmi-position-list">
                                <?php foreach ($general['personal'] as $item): ?>
                                    <div class="client-pmi-position-group <?= $activePositionId === (int) $item['source_id'] ? 'is-active' : '' ?>" data-position-group="<?= (int) $item['source_id'] ?>"><button class="client-pmi-position-tab" type="button" data-position-tab="<?= (int) $item['source_id'] ?>" aria-pressed="<?= $activePositionId === (int) $item['source_id'] ? 'true' : 'false' ?>"><?= e($item['personal_name']) ?></button><button class="client-pmi-position-add" type="button" data-position-requirements="<?= (int) $item['source_id'] ?>" data-position-name="<?= e($item['personal_name']) ?>" aria-label="Agregar requisitos a <?= e($item['personal_name']) ?>" title="Agregar requisitos"><i class="fa-solid fa-plus" aria-hidden="true"></i></button></div>
                                <?php endforeach; ?>
                                </div>
                                <?php foreach ($general['personal'] as $item): ?><div class="client-pmi-position-panel" data-position-panel="<?= (int) $item['source_id'] ?>" <?= $activePositionId === (int) $item['source_id'] ? '' : 'hidden' ?>>
                                    <?php if (!empty($positionRequirements[(int) $item['source_id']])): ?><div class="client-pmi-position-requirements" data-sort-position-id="<?= (int) $item['source_id'] ?>"><?php foreach ($positionRequirements[(int) $item['source_id']] as $requirement): ?><span class="badge rounded-pill bg-light text-dark border client-pmi-draggable-requirement" draggable="true" data-requirement-id="<?= (int) $requirement['requirement_id'] ?>" title="Arrastrar para ordenar"><?= e($requirement['name']) ?></span><?php endforeach; ?></div><?php elseif (empty($customPositionRequirements[(int) $item['source_id']])): ?><p class="small text-muted mb-0">Aún no hay requisitos seleccionados para este puesto.</p><?php endif; ?>
                                    <?php if (!empty($customPositionRequirements[(int) $item['source_id']])): ?><div class="client-pmi-position-requirements mt-2" data-sort-custom-position-id="<?= (int) $item['source_id'] ?>"><?php foreach ($customPositionRequirements[(int) $item['source_id']] as $requirement): ?><span class="badge rounded-pill bg-light text-dark border client-pmi-draggable-requirement" draggable="true" data-requirement-id="<?= (int) $requirement['id'] ?>" title="Arrastrar para ordenar"><?= e($requirement['name']) ?></span><?php endforeach; ?></div><?php endif; ?>
                                    <?php if ($projectManagement): ?><button type="button" class="btn btn-sm btn-outline-primary mt-2 js-custom-requirement" data-position="<?= (int) $item['source_id'] ?>"><i class="fa-solid fa-plus me-1"></i>Agregar requisito propio</button><?php endif; ?>
                                </div><?php endforeach; ?>
                            <?php else: ?>
                                <div class="client-pmi-position-list"><?php foreach ($general['equipos'] as $item): ?><div class="client-pmi-position-group <?= $activeEquipmentId === (int) $item['source_id'] ? 'is-active' : '' ?>" data-equipment-group="<?= (int) $item['source_id'] ?>"><button class="client-pmi-position-tab" type="button" data-equipment-tab="<?= (int) $item['source_id'] ?>"><?= e($item['equipo'] . ' · ' . $item['serie_placa']) ?></button><button class="client-pmi-position-add" type="button" data-equipment-requirements="<?= (int) $item['source_id'] ?>" data-equipment-name="<?= e($item['equipo'] . ' · ' . $item['serie_placa']) ?>" title="Seleccionar documentos"><i class="fa-solid fa-plus" aria-hidden="true"></i></button></div><?php endforeach; ?></div>
                                <?php foreach ($general['equipos'] as $item): ?><div class="client-pmi-position-panel" data-equipment-panel="<?= (int) $item['source_id'] ?>" <?= $activeEquipmentId === (int) $item['source_id'] ? '' : 'hidden' ?>><?php if (!empty($equipmentRequirements[(int) $item['source_id']])): ?><div class="client-pmi-position-requirements" data-sort-equipment-id="<?= (int) $item['source_id'] ?>"><?php foreach ($equipmentRequirements[(int) $item['source_id']] as $document): ?><span class="badge rounded-pill bg-light text-dark border client-pmi-draggable-requirement" draggable="true" data-requirement-id="<?= (int) $document['document_id'] ?>" title="Arrastrar para ordenar"><?= e($document['nombre']) ?></span><?php endforeach; ?></div><?php else: ?><p class="small text-muted mb-0">Aún no hay documentos seleccionados para este equipo.</p><?php endif; ?></div><?php endforeach; ?>
                            <?php endif; ?>
                        <?php else: ?><p class="text-muted small mb-0 py-3">Aún no hay <?= $category === 'personal' ? 'puestos de trabajo' : 'equipos' ?> seleccionados.</p><?php endif; ?>
                        <?php if ($category === 'equipos' && $legacyEquipmentDocuments): ?><p class="small text-muted mt-2 mb-0">Los documentos generales anteriores se conservan para equipos sin configuración individual.</p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
                </div>
                </div>
                <div class="client-pmi-base-section">
                <h2 class="client-pmi-heading h6">DOCUMENTOS BASE</h2>
                <div class="client-pmi-base-inner">
                <div class="client-pmi-base-toolbar">
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-sm btn-outline-primary" type="button" id="downloadSelectedBase"><i class="fa-solid fa-file-arrow-down me-1"></i>Descargar seleccionados</button>
                        <a class="btn btn-sm btn-outline-primary" href="<?= APP_URL ?>/modulos/clientes/pmi_descargar.php?cliente_id=<?= $clientId ?>" id="downloadAllBase" data-has-files="<?= array_filter($baseDocuments, static fn(array $doc): bool => !empty($doc['file_path'])) ? '1' : '0' ?>"><i class="fa-solid fa-download me-1"></i>Descargar todo</a>
                        <button class="btn btn-sm btn-outline-primary" type="button" id="createBaseFolder"><i class="fa-solid fa-folder-plus me-1"></i>Crear carpeta</button>
                        <button class="btn btn-sm btn-primary" type="button" id="addBaseDocument"><i class="fa-solid fa-plus me-1"></i>Agregar documentos</button>
                    </div>
                </div>
                <form id="clientBaseSearchForm" class="mb-3" role="search">
                    <label class="visually-hidden" for="clientBaseSearchInput">Buscar por requisito</label>
                    <div class="input-group" style="max-width:420px">
                        <input class="form-control" id="clientBaseSearchInput" type="search" placeholder="Escriba el nombre del requisito" autocomplete="off" aria-controls="clientBaseTable">
                        <button class="btn btn-outline-primary" type="submit"><i class="fa-solid fa-magnifying-glass me-1" aria-hidden="true"></i>Ver</button>
                    </div>
                    <div class="small text-muted mt-1" id="clientBaseSearchFeedback" role="status" aria-live="polite"></div>
                </form>
                <div class="table-responsive"><table class="table table-hover align-middle" id="clientBaseTable"><thead><tr><th><input class="form-check-input" id="selectAllBase" type="checkbox" aria-label="Seleccionar todos los requisitos"></th><th>Requisito</th><th>F. Registro</th><th>F. Inicio</th><th>F. Fin</th><th>Estado</th><th>Registrado por</th><th>Acciones</th></tr></thead><tbody>
                    <?php foreach ($baseFolders as $folder): ?>
                    <?php $folderDocs = array_values(array_filter($baseDocuments, static fn(array $doc): bool => (int) ($doc['folder_id'] ?? 0) === (int) $folder['id'])); ?>
                    <tr class="client-pmi-folder-header"><td colspan="8" class="client-pmi-folder-heading"><div class="d-flex align-items-center justify-content-between gap-2"><button class="client-pmi-folder-toggle folder-toggle" type="button" data-folder-id="<?= (int) $folder['id'] ?>" aria-expanded="false"><span class="client-pmi-folder-icon"><i class="fa-solid fa-folder"></i></span><span class="client-pmi-folder-label"><strong><?= e($folder['name']) ?></strong><small><?= count($folderDocs) ?> documento<?= count($folderDocs) === 1 ? '' : 's' ?> dentro de la carpeta</small></span><i class="fa-solid fa-chevron-down ms-2" aria-hidden="true"></i></button><div class="d-flex gap-2"><button class="btn btn-sm btn-outline-primary edit-base-folder" type="button" data-folder-id="<?= (int) $folder['id'] ?>" data-folder-name="<?= e($folder['name']) ?>" title="Editar carpeta" aria-label="Editar carpeta <?= e($folder['name']) ?>"><i class="fa-solid fa-pen"></i></button><form method="post" action="<?= APP_URL ?>/modulos/clientes/pmi_guardar.php"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_folder"><input type="hidden" name="client_id" value="<?= $clientId ?>"><input type="hidden" name="folder_id" value="<?= (int) $folder['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit" title="Eliminar carpeta" aria-label="Eliminar carpeta <?= e($folder['name']) ?>"><i class="fa-solid fa-trash"></i></button></form></div></div></td></tr>
                    <?php foreach ($folderDocs as $index => $document): ?><tr class="client-base-row client-pmi-folder-item <?= $index === count($folderDocs) - 1 ? 'is-last' : '' ?>" data-folder-id="<?= (int) $folder['id'] ?>" hidden><?php require __DIR__ . '/pmi_base_row.php'; ?></tr><?php endforeach; ?>
                    <tr class="client-pmi-folder-gap"><td colspan="8"></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($baseDocuments as $document): if (!empty($document['folder_id'])) continue; ?><tr class="client-base-row"><?php require __DIR__ . '/pmi_base_row.php'; ?></tr><?php endforeach; ?>
                    <?php if (!$baseDocuments && !$baseFolders): ?><tr class="client-base-empty"><td colspan="8" class="text-center text-muted py-4">No hay requisitos registrados para este cliente.</td></tr><?php endif; ?>
                </tbody></table></div>
                </div>
                </div>
            </section>
            <?php elseif ($activeTab === 'formatos'): require __DIR__ . '/pmi_formatos_view.php'; ?>
            <?php else: require __DIR__ . '/pmi_habilitaciones_view.php'; endif; ?>
        </div>
    </div>
</div>
<?php if ($activeTab === 'requisitos'): ?>
<?php if ($projectManagement): ?><div class="modal fade" id="customRequirementModal" tabindex="-1" aria-labelledby="customRequirementTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" method="post" action="<?= e(APP_URL . '/modulos/clientes/pmi_requisito_propio_guardar.php') ?>"><div class="modal-header"><h2 class="modal-title h5" id="customRequirementTitle">Agregar requisito propio</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create"><input type="hidden" name="client_id" value="<?= (int) $clientId ?>"><label class="form-label" for="customRequirementName">Nombre del requisito</label><input class="form-control mb-3" id="customRequirementName" name="name" maxlength="180" required><div class="fw-semibold mb-2">Puestos a los que aplica</div><?php foreach ($general['personal'] as $item): ?><label class="form-check mb-2"><input class="form-check-input js-custom-position" type="checkbox" name="position_ids[]" value="<?= (int) $item['source_id'] ?>"><span class="form-check-label"><?= e($item['personal_name']) ?></span></label><?php endforeach; ?><p class="small text-muted mt-2">Este requisito pertenece al cliente y proyecto seleccionados.</p></div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Guardar</button></div></form></div></div><?php endif; ?>
<div class="modal fade" id="generalPickerModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" method="post" action="<?= APP_URL ?>/modulos/clientes/pmi_guardar.php"><div class="modal-header"><h2 class="modal-title h5" id="generalPickerTitle">Seleccionar requisitos</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_general"><input type="hidden" name="client_id" value="<?= $clientId ?>"><input type="hidden" name="category" id="pickerCategory"><input class="form-control mb-3" id="pickerSearch" placeholder="Buscar en la lista" aria-label="Buscar requisito"><label class="form-check mb-2"><input class="form-check-input" type="checkbox" id="pickerSelectAll"><span class="form-check-label">Seleccionar todos los visibles</span></label><div class="client-pmi-pick-list" id="pickerList"></div></div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Guardar selección</button></div></form></div></div>
<div class="modal fade" id="positionRequirementsModal" tabindex="-1" aria-labelledby="positionRequirementsTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" method="post" action="<?= e(APP_URL . '/modulos/clientes/pmi_guardar.php') ?>"><div class="modal-header"><h2 class="modal-title h5" id="positionRequirementsTitle">Seleccionar requisitos</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_position_requirements"><input type="hidden" name="client_id" value="<?= (int) $clientId ?>"><input type="hidden" name="position_id" id="positionRequirementsId"><input type="hidden" name="custom_selection_present" value="1"><div class="d-flex gap-2 mb-3" role="group" aria-label="Tipo de requisito"><button type="button" class="btn btn-sm btn-primary" id="positionGeneralTab" aria-pressed="true">Requisitos</button><button type="button" class="btn btn-sm btn-outline-primary" id="positionCustomTab" aria-pressed="false">Requisitos propios</button></div><input class="form-control mb-3" id="positionRequirementsSearch" type="search" placeholder="Buscar requisito" aria-label="Buscar requisito"><div class="client-pmi-pick-list" id="positionRequirementsList"></div><div class="client-pmi-pick-list" id="positionCustomList" hidden></div></div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Guardar selección</button></div></form></div></div>
<div class="modal fade" id="equipmentRequirementsModal" tabindex="-1" aria-labelledby="equipmentRequirementsTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable"><form class="modal-content" method="post" action="<?= e(APP_URL . '/modulos/clientes/pmi_guardar.php') ?>"><div class="modal-header"><h2 class="modal-title h5" id="equipmentRequirementsTitle">Documentos del equipo</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_equipment_requirements"><input type="hidden" name="client_id" value="<?= (int) $clientId ?>"><input type="hidden" name="equipment_id" id="equipmentRequirementsId"><input class="form-control mb-3" id="equipmentRequirementsSearch" type="search" placeholder="Buscar documento"><div class="client-pmi-pick-list" id="equipmentRequirementsList"></div></div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Guardar selección</button></div></form></div></div>
<?php require __DIR__ . '/pmi_base_modal.php'; ?>
<?php elseif ($activeTab === 'personal'): require __DIR__ . '/pmi_habilitaciones_modal.php'; ?>
<?php else: $renderFormatModals = true; require __DIR__ . '/pmi_formatos_view.php'; endif; ?>
<?php if ($activeTab !== 'personal'): ?>
<div class="modal fade" id="baseFilePreviewModal" tabindex="-1" aria-labelledby="baseFilePreviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5" id="baseFilePreviewTitle">Vista previa del archivo</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <div class="modal-body client-pmi-preview-body" id="baseFilePreviewBody"></div>
        <div class="modal-footer"><a class="btn btn-outline-primary" id="baseFilePreviewOpen" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square me-2"></i>Abrir en otra pestaña</a><a class="btn btn-primary" id="baseFilePreviewDownload"><i class="fa-solid fa-download me-2"></i>Descargar</a><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cerrar</button></div>
    </div></div>
</div>
<?php endif; ?>
<?php if ($activeTab === 'requisitos'): ?>
<div class="modal fade client-pmi-folder-modal" id="baseFolderModal" tabindex="-1" aria-labelledby="baseFolderTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered client-pmi-folder-dialog">
        <form class="modal-content" method="post" action="<?= APP_URL ?>/modulos/clientes/pmi_guardar.php" id="baseFolderForm">
            <h2 class="modal-title" id="baseFolderTitle">Crear carpeta de documentos</h2>
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" id="baseFolderAction" value="create_folder">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">
            <input type="hidden" name="folder_id" id="baseFolderId" value="">
            <label class="form-label" for="baseFolderName">Nombre de la carpeta</label>
            <input class="form-control" id="baseFolderName" name="folder_name" maxlength="120" placeholder="Ej.: Documentos de seguridad" required>
            <div class="client-pmi-folder-select-heading">
                <span>Registros que se mostrarán</span>
                <label for="baseFolderSelectAll"><input class="form-check-input me-1" type="checkbox" id="baseFolderSelectAll"> Marcar todos</label>
            </div>
            <div class="client-pmi-folder-list" id="baseFolderSelection">
                <?php foreach ($baseDocuments as $document): ?>
                    <label class="client-pmi-folder-choice"><input class="form-check-input base-folder-document-check" type="checkbox" name="document_ids[]" value="<?= (int) $document['id'] ?>" data-folder-id="<?= (int) ($document['folder_id'] ?? 0) ?>"><span><?= e($document['name']) ?></span></label>
                <?php endforeach; ?>
            </div>
            <div class="client-pmi-folder-actions">
                <button class="btn btn-primary" type="submit" id="baseFolderSubmit">Crear carpeta</button>
                <button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Cancelar</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const pmiProject = <?= (int) $projectId ?>;
    document.querySelectorAll('.js-custom-requirement').forEach(button => button.addEventListener('click', () => {
        document.querySelectorAll('.js-custom-position').forEach(input => { input.checked = input.value === button.dataset.position; });
        document.getElementById('customRequirementName').value = '';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('customRequirementModal')).show();
    }));
    <?php if (!$projectManagement && $activeTab !== 'personal'): ?>
    document.querySelectorAll('.client-pmi-draggable-requirement').forEach(item => { item.draggable = false; });
    <?php endif; ?>
    document.querySelectorAll('[data-sort-position-id], [data-sort-equipment-id], [data-sort-custom-position-id]').forEach(list => {
        let dragging = null;
        let originalOrder = [];
        let savingOrder = false;
        list.addEventListener('dragstart', event => {
            const chip = event.target.closest('.client-pmi-draggable-requirement');
            if (!chip || savingOrder) { event.preventDefault(); return; }
            dragging = chip;
            originalOrder = Array.from(list.children);
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', chip.dataset.requirementId);
            requestAnimationFrame(() => chip.classList.add('is-dragging'));
        });
        list.addEventListener('dragover', event => {
            if (!dragging) return;
            event.preventDefault();
            const target = event.target.closest('.client-pmi-draggable-requirement');
            list.querySelectorAll('.is-drop-target').forEach(chip => chip.classList.remove('is-drop-target'));
            if (target && target !== dragging) target.classList.add('is-drop-target');
        });
        list.addEventListener('drop', async event => {
            if (!dragging) return;
            event.preventDefault();
            const target = event.target.closest('.client-pmi-draggable-requirement');
            if (!target || target === dragging) return;
            const previousOrder = [...originalOrder];
            const from = previousOrder.indexOf(dragging);
            const to = previousOrder.indexOf(target);
            if (from < 0 || to < 0) return;
            const swappedOrder = [...previousOrder];
            [swappedOrder[from], swappedOrder[to]] = [swappedOrder[to], swappedOrder[from]];
            dragging.classList.remove('is-dragging');
            list.querySelectorAll('.is-drop-target').forEach(chip => chip.classList.remove('is-drop-target'));
            list.replaceChildren(...swappedOrder);
            savingOrder = true;
            const ids = Array.from(list.children, chip => chip.dataset.requirementId);
            const body = new FormData();
            body.set('csrf_token', <?= json_encode(csrf_token()) ?>);
            body.set('client_id', <?= json_encode((string) $clientId) ?>);
            body.set('proyecto_id', String(pmiProject));
            const equipmentId = list.dataset.sortEquipmentId;
            const customPositionId = list.dataset.sortCustomPositionId;
            body.set(equipmentId ? 'equipment_id' : 'position_id', equipmentId || customPositionId || list.dataset.sortPositionId);
            ids.forEach(id => body.append('requirement_ids[]', id));
            try {
                const response = await fetch(equipmentId ? <?= json_encode(APP_URL . '/modulos/clientes/pmi_orden_documentos_equipo.php') ?> : customPositionId ? <?= json_encode(APP_URL . '/modulos/clientes/pmi_orden_requisitos_propios.php') ?> : <?= json_encode(APP_URL . '/modulos/clientes/pmi_orden_requisitos.php') ?>, { method: 'POST', body });
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el orden.');
            } catch (error) {
                list.replaceChildren(...previousOrder);
                Swal.fire('Atención', error.message, 'warning');
            } finally {
                savingOrder = false;
            }
        });
        list.addEventListener('dragend', () => {
            dragging?.classList.remove('is-dragging');
            list.querySelectorAll('.is-drop-target').forEach(chip => chip.classList.remove('is-drop-target'));
            dragging = null;
        });
    });
    const photoInput = document.getElementById('clientPmiPhotoInput');
    const changePhotoButton = document.getElementById('clientPmiPhoto');
    const downloadPhotoButton = document.getElementById('downloadClientPmiPhoto');
    changePhotoButton?.addEventListener('click', () => photoInput.click());
    changePhotoButton?.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); photoInput.click(); } });
    photoInput?.addEventListener('change', async () => {
        const file = photoInput.files?.[0];
        if (!file) return;
        const body = new FormData();
        body.set('csrf_token', <?= json_encode(csrf_token()) ?>);
        body.set('client_id', <?= json_encode((string) $clientId) ?>);
        body.set('photo', file);
        changePhotoButton.disabled = true;
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/modulos/clientes/pmi_foto.php') ?>, { method: 'POST', body });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo cambiar la foto.');
            const url = <?= json_encode(APP_URL . '/') ?> + result.path;
            document.getElementById('clientPmiPhoto').src = url + '?v=' + Date.now();
            downloadPhotoButton.href = url;
            downloadPhotoButton.download = <?= json_encode($client ? $client['business_name'] . ' - Foto.' : '') ?> + result.path.split('.').pop();
            downloadPhotoButton.classList.remove('disabled');
            downloadPhotoButton.removeAttribute('aria-disabled');
        } catch (error) {
            Swal.fire('Atención', error.message, 'warning');
        } finally {
            changePhotoButton.disabled = false;
            photoInput.value = '';
        }
    });
    document.getElementById('clientProjectSelect')?.addEventListener('change', event => {
        const url = new URL(window.location.href);
        url.searchParams.set('proyecto_id', event.target.value);
        url.searchParams.delete('puesto_id');
        url.searchParams.delete('habilitacion_pagina');
        window.location.href = url.href;
    });
    document.querySelectorAll('form[action*="/modulos/clientes/pmi_"]').forEach(form => {
        <?php if ($projectManagement): ?>
        const mode = document.createElement('input'); mode.type = 'hidden'; mode.name = 'gestion_proyecto'; mode.value = '1'; form.append(mode);
        <?php endif; ?>
        if (!form.querySelector('input[name="proyecto_id"]')) {
            const input = document.createElement('input'); input.type = 'hidden'; input.name = 'proyecto_id'; input.defaultValue = String(pmiProject); form.append(input);
        }
    });
    document.querySelectorAll('a[href*="/modulos/clientes/pmi_"]').forEach(link => {
        const url = new URL(link.href); url.searchParams.set('proyecto_id', String(pmiProject)); link.href = url.href;
    });
    const previewModal = document.getElementById('baseFilePreviewModal');
    const previewBody = document.getElementById('baseFilePreviewBody');
    if (previewModal && previewBody) previewModal.addEventListener('hidden.bs.modal', () => previewBody.replaceChildren());
    document.addEventListener('click', event => {
        const button = event.target.closest('.preview-base-document');
        if (!button || !previewModal || !previewBody) return;
        const path = button.dataset.filePath || '';
        if (!/^archivos\/clientes_pmi(?:_formatos)?\/[A-Za-z0-9_-]+\.(?:pdf|jpe?g|png|webp|docx?|xlsx?)$/i.test(path)) {
            Swal.fire('Vista previa no disponible', 'La ruta del archivo no es válida.', 'warning');
            return;
        }
        const url = <?= json_encode(APP_URL) ?> + '/' + path.split('/').map(encodeURIComponent).join('/');
        const name = button.dataset.documentName || 'Archivo';
        const isPdf = /\.pdf$/i.test(path);
        const isOffice = /\.(?:docx?|xlsx?)$/i.test(path);
        if (isOffice) {
            const message = document.createElement('p');
            message.className = 'text-muted py-5 mb-0';
            message.textContent = 'Los archivos de Word y Excel no tienen vista previa aquí. Use Descargar para abrirlos en su dispositivo.';
            previewBody.replaceChildren(message);
        } else {
            const preview = document.createElement(isPdf ? 'iframe' : 'img');
            preview.src = url;
            if (isPdf) preview.title = 'Vista previa de ' + name;
            else preview.alt = 'Archivo adjunto de ' + name;
            previewBody.replaceChildren(preview);
        }
        document.getElementById('baseFilePreviewTitle').textContent = name;
        const openLink = document.getElementById('baseFilePreviewOpen');
        openLink.href = url;
        openLink.classList.toggle('d-none', isOffice);
        document.getElementById('baseFilePreviewDownload').href = <?= json_encode(APP_URL) ?> + '/modulos/clientes/pmi_descargar.php?cliente_id=<?= $clientId ?>&proyecto_id=' + pmiProject + '&tipo=' + encodeURIComponent(button.dataset.downloadType || 'base') + '&ids[]=' + encodeURIComponent(button.dataset.documentId);
        bootstrap.Modal.getOrCreateInstance(previewModal).show();
    });
    document.addEventListener('click', event => {
        const button = event.target.closest('.edit-base-folder');
        if (!button) return;
        const id = button.dataset.folderId;
        const choices = Array.from(document.querySelectorAll('.base-folder-document-check'));
        choices.forEach(check => {
            const available = check.dataset.folderId === '0' || check.dataset.folderId === id;
            check.disabled = !available;
            check.closest('.client-pmi-folder-choice').hidden = !available;
            check.checked = check.dataset.folderId === id;
        });
        const available = choices.filter(check => !check.disabled);
        const selectAll = document.getElementById('baseFolderSelectAll');
        selectAll.checked = available.length > 0 && available.every(check => check.checked);
        selectAll.indeterminate = available.some(check => check.checked) && !selectAll.checked;
        document.getElementById('baseFolderAction').value = 'update_folder';
        document.getElementById('baseFolderId').value = id;
        document.getElementById('baseFolderTitle').textContent = 'Editar carpeta de documentos';
        document.getElementById('baseFolderSubmit').textContent = 'Guardar cambios';
        document.getElementById('baseFolderName').value = button.dataset.folderName;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('baseFolderModal')).show();
    });
    document.addEventListener('submit', async event => {
        const action = event.target.querySelector('input[name="action"]')?.value;
        if (action !== 'delete_base' && action !== 'delete_folder') return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const folderName = event.target.closest('.client-pmi-folder-header')?.querySelector('.client-pmi-folder-label strong')?.textContent?.trim() || '';
        const formatFolder = (event.target.getAttribute('action') || '').includes('pmi_formatos_guardar.php');
        const result = await Swal.fire(action === 'delete_folder'
            ? {titleText: `Eliminar carpeta ${folderName}`, text: formatFolder ? 'Los formatos y sus archivos se conservarán en la lista general.' : 'Los requisitos y sus archivos se conservarán en la lista general.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Eliminar carpeta', cancelButtonText: 'Cancelar'}
            : {titleText: '¿Eliminar requisito?', text: 'Esta acción eliminará el requisito y su archivo adjunto.', icon: 'warning', showCancelButton: true, confirmButtonText: 'Sí, eliminar', cancelButtonText: 'Cancelar', confirmButtonColor: '#dc3545'});
        if (result.isConfirmed) HTMLFormElement.prototype.submit.call(event.target);
    }, true);
    <?php if (!empty($_GET['error'])): ?>
    Swal.fire({ title: 'Atención', text: <?= json_encode((string) $_GET['error'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, icon: 'warning', confirmButtonText: 'Aceptar' });
    const cleanUrl = new URL(window.location.href);
    cleanUrl.searchParams.delete('error');
    window.history.replaceState(null, '', cleanUrl);
    <?php endif; ?>
    const search = $('#clientSearch');
    search.select2({theme:'bootstrap4',width:'100%',placeholder:'Escriba la razón social o el RUC',ajax:{url:'<?= APP_URL ?>/modulos/clientes/buscar.php',dataType:'json',delay:250,data:params=>({q:params.term||''}),processResults:data=>({results:data.results||[]})}});
    search.on('select2:select', event => { window.location.href = '<?= APP_URL ?>/modulos/clientes/pmi.php?cliente_id=' + encodeURIComponent(event.params.data.id); });
    document.querySelectorAll('.client-pmi-tabs button').forEach(button=>button.addEventListener('click',()=>{if(button.classList.contains('active'))return;const url=new URL(window.location.href);url.searchParams.set('tab',button.dataset.tab);url.searchParams.delete('categoria');url.searchParams.delete('habilitacion_buscar');url.searchParams.delete('habilitacion_pagina');window.location.href=url.href}));
    function showGeneralCategory(category) {
        document.querySelectorAll('.client-pmi-general-tab-group').forEach(group => group.classList.toggle('is-active', group.dataset.category === category));
        document.querySelectorAll('[data-category-tab]').forEach(tab => tab.setAttribute('aria-pressed', tab.dataset.categoryTab === category ? 'true' : 'false'));
        document.querySelectorAll('[data-category-body]').forEach(body => { body.hidden = body.dataset.categoryBody !== category; });
        const url = new URL(window.location.href);
        if (category === 'personal') url.searchParams.delete('categoria'); else url.searchParams.set('categoria', category);
        window.history.replaceState(null, '', url);
    }
    document.querySelectorAll('[data-category-tab]').forEach(button => button.addEventListener('click', () => showGeneralCategory(button.dataset.categoryTab)));
    const pickerModal=document.getElementById('generalPickerModal');if(!pickerModal)return;
    const pickerList=document.getElementById('pickerList');const pickerSearch=document.getElementById('pickerSearch');const selectAll=document.getElementById('pickerSelectAll');
    const selected={personal:new Set(<?= json_encode(array_map('intval',array_column($general['personal'],'source_id'))) ?>),equipos:new Set(<?= json_encode(array_map('intval',array_column($general['equipos'],'source_id'))) ?>)};
    function filterPicker(){const term=pickerSearch.value.toLocaleLowerCase();pickerList.querySelectorAll('.client-pmi-pick-row').forEach(row=>{row.hidden=!row.textContent.toLocaleLowerCase().includes(term)});selectAll.checked=false}
    pickerSearch.addEventListener('input',filterPicker);
    selectAll.addEventListener('change',()=>pickerList.querySelectorAll('.client-pmi-pick-row:not([hidden]) input').forEach(input=>{input.checked=selectAll.checked}));
    document.querySelectorAll('[data-open-picker]').forEach(button=>button.addEventListener('click',async()=>{
        const category=button.dataset.openPicker;showGeneralCategory(category);document.getElementById('pickerCategory').value=category;document.getElementById('generalPickerTitle').textContent='Seleccionar '+(category==='personal'?'puestos de trabajo':'equipos');pickerSearch.value='';pickerList.textContent='Cargando…';selectAll.checked=false;
        bootstrap.Modal.getOrCreateInstance(pickerModal).show();
        try{const response=await fetch('<?= APP_URL ?>/modulos/clientes/pmi_catalogo.php?categoria='+category);if(!response.ok)throw new Error('No se pudo cargar el catálogo.');const data=await response.json();pickerList.replaceChildren();if(!data.items.length){pickerList.textContent='No hay registros disponibles.';return}data.items.forEach(item=>{const label=document.createElement('label');label.className='client-pmi-pick-row';const input=document.createElement('input');input.type='checkbox';input.className='form-check-input';input.name='source_ids[]';input.value=item.id;input.checked=selected[category].has(Number(item.id));const span=document.createElement('span');span.textContent=item.text;label.append(input,span);pickerList.append(label)})}catch(error){pickerList.textContent=error.message}
    }));
    const equipmentModal = document.getElementById('equipmentRequirementsModal');
    const equipmentList = document.getElementById('equipmentRequirementsList');
    const equipmentSearch = document.getElementById('equipmentRequirementsSearch');
    const equipmentSave = equipmentModal.querySelector('button[type="submit"]');
    const selectedEquipmentDocuments = <?= json_encode(array_map(static fn(array $rows): array => array_map('intval', array_column($rows, 'document_id')), $equipmentRequirements)) ?>;
    function showEquipment(id) {
        document.querySelectorAll('[data-equipment-group]').forEach(group => group.classList.toggle('is-active', group.dataset.equipmentGroup === id));
        document.querySelectorAll('[data-equipment-panel]').forEach(panel => { panel.hidden = panel.dataset.equipmentPanel !== id; });
        const url = new URL(location.href); url.searchParams.set('equipo_id', id); history.replaceState(null, '', url);
    }
    document.querySelectorAll('[data-equipment-tab]').forEach(button => button.addEventListener('click', () => showEquipment(button.dataset.equipmentTab)));
    equipmentSearch.addEventListener('input', () => equipmentList.querySelectorAll('.client-pmi-pick-row').forEach(row => { row.hidden = !row.textContent.toLocaleLowerCase().includes(equipmentSearch.value.toLocaleLowerCase()); }));
    document.querySelectorAll('[data-equipment-requirements]').forEach(button => button.addEventListener('click', async () => {
        const id = button.dataset.equipmentRequirements; showEquipment(id);
        document.getElementById('equipmentRequirementsId').value = id;
        document.getElementById('equipmentRequirementsTitle').textContent = 'Documentos de ' + button.dataset.equipmentName;
        equipmentSearch.value = ''; equipmentList.textContent = 'Cargando…'; equipmentSave.disabled = true;
        bootstrap.Modal.getOrCreateInstance(equipmentModal).show();
        try {
            const response = await fetch('<?= APP_URL ?>/modulos/clientes/pmi_catalogo.php?categoria=documentos_equipos');
            if (!response.ok) throw new Error('No se pudo cargar el catálogo de documentos.');
            const data = await response.json(); equipmentList.replaceChildren();
            if (!data.items.length) { equipmentList.textContent = 'No hay documentos disponibles.'; equipmentSave.disabled = false; return; }
            const selected = new Set(selectedEquipmentDocuments[id] || []);
            data.items.forEach(item => { const label = document.createElement('label'); label.className = 'client-pmi-pick-row'; const input = document.createElement('input'); input.type = 'checkbox'; input.className = 'form-check-input'; input.name = 'source_ids[]'; input.value = item.id; input.checked = selected.has(Number(item.id)); const name = document.createElement('span'); name.textContent = item.text; label.append(input, name); equipmentList.append(label); });
            equipmentSave.disabled = false;
        } catch (error) { equipmentList.textContent = error.message; }
    }));
    const positionModal = document.getElementById('positionRequirementsModal');
    const positionList = document.getElementById('positionRequirementsList');
    const positionSearch = document.getElementById('positionRequirementsSearch');
    const positionSave = positionModal.querySelector('button[type="submit"]');
    const selectedPositionRequirements = <?= json_encode(array_map(static fn(array $rows): array => array_map('intval', array_column($rows, 'requirement_id')), $positionRequirements)) ?>;
    const customRequirementCatalog = <?= json_encode($customRequirementCatalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const selectedCustomRequirements = <?= json_encode(array_map(static fn(array $rows): array => array_map('intval', array_column($rows, 'id')), $customPositionRequirements)) ?>;
    const customList = document.getElementById('positionCustomList');
    const generalTab = document.getElementById('positionGeneralTab');
    const customTab = document.getElementById('positionCustomTab');
    function showRequirementTab(custom) {
        positionList.hidden = custom; customList.hidden = !custom;
        for (const [tab, active] of [[generalTab,!custom],[customTab,custom]]) { tab.classList.toggle('btn-primary', active); tab.classList.toggle('btn-outline-primary', !active); tab.setAttribute('aria-pressed', String(active)); }
        positionSearch.dispatchEvent(new Event('input'));
    }
    generalTab.addEventListener('click', () => showRequirementTab(false));
    customTab.addEventListener('click', () => showRequirementTab(true));
    function showPosition(positionId) {
        document.querySelectorAll('[data-position-group]').forEach(group => group.classList.toggle('is-active', group.dataset.positionGroup === positionId));
        document.querySelectorAll('[data-position-tab]').forEach(tab => tab.setAttribute('aria-pressed', tab.dataset.positionTab === positionId ? 'true' : 'false'));
        document.querySelectorAll('[data-position-panel]').forEach(panel => { panel.hidden = panel.dataset.positionPanel !== positionId; });
        const url = new URL(window.location.href);
        url.searchParams.set('puesto_id', positionId);
        window.history.replaceState(null, '', url);
    }
    document.querySelectorAll('[data-position-tab]').forEach(button => button.addEventListener('click', () => showPosition(button.dataset.positionTab)));
    positionSearch.addEventListener('input', () => {
        const term = positionSearch.value.toLocaleLowerCase();
        positionModal.querySelectorAll('.client-pmi-pick-row').forEach(row => { row.hidden = !row.textContent.toLocaleLowerCase().includes(term); });
    });
    document.querySelectorAll('[data-position-requirements]').forEach(button => button.addEventListener('click', async () => {
        const positionId = button.dataset.positionRequirements;
        showPosition(positionId);
        document.getElementById('positionRequirementsId').value = positionId;
        document.getElementById('positionRequirementsTitle').textContent = 'Requisitos de ' + button.dataset.positionName;
        positionSearch.value = '';
        customList.replaceChildren();
        const selectedCustom = new Set(selectedCustomRequirements[positionId] || []);
        customRequirementCatalog.forEach(item => { const label=document.createElement('label'); label.className='client-pmi-pick-row'; const input=document.createElement('input'); input.type='checkbox'; input.className='form-check-input'; input.name='custom_ids[]'; input.value=item.id; input.checked=selectedCustom.has(Number(item.id)); const name=document.createElement('span'); name.textContent=item.name; label.append(input,name); customList.append(label); });
        if (!customRequirementCatalog.length) customList.textContent = 'No hay requisitos propios para este proyecto.';
        showRequirementTab(false);
        positionList.textContent = 'Cargando…';
        positionSave.disabled = true;
        bootstrap.Modal.getOrCreateInstance(positionModal).show();
        try {
            const response = await fetch('<?= APP_URL ?>/modulos/clientes/pmi_catalogo.php?categoria=requisitos');
            if (!response.ok) throw new Error('No se pudo cargar el catálogo de requisitos.');
            const data = await response.json();
            positionList.replaceChildren();
            if (!data.items.length) { positionList.textContent = 'No hay requisitos disponibles.'; return; }
            const selected = new Set(selectedPositionRequirements[positionId] || []);
            data.items.forEach(item => {
                const label = document.createElement('label');
                label.className = 'client-pmi-pick-row';
                const input = document.createElement('input');
                input.type = 'checkbox'; input.className = 'form-check-input'; input.name = 'source_ids[]'; input.value = item.id;
                input.checked = selected.has(Number(item.id));
                const name = document.createElement('span'); name.textContent = item.text;
                label.append(input, name); positionList.append(label);
            });
            positionSave.disabled = false;
        } catch (error) { positionList.textContent = error.message; }
    }));
    const baseModal = document.getElementById('baseDocumentModal');
    const baseForm = baseModal.querySelector('form');
    const baseCatalog = $('#baseDocumentCatalog');
    const catalogUrl = '<?= APP_URL ?>/modulos/clientes/pmi_catalogo_base.php';
    const csrf = baseForm.querySelector('[name="csrf_token"]').value;
    const catalogDialog = async options => {
        const focusTrap = bootstrap.Modal.getOrCreateInstance(baseModal)?._focustrap;
        focusTrap?.deactivate?.();
        try {
            return await Swal.fire({...options, didOpen: () => Swal.getInput()?.focus()});
        } finally {
            setTimeout(() => focusTrap?.activate?.(), 0);
        }
    };
    baseCatalog.select2({
        theme: 'bootstrap4', width: '100%', dropdownParent: $('#baseDocumentModal'),
        placeholder: 'Buscar documento',
        ajax: {url: catalogUrl, dataType: 'json', delay: 250,
            data: params => ({client_id: '<?= $clientId ?>', proyecto_id: pmiProject, q: params.term || ''}),
            processResults: data => ({results: data.results || []})}
    });
    baseCatalog.on('select2:open', () => document.querySelector('.select2-container--open .select2-search__field')?.focus());
    const clearBaseModal = () => {
        baseForm.reset();
        baseCatalog.val(null).trigger('change');
        document.getElementById('baseDocumentId').value = '';
        document.getElementById('baseObservationHistory').classList.add('d-none');
        document.getElementById('baseObservationList').replaceChildren();
        document.getElementById('baseCurrentFile').classList.add('d-none');
        document.getElementById('baseCurrentFile').replaceChildren();
    };
    const today = () => {const date = new Date(); return [date.getFullYear(), String(date.getMonth()+1).padStart(2,'0'), String(date.getDate()).padStart(2,'0')].join('-');};
    document.getElementById('addBaseDocument').addEventListener('click', () => {
        clearBaseModal();
        document.getElementById('baseDocumentRegistration').value = today();
        document.getElementById('baseDocumentTitle').textContent = 'Agregar documentos';
        bootstrap.Modal.getOrCreateInstance(baseModal).show();
    });
    document.querySelectorAll('.edit-base-document').forEach(button => button.addEventListener('click', async () => {
        const item = JSON.parse(button.dataset.document);
        clearBaseModal();
        document.getElementById('baseDocumentId').value = item.id;
        if (item.catalog_id) baseCatalog.append(new Option(item.name, item.catalog_id, true, true)).trigger('change');
        document.getElementById('baseDocumentRegistration').value = item.registration_date || item.created_at.substring(0,10);
        document.getElementById('baseDocumentStart').value = item.start_date || '';
        document.getElementById('baseDocumentEnd').value = item.end_date || '';
        document.getElementById('baseDocumentTitle').textContent = 'Editar documento';
        const currentFile = document.getElementById('baseCurrentFile');
        if (item.file_path) {const link = document.createElement('a'); link.href = '<?= APP_URL ?>/' + item.file_path; link.target = '_blank'; link.rel = 'noopener'; link.textContent = 'Ver archivo actual'; currentFile.append(link); currentFile.classList.remove('d-none');}
        bootstrap.Modal.getOrCreateInstance(baseModal).show();
        try {
            const response = await fetch('<?= APP_URL ?>/modulos/clientes/pmi_observaciones.php?client_id=<?= $clientId ?>&proyecto_id=' + pmiProject + '&document_id=' + encodeURIComponent(item.id));
            if (!response.ok) return;
            const data = await response.json();
            if (!data.observations?.length) return;
            const list = document.getElementById('baseObservationList');
            data.observations.forEach(entry => {const box = document.createElement('div'); box.className = 'border-top py-2'; const head = document.createElement('strong'); head.textContent = entry.user_name + ' · ' + entry.created_at; const note = document.createElement('div'); note.textContent = entry.note; box.append(head, note); list.append(box);});
            document.getElementById('baseObservationHistory').classList.remove('d-none');
        } catch (error) { /* El documento sigue siendo editable si falla el historial. */ }
    }));
    document.getElementById('addBaseCatalog').addEventListener('click', async () => {
        const result = await catalogDialog({title: 'Nuevo requisito', input: 'text', inputPlaceholder: 'Nombre del requisito', showCancelButton: true, confirmButtonText: 'Agregar', cancelButtonText: 'Cancelar', inputValidator: value => !value?.trim() ? 'Ingrese el nombre del requisito.' : undefined});
        if (!result.isConfirmed) return;
        const body = new FormData(); body.set('csrf_token', csrf); body.set('client_id', '<?= $clientId ?>'); body.set('proyecto_id', String(pmiProject)); body.set('action', 'add'); body.set('name', result.value.trim());
        try {const response = await fetch(catalogUrl, {method:'POST', body}); const data = await response.json(); if (!data.ok) throw new Error(data.message || 'No se pudo crear.'); baseCatalog.append(new Option(data.item.text, data.item.id, true, true)).trigger('change');} catch (error) {Swal.fire('Atención', error.message, 'warning');}
    });
    document.getElementById('deleteBaseCatalog').addEventListener('click', async () => {
        const id = baseCatalog.val();
        if (!id) {Swal.fire('Atención','Seleccione primero un documento.','warning'); return;}
        const answer = await catalogDialog({title:'¿Eliminar nombre del catálogo?',text:'Solo se puede eliminar si no tiene registros guardados.',icon:'warning',showCancelButton:true,confirmButtonText:'Sí, eliminar',cancelButtonText:'Cancelar'});
        if (!answer.isConfirmed) return;
        const body = new FormData(); body.set('csrf_token', csrf); body.set('client_id', '<?= $clientId ?>'); body.set('proyecto_id', String(pmiProject)); body.set('action', 'delete'); body.set('id', id);
        try {const response = await fetch(catalogUrl,{method:'POST',body}); const data = await response.json(); if (!data.ok) throw new Error(data.message || 'No se pudo eliminar.'); baseCatalog.find('option').filter((_, option) => option.value === String(id)).remove(); baseCatalog.val(null).trigger('change');} catch(error) {Swal.fire('Atención',error.message,'warning');}
    });
    const baseChecks=()=>Array.from(document.querySelectorAll('.base-document-check'));
    document.getElementById('downloadAllBase').addEventListener('click',event=>{if(event.currentTarget.dataset.hasFiles==='0'){event.preventDefault();Swal.fire('Atención','No hay archivos adjuntos disponibles para descargar.','warning')}});
    const selectAllBase=document.getElementById('selectAllBase');
    const baseTable=document.getElementById('clientBaseTable');
    const baseSearchForm=document.getElementById('clientBaseSearchForm');
    const baseSearchInput=document.getElementById('clientBaseSearchInput');
    const baseSearchFeedback=document.getElementById('clientBaseSearchFeedback');
    const baseRows=Array.from(baseTable.querySelectorAll('.client-base-row'));
    const baseFolderButtons=Array.from(baseTable.querySelectorAll('.folder-toggle'));
    const normalizeBaseSearch=value=>String(value||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase();
    let appliedBaseSearch='';
    let previousFolderStates=null;
    const selectableBaseChecks=()=>baseChecks().filter(check=>!appliedBaseSearch||!check.closest('tr').hidden);
    const syncSelectAllBase=()=>{const items=selectableBaseChecks();selectAllBase.checked=items.length>0&&items.every(check=>check.checked);selectAllBase.indeterminate=items.some(check=>check.checked)&&!selectAllBase.checked};
    selectAllBase.addEventListener('change',event=>{selectableBaseChecks().forEach(check=>{check.checked=event.target.checked});selectAllBase.indeterminate=false});
    baseChecks().forEach(check=>check.addEventListener('change',syncSelectAllBase));
    const setBaseFolderExpanded=(button,expand)=>{
        button.setAttribute('aria-expanded',expand?'true':'false');
        button.closest('.client-pmi-folder-header').classList.toggle('is-open',expand);
        const icon=button.querySelector('.fa-chevron-down,.fa-chevron-up');
        icon?.classList.toggle('fa-chevron-up',expand);
        icon?.classList.toggle('fa-chevron-down',!expand);
    };
    baseFolderButtons.forEach(button=>button.addEventListener('click',()=>{
        if(appliedBaseSearch)return;
        const expand=button.getAttribute('aria-expanded')!=='true';
        baseRows.filter(row=>row.dataset.folderId===button.dataset.folderId).forEach(row=>{row.hidden=!expand});
        setBaseFolderExpanded(button,expand);
    }));
    const baseNoResults=document.createElement('tr');
    baseNoResults.innerHTML='<td colspan="8" class="text-center text-muted py-4">No se encontraron requisitos con esa búsqueda.</td>';
    baseNoResults.hidden=true;
    baseTable.tBodies[0].append(baseNoResults);
    baseSearchForm.addEventListener('submit',event=>{
        event.preventDefault();
        const term=normalizeBaseSearch(baseSearchInput.value.trim());
        if(term&&!appliedBaseSearch)previousFolderStates=new Map(baseFolderButtons.map(button=>[button.dataset.folderId,button.getAttribute('aria-expanded')==='true']));
        appliedBaseSearch=term;
        let matches=0;
        baseRows.forEach(row=>{
            const match=term&&normalizeBaseSearch(row.cells[1]?.textContent).includes(term);
            if(match)matches++;
            row.hidden=term?!match:(row.dataset.folderId?!baseFolderButtons.some(button=>button.dataset.folderId===row.dataset.folderId&&button.getAttribute('aria-expanded')==='true'):false);
        });
        baseFolderButtons.forEach(button=>{
            const header=button.closest('.client-pmi-folder-header');
            const folderHasMatch=baseRows.some(row=>row.dataset.folderId===button.dataset.folderId&&!row.hidden);
            header.hidden=!!term&&!folderHasMatch;
            const gap=header.nextElementSibling;
            let next=gap;
            while(next?.classList.contains('client-pmi-folder-item'))next=next.nextElementSibling;
            if(next?.classList.contains('client-pmi-folder-gap'))next.hidden=header.hidden;
            setBaseFolderExpanded(button,term?folderHasMatch:(previousFolderStates?.get(button.dataset.folderId)??button.getAttribute('aria-expanded')==='true'));
            button.disabled=!!term;
        });
        if(!term&&previousFolderStates){
            baseRows.forEach(row=>{if(row.dataset.folderId)row.hidden=!previousFolderStates.get(row.dataset.folderId)});
            previousFolderStates=null;
        }
        baseTable.querySelector('.client-base-empty')?.toggleAttribute('hidden',!!term);
        baseNoResults.hidden=!term||matches>0;
        baseSearchFeedback.textContent=term?`${matches} requisito${matches===1?'':'s'} encontrado${matches===1?'':'s'}`:'';
        syncSelectAllBase();
    });
    const folderChoices=()=>Array.from(document.querySelectorAll('.base-folder-document-check:not(:disabled)'));
    const folderSelectAll=document.getElementById('baseFolderSelectAll');
    const syncFolderSelectAll=()=>{const choices=folderChoices();folderSelectAll.checked=choices.length>0&&choices.every(check=>check.checked);folderSelectAll.indeterminate=choices.some(check=>check.checked)&&!folderSelectAll.checked};
    folderSelectAll.addEventListener('change',()=>folderChoices().forEach(check=>{check.checked=folderSelectAll.checked}));
    folderChoices().forEach(check=>check.addEventListener('change',syncFolderSelectAll));
    document.getElementById('createBaseFolder').addEventListener('click',()=>{
        document.querySelectorAll('.base-folder-document-check').forEach(check=>{check.disabled=check.dataset.folderId!=='0';check.closest('.client-pmi-folder-choice').hidden=check.disabled});
        if(!folderChoices().length){Swal.fire('Atención','No hay documentos sin carpeta para organizar.','warning');return}
        const selected=new Set(baseChecks().filter(check=>check.checked&&!check.closest('tr').dataset.folderId).map(check=>check.value));
        folderChoices().forEach(check=>{check.checked=selected.has(check.value)});
        syncFolderSelectAll();
        document.getElementById('baseFolderAction').value='create_folder';
        document.getElementById('baseFolderId').value='';
        document.getElementById('baseFolderTitle').textContent='Crear carpeta de documentos';
        document.getElementById('baseFolderSubmit').textContent='Crear carpeta';
        document.getElementById('baseFolderName').value='';
        bootstrap.Modal.getOrCreateInstance(document.getElementById('baseFolderModal')).show();
    });
    document.getElementById('baseFolderForm').addEventListener('submit',event=>{if(folderChoices().some(check=>check.checked))return;event.preventDefault();Swal.fire('Atención','Seleccione al menos un documento para la carpeta.','warning')});
    document.getElementById('downloadSelectedBase').addEventListener('click',()=>{const checks=baseChecks().filter(check=>check.checked);if(!checks.length){Swal.fire('Atención','Seleccione al menos un requisito.','warning');return}const ids=checks.filter(check=>check.dataset.hasFile==='1').map(check=>check.value);if(!ids.length){Swal.fire('Atención','Los requisitos seleccionados no tienen archivos adjuntos.','warning');return}const params=new URLSearchParams({cliente_id:'<?= $clientId ?>', proyecto_id:String(pmiProject)});ids.forEach(id=>params.append('ids[]',id));window.location.href='<?= APP_URL ?>/modulos/clientes/pmi_descargar.php?'+params.toString()});
});
</script>
<?php if ($client && $activeTab === 'formatos'): require __DIR__ . '/pmi_formatos_script.php'; endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
