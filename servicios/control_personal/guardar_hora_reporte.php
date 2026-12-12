<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_work_segments.php';
require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok'=>false,'message'=>'Solo un administrador puede corregir las horas.'],403);
verify_csrf($_POST['csrf_token'] ?? null);
$worker = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$markId = filter_var($_POST['mark_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
$date = (string) ($_POST['work_date'] ?? '');
$time = (string) ($_POST['time'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$worker || !$markId || !$parsed || $parsed->format('Y-m-d') !== $date || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) json_response(['ok'=>false,'message'=>'La hora o la fecha no son válidas.'],422);
try {
    $pdo = db(); $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM attendance_marks WHERE id=? AND worker_id=? FOR UPDATE');
    $stmt->execute([(int)$markId,(int)$worker]); $mark = $stmt->fetch();
    if (!$mark || !in_array($mark['mark_type'], ['entrada','salida'], true)) throw new DomainException('No se encontró la marcación.');
    $newStamp = $date . ' ' . $time . ':00';
    if ($newStamp > date('Y-m-d H:i:s')) throw new DomainException('La hora no puede ser futura.');
    $pairStmt = $pdo->prepare('SELECT s.work_date,s.entry_mark_id,s.exit_mark_id,e.marked_at AS entry_at,x.marked_at AS exit_at FROM attendance_work_segments s JOIN attendance_marks e ON e.id=s.entry_mark_id LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id WHERE s.worker_id=? AND (s.entry_mark_id=? OR s.exit_mark_id=?) LIMIT 1 FOR UPDATE');
    $pairStmt->execute([(int)$worker,(int)$markId,(int)$markId]); $pair = $pairStmt->fetch();
    $originalDate = substr((string)$mark['marked_at'], 0, 10);
    if ($originalDate !== $date) {
        // Una salida puede corregirse a una fecha anterior comprendida en su propio tramo.
        if ($mark['mark_type'] !== 'salida' || !$pair || $date < substr((string)$pair['entry_at'], 0, 10) || $date > $originalDate) {
            throw new DomainException('La fecha indicada no pertenece al tramo de esta salida.');
        }
    }
    if ($pair) {
        if ($mark['mark_type'] === 'entrada' && $pair['exit_at'] && $newStamp >= (string)$pair['exit_at']) throw new DomainException('La entrada debe ser anterior a la salida del tramo.');
        if ($mark['mark_type'] === 'salida' && $newStamp <= (string)$pair['entry_at']) throw new DomainException('La salida debe ser posterior a la entrada del tramo.');
    } else {
        $other = $pdo->prepare("SELECT marked_at FROM attendance_marks WHERE worker_id=? AND assignment_id=? AND mark_date=? AND mark_type=? ORDER BY marked_at LIMIT 1");
        $other->execute([(int)$worker,(int)$mark['assignment_id'],(string)$mark['mark_date'],$mark['mark_type'] === 'entrada' ? 'salida' : 'entrada']);
        $otherStamp = $other->fetchColumn();
        if ($otherStamp && (($mark['mark_type'] === 'entrada' && $newStamp >= $otherStamp) || ($mark['mark_type'] === 'salida' && $newStamp <= $otherStamp))) throw new DomainException('La entrada debe ser anterior a la salida.');
    }
    $from = $pair ? min((string)$pair['work_date'], substr((string)$pair['entry_at'],0,10), $date) : (string)$mark['mark_date'];
    $to = $pair && $pair['exit_at'] ? max($date,substr((string)$pair['exit_at'],0,10)) : max($date,(string)$mark['mark_date']);
    attendance_report_assert_range_editable((int)$worker,$from,$to,$pdo,true);
    $day = (int) date('N', strtotime((string)$mark['mark_date']));
    $sched = $pdo->prepare('SELECT entry_time,entry_start,exit_time,exit_start,tolerance_minutes FROM attendance_schedule_days WHERE schedule_id=? AND day_of_week=? AND status=1 LIMIT 1');
    $sched->execute([(int)$mark['schedule_id'],$day]); $schedule = $sched->fetch() ?: [];
    if (!empty($mark['program_id'])) {
        $program = $pdo->prepare('SELECT entry_time,exit_time,tolerance_minutes,schedule_id FROM attendance_programs WHERE id=? AND worker_id=? LIMIT 1');
        $program->execute([(int)$mark['program_id'],(int)$worker]); $programRow=$program->fetch();
        if ($programRow && (int)$programRow['schedule_id'] === (int)$mark['schedule_id']) $schedule = array_merge($schedule,array_filter($programRow,static fn($v)=>$v!==null));
    }
    $status = (string)$mark['final_status'];
    if ($status !== 'feriado') {
        $start = (string)($schedule['entry_time'] ?? $schedule['entry_start'] ?? '');
        $end = (string)($schedule['exit_time'] ?? $schedule['exit_start'] ?? '');
        if ($mark['mark_type'] === 'entrada' && $start !== '') {
            $delay = strtotime('2000-01-01 '.$time) - strtotime('2000-01-01 '.$start);
            $status = $delay > (int)($schedule['tolerance_minutes'] ?? 0)*60 ? 'tardanza' : 'puntual';
        } elseif ($mark['mark_type'] === 'salida' && $end !== '') {
            $endDate = (string)$mark['mark_date'];
            if ($start !== '' && $end <= $start) $endDate = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d');
            $status = $newStamp >= $endDate.' '.$end ? 'salida_valida' : 'salida_anticipada';
        }
    }
    $pdo->prepare('UPDATE attendance_marks SET mark_time=?,marked_at=?,schedule_status=?,final_status=? WHERE id=? AND worker_id=?')
        ->execute([$time.':00',$newStamp,$status,$status,(int)$markId,(int)$worker]);
    attendance_segments_assert_chronology($pdo,(int)$worker,(string)($pair['work_date'] ?? $mark['mark_date']));
    $audit=$pdo->prepare('INSERT INTO attendance_manual_adjustments(attendance_mark_id,worker_id,mark_date,mark_type,previous_time,new_time,previous_location_id,new_location_id,previous_status,new_status,reason,adjusted_by_user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    $audit->execute([(int)$markId,(int)$worker,(string)$mark['mark_date'],$mark['mark_type'],$mark['mark_time'],$time.':00',$mark['location_id'],$mark['location_id'],$mark['final_status'],$status,'Corrección desde reporte de asistencia',(int)(current_user()['id'] ?? 0) ?: null]);
    try {
        $entryId = (int) ($pair['entry_mark_id'] ?? ($mark['mark_type'] === 'entrada' ? $markId : 0));
        $exitId = (int) ($pair['exit_mark_id'] ?? ($mark['mark_type'] === 'salida' ? $markId : 0));
        $existing = $pdo->prepare('SELECT fields_json FROM attendance_manual_field_highlights WHERE worker_id=? AND work_date=? AND entry_mark_id=? FOR UPDATE');
        $existing->execute([(int)$worker,$date,$entryId]);
        $fields = json_decode((string) ($existing->fetchColumn() ?: '[]'), true);
        if (!is_array($fields)) $fields = [];
        $fields[] = $mark['mark_type'] === 'entrada' ? 'entry_time' : 'exit_time';
        $save = $pdo->prepare('INSERT INTO attendance_manual_field_highlights(worker_id,work_date,entry_mark_id,exit_mark_id,fields_json) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE exit_mark_id=VALUES(exit_mark_id),fields_json=VALUES(fields_json),updated_at=CURRENT_TIMESTAMP');
        $save->execute([(int)$worker,$date,$entryId,$exitId,json_encode(array_values(array_unique($fields)),JSON_THROW_ON_ERROR)]);
    } catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
    $pdo->commit(); json_response(['ok'=>true,'message'=>'Hora actualizada.']);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); json_response(['ok'=>false,'message'=>$error->getMessage()],409);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack(); error_log('Error al corregir hora desde reporte: '.$error->getMessage()); json_response(['ok'=>false,'message'=>'No se pudo guardar la hora.'],500);
}
