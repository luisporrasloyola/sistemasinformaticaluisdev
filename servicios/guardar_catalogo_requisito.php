<?php
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_login();
if (is_personal_role()) json_response(['ok' => false, 'message' => 'El rol Personal solo puede visualizar sus requisitos.'], 403);

verify_csrf($_POST['csrf_token'] ?? null);
$name = trim((string) ($_POST['name'] ?? ''));
$id = (int) ($_POST['id'] ?? 0);
$positionId = (int) ($_POST['position_id'] ?? 0);

if ($name === '' || mb_strlen($name) > 150) {
    json_response(['ok' => false, 'message' => 'Ingrese un nombre de hasta 150 caracteres.'], 400);
}

if (!current_user_can_manage_scope('requisitos.pmi_individual')) {
    json_response(['ok' => false, 'message' => 'No tiene permisos para agregar requisitos.'], 403);
}

if ($id > 0 && !current_user_can_document('requisitos.pmi_individual', $id, 'manage')) {
    json_response(['ok' => false, 'message' => 'No tiene permisos para editar este requisito.'], 403);
}
$exists = db()->prepare('SELECT id FROM requirements_catalog WHERE LOWER(name) = LOWER(:name) AND id <> :id LIMIT 1');
$exists->execute(['name' => $name, 'id' => $id]);
if ($exists->fetch()) {
    json_response(['ok' => false, 'message' => 'Este requisito ya existe.'], 409);
}

if ($id > 0) {
    $current = db()->prepare('SELECT id FROM requirements_catalog WHERE id = :id AND status = 1');
    $current->execute(['id' => $id]);
    if (!$current->fetch()) json_response(['ok' => false, 'message' => 'El requisito ya no está disponible.'], 404);
    try {
        $update = db()->prepare('UPDATE requirements_catalog SET name = :name WHERE id = :id AND status = 1');
        $update->execute(['name' => $name, 'id' => $id]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') json_response(['ok' => false, 'message' => 'Este requisito ya existe.'], 409);
        json_response(['ok' => false, 'message' => 'No se pudo actualizar el requisito.'], 500);
    }
    json_response(['ok' => true, 'id' => $id, 'text' => $name]);
}

$stmt = db()->prepare('INSERT INTO requirements_catalog (name, status) VALUES (:name, 1) ON DUPLICATE KEY UPDATE status = 1, id = LAST_INSERT_ID(id)');
$stmt->execute(['name' => $name]);
$requirementId = (int) db()->lastInsertId();

if ($positionId > 0) {
    $stmt = db()->prepare('INSERT IGNORE INTO position_requirements (position_id, requirement_id) VALUES (:position_id, :requirement_id)');
    $stmt->execute(['position_id' => $positionId, 'requirement_id' => $requirementId]);
}

json_response(['ok' => true, 'id' => $requirementId, 'text' => $name]);
