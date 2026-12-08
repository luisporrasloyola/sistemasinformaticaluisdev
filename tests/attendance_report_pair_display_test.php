<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/attendance_report_data.php';
$pair = ['entry_at' => '2026-12-01 15:52:00', 'exit_at' => '2026-12-04 12:45:00',
    'entry_time' => '15:52', 'exit_time' => '12:45'];
$cases = [
    ['2026-12-01', 'entry', '15:52', '01/12/2026'],
    ['2026-12-01', 'exit', '24:00', 'Salida: 04/12/2026 12:45'],
    ['2026-12-02', 'entry', '00:00', 'Entrada: 01/12/2026 15:52'],
    ['2026-12-02', 'exit', '24:00', 'Salida: 04/12/2026 12:45'],
    ['2026-12-04', 'entry', '00:00', 'Entrada: 01/12/2026 15:52'],
    ['2026-12-04', 'exit', '12:45', '04/12/2026'],
];
foreach ($cases as [$date, $type, $time, $detail]) {
    $display = attendance_report_pair_display($pair, $date, $type);
    if ($display !== ['time' => $time, 'detail' => $detail]) throw new RuntimeException("Presentación incorrecta: $date / $type");
}
$pair['exit_at'] = '';
if (attendance_report_pair_display($pair, '2026-12-01', 'exit')['time'] !== '-') throw new RuntimeException('No inventar salida.');
echo "OK: 7 comprobaciones de presentación; sin escrituras.\n";
