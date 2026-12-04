<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';
require_once __DIR__ . '/../includes/attendance_report_data.php';
require_once __DIR__ . '/../includes/security.php';

function phase7_sheet_xml(string $xlsx): string
{
    $offset = 0;
    while (substr($xlsx, $offset, 4) === "PK\x03\x04") {
        $header = unpack('vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed/vname_length/vextra_length',
            substr($xlsx, $offset + 4, 26));
        if (!$header) break;
        $name = substr($xlsx, $offset + 30, $header['name_length']);
        $dataAt = $offset + 30 + $header['name_length'] + $header['extra_length'];
        if ($name === 'xl/worksheets/sheet1.xml') {
            $xml = gzinflate(substr($xlsx, $dataAt, $header['compressed']));
            if ($xml === false) throw new RuntimeException('No se pudo leer la hoja Excel.');
            return $xml;
        }
        $offset = $dataAt + $header['compressed'];
    }
    throw new RuntimeException('El Excel no contiene la hoja de asistencia.');
}

function phase7_cell(DOMXPath $xpath, string $reference): string
{
    $node = $xpath->query("//x:c[@r='{$reference}']/x:is/x:t")->item(0);
    return $node ? $node->textContent : '';
}

$pdo = db();
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$token = 'PHASE7_' . bin2hex(random_bytes(6));
$previousUser = $_SESSION['user'] ?? null;
$previousGet = $_GET;
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $workerId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $place = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();
    $schedules = [];
    $assignments = [];
    foreach (['day', 'night'] as $kind) {
        $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token . '_' . $kind]);
        $schedules[$kind] = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO attendance_schedule_days(schedule_id,day_of_week,entry_time,entry_start,entry_end,
            break_start,break_end,break_policy,exit_time,exit_start,status) VALUES(?,?,?,?,?,?,?,?,?,?,1)')
            ->execute([$schedules[$kind], 1,
                $kind === 'day' ? '08:00:00' : '20:00:00',
                $kind === 'day' ? '07:00:00' : '19:00:00',
                $kind === 'day' ? '08:15:00' : '20:15:00',
                $kind === 'day' ? null : '01:00:00',
                $kind === 'day' ? null : '02:00:00',
                $kind === 'day' ? 'none' : 'window',
                $kind === 'day' ? '17:30:00' : '05:00:00',
                $kind === 'day' ? '17:30:00' : '05:00:00']);
        $pdo->prepare("INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,project_id,valid_from,valid_until,status,activity)
            VALUES(?,?,?,?,'2026-11-30','2026-11-30',1,?)")
            ->execute([$workerId, $place, $schedules[$kind], $project, $token]);
        $assignments[$kind] = (int) $pdo->lastInsertId();
    }
    $insert = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path)
        VALUES(?,?,?,?,?,?,?,?,?,0,0,5,?)');
    $mark = static function (string $type, string $stamp, string $kind) use
        ($insert, $pdo, $assignments, $workerId, $place, $schedules, $project, $token): int {
        $insert->execute([$assignments[$kind], $workerId, $place, $schedules[$kind], $project,
            $type, '2026-11-30', substr($stamp, 11), $stamp, 'fixture/' . $token . '.jpg']);
        return (int) $pdo->lastInsertId();
    };
    foreach ([
        ['2026-11-30 08:00:00', '2026-11-30 11:00:00', 'day'],
        ['2026-11-30 15:00:00', '2026-11-30 18:00:00', 'day'],
        ['2026-11-30 20:00:00', '2026-12-01 05:00:00', 'night'],
    ] as [$entryAt, $exitAt, $kind]) {
        $entry = $mark('entrada', $entryAt, $kind);
        attendance_segments_attach($pdo, $entry, 'entry');
        $exit = $mark('salida', $exitAt, $kind);
        attendance_segments_attach($pdo, $exit, 'exit', $entry);
    }
    $pdo->prepare("INSERT INTO attendance_hour_purchases
        (purchase_date,purchase_unit,quantity_decimal,hours_decimal,hourly_rate,total_amount,purchased_minutes,worker_id)
        VALUES('2026-11-30','hour',1,1,0,0,60,?)")->execute([$workerId]);
    $pdo->prepare("INSERT INTO attendance_hour_discounts
        (discount_date,discount_unit,quantity_decimal,hours_decimal,hourly_rate,total_amount,discounted_minutes,worker_id)
        VALUES('2026-11-30','hour',0.5,0.5,0,0,30,?)")->execute([$workerId]);

    $november = attendance_report_build('2026-11-01', '2026-11-30', $workerId);
    $december = attendance_report_build('2026-12-01', '2026-12-01', $workerId);
    $novDay = array_values(array_filter($november['individual_rows'],
        static fn(array $row): bool => $row['date'] === '2026-11-30'))[0];
    $decDay = $december['individual_rows'][0];
    $check(count($novDay['mark_pairs']) === 3 && $novDay['worked_minutes'] === 540,
        'Detalle de noviembre: tres parejas y 9 h netas.');
    $check(count($decDay['mark_pairs']) === 1 && $decDay['worked_minutes'] === 300
        && $decDay['mark_pairs'][0]['starts_previous_day'],
        'Detalle de diciembre: 5 h netas del turno previo sin alcanzar el umbral de almuerzo.');
    $check($novDay['accumulation_overtime_minutes'] === 30 && $decDay['accumulation_overtime_minutes'] === 0,
        'La acumulación diaria concede 30 min en noviembre y ninguna extra en diciembre.');

    $novBook = attendance_report_build_hours_ledger($workerId, '2026-11', $november['daily_classification']);
    $decBook = attendance_report_build_hours_ledger($workerId, '2026-12', $december['daily_classification']);
    $check($novBook['current']['worked_minutes'] === 540 && $novBook['current']['closing_minutes'] === 0
        && $novBook['current']['purchased_minutes'] === 60 && $novBook['current']['discounted_minutes'] === 30,
        'Noviembre: 30 min extras − 60 comprados + 30 descontados = 0 min vigentes.');
    $check($decBook['current']['opening_minutes'] === 0 && $decBook['current']['worked_minutes'] === 300
        && $decBook['current']['closing_minutes'] === 0,
        'Diciembre recibe el saldo anterior y cuatro horas trabajadas sin nuevas extras.');

    $_SESSION['user'] = ['id' => 0, 'name' => 'Prueba ficticia', 'role' => 'Administrador', 'email' => 'prueba@example.invalid'];
    $_GET = ['mes' => '2026-11', 'trabajador_id' => $workerId];
    ob_start();
    include __DIR__ . '/../modulos/control_personal/reporte_asistencias.php';
    $screen = (string) ob_get_clean();
    $check(str_contains($screen, '1. 08:00') && str_contains($screen, '2. 15:00')
        && str_contains($screen, '3. 20:00') && str_contains($screen, '3. Continuación') && str_contains($screen, 'Hasta 01/12/2026 05:00'),
        'La pantalla muestra las tres parejas alineadas.');
    $check(!str_contains($screen, 'Configure el refrigerio')
        && !str_contains($screen, 'sin franja de refrigerio configurada'),
        'La pantalla no solicita configurar una franja de almuerzo.');
    $check(str_contains($screen, attendance_report_hours_label(0))
        && str_contains($screen, attendance_report_minutes_label(540)),
        'La pantalla muestra el mismo saldo y acumulado que el cálculo base.');

    ob_start();
    include __DIR__ . '/../servicios/control_personal/descargar_reporte_asistencia.php';
    $pdfBinary = (string) ob_get_clean();
    $pdfHtml = (string) $html;
    $check(str_starts_with($pdfBinary, '%PDF-') && strlen($pdfBinary) > 1000,
        'El PDF se genera con el trabajador ficticio.');
    $check(str_contains($pdfHtml, '1. 08:00') && str_contains($pdfHtml, '2. 15:00')
        && str_contains($pdfHtml, '3. 20:00') && str_contains($pdfHtml, '3. Continuación (Hasta 01/12/2026 05:00)'),
        'El contenido enviado al generador PDF conserva las tres parejas.');
    $check(str_contains($pdfHtml, attendance_report_hours_label(0))
        && str_contains($pdfHtml, attendance_report_minutes_label(540)),
        'El contenido del PDF incluye el saldo y acumulado de pantalla.');

    ob_start();
    include __DIR__ . '/../servicios/control_personal/descargar_reporte_asistencia_excel.php';
    $xlsx = (string) ob_get_clean();
    $check(str_starts_with($xlsx, "PK\x03\x04"), 'El Excel se genera como archivo XLSX.');
    $sheet = new DOMDocument();
    if (!$sheet->loadXML(phase7_sheet_xml($xlsx))) throw new RuntimeException('La hoja Excel no es XML válido.');
    $xpath = new DOMXPath($sheet);
    $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $detailRow = 0;
    foreach ($xpath->query('//x:row') as $row) {
        $number = (int) $row->getAttribute('r');
        if (phase7_cell($xpath, 'A' . $number) === '30/11/2026') { $detailRow = $number; break; }
    }
    $check($detailRow > 0 && phase7_cell($xpath, 'H' . $detailRow) === "1. 08:00 (30/11/2026)\n2. 15:00 (30/11/2026)\n3. 20:00 (30/11/2026)"
        && phase7_cell($xpath, 'I' . $detailRow) === "1. 11:00 (30/11/2026)\n2. 18:00 (30/11/2026)\n3. Continuación (Hasta 01/12/2026 05:00)",
        'Excel: entradas y salidas mantienen la misma alineación.');
    $check(str_contains(phase7_cell($xpath, 'L' . $detailRow), attendance_report_minutes_label(540))
        && phase7_cell($xpath, 'B18') === attendance_report_hours_label(0),
        'Excel: el acumulado diario y saldo mensual coinciden con pantalla y PDF.');

    $_GET = ['mes' => '2026-12', 'trabajador_id' => $workerId];
    ob_start();
    include __DIR__ . '/../modulos/control_personal/reporte_asistencias.php';
    $decScreen = (string) ob_get_clean();
    $check(str_contains($decScreen, '30/11/2026') && !str_contains($decScreen, '(día anterior)') && str_contains($decScreen, '1. Continuación') && str_contains($decScreen, 'Desde 30/11/2026 20:00')
        && str_contains($decScreen, '1. 05:00') && str_contains($decScreen, attendance_report_minutes_label(300)),
        'La pantalla de diciembre muestra el tramo recibido y sus cinco horas netas.');

    ob_start();
    include __DIR__ . '/../servicios/control_personal/descargar_reporte_asistencia.php';
    $decPdf = (string) ob_get_clean();
    $decPdfHtml = (string) $html;
    $check(str_starts_with($decPdf, '%PDF-') && str_contains($decPdfHtml, 'Continuación (Desde 30/11/2026 20:00)')
        && str_contains($decPdfHtml, attendance_report_minutes_label(300))
        && str_contains($decPdfHtml, attendance_report_hours_label(0)),
        'El PDF de diciembre conserva el tramo y saldo mensual.');

    ob_start();
    include __DIR__ . '/../servicios/control_personal/descargar_reporte_asistencia_excel.php';
    $decXlsx = (string) ob_get_clean();
    $decSheet = new DOMDocument();
    if (!$decSheet->loadXML(phase7_sheet_xml($decXlsx))) throw new RuntimeException('El Excel de diciembre no es válido.');
    $decXpath = new DOMXPath($decSheet);
    $decXpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $check(phase7_cell($decXpath, 'H26') === '1. Continuación (Desde 30/11/2026 20:00)'
        && phase7_cell($decXpath, 'I26') === '1. 05:00 (01/12/2026)'
        && str_contains(phase7_cell($decXpath, 'L26'), attendance_report_minutes_label(300))
        && phase7_cell($decXpath, 'B18') === attendance_report_hours_label(0),
        'Excel de diciembre: tramo nocturno, acumulado y saldo correctos.');
    // Continuación de varios días: el dashboard y un período recortado deben verla.
    $pdo->prepare("UPDATE attendance_marks SET marked_at='2026-12-04 12:45:00',mark_time='12:45:00' WHERE id=?")
        ->execute([$exit]);
    $cutRecords = attendance_segment_records_for_period($pdo, [$workerId], '2026-12-03', '2026-12-03');
    $check(count($cutRecords) === 1 && $cutRecords[0]['entry_at'] === '2026-11-30 20:00:00',
        'Un rango que empieza varios días después de la entrada conserva el tramo que lo cruza.');
    $_GET = ['desde'=>'2026-12-01', 'hasta'=>'2026-12-04', 'empresa_id'=>0, 'trabajador_id'=>$workerId, 'refresh_totals'=>1];
    ob_start();
    include __DIR__ . '/../modulos/control_personal/dashboard_asistencia.php';
    $dashboardHtml = (string) ob_get_clean();
    $dashboardDoc = new DOMDocument();
    @$dashboardDoc->loadHTML('<?xml encoding="UTF-8">' . $dashboardHtml);
    $dashboardXPath = new DOMXPath($dashboardDoc);
    foreach (['2026-12-01','2026-12-02','2026-12-03','2026-12-04'] as $date) {
        $node = $dashboardXPath->query('//td[@data-date-iso="' . $date . '"]')->item(0);
        $check($node instanceof DOMElement && $node->getAttribute('data-code') === 'A'
            && $node->getAttribute('data-continuation-only') === '1'
            && $node->getAttribute('data-manual-enabled') === '0',
            'La continuidad cuenta como asistencia y no crea una marcación nueva: ' . $date);
        $check(count(json_decode($node->getAttribute('data-segment-pairs'), true, 512, JSON_THROW_ON_ERROR)) === 1,
            'El modal debe recibir el tramo con sus fechas reales: ' . $date);
        $check($dashboardXPath->query('.//button[contains(@class,"js-attendance-segments")]', $node)->length === 1,
            'Cada fecha con tramos muestra un botón independiente para abrir su modal: ' . $date);
        $detail = json_decode($node->getAttribute('data-segment-pairs'), true, 512, JSON_THROW_ON_ERROR)[0];
        $check(count($detail) <= 8 && isset($detail['entry_at'], $detail['exit_at'], $detail['entry_location']),
            'El detalle embebido contiene solo los campos necesarios para los modales.');
        $check((int) $node->getAttribute('data-segment-net-minutes') === $dashboardSegmentTotals[$workerId][$date]['net_minutes'],
            'El total del modal usa el neto diario sin sumar redondeos por tramo.');
    }
    $check($attendancePeriodTotals['attendances'] === 4 && $attendancePeriodTotals['absences'] === 0,
        'Los totales reconocen las cuatro fechas de continuidad sin faltas.');
    $check($dashboardXPath->query('//*[@id="attendanceSegmentsModal"]')->length === 1,
        'Hay un solo modal de tramos reutilizado por todas las celdas.');
} finally {
    if (ob_get_level() > 0) ob_end_clean();
    $pdo->rollBack();
    $_GET = $previousGet;
    if ($previousUser === null) unset($_SESSION['user']); else $_SESSION['user'] = $previousUser;
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE document_number=?');
$stmt->execute([$token]);
$check((int) $stmt->fetchColumn() === 0, 'La prueba no debe dejar registros ficticios.');
echo "Phase 7: {$checks} end-to-end checks passed; fixtures rolled back.\n";
