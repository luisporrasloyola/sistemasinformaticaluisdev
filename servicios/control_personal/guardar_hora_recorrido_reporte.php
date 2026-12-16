<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';

require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok'=>false,'message'=>'Solo un administrador puede corregir las horas.'],403);
verify_csrf($_POST['csrf_token'] ?? null);
$worker = (int)($_POST['worker_id'] ?? 0);
$id = (int)($_POST['id'] ?? 0);
$kind = (string)($_POST['kind'] ?? '');
$date = (string)($_POST['work_date'] ?? '');
$time = trim((string)($_POST['time'] ?? ''));
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if ($worker <= 0 || $id <= 0 || !in_array($kind,['mark','trip'],true) || !$parsed || $parsed->format('Y-m-d') !== $date || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)) {
    json_response(['ok'=>false,'message'=>'La fecha o la hora no son válidas.'],422);
}
try {
    $pdo = db();
    $pdo->beginTransaction();
    attendance_report_assert_range_editable($worker,$date,$date,$pdo,true);
    $new = $date.' '.$time.':00';
    if ($kind === 'mark') {
        $stmt = $pdo->prepare("SELECT marked_at FROM attendance_marks WHERE id=? AND worker_id=? AND mark_date=? AND mark_type='entrada' FOR UPDATE");
        $stmt->execute([$id,$worker,$date]);
        $old = $stmt->fetchColumn();
        if (!$old || substr((string)$old,0,10) !== $date) throw new DomainException('La entrada ya no está disponible para esta fecha.');
        // Solo las entradas intermedias representan cambios de lugar.
        $stmt = $pdo->prepare('SELECT marked_at,mark_type FROM attendance_marks WHERE worker_id=? AND mark_date=? AND (marked_at<? OR (marked_at=? AND id<?)) ORDER BY marked_at DESC,id DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([$worker,$date,$old,$old,$id]); $previous = $stmt->fetch();
        if (!$previous || $previous['mark_type'] !== 'entrada') throw new DomainException('Esta entrada ya no corresponde a un cambio de lugar.');
        $stmt = $pdo->prepare('SELECT marked_at FROM attendance_marks WHERE worker_id=? AND mark_date=? AND (marked_at>? OR (marked_at=? AND id>?)) ORDER BY marked_at,id LIMIT 1 FOR UPDATE');
        $stmt->execute([$worker,$date,$old,$old,$id]); $next = $stmt->fetchColumn();
        if ($new <= $previous['marked_at'] || ($next && $new >= $next)) throw new DomainException('La hora debe estar entre la marcación anterior y la siguiente.');
        $pdo->prepare('UPDATE attendance_marks SET mark_time=?,marked_at=? WHERE id=? AND worker_id=?')->execute([$time.':00',$new,$id,$worker]);
    } else {
        $stmt = $pdo->prepare('SELECT started_at,ended_at,status,completion_type,first_destination_location_id,last_location_id FROM attendance_trips WHERE id=? AND worker_id=? AND trip_date=? FOR UPDATE');
        $stmt->execute([$id,$worker,$date]); $trip = $stmt->fetch();
        if (!$trip || !in_array($trip['status'],['finalizado','registrado'],true) || !$trip['ended_at'] || $trip['completion_type'] === 'returned_without_arrival' || substr((string)$trip['ended_at'],0,10) !== $date) throw new DomainException('La llegada ya no está disponible para esta fecha.');
        $old = (string)$trip['ended_at'];
        if ($new <= $trip['started_at']) throw new DomainException('La llegada debe ser posterior al inicio del desplazamiento.');
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_trip_stops WHERE trip_id=?');
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) throw new DomainException('Este recorrido tiene paradas registradas; su hora no se puede modificar desde aquí.');
        $stmt = $pdo->prepare('SELECT MIN(marked_at) FROM attendance_marks WHERE worker_id=? AND marked_at>?');
        $stmt->execute([$worker,$old]); $nextMark = $stmt->fetchColumn();
        $stmt = $pdo->prepare('SELECT MIN(started_at) FROM attendance_trips WHERE worker_id=? AND id<>? AND started_at>=?');
        $stmt->execute([$worker,$id,$old]); $nextTrip = $stmt->fetchColumn();
        if (($nextMark && $new >= $nextMark) || ($nextTrip && $new > $nextTrip)) throw new DomainException('La hora debe ser anterior a la siguiente marcación o desplazamiento.');
        $pdo->prepare('UPDATE attendance_trips SET ended_at=? WHERE id=? AND worker_id=?')->execute([$new,$id,$worker]);
    }
    attendance_change_log($pdo,$worker,$date,(int)(current_user()['id'] ?? 0) ?: null,'Entrada del recorrido',substr((string)$old,11,5),$time);
    $pdo->commit();
    json_response(['ok'=>true]);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok'=>false,'message'=>$error->getMessage()],409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Error al corregir hora del recorrido: '.$error->getMessage());
    json_response(['ok'=>false,'message'=>'No se pudo guardar la hora del recorrido.'],500);
}
