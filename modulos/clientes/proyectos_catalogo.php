<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('clientes.informacion');
header('Content-Type: application/json; charset=utf-8');

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new DomainException('Solicitud inválida.');
    verify_csrf($_POST['csrf_token'] ?? null);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'add') {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 180) throw new DomainException('Ingrese un nombre de proyecto válido.');
        $existing = db()->prepare('SELECT id FROM client_project_catalog WHERE name = ?');
        $existing->execute([$name]);
        if ($existing->fetchColumn()) throw new DomainException('Este proyecto ya existe.');
        if (!current_user_can_module('control_personal.proyectos')) throw new DomainException('No tiene permiso para crear proyectos en Control de personal.');
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO client_project_catalog (name) VALUES (?)')->execute([$name]);
        $catalogId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO attendance_projects (name, status) VALUES (?, 1) ON DUPLICATE KEY UPDATE status=1')->execute([$name]);
        $pdo->commit();
        echo json_encode(['ok' => true, 'id' => $catalogId, 'name' => $name], JSON_UNESCAPED_UNICODE);
    } elseif ($action === 'delete' || $action === 'delete_attendance') {
        $id = max(0, (int) ($_POST['project_id'] ?? 0));
        if (!$id) throw new DomainException('Seleccione un proyecto válido.');
        $pdo = db();
        $pdo->beginTransaction();
        $sourceTable = $action === 'delete_attendance' ? 'attendance_projects' : 'client_project_catalog';
        $source = $pdo->prepare("SELECT name FROM {$sourceTable} WHERE id = ? FOR UPDATE");
        $source->execute([$id]);
        $name = $source->fetchColumn();
        if ($name === false) throw new DomainException('El proyecto no existe.');
        $catalog = $pdo->prepare('SELECT id FROM client_project_catalog WHERE name = ? FOR UPDATE');
        $catalog->execute([$name]);
        $catalogId = (int) ($catalog->fetchColumn() ?: 0);
        $attendance = $pdo->prepare('SELECT id FROM attendance_projects WHERE name = ? AND status = 1 FOR UPDATE');
        $attendance->execute([$name]);
        $attendanceId = (int) ($attendance->fetchColumn() ?: 0);
        if ($attendanceId && !current_user_can_module('control_personal.proyectos')) throw new DomainException('No tiene permiso para eliminar proyectos de Control de personal.');
        if ($catalogId) {
            $used = $pdo->prepare('SELECT 1 FROM client_project_assignments WHERE project_id = ? LIMIT 1');
            $used->execute([$catalogId]);
            if ($used->fetchColumn()) throw new DomainException('Este proyecto está asignado a un cliente. Desasígnelo y guarde antes de eliminarlo.');
            $pdo->prepare('DELETE FROM client_project_catalog WHERE id = ?')->execute([$catalogId]);
        }
        if ($attendanceId) $pdo->prepare('UPDATE attendance_projects SET status = 0 WHERE id = ?')->execute([$attendanceId]);
        if (!$catalogId && !$attendanceId) throw new DomainException('El proyecto ya no está disponible.');
        $pdo->commit();
        echo json_encode(['ok' => true]);
    } else {
        throw new DomainException('Acción inválida.');
    }
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => $error->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (PDOException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'No se pudo modificar el catálogo de proyectos.'], JSON_UNESCAPED_UNICODE);
}
