<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';
require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok'=>false,'message'=>'Solo un administrador puede cambiar el lugar.'],403);
verify_csrf($_POST['csrf_token'] ?? null);
$worker = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$entry = filter_var($_POST['entry_mark_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$location = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$type = (string) ($_POST['mark_type'] ?? '');
$date = (string) ($_POST['work_date'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$worker || !$entry || !$location || !in_array($type, ['entrada','salida'], true) || !$parsed || $parsed->format('Y-m-d') !== $date) json_response(['ok'=>false,'message'=>'Los datos seleccionados no son válidos.'],422);
try {
    $pdo = db(); $pdo->beginTransaction();
    attendance_report_assert_range_editable((int) $worker, $date, $date, $pdo, true);
    $report = attendance_report_build($date, $date, (int) $worker);
    $found = false; $previousLocation = null;
    foreach ($report['individual_rows'] as $row) foreach ($row['mark_pairs'] ?? [] as $pair) {
        if ((int) $pair['entry_mark_id'] === (int) $entry && ($type === 'entrada' || !empty($pair['exit_mark_id']))) { $found = true; $previousLocation=(string)($pair[$type === 'entrada' ? 'entry_location' : 'exit_location'] ?? ''); }
    }
    foreach ($report['individual_rows'] as $row) {
        $prefix = $type === 'entrada' ? 'entry' : 'exit';
        if (empty($row['mark_pairs']) && (int) ($row[$prefix . '_mark_id'] ?? 0) === (int) $entry) $found = true;
    }
    if (!$found) throw new DomainException('La marcación ya no está disponible para esa fecha.');
    $check = $pdo->prepare('SELECT name FROM attendance_locations WHERE id=? AND status=1'); $check->execute([(int) $location]);
    $locationName=$check->fetchColumn(); if ($locationName === false) throw new DomainException('El lugar ya no está disponible.');
    $save = $pdo->prepare('INSERT INTO attendance_daily_segment_locations(worker_id,work_date,entry_mark_id,mark_type,location_id,updated_by_user_id) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE location_id=VALUES(location_id),updated_by_user_id=VALUES(updated_by_user_id),updated_at=CURRENT_TIMESTAMP');
    $save->execute([(int)$worker,$date,(int)$entry,$type,(int)$location,(int)(current_user()['id'] ?? 0) ?: null]);
    attendance_change_log($pdo,(int)$worker,$date,(int)(current_user()['id'] ?? 0) ?: null,$type === 'entrada' ? 'Lugar de entrada' : 'Lugar de salida',$previousLocation,(string)$locationName);
    $pdo->commit(); json_response(['ok'=>true,'message'=>'Lugar actualizado.']);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'message'=>$error->getMessage()],409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Error al guardar lugar diario: '.$error->getMessage());
    json_response(['ok'=>false,'message'=>'No se pudo guardar el lugar. Verifique que la tabla de lugares diarios esté instalada.'],500);
}
