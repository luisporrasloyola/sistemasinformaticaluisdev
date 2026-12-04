<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_manual_segment.php';
require_once __DIR__ . '/../includes/attendance_report_data.php';

$pdo = db();
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$token = 'ADD_SEGMENT_' . bin2hex(random_bytes(6));
$workerId = 0;
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $workerId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $locationId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $projectId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token]);
    $scheduleId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_schedule_days
        (schedule_id,day_of_week,entry_time,entry_start,entry_end,exit_time,exit_start,status)
        VALUES (?,3,'08:00:00','07:30:00','08:15:00','17:30:00','17:30:00',1)")
        ->execute([$scheduleId]);
    $pdo->prepare("INSERT INTO attendance_assignments
        (worker_id,location_id,schedule_id,project_id,valid_from,valid_until,status,activity)
        VALUES (?,?,?,?,'2026-11-25','2026-11-25',1,?)")
        ->execute([$workerId, $locationId, $scheduleId, $projectId, $token]);
    $assignmentId = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO attendance_marks
        (assignment_id,worker_id,location_id,schedule_id,project_id,mark_type,mark_date,
         mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES (?,?,?,?,?,?,\'2026-11-25\',?,?,0,0,5,?)');
    $originalIds = [];
    foreach ([['entrada','08:00:00'], ['salida','11:00:00']] as [$type, $time]) {
        $insert->execute([$assignmentId,$workerId,$locationId,$scheduleId,$projectId,$type,
            $time,'2026-11-25 '.$time,'fixture/'.$token.'.jpg']);
        $originalIds[] = (int) $pdo->lastInsertId();
    }
    attendance_segments_attach($pdo, $originalIds[0], 'entry');
    attendance_segments_attach($pdo, $originalIds[1], 'exit', $originalIds[0]);
    $input = [
        'worker_id'=>$workerId, 'work_date'=>'2026-11-25',
        'entry_time'=>'15:00', 'exit_time'=>'18:00', 'exit_next_day'=>'0',
        'schedule_id'=>$scheduleId, 'entry_location_id'=>$locationId,
        'exit_location_id'=>$locationId, 'project_id'=>$projectId,
        'reason'=>'Registro ficticio del segundo tramo',
    ];
    $created = attendance_manual_add_segment($pdo, $input, null, 'Prueba ficticia');
    $pairs = $pdo->prepare('SELECT s.entry_mark_id,s.exit_mark_id,e.marked_at AS entry_at,x.marked_at AS exit_at
        FROM attendance_work_segments s JOIN attendance_marks e ON e.id=s.entry_mark_id
        JOIN attendance_marks x ON x.id=s.exit_mark_id WHERE s.worker_id=? ORDER BY e.marked_at');
    $pairs->execute([$workerId]);
    $rows = $pairs->fetchAll(PDO::FETCH_ASSOC);
    $check(count($rows)===2 && (int)$rows[0]['entry_mark_id']===$originalIds[0]
        && (int)$rows[0]['exit_mark_id']===$originalIds[1],
        'La pareja original debe permanecer intacta.');
    $check((int)$rows[1]['entry_mark_id']===$created['entry_mark_id']
        && (int)$rows[1]['exit_mark_id']===$created['exit_mark_id']
        && $rows[1]['entry_at']==='2026-11-25 15:00:00'
        && $rows[1]['exit_at']==='2026-11-25 18:00:00',
        'La segunda entrada y salida forman una pareja nueva.');
    $report = attendance_report_build('2026-11-25','2026-11-25',$workerId);
    $row = $report['individual_rows'][0];
    $check(count($row['mark_pairs'])===2 && $row['worked_minutes']===360
        && $row['lunch_deduction_minutes']===0,
        'El reporte suma 6 h sin almuerzo porque no alcanza 9 h 30 min brutas.');
    $audit = $pdo->prepare('SELECT COUNT(*) FROM attendance_manual_adjustments WHERE worker_id=?');
    $audit->execute([$workerId]);
    $check((int)$audit->fetchColumn()===2, 'Las dos marcaciones nuevas quedan auditadas.');
    $rejected = false;
    try { attendance_manual_add_segment($pdo, $input, null, 'Prueba ficticia'); }
    catch (DomainException) { $rejected = true; }
    $check($rejected, 'El doble clic no puede duplicar la pareja.');
    $input['entry_time'] = '10:00';
    $input['exit_time'] = '10:30';
    $rejected = false;
    try { attendance_manual_add_segment($pdo, $input, null, 'Prueba ficticia'); }
    catch (DomainException) { $rejected = true; }
    $check($rejected, 'Un tramo superpuesto debe rechazarse.');
    $input['entry_time'] = '18:30';
    $input['exit_time'] = '19:00';
    $input['schedule_id'] = 0;
    $rejected = false;
    try { attendance_manual_add_segment($pdo, $input, null, 'Prueba ficticia'); }
    catch (DomainException) { $rejected = true; }
    $check($rejected, 'Un horario inválido debe rechazarse.');
    $input['schedule_id'] = $scheduleId;
    $input['entry_time'] = '19:00';
    $input['exit_time'] = '07:00';
    $input['exit_next_day'] = '1';
    $overnight = attendance_manual_add_segment($pdo, $input, null, 'Prueba ficticia');
    $stmt = $pdo->prepare('SELECT marked_at,mark_date FROM attendance_marks WHERE id=?');
    $stmt->execute([$overnight['exit_mark_id']]);
    $nightExit = $stmt->fetch(PDO::FETCH_ASSOC);
    $check($nightExit['marked_at']==='2026-11-26 07:00:00'
        && $nightExit['mark_date']==='2026-11-25',
        'Una salida al día siguiente conserva la fecha de origen del tramo.');
    $crossed = attendance_report_build('2026-11-26','2026-11-26',$workerId);
    $check($crossed['individual_rows'][0]['worked_minutes'] > 0,
        'El tramo agregado aporta horas a la fecha siguiente.');
} finally {
    $pdo->rollBack();
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$stmt->execute([$token]);
$check((int)$stmt->fetchColumn()===0, 'El trabajador ficticio debe revertirse.');
$stmt = $pdo->prepare('SELECT COUNT(*) FROM attendance_marks WHERE worker_id=?');
$stmt->execute([$workerId]);
$check((int)$stmt->fetchColumn()===0, 'Las marcaciones ficticias deben revertirse.');
echo "Nuevo tramo: {$checks} verificaciones correctas; datos ficticios revertidos.\n";
