<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/simple_xlsx.php';
require_module_access('control_personal.reporte_asistencias');

$workerId = (int) ($_GET['trabajador_id'] ?? 0);
require_personal_own_worker($workerId);
$selectedMonth = trim((string) ($_GET['mes'] ?? ''));
if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $selectedMonth)) {
    $dateFrom = $selectedMonth . '-01';
    $dateTo = (new DateTimeImmutable($dateFrom))->format('Y-m-t');
} else {
    $dateFrom = trim((string) ($_GET['desde'] ?? ''));
    $dateTo = trim((string) ($_GET['hasta'] ?? ''));
}
if ($workerId <= 0 || !attendance_report_valid_period($dateFrom, $dateTo)) {
    http_response_code(422); exit('Parámetros del reporte no válidos.');
}

$report = attendance_report_build($dateFrom, $dateTo, $workerId);
$worker = $report['worker'];
if (!$worker) { http_response_code(404); exit('Trabajador no encontrado.'); }
$assignment = $report['assignment'];
$summary = $report['summary'];
$rows = attendance_report_visible_rows($report['individual_rows']);
$note = $report['note'];
$trips = $report['trips'] ?? [];
$tripsByDate = attendance_report_trips_by_date($trips);
$month = substr($dateFrom, 0, 7);
$monthNames = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$monthLabel = $monthNames[(int) substr($month, 5, 2)] . ' ' . substr($month, 0, 4);
$previousDate = (new DateTimeImmutable($dateFrom))->modify('-1 month');
$previousMonthLabel = $monthNames[(int) $previousDate->format('n')] . ' ' . $previousDate->format('Y');
$days = $report['monthly_day_summary'][$month] ?? [];
$hoursBook = attendance_report_build_hours_ledger($workerId, $month, $report['daily_classification']);
$hours = $hoursBook['current'];
$hourPurchases = attendance_report_hour_purchases($workerId, $dateFrom, $dateTo);
$hourDiscounts = attendance_report_hour_discounts($workerId, $dateFrom, $dateTo);
$workedDays = (int) ($days['worked'] ?? 0);
$completedDays = 0;
foreach ($report['daily_classification'] as $classifiedDay) {
    if (str_starts_with((string) $classifiedDay['date'], $month) && !empty($classifiedDay['worked'])
        && (!empty($classifiedDay['has_exit']) || !empty($classifiedDay['segment_worked']))) $completedDays++;
}
$punctuality = $workedDays > 0 ? round(100 * ($workedDays - (int) ($days['late'] ?? 0)) / $workedDays) : 0;
$completion = $workedDays > 0 ? round(100 * $completedDays / $workedDays) : 0;
$hoursLabel = static fn(string $key): string => attendance_report_hours_label((int) ($hours[$key] ?? 0));
$daysLabel = static fn(string $key): string => attendance_report_days_label((int) ($hours[$key] ?? 0));

$summaryRows = [];
$summaryRows[] = xlsx_row(1, [xlsx_cell(1, 1, 'REPORTE INDIVIDUAL DE ASISTENCIA', 2)], 28);
$summaryRows[] = xlsx_row(2, [xlsx_cell(1, 2, 'Periodo'), xlsx_cell(2, 2, date('d/m/Y', strtotime($dateFrom)) . ' al ' . date('d/m/Y', strtotime($dateTo))), xlsx_cell(5, 2, 'Generado'), xlsx_cell(6, 2, date('d/m/Y H:i'))]);
$summaryRows[] = xlsx_row(4, [xlsx_cell(1, 4, 'DATOS DEL TRABAJADOR', 1)], 22);
$summaryRows[] = xlsx_row(5, [xlsx_cell(1, 5, 'Trabajador', 3), xlsx_cell(2, 5, $worker['full_name'], 9), xlsx_cell(3, 5, 'Documento', 3), xlsx_cell(4, 5, $worker['document_number'], 9), xlsx_cell(5, 5, 'Empresa', 3), xlsx_cell(6, 5, $worker['company'] ?: '-', 9)], 30);
$summaryRows[] = xlsx_row(6, [xlsx_cell(1, 6, 'Cargo', 3), xlsx_cell(2, 6, $worker['positions'] ?: '-', 9), xlsx_cell(3, 6, 'Horario', 3), xlsx_cell(4, 6, $assignment['schedule_name'] ?? '-', 9), xlsx_cell(5, 6, 'Días registrados', 3), xlsx_cell(6, 6, count($report['daily_classification']), 9, true)], 30);
$summaryRows[] = xlsx_row(8, [xlsx_cell(1, 8, 'RESUMEN MENSUAL DE DÍAS · ' . mb_strtoupper($monthLabel, 'UTF-8'), 1)], 22);
$summaryRows[] = xlsx_row(9, [xlsx_cell(1, 9, 'Puntualidad', 3), xlsx_cell(2, 9, $punctuality . '%', 9), xlsx_cell(3, 9, 'Jornadas finalizadas', 3), xlsx_cell(4, 9, $completion . '%', 9), xlsx_cell(5, 9, 'Días trabajados', 4), xlsx_cell(6, 9, $workedDays, 4, true)], 28);
$summaryRows[] = xlsx_row(10, [xlsx_cell(1, 10, 'Asistencia regular', 3), xlsx_cell(2, 10, $days['regular'] ?? 0, 9, true), xlsx_cell(3, 10, 'No concluidos', 3), xlsx_cell(4, 10, $days['incomplete'] ?? 0, 9, true), xlsx_cell(5, 10, 'Tardanzas', 5), xlsx_cell(6, 10, $days['late'] ?? 0, 5, true)], 28);
$summaryRows[] = xlsx_row(11, [xlsx_cell(1, 11, 'Feriados', 3), xlsx_cell(2, 11, $days['holiday'] ?? 0, 9, true), xlsx_cell(3, 11, 'No laborables', 3), xlsx_cell(4, 11, $days['non_working'] ?? 0, 9, true), xlsx_cell(5, 11, 'Vacaciones', 7), xlsx_cell(6, 11, $days['vacation'] ?? 0, 7, true)], 28);
$summaryRows[] = xlsx_row(12, [xlsx_cell(1, 12, 'Faltas', 6), xlsx_cell(2, 12, $days['absent'] ?? 0, 6, true), xlsx_cell(3, 12, 'Descansos', 3), xlsx_cell(4, 12, $days['rest'] ?? 0, 9, true), xlsx_cell(5, 12, 'Pendientes', 3), xlsx_cell(6, 12, $days['pending'] ?? 0, 9, true)], 28);
$summaryRows[] = xlsx_row(13, [xlsx_cell(1, 13, 'A cuenta de horas', 3), xlsx_cell(2, 13, $days['rest_hours'] ?? 0, 9, true), xlsx_cell(3, 13, 'Régimen laboral', 3), xlsx_cell(4, 13, $days['rest_regime'] ?? 0, 9, true), xlsx_cell(5, 13, 'Sin clasificar', 3), xlsx_cell(6, 13, $days['rest_unclassified'] ?? 0, 9, true)], 28);
$summaryRows[] = xlsx_row(14, [xlsx_cell(1, 14, 'Días Extra (DE)', 3), xlsx_cell(2, 14, $hoursLabel('extra_day_minutes'), 9), xlsx_cell(3, 14, 'Feriado ×2 (horario neto)', 3), xlsx_cell(4, 14, $hoursLabel('holiday_overtime_minutes'), 9), xlsx_cell(5, 14, 'Horas compradas', 3), xlsx_cell(6, 14, $hoursLabel('purchased_minutes'), 9)], 28);
$summaryRows[] = xlsx_row(15, [xlsx_cell(1, 15, 'LIBRO MENSUAL DE HORAS', 1)], 22);
$summaryRows[] = xlsx_row(16, [xlsx_cell(1, 16, 'Horas trabajadas', 3), xlsx_cell(2, 16, $hoursLabel('worked_minutes'), 9), xlsx_cell(3, 16, 'Extra por entrada', 3), xlsx_cell(4, 16, $hoursLabel('early_overtime_minutes'), 9), xlsx_cell(5, 16, 'Extra por salida', 3), xlsx_cell(6, 16, $hoursLabel('exit_overtime_minutes'), 9)], 28);
$summaryRows[] = xlsx_row(17, [xlsx_cell(1, 17, 'HEMP · ' . $previousMonthLabel, 3), xlsx_cell(2, 17, $hoursLabel('opening_minutes'), 9), xlsx_cell(3, 17, 'Extras · ' . $monthLabel, 4), xlsx_cell(4, 17, $hoursLabel('overtime_minutes'), 4), xlsx_cell(5, 17, 'H. canjeadas · ' . $monthLabel, 5), xlsx_cell(6, 17, $hoursLabel('redeemed_minutes'), 5)], 32);
$summaryRows[] = xlsx_row(18, [xlsx_cell(1, 18, 'Horas extras vigentes', 4), xlsx_cell(2, 18, $hoursLabel('closing_minutes'), 4), xlsx_cell(3, 18, 'Días canjeados (sábados 6 h; otros 8 h 30 min)', 3), xlsx_cell(4, 18, $hours['redeemed_days'], 9, true), xlsx_cell(5, 18, 'Canjes futuros sin descontar', 3), xlsx_cell(6, 18, $hours['planned_redemption_days'], 9, true)], 34);
$summaryRows[] = xlsx_row(19, [xlsx_cell(1, 19, 'HEMP (días)', 3), xlsx_cell(2, 19, $daysLabel('opening_minutes'), 9), xlsx_cell(3, 19, 'H. canjeadas (días)', 3), xlsx_cell(4, 19, $daysLabel('redeemed_minutes'), 9), xlsx_cell(5, 19, 'Vigentes (días)', 3), xlsx_cell(6, 19, $daysLabel('closing_minutes'), 9)], 28);
$summaryRows[] = xlsx_row(20, [xlsx_cell(1, 20, 'Horas de descuento (+ saldo)', 3), xlsx_cell(2, 20, $hoursLabel('discounted_minutes'), 9), xlsx_cell(3, 20, 'Días Extra', 3), xlsx_cell(4, 20, $hours['extra_day_count'] ?? 0, 9, true), xlsx_cell(5, 20, 'Extra por acumulación', 3), xlsx_cell(6, 20, $hoursLabel('accumulation_overtime_minutes'), 9)], 28);
$summaryRows[] = xlsx_row(21, [xlsx_cell(1, 21, 'OBSERVACIÓN GENERAL DEL RESPONSABLE', 1)], 22);
$summaryRows[] = xlsx_row(22, [xlsx_cell(1, 22, $note['observation'] ?? 'Sin observaciones.', 9)], 45);
$summaryRows[] = xlsx_row(23, [xlsx_cell(1, 23, $month === '2026-10' && !empty($hoursBook['opening_adjustment']) ? 'HEMP ajustado para octubre; septiembre no cambia.' : 'DE: tiempo neto trabajado; x2 si está activado', 9)], 22);
$headers = ['Fecha', 'Día', 'Horario', 'Tolerancia', 'Proyecto', 'Lugar de entrada', 'Lugar de salida', 'Entrada', 'Salida', 'Tiempo', 'Horas trabajadas', 'Horas extras', 'Tardanza', 'Est. de asist.', 'Estado de jornada'];
$summaryRows[] = xlsx_row(24, [xlsx_cell(1, 24, 'DETALLE DIARIO DE ASISTENCIA', 1)], 24);
$headerCells = [];
foreach ($headers as $index => $header) $headerCells[] = xlsx_cell($index + 1, 25, $header, 1);
$summaryRows[] = xlsx_row(25, $headerCells, 25);
$excelRow = 26;
foreach ($rows as $row) {
    $stateStyle = !empty($row['purchased_day']) ? 5 : match ($row['state_key']) { 'attended' => 4, 'late' => 5, 'absent', 'incomplete' => 6, 'vacation' => 7, default => 9 };
    $dayTrips = $tripsByDate[(string) $row['date']] ?? [];
    $entryRoute = (string) $row['entry_location'];
    foreach ($dayTrips as $trip) $entryRoute .= "\n→ " . (string) $trip['first_destination'];
    $entryLabel = $row['entry'] . ($row['entry_administrative'] ? ' | Administrativa; por ' . ($row['entry_administrative_actor'] ?: 'Administrador') . '; motivo: ' . ($row['entry_administrative_reason'] ?: '-') : '');
    $exitLabel = $row['exit'] . (!empty($row['exit_at']) ? ' | ' . attendance_report_stamp_date($row['exit_at']) : '') . ($row['exit_administrative'] ? ' | Administrativa; por ' . ($row['exit_administrative_actor'] ?: 'Administrador') . '; motivo: ' . ($row['exit_administrative_reason'] ?: '-') : '');
    $timeLabel = isset($row['elapsed_minutes']) ? attendance_report_minutes_label((int) $row['elapsed_minutes']) : '-';
    if (!empty($row['mark_pairs'])) {
        $pairs = array_reverse($row['mark_pairs']);
        $formatPair = static function (array $pair, string $type) use ($row): string {
            $display = attendance_report_pair_display($pair, (string) $row['date'], $type);
            $detail = $pair[$type . '_at'] !== '' ? preg_replace('/^(Entrada|Salida): /', '', $display['detail']) : '';
            return $display['time'] . (!empty($pair[$type . '_administrative']) ? ' (Adm.)' : '') . "\n" . $detail;
        };
        $entryLabel = implode("\n", array_map(static fn(array $pair): string => $formatPair($pair, 'entry'), $pairs));
        $exitLabel = implode("\n", array_map(static fn(array $pair): string => $formatPair($pair, 'exit'), $pairs));
        $timeLabel = implode("\n", array_map(static fn(array $pair): string =>
            (isset($pair['gross_minutes_on_date']) ? attendance_report_minutes_label((int) $pair['gross_minutes_on_date']) : '-') . "\n", $pairs));
    }
    $values = [date('d/m/Y', strtotime($row['date'])), $row['weekday'], $row['schedule'], $row['tolerance_minutes'] !== null ? $row['tolerance_minutes'].' min' : '-', $row['project'] ?? '-', $entryRoute, $row['exit_location'], $entryLabel, $exitLabel,
        $row['late_minutes'] ? attendance_report_minutes_label((int) $row['late_minutes']) : '-',
        $row['overtime_minutes'] ? 'Total: ' . attendance_report_minutes_label((int) $row['overtime_minutes']) . (!empty($row['overtime_double_applied']) ? "\nBase " . attendance_report_minutes_label((int) $row['base_overtime_minutes']) . ' x2' : '') . (!empty($row['extra_day_minutes']) ? "\nDía Extra: " . attendance_report_minutes_label((int) $row['extra_day_minutes']) : '') . (!empty($row['holiday_overtime_minutes']) ? "\nFeriado x2: " . attendance_report_minutes_label((int) $row['holiday_overtime_minutes']) . "\nSegún horario neto" : '') . "\nEntrada" . (!empty($row['holiday_double_applied']) && $row['early_overtime_minutes'] > 0 ? ' x2' : '') . ': ' . attendance_report_minutes_label((int) $row['early_overtime_minutes']) . "\nSalida" . (!empty($row['holiday_double_applied']) && $row['exit_overtime_minutes'] > 0 ? ' x2' : '') . ': ' . attendance_report_minutes_label((int) $row['exit_overtime_minutes']) : '-',
        (($row['entry'] !== '-' && $row['exit'] !== '-') || !empty($row['holiday_schedule_credit'])) ? attendance_report_minutes_label((int) $row['worked_minutes']) . ((($row['entry'] !== '-' && $row['exit'] !== '-') && ($row['calendar_event_type'] ?? '') === 'holiday') ? "\nMarcación neta" : (!empty($row['holiday_double_applied']) ? "\nHorario x2 por feriado" : '')) . (!empty($row['holiday_schedule_credit']) ? "\nCrédito de feriado según horario" : '') . (!empty($row['lunch_deduction_minutes']) ? "\nAlmuerzo -" . attendance_report_minutes_label((int) $row['lunch_deduction_minutes']) : '') : '-',
        ($row['state_code'] === 'PEN' ? '' : $row['state_code']), $row['journey_label']];
    if (!empty($row['accumulation_overtime_minutes'])) {
        $values[10] .= "\nAcumulación: " . attendance_report_minutes_label((int) $row['accumulation_overtime_minutes']);
    }
    if (!empty($row['segment_worked']) && $values[11] === '-') {
        $values[11] = attendance_report_minutes_label((int) $row['worked_minutes']);
    }
    if (count($row['mark_pairs'] ?? []) > 1) $values[11] .= "\nHoras de esta fecha · " . count($row['mark_pairs']) . ' tramos';
    if (!empty($row['hour_adjustment_applied'])) $values[11] .= "\nAjuste +1 h";
    if (!empty($row['holiday_cross_date_review'])) {
        $values[11] .= "\nRevisar crédito de feriado nocturno";
    }
    $values = array_merge(array_slice($values, 0, 9), [$timeLabel, $values[11], $values[10], $values[9], $values[12], $values[13]]);
    $cells = [];
    foreach ($values as $index => $value) $cells[] = xlsx_cell($index + 1, $excelRow, $value, $index === 13 ? $stateStyle : 9);
    $detailHeight = max((mb_strlen((string) $values[4]) > 42 || $row['entry_administrative'] || $row['exit_administrative']) ? 38 : 25, $row['overtime_minutes'] > 0 ? ((!empty($row['holiday_overtime_minutes']) ? 86 : 54) + (!empty($row['extra_day_minutes']) ? 16 : 0) + (!empty($row['accumulation_overtime_minutes']) ? 16 : 0) + (!empty($row['overtime_double_applied']) ? 16 : 0)) : 25, 17 * (count($dayTrips) + 1), 30 * count($row['mark_pairs'] ?? []));
    $summaryRows[] = xlsx_row($excelRow, $cells, $detailHeight);
    $excelRow++;
}
if (!$rows) $summaryRows[] = xlsx_row(26, [xlsx_cell(1, 26, 'No hay jornadas en el periodo seleccionado.', 9)]);
$extraMerge = '';
if ($trips) {
    $sectionRow = $excelRow + 1;
    $summaryRows[] = xlsx_row($sectionRow, [xlsx_cell(1,$sectionRow,'DESPLAZAMIENTOS LABORALES',1)],24);
    $extraMerge = '<mergeCell ref="A'.$sectionRow.':O'.$sectionRow.'"/>';
    $excelRow = $sectionRow + 1;
    $tripHeaders=['Fecha','Horario','Inicio','Fin','Duración','Origen','Destino','Proyecto','Estado'];
    $cells=[]; foreach($tripHeaders as $index=>$header)$cells[]=xlsx_cell($index+1,$excelRow,$header,1);
    $summaryRows[]=xlsx_row($excelRow,$cells,25); $excelRow++;
    foreach($trips as $trip){
        $incident=($trip['completion_type']??'')==='returned_without_arrival';
        $registered=($trip['status']??'')==='registrado';
        $project=($trip['project_name']?:($registered?'-':(($trip['status']??'')!=='finalizado'?'Pendiente':'-'))).($incident?' | Llegada no confirmada: '.($trip['exception_reason']?:'Sin detalle'):'');
        $status=$registered?'Registrado':(($trip['status']??'')!=='finalizado'?'En curso':($incident?'Regreso con incidencia':'Finalizado'));
        $values=[date('d/m/Y',strtotime($trip['trip_date'])),$trip['schedule_label'],date('H:i',strtotime($trip['started_at'])),$trip['ended_at']?date('H:i',strtotime($trip['ended_at'])):'-',$trip['duration_label'],
            $trip['location_name'],$trip['first_destination'],$project,$status];
        $cells=[];foreach($values as $index=>$value)$cells[]=xlsx_cell($index+1,$excelRow,$value,9);
        $summaryRows[]=xlsx_row($excelRow,$cells,mb_strlen(implode(' ',$values))>100?42:28);$excelRow++;
    }
}
$purchaseSectionRow = $excelRow + 1;
$summaryRows[] = xlsx_row($purchaseSectionRow, [
    xlsx_cell(1, $purchaseSectionRow, 'HORAS COMPRADAS · ' . mb_strtoupper($monthLabel, 'UTF-8'), 1)
], 24);
$purchaseMerge = '<mergeCell ref="A' . $purchaseSectionRow . ':E' . $purchaseSectionRow . '"/>';
$excelRow = $purchaseSectionRow + 1;
$purchaseHeaders = ['Fecha', 'Cantidad', 'Precio por unidad', 'Total', 'Registrado por'];
$cells = [];
foreach ($purchaseHeaders as $index => $header) {
    $cells[] = xlsx_cell($index + 1, $excelRow, $header, 1);
}
$summaryRows[] = xlsx_row($excelRow, $cells, 25);
$excelRow++;
if ($hourPurchases) {
    foreach ($hourPurchases as $purchase) {
        $purchaseIsDay = (string) ($purchase['purchase_unit'] ?? 'hour') === 'day';
        $purchaseQuantity = (float) ($purchase['quantity_decimal'] ?? $purchase['hours_decimal']);
        $values = [
            date('d/m/Y', strtotime((string) $purchase['purchase_date'])),
            number_format($purchaseQuantity, 2, '.', '') . ($purchaseIsDay ? ' día(s)' : ' h'),
            'S/ ' . number_format((float) $purchase['hourly_rate'], 2, '.', ',') . ($purchaseIsDay ? ' por día' : ' por hora'),
            'S/ ' . number_format((float) $purchase['total_amount'], 2, '.', ','),
            (string) ($purchase['registered_by'] ?: '—'),
        ];
        $cells = [];
        foreach ($values as $index => $value) {
            $cells[] = xlsx_cell($index + 1, $excelRow, $value, 9);
        }
        $summaryRows[] = xlsx_row($excelRow, $cells, 25);
        $excelRow++;
    }
} else {
    $summaryRows[] = xlsx_row($excelRow, [
        xlsx_cell(1, $excelRow, 'No hay horas compradas en el período seleccionado.', 9)
    ], 24);
    $excelRow++;
}
$discountSectionRow = $excelRow + 1;
$summaryRows[] = xlsx_row($discountSectionRow, [xlsx_cell(1, $discountSectionRow, 'DESCUENTOS · ' . mb_strtoupper($monthLabel, 'UTF-8'), 1)], 24);
$discountMerge = '<mergeCell ref="A' . $discountSectionRow . ':E' . $discountSectionRow . '"/>';
$excelRow = $discountSectionRow + 1;
  $discountHeaders = ['Fecha', 'Precio', 'Cantidad', 'Monto a descontar', 'Registrado por'];
$cells = [];
foreach ($discountHeaders as $index => $header) $cells[] = xlsx_cell($index + 1, $excelRow, $header, 1);
$summaryRows[] = xlsx_row($excelRow, $cells, 25);
$excelRow++;
foreach ($hourDiscounts as $discount) {
      $discountIsDay = (string) ($discount['discount_unit'] ?? 'hour') === 'day';
      $discountQuantity = (float) ($discount['quantity_decimal'] ?? $discount['hours_decimal']);
    $values = [date('d/m/Y', strtotime((string) $discount['discount_date'])),
          'S/ ' . number_format((float) $discount['hourly_rate'], 2, '.', ',') . ($discountIsDay ? ' por día' : ' por hora'),
          number_format($discountQuantity, 2, '.', '') . ($discountIsDay ? ' día(s)' : ' h'),
        'S/ ' . number_format((float) $discount['total_amount'], 2, '.', ','),
        (string) ($discount['registered_by'] ?: '—')];
    $cells = [];
    foreach ($values as $index => $value) $cells[] = xlsx_cell($index + 1, $excelRow, $value, 9);
    $summaryRows[] = xlsx_row($excelRow, $cells, 25);
    $excelRow++;
}
if (!$hourDiscounts) {
    $summaryRows[] = xlsx_row($excelRow, [xlsx_cell(1, $excelRow, 'No hay descuentos en el período seleccionado.', 9)], 24);
    $excelRow++;
}
$lastRow = max(25, $excelRow - 1);
$mergeCount = ($trips ? 8 : 7) + 2;
$extraMerge .= $purchaseMerge . $discountMerge;
$sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><dimension ref="A1:O' . $lastRow . '"/><sheetViews><sheetView workbookViewId="0" showGridLines="0" zoomScale="90"/></sheetViews><cols><col min="1" max="1" width="25" customWidth="1"/><col min="2" max="2" width="20" customWidth="1"/><col min="3" max="3" width="29" customWidth="1"/><col min="4" max="4" width="20" customWidth="1"/><col min="5" max="5" width="42" customWidth="1"/><col min="6" max="7" width="25" customWidth="1"/><col min="8" max="9" width="46" customWidth="1"/><col min="10" max="10" width="18" customWidth="1"/><col min="11" max="11" width="30" customWidth="1"/><col min="12" max="12" width="19" customWidth="1"/><col min="13" max="13" width="25" customWidth="1"/><col min="14" max="15" width="25" customWidth="1"/></cols><sheetData>' . implode('', $summaryRows) . '</sheetData><mergeCells count="'.$mergeCount.'"><mergeCell ref="A1:F1"/><mergeCell ref="A4:F4"/><mergeCell ref="A8:F8"/><mergeCell ref="A15:F15"/><mergeCell ref="A20:F20"/><mergeCell ref="A21:F21"/><mergeCell ref="A23:O23"/>'.$extraMerge.'</mergeCells></worksheet>';

$content = xlsx_package($sheet);
$safeName = trim((string) preg_replace('/[^a-z0-9_-]+/i', '_', (string) $worker['full_name']), '_');
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="reporte_asistencia_' . $safeName . '_' . $dateFrom . '_' . $dateTo . '.xlsx"');
header('Content-Length: ' . strlen($content));
header('Cache-Control: private, max-age=0, must-revalidate');
echo $content;
