<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/attendance_segment_overtime.php';
date_default_timezone_set('America/Lima');
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    $checks++;
};
$interval = static fn(string $start, string $end): array => [strtotime($start),strtotime($end)];
$calculate = static function (array $work, int $netMinutes, int $baseMinutes,
    array $early = [], array $exit = []) use ($interval): array {
    $convert = static fn(array $range): array => $interval($range[0], $range[1]);
    return attendance_segment_overtime_day(array_map($convert, $work), $netMinutes, $baseMinutes,
        array_map($convert, $early), array_map($convert, $exit));
};
$short = $calculate([
    ['2026-11-25 08:00','2026-11-25 11:00'],
    ['2026-11-25 15:00','2026-11-25 18:00'],
],360,510,[],[['2026-11-25 17:30','2026-11-25 18:00']]);
$check($short['total_minutes']===0 && $short['exit_minutes']===0,
    'La salida tardía no genera saldo antes de completar la base.');
$early = $calculate([['2026-11-25 07:30','2026-11-25 12:00'],
    ['2026-11-25 13:00','2026-11-25 14:30']],360,510,
    [['2026-11-25 07:30','2026-11-25 08:00']]);
$check($early['total_minutes']===0, 'La entrada autorizada sin base cumplida no acredita extra.');
$late = $calculate([['2026-11-25 08:00','2026-11-25 12:00'],
    ['2026-11-25 13:00','2026-11-25 18:00']],540,510,[],
    [['2026-11-25 17:30','2026-11-25 18:00']]);
$check($late['exit_minutes']===30 && $late['accumulation_minutes']===0,
    'La salida elegible clasifica los 30 minutos posteriores a la base.');
$belowThreshold = $calculate([['2026-11-25 08:00','2026-11-25 12:00'],
    ['2026-11-25 13:00','2026-11-25 17:40']],520,510);
$check($belowThreshold['accumulation_minutes']===10 && $belowThreshold['exit_minutes']===0,
    'El exceso menor que el umbral de salida sigue siendo acumulación.');
$split = $calculate([['2026-11-25 08:00','2026-11-25 12:00'],
    ['2026-11-25 13:00','2026-11-25 17:30'],
    ['2026-11-25 18:00','2026-11-25 19:00']],570,510,[],
    [['2026-11-25 17:30','2026-11-25 19:00']]);
$check($split['exit_minutes']===60 && $split['total_minutes']===60,
    'La pausa entre 17:30 y 18:00 no entra en las extras.');
$doubleWindow = $calculate([['2026-11-25 08:00','2026-11-25 12:00'],
    ['2026-11-25 13:00','2026-11-25 19:00']],600,510,
    [['2026-11-25 17:30','2026-11-25 19:00']],
    [['2026-11-25 17:30','2026-11-25 19:00']]);
$check($doubleWindow['early_minutes']===90 && $doubleWindow['exit_minutes']===0
    && $doubleWindow['total_minutes']===90,
    'Una ventana solapada se acredita una sola vez.');
$saturday = $calculate([['2026-11-28 08:00','2026-11-28 14:00']],360,300);
$check($saturday['accumulation_minutes']===60, 'El sábado supera su base de 5 horas.');
$sunday = $calculate([['2026-11-29 08:00','2026-11-29 11:00']],180,0);
$check($sunday['accumulation_minutes']===180, 'El domingo regular tiene base cero.');
$night = $calculate([['2026-11-25 21:30','2026-11-26 00:00']],660,510);
$check($night['accumulation_minutes']===150, 'Once horas netas generan 2 h 30 min extras.');
$scheduleDays = [1=>[3=>['entry_time'=>'08:00:00','exit_time'=>'17:30:00',
    'break_policy'=>'window','break_start'=>'12:00:00','break_end'=>'13:00:00']]];
$segments = [
    ['worker_id'=>1,'work_date'=>'2026-11-25','schedule_id'=>1,
        'entry_at'=>'2026-11-25 07:30:00','exit_at'=>'2026-11-25 11:00:00'],
    ['worker_id'=>1,'work_date'=>'2026-11-25','schedule_id'=>1,
        'entry_at'=>'2026-11-25 18:00:00','exit_at'=>'2026-11-25 19:00:00'],
];
$totals = attendance_segment_daily_totals($segments,$scheduleDays);
$eligible = attendance_segment_overtime_by_day($segments,$scheduleDays,$totals,[1=>['2026-11-25'=>true]]);
$check($eligible[1]['2026-11-25']['eligible_early_minutes']===30
    && $eligible[1]['2026-11-25']['eligible_exit_minutes']===60,
    'En regímenes especiales solo son elegibles minutos realmente trabajados.');
$check($eligible[1]['2026-11-25']['total_minutes']===0,
    'La autorización no genera extras ordinarias si falta completar la base.');
$shortExit = [['worker_id'=>1,'work_date'=>'2026-11-25','schedule_id'=>1,
    'entry_at'=>'2026-11-25 08:00:00','exit_at'=>'2026-11-25 17:40:00']];
$shortTotals = attendance_segment_daily_totals($shortExit,$scheduleDays);
$shortResult = attendance_segment_overtime_by_day($shortExit,$scheduleDays,$shortTotals,[]);
$check($shortResult[1]['2026-11-25']['exit_minutes']===0
    && $shortResult[1]['2026-11-25']['accumulation_minutes']===10,
    'Los 10 minutos tras la salida son acumulación sin habilitar la regla de más de 15 minutos.');
echo "Phase 5: {$checks} pure overtime checks passed.\n";
