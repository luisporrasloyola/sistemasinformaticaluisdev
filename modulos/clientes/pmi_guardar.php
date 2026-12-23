<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/upload.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { redirect('modulos/clientes/pmi.php'); }
verify_csrf($_POST['csrf_token'] ?? null);
$clientId = (int) ($_POST['client_id'] ?? 0);
$action = (string) ($_POST['action'] ?? '');
$newFile = null;
$oldFile = null;
$target = 'modulos/clientes/pmi.php?cliente_id=' . $clientId;
try {
    $check = db()->prepare('SELECT 1 FROM clients WHERE id = :id');
    $check->execute(['id' => $clientId]);
    if ($clientId < 1 || !$check->fetchColumn()) { throw new DomainException('Cliente no encontrado.'); }
    $projectId = pmi_project_id($clientId, $_POST);
    $target .= '&proyecto_id=' . $projectId;
    if (($_POST['gestion_proyecto'] ?? '') === '1') {
        require_module_access('clientes.informacion_proyectos');
        $target .= '&gestion_proyecto=1';
    }
    if ($action === 'save_general') {
        $category = (string) ($_POST['category'] ?? '');
        if (!in_array($category, ['personal', 'equipos'], true)) { throw new DomainException('Categoría inválida.'); }
        if ($category === 'equipos') { $target .= '&categoria=equipos'; }
        $ids = $_POST['source_ids'] ?? [];
        if (!is_array($ids)) { throw new DomainException('Selección inválida.'); }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        $sourceTable = $category === 'personal' ? 'positions' : 'maquinaria_tipos_equipo';
        $statusColumn = $category === 'personal' ? 'status' : 'activo';
        db()->beginTransaction();
        if ($category === 'personal') {
            $current = db()->prepare('SELECT position_id FROM client_pmi_general_positions WHERE client_id = ? AND project_id = ? FOR UPDATE');
            $current->execute([$clientId, $projectId]);
            $previousIds = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
            $remove = db()->prepare('DELETE FROM client_pmi_general_positions WHERE client_id = ? AND project_id = ? AND position_id = ?');
            foreach (array_diff($previousIds, $ids) as $removedId) $remove->execute([$clientId, $projectId, $removedId]);
            $insert = db()->prepare('INSERT INTO client_pmi_general_positions (client_id, project_id, position_id) VALUES (:client_id, :project_id, :source_id)');
        } else {
            $current = db()->prepare('SELECT equipment_id FROM client_pmi_general_equipment_types WHERE client_id = ? AND project_id = ? FOR UPDATE');
            $current->execute([$clientId, $projectId]);
            $previousIds = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN));
            // Los tipos históricos ocultos del selector conservan su configuración.
            $remove = db()->prepare('DELETE FROM client_pmi_general_equipment_types WHERE client_id = ? AND project_id = ? AND equipment_id = ? AND EXISTS (SELECT 1 FROM maquinaria_tipos_equipo t WHERE t.id = client_pmi_general_equipment_types.equipment_id AND t.activo = 1)');
            foreach (array_diff($previousIds, $ids) as $removedId) $remove->execute([$clientId, $projectId, $removedId]);
            $insert = db()->prepare('INSERT INTO client_pmi_general_equipment_types (client_id, project_id, equipment_id) VALUES (:client_id, :project_id, :source_id)');
        }
        $exists = db()->prepare("SELECT 1 FROM {$sourceTable} WHERE id = :id AND {$statusColumn} = 1");
        foreach ($ids as $id) {
            // Mantener selecciones históricas aunque el tipo se haya desactivado.
            if (in_array($id, $previousIds, true)) continue;
            $exists->execute(['id' => $id]);
            if (!$exists->fetchColumn()) { throw new DomainException('Hay elementos que ya no están disponibles. Actualice la lista.'); }
            $params = ['client_id' => $clientId, 'project_id' => $projectId, 'source_id' => $id];
            $insert->execute($params);
            if ($category === 'equipos') {
                // Un equipo recién seleccionado hereda la configuración general anterior.
                $copyLegacy = db()->prepare("INSERT INTO client_pmi_general_equipment_type_requirements (client_id,project_id,equipment_id,document_id,sort_order) SELECT gi.client_id,gi.project_id,?,gi.source_id,0 FROM client_pmi_general_items gi JOIN maquinaria_documentos_catalogo dc ON dc.id=gi.source_id WHERE gi.client_id=? AND gi.project_id=? AND gi.category='equipos'");
                $copyLegacy->execute([$id, $clientId, $projectId]);
            }
        }
        db()->commit();
    } elseif ($action === 'save_equipment_requirements') {
        $equipmentId = (int) ($_POST['equipment_id'] ?? 0);
        $target .= '&categoria=equipos&equipo_id=' . $equipmentId;
        $ids = $_POST['source_ids'] ?? [];
        if ($equipmentId < 1 || !is_array($ids)) throw new DomainException('Seleccione un equipo y documentos válidos.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        db()->beginTransaction();
        $checkEquipment = db()->prepare('SELECT 1 FROM client_pmi_general_equipment_types WHERE client_id=? AND project_id=? AND equipment_id=? FOR UPDATE');
        $checkEquipment->execute([$clientId, $projectId, $equipmentId]);
        if (!$checkEquipment->fetchColumn()) throw new DomainException('El equipo no está seleccionado para este proyecto.');
        $checkDocument = db()->prepare('SELECT 1 FROM maquinaria_documentos_catalogo WHERE id=? AND estado=1');
        foreach ($ids as $id) { $checkDocument->execute([$id]); if (!$checkDocument->fetchColumn()) throw new DomainException('Hay documentos que ya no están disponibles.'); }
        $old = db()->prepare('SELECT document_id FROM client_pmi_general_equipment_type_requirements WHERE client_id=? AND project_id=? AND equipment_id=? ORDER BY sort_order,document_id');
        $old->execute([$clientId, $projectId, $equipmentId]);
        $ordered = array_values(array_intersect(array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN)), $ids));
        foreach ($ids as $id) if (!in_array($id, $ordered, true)) $ordered[] = $id;
        db()->prepare('DELETE FROM client_pmi_general_equipment_type_requirements WHERE client_id=? AND project_id=? AND equipment_id=?')->execute([$clientId, $projectId, $equipmentId]);
        $insert = db()->prepare('INSERT INTO client_pmi_general_equipment_type_requirements (client_id,project_id,equipment_id,document_id,sort_order) VALUES (?,?,?,?,?)');
        foreach ($ordered as $order => $id) $insert->execute([$clientId, $projectId, $equipmentId, $id, $order + 1]);
        db()->commit();
    } elseif ($action === 'save_position_requirements') {
        $positionId = (int) ($_POST['position_id'] ?? 0);
        if ($positionId > 0) $target .= '&puesto_id=' . $positionId;
        $ids = $_POST['source_ids'] ?? [];
        if ($positionId < 1 || !is_array($ids)) { throw new DomainException('Seleccione un puesto y requisitos válidos.'); }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        db()->beginTransaction();
        $position = db()->prepare('SELECT 1 FROM client_pmi_general_positions WHERE client_id = ? AND project_id = ? AND position_id = ? FOR UPDATE');
        $position->execute([$clientId, $projectId, $positionId]);
        if (!$position->fetchColumn()) { throw new DomainException('El puesto no pertenece a este cliente.'); }
        $exists = db()->prepare('SELECT 1 FROM requirements_catalog WHERE id = ? AND status = 1');
        foreach ($ids as $id) {
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) { throw new DomainException('Hay requisitos que ya no están disponibles.'); }
        }
        $currentOrder = db()->prepare('SELECT pr.requirement_id FROM client_pmi_general_position_requirements pr JOIN requirements_catalog rc ON rc.id = pr.requirement_id WHERE pr.client_id = ? AND pr.project_id = ? AND pr.position_id = ? ORDER BY CASE WHEN pr.sort_order = 0 THEN 2147483647 ELSE pr.sort_order END, rc.name, pr.requirement_id FOR UPDATE');
        $currentOrder->execute([$clientId, $projectId, $positionId]);
        $previousIds = array_map('intval', $currentOrder->fetchAll(PDO::FETCH_COLUMN));
        $orderedIds = array_values(array_intersect($previousIds, $ids));
        foreach ($ids as $id) if (!in_array($id, $orderedIds, true)) $orderedIds[] = $id;
        db()->prepare('DELETE FROM client_pmi_general_position_requirements WHERE client_id = ? AND project_id = ? AND position_id = ?')->execute([$clientId, $projectId, $positionId]);
        $insert = db()->prepare('INSERT INTO client_pmi_general_position_requirements (client_id, project_id, position_id, requirement_id, sort_order) VALUES (?, ?, ?, ?, ?)');
        foreach ($orderedIds as $order => $id) $insert->execute([$clientId, $projectId, $positionId, $id, $order + 1]);
        if (isset($_POST['custom_selection_present'])) {
            $customIds = $_POST['custom_ids'] ?? [];
            if (!is_array($customIds) || count($customIds) > 200) throw new DomainException('Selección de requisitos propios inválida.');
            $customIds = array_values(array_unique(array_filter(array_map('intval', $customIds), static fn(int $id): bool => $id > 0)));
            $checkCustom = db()->prepare('SELECT 1 FROM client_pmi_custom_requirements WHERE id=? AND client_id=? AND project_id=?');
            foreach ($customIds as $customId) { $checkCustom->execute([$customId,$clientId,$projectId]); if (!$checkCustom->fetchColumn()) throw new DomainException('Un requisito propio no pertenece a este proyecto.'); }
            db()->prepare('UPDATE client_pmi_custom_requirement_positions rp JOIN client_pmi_custom_requirements r ON r.id=rp.requirement_id SET rp.active=0 WHERE r.client_id=? AND r.project_id=? AND rp.position_id=?')->execute([$clientId,$projectId,$positionId]);
            $activate = db()->prepare('INSERT INTO client_pmi_custom_requirement_positions (requirement_id,position_id,active) VALUES (?,?,1) ON DUPLICATE KEY UPDATE active=1');
            foreach ($customIds as $customId) $activate->execute([$customId,$positionId]);
        }
        db()->commit();
    } elseif ($action === 'save_base') {
        $id = max(0, (int) ($_POST['document_id'] ?? 0));
        $catalogId = (int) ($_POST['catalog_id'] ?? 0);
        $catalogStmt = db()->prepare('SELECT name FROM client_pmi_base_catalog WHERE id = :id AND client_id = :client_id');
        $catalogStmt->execute(['id' => $catalogId, 'client_id' => $clientId]);
        $name = (string) $catalogStmt->fetchColumn();
        $observation = trim((string) ($_POST['observation'] ?? ''));
        $registration = trim((string) ($_POST['registration_date'] ?? ''));
        $start = trim((string) ($_POST['start_date'] ?? ''));
        $end = trim((string) ($_POST['end_date'] ?? ''));
        if ($name === '') { throw new DomainException('Seleccione un documento del catálogo de este cliente.'); }
        if (mb_strlen($observation) > 3000) { throw new DomainException('La observación es demasiado extensa.'); }
        if ($registration === '') { throw new DomainException('Ingrese la fecha de registro.'); }
        foreach ([$registration, $start, $end] as $date) {
            if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || DateTime::createFromFormat('!Y-m-d', $date)?->format('Y-m-d') !== $date)) { throw new DomainException('Ingrese fechas válidas.'); }
        }
        if ($start && $end && $end < $start) { throw new DomainException('La fecha de fin debe ser posterior al inicio.'); }
        if ($id) {
            $current = db()->prepare('SELECT file_path FROM client_pmi_base_documents WHERE id = :id AND client_id = :client_id AND project_id = :project_id');
            $current->execute(['id' => $id, 'client_id' => $clientId, 'project_id' => $projectId]);
            $row = $current->fetch();
            if (!$row) { throw new DomainException('Documento no encontrado.'); }
            $oldFile = $row['file_path'];
        }
        $allowedExtensions = array_intersect_key(format_attachment_extensions(), array_flip(['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx']));
        $allowedMimes = array_values(array_unique(array_merge(...array_values($allowedExtensions))));
        $newFile = upload_file($_FILES['file'] ?? [], 'clientes_pmi', $allowedMimes, $allowedExtensions)['path'];
        db()->beginTransaction();
        // Un nombre compartido se incorpora al catálogo del proyecto al usarlo.
        db()->prepare('INSERT INTO client_pmi_base_catalog (client_id, project_id, name) VALUES (:client_id, :project_id, :name)
            ON DUPLICATE KEY UPDATE id = id')->execute(['client_id' => $clientId, 'project_id' => $projectId, 'name' => $name]);
        if ($id) {
            db()->prepare('UPDATE client_pmi_base_documents SET name = :name, registration_date = :registration_date, start_date = :start_date, end_date = :end_date, file_path = :file_path WHERE id = :id AND client_id = :client_id AND project_id = :project_id')
                ->execute(['name' => $name, 'registration_date' => $registration, 'start_date' => $start ?: null, 'end_date' => $end ?: null, 'file_path' => $newFile ?: $oldFile, 'id' => $id, 'client_id' => $clientId, 'project_id' => $projectId]);
        } else {
            db()->prepare('INSERT INTO client_pmi_base_documents (client_id, project_id, name, registration_date, start_date, end_date, file_path, registered_by_user_id) VALUES (:client_id, :project_id, :name, :registration_date, :start_date, :end_date, :file_path, :user_id)')
                ->execute(['client_id' => $clientId, 'project_id' => $projectId, 'name' => $name, 'registration_date' => $registration, 'start_date' => $start ?: null, 'end_date' => $end ?: null, 'file_path' => $newFile, 'user_id' => (int) ($_SESSION['user']['id'] ?? 0) ?: null]);
            $id = (int) db()->lastInsertId();
        }
        if ($observation !== '') {
            db()->prepare('INSERT INTO client_pmi_base_observations (document_id, note, created_by_user_id) VALUES (:document_id, :note, :user_id)')
                ->execute(['document_id' => $id, 'note' => $observation, 'user_id' => (int) ($_SESSION['user']['id'] ?? 0) ?: null]);
        }
        db()->commit();
        if ($newFile && $oldFile) { delete_uploaded_file($oldFile); }
    } elseif ($action === 'delete_base') {
        $id = (int) ($_POST['document_id'] ?? 0);
        db()->beginTransaction();
        $current = db()->prepare('SELECT file_path FROM client_pmi_base_documents WHERE id = :id AND client_id = :client_id AND project_id = :project_id FOR UPDATE');
        $current->execute(['id' => $id, 'client_id' => $clientId, 'project_id' => $projectId]);
        $row = $current->fetch();
        if (!$row) { throw new DomainException('Documento no encontrado.'); }
        $oldFile = $row['file_path'];
        db()->prepare('DELETE FROM client_pmi_base_documents WHERE id = :id AND client_id = :client_id AND project_id = :project_id')->execute(['id' => $id, 'client_id' => $clientId, 'project_id' => $projectId]);
        db()->commit();
        if ($oldFile) { delete_uploaded_file($oldFile); }
    } elseif ($action === 'create_folder') {
        $name = trim((string) ($_POST['folder_name'] ?? ''));
        $ids = $_POST['document_ids'] ?? [];
        if ($name === '' || mb_strlen($name) > 120 || !is_array($ids) || !$ids) { throw new DomainException('Ingrese el nombre de la carpeta y seleccione al menos un requisito.'); }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        db()->beginTransaction();
        db()->prepare('INSERT INTO client_pmi_base_folders (client_id, project_id, name) VALUES (:client_id, :project_id, :name)')->execute(['client_id' => $clientId, 'project_id' => $projectId, 'name' => $name]);
        $folderId = (int) db()->lastInsertId();
        $checkDoc = db()->prepare('SELECT 1 FROM client_pmi_base_documents d LEFT JOIN client_pmi_base_folder_items fi ON fi.document_id = d.id WHERE d.id = :id AND d.client_id = :client_id AND d.project_id = :project_id AND fi.document_id IS NULL');
        $insertItem = db()->prepare('INSERT INTO client_pmi_base_folder_items (document_id, folder_id) VALUES (:document_id, :folder_id)');
        foreach ($ids as $docId) {
            $checkDoc->execute(['id' => $docId, 'client_id' => $clientId, 'project_id' => $projectId]);
            if (!$checkDoc->fetchColumn()) { throw new DomainException('Un requisito ya pertenece a otra carpeta o no existe.'); }
            $insertItem->execute(['document_id' => $docId, 'folder_id' => $folderId]);
        }
        db()->commit();
    } elseif ($action === 'update_folder') {
        $folderId = (int) ($_POST['folder_id'] ?? 0);
        $name = trim((string) ($_POST['folder_name'] ?? ''));
        $ids = $_POST['document_ids'] ?? [];
        if ($folderId < 1 || $name === '' || mb_strlen($name) > 120 || !is_array($ids) || !$ids) { throw new DomainException('Ingrese el nombre de la carpeta y seleccione al menos un documento.'); }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if (!$ids) { throw new DomainException('Seleccione al menos un documento.'); }
        db()->beginTransaction();
        $folderCheck = db()->prepare('SELECT 1 FROM client_pmi_base_folders WHERE id = :id AND client_id = :client_id AND project_id = :project_id FOR UPDATE');
        $folderCheck->execute(['id' => $folderId, 'client_id' => $clientId, 'project_id' => $projectId]);
        if (!$folderCheck->fetchColumn()) { throw new DomainException('Carpeta no encontrada.'); }
        $checkDoc = db()->prepare('SELECT fi.folder_id FROM client_pmi_base_documents d LEFT JOIN client_pmi_base_folder_items fi ON fi.document_id = d.id WHERE d.id = :id AND d.client_id = :client_id AND d.project_id = :project_id');
        foreach ($ids as $docId) {
            $checkDoc->execute(['id' => $docId, 'client_id' => $clientId, 'project_id' => $projectId]);
            $row = $checkDoc->fetch();
            if (!$row || ($row['folder_id'] !== null && (int) $row['folder_id'] !== $folderId)) { throw new DomainException('Un documento pertenece a otra carpeta o no existe.'); }
        }
        db()->prepare('UPDATE client_pmi_base_folders SET name = :name WHERE id = :id AND client_id = :client_id AND project_id = :project_id')->execute(['name' => $name, 'id' => $folderId, 'client_id' => $clientId, 'project_id' => $projectId]);
        db()->prepare('DELETE fi FROM client_pmi_base_folder_items fi JOIN client_pmi_base_folders f ON f.id = fi.folder_id WHERE f.id = :folder_id AND f.client_id = :client_id AND f.project_id = :project_id')->execute(['folder_id' => $folderId, 'client_id' => $clientId, 'project_id' => $projectId]);
        $insertItem = db()->prepare('INSERT INTO client_pmi_base_folder_items (document_id, folder_id) VALUES (:document_id, :folder_id)');
        foreach ($ids as $docId) { $insertItem->execute(['document_id' => $docId, 'folder_id' => $folderId]); }
        db()->commit();
    } elseif ($action === 'delete_folder') {
        $folderId = (int) ($_POST['folder_id'] ?? 0);
        $delete = db()->prepare('DELETE FROM client_pmi_base_folders WHERE id = :id AND client_id = :client_id AND project_id = :project_id');
        $delete->execute(['id' => $folderId, 'client_id' => $clientId, 'project_id' => $projectId]);
        if (!$delete->rowCount()) { throw new DomainException('Carpeta no encontrada.'); }
    } else {
        throw new DomainException('Acción inválida.');
    }
    redirect($target);
} catch (Throwable $error) {
    if (db()->inTransaction()) { db()->rollBack(); }
    if ($newFile) { delete_uploaded_file($newFile); }
    $message = $error instanceof DomainException ? $error->getMessage() : 'No se pudo guardar. Revise que el esquema PMI Clientes esté instalado.';
    redirect($target . '&error=' . urlencode($message));
}
