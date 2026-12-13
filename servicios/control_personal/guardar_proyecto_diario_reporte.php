<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';
require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok' => false, 'message' => 'Solo un administrador puede cambiar el proyecto.'], 403);
verify_csrf($_POST['csrf_token'] ?? null);
$workerId = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$projectId = filter_var($_POST['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$date = (string) ($_POST['work_date'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$workerId || !$projectId || !$parsed || $parsed->format('Y-m-d') !== $date) {
    json_response(['ok' => false, 'message' => 'Los datos seleccionados no son válidos.'], 422);
}
try {
    $pdo = db();
    $pdo->beginTransaction();
    attendance_report_assert_range_editable((int) $workerId, $date, $date, $pdo, true);
    $report = attendance_report_build($date, $date, (int) $workerId);
    if (!$report['worker'] || empty($report['individual_rows'])) throw new DomainException('No se encontró el registro de esa fecha.');
    $project = $pdo->prepare('SELECT name FROM attendance_projects WHERE id = ? AND status = 1');
    $project->execute([(int) $projectId]);
    $projectName=$project->fetchColumn(); if ($projectName === false) throw new DomainException('El proyecto ya no está disponible.');
    $save = $pdo->prepare('INSERT INTO attendance_daily_project_overrides (worker_id, work_date, project_id, updated_by_user_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE project_id=VALUES(project_id), updated_by_user_id=VALUES(updated_by_user_id), updated_at=CURRENT_TIMESTAMP');
    $save->execute([(int) $workerId, $date, (int) $projectId, (int) (current_user()['id'] ?? 0) ?: null]);
    attendance_change_log($pdo,(int)$workerId,$date,(int)(current_user()['id'] ?? 0) ?: null,'Proyecto',(string)($report['individual_rows'][0]['project'] ?? ''),(string)$projectName);
    $pdo->commit();
    json_response(['ok' => true, 'message' => 'Proyecto actualizado.']);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok' => false, 'message' => $error->getMessage()], 409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Error al guardar proyecto diario del reporte: ' . $error->getMessage());
    json_response(['ok' => false, 'message' => 'No se pudo guardar el proyecto. Verifique que esté instalada la tabla de proyectos diarios.'], 500);
}
