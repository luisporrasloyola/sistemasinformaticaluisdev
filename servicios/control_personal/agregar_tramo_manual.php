<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_manual_segment.php';
require_role('Administrador');
require_module_access('control_personal.dashboard');
verify_csrf($_POST['csrf_token'] ?? null);

$pdo = db();
try {
    $pdo->beginTransaction();
    $actor = current_user();
    $result = attendance_manual_add_segment($pdo, $_POST,
        (int) ($actor['id'] ?? 0) ?: null, (string) ($actor['name'] ?? 'Administrador'));
    $pdo->commit();
    json_response(['ok' => true, 'message' => 'El nuevo tramo fue registrado.', 'segment' => $result]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $controlled = $error instanceof DomainException;
    json_response(['ok' => false, 'message' => $controlled ? $error->getMessage()
        : 'No se pudo registrar el nuevo tramo.'], $controlled ? 409 : 500);
}
