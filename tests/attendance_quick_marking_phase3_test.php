<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_quick_marking.php';

$pdo = db();
if (!attendance_quick_segments_ready($pdo)) {
    throw new RuntimeException('Instale las dos migraciones de tramos antes de ejecutar esta prueba.');
}

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$reject = static function (callable $action, string $message) use ($check): void {
    try { $action(); } catch (DomainException $error) { $check(true, $message); return; }
    throw new RuntimeException($message);
};
$tz = new DateTimeZone('America/Lima');
$token = 'PHASE3_' . bin2hex(random_bytes(6));
$photos = 0;
$photoWriter = static function () use (&$photos, $token): string {
    $photos++;
    return 'fixture/' . $token . '_' . $photos . '.jpg';
};

$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $worker = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_locations(name,latitude,longitude,radius_meters,personnel_access_configured,personnel_access_mode)
        VALUES(?,0,0,200,1,'all')")->execute([$token . '_A']);
    $placeA = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_locations(name,latitude,longitude,radius_meters,personnel_access_configured,personnel_access_mode)
        VALUES(?,0,0,200,1,'all')")->execute([$token . '_B']);
    $placeB = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token]);
    $schedule = (int) $pdo->lastInsertId();
    foreach ([1, 2] as $weekday) {
        $pdo->prepare('INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,exit_time,exit_start,status)
            VALUES(?,?,?,?,?,?,?,1)')
            ->execute([$schedule, $weekday, '08:00:00', '00:00:00', '08:15:00', '17:30:00', '17:30:00']);
    }
    $pdo->prepare('INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,exit_time,exit_start,status)
        VALUES(?,?,?,?,?,?,?,1)')
        ->execute([$schedule, 4, '19:00:00', '18:00:00', '19:15:00', '07:00:00', '07:00:00']);
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();

    $input = static function (array $state, string $kind, int $location) use ($worker, $schedule, $project): array {
        return ['worker_id' => $worker, 'event_kind' => $kind, 'mark_type' => $kind === 'exit' ? 'salida' : 'entrada',
            'entry_mark_id' => $state['open_entry_mark_id'], 'state_token' => $state['state_token'],
            'location_id' => $location, 'schedule_id' => $schedule, 'project_id' => $project,
            'labor_regime' => 'regular', 'latitude' => '0.0', 'longitude' => '0.0', 'accuracy' => '5'];
    };
    $at = static fn(string $stamp): DateTimeImmutable => new DateTimeImmutable($stamp, $tz);
    $mark = static function (string $stamp, string $kind, int $location) use ($pdo, $worker, $input, $photoWriter, $at): array {
        $now = $at($stamp);
        $state = attendance_quick_state($pdo, $worker, $now);
        return attendance_quick_save($pdo, $input($state, $kind, $location), $now, $photoWriter, null);
    };

    $morning = $mark('2026-11-30 08:00:00', 'entry', $placeA);
    $check($morning['event_kind'] === 'entry', 'La primera entrada debe abrir un tramo.');
    $state = attendance_quick_state($pdo, $worker, $at('2026-11-30 08:01:00'));
    $check($state['has_open_segment'] && $state['open_entry_mark_id'] === $morning['mark_id'], 'La primera entrada debe seguir abierta.');
    $reject(static fn() => attendance_quick_save($pdo, $input($state, 'exit', $placeB), $at('2026-11-30 08:01:30'), $photoWriter, null),
        'La salida debe conservar el lugar actual del tramo.');
    $reject(static fn() => attendance_quick_save($pdo, $input($state, 'movement', $placeA), $at('2026-11-30 08:01:40'), $photoWriter, null),
        'No se admite un cambio al mismo lugar.');
    $reject(static fn() => attendance_quick_save($pdo, $input($state, 'entry', $placeA), $at('2026-11-30 08:02:00'), $photoWriter, null),
        'No se permite duplicar una entrada dentro de un tramo abierto.');
    $move = $mark('2026-11-30 09:00:00', 'movement', $placeB);
    $check($move['entry_mark_id'] === $morning['mark_id'], 'El cambio de lugar debe permanecer en el mismo tramo.');
    $firstExit = $mark('2026-11-30 11:00:00', 'exit', $placeB);
    $check($firstExit['entry_mark_id'] === $morning['mark_id'], 'La salida debe cerrar la primera entrada.');
    $closed = attendance_quick_state($pdo, $worker, $at('2026-11-30 11:01:00'));
    $check(!$closed['has_open_segment'] && $closed['completed_segments'] === 1, 'Después de salir debe poder abrirse un nuevo tramo.');
    $reject(static fn() => attendance_quick_save($pdo, $input($closed, 'exit', $placeB), $at('2026-11-30 11:02:00'), $photoWriter, null),
        'No se puede cerrar dos veces el mismo tramo.');
    $return = $mark('2026-11-30 15:00:00', 'entry', $placeB);
    $check($return['entry_mark_id'] !== $morning['entry_mark_id'], 'El reingreso en el mismo lugar debe abrir otro tramo.');
    $stale = $input($closed, 'entry', $placeB);
    $reject(static fn() => attendance_quick_save($pdo, $stale, $at('2026-11-30 15:00:01'), $photoWriter, null),
        'Una segunda solicitud con estado anterior no debe duplicar la marcación.');
    $mark('2026-11-30 18:00:00', 'exit', $placeB);
    $overtime = $mark('2026-11-30 19:00:00', 'entry', $placeB);
    $check($overtime['event_kind'] === 'entry', 'Completar las horas base no debe impedir otra entrada.');
    $mark('2026-11-30 20:00:00', 'exit', $placeB);
    $state = attendance_quick_state($pdo, $worker, $at('2026-11-30 20:01:00'));
    $check($state['completed_segments'] === 3 && !$state['issues'], 'Debe conservar tres tramos completos, sin mezclar movimientos.');

    $night = $mark('2026-12-01 19:00:00', 'entry', $placeA);
    $overnight = attendance_quick_state($pdo, $worker, $at('2026-12-02 07:00:00'));
    $check($overnight['has_open_segment'] && $overnight['work_date'] === '2026-12-01'
        && $overnight['open_entry_mark_id'] === $night['mark_id'], 'El tramo nocturno debe conservar su fecha de origen.');
    $nightExit = $mark('2026-12-02 07:00:00', 'exit', $placeA);
    $check($nightExit['entry_mark_id'] === $night['mark_id'], 'La salida nocturna debe cerrar la entrada del día anterior.');
    $rows = attendance_segments_marks_between($pdo, $worker, '2026-11-30', '2026-12-01');
    $check(count($rows) === 9 && $rows[1]['event_kind'] === 'movement', 'Los vínculos y evidencias de todos los tramos deben persistir.');
    $check($photos === 9, 'Las solicitudes rechazadas no deben escribir fotografías.');

    // Historial nocturno anterior a esta fase: una salida previa no oculta un reingreso abierto.
    $assignment = (int) $pdo->query('SELECT id FROM attendance_assignments WHERE worker_id=' . $worker . ' LIMIT 1')->fetchColumn();
    $legacyInsert = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES(?,?,?,?,?,?,?,?,?,0,0,5,?)');
    foreach ([['entrada', '19:00:00'], ['salida', '21:00:00'], ['entrada', '23:00:00']] as [$type, $time]) {
        $legacyInsert->execute([$assignment, $worker, $placeA, $schedule, $project, $type, '2026-12-03', $time,
            '2026-12-03 ' . $time, 'fixture/' . $token . '.jpg']);
    }
    $legacyOvernight = attendance_quick_state($pdo, $worker, $at('2026-12-04 01:00:00'));
    $check($legacyOvernight['work_date'] === '2026-12-03' && $legacyOvernight['has_open_segment']
        && $legacyOvernight['completed_segments'] === 1, 'Una salida histórica no debe esconder el reingreso nocturno abierto.');
    $legacyExit = $mark('2026-12-04 01:00:00', 'exit', $placeA);
    $check($legacyExit['entry_mark_id'] === $legacyOvernight['open_entry_mark_id'],
        'El reingreso nocturno histórico debe poder cerrarse sin alterar la primera salida.');

    $previousEntry = $mark('2026-12-07 19:00:00', 'entry', $placeA);
    $sameDay = $at('2026-12-07 19:10:00');
    $sameDayState = attendance_quick_state($pdo, $worker, $sameDay);
    $check(!$sameDayState['can_close_previous_segment'], 'El botón adicional no corresponde a un tramo iniciado hoy.');
    $sameDayExit = $input($sameDayState, 'exit', $placeA) + [
        'segment_exit_date' => '2026-12-07', 'segment_exit_time' => '19:05',
    ];
    $reject(static fn() => attendance_quick_save($pdo, $sameDayExit, $sameDay, $photoWriter, null),
        'El servidor debe rechazar la hora editable en un tramo del mismo día.');

    $mark('2026-12-08 06:00:00', 'movement', $placeB);
    $nextDay = $at('2026-12-08 08:00:00');
    $previousState = attendance_quick_state($pdo, $worker, $nextDay);
    $check($previousState['can_close_previous_segment'], 'Una entrada pendiente de ayer habilita el cierre con hora editable.');
    $exitInput = $input($previousState, 'exit', $placeB) + ['segment_exit_date' => '2026-12-08'];
    foreach (['05:59', '06:00', '08:01', '24:00'] as $invalidTime) {
        $reject(static fn() => attendance_quick_save($pdo, $exitInput + ['segment_exit_time' => $invalidTime], $nextDay, $photoWriter, null),
            'Debe rechazarse una salida inválida o fuera de la secuencia.');
    }
    $editableExit = attendance_quick_save($pdo, $exitInput + ['segment_exit_time' => '07:15'], $nextDay, $photoWriter, null);
    $exitRow = $pdo->prepare('SELECT mark_date, marked_at FROM attendance_marks WHERE id=?');
    $exitRow->execute([$editableExit['mark_id']]);
    $savedExit = $exitRow->fetch();
    $check($editableExit['entry_mark_id'] === $previousEntry['entry_mark_id']
        && $savedExit['mark_date'] === '2026-12-07' && $savedExit['marked_at'] === '2026-12-08 07:15:00',
        'La hora elegida debe cerrar el tramo original con fecha real del día siguiente.');
    $afterExit = attendance_quick_state($pdo, $worker, $nextDay);
    $check(!$afterExit['has_open_segment'] && !$afterExit['can_close_previous_segment'], 'Al cerrar, la pantalla vuelve al estado de nueva entrada.');
    $newEntry = $mark('2026-12-08 08:01:00', 'entry', $placeB);
    $check($newEntry['entry_mark_id'] !== $previousEntry['entry_mark_id'], 'Registrar marcación abre un tramo independiente.');
} finally {
    $pdo->rollBack();
}
$exists = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$exists->execute([$token]);
$check((int) $exists->fetchColumn() === 0, 'Los datos ficticios deben revertirse completamente.');
echo "Phase 3: {$checks} checks passed. Fictitious database records rolled back; no photo files created.\n";
