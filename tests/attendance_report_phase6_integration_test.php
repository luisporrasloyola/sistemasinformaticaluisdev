<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';
require_once __DIR__ . '/../includes/attendance_report_data.php';
require_once __DIR__ . '/../includes/attendance_report_closure.php';

$pdo = db();
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$token = 'PHASE6_' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $worker = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $place = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token]);
    $schedule = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,
        break_policy,exit_time,exit_start,status) VALUES(?,4,'08:00:00','07:00:00','08:15:00','none','17:30:00','17:30:00',1)")
        ->execute([$schedule]);
    $pdo->prepare("INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,project_id,valid_from,valid_until,status,activity)
        VALUES(?,?,?,?,'2026-12-31','2026-12-31',1,?)")
        ->execute([$worker, $place, $schedule, $project, $token]);
    $assignment = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES(?,?,?,?,?,?,?,?,?,0,0,5,?)');
    $mark = static function (string $type, string $stamp) use ($insert, $pdo, $assignment, $worker, $place, $schedule, $project, $token): int {
        $insert->execute([$assignment, $worker, $place, $schedule, $project, $type,
            '2026-12-31', substr($stamp, 11), $stamp, 'fixture/' . $token . '.jpg']);
        return (int) $pdo->lastInsertId();
    };
    foreach ([
        ['2026-12-31 08:00:00', '2026-12-31 11:00:00'],
        ['2026-12-31 15:00:00', '2026-12-31 18:00:00'],
        ['2026-12-31 20:00:00', '2027-01-01 05:00:00'],
    ] as [$start, $end]) {
        $entry = $mark('entrada', $start);
        attendance_segments_attach($pdo, $entry, 'entry');
        $exit = $mark('salida', $end);
        attendance_segments_attach($pdo, $exit, 'exit', $entry);
    }

    $dec = attendance_report_build('2026-12-31', '2026-12-31', $worker)['individual_rows'][0];
    $jan = attendance_report_build('2027-01-01', '2027-01-01', $worker)['individual_rows'][0];
    $check(count($dec['mark_pairs']) === 3, 'Diciembre debe mostrar las tres parejas.');
    $check(array_column($dec['mark_pairs'], 'entry_time') === ['08:00', '15:00', '20:00']
        && array_column($dec['mark_pairs'], 'exit_time') === ['11:00', '18:00', '05:00'],
        'Las entradas y salidas deben conservar el mismo orden de tramo.');
    $check($dec['worked_minutes'] === 540 && array_sum(array_column($dec['mark_pairs'], 'net_minutes_on_date')) === 540,
        'Diciembre: 10 h brutas hasta medianoche menos una hora de almuerzo.');
    $check($dec['elapsed_minutes'] === 600 && $jan['elapsed_minutes'] === 300,
        'El tiempo bruto corresponde a los tramos de cada fecha antes del almuerzo.');
    $check(array_column($dec['mark_pairs'], 'gross_minutes_on_date') === [180, 180, 240]
        && $jan['mark_pairs'][0]['gross_minutes_on_date'] === 300,
        'Cada tramo muestra su duración bruta correspondiente a cada fecha.');
    $check(count($jan['mark_pairs']) === 1 && $jan['mark_pairs'][0]['starts_previous_day']
        && $jan['worked_minutes'] === 300 && $jan['mark_pairs'][0]['net_minutes_on_date'] === 300,
        'Enero: 5 h brutas sin descuento al no alcanzar el umbral diario.');
    $check($dec['mark_pairs'][2]['ends_next_day'], 'La salida que cruza de año debe marcarse como día siguiente.');
    attendance_segments_assert_chronology($pdo, $worker, '2026-12-31');
    $check(true, 'Los tres tramos originales no se superponen.');
    $secondEntryId = (int) $dec['mark_pairs'][1]['entry_mark_id'];
    $pdo->prepare("UPDATE attendance_marks SET marked_at='2026-12-31 10:00:00',mark_time='10:00:00' WHERE id=?")
        ->execute([$secondEntryId]);
    $overlapRejected = false;
    try {
        attendance_segments_assert_chronology($pdo, $worker, '2026-12-31');
    } catch (DomainException) {
        $overlapRejected = true;
    }
    $check($overlapRejected, 'Una corrección no debe superponer dos tramos.');
    $pdo->prepare("UPDATE attendance_marks SET marked_at='2026-12-31 15:00:00',mark_time='15:00:00' WHERE id=?")
        ->execute([$secondEntryId]);

    $closures = $pdo->prepare('INSERT INTO attendance_report_month_closures
        (worker_id,report_month,admin_closed_at,staff_closed_at) VALUES(?,?,NOW(),NOW())');
    $closures->execute([$worker, '2026-12']);
    $closures->execute([$worker, '2027-01']);
    attendance_report_reopen_for_correction($pdo, $worker, '2026-12-31', '2027-01-01',
        'Corrección ficticia de un tramo cruzado', null);
    $status = $pdo->prepare('SELECT report_month,admin_closed_at,staff_closed_at
        FROM attendance_report_month_closures WHERE worker_id=? ORDER BY report_month');
    $status->execute([$worker]);
    $closed = $status->fetchAll(PDO::FETCH_ASSOC);
    $check(count($closed) === 2 && $closed[0]['admin_closed_at'] === null && $closed[1]['staff_closed_at'] === null,
        'La corrección cruzada debe reabrir ambos meses.');
    $revisions = $pdo->prepare('SELECT report_month FROM attendance_report_revisions WHERE worker_id=? ORDER BY report_month');
    $revisions->execute([$worker]);
    $check($revisions->fetchAll(PDO::FETCH_COLUMN) === ['2026-12', '2027-01'],
        'Cada cierre afectado debe dejar su propia revisión.');
} finally {
    $pdo->rollBack();
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$stmt->execute([$token]);
$check((int) $stmt->fetchColumn() === 0, 'Los registros ficticios deben revertirse.');
echo "Phase 6: {$checks} integration checks passed; fixtures rolled back.\n";
