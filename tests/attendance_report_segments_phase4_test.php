<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';
require_once __DIR__ . '/../includes/attendance_report_data.php';

$pdo = db();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$token = 'PHASE4_' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')->execute([$token,'DNI',$token]);
    $worker = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $place = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();
    $schedules = [];
    foreach (['day','night'] as $type) {
        $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token.'_'.$type]);
        $schedules[$type] = (int) $pdo->lastInsertId();
    }
    $day = $pdo->prepare('INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,
        break_start,break_end,break_policy,exit_time,exit_start,status) VALUES(?,4,?,?,?,?,?,?,?, ?,1)');
    $day->execute([$schedules['day'],'08:00:00','07:00:00','08:15:00','12:00:00','13:00:00','window','17:30:00','17:30:00']);
    $day->execute([$schedules['night'],'19:00:00','18:00:00','19:15:00','01:00:00','02:00:00','window','07:00:00','07:00:00']);
    $assignments = [];
    foreach ($schedules as $type => $schedule) {
        $pdo->prepare("INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,project_id,valid_from,valid_until,status,activity)
            VALUES(?,?,?,?, '2026-12-31','2026-12-31',1,?)")
            ->execute([$worker,$place,$schedule,$project,$token]);
        $assignments[$type] = (int) $pdo->lastInsertId();
    }
    $insert = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES(?,?,?,?,?,?,?,?,?,0,0,5,?)');
    $mark = static function (string $type, string $stamp, string $scheduleType) use ($insert,$pdo,$assignments,$worker,$place,$schedules,$project,$token): int {
        $insert->execute([$assignments[$scheduleType],$worker,$place,$schedules[$scheduleType],$project,$type,
            '2026-12-31',substr($stamp,11),$stamp,'fixture/'.$token.'.jpg']);
        return (int) $pdo->lastInsertId();
    };
    foreach ([
        ['08:00:00','11:00:00','day'],['15:00:00','18:00:00','day'],
        ['19:00:00','2027-01-01 07:00:00','night'],
    ] as [$start,$end,$type]) {
        $entry = $mark('entrada','2026-12-31 '.$start,$type);
        attendance_segments_attach($pdo,$entry,'entry');
        $exit = $mark('salida',str_contains($end,'-') ? $end : '2026-12-31 '.$end,$type);
        attendance_segments_attach($pdo,$exit,'exit',$entry);
    }
    $december = attendance_report_build('2026-12-31','2026-12-31',$worker);
    $decRow = array_values(array_filter($december['individual_rows'],static fn(array $r): bool => $r['date']==='2026-12-31'));
    $check(count($decRow)===1 && $decRow[0]['worked_minutes']===600
        && $decRow[0]['lunch_deduction_minutes']===60,
        '31 de diciembre: 11 h brutas menos una hora de almuerzo, sin contar pausas.');
    $january = attendance_report_build('2027-01-01','2027-01-01',$worker);
    $janRow = array_values(array_filter($january['individual_rows'],static fn(array $r): bool => $r['date']==='2027-01-01'));
    $check(count($janRow)===1 && $janRow[0]['worked_minutes']===420 && $janRow[0]['lunch_deduction_minutes']===0,
        '1 de enero: 7 h nocturnas sin alcanzar el umbral de almuerzo.');
    $check($january['summary']['worked_minutes']===420, 'El resumen mensual debe incluir el tiempo cruzado desde diciembre.');
    $check($janRow[0]['state_key']==='attended' && $janRow[0]['journey_key']==='completed'
        && !empty($janRow[0]['segment_worked']), 'El día receptor debe figurar como asistencia completa.');
    $janDaily = array_values(array_filter($january['daily_classification'],
        static fn(array $day): bool => $day['date']==='2027-01-01'));
    $check(count($janDaily)===1 && $janDaily[0]['worked'] && !$janDaily[0]['pending']
        && $janDaily[0]['worked_minutes']===420,
        'La conciliación diaria debe reconocer el trabajo nocturno sin marca propia.');
    $check(($january['monthly_day_summary']['2027-01']['worked'] ?? 0)===1,
        'El resumen mensual debe contar el día trabajado después de medianoche.');
    $pdo->prepare("INSERT INTO attendance_calendar_days
        (calendar_date,end_date,event_type,name,scope_type,company_id,worker_id,status)
        VALUES ('2027-01-01','2027-01-01','rest',?,'worker',NULL,?,1)")
        ->execute([$token,$worker]);
    $restReport = attendance_report_build('2027-01-01','2027-01-01',$worker);
    $restRow = array_values(array_filter($restReport['individual_rows'],
        static fn(array $r): bool => $r['date']==='2027-01-01'));
    $check(count($restRow)===1 && $restRow[0]['state_key']==='rest'
        && empty($restRow[0]['segment_worked']) && $restRow[0]['worked_minutes']===0,
        'Un descanso de calendario conserva su prioridad frente al tramo nocturno.');
    $pdo->prepare("DELETE FROM attendance_calendar_days WHERE worker_id=? AND name=?")
        ->execute([$worker,$token]);
    $pdo->prepare("UPDATE attendance_schedule_days SET break_policy='legacy',break_start=NULL,break_end=NULL
        WHERE schedule_id=?")->execute([$schedules['night']]);
    $pendingReport = attendance_report_build('2027-01-01','2027-01-01',$worker);
    $check(!$pendingReport['pending_break_dates']
        && $pendingReport['individual_rows'][0]['lunch_deduction_minutes']===0,
        'El turno histórico respeta el umbral diario sin pedir una franja.');
} finally {
    $pdo->rollBack();
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$stmt->execute([$token]);
$check((int)$stmt->fetchColumn()===0,'Los registros ficticios deben revertirse.');
echo "Phase 4 report: {$checks} integration checks passed; fixtures rolled back.\n";
