<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/attendance_report_data.php';
$rows = [
    ['date'=>'2026-12-08','state_key'=>'pending','explicit_program'=>false],
    ['date'=>'2026-12-09','state_key'=>'pending','explicit_program'=>true],
    ['date'=>'2026-12-10','state_key'=>'pending','calendar_event_type'=>'holiday'],
    ['date'=>'2026-12-11','state_key'=>'attended'],
    ['date'=>'2026-12-12','state_key'=>'absent'],
    ['date'=>'2026-12-13','state_key'=>'rest'],
    ['date'=>'2026-12-14','state_key'=>'pending','segment_worked'=>true],
];
$dates=array_column(attendance_report_visible_rows($rows),'date');
if ($dates !== ['2026-12-09','2026-12-10','2026-12-11','2026-12-12','2026-12-13','2026-12-14']) {
    throw new RuntimeException('La visibilidad debe conservar programaciones, calendario y asistencia.');
}
echo "Visibilidad del reporte: programación y registros preservados.\n";
