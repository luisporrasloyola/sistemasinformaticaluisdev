<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/attendance_report_data.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';
require_once __DIR__ . '/../includes/attendance_labor_regime_correction.php';

$pdo = db();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    $checks++;
};
$token = 'PHASE5_' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token,'DNI',$token]);
    $worker = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $place = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();
    $schedules = [];
    $assignments = [];
    foreach (['day','night'] as $type) {
        $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token.'_'.$type]);
        $schedules[$type] = (int) $pdo->lastInsertId();
        foreach ([3,4] as $weekday) {
            $pdo->prepare('INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,
                break_start,break_end,break_policy,exit_time,exit_start,status)
                VALUES(?,?,?,?,?,?,?,?,?,?,1)')
                ->execute([$schedules[$type],$weekday,
                    $type==='day'?'08:00:00':'19:00:00',
                    $type==='day'?'07:00:00':'18:00:00',
                    $type==='day'?'08:15:00':'19:15:00',
                    $type==='day'?'12:00:00':'01:00:00',
                    $type==='day'?'13:00:00':'02:00:00','window',
                    $type==='day'?'17:30:00':'07:00:00',
                    $type==='day'?'17:30:00':'07:00:00']);
        }
        $pdo->prepare("INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,project_id,valid_from,valid_until,status,activity)
            VALUES(?,?,?,?,'2026-11-25','2026-11-27',1,?)")
            ->execute([$worker,$place,$schedules[$type],$project,$token]);
        $assignments[$type] = (int) $pdo->lastInsertId();
    }
    $insert = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES(?,?,?,?,?,?,?,?,?,0,0,5,?)');
    $mark = static function (string $type, string $stamp, string $workDate, string $scheduleType)
        use ($insert,$pdo,$assignments,$worker,$place,$schedules,$project,$token): int {
        $insert->execute([$assignments[$scheduleType],$worker,$place,$schedules[$scheduleType],$project,$type,
            $workDate,substr($stamp,11),$stamp,'fixture/'.$token.'.jpg']);
        return (int) $pdo->lastInsertId();
    };
    $pdo->prepare("INSERT INTO attendance_calendar_days
        (calendar_date,end_date,event_type,name,scope_type,company_id,worker_id,status)
        VALUES ('2026-11-25','2026-11-25','holiday',?,'worker',NULL,?,1)")
        ->execute([$token,$worker]);
    $emptyHolidayReport = attendance_report_build('2026-11-25','2026-11-25',$worker);
    $emptyHoliday = $emptyHolidayReport['individual_rows'][0];
    $check(($emptyHoliday['calendar_event_type'] ?? '') === 'holiday'
        && (int) $emptyHoliday['worked_minutes'] === 0
        && (int) $emptyHoliday['overtime_minutes'] === 0
        && (int) $emptyHoliday['lunch_deduction_minutes'] === 0
        && (int) $emptyHolidayReport['summary']['worked_minutes'] === 0,
        'Un feriado sin marcaciones no debe acreditar horas, extras ni almuerzo.');
    $pdo->prepare('DELETE FROM attendance_calendar_days WHERE worker_id=? AND name=?')->execute([$worker,$token]);
    foreach ([
        ['2026-11-25 08:00:00','2026-11-25 15:00:00','day'],
        ['2026-11-25 19:00:00','2026-11-26 07:00:00','night'],
        ['2026-11-26 08:00:00','2026-11-26 15:00:00','day'],
        ['2026-11-26 19:00:00','2026-11-27 07:00:00','night'],
    ] as [$start,$end,$type]) {
        $workDate = substr($start,0,10);
        $entry = $mark('entrada',$start,$workDate,$type);
        attendance_segments_attach($pdo,$entry,'entry');
        $exit = $mark('salida',$end,$workDate,$type);
        attendance_segments_attach($pdo,$exit,'exit',$entry);
    }
    $segmentCount = $pdo->prepare('SELECT COUNT(*) FROM attendance_work_segments WHERE worker_id=?');
    $segmentCount->execute([$worker]);
    $check((int) $segmentCount->fetchColumn()===4,
        'El caso ficticio registra exactamente las cuatro parejas de entrada y salida del ejemplo.');
    $rowsFor = static function (array $report): array {
        $rows = [];
        foreach ($report['individual_rows'] as $row) $rows[$row['date']] = $row;
        return $rows;
    };
    $baseReport = attendance_report_build('2026-11-25','2026-11-27',$worker);
    $base = $rowsFor($baseReport);
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token.'_override']);
    $overrideProject = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_daily_project_overrides(worker_id,work_date,project_id) VALUES(?,'2026-11-25',?)")
        ->execute([$worker, $overrideProject]);
    $projectRows = $rowsFor(attendance_report_build('2026-11-25','2026-11-27',$worker));
    $check($projectRows['2026-11-25']['project'] === $token.'_override'
        && (int) $projectRows['2026-11-25']['daily_project_id'] === $overrideProject
        && $projectRows['2026-11-26']['project'] === $base['2026-11-26']['project']
        && $projectRows['2026-11-25']['worked_minutes'] === $base['2026-11-25']['worked_minutes'],
        'El proyecto diario cambia solo la fecha seleccionada sin modificar las horas.');
    $pdo->prepare('DELETE FROM attendance_daily_project_overrides WHERE worker_id=?')->execute([$worker]);
    $check($base['2026-11-25']['worked_minutes']===660
        && $base['2026-11-25']['accumulation_overtime_minutes']===150
        && $base['2026-11-25']['overtime_minutes']===150,
        'El 25: 11 h netas y 2 h 30 min extras por acumulación.');
    $check($base['2026-11-25']['exit']==='07:00' && $base['2026-11-25']['exit_next_day']
        && $base['2026-11-25']['state_key']==='attended',
        'La última salida nocturna es la real y se evalúa con su propio horario.');
    $check($base['2026-11-26']['worked_minutes']===1080
        && $base['2026-11-26']['accumulation_overtime_minutes']===570
        && $base['2026-11-26']['overtime_minutes']===570,
        'El 26: 18 h netas y 9 h 30 min extras por acumulación.');
    $check($base['2026-11-27']['worked_minutes']===420
        && $base['2026-11-27']['overtime_minutes']===0,
        'El 27: 7 h de madrugada, sin extra antes de la base.');
    $check($base['2026-11-25']['lunch_deduction_minutes']===60
        && $base['2026-11-26']['lunch_deduction_minutes']===60
        && $base['2026-11-27']['lunch_deduction_minutes']===0,
        'Cada fecha descuenta como máximo 1 h: 1 h el 25, 1 h el 26 y ninguna el 27.');
    $ledger = attendance_report_hours_ledger($baseReport['daily_classification'],
        '2026-11','2026-11',120,'2026-11-30',[],['2026-11'=>60],['2026-11'=>30]);
    $check($ledger['2026-11']['accumulation_overtime_minutes']===720
        && $ledger['2026-11']['closing_minutes']===810,
        'HEMP + extras - compras + descuentos debe conservar la fórmula actual.');
    $pdo->prepare('INSERT INTO attendance_hour_purchases
        (purchase_date,purchase_unit,quantity_decimal,hours_decimal,hourly_rate,total_amount,purchased_minutes,worker_id)
        VALUES(?,\'hour\',1,1,0,0,60,?)')->execute(['2026-11-26',$worker]);
    $pdo->prepare('INSERT INTO attendance_hour_discounts
        (discount_date,discount_unit,quantity_decimal,hours_decimal,hourly_rate,total_amount,discounted_minutes,worker_id)
        VALUES(?,\'hour\',0.5,0.5,0,0,30,?)')->execute(['2026-11-26',$worker]);
    $storedLedger = attendance_report_build_hours_ledger($worker,'2026-11',
        $baseReport['daily_classification']);
    $check($storedLedger['current']['purchased_minutes']===60
        && $storedLedger['current']['discounted_minutes']===30
        && $storedLedger['current']['closing_minutes']===690,
        'El libro real incorpora compras y descuentos ficticios sin duplicar extras.');
    $canjeDays = $baseReport['daily_classification'];
    $canjeDays[] = ['date'=>'2026-11-28','calendar_type'=>'rest','rest_kind'=>'hours','rest_justified'=>false];
    $withCanje = attendance_report_hours_ledger($canjeDays,'2026-11','2026-11',120,
        '2026-11-30',[],['2026-11'=>60],['2026-11'=>30]);
    $check($withCanje['2026-11']['redeemed_minutes']===360
        && $withCanje['2026-11']['closing_minutes']===450,
        'El canje del sábado conserva 6 h, diferente de la base laboral de 5 h.');
    $pdo->prepare("INSERT INTO attendance_extra_days(worker_id,work_date,day_type)
        VALUES(?,'2026-11-26','extra'),(?,'2026-11-27','extra')")
        ->execute([$worker,$worker]);
    $de = $rowsFor(attendance_report_build('2026-11-25','2026-11-27',$worker));
    $check($de['2026-11-26']['extra_day_minutes']===1080
        && $de['2026-11-26']['accumulation_overtime_minutes']===0,
        'DE sustituye las extras ordinarias por las 18 h netas.');
    $check($de['2026-11-27']['extra_day_minutes']===420
        && $de['2026-11-27']['state_key']==='extra_day',
        'DE del día receptor nocturno reconoce sus 7 h aun sin nueva marcación.');
    $pdo->prepare("INSERT INTO attendance_worked_hour_doublings(worker_id,work_date)
        VALUES(?,'2026-11-25'),(?,'2026-11-26'),(?,'2026-11-27')")
        ->execute([$worker,$worker,$worker]);
    $doubled = $rowsFor(attendance_report_build('2026-11-25','2026-11-27',$worker));
    $check($doubled['2026-11-25']['accumulation_overtime_minutes']===300
        && $doubled['2026-11-25']['worked_minutes']===660,
        '×2 duplica el exceso ordinario sin duplicar las horas trabajadas.');
    $check($doubled['2026-11-26']['overtime_minutes']===2160
        && $doubled['2026-11-26']['worked_minutes']===1080,
        '×2 duplica DE pero no las horas trabajadas.');
    $check($doubled['2026-11-27']['overtime_minutes']===840
        && $doubled['2026-11-27']['worked_minutes']===420,
        '×2 también se aplica al DE recibido desde el turno nocturno.');
    $pdo->prepare('DELETE FROM attendance_worked_hour_doublings WHERE worker_id=?')->execute([$worker]);
    $pdo->prepare('DELETE FROM attendance_extra_days WHERE worker_id=?')->execute([$worker]);
    $pdo->prepare("INSERT INTO attendance_calendar_days
        (calendar_date,end_date,event_type,name,scope_type,company_id,worker_id,status)
        VALUES ('2026-11-25','2026-11-25','holiday',?,'worker',NULL,?,1)")
        ->execute([$token,$worker]);
    $holiday = $rowsFor(attendance_report_build('2026-11-25','2026-11-25',$worker));
    $check($holiday['2026-11-25']['holiday_overtime_minutes']===1020
        && $holiday['2026-11-25']['accumulation_overtime_minutes']===0,
        'El feriado conserva su crédito especial y no añade acumulación ordinaria.');
    $pdo->prepare("INSERT INTO attendance_calendar_days
        (calendar_date,end_date,event_type,name,scope_type,company_id,worker_id,status)
        VALUES ('2026-11-27','2026-11-27','holiday',?,'worker',NULL,?,1)")
        ->execute([$token,$worker]);
    $holidaySpill = $rowsFor(attendance_report_build('2026-11-27','2026-11-27',$worker));
    $check($holidaySpill['2026-11-27']['worked_minutes']===420
        && !empty($holidaySpill['2026-11-27']['holiday_cross_date_review'])
        && $holidaySpill['2026-11-27']['holiday_overtime_minutes']===0,
        'El feriado nocturno cruzado se señala para revisión sin inventar crédito.');
    $pdo->prepare('DELETE FROM attendance_calendar_days WHERE worker_id=? AND name=?')->execute([$worker,$token]);
    attendance_labor_regime_correct($pdo,$worker,'2026-11-25','21x7','Prueba ficticia de fase 5',null);
    $cycle = $rowsFor(attendance_report_build('2026-11-25','2026-11-25',$worker));
    $check($cycle['2026-11-25']['labor_regime']==='21x7'
        && $cycle['2026-11-25']['accumulation_overtime_minutes']===0,
        'El régimen 21×7 conserva la prioridad sobre extras ordinarias.');
    $pdo->prepare('UPDATE attendance_labor_regimes
        SET allow_entry_overtime=1,allow_exit_overtime=1
        WHERE worker_id=? AND work_date=?')->execute([$worker,'2026-11-25']);
    $pdo->prepare("UPDATE attendance_marks SET marked_at='2026-11-25 07:30:00',mark_time='07:30:00'
        WHERE worker_id=? AND marked_at='2026-11-25 08:00:00'")->execute([$worker]);
    $pdo->prepare("UPDATE attendance_marks SET marked_at='2026-11-25 18:00:00',mark_time='18:00:00'
        WHERE worker_id=? AND marked_at='2026-11-25 15:00:00'")->execute([$worker]);
    $allowedCycle = $rowsFor(attendance_report_build('2026-11-25','2026-11-25',$worker));
    $check($allowedCycle['2026-11-25']['early_overtime_minutes']===30
        && $allowedCycle['2026-11-25']['exit_overtime_minutes']===30
        && $allowedCycle['2026-11-25']['accumulation_overtime_minutes']===0,
        '21×7 mantiene permisos de entrada/salida con minutos reales y sin acumulación ordinaria.');
} finally {
    $pdo->rollBack();
}
$statement = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$statement->execute([$token]);
$check((int) $statement->fetchColumn()===0, 'El trabajador ficticio debe revertirse.');
$statement = $pdo->prepare('SELECT COUNT(*) FROM attendance_marks WHERE worker_id=?');
$statement->execute([$worker]);
$check((int) $statement->fetchColumn()===0, 'Las marcaciones ficticias deben revertirse.');
$segmentCount->execute([$worker]);
$check((int) $segmentCount->fetchColumn()===0, 'Los tramos ficticios deben revertirse.');
$statement = $pdo->prepare('SELECT COUNT(*) FROM attendance_schedules WHERE name LIKE ?');
$statement->execute([$token.'_%']);
$check((int) $statement->fetchColumn()===0, 'Los horarios ficticios deben revertirse.');
echo "Phase 5 report: {$checks} integration checks passed; fixtures rolled back.\n";
echo "Ejemplo: 25/11 11 h netas y 2 h 30 min extras; 26/11 18 h netas y 9 h 30 min extras; 27/11 7 h netas.\n";
