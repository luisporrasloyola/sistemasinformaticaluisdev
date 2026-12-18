<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_calendar.php';
require_once __DIR__ . '/../../includes/attendance_labor_regime_correction.php';
require_once __DIR__ . '/../../includes/attendance_work_segments.php';
require_once __DIR__ . '/../../includes/attendance_change_history.php';

require_role('Administrador');
verify_csrf($_POST['csrf_token'] ?? null);
header('Content-Type: application/json; charset=utf-8');

function manual_response(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function manual_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function manual_valid_time(string $value): bool
{
    return (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value);
}

$workerId = max(0, (int) ($_POST['worker_id'] ?? 0));
$markDate = trim((string) ($_POST['mark_date'] ?? ''));
$entryTime = trim((string) ($_POST['entry_time'] ?? ''));
$exitTime = trim((string) ($_POST['exit_time'] ?? ''));
$selectedEntryMarkId = max(0, (int) ($_POST['entry_mark_id'] ?? 0));
$selectedExitMarkId = max(0, (int) ($_POST['exit_mark_id'] ?? 0));
$exitDayOffset = (string) ($_POST['exit_day_offset'] ?? '');
$explicitExitDate = trim((string) ($_POST['exit_date'] ?? ''));
if ($explicitExitDate !== '' && !manual_valid_date($explicitExitDate)) manual_response(['ok' => false, 'message' => 'La fecha de salida no es válida.'], 422);
if (!in_array($exitDayOffset, ['', '0', '1'], true)) manual_response(['ok' => false, 'message' => 'Seleccione un día de salida válido.'], 422);
$reason = trim((string) ($_POST['reason'] ?? ''));
$requestedLaborRegime = trim((string) ($_POST['labor_regime'] ?? ''));
$laborReason = trim((string) ($_POST['labor_reason'] ?? ''));
$entryLocationId = max(0, (int) ($_POST['entry_location_id'] ?? 0));
$exitLocationId = max(0, (int) ($_POST['exit_location_id'] ?? 0));
$attendanceResult = trim((string) ($_POST['attendance_result'] ?? ''));
$calendarEventType = trim((string) ($_POST['calendar_event_type'] ?? ''));
$holidayDoubleEnabled = (string) ($_POST['holiday_double_enabled'] ?? '1');
$allowTodayExit = ($_POST['allow_today_exit'] ?? '') === '1';
$requestedScheduleId = max(0, (int) ($_POST['schedule_id'] ?? 0));
$projectProvided = array_key_exists('project_id', $_POST);
$projectValue = trim((string) ($_POST['project_id'] ?? ''));
$projectId = $projectValue === '' ? 0 : (ctype_digit($projectValue) ? (int) $projectValue : -1);
$projectViewDate = trim((string) ($_POST['project_view_date'] ?? $markDate));
$dailyProjectChanged = ($_POST['daily_project_changed'] ?? '') === '1';
if (!manual_valid_date($projectViewDate) || $projectViewDate > date('Y-m-d')) manual_response(['ok' => false, 'message' => 'La fecha del proyecto no es válida.'], 422);

if (!$workerId || !manual_valid_date($markDate)) manual_response(['ok' => false, 'message' => 'El trabajador o la fecha no son válidos.'], 422);
if ($markDate > date('Y-m-d')) manual_response(['ok' => false, 'message' => 'No se pueden corregir jornadas futuras.'], 409);
$sameDay = $markDate === date('Y-m-d');
if (!in_array($attendanceResult, ['puntual', 'tardanza', 'falta', 'feriado'], true)) manual_response(['ok' => false, 'message' => 'Seleccione el resultado de la asistencia.'], 422);
if (!in_array($calendarEventType, ['', 'holiday', 'non_working'], true)) manual_response(['ok' => false, 'message' => 'El día especial seleccionado requiere una corrección de calendario.'], 422);
$calendarWithMarks = in_array($calendarEventType, ['holiday', 'non_working'], true);
$calendarDate = $calendarEventType === 'non_working' ? $projectViewDate : $markDate;
if ($calendarWithMarks && !in_array($holidayDoubleEnabled, ['0', '1'], true)) manual_response(['ok' => false, 'message' => 'Estado de duplicación inválido.'], 422);
if ($attendanceResult === 'feriado' && $calendarEventType !== 'holiday') manual_response(['ok' => false, 'message' => 'FER solo puede registrarse en un día feriado.'], 422);
if ($calendarWithMarks && $attendanceResult === 'falta') manual_response(['ok' => false, 'message' => 'No se puede registrar una falta y trabajo en un día especial a la vez.'], 422);
if ($reason === '' || mb_strlen($reason) > 500) manual_response(['ok' => false, 'message' => 'Ingrese el motivo de la corrección.'], 422);
if ($projectProvided && $projectId < 0) manual_response(['ok' => false, 'message' => 'Seleccione un proyecto válido.'], 422);

$pdo = db();
$affectedEndDate = static function (PDO $pdo, int $worker, string $date, string $proposedEnd = ''): string {
    $stmt = $pdo->prepare('SELECT MAX(DATE(marked_at)) FROM attendance_marks WHERE worker_id=? AND mark_date=?');
    $stmt->execute([$worker, $date]);
    return max($date, (string) ($stmt->fetchColumn() ?: $date), $proposedEnd ?: $date);
};
$actor = current_user();
$actorId = (int) ($actor['id'] ?? 0) ?: null;
$actorName = trim((string) ($actor['name'] ?? 'Administrador'));
$calendarWorker = $pdo->prepare('SELECT company_id FROM workers WHERE id = :worker LIMIT 1');
$calendarWorker->execute(['worker' => $workerId]);
$calendarCompanyId = $calendarWorker->fetchColumn();
if ($calendarCompanyId === false) manual_response(['ok' => false, 'message' => 'El trabajador no existe.'], 404);
$calendarEvent = attendance_calendar_event_for_worker($markDate, $workerId, (int) $calendarCompanyId);
if ($calendarEvent && $attendanceResult !== 'falta' && !$calendarWithMarks) {
    $existingMark = $pdo->prepare('SELECT id FROM attendance_marks WHERE worker_id = :worker AND mark_date = :date LIMIT 1');
    $existingMark->execute(['worker' => $workerId, 'date' => $markDate]);
    if (!$existingMark->fetchColumn()) {
        manual_response(['ok' => false, 'message' => 'Este día figura en el calendario laboral. Use el selector de calendario para corregirlo.'], 409);
    }
}
if ($projectProvided && $projectId > 0) {
    $projectCheck = $pdo->prepare('SELECT id FROM attendance_projects WHERE id=:project AND status=1 LIMIT 1');
    $projectCheck->execute(['project' => $projectId]);
    if (!$projectCheck->fetchColumn()) manual_response(['ok' => false, 'message' => 'Seleccione un proyecto activo.'], 422);
}
$dailyProjectId = $projectId;
if ($projectViewDate !== $markDate) {
    if (!$selectedEntryMarkId || !attendance_segments_schema_available($pdo)) manual_response(['ok' => false, 'message' => 'Seleccione un tramo válido para esta fecha.'], 422);
    $viewSegment = $pdo->prepare('SELECT e.marked_at AS entry_at, x.marked_at AS exit_at FROM attendance_work_segments s JOIN attendance_marks e ON e.id=s.entry_mark_id LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id WHERE s.worker_id=? AND s.entry_mark_id=? AND s.work_date=?');
    $viewSegment->execute([$workerId, $selectedEntryMarkId, $markDate]);
    $segment = $viewSegment->fetch();
    if (!$segment || empty($segment['exit_at']) || substr((string) $segment['entry_at'], 0, 10) > $projectViewDate || (string) $segment['exit_at'] <= $projectViewDate . ' 00:00:00') {
        manual_response(['ok' => false, 'message' => 'El tramo no corresponde a la fecha seleccionada.'], 409);
    }
    // El proyecto del día consultado no debe reemplazar el proyecto de todo el tramo.
    $projectProvided = false;
}

if ($attendanceResult === 'falta') {
    try {
        $pdo->beginTransaction();
        try { $pdo->prepare('DELETE FROM attendance_daily_result_overrides WHERE worker_id=? AND work_date=?')->execute([$workerId, $markDate]); }
        catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
        $workerStmt = $pdo->prepare('SELECT id FROM workers WHERE id = :id LIMIT 1 FOR UPDATE');
        $workerStmt->execute(['id' => $workerId]);
        if (!$workerStmt->fetchColumn()) throw new DomainException('El trabajador no existe.');
        $reopenUntil = $affectedEndDate($pdo, $workerId, $markDate);
        attendance_report_reopen_for_correction($pdo, $workerId, $markDate, $reopenUntil, $reason, $actorId);
        if ($sameDay) {
            $existingMarkStmt = $pdo->prepare('SELECT id FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date LIMIT 1 FOR UPDATE');
            $existingMarkStmt->execute(['worker' => $workerId, 'date' => $markDate]);
            if (!$existingMarkStmt->fetchColumn()) {
                throw new DomainException('Para corregir la asistencia de hoy debe existir una entrada o salida registrada.');
            }
        }
        // Al reemplazar un día especial individual por una falta, retire ese
        // registro del calendario. Los eventos generales o rangos se conservan
        // y la falta individual prevalece solo en esta fecha.
        $clearIndividualDay = $pdo->prepare("UPDATE attendance_calendar_days SET status = 0
            WHERE scope_type = 'worker' AND worker_id = :worker AND calendar_date = :date
              AND (end_date IS NULL OR end_date = :end_date) AND status = 1");
        $clearIndividualDay->execute(['worker' => $workerId, 'date' => $markDate, 'end_date' => $markDate]);
        $override = $pdo->prepare("INSERT INTO attendance_manual_day_overrides
            (worker_id, mark_date, attendance_status, reason, adjusted_by_user_id)
            VALUES (:worker, :date, 'falta', :reason, :user)
            ON DUPLICATE KEY UPDATE attendance_status='falta', reason=VALUES(reason),
                adjusted_by_user_id=VALUES(adjusted_by_user_id), updated_at=CURRENT_TIMESTAMP");
        $override->execute(['worker' => $workerId, 'date' => $markDate, 'reason' => $reason, 'user' => $actorId]);
        if ($requestedLaborRegime !== '') attendance_labor_regime_correct($pdo, $workerId, $markDate, $requestedLaborRegime, $laborReason, $actorId);
        $pdo->commit();
        manual_response(['ok' => true, 'message' => 'La jornada fue registrada como falta y las marcaciones originales se conservaron.']);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof DomainException) manual_response(['ok' => false, 'message' => $error->getMessage()], 409);
        manual_response(['ok' => false, 'message' => 'No se pudo registrar la falta. Ejecute la actualización SQL de correcciones manuales.'], 500);
    }
}

if ($entryTime === '' && $exitTime === '' && !$requestedScheduleId && !$projectProvided) manual_response(['ok' => false, 'message' => 'Ingrese al menos la hora de entrada o de salida.'], 422);
if ($calendarWithMarks && $entryTime === '' && $exitTime === '') {
    $existingCalendarMark = $pdo->prepare('SELECT id FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date LIMIT 1');
    $existingCalendarMark->execute(['worker' => $workerId, 'date' => $markDate]);
    if (!$existingCalendarMark->fetchColumn()) manual_response(['ok' => false, 'message' => 'Ingrese al menos una marcación para registrar trabajo en un día especial.'], 422);
}
if ($sameDay && $exitTime !== '' && !$allowTodayExit) manual_response(['ok' => false, 'message' => 'Pulse «Permitir editar» antes de guardar la salida de hoy.'], 422);
if (($entryTime !== '' && !manual_valid_time($entryTime)) || ($exitTime !== '' && !manual_valid_time($exitTime))) manual_response(['ok' => false, 'message' => 'Ingrese horas válidas.'], 422);
if ($sameDay && (($entryTime !== '' && $entryTime > date('H:i')) || ($exitTime !== '' && $exitTime > date('H:i')))) {
    manual_response(['ok' => false, 'message' => 'La hora corregida no puede ser futura.'], 422);
}

$locationStmt = $pdo->prepare('SELECT id FROM attendance_locations WHERE id = :id AND status = 1 LIMIT 1');
foreach (['entrada' => [$entryTime, $entryLocationId], 'salida' => [$exitTime, $exitLocationId]] as $type => [$time, $locationId]) {
    if ($time === '') continue;
    $locationStmt->execute(['id' => $locationId]);
    if (!$locationStmt->fetchColumn()) manual_response(['ok' => false, 'message' => 'Seleccione un lugar de marcación de ' . $type . ' válido.'], 422);
}

$stmt = $pdo->prepare("SELECT aa.*, am.schedule_id AS marked_schedule_id FROM attendance_marks am
    JOIN attendance_assignments aa ON aa.id=am.assignment_id
    WHERE am.worker_id=:worker AND am.mark_date=:date
    ORDER BY (am.mark_type='entrada') DESC,am.mark_time,am.id LIMIT 1");
$stmt->execute(['worker' => $workerId, 'date' => $markDate]);
$assignment = $stmt->fetch() ?: null;
if ($selectedEntryMarkId > 0) {
    $selectedAssignment = $pdo->prepare("SELECT aa.*, am.schedule_id AS marked_schedule_id
        FROM attendance_marks am JOIN attendance_assignments aa ON aa.id=am.assignment_id
        WHERE am.id=:mark AND am.worker_id=:worker AND am.mark_date=:date
          AND am.mark_type='entrada' LIMIT 1");
    $selectedAssignment->execute(['mark' => $selectedEntryMarkId, 'worker' => $workerId, 'date' => $markDate]);
    $assignment = $selectedAssignment->fetch() ?: null;
    if (!$assignment) manual_response(['ok' => false, 'message' => 'El tramo seleccionado ya no corresponde a esta jornada. Actualice la página.'], 409);
}
if (!$assignment && !$sameDay) {
    $stmt = $pdo->prepare("SELECT * FROM attendance_assignments WHERE worker_id=:worker AND valid_from<=:date1
        AND (valid_until IS NULL OR valid_until>=:date2) ORDER BY status DESC,valid_from DESC,id DESC LIMIT 1");
    $stmt->execute(['worker' => $workerId, 'date1' => $markDate, 'date2' => $markDate]);
    $assignment = $stmt->fetch() ?: null;
}
if (!$assignment) manual_response(['ok' => false, 'message' => 'El trabajador no tiene una asignación aplicable para esa fecha.'], 409);

$stmt = $pdo->prepare("SELECT * FROM attendance_programs WHERE worker_id=:worker AND assignment_id=:assignment
    AND program_date=:date AND status='programada' ORDER BY id DESC LIMIT 1");
$stmt->execute(['worker' => $workerId, 'assignment' => (int) $assignment['id'], 'date' => $markDate]);
$program = $stmt->fetch() ?: null;
$markedScheduleId = (int) ($assignment['marked_schedule_id'] ?? 0);
$scheduleId = $requestedScheduleId ?: ($markedScheduleId ?: (int) ($program['schedule_id'] ?? $assignment['schedule_id']));
if ($requestedScheduleId) {
    if (!$markedScheduleId && $entryTime === '' && $exitTime === '') manual_response(['ok' => false, 'message' => 'Ingrese una marcación antes de cambiar el horario de esta jornada.'], 409);
    $scheduleCheck = $pdo->prepare('SELECT id FROM attendance_schedules WHERE id=:schedule AND status=1 LIMIT 1');
    $scheduleCheck->execute(['schedule' => $scheduleId]);
    if (!$scheduleCheck->fetchColumn()) manual_response(['ok' => false, 'message' => 'Seleccione un horario activo.'], 422);
    $dayCheck = $pdo->prepare('SELECT id FROM attendance_schedule_days WHERE schedule_id=:schedule AND day_of_week=:day AND status=1 LIMIT 1');
    $dayCheck->execute(['schedule' => $scheduleId, 'day' => (int) date('N', strtotime($markDate))]);
    if (!$dayCheck->fetchColumn()) manual_response(['ok' => false, 'message' => 'El horario seleccionado no está configurado para este día.'], 422);
}
$scheduleDay = null;
if (!$program || $requestedScheduleId || $markedScheduleId) {
    $stmt = $pdo->prepare('SELECT * FROM attendance_schedule_days WHERE schedule_id=:schedule AND day_of_week=:day AND status=1 LIMIT 1');
    $stmt->execute(['schedule' => $scheduleId, 'day' => (int) date('N', strtotime($markDate))]);
    $scheduleDay = $stmt->fetch() ?: null;
}
$useProgramHours = $program && (!$markedScheduleId || (int) $program['schedule_id'] === $scheduleId);
$officialExit = substr((string) (($useProgramHours ? $program['exit_time'] : null) ?? $scheduleDay['exit_time'] ?? $scheduleDay['exit_start'] ?? '00:00:00'), 0, 8);
$officialEntry = (string) (($useProgramHours ? $program['entry_time'] : null) ?? $scheduleDay['entry_time'] ?? $scheduleDay['entry_start'] ?? '');
$entryTolerance = max(0, (int) (($useProgramHours ? $program['tolerance_minutes'] : null) ?? $scheduleDay['tolerance_minutes'] ?? 0));
$overnightSchedule = $officialEntry !== '' && $officialExit <= $officialEntry;
$selectedExitNextDay = false;
if ($selectedExitMarkId > 0) {
    $selectedExitDate = $pdo->prepare("SELECT DATE(marked_at) FROM attendance_marks
        WHERE id=? AND worker_id=? AND mark_date=? AND mark_type='salida' LIMIT 1");
    $selectedExitDate->execute([$selectedExitMarkId, $workerId, $markDate]);
    $selectedExitNextDay = (string) $selectedExitDate->fetchColumn() > $markDate;
}
$exitFallsNextDay = $exitDayOffset !== '' ? $exitDayOffset === '1'
    : ($selectedExitNextDay || ($overnightSchedule && $exitTime < substr($officialEntry, 0, 5)));
if ($explicitExitDate !== '') {
    if ($explicitExitDate < $markDate) manual_response(['ok' => false, 'message' => 'La fecha de salida no puede ser anterior a la entrada.'], 422);
    $exitFallsNextDay = $explicitExitDate > $markDate;
}
if ($entryTime !== '' && $exitTime !== '' && $exitTime <= $entryTime && !$exitFallsNextDay) {
    manual_response(['ok' => false, 'message' => 'La hora de salida no puede ser anterior a la entrada en este horario.'], 422);
}
$exitMarkDate = $markDate;
if ($exitTime !== '') {
    $exitMarkDate = $exitFallsNextDay
        ? (new DateTimeImmutable($markDate))->modify('+1 day')->format('Y-m-d') : $markDate;
    if ($explicitExitDate !== '') $exitMarkDate = $explicitExitDate;
    if ($exitMarkDate . ' ' . $exitTime > date('Y-m-d H:i')) {
        manual_response(['ok' => false, 'message' => 'La hora de salida corregida no puede ser futura.'], 422);
    }
}

$saveMark = static function (string $type, string $time, int $locationId) use ($pdo, $workerId, $markDate, $assignment, $program, $scheduleId, $officialEntry, $officialExit, $overnightSchedule, $exitFallsNextDay, $exitMarkDate, $reason, $actorId, $actorName, $attendanceResult, $sameDay, $allowTodayExit, $requestedScheduleId, $markedScheduleId, $projectProvided, $projectId, $selectedEntryMarkId, $selectedExitMarkId): int {
    $normalized = $time . ':00';
    $markedAtDate = $type === 'salida' ? ($exitMarkDate ?? $markDate) : $markDate;
    $markedAt = $markedAtDate . ' ' . $normalized;
    $scheduledExitAt = $markDate . ' ' . $officialExit;
    if ($overnightSchedule) $scheduledExitAt = (new DateTimeImmutable($markDate))->modify('+1 day')->format('Y-m-d') . ' ' . $officialExit;
    $status = $attendanceResult === 'feriado' ? 'feriado' : ($type === 'entrada' ? $attendanceResult : ($markedAt >= $scheduledExitAt ? 'salida_valida' : 'salida_anticipada'));
    $selectedId = $type === 'entrada' ? $selectedEntryMarkId : $selectedExitMarkId;
    if ($selectedId) {
        $find = $pdo->prepare('SELECT * FROM attendance_marks WHERE id=? AND worker_id=? AND mark_date=? AND mark_type=? FOR UPDATE');
        $find->execute([$selectedId, $workerId, $markDate, $type]);
        $existing = $find->fetch() ?: null;
        if (!$existing) throw new DomainException('La marcación seleccionada ya no corresponde a esta fecha. Actualice la página.');
    } elseif ($type === 'salida' && $selectedEntryMarkId) {
        $existing = null;
    } else {
        $find = $pdo->prepare('SELECT * FROM attendance_marks WHERE worker_id=? AND mark_date=? AND mark_type=? ORDER BY marked_at,id FOR UPDATE');
        $find->execute([$workerId, $markDate, $type]);
        $candidates = $find->fetchAll();
        if (count($candidates) > 1) throw new DomainException('Seleccione el tramo exacto antes de corregir esta marcación.');
        $existing = $candidates[0] ?? null;
    }
    if ($existing && $requestedScheduleId > 0 && $requestedScheduleId !== $markedScheduleId
        && $markedAt === (string) $existing['marked_at'] && $normalized === (string) $existing['mark_time'] && $locationId === (int) $existing['location_id']) return (int) $existing['id'];
    if ($existing && $projectProvided && (int) ($existing['project_id'] ?? 0) !== $projectId
        && $normalized === (string) $existing['mark_time'] && $locationId === (int) $existing['location_id']
        && $markedAt === (string) $existing['marked_at'] && $status === (string) $existing['final_status']) return (int) $existing['id'];
    if ($sameDay && !$existing && !($type === 'salida' && $allowTodayExit)) {
        throw new DomainException('La marcación de ' . $type . ' aún no existe. Para registrarla, use Marcación administrativa de hoy.');
    }
    if ($sameDay && $type === 'salida') {
        $entryCheck = $pdo->prepare("SELECT mark_time FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date AND mark_type='entrada' ORDER BY mark_time,id LIMIT 1 FOR UPDATE");
        $entryCheck->execute(['worker' => $workerId, 'date' => $markDate]);
        $firstEntryTime = $entryCheck->fetchColumn();
        if (!$firstEntryTime) throw new DomainException('Primero debe existir una entrada registrada para completar la salida de hoy.');
        if ($markedAt < $markDate . ' ' . $firstEntryTime) throw new DomainException('La salida no puede ser anterior a la entrada.');
    }
    if ($existing && $type === 'entrada' && $sameDay && $normalized === (string) $existing['mark_time']
        && $locationId === (int) $existing['location_id'] && $status === (string) $existing['final_status']) return (int) $existing['id'];
    $note = 'Corrección manual por ' . $actorName . ': ' . $reason;
    if ($existing && (string) $existing['marked_at'] !== $markedAt) {
        $note .= ' | Fecha y hora anterior: ' . $existing['marked_at'] . '; nueva: ' . $markedAt;
    }
    if ($existing) {
        $markId = (int) $existing['id'];
        $previous = (string) $existing['mark_time'];
        $update = $pdo->prepare("UPDATE attendance_marks SET mark_time=:time,marked_at=:marked,location_id=:location,schedule_status=:status,
            final_status=:final,observations=CONCAT_WS(CHAR(10),NULLIF(observations,''),:note) WHERE id=:id");
        $update->execute(['time' => $normalized, 'marked' => $markedAt, 'location' => $locationId, 'status' => $status, 'final' => $status, 'note' => $note, 'id' => $markId]);
    } else {
        $previous = null;
        $insert = $pdo->prepare("INSERT INTO attendance_marks
            (assignment_id,program_id,worker_id,location_id,schedule_id,mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,address,distance_meters,within_radius,schedule_status,location_status,final_status,photo_path,evidence_path,observations)
            VALUES (:assignment,:program,:worker,:location,:schedule,:type,:date,:time,:marked,0,0,0,'Registro manual administrativo',0,1,:status,'ajuste_manual',:final,NULL,NULL,:note)");
        $insert->execute(['assignment' => (int) $assignment['id'], 'program' => $program['id'] ?? null, 'worker' => $workerId, 'location' => $locationId, 'schedule' => $scheduleId, 'type' => $type, 'date' => $markDate, 'time' => $normalized, 'marked' => $markedAt, 'status' => $status, 'final' => $status, 'note' => $note]);
        $markId = (int) $pdo->lastInsertId();
    }
    $audit = $pdo->prepare('INSERT INTO attendance_manual_adjustments
        (attendance_mark_id,worker_id,mark_date,mark_type,previous_time,new_time,previous_location_id,new_location_id,previous_status,new_status,reason,adjusted_by_user_id)
        VALUES (:mark,:worker,:date,:type,:previous,:new_time,:previous_location,:new_location,:previous_status,:new_status,:reason,:user)');
    $audit->execute(['mark' => $markId, 'worker' => $workerId, 'date' => $markDate, 'type' => $type, 'previous' => $previous, 'new_time' => $normalized, 'previous_location' => $existing['location_id'] ?? null, 'new_location' => $locationId, 'previous_status' => $existing['final_status'] ?? null, 'new_status' => $status, 'reason' => $reason, 'user' => $actorId]);
    return $markId;
};

try {
    $pdo->beginTransaction();
    try { $pdo->prepare('DELETE FROM attendance_daily_result_overrides WHERE worker_id=? AND work_date=?')->execute([$workerId, $projectViewDate]); }
    catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
    $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE')->execute([$workerId]);
    $beforeMarks = [];
    $beforeIds = array_values(array_filter([$selectedEntryMarkId, $selectedExitMarkId]));
    if ($beforeIds) {
        $beforeStmt = $pdo->prepare('SELECT id, mark_type, mark_time, marked_at, location_id, schedule_id, project_id FROM attendance_marks WHERE worker_id=? AND id IN (' . implode(',', array_fill(0, count($beforeIds), '?')) . ')');
        $beforeStmt->execute([$workerId, ...$beforeIds]);
        foreach ($beforeStmt as $beforeMark) $beforeMarks[$beforeMark['mark_type']] = $beforeMark;
    }
    if ($calendarDate !== $markDate && ($calendarDate < $markDate
        || $calendarDate > substr((string) ($beforeMarks['salida']['marked_at'] ?? ''), 0, 10))) {
        throw new DomainException('La fecha no corresponde al tramo seleccionado.');
    }
    $reopenUntil = max($calendarDate, $affectedEndDate($pdo, $workerId, $markDate, $exitMarkDate ?? ''));
    attendance_report_reopen_for_correction($pdo, $workerId, min($markDate, $calendarDate), $reopenUntil, $reason, $actorId);
    $clearOverride = $pdo->prepare('DELETE FROM attendance_manual_day_overrides WHERE worker_id=:worker AND mark_date=:date');
    $clearOverride->execute(['worker' => $workerId, 'date' => $markDate]);
    $entrySavedId = $entryTime !== '' ? $saveMark('entrada', $entryTime, $entryLocationId) : $selectedEntryMarkId;
    $exitSavedId = $exitTime !== '' ? $saveMark('salida', $exitTime, $exitLocationId) : $selectedExitMarkId;
    if ($selectedEntryMarkId && $selectedExitMarkId && attendance_segments_schema_available($pdo)) {
        $link = $pdo->prepare('SELECT entry_mark_id FROM attendance_work_segment_marks WHERE mark_id=?');
        $link->execute([$selectedExitMarkId]);
        $linkedRoot = (int) $link->fetchColumn();
        if ($linkedRoot && $linkedRoot !== $selectedEntryMarkId) {
            throw new DomainException('La entrada y la salida seleccionadas pertenecen a tramos distintos.');
        }
    }
    if (attendance_segments_schema_available($pdo) && $entrySavedId && $exitSavedId) {
        $link = $pdo->prepare('SELECT entry_mark_id FROM attendance_work_segment_marks WHERE mark_id=?');
        $link->execute([$entrySavedId]);
        if (!$link->fetchColumn()) attendance_segments_attach($pdo, $entrySavedId, 'entry', null, !$sameDay);
        $link->execute([$exitSavedId]);
        if (!$link->fetchColumn()) attendance_segments_attach($pdo, $exitSavedId, 'exit', $entrySavedId, !$sameDay);
    }
    if ($requestedScheduleId) {
        $pairFilter = $selectedEntryMarkId && attendance_segments_schema_available($pdo)
            ? ' AND EXISTS (SELECT 1 FROM attendance_work_segment_marks link WHERE link.mark_id=attendance_marks.id AND link.entry_mark_id=:pair)' : '';
        $marksStmt = $pdo->prepare('SELECT id, mark_type, mark_time, location_id, location_status, schedule_id, final_status FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date' . $pairFilter . ' FOR UPDATE');
        $marksStmt->execute(['worker' => $workerId, 'date' => $markDate] + ($pairFilter ? ['pair' => $selectedEntryMarkId] : []));
        $updateSchedule = $pdo->prepare('UPDATE attendance_marks SET schedule_id=:schedule, marked_at=:marked_at, schedule_status=:schedule_status, final_status=:final_status WHERE id=:id');
        $auditSchedule = $pdo->prepare('INSERT INTO attendance_manual_adjustments
            (attendance_mark_id,worker_id,mark_date,mark_type,previous_time,new_time,previous_location_id,new_location_id,previous_status,new_status,reason,adjusted_by_user_id)
            VALUES (:mark,:worker,:date,:type,:previous_time,:new_time,:previous_location,:new_location,:previous_status,:new_status,:reason,:user)');
        foreach ($marksStmt->fetchAll() as $mark) {
            if ((int) $mark['schedule_id'] === $requestedScheduleId) continue;
            $newStatus = (string) $mark['final_status'];
            if ($attendanceResult === 'feriado') {
                $newStatus = 'feriado';
            } elseif ($mark['mark_type'] === 'salida') {
                $exitDate = ($exitTime !== '' ? $exitFallsNextDay : ($overnightSchedule && (string) $mark['mark_time'] < $officialEntry))
                    ? (new DateTimeImmutable($markDate))->modify('+1 day')->format('Y-m-d') : $markDate;
                if ($exitTime !== '') $exitDate = $exitMarkDate;
                $scheduledExitDate = $overnightSchedule
                    ? (new DateTimeImmutable($markDate))->modify('+1 day')->format('Y-m-d') : $markDate;
                $newStatus = $exitDate . ' ' . $mark['mark_time'] >= $scheduledExitDate . ' ' . $officialExit
                    ? 'salida_valida' : 'salida_anticipada';
            } elseif ($officialEntry !== '' && !($mark['location_status'] === 'registro_administrativo' && $newStatus === 'puntual')) {
                $delaySeconds = strtotime('2000-01-01 ' . (string) $mark['mark_time']) - strtotime('2000-01-01 ' . $officialEntry);
                $newStatus = $delaySeconds > $entryTolerance * 60 ? 'tardanza' : 'puntual';
            }
            $actualMarkDate = $mark['mark_type'] === 'salida' && ($exitTime !== '' ? $exitFallsNextDay : ($overnightSchedule && (string) $mark['mark_time'] < $officialEntry))
                ? (new DateTimeImmutable($markDate))->modify('+1 day')->format('Y-m-d') : $markDate;
            if ($mark['mark_type'] === 'salida' && $exitTime !== '') $actualMarkDate = $exitMarkDate;
            $updateSchedule->execute(['schedule' => $requestedScheduleId, 'marked_at' => $actualMarkDate . ' ' . $mark['mark_time'], 'schedule_status' => $newStatus, 'final_status' => $newStatus, 'id' => (int) $mark['id']]);
            $auditSchedule->execute([
                'mark' => (int) $mark['id'], 'worker' => $workerId, 'date' => $markDate,
                'type' => $mark['mark_type'], 'previous_time' => $mark['mark_time'], 'new_time' => $mark['mark_time'],
                'previous_location' => $mark['location_id'], 'new_location' => $mark['location_id'],
                'previous_status' => $mark['final_status'], 'new_status' => $newStatus,
                'reason' => 'Horario ' . (int) $mark['schedule_id'] . ' → ' . $requestedScheduleId . '. ' . mb_substr($reason, 0, 450),
                'user' => $actorId,
            ]);
        }
    }
    if ($projectProvided) {
        $pairFilter = $selectedEntryMarkId && attendance_segments_schema_available($pdo)
            ? ' AND EXISTS (SELECT 1 FROM attendance_work_segment_marks link WHERE link.mark_id=attendance_marks.id AND link.entry_mark_id=:pair)' : '';
        $projectMarks = $pdo->prepare('SELECT id, mark_type, mark_time, location_id, project_id, final_status FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date' . $pairFilter . ' FOR UPDATE');
        $projectMarks->execute(['worker' => $workerId, 'date' => $markDate] + ($pairFilter ? ['pair' => $selectedEntryMarkId] : []));
        $marks = $projectMarks->fetchAll();
        if (!$marks) throw new DomainException('No hay marcaciones registradas para cambiar el proyecto de esta fecha.');
        $updateProject = $pdo->prepare('UPDATE attendance_marks SET project_id=:project WHERE id=:id');
        $auditProject = $pdo->prepare('INSERT INTO attendance_manual_adjustments
            (attendance_mark_id,worker_id,mark_date,mark_type,previous_time,new_time,previous_location_id,new_location_id,previous_status,new_status,reason,adjusted_by_user_id)
            VALUES (:mark,:worker,:date,:type,:previous_time,:new_time,:previous_location,:new_location,:previous_status,:new_status,:reason,:user)');
        foreach ($marks as $mark) {
            $previousProjectId = (int) ($mark['project_id'] ?? 0);
            if ($previousProjectId === $projectId) continue;
            $updateProject->execute(['project' => $projectId ?: null, 'id' => (int) $mark['id']]);
            $auditProject->execute([
                'mark' => (int) $mark['id'], 'worker' => $workerId, 'date' => $markDate,
                'type' => $mark['mark_type'], 'previous_time' => $mark['mark_time'], 'new_time' => $mark['mark_time'],
                'previous_location' => $mark['location_id'], 'new_location' => $mark['location_id'],
                'previous_status' => $mark['final_status'], 'new_status' => $mark['final_status'],
                'reason' => 'Proyecto ' . ($previousProjectId ?: 'ninguno') . ' → ' . ($projectId ?: 'ninguno') . '. ' . mb_substr($reason, 0, 430),
                'user' => $actorId,
            ]);
        }
    }
    if ($calendarWithMarks) $calendarEvent = attendance_calendar_event_for_worker($calendarDate, $workerId, (int) $calendarCompanyId);
    $calendarEventId = (int) ($calendarEvent['id'] ?? 0);
    if ($calendarWithMarks && (($calendarEvent['event_type'] ?? '') !== $calendarEventType
        || ($calendarEventType === 'non_working' && !isset($calendarEvent['non_working_double_enabled'])))) {
        $calendarName = attendance_calendar_event_label($calendarEventType);
        $hasMark = $pdo->prepare('SELECT id FROM attendance_marks WHERE worker_id=:worker AND mark_date=:date LIMIT 1');
        $hasMark->execute(['worker' => $workerId, 'date' => $markDate]);
        if (!$hasMark->fetchColumn()) throw new DomainException('Debe existir una marcación para corregir este día desde el Dashboard.');
        $disableCalendarDay = $pdo->prepare("UPDATE attendance_calendar_days SET status=0
            WHERE scope_type='worker' AND worker_id=:worker AND calendar_date=:date
              AND (end_date IS NULL OR end_date=:end_date) AND status=1");
        $disableCalendarDay->execute(['worker' => $workerId, 'date' => $calendarDate, 'end_date' => $calendarDate]);
        $insertCalendarDay = $pdo->prepare("INSERT INTO attendance_calendar_days
            (calendar_date,end_date,event_type,name,scope_type,company_id,worker_id,status,created_by_user_id)
            VALUES (:date,:end_date,:type,:name,'worker',NULL,:worker,1,:actor)");
        $insertCalendarDay->execute(['date' => $calendarDate, 'end_date' => $calendarDate, 'type' => $calendarEventType,
            'name' => $calendarName, 'worker' => $workerId, 'actor' => $actorId]);
        $calendarEventId = (int) $pdo->lastInsertId();
        $auditCalendarDay = $pdo->prepare("INSERT INTO attendance_calendar_corrections
            (worker_id,calendar_date,previous_event_type,previous_name,event_type,event_name,reason,adjusted_by_user_id)
            VALUES (:worker,:date,:previous_type,:previous_name,:type,:name,:reason,:actor)");
        $auditCalendarDay->execute([
            'worker' => $workerId, 'date' => $calendarDate, 'type' => $calendarEventType, 'name' => $calendarName,
            'previous_type' => $calendarEvent['event_type'] ?? null,
            'previous_name' => $calendarEvent['name'] ?? null,
            'reason' => $reason, 'actor' => $actorId,
        ]);
    }
    if ($calendarEventType === 'non_working') {
        attendance_calendar_save_non_working_double($pdo, $calendarEventId, $holidayDoubleEnabled === '1');
        if ($calendarDate !== $markDate) $clearOverride->execute(['worker' => $workerId, 'date' => $calendarDate]);
    }
    if ($calendarEventType === 'holiday') {
        $saveDouble = $pdo->prepare('INSERT INTO attendance_holiday_double_overrides
            (worker_id, work_date, double_enabled, changed_by_user_id)
            VALUES (:worker, :date, :enabled, :actor)
            ON DUPLICATE KEY UPDATE double_enabled = VALUES(double_enabled),
                changed_by_user_id = VALUES(changed_by_user_id), updated_at = CURRENT_TIMESTAMP');
        $saveDouble->execute(['worker' => $workerId, 'date' => $markDate,
            'enabled' => (int) $holidayDoubleEnabled, 'actor' => $actorId]);
    }
    if ($requestedLaborRegime !== '') attendance_labor_regime_correct($pdo, $workerId, $markDate, $requestedLaborRegime, $laborReason, $actorId);
    if ($dailyProjectChanged) {
        try {
            $previousDaily = $pdo->prepare('SELECT project_id FROM attendance_daily_project_overrides WHERE worker_id=? AND work_date=? FOR UPDATE');
            $previousDaily->execute([$workerId,$projectViewDate]);
            $previousDailyId = $previousDaily->fetchColumn();
            if ($previousDailyId === false) $previousDailyId = $beforeMarks['entrada']['project_id'] ?? null;
            $projectNameStmt = $pdo->prepare('SELECT name FROM attendance_projects WHERE id=?');
            $projectNameStmt->execute([(int)$previousDailyId]); $previousDailyName=$projectNameStmt->fetchColumn() ?: 'Sin proyecto';
            $projectNameStmt->execute([(int)$dailyProjectId]); $newDailyName=$projectNameStmt->fetchColumn() ?: 'Sin proyecto';
            $dailyProject = $pdo->prepare('INSERT INTO attendance_daily_project_overrides (worker_id, work_date, project_id, updated_by_user_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE project_id=VALUES(project_id), updated_by_user_id=VALUES(updated_by_user_id), updated_at=CURRENT_TIMESTAMP');
            $dailyProject->execute([$workerId, $projectViewDate, $dailyProjectId ?: null, $actorId]);
            attendance_change_log($pdo,(int)$workerId,$projectViewDate,$actorId,'Proyecto',(string)$previousDailyName,(string)$newDailyName);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') throw new DomainException('Para guardar el proyecto por fecha, instale attendance_daily_project_overrides.sql.');
            throw $error;
        }
    }
    $changedFields = [];
    foreach (['entrada' => $entrySavedId, 'salida' => $exitSavedId] as $type => $savedId) {
        if (!$savedId) continue;
        $afterStmt = $pdo->prepare('SELECT mark_time, marked_at, location_id, schedule_id, project_id FROM attendance_marks WHERE worker_id=? AND id=?');
        $afterStmt->execute([$workerId, $savedId]);
        $after = $afterStmt->fetch();
        $before = $beforeMarks[$type] ?? null;
        if (!$before || !$after) continue;
        if ($before['mark_time'] !== $after['mark_time']) $changedFields[] = $type === 'entrada' ? 'entry_time' : 'exit_time';
        if ((int) $before['location_id'] !== (int) $after['location_id']) $changedFields[] = $type === 'entrada' ? 'entry_location' : 'exit_location';
        if ($type === 'salida' && substr((string) $before['marked_at'], 0, 10) !== substr((string) $after['marked_at'], 0, 10)) $changedFields[] = 'exit_date';
        if ((int) $before['schedule_id'] !== (int) $after['schedule_id']) $changedFields[] = 'schedule';
        if ((int) $before['project_id'] !== (int) $after['project_id']) $changedFields[] = 'project';
    }
    if ($dailyProjectChanged) $changedFields[] = 'project';
    try {
        $existingHighlight = $pdo->prepare('SELECT fields_json FROM attendance_manual_field_highlights WHERE worker_id=? AND work_date=? AND entry_mark_id=? FOR UPDATE');
        $existingHighlight->execute([$workerId, $projectViewDate, (int) $entrySavedId]);
        $existingFields = json_decode((string) ($existingHighlight->fetchColumn() ?: '[]'), true);
        $changedFields = array_merge(is_array($existingFields) ? $existingFields : [], $changedFields);
        $highlight = $pdo->prepare('INSERT INTO attendance_manual_field_highlights (worker_id,work_date,entry_mark_id,exit_mark_id,fields_json) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE entry_mark_id=VALUES(entry_mark_id),exit_mark_id=VALUES(exit_mark_id),fields_json=VALUES(fields_json),updated_at=CURRENT_TIMESTAMP');
        $highlight->execute([$workerId,$projectViewDate,(int) $entrySavedId,(int) $exitSavedId,json_encode(array_values(array_unique($changedFields)), JSON_THROW_ON_ERROR)]);
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
    attendance_segments_assert_chronology($pdo, $workerId, $markDate);
    $pdo->commit();
    manual_response(['ok' => true, 'message' => $attendanceResult === 'feriado'
        ? 'El feriado y sus marcaciones fueron guardados y auditados correctamente.'
        : ($calendarEventType === 'holiday'
            ? 'El feriado y la asistencia fueron guardados y auditados correctamente.'
            : 'La asistencia fue corregida y auditada correctamente.')]);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($error instanceof DomainException) manual_response(['ok' => false, 'message' => $error->getMessage()], 409);
    error_log('Error al guardar corrección de asistencia: ' . $error->getMessage());
    manual_response(['ok' => false, 'message' => 'No se pudo guardar la corrección. Revise el registro de errores del servidor.'], 500);
}
