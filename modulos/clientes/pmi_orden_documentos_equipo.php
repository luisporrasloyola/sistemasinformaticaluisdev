<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false, 'message'=>'Método no permitido.'], 405);
verify_csrf($_POST['csrf_token'] ?? null);
$clientId = (int) ($_POST['client_id'] ?? 0);
$equipmentId = (int) ($_POST['equipment_id'] ?? 0);
$ids = $_POST['requirement_ids'] ?? null;
if ($clientId < 1 || $equipmentId < 1 || !is_array($ids) || !$ids || count($ids) > 200) json_response(['ok'=>false, 'message'=>'Orden inválido.'], 422);
$ids = array_map('intval', $ids);
if (min($ids) < 1 || count($ids) !== count(array_unique($ids))) json_response(['ok'=>false, 'message'=>'Orden inválido.'], 422);
$pdo = db();
try {
    $projectId = pmi_project_id($clientId, $_POST);
    $pdo->beginTransaction();
    $check = $pdo->prepare('SELECT document_id FROM client_pmi_general_equipment_type_requirements WHERE client_id=? AND project_id=? AND equipment_id=? FOR UPDATE');
    $check->execute([$clientId, $projectId, $equipmentId]);
    $current = array_map('intval', $check->fetchAll(PDO::FETCH_COLUMN));
    $submitted = $ids; sort($current); sort($submitted);
    if ($current !== $submitted) throw new RuntimeException('La lista cambió. Actualice la página.');
    $update = $pdo->prepare('UPDATE client_pmi_general_equipment_type_requirements SET sort_order=? WHERE client_id=? AND project_id=? AND equipment_id=? AND document_id=?');
    foreach ($ids as $order => $id) $update->execute([$order+1,$clientId,$projectId,$equipmentId,$id]);
    $pdo->commit(); json_response(['ok'=>true]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false, 'message'=>$error instanceof RuntimeException ? $error->getMessage() : 'No se pudo guardar el orden.'], 400);
}
