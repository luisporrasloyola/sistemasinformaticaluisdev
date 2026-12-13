<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/upload.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { redirect('modulos/clientes/pmi.php'); }
verify_csrf($_POST['csrf_token'] ?? null);
$clientId = max(0, (int) ($_POST['client_id'] ?? 0));
$target = 'modulos/clientes/pmi.php?cliente_id=' . $clientId . '&tab=personal';
$target .= '&habilitacion_area=' . (($_POST['habilitacion_area'] ?? 'personal') === 'equipo' ? 'equipo' : 'personal');
try {
    $check = db()->prepare('SELECT 1 FROM clients WHERE id = ?');
    $check->execute([$clientId]);
    if (!$check->fetchColumn()) { throw new DomainException('Cliente no encontrado.'); }
    $projectId = pmi_project_id($clientId, $_POST);
    $target .= '&proyecto_id=' . $projectId;
    $id = max(0, (int) ($_POST['id'] ?? 0));
    if (($_POST['action'] ?? '') === 'duplicate') {
        require __DIR__ . '/pmi_habilitaciones_duplicar.php';
    } elseif (($_POST['action'] ?? '') === 'delete_group') {
        db()->beginTransaction();
        $lead = db()->prepare("SELECT group_title FROM client_pmi_habilitations WHERE id = ? AND client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' FOR UPDATE");
        $lead->execute([$id, $clientId, $projectId]);
        $title = $lead->fetchColumn();
        if ($title === false || trim((string) $title) === '') { throw new DomainException('Habilitación grupal no encontrada.'); }
        $scope = [$clientId, $projectId, $title];
        $files = db()->prepare("SELECT pass_file_path FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ? AND pass_file_path IS NOT NULL FOR UPDATE");
        $files->execute($scope);
        $passFiles = array_unique($files->fetchAll(PDO::FETCH_COLUMN));
        $delete = db()->prepare("DELETE FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ?");
        $delete->execute($scope);
        db()->commit();
        $stillUsed = db()->prepare('SELECT 1 FROM client_pmi_habilitations WHERE pass_file_path = ? LIMIT 1');
        foreach ($passFiles as $passFile) {
            if (!$passFile) continue;
            $stillUsed->execute([$passFile]);
            if (!$stillUsed->fetchColumn()) delete_uploaded_file((string) $passFile);
        }
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $fileStmt = db()->prepare('SELECT pass_file_path FROM client_pmi_habilitations WHERE id = ? AND client_id = ? AND project_id = ?');
        $fileStmt->execute([$id, $clientId, $projectId]);
        $passFile = $fileStmt->fetchColumn();
        $stmt = db()->prepare('DELETE FROM client_pmi_habilitations WHERE id = ? AND client_id = ? AND project_id = ?');
        $stmt->execute([$id, $clientId, $projectId]);
        if ($stmt->rowCount() && $passFile) {
            $stillUsed = db()->prepare('SELECT 1 FROM client_pmi_habilitations WHERE pass_file_path = ? LIMIT 1');
            $stillUsed->execute([$passFile]);
            if (!$stillUsed->fetchColumn()) delete_uploaded_file((string) $passFile);
        }
    } elseif (($_POST['action'] ?? '') === 'save') {
        $area = (string) ($_POST['area'] ?? '');
        $subjectId = (int) ($_POST['subject_id'] ?? 0);
        $isGroup = $area === 'personal' && ($_POST['habilitation_type'] ?? '') === 'grupal';
        if (!in_array($area, ['personal', 'equipo'], true) || (!$isGroup && $subjectId < 1)) { throw new DomainException('Seleccione personal o equipo.'); }
        $habilitationType = $area === 'personal' ? (string) ($_POST['habilitation_type'] ?? '') : 'individual';
        $groupTitle = $isGroup ? trim((string) ($_POST['group_title'] ?? '')) : null;
        if ($isGroup && ($groupTitle === '' || mb_strlen($groupTitle) > 150)) { throw new DomainException('Ingrese un título de hasta 150 caracteres para la habilitación grupal.'); }
        $hasPass = $area === 'personal' ? (string) ($_POST['has_pass'] ?? '') : null;
        $hasValidity = $area === 'personal' ? (string) ($_POST['has_validity'] ?? '') : null;
        if ($area === 'personal' && (!in_array($habilitationType, ['individual', 'grupal'], true) || !in_array($hasPass, ['0', '1'], true) || !in_array($hasValidity, ['0', '1'], true))) { throw new DomainException('Seleccione el tipo de habilitación y las opciones de pase y vigencia.'); }
        if (!$isGroup) {
            $table = $area === 'personal' ? 'workers' : 'maquinarias';
            $stmt = db()->prepare("SELECT 1 FROM {$table} WHERE id = ?");
            $stmt->execute([$subjectId]);
            if (!$stmt->fetchColumn()) { throw new DomainException('El nombre seleccionado ya no está disponible.'); }
        }
        $memberPositions = [];
        if ($isGroup) {
            $submitted = $_POST['member_ids'] ?? [];
            if (!is_array($submitted) || count($submitted) > 500) { throw new DomainException('Seleccione integrantes válidos.'); }
            $memberIds = array_values(array_unique(array_filter(array_map('intval', $submitted), static fn(int $value): bool => $value > 0)));
            if (!$memberIds) { throw new DomainException('Seleccione al menos un integrante.'); }
            $submittedPositions = $_POST['member_positions'] ?? [];
            if (!is_array($submittedPositions) || count($submittedPositions) > 500) { throw new DomainException('Seleccione puestos válidos para los integrantes.'); }
            $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
            $memberStmt = db()->prepare("SELECT w.id AS worker_id, gp.position_id FROM workers w JOIN worker_positions wp ON wp.worker_id = w.id JOIN client_pmi_general_positions gp ON gp.position_id = wp.position_id AND gp.client_id = ? AND gp.project_id = ? WHERE w.id IN ($placeholders)");
            $memberStmt->execute(array_merge([$clientId, $projectId], $memberIds));
            $allowedPositions = [];
            foreach ($memberStmt as $row) { $allowedPositions[(int) $row['worker_id']][(int) $row['position_id']] = true; }
            foreach ($memberIds as $memberId) {
                $chosen = $submittedPositions[$memberId] ?? [];
                if (!is_array($chosen) || !$chosen || count($chosen) > 200) { throw new DomainException('Seleccione al menos un puesto por integrante.'); }
                $positionIdsForMember = array_values(array_unique(array_filter(array_map('intval', $chosen), static fn(int $value): bool => $value > 0)));
                if (!$positionIdsForMember || count(array_diff_key(array_fill_keys($positionIdsForMember, true), $allowedPositions[$memberId] ?? []))) { throw new DomainException('Un puesto seleccionado no corresponde al trabajador o al cliente.'); }
                $memberPositions[$memberId] = $positionIdsForMember;
            }
            if ($id) { $subjectId = $memberIds[0]; }
        }
        $positionIds = [];
        if ($area === 'personal' && !$isGroup) {
            $submitted = $_POST['position_ids'] ?? [];
            if (!is_array($submitted) || count($submitted) > 200) { throw new DomainException('Seleccione puestos válidos.'); }
            $positionIds = array_values(array_unique(array_filter(array_map('intval', $submitted), static fn(int $value): bool => $value > 0)));
            if (!$positionIds) { throw new DomainException('Seleccione al menos un puesto.'); }
            $placeholders = implode(',', array_fill(0, count($positionIds), '?'));
            $validPositions = db()->prepare("SELECT COUNT(*) FROM worker_positions wp JOIN client_pmi_general_positions gp ON gp.position_id = wp.position_id AND gp.client_id = ? AND gp.project_id = ? WHERE wp.worker_id = ? AND wp.position_id IN ($placeholders)");
            $validPositions->execute(array_merge([$clientId, $projectId, $subjectId], $positionIds));
            if ((int) $validPositions->fetchColumn() !== count($positionIds)) { throw new DomainException('Seleccione solo puestos del trabajador habilitados para este cliente.'); }
        }
        $dates = ['registration_date' => null, 'start_date' => null, 'end_date' => null];
        if ($area === 'equipo' || $hasValidity === '1') {
            foreach (array_keys($dates) as $field) {
                $value = (string) ($_POST[$field] ?? '');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || DateTime::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') !== $value) { throw new DomainException('Ingrese fechas válidas.'); }
                $dates[$field] = $value;
            }
            if ($dates['end_date'] < $dates['start_date']) { throw new DomainException('La fecha de fin debe ser posterior al inicio.'); }
        }
        db()->beginTransaction();
        if ($area === 'equipo' && !$id) {
            $existingEquipment = db()->prepare("SELECT id FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'equipo' AND subject_id = ? AND id <> ? LIMIT 1 FOR UPDATE");
            $existingEquipment->execute([$clientId, $projectId, $subjectId, $id]);
            if ($existingEquipment->fetchColumn()) throw new DomainException('Ya existe una habilitación para este equipo.');
        }
        if ($isGroup && !$id) {
            $titleCheck = db()->prepare("SELECT 1 FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ? LIMIT 1");
            $titleCheck->execute([$clientId, $projectId, $groupTitle]);
            if ($titleCheck->fetchColumn()) throw new DomainException('Ya existe una habilitación grupal con ese título. Use un título distinto para la renovación.');
            $insert = db()->prepare('INSERT INTO client_pmi_habilitations (client_id, project_id, area, subject_id, habilitation_type, group_title, has_pass, has_validity, registration_date, start_date, end_date, registered_by_user_id) VALUES (:client_id, :project_id, :area, :subject_id, :habilitation_type, :group_title, :has_pass, :has_validity, :registration_date, :start_date, :end_date, :user_id)');
            $insertPosition = db()->prepare('INSERT INTO client_pmi_habilitation_positions (habilitation_id, position_id) VALUES (?, ?)');
            $created = 0;
            foreach ($memberIds as $memberId) {
                $insert->execute($dates + ['client_id' => $clientId, 'project_id' => $projectId, 'area' => 'personal', 'subject_id' => $memberId, 'habilitation_type' => 'grupal', 'group_title' => $groupTitle, 'has_pass' => (int) $hasPass, 'has_validity' => (int) $hasValidity, 'user_id' => (int) ($_SESSION['user']['id'] ?? 0) ?: null]);
                $habilitationId = (int) db()->lastInsertId();
                foreach ($memberPositions[$memberId] as $positionId) { $insertPosition->execute([$habilitationId, $positionId]); }
                ++$created;
            }
            if (!$created) { throw new DomainException('Todos los integrantes seleccionados ya tienen una habilitación para este cliente.'); }
            db()->commit();
            redirect($target);
        }
        if ($isGroup && $id) {
            $lead = db()->prepare("SELECT group_title FROM client_pmi_habilitations WHERE id = ? AND client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' FOR UPDATE");
            $lead->execute([$id, $clientId, $projectId]);
            $oldTitle = $lead->fetchColumn();
            if ($oldTitle === false || trim((string) $oldTitle) === '') { throw new DomainException('Habilitación grupal no encontrada.'); }
            $group = db()->prepare("SELECT id, subject_id, pass_file_path FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ? FOR UPDATE");
            $group->execute([$clientId, $projectId, $oldTitle]);
            $oldMembers = [];
            $sharedPass = null;
            foreach ($group as $member) {
                $oldMembers[(int) $member['subject_id']] = (int) $member['id'];
                if ($member['pass_file_path']) $sharedPass = $member['pass_file_path'];
            }
            $renameConflict = db()->prepare("SELECT 1 FROM client_pmi_habilitations WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ? AND group_title <> ? LIMIT 1");
            $renameConflict->execute([$clientId, $projectId, $groupTitle, $oldTitle]);
            if ($renameConflict->fetchColumn()) { throw new DomainException('Ya existe otra habilitación grupal con ese título.'); }
            $updateGroup = db()->prepare("UPDATE client_pmi_habilitations SET group_title = :group_title, has_pass = :has_pass, has_validity = :has_validity, registration_date = :registration_date, start_date = :start_date, end_date = :end_date WHERE id = :id");
            $insertGroup = db()->prepare('INSERT INTO client_pmi_habilitations (client_id, project_id, area, subject_id, habilitation_type, group_title, has_pass, has_validity, registration_date, start_date, end_date, pass_file_path, registered_by_user_id) VALUES (:client_id, :project_id, :area, :subject_id, :habilitation_type, :group_title, :has_pass, :has_validity, :registration_date, :start_date, :end_date, :pass_file_path, :user_id)');
            $deletePositions = db()->prepare('DELETE FROM client_pmi_habilitation_positions WHERE habilitation_id = ?');
            $insertPosition = db()->prepare('INSERT INTO client_pmi_habilitation_positions (habilitation_id, position_id) VALUES (?, ?)');
            foreach ($memberIds as $memberId) {
                if (isset($oldMembers[$memberId])) {
                    $memberHabilitationId = $oldMembers[$memberId];
                    $updateGroup->execute($dates + ['group_title' => $groupTitle, 'has_pass' => (int) $hasPass, 'has_validity' => (int) $hasValidity, 'id' => $memberHabilitationId]);
                    $deletePositions->execute([$memberHabilitationId]);
                } else {
                    $insertGroup->execute($dates + ['client_id' => $clientId, 'project_id' => $projectId, 'area' => 'personal', 'subject_id' => $memberId, 'habilitation_type' => 'grupal', 'group_title' => $groupTitle, 'has_pass' => (int) $hasPass, 'has_validity' => (int) $hasValidity, 'pass_file_path' => $sharedPass, 'user_id' => (int) ($_SESSION['user']['id'] ?? 0) ?: null]);
                    $memberHabilitationId = (int) db()->lastInsertId();
                }
                foreach ($memberPositions[$memberId] as $positionId) $insertPosition->execute([$memberHabilitationId, $positionId]);
            }
            $remove = db()->prepare('DELETE FROM client_pmi_habilitations WHERE id = ?');
            foreach ($oldMembers as $memberId => $memberHabilitationId) {
                if (!in_array($memberId, $memberIds, true)) $remove->execute([$memberHabilitationId]);
            }
            db()->commit();
            redirect($target);
        }
        if ($id) {
            $existing = db()->prepare('SELECT habilitation_type, group_title FROM client_pmi_habilitations WHERE id = ? AND client_id = ? AND project_id = ? FOR UPDATE');
            $existing->execute([$id, $clientId, $projectId]);
            $previous = $existing->fetch();
            if (!$previous) { throw new DomainException('Habilitación no encontrada.'); }
            if ($isGroup && $previous['habilitation_type'] === 'grupal' && trim((string) $previous['group_title']) !== '' && $previous['group_title'] !== $groupTitle) {
                $renameGroup = db()->prepare("UPDATE client_pmi_habilitations SET group_title = ? WHERE client_id = ? AND project_id = ? AND area = 'personal' AND habilitation_type = 'grupal' AND is_hidden = 0 AND group_title = ?");
                $renameGroup->execute([$groupTitle, $clientId, $projectId, $previous['group_title']]);
            }
            $stmt = db()->prepare('UPDATE client_pmi_habilitations SET area = :area, subject_id = :subject_id, habilitation_type = :habilitation_type, group_title = :group_title, has_pass = :has_pass, has_validity = :has_validity, registration_date = :registration_date, start_date = :start_date, end_date = :end_date WHERE id = :id AND client_id = :client_id AND project_id = :project_id');
            $stmt->execute($dates + ['area' => $area, 'subject_id' => $subjectId, 'habilitation_type' => $habilitationType, 'group_title' => $groupTitle, 'has_pass' => $hasPass === null ? null : (int) $hasPass, 'has_validity' => $hasValidity === null ? null : (int) $hasValidity, 'id' => $id, 'client_id' => $clientId, 'project_id' => $projectId]);
        } else {
            $stmt = db()->prepare('INSERT INTO client_pmi_habilitations (client_id, project_id, area, subject_id, habilitation_type, group_title, has_pass, has_validity, registration_date, start_date, end_date, registered_by_user_id) VALUES (:client_id, :project_id, :area, :subject_id, :habilitation_type, :group_title, :has_pass, :has_validity, :registration_date, :start_date, :end_date, :user_id)');
            $stmt->execute($dates + ['client_id' => $clientId, 'project_id' => $projectId, 'area' => $area, 'subject_id' => $subjectId, 'habilitation_type' => $habilitationType, 'group_title' => $groupTitle, 'has_pass' => $hasPass === null ? null : (int) $hasPass, 'has_validity' => $hasValidity === null ? null : (int) $hasValidity, 'user_id' => (int) ($_SESSION['user']['id'] ?? 0) ?: null]);
            $id = (int) db()->lastInsertId();
        }
        db()->prepare('DELETE FROM client_pmi_habilitation_positions WHERE habilitation_id = ?')->execute([$id]);
        if ($area === 'personal') {
            if ($isGroup) { $positionIds = array_values($memberPositions[$subjectId]); }
            $insertPosition = db()->prepare('INSERT INTO client_pmi_habilitation_positions (habilitation_id, position_id) VALUES (?, ?)');
            foreach ($positionIds as $positionId) { $insertPosition->execute([$id, $positionId]); }
        }
        db()->commit();
    } else { throw new DomainException('Acción inválida.'); }
} catch (DomainException $e) {
    if (db()->inTransaction()) { db()->rollBack(); }
    $target .= '&error=' . rawurlencode($e->getMessage());
} catch (PDOException $e) {
    if (db()->inTransaction()) { db()->rollBack(); }
    $target .= '&error=' . rawurlencode($e->getCode() === '23000' ? 'Ya existe una habilitación para ese nombre.' : 'No se pudo guardar la habilitación.');
}
redirect($target);
