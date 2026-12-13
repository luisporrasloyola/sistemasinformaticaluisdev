<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.pmi');
require_module_access('clientes.informacion_proyectos');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false,'message'=>'Método no permitido.'],405);
verify_csrf($_POST['csrf_token'] ?? null);
$clientId=(int)($_POST['client_id'] ?? 0);
$positionId=(int)($_POST['position_id'] ?? 0);
$ids=$_POST['requirement_ids'] ?? null;
if ($clientId<1 || $positionId<1 || !is_array($ids) || !$ids || count($ids)>200) json_response(['ok'=>false,'message'=>'Orden inválido.'],422);
$ids=array_map('intval',$ids);
if (min($ids)<1 || count($ids)!==count(array_unique($ids))) json_response(['ok'=>false,'message'=>'Orden inválido.'],422);
$pdo=db();
try {
    $projectId=pmi_project_id($clientId,$_POST);
    $pdo->beginTransaction();
    $position=$pdo->prepare('SELECT 1 FROM client_pmi_general_positions WHERE client_id=? AND project_id=? AND position_id=? FOR UPDATE');
    $position->execute([$clientId,$projectId,$positionId]);
    if (!$position->fetchColumn()) throw new RuntimeException('El puesto ya no está disponible.');
    $query=$pdo->prepare('SELECT r.id FROM client_pmi_custom_requirement_positions rp JOIN client_pmi_custom_requirements r ON r.id=rp.requirement_id WHERE r.client_id=? AND r.project_id=? AND rp.position_id=? AND rp.active=1 FOR UPDATE');
    $query->execute([$clientId,$projectId,$positionId]); $current=array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN));
    $submitted=$ids; sort($current); sort($submitted);
    if ($current !== $submitted) throw new RuntimeException('La lista cambió. Actualice la página.');
    $update=$pdo->prepare('UPDATE client_pmi_custom_requirement_positions rp JOIN client_pmi_custom_requirements r ON r.id=rp.requirement_id SET rp.sort_order=? WHERE r.client_id=? AND r.project_id=? AND rp.position_id=? AND rp.requirement_id=?');
    foreach ($ids as $order=>$id) $update->execute([$order+1,$clientId,$projectId,$positionId,$id]);
    $pdo->commit(); json_response(['ok'=>true]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'message'=>$error instanceof RuntimeException ? $error->getMessage() : 'No se pudo guardar el orden.'],400);
}
