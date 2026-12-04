<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/attendance_segment_overtime.php';
date_default_timezone_set('America/Lima');
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};
$segment = static fn(string $date, string $entry, string $exit, int $schedule = 1): array => [
    'worker_id' => 1, 'work_date' => $date, 'schedule_id' => $schedule,
    'entry_at' => "$date $entry", 'exit_at' => "$date $exit",
];
foreach ([
    ['2026-12-04', '10:00', 120, 0, 120, 0],
    ['2026-12-04', '16:29', 509, 0, 509, 0],
    ['2026-12-04', '16:30', 510, 60, 450, 0],
    ['2026-12-04', '17:02', 542, 60, 482, 0],
    ['2026-12-04', '17:29', 569, 60, 509, 0],
    ['2026-12-04', '17:30', 570, 60, 510, 0],
    ['2026-12-04', '18:00', 600, 60, 540, 30],
    ['2026-12-05', '13:59', 359, 0, 359, 59],
    ['2026-12-05', '13:00', 300, 0, 300, 0],
    ['2026-12-05', '14:00', 360, 0, 360, 60],
    ['2026-12-05', '15:00', 420, 0, 420, 120],
] as [$date, $exit, $gross, $lunch, $net, $extra]) {
    $segments = [$segment($date, '08:00', $exit)];
    $totals = attendance_segment_daily_totals($segments, []);
    $day = $totals[1][$date];
    $check([$day['gross_minutes'], $day['break_minutes'], $day['net_minutes']] === [$gross, $lunch, $net], "Almuerzo incorrecto: $date / $exit");
    $overtime = attendance_segment_overtime_by_day($segments, [], $totals, []);
    $check($overtime[1][$date]['total_minutes'] === $extra, "Extra incorrecta: $date / $exit");
}
$parts = [$segment('2026-12-04', '08:00', '12:00'), $segment('2026-12-04', '13:00', '18:30', 2)];
$day = attendance_segment_daily_totals($parts, [])[1]['2026-12-04'];
$check($day['gross_minutes'] === 570 && $day['break_minutes'] === 60 && $day['net_minutes'] === 510,
    'Acumular horarios distintos y descontar una sola vez; no contar la pausa entre tramos.');
$parts[] = $segment('2026-12-04', '09:00', '11:00', 3);
$day = attendance_segment_daily_totals($parts, [])[1]['2026-12-04'];
$check($day['gross_minutes'] === 570 && $day['break_minutes'] === 60, 'No duplicar minutos ni almuerzo por solapamiento.');
$long = [['worker_id'=>1, 'work_date'=>'2026-12-01', 'schedule_id'=>1,
    'entry_at'=>'2026-12-01 15:52:48', 'exit_at'=>'2026-12-04 12:45:33']];
$totals = attendance_segment_daily_totals($long, [])[1];
$check(array_column($totals, 'break_minutes') === [0,60,60,60], 'El tramo prolongado aplica el mínimo a cada fecha real.');
echo "OK: $checks comprobaciones de almuerzo diario y extras; sin escrituras.\n";
