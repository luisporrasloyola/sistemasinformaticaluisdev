<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/attendance_segment_time.php';
date_default_timezone_set('America/Lima');
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$segment = static fn(int $worker, string $workDate, int $schedule, string $entry, string $exit): array => [
    'worker_id' => $worker, 'work_date' => $workDate, 'schedule_id' => $schedule,
    'entry_at' => $entry, 'exit_at' => $exit,
];
$days = [];
for ($weekday = 1; $weekday <= 7; $weekday++) {
    $days[1][$weekday] = ['entry_time'=>'08:00:00','exit_time'=>'17:30:00',
        'break_policy'=>'window','break_start'=>'12:00:00','break_end'=>'13:00:00'];
    $days[2][$weekday] = ['entry_time'=>'19:00:00','exit_time'=>'07:00:00',
        'break_policy'=>'window','break_start'=>'01:00:00','break_end'=>'02:00:00'];
    $days[3][$weekday] = ['entry_time'=>'08:00:00','exit_time'=>'17:30:00','break_policy'=>'none'];
    $days[4][$weekday] = ['entry_time'=>'08:00:00','exit_time'=>'17:30:00','break_policy'=>'legacy'];
}
$cases = [
    [['08:00:00','11:00:00'],['15:00:00','18:00:00']],
    [['08:00:00','12:30:00'],['13:00:00','15:00:00']],
    [['08:00:00','15:00:00']],
];
$expected = [[360,60,300],[390,60,330],[420,60,360]];
foreach ($cases as $index => $times) {
    $segments = array_map(static fn(array $times): array => $segment(1,'2026-11-25',1,
        '2026-11-25 '.$times[0], '2026-11-25 '.$times[1]), $times);
    $day = attendance_segment_daily_totals($segments,$days)[1]['2026-11-25'];
    $check([$day['gross_minutes'],$day['break_minutes'],$day['net_minutes']] === $expected[$index],
        'Día con pausa o franja de refrigerio incorrecta: caso '.$index);
}
$night = attendance_segment_daily_totals([$segment(1,'2026-11-25',2,'2026-11-25 19:00:00','2026-11-26 07:00:00')],$days);
$check([$night[1]['2026-11-25']['net_minutes'],$night[1]['2026-11-26']['net_minutes']] === [300,360],
    'El turno nocturno debe repartir 5 h y 6 h netas.');
$check($night[1]['2026-11-26']['break_minutes'] === 60, 'El refrigerio nocturno pertenece al segundo día.');
$example = attendance_segment_daily_totals([
    $segment(1,'2026-11-25',1,'2026-11-25 08:00:00','2026-11-25 15:00:00'),
    $segment(1,'2026-11-25',2,'2026-11-25 19:00:00','2026-11-26 07:00:00'),
    $segment(1,'2026-11-26',1,'2026-11-26 08:00:00','2026-11-26 15:00:00'),
    $segment(1,'2026-11-26',2,'2026-11-26 19:00:00','2026-11-27 07:00:00'),
],$days)[1];
$check([$example['2026-11-25']['net_minutes'],$example['2026-11-26']['net_minutes'],$example['2026-11-27']['net_minutes']]
    === [660,1020,360], 'El ejemplo del cliente debe dar 11 h, 17 h y 6 h por fecha.');
$year = attendance_segment_daily_totals([$segment(1,'2026-12-31',2,'2026-12-31 19:00:00','2027-01-01 07:00:00')],$days)[1];
$check(isset($year['2026-12-31'],$year['2027-01-01']) && $year['2027-01-01']['net_minutes']===360,
    'El cruce de año debe conservar el trabajo del 1 de enero.');
$leap = attendance_segment_daily_totals([$segment(1,'2028-02-29',2,'2028-02-29 19:00:00','2028-03-01 07:00:00')],$days)[1];
$check($leap['2028-02-29']['net_minutes']===300 && $leap['2028-03-01']['net_minutes']===360,
    'El cruce de febrero bisiesto a marzo debe conservar ambos días.');
$none = attendance_segment_daily_totals([$segment(1,'2026-11-25',3,'2026-11-25 08:00:00','2026-11-25 15:00:00')],$days)[1]['2026-11-25'];
$check($none['net_minutes']===360 && !$none['break_pending'], 'El descuento fijo también se aplica sin franja configurada.');
$pending = attendance_segment_daily_totals([$segment(1,'2026-11-25',4,'2026-11-25 08:00:00','2026-11-25 15:00:00')],$days)[1]['2026-11-25'];
$check(!$pending['break_pending'] && $pending['break_minutes']===60 && $pending['net_minutes']===360,
    'Un horario histórico aplica el almuerzo fijo sin pedir configuración.');
$partial = [
    $segment(1,'2026-12-01',4,'2026-12-01 14:53:00','2026-12-01 15:19:00'),
    ['worker_id'=>1,'work_date'=>'2026-12-01','schedule_id'=>4,
        'entry_at'=>'2026-12-01 15:21:00','exit_at'=>null],
];
$partialTotals = attendance_segment_daily_totals($partial,$days);
$partialPairs = attendance_segment_pairs_by_day($partial,$partialTotals)[1]['2026-12-01'];
$check($partialTotals[1]['2026-12-01']['gross_minutes']===26
    && $partialTotals[1]['2026-12-01']['break_minutes']===26
    && $partialTotals[1]['2026-12-01']['net_minutes']===0
    && count($partialPairs)===2 && $partialPairs[1]['exit_time']==='-',
    'Un tramo corto cerrado descuenta hasta 1 h y el reingreso abierto sigue visible.');
$overlap = attendance_segment_daily_totals([
    $segment(1,'2026-11-25',3,'2026-11-25 08:00:00','2026-11-25 11:00:00'),
    $segment(1,'2026-11-25',3,'2026-11-25 10:00:00','2026-11-25 12:00:00'),
],$days)[1]['2026-11-25'];
$check($overlap['gross_minutes']===240, 'Los intervalos solapados no deben duplicar minutos.');
$seconds = attendance_segment_daily_totals([
    $segment(1,'2026-12-31',3,'2026-12-31 23:59:30','2027-01-01 00:00:30'),
],$days)[1];
$check($seconds['2026-12-31']['break_minutes'] + $seconds['2027-01-01']['break_minutes']===1
    && $seconds['2026-12-31']['net_minutes'] + $seconds['2027-01-01']['net_minutes']===0,
    'Un minuto trabajado se descuenta una sola vez, también al cruzar de año.');
echo "Phase 4: {$checks} pure interval checks passed.\n";
