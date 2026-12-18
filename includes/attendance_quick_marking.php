<?php
declare(strict_types=1);

require_once __DIR__ . '/attendance_work_segments.php';
require_once __DIR__ . '/attendance_overnight.php';
require_once __DIR__ . '/attendance_location_access.php';
require_once __DIR__ . '/attendance_labor_cycle.php';
require_once __DIR__ . '/attendance_report_closure.php';

function attendance_quick_segments_ready(PDO $pdo): bool
{
    if (!attendance_segments_schema_available($pdo)) return false;
    return (bool) $pdo->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='attendance_work_segments' AND COLUMN_NAME='capture_mode'")->fetchColumn();
}

/** Lectura sin escrituras: apertura actual, historial del día y versión del estado. */
function attendance_quick_state(PDO $pdo, int $workerId, DateTimeImmutable $now): array
{
    $today = $now->format('Y-m-d');
    $workDate = $today;
    $live = $pdo->prepare("SELECT s.entry_mark_id,s.work_date FROM attendance_work_segments s
        WHERE s.worker_id=? AND s.capture_mode='live' AND s.exit_mark_id IS NULL
        ORDER BY s.work_date DESC,s.entry_mark_id DESC LIMIT 1");
    $live->execute([$workerId]);
    $liveOpen = $live->fetch(PDO::FETCH_ASSOC);
    if ($liveOpen) {
        $workDate = (string) $liveOpen['work_date'];
    } else {
        $overnight = attendance_overnight_context($pdo, $workerId, $now);
        if ($overnight) $workDate = $overnight['work_date'];
    }
    $read = $pdo->prepare('SELECT id,worker_id,mark_date,mark_type,mark_time,marked_at,location_id,schedule_id,project_id
        FROM attendance_marks WHERE worker_id=? AND mark_date=? ORDER BY marked_at,id');
    $read->execute([$workerId, $workDate]);
    $marks = $read->fetchAll(PDO::FETCH_ASSOC);
    $plan = attendance_segments_ignore_linked_location_repetitions($pdo, attendance_segments_plan_legacy($marks));
    $lastSegment = $plan['segments'] ? $plan['segments'][array_key_last($plan['segments'])] : null;
    $open = $lastSegment && $lastSegment['exit_mark_id'] === null ? $lastSegment : null;
    // Una corrección administrativa puede haber cerrado el tramo sin vínculos aún.
    if (!$open && $workDate !== $today && $liveOpen) {
        $read->execute([$workerId, $today]);
        $marks = $read->fetchAll(PDO::FETCH_ASSOC);
        $workDate = $today;
        $plan = attendance_segments_ignore_linked_location_repetitions($pdo, attendance_segments_plan_legacy($marks));
        $lastSegment = $plan['segments'] ? $plan['segments'][array_key_last($plan['segments'])] : null;
        $open = $lastSegment && $lastSegment['exit_mark_id'] === null ? $lastSegment : null;
    }
    $version = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM attendance_marks WHERE worker_id=?');
    $version->execute([$workerId]);
    $lastId = (int) $version->fetchColumn();
    $latest = $marks ? $marks[array_key_last($marks)] : null;
    return ['marks' => $marks, 'work_date' => $workDate, 'open_segment' => $open,
        'open_entry_mark_id' => $open['entry_mark_id'] ?? null,
        'has_open_segment' => $open !== null,
        'can_close_previous_segment' => $open !== null && $workDate < $today && !$plan['issues'],
        'completed_segments' => count(array_filter($plan['segments'], static fn(array $s): bool => $s['exit_mark_id'] !== null)),
        'has_entry' => (bool) $plan['segments'], 'has_exit' => (bool) ($lastSegment && $lastSegment['exit_mark_id'] !== null),
        'last_mark' => $latest, 'issues' => $plan['issues'],
        'state_token' => hash('sha256', json_encode([$workerId, $lastId, $workDate, $marks], JSON_THROW_ON_ERROR))];
}

/**
 * Guardado común probado sin HTTP. El endpoint autoriza usuario/CSRF y valida foto.
 * La hora viene del servidor; no se acepta una fecha/hora enviada por el navegador.
 * El callback escribe la foto solo después de validar estado, lugar y horario.
 */
function attendance_quick_save(PDO $pdo, array $input, DateTimeImmutable $now, callable $photoWriter, ?int $actorId): array
{
    if (!attendance_quick_segments_ready($pdo)) throw new DomainException('Falta instalar database/attendance_work_segments.sql y attendance_work_segments_live.sql.');
    $workerId = (int) ($input['worker_id'] ?? 0);
    $kind = (string) ($input['event_kind'] ?? '');
    $type = (string) ($input['mark_type'] ?? '');
    $locationId = (int) ($input['location_id'] ?? 0);
    $scheduleId = (int) ($input['schedule_id'] ?? 0);
    $projectId = (int) ($input['project_id'] ?? 0);
    $regime = (string) ($input['labor_regime'] ?? 'regular');
    $latitude = filter_var($input['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($input['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
    $accuracy = filter_var($input['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($workerId <= 0 || min($locationId, $scheduleId, $projectId) <= 0
        || !in_array($kind, ['entry', 'movement', 'exit'], true)
        || $type !== ($kind === 'exit' ? 'salida' : 'entrada')
        || !in_array($regime, ['regular', '21x7'], true)) throw new DomainException('La solicitud de marcación no es válida. Actualice la página.');
    if ($latitude === false || $longitude === false || $accuracy === false || !is_finite($latitude) || !is_finite($longitude)
        || !is_finite($accuracy) || abs($latitude) > 90 || abs($longitude) > 180 || $accuracy <= 0) throw new DomainException('Ubicación GPS no válida.');
    $owned = !$pdo->inTransaction();
    if ($owned) $pdo->beginTransaction(); else $pdo->exec('SAVEPOINT quick_mark_save');
    try {
        $worker = $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE');
        $worker->execute([$workerId]);
        if (!$worker->fetchColumn()) throw new DomainException('El trabajador no existe.');
        $state = attendance_quick_state($pdo, $workerId, $now);
        if (!hash_equals($state['state_token'], (string) ($input['state_token'] ?? ''))) throw new DomainException('Las marcaciones cambiaron. Se actualizará la pantalla; revise el estado antes de marcar nuevamente.');
        if ($state['issues']) throw new DomainException('Hay una secuencia de marcaciones pendiente de revisión administrativa.');
        $open = $state['open_segment'];
        if ($kind === 'entry' && $open) throw new DomainException('Ya hay una entrada abierta. Marque salida o cambie de lugar.');
        if ($kind !== 'entry' && (!$open || (int) ($input['entry_mark_id'] ?? 0) !== $open['entry_mark_id'])) throw new DomainException('No hay un tramo abierto que corresponda a esta marcación.');
        $workDate = $open ? $state['work_date'] : $now->format('Y-m-d');
        $last = $state['last_mark'];
        $markedAt = $now;
        if (array_key_exists('segment_exit_time', $input)) {
            if ($kind !== 'exit' || !$state['can_close_previous_segment']) {
                throw new DomainException('Solo puede indicar la hora de salida de un tramo abierto de una fecha anterior.');
            }
            $exitTime = $input['segment_exit_time'];
            $today = $now->format('Y-m-d');
            if (($input['segment_exit_date'] ?? null) !== $today) {
                throw new DomainException('La fecha cambió. Vuelva a abrir el formulario de salida.');
            }
            if (!is_string($exitTime) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $exitTime)) {
                throw new DomainException('Ingrese una hora válida en formato HH:MM.');
            }
            $markedAt = new DateTimeImmutable($today . ' ' . $exitTime . ':00', $now->getTimezone());
            if ($markedAt > $now) throw new DomainException('La hora de salida no puede ser futura.');
            if ($markedAt->format('Y-m-d H:i:s') <= $last['marked_at']) {
                throw new DomainException('La salida debe ser posterior a la última marcación del tramo.');
            }
        }
        if ($open && $kind === 'movement' && (int) $last['location_id'] === $locationId) throw new DomainException('Ya se encuentra en este lugar. Seleccione un lugar diferente.');
        if ($open && $kind === 'exit' && ((int) $last['location_id'] !== $locationId || (int) $last['schedule_id'] !== $scheduleId
            || (int) $last['project_id'] !== $projectId)) throw new DomainException('Para marcar salida conserve el lugar, horario y cliente actuales del tramo.');
        if ($open && $workDate !== $now->format('Y-m-d') && (int) $last['schedule_id'] !== $scheduleId) throw new DomainException('Conserve el horario de la entrada para continuar el tramo nocturno.');
        // Un cierre nocturno puede afectar ambos meses; comprobar todo el intervalo.
        attendance_report_assert_range_editable($workerId, $workDate, $now->format('Y-m-d'), $pdo, true);
        if (!attendance_worker_can_use_location($pdo, $workerId, $locationId, $workDate)) throw new DomainException('Este lugar de marcación no está habilitado para el trabajador seleccionado.');
        $catalog = $pdo->prepare('SELECT l.name AS location_name,l.latitude,l.longitude,l.radius_meters,p.name AS project_name
            FROM attendance_locations l JOIN attendance_schedules s ON s.id=? AND s.status=1
            JOIN attendance_projects p ON p.id=? AND p.status=1 WHERE l.id=? AND l.status=1');
        $catalog->execute([$scheduleId, $projectId, $locationId]);
        $selected = $catalog->fetch(PDO::FETCH_ASSOC);
        if (!$selected) throw new DomainException('Alguna de las opciones seleccionadas ya no está disponible.');
        $distance = attendance_quick_distance($latitude, $longitude, (float) $selected['latitude'], (float) $selected['longitude']);
        if ($distance > (float) $selected['radius_meters']) throw new DomainException('Está fuera del área de ' . $selected['location_name'] . '. Distancia actual: ' . number_format($distance, 2) . ' m; radio permitido: ' . (int) $selected['radius_meters'] . ' m.');
        $cycleHistory = attendance_labor_cycle_history($pdo, [$workerId], $workDate);
        $cycle = attendance_labor_cycle_state($cycleHistory[$workerId] ?? [], $workDate);
        $day = $pdo->prepare('SELECT * FROM attendance_schedule_days WHERE schedule_id=? AND day_of_week=? AND status=1 LIMIT 1');
        $day->execute([$scheduleId, (int) (new DateTimeImmutable($workDate))->format('N')]);
        $scheduleDay = $day->fetch(PDO::FETCH_ASSOC);
        if (!$scheduleDay && !($regime === '21x7' && (($cycle['cycle']['rest'] ?? false) || ($cycle['cycle']['transition'] ?? false)))) throw new DomainException('El horario seleccionado no tiene una jornada configurada para esta fecha.');
        $timestamp = $now->getTimestamp();
        if ($type === 'entrada' && !empty($scheduleDay['entry_start'])) {
            $available = new DateTimeImmutable($workDate . ' ' . $scheduleDay['entry_start'], $now->getTimezone());
            $official = $scheduleDay['entry_time'] ?? $scheduleDay['entry_end'] ?? $scheduleDay['entry_start'];
            if ($scheduleDay['entry_start'] > $official) $available = $available->modify('-1 day');
            if ($now < $available) throw new DomainException('Este horario permite marcar entrada desde las ' . $available->format('H:i') . '.');
        }
        $status = $type === 'entrada' ? 'puntual' : 'salida_valida';
        if ($scheduleDay) {
            if ($type === 'entrada') {
                $limit = new DateTimeImmutable($workDate . ' ' . ($scheduleDay['entry_end'] ?? $scheduleDay['entry_time']), $now->getTimezone());
                $status = $timestamp <= $limit->getTimestamp() ? 'puntual' : 'tardanza';
            } else {
                $exitTime = $scheduleDay['exit_time'] ?? $scheduleDay['exit_start'];
                $limit = new DateTimeImmutable($workDate . ' ' . $exitTime, $now->getTimezone());
                if ($exitTime <= ($scheduleDay['entry_time'] ?? $scheduleDay['entry_start'])) $limit = $limit->modify('+1 day');
                $status = $markedAt >= $limit ? 'salida_valida' : 'salida_anticipada';
            }
        }
        // Reconstruir solo el día pertinente antes de agregar una nueva marca.
        $import = attendance_segments_import_legacy_day($pdo, $workerId, $workDate);
        if (!$import['imported']) throw new DomainException('Las marcaciones históricas de esta fecha requieren revisión.');
        // Reparar vínculos de cierres administrativos en otras fechas, si los hay.
        if (!$open) {
            $stale = $pdo->prepare("SELECT DISTINCT work_date FROM attendance_work_segments WHERE worker_id=? AND capture_mode='live' AND exit_mark_id IS NULL");
            $stale->execute([$workerId]);
            foreach ($stale->fetchAll(PDO::FETCH_COLUMN) as $date) {
                if ($date !== $workDate) attendance_segments_import_legacy_day($pdo, $workerId, $date);
            }
        }
        $assignment = $pdo->prepare('SELECT id FROM attendance_assignments WHERE worker_id=? AND location_id=? AND schedule_id=?
            AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?) ORDER BY status DESC,id DESC LIMIT 1');
        $assignment->execute([$workerId, $locationId, $scheduleId, $workDate, $workDate]);
        $assignmentId = (int) $assignment->fetchColumn();
        if (!$assignmentId) {
            $pdo->prepare('INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,activity,instructions,valid_from,valid_until,status,created_by_user_id)
                VALUES(?,?,?,?,?,?,?,0,?)')->execute([$workerId, $locationId, $scheduleId, $selected['project_name'], 'Registro generado desde marcación directa.', $workDate, $workDate, $actorId]);
            $assignmentId = (int) $pdo->lastInsertId();
        }
        $daily = $pdo->prepare('SELECT regime FROM attendance_labor_regimes WHERE worker_id=? AND work_date=? FOR UPDATE');
        $daily->execute([$workerId, $workDate]);
        $savedRegime = $daily->fetchColumn();
        if ($savedRegime === false) {
            $pdo->prepare('INSERT INTO attendance_labor_regimes(worker_id,work_date,regime,selected_by_user_id) VALUES(?,?,?,?)')->execute([$workerId, $workDate, $regime, $actorId]);
        } elseif ($savedRegime !== $regime) throw new DomainException('El régimen laboral de esta fecha ya está registrado. Actualice la página.');
        $photo = $photoWriter();
        $insert = $pdo->prepare("INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,mark_type,mark_date,mark_time,marked_at,
            latitude,longitude,accuracy_meters,address,distance_meters,within_radius,schedule_status,location_status,final_status,photo_path,observations)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,'dentro_del_radio',?,?,?)");
        $insert->execute([$assignmentId, $workerId, $locationId, $scheduleId, $projectId, $type, $workDate, $markedAt->format('H:i:s'), $markedAt->format('Y-m-d H:i:s'),
            $latitude, $longitude, $accuracy, trim((string) ($input['address'] ?? '')) ?: null, round($distance, 2), $status, $status, $photo, trim((string) ($input['observations'] ?? '')) ?: null]);
        $markId = (int) $pdo->lastInsertId();
        $entryId = attendance_segments_attach($pdo, $markId, $kind, $open['entry_mark_id'] ?? null);
        $pdo->prepare('DELETE FROM attendance_manual_day_overrides WHERE worker_id=? AND mark_date=?')->execute([$workerId, $workDate]);
        if ($owned) $pdo->commit(); else $pdo->exec('RELEASE SAVEPOINT quick_mark_save');
        return ['ok' => true, 'mark_id' => $markId, 'entry_mark_id' => $entryId, 'event_kind' => $kind, 'status' => $status,
            'message' => $kind === 'exit' ? 'Salida registrada. Puede registrar otra entrada cuando vuelva a trabajar.'
                : ($kind === 'movement' ? 'Cambio de lugar registrado en ' . $selected['location_name'] . '.' : 'Entrada registrada en ' . $selected['location_name'] . '.')];
    } catch (Throwable $e) {
        if ($owned && $pdo->inTransaction()) $pdo->rollBack();
        elseif (!$owned && $pdo->inTransaction()) { $pdo->exec('ROLLBACK TO SAVEPOINT quick_mark_save'); $pdo->exec('RELEASE SAVEPOINT quick_mark_save'); }
        throw $e;
    }
}

function attendance_quick_distance(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
    return 6371000 * 2 * atan2(sqrt(min(1, $a)), sqrt(max(0, 1 - $a)));
}
