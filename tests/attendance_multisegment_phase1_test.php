<?php
declare(strict_types=1);

/**
 * Fase 1: aritmética del contrato y contraste con funciones actuales.
 * Solo datos ficticios en memoria. No invocar db(), endpoints ni escrituras.
 * NO es el motor productivo ni valida todavía asignación automática del horario.
 */
require_once __DIR__ . '/../includes/attendance_report_data.php';

$checks = 0;
function phase1_check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

/** Reparto aritmético de intervalos ficticios, sin inferir refrigerios. */
function phase1_gross_by_date(array $intervals): array
{
    $zone = new DateTimeZone('America/Lima');
    $minutes = [];
    foreach ($intervals as [$start, $end]) {
        $cursor = new DateTimeImmutable($start, $zone);
        $finish = new DateTimeImmutable($end, $zone);
        if ($finish <= $cursor) throw new InvalidArgumentException('Invalid reference interval.');
        while ($cursor < $finish) {
            $midnight = $cursor->modify('tomorrow')->setTime(0, 0);
            $stop = $midnight < $finish ? $midnight : $finish;
            $key = $cursor->format('Y-m-d');
            $minutes[$key] = ($minutes[$key] ?? 0) + intdiv($stop->getTimestamp() - $cursor->getTimestamp(), 60);
            $cursor = $stop;
        }
    }
    return $minutes;
}

/** Base solicitada por el usuario; referencia de aceptación, no configuración. */
function phase1_reference_base(string $date): int
{
    $weekday = (int) (new DateTimeImmutable($date))->format('N');
    return $weekday <= 5 ? 510 : ($weekday === 6 ? 300 : 0);
}

/**
 * Referencia R1: las franjas llegan ya configuradas y fechadas por la prueba.
 * Excluye su intersección con trabajo; las pausas no se deducen otra vez.
 * No decide qué horario corresponde al trabajador ni persiste configuración.
 */
function phase1_reference_net(array $intervals, array $breaks): array
{
    $zone = new DateTimeZone('America/Lima');
    $gross = phase1_gross_by_date($intervals);
    $overlaps = [];
    foreach ($intervals as [$start, $end]) {
        $entry = new DateTimeImmutable($start, $zone);
        $exit = new DateTimeImmutable($end, $zone);
        foreach ($breaks as [$breakStart, $breakEnd]) {
            $from = new DateTimeImmutable($breakStart, $zone);
            $to = new DateTimeImmutable($breakEnd, $zone);
            $from = $from > $entry ? $from : $entry;
            $to = $to < $exit ? $to : $exit;
            if ($from < $to) $overlaps[] = [$from->getTimestamp(), $to->getTimestamp()];
        }
    }
    // La unión evita repetir un descuento aunque una franja se entregue duplicada.
    usort($overlaps, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $merged = [];
    foreach ($overlaps as [$from, $to]) {
        $last = array_key_last($merged);
        if ($last !== null && $from <= $merged[$last][1]) {
            $merged[$last][1] = max($merged[$last][1], $to);
        } else {
            $merged[] = [$from, $to];
        }
    }
    $deductions = [];
    foreach ($merged as [$from, $to]) {
        $start = (new DateTimeImmutable('@' . $from))->setTimezone($zone)->format('Y-m-d H:i:s');
        $end = (new DateTimeImmutable('@' . $to))->setTimezone($zone)->format('Y-m-d H:i:s');
        foreach (phase1_gross_by_date([[$start, $end]]) as $date => $minutes) {
            $deductions[$date] = ($deductions[$date] ?? 0) + $minutes;
        }
    }
    $net = [];
    foreach ($gross as $date => $minutes) $net[$date] = max(0, $minutes - ($deductions[$date] ?? 0));
    return ['gross' => $gross, 'deductions' => $deductions, 'net' => $net];
}

/** Referencia R2: un único saldo ordinario; autorizaciones no agregan otro total. */
function phase1_reference_extra(string $date, int $netMinutes): int
{
    return max(0, $netMinutes - phase1_reference_base($date));
}

$clientIntervals = [
    ['2026-11-25 08:00', '2026-11-25 15:00'],
    ['2026-11-25 19:00', '2026-11-26 07:00'],
    ['2026-11-26 08:00', '2026-11-26 15:00'],
    ['2026-11-26 19:00', '2026-11-27 07:00'],
];
$gross = phase1_gross_by_date($clientIntervals);
phase1_check($gross === ['2026-11-25' => 720, '2026-11-26' => 1140, '2026-11-27' => 420], 'Client gross allocation differs.');

// Descuentos explícitos derivados del ejemplo confirmado. No se infieren umbrales
// ni una hora física de refrigerio ni qué otros intervalos forman un turno.
$explicitDeductions = ['2026-11-25' => 60, '2026-11-26' => 120, '2026-11-27' => 60];
$expectedNet = ['2026-11-25' => 660, '2026-11-26' => 1020, '2026-11-27' => 360];
$expectedAccumulationExtra = ['2026-11-25' => 150, '2026-11-26' => 510, '2026-11-27' => 0];
foreach ($gross as $date => $minutes) {
    $net = $minutes - $explicitDeductions[$date];
    phase1_check($net === $expectedNet[$date], 'Client net differs for ' . $date);
    phase1_check(max(0, $net - phase1_reference_base($date)) === $expectedAccumulationExtra[$date], 'Client excess differs for ' . $date);
}
phase1_check(array_sum($gross) === 2280, 'Gross conservation failed.');
phase1_check(array_sum($explicitDeductions) === 240, 'Expected four explicit refreshments.');
phase1_check(array_sum($expectedNet) === 2040, 'Net conservation failed.');
phase1_check(attendance_report_hours_label(150) === '2 h 30 min', 'Corrected November 25 arithmetic differs.');

$splitDay = phase1_gross_by_date([
    ['2026-11-24 08:00', '2026-11-24 11:00'],
    ['2026-11-24 15:00', '2026-11-24 18:00'],
]);
phase1_check($splitDay['2026-11-24'] === 360, 'Off-duty gap counted.');
// Este contraste acredita la limitación actual; no afirma que el motor ya esté corregido.
$currentEnvelopeNet = attendance_report_worked_after_lunch(attendance_report_diff_minutes('08:00', '18:00'), true);
phase1_check($currentEnvelopeNet === 540, 'Current baseline changed; review the specification.');
phase1_check($currentEnvelopeNet !== $splitDay['2026-11-24'], 'Expected current first/last limitation not found.');
phase1_check(attendance_report_worked_after_lunch(180, true) === 120, 'Current short-interval lunch baseline changed.');

phase1_check(phase1_reference_base('2026-11-27') === 510, 'Weekday reference differs.');
phase1_check(phase1_reference_base('2026-11-28') === 300, 'Saturday reference differs.');
phase1_check(phase1_reference_base('2026-11-29') === 0, 'Sunday reference differs.');
phase1_check(max(0, 360 - phase1_reference_base('2026-11-28')) === 60, 'Saturday accumulation reference differs.');
phase1_check(max(0, 120 - phase1_reference_base('2026-11-29')) === 120, 'Ordinary Sunday reference differs.');

$yearBoundary = phase1_gross_by_date([['2026-12-31 23:00', '2027-01-01 02:00']]);
phase1_check($yearBoundary === ['2026-12-31' => 60, '2027-01-01' => 120], 'Month/year allocation differs.');

// Contraste R2: el resultado actual por autorización existía antes de completar base.
$authorized = attendance_report_overtime_components('08:00', '17:30', '07:30', '14:30', true);
$unauthorized = attendance_report_overtime_components('08:00', '17:30', '07:30', '14:30', false);
phase1_check($authorized['early_minutes'] === 30, 'Authorized early baseline changed.');
phase1_check($unauthorized['early_minutes'] === 0, 'Unauthorized early time credited.');
phase1_check(phase1_reference_extra('2026-11-25', 360) === 0, 'R2 must have zero ordinary extra below quota.');
$atTolerance = attendance_report_overtime_components('08:00', '17:30', '08:00', '17:45', false);
$beyondTolerance = attendance_report_overtime_components('08:00', '17:30', '08:00', '17:46', false);
phase1_check($atTolerance['exit_minutes'] === 0, 'Current exit threshold changed.');
phase1_check($beyondTolerance['exit_minutes'] === 16, 'Current exit credit changed.');

// Diferencias a conservar o resolver, no cambios a las reglas en esta fase.
$restBook = attendance_report_hours_ledger([
    ['date' => '2026-11-28', 'calendar_type' => 'rest', 'rest_kind' => 'hours'],
], '2026-11', '2026-11', 0, '2026-11-30');
phase1_check($restBook['2026-11']['redeemed_minutes'] === 360, 'Saturday redemption baseline changed.');
$holiday = attendance_holiday_apply_multiplier(570, 30, 16, true);
phase1_check($holiday['worked_minutes'] === 570, 'Holiday must preserve hours actually worked.');
phase1_check($holiday['early_overtime_minutes'] === 60 && $holiday['exit_overtime_minutes'] === 32, 'Holiday components changed.');
$holidayExample = attendance_holiday_apply_multiplier(1380, 0, 1020, true);
phase1_check($holidayExample['early_overtime_minutes'] + $holidayExample['exit_overtime_minutes'] === 2040, 'Holiday must credit only the 34 overtime hours from the record.');

// R1 cerrada: ventanas ficticias, sin imponer horas globales a horarios reales.
$clientBreaks = [
    ['2026-11-25 12:00', '2026-11-25 13:00'],
    ['2026-11-26 01:00', '2026-11-26 02:00'],
    ['2026-11-26 12:00', '2026-11-26 13:00'],
    ['2026-11-27 01:00', '2026-11-27 02:00'],
];
$clientNet = phase1_reference_net($clientIntervals, $clientBreaks);
phase1_check($clientNet['deductions'] === $explicitDeductions, 'Configured reference breaks do not reproduce approved deductions.');
phase1_check($clientNet['net'] === $expectedNet, 'Configured reference breaks do not reproduce client net.');
foreach ($clientNet['net'] as $date => $minutes) {
    phase1_check(phase1_reference_extra($date, $minutes) === $expectedAccumulationExtra[$date], 'R2 client daily extra differs.');
}
$dayBreak = [['2026-11-24 12:00', '2026-11-24 13:00']];
$continuous = phase1_reference_net([['2026-11-24 08:00', '2026-11-24 15:00']], $dayBreak);
phase1_check($continuous['net']['2026-11-24'] === 360, 'Full reference shift must deduct one hour.');
$paused = phase1_reference_net([
    ['2026-11-24 08:00', '2026-11-24 11:00'],
    ['2026-11-24 15:00', '2026-11-24 18:00'],
], $dayBreak);
phase1_check($paused['deductions'] === [] && $paused['net']['2026-11-24'] === 360, 'Lunch already in off-duty gap deducted again.');
$halfPause = phase1_reference_net([
    ['2026-11-24 08:00', '2026-11-24 12:30'],
    ['2026-11-24 13:00', '2026-11-24 15:00'],
], $dayBreak);
phase1_check($halfPause['gross']['2026-11-24'] === 390, 'Partial lunch pause gross differs.');
phase1_check($halfPause['deductions']['2026-11-24'] === 30 && $halfPause['net']['2026-11-24'] === 360, 'Partial lunch pause must deduct only remainder.');
$short = phase1_reference_net([['2026-11-24 08:00', '2026-11-24 11:00']], $dayBreak);
phase1_check($short['net']['2026-11-24'] === 180 && $short['deductions'] === [], 'Short shift outside lunch window penalized.');
$duplicateWindow = phase1_reference_net([['2026-11-24 08:00', '2026-11-24 15:00']], array_merge($dayBreak, $dayBreak));
phase1_check($duplicateWindow['deductions']['2026-11-24'] === 60, 'Reference lunch deducted twice.');
$noBreak = phase1_reference_net([['2026-11-24 08:00', '2026-11-24 15:00']], []);
phase1_check($noBreak['net']['2026-11-24'] === 420, 'No-break configuration must preserve gross.');
$crossBreak = phase1_reference_net(
    [['2026-12-31 23:00', '2027-01-01 02:00']],
    [['2026-12-31 23:30', '2027-01-01 00:30']]
);
phase1_check($crossBreak['deductions'] === ['2026-12-31' => 30, '2027-01-01' => 30], 'Break must follow real dates.');
phase1_check($crossBreak['net'] === ['2026-12-31' => 30, '2027-01-01' => 90], 'Net must follow month/year boundary.');
phase1_check(phase1_reference_extra('2026-11-25', 510) === 0, 'Exact quota must not generate extra.');
phase1_check(phase1_reference_extra('2026-11-25', 520) === 10, 'Accumulation excess must not depend on exit component threshold.');
phase1_check(phase1_reference_extra('2026-11-28', 300) === 0, 'Exact Saturday quota must not generate extra.');
phase1_check(phase1_reference_extra('2026-11-28', 330) === 30, 'Saturday extra reference differs.');
phase1_check(phase1_reference_extra('2026-11-29', 120) === 120, 'Ordinary Sunday extra reference differs.');

echo 'Phase 1: ' . $checks . ' reference/baseline checks passed; no database or attendance writes.' . PHP_EOL;
echo 'Phase 1 decisions recorded: R1 (configured break window), R2 (ordinary extra after daily quota).' . PHP_EOL;
echo 'This does not validate a future multi-interval implementation.' . PHP_EOL;
