<?php
declare(strict_types=1);

require_once __DIR__ . '/attendance_work_segments.php';
require_once __DIR__ . '/attendance_report_closure.php';

/** Agrega una pareja administrativa posterior a los tramos existentes, dentro de una transacción. */
function attendance_manual_add_segment(PDO $pdo, array $input, ?int $actorId, string $actorName): array
{
    if (!$pdo->inTransaction()) throw new LogicException('El nuevo tramo requiere una transacción.');
    $workerId = (int) ($input['worker_id'] ?? 0);
    $workDate = trim((string) ($input['work_date'] ?? ''));
    $entryTime = trim((string) ($input['entry_time'] ?? ''));
    $exitTime = trim((string) ($input['exit_time'] ?? ''));
    $exitNextDay = (string) ($input['exit_next_day'] ?? '0') === '1';
    $scheduleId = (int) ($input['schedule_id'] ?? 0);
    $entryLocationId = (int) ($input['entry_location_id'] ?? 0);
    $exitLocationId = (int) ($input['exit_location_id'] ?? 0);
    $projectId = (int) ($input['project_id'] ?? 0);
    $reason = trim((string) ($input['reason'] ?? ''));
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $workDate);
    if ($workerId <= 0 || !$parsed || $parsed->format('Y-m-d') !== $workDate || $workDate > date('Y-m-d')) {
        throw new DomainException('Seleccione un trabajador y una fecha válida, hasta hoy.');
    }
    foreach ([$entryTime, $exitTime] as $time) {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new DomainException('Ingrese horas de entrada y salida válidas.');
        }
    }
    if ($scheduleId <= 0 || $entryLocationId <= 0 || $exitLocationId <= 0 || $projectId < 0) {
        throw new DomainException('Seleccione horario, lugares y proyecto válidos.');
    }
    if ($reason === '' || mb_strlen($reason) > 500) {
        throw new DomainException('Indique un motivo de hasta 500 caracteres.');
    }
    $exitDate = $exitNextDay ? $parsed->modify('+1 day')->format('Y-m-d') : $workDate;
    $entryAt = $workDate . ' ' . $entryTime . ':00';
    $exitAt = $exitDate . ' ' . $exitTime . ':00';
    if ($exitAt <= $entryAt) throw new DomainException('La salida debe ser posterior a la entrada.');
    if ($exitAt > date('Y-m-d H:i:s')) throw new DomainException('La salida no puede ser futura.');
    if (!attendance_segments_schema_available($pdo)) throw new DomainException('Falta instalar las tablas de tramos de asistencia.');

    $lock = $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE');
    $lock->execute([$workerId]);
    if (!$lock->fetchColumn()) throw new DomainException('El trabajador ya no existe.');
    $override = $pdo->prepare("SELECT 1 FROM attendance_manual_day_overrides
        WHERE worker_id=? AND mark_date=? AND attendance_status='falta' LIMIT 1");
    $override->execute([$workerId, $workDate]);
    if ($override->fetchColumn()) throw new DomainException('Primero corrija la falta administrativa de esta fecha.');

    $schedule = $pdo->prepare('SELECT d.entry_time,d.entry_start,d.exit_time,d.exit_start,d.tolerance_minutes
        FROM attendance_schedules s JOIN attendance_schedule_days d ON d.schedule_id=s.id
        WHERE s.id=? AND s.status=1 AND d.day_of_week=? AND d.status=1 LIMIT 1');
    $schedule->execute([$scheduleId, (int) $parsed->format('N')]);
    $day = $schedule->fetch(PDO::FETCH_ASSOC);
    if (!$day) throw new DomainException('El horario no está activo o no tiene esta fecha configurada.');
    $location = $pdo->prepare('SELECT id FROM attendance_locations WHERE id=? AND status=1 LIMIT 1');
    foreach ([$entryLocationId, $exitLocationId] as $locationId) {
        $location->execute([$locationId]);
        if (!$location->fetchColumn()) throw new DomainException('Seleccione lugares de marcación activos.');
    }
    if ($projectId > 0) {
        $project = $pdo->prepare('SELECT id FROM attendance_projects WHERE id=? AND status=1 LIMIT 1');
        $project->execute([$projectId]);
        if (!$project->fetchColumn()) throw new DomainException('Seleccione un proyecto activo.');
    }

    $import = attendance_segments_import_legacy_day($pdo, $workerId, $workDate);
    if ($import['issues']) throw new DomainException('Las marcaciones existentes requieren revisión antes de agregar otro tramo.');
    $last = $pdo->prepare('SELECT s.exit_mark_id,x.marked_at AS exit_at,e.assignment_id,e.program_id
        FROM attendance_work_segments s
        JOIN attendance_marks e ON e.id=s.entry_mark_id
        LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id
        WHERE s.worker_id=? AND s.work_date=? ORDER BY e.marked_at DESC,e.id DESC LIMIT 1 FOR UPDATE');
    $last->execute([$workerId, $workDate]);
    $previous = $last->fetch(PDO::FETCH_ASSOC);
    if (!$previous || !$previous['exit_mark_id']) {
        throw new DomainException('Para agregar otro tramo, primero debe existir una entrada y salida cerradas.');
    }
    if ($entryAt <= (string) $previous['exit_at']) {
        throw new DomainException('La nueva entrada debe ser posterior a la última salida.');
    }
    $assignment = $pdo->prepare('SELECT id FROM attendance_assignments WHERE id=? AND worker_id=? LIMIT 1');
    $assignment->execute([(int) $previous['assignment_id'], $workerId]);
    if (!$assignment->fetchColumn()) throw new DomainException('La asignación original ya no está disponible.');

    attendance_report_reopen_for_correction($pdo, $workerId, $workDate, $exitDate, $reason, $actorId);
    $officialEntry = substr((string) ($day['entry_time'] ?: $day['entry_start']), 0, 5);
    $officialExit = substr((string) ($day['exit_time'] ?: $day['exit_start']), 0, 5);
    $scheduledExitDate = $officialExit <= $officialEntry ? $parsed->modify('+1 day')->format('Y-m-d') : $workDate;
    $exitStatus = $exitAt >= $scheduledExitDate . ' ' . $officialExit . ':00'
        ? 'salida_valida' : 'salida_anticipada';
    $note = 'Tramo administrativo por ' . trim($actorName) . ': ' . $reason;
    $insert = $pdo->prepare("INSERT INTO attendance_marks
        (assignment_id,program_id,worker_id,location_id,schedule_id,project_id,mark_type,mark_date,mark_time,marked_at,
         latitude,longitude,accuracy_meters,address,distance_meters,within_radius,schedule_status,location_status,final_status,photo_path,evidence_path,observations)
        VALUES (:assignment,:program,:worker,:location,:schedule,:project,:type,:date,:time,:marked,
         0,0,0,'Registro manual administrativo',0,0,:status,'ajuste_manual',:status_final,NULL,NULL,:note)");
    $audit = $pdo->prepare('INSERT INTO attendance_manual_adjustments
        (attendance_mark_id,worker_id,mark_date,mark_type,previous_time,new_time,previous_location_id,new_location_id,
         previous_status,new_status,reason,adjusted_by_user_id)
        VALUES (?,?,?, ?,NULL,?,NULL,?,NULL,?,?,?)');
    $ids = [];
    foreach ([
        ['entrada', $entryTime . ':00', $entryAt, $entryLocationId, 'puntual'],
        ['salida', $exitTime . ':00', $exitAt, $exitLocationId, $exitStatus],
    ] as [$type, $time, $markedAt, $locationId, $status]) {
        $insert->execute([
            'assignment' => (int) $previous['assignment_id'], 'program' => $previous['program_id'],
            'worker' => $workerId, 'location' => $locationId, 'schedule' => $scheduleId,
            'project' => $projectId ?: null, 'type' => $type, 'date' => $workDate,
            'time' => $time, 'marked' => $markedAt, 'status' => $status,
            'status_final' => $status, 'note' => $note,
        ]);
        $markId = (int) $pdo->lastInsertId();
        $audit->execute([$markId, $workerId, $workDate, $type, $time, $locationId,
            $status, $reason, $actorId]);
        $ids[$type] = $markId;
        attendance_segments_attach($pdo, $markId, $type === 'entrada' ? 'entry' : 'exit',
            $type === 'salida' ? $ids['entrada'] : null, $workDate < date('Y-m-d'));
    }
    attendance_segments_assert_chronology($pdo, $workerId, $workDate);
    return ['entry_mark_id' => $ids['entrada'], 'exit_mark_id' => $ids['salida']];
}
