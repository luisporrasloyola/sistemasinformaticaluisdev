<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/pmi_project_scope.php';
require_module_access('clientes.informacion_proyectos');
require_module_access('clientes.pmi');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok'=>false,'message'=>'Método no permitido.'],405);
verify_csrf($_POST['csrf_token'] ?? null);
$clientId=(int)($_POST['client_id'] ?? 0);
$habilitationId=(int)($_POST['habilitation_id'] ?? 0);
$positionId=(int)($_POST['position_id'] ?? 0);
if ($clientId<1 || $habilitationId<1 || $positionId<1) json_response(['ok'=>false,'message'=>'Seleccione una habilitación y puesto válidos.'],422);
$pdo=db();
try {
    $projectId=pmi_project_id($clientId,$_POST);
    $pdo->beginTransaction();
    $check=$pdo->prepare("SELECT id FROM client_pmi_habilitations WHERE id=? AND client_id=? AND project_id=? AND area='personal' AND is_hidden=0 FOR UPDATE");
    $check->execute([$habilitationId,$clientId,$projectId]);
    if (!$check->fetchColumn()) throw new DomainException('La habilitación ya no está disponible.');
    $remove=$pdo->prepare('DELETE FROM client_pmi_habilitation_positions WHERE habilitation_id=? AND position_id=?');
    $remove->execute([$habilitationId,$positionId]);
    if (!$remove->rowCount()) throw new DomainException('El puesto ya no está asociado a esta habilitación.');
    $remaining=$pdo->prepare('SELECT COUNT(*) FROM client_pmi_habilitation_positions WHERE habilitation_id=?');
    $remaining->execute([$habilitationId]);
    if ((int)$remaining->fetchColumn() === 0) $pdo->prepare('UPDATE client_pmi_habilitations SET is_hidden=1 WHERE id=?')->execute([$habilitationId]);
    $pdo->commit(); json_response(['ok'=>true]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'message'=>$error instanceof DomainException ? $error->getMessage() : 'No se pudo quitar el puesto.'],400);
}
