<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';
require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok'=>false,'message'=>'Solo un administrador puede corregir la asistencia.'],403);
verify_csrf($_POST['csrf_token'] ?? null);
$worker = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$date = (string)($_POST['work_date'] ?? '');
$status = (string)($_POST['attendance_result'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$date);
if (!$worker || !$parsed || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d') || !in_array($status,['puntual','tardanza','falta'],true)) json_response(['ok'=>false,'message'=>'Seleccione una fecha y estado válidos.'],422);
$needsMarks = false;
try {
    $pdo=db(); $pdo->beginTransaction();
    attendance_report_assert_range_editable((int)$worker,$date,$date,$pdo,true);
    $report=attendance_report_build($date,$date,(int)$worker);
    $row=$report['individual_rows'][0] ?? null;
    if (!$report['worker'] || !$row) throw new DomainException('No se encontró la jornada.');
    if (!empty($row['calendar_event_type']) || ($row['labor_regime'] ?? 'regular') !== 'regular' || !empty($row['extra_day'])) throw new DomainException('Esta fecha tiene una programación especial; corríjala desde el dashboard.');
    $purchase=$pdo->prepare("SELECT 1 FROM attendance_hour_purchases WHERE worker_id=? AND purchase_unit='day' AND purchase_date<=? AND COALESCE(purchase_end_date,purchase_date)>=? LIMIT 1");
    $purchase->execute([(int)$worker,$date,$date]);
    if ($purchase->fetchColumn()) throw new DomainException('Esta fecha está programada como día comprado.');
    $actor=(int)(current_user()['id'] ?? 0) ?: null;
    if ($status === 'falta') {
        $pdo->prepare('DELETE FROM attendance_daily_result_overrides WHERE worker_id=? AND work_date=?')->execute([(int)$worker,$date]);
        $pdo->prepare("INSERT INTO attendance_manual_day_overrides(worker_id,mark_date,attendance_status,reason,adjusted_by_user_id) VALUES(?,?,'falta','Corrección desde reporte de asistencia',?) ON DUPLICATE KEY UPDATE attendance_status='falta',reason=VALUES(reason),adjusted_by_user_id=VALUES(adjusted_by_user_id),updated_at=CURRENT_TIMESTAMP")
            ->execute([(int)$worker,$date,$actor]);
    } else {
        $pdo->prepare('DELETE FROM attendance_manual_day_overrides WHERE worker_id=? AND mark_date=?')->execute([(int)$worker,$date]);
        $restored=attendance_report_build($date,$date,(int)$worker)['individual_rows'][0] ?? null;
        if (!$restored || (($restored['entry'] ?? '-') === '-' && empty($restored['segment_worked']))) {
            $needsMarks = true;
            throw new DomainException('Ingrese la marcación para registrar la asistencia.');
        }
        $pdo->prepare('INSERT INTO attendance_daily_result_overrides(worker_id,work_date,attendance_result,updated_by_user_id) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE attendance_result=VALUES(attendance_result),updated_by_user_id=VALUES(updated_by_user_id),updated_at=CURRENT_TIMESTAMP')
            ->execute([(int)$worker,$date,$status,$actor]);
    }
    $labels=['puntual'=>'Asistió sin incidencias','tardanza'=>'Asistió con tardanza','falta'=>'Faltó'];
    attendance_change_log($pdo,(int)$worker,$date,$actor,'Estado de asistencia',(string)($row['state_label'] ?? ''),$labels[$status]);
    $pdo->commit(); json_response(['ok'=>true,'message'=>'Estado actualizado.']);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); json_response(['ok'=>false,'message'=>$error->getMessage(),'needs_marks'=>$needsMarks],409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); error_log('Error al guardar estado de asistencia: '.$error->getMessage()); json_response(['ok'=>false,'message'=>'No se pudo guardar el estado. Verifique que las tablas de correcciones estén instaladas.'],500);
}
