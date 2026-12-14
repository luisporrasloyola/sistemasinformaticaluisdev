<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';
require_module_access('control_personal.reporte_asistencias');
if (!is_admin()) json_response(['ok'=>false,'message'=>'Solo un administrador puede corregir el lugar.'],403);
verify_csrf($_POST['csrf_token'] ?? null);
$worker = (int) ($_POST['worker_id'] ?? 0);
$id = (int) ($_POST['id'] ?? 0);
$location = (int) ($_POST['location_id'] ?? 0);
$kind = (string) ($_POST['kind'] ?? '');
$date = (string) ($_POST['work_date'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if ($worker <= 0 || $id <= 0 || $location <= 0 || !in_array($kind, ['mark','trip'], true) || !$parsed || $parsed->format('Y-m-d') !== $date) json_response(['ok'=>false,'message'=>'Datos no válidos.'],422);
try {
    $pdo = db(); $pdo->beginTransaction();
    attendance_report_assert_range_editable($worker, $date, $date, $pdo, true);
    $stmt = $pdo->prepare('SELECT name FROM attendance_locations WHERE id=? AND status=1');
    $stmt->execute([$location]); $name = $stmt->fetchColumn();
    if ($name === false) throw new DomainException('El lugar ya no está disponible.');
    if ($kind === 'mark') {
        $stmt = $pdo->prepare("SELECT m.location_id,l.name FROM attendance_marks m LEFT JOIN attendance_locations l ON l.id=m.location_id WHERE m.id=? AND m.worker_id=? AND m.mark_date=? AND m.mark_type='entrada' FOR UPDATE");
        $stmt->execute([$id,$worker,$date]); $old = $stmt->fetch();
        if (!$old) throw new DomainException('La marcación ya no está disponible.');
        $stmt = $pdo->prepare('UPDATE attendance_marks SET location_id=? WHERE id=? AND worker_id=?');
        $stmt->execute([$location,$id,$worker]);
        $previous = (string) ($old['name'] ?? '');
    } else {
        $stmt = $pdo->prepare('SELECT first_destination,first_destination_location_id,last_location_id FROM attendance_trips WHERE id=? AND worker_id=? AND trip_date=? FOR UPDATE');
        $stmt->execute([$id,$worker,$date]); $old = $stmt->fetch();
        if (!$old) throw new DomainException('El desplazamiento ya no está disponible.');
        $last = (int) ($old['last_location_id'] ?? 0);
        if ($last && $last !== (int) ($old['first_destination_location_id'] ?? 0)) throw new DomainException('Este desplazamiento contiene varios destinos; corrija sus puntos desde el detalle del recorrido.');
        $stmt = $pdo->prepare('UPDATE attendance_trips SET first_destination=?,first_destination_location_id=?,last_location_id=CASE WHEN last_location_id IS NULL THEN NULL ELSE ? END WHERE id=? AND worker_id=?');
        $stmt->execute([$name,$location,$location,$id,$worker]);
        $previous = (string) $old['first_destination'];
    }
    attendance_change_log($pdo,$worker,$date,(int)(current_user()['id'] ?? 0) ?: null,'Lugar del recorrido',$previous,(string)$name);
    $pdo->commit(); json_response(['ok'=>true]);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'message'=>$error->getMessage()],409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Error al corregir lugar del recorrido: '.$error->getMessage());
    json_response(['ok'=>false,'message'=>'No se pudo guardar el lugar del recorrido.'],500);
}
