<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/upload.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
verify_csrf($_POST['csrf_token'] ?? null);
$clientId = (int) ($_POST['client_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');
$target = 'modulos/clientes/pmi.php?' . http_build_query(['cliente_id'=>$clientId, 'proyecto_id'=>(int) ($_POST['proyecto_id'] ?? 0), 'tab'=>$action === 'create' ? 'requisitos' : 'personal', 'gestion_proyecto'=>$action === 'create' ? '1' : '0']);
$newFile = null;
try {
    $projectId = pmi_project_id($clientId, $_POST);
    if ($action === 'create') {
        require_module_access('clientes.informacion_proyectos');
        $name = trim((string) ($_POST['name'] ?? ''));
        $positions = $_POST['position_ids'] ?? [];
        if ($name === '' || mb_strlen($name)>180 || !is_array($positions) || count($positions)>200) throw new DomainException('Ingrese el requisito y seleccione al menos un puesto.');
        $positions = array_values(array_unique(array_filter(array_map('intval', $positions), static fn($id) => $id>0)));
        if (!$positions) throw new DomainException('Seleccione al menos un puesto.');
        db()->beginTransaction();
        $check = db()->prepare('SELECT 1 FROM client_pmi_general_positions WHERE client_id=? AND project_id=? AND position_id=?');
        foreach ($positions as $position) { $check->execute([$clientId,$projectId,$position]); if (!$check->fetchColumn()) throw new DomainException('Un puesto no pertenece a este proyecto.'); }
        $insert = db()->prepare('INSERT INTO client_pmi_custom_requirements (client_id,project_id,name) VALUES (?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
        $insert->execute([$clientId,$projectId,$name]); $requirementId = (int) db()->lastInsertId();
        $link = db()->prepare('INSERT INTO client_pmi_custom_requirement_positions (requirement_id,position_id,active) VALUES (?,?,1) ON DUPLICATE KEY UPDATE active=1');
        foreach ($positions as $position) $link->execute([$requirementId,$position]);
        db()->commit();
    } elseif ($action === 'save') {
        $habilitationId=(int) ($_POST['habilitation_id'] ?? 0); $positionId=(int) ($_POST['position_id'] ?? 0); $requirementId=(int) ($_POST['requirement_id'] ?? 0);
        $dates=[];
        foreach (['registration_date','start_date','end_date'] as $field) { $value=trim((string) ($_POST[$field] ?? '')); $date=$value ? DateTimeImmutable::createFromFormat('!Y-m-d',$value) : null; if ($value && (!$date || $date->format('Y-m-d') !== $value)) throw new DomainException('Ingrese fechas válidas.'); $dates[$field]=$value ?: null; }
        if (!$dates['registration_date'] || ($dates['start_date'] && $dates['end_date'] && $dates['end_date']<$dates['start_date'])) throw new DomainException('Revise las fechas ingresadas.');
        $check=db()->prepare("SELECT 1 FROM client_pmi_habilitations h JOIN client_pmi_habilitation_positions hp ON hp.habilitation_id=h.id AND hp.position_id=? JOIN client_pmi_custom_requirements r ON r.id=? AND r.client_id=h.client_id AND r.project_id=h.project_id JOIN client_pmi_custom_requirement_positions rp ON rp.requirement_id=r.id AND rp.position_id=hp.position_id AND rp.active=1 JOIN client_pmi_general_positions gp ON gp.client_id=h.client_id AND gp.project_id=h.project_id AND gp.position_id=hp.position_id WHERE h.id=? AND h.client_id=? AND h.project_id=? AND h.area='personal'");
        $check->execute([$positionId,$requirementId,$habilitationId,$clientId,$projectId]); if (!$check->fetchColumn()) throw new DomainException('El requisito no corresponde a esta habilitación y puesto.');
        $extensions=array_intersect_key(format_attachment_extensions(),array_flip(['pdf','jpg','jpeg','png','webp','doc','docx','xls','xlsx']));
        $mimes=array_values(array_unique(array_merge(...array_values($extensions))));
        $newFile=upload_file($_FILES['file'] ?? [],'clientes_pmi_requisitos_propios',$mimes,$extensions)['path'];
        db()->beginTransaction();
        $current=db()->prepare('SELECT id,file_path FROM client_pmi_custom_requirement_records WHERE habilitation_id=? AND position_id=? AND requirement_id=? FOR UPDATE'); $current->execute([$habilitationId,$positionId,$requirementId]); $record=$current->fetch();
        $oldFile=$record['file_path'] ?? null;
        if ($record) { $save=db()->prepare('UPDATE client_pmi_custom_requirement_records SET registration_date=?,start_date=?,end_date=?,file_path=?,registered_by_user_id=? WHERE id=?'); $save->execute([$dates['registration_date'],$dates['start_date'],$dates['end_date'],$newFile ?: $oldFile,(int)(current_user()['id'] ?? 0) ?: null,$record['id']]); }
        else { $save=db()->prepare('INSERT INTO client_pmi_custom_requirement_records (habilitation_id,position_id,requirement_id,registration_date,start_date,end_date,file_path,registered_by_user_id) VALUES (?,?,?,?,?,?,?,?)'); $save->execute([$habilitationId,$positionId,$requirementId,$dates['registration_date'],$dates['start_date'],$dates['end_date'],$newFile,(int)(current_user()['id'] ?? 0) ?: null]); }
        db()->commit(); if ($newFile && $oldFile) delete_uploaded_file($oldFile);
    } else throw new DomainException('Acción inválida.');
    redirect($target);
} catch (Throwable $error) {
    if (db()->inTransaction()) db()->rollBack(); if ($newFile) delete_uploaded_file($newFile);
    redirect($target . '&error=' . rawurlencode($error instanceof DomainException ? $error->getMessage() : 'No se pudo guardar el requisito.'));
}
