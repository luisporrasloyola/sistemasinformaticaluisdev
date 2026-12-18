<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_calendar.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_labor_cycle.php';
require_once __DIR__ . '/../../includes/attendance_extra_day_dates.php';
require_once __DIR__ . '/../../includes/attendance_work_segments.php';
require_module_access('control_personal.dashboard');

$attendanceLiveVersion = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM attendance_marks')->fetchColumn();
$regimeLiveVersion = 0;
try { $regimeLiveVersion = (int) db()->query('SELECT COALESCE(MAX(id), 0) FROM attendance_labor_regime_audit')->fetchColumn(); }
catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }

$today = date('Y-m-d');
$defaultRangeStart = date('Y-m-01');
$defaultRangeEnd = date('Y-m-t');
$rangeStart = (string) ($_GET['desde'] ?? $defaultRangeStart);
$rangeEnd = (string) ($_GET['hasta'] ?? $defaultRangeEnd);
$personalView = is_personal_role();
$selectedCompanyId = max(0, (int) ($_GET['empresa_id'] ?? 0));
$selectedWorkerId = max(0, (int) ($_GET['trabajador_id'] ?? 0));

if ($personalView) {
    $ownStmt = db()->prepare("SELECT w.id, w.company_id, w.full_name, w.document_number, c.name AS company FROM workers w LEFT JOIN companies c ON c.id = w.company_id WHERE w.id = :id LIMIT 1");
    $ownStmt->execute(['id' => current_user_worker_id() ?? 0]);
    $ownWorker = $ownStmt->fetch();
    $dashboardWorkers = $ownWorker ? [$ownWorker] : [];
    $dashboardCompanies = $ownWorker && (int) $ownWorker['company_id'] > 0 ? [['id' => (int) $ownWorker['company_id'], 'name' => (string) ($ownWorker['company'] ?? '')]] : [];
    $selectedWorkerId = (int) ($ownWorker['id'] ?? 0);
    $selectedCompanyId = (int) ($ownWorker['company_id'] ?? 0);
} else {
    $dashboardCompanies = db()->query('SELECT id, name FROM companies ORDER BY name')->fetchAll();
    $dashboardWorkers = db()->query("SELECT w.id, w.company_id, w.full_name, w.document_number, c.name AS company FROM workers w LEFT JOIN companies c ON c.id = w.company_id ORDER BY w.full_name, w.id")->fetchAll();
    if (!array_key_exists('empresa_id', $_GET)) {
        foreach ($dashboardCompanies as $company) {
            if (mb_strtolower(trim((string) $company['name']), 'UTF-8') === 'life maquinarias') {
                $selectedCompanyId = (int) $company['id'];
                break;
            }
        }
    }
}
$attendanceLocations = db()->query("SELECT id, name FROM attendance_locations WHERE status = 1 ORDER BY name")->fetchAll();
$adminMarkSchedules = is_admin() ? db()->query("SELECT id, name FROM attendance_schedules WHERE status = 1 ORDER BY name")->fetchAll() : [];
$activeScheduleIds = array_fill_keys(array_map('intval', array_column($adminMarkSchedules, 'id')), true);
$markedScheduleLabels = [];
if (is_admin()) {
    $scheduleRows = db()->query("SELECT s.id, s.name, d.day_of_week, d.entry_time, d.entry_start, d.exit_time, d.exit_start
        FROM attendance_schedules s
        LEFT JOIN attendance_schedule_days d ON d.schedule_id = s.id AND d.status = 1")->fetchAll();
    foreach ($scheduleRows as $scheduleRow) {
        $scheduleKey = (int) $scheduleRow['id'];
        $dayKey = (int) ($scheduleRow['day_of_week'] ?? 0);
        $markedScheduleLabels[$scheduleKey][0] = (string) $scheduleRow['name'];
        $entryHour = substr((string) ($scheduleRow['entry_time'] ?? $scheduleRow['entry_start'] ?? ''), 0, 5);
        $exitHour = substr((string) ($scheduleRow['exit_time'] ?? $scheduleRow['exit_start'] ?? ''), 0, 5);
        if ($dayKey > 0) {
            $markedScheduleLabels[$scheduleKey][$dayKey] = (string) $scheduleRow['name']
                . ($entryHour !== '' && $exitHour !== '' ? ' (' . $entryHour . ' - ' . $exitHour . ')' : '');
        }
    }
}
$adminMarkProjects = is_admin() ? db()->query("SELECT id, name FROM attendance_projects WHERE status = 1 ORDER BY name")->fetchAll() : [];
$correctionProjects = is_admin() ? db()->query("SELECT id, name, status FROM attendance_projects ORDER BY name")->fetchAll() : [];
$mobilizationProjectIds = [];
foreach (db()->query('SELECT id, name FROM attendance_projects') as $project) {
    $name = mb_strtoupper(trim((string) $project['name']), 'UTF-8');
    if (str_replace('Ó', 'O', $name) === 'MOVILIZACION') $mobilizationProjectIds[(int) $project['id']] = true;
}

if ($selectedWorkerId > 0) {
    $selectedWorker = array_values(array_filter(
        $dashboardWorkers,
        static fn (array $worker): bool => (int) $worker['id'] === $selectedWorkerId
    ))[0] ?? null;

    if ($selectedWorker === null
        || ($selectedCompanyId > 0 && (int) $selectedWorker['company_id'] !== $selectedCompanyId)) {
        $selectedWorkerId = 0;
    }
}

$isValidDate = static function (string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
};

if (!$isValidDate($rangeStart)) {
    $rangeStart = $defaultRangeStart;
}
if (!$isValidDate($rangeEnd)) {
    $rangeEnd = $defaultRangeEnd;
}
if ($rangeStart > $rangeEnd) {
    [$rangeStart, $rangeEnd] = [$rangeEnd, $rangeStart];
}
if (!attendance_report_valid_period($rangeStart, $rangeEnd)) {
    http_response_code(422);
    exit('Seleccione un período válido de hasta 366 días.');
}

$summaryPageSize = 20;
$filteredDashboardWorkers = array_values(array_filter($dashboardWorkers, static function (array $worker) use ($selectedCompanyId, $selectedWorkerId): bool {
    return ($selectedCompanyId === 0 || (int) $worker['company_id'] === $selectedCompanyId)
        && ($selectedWorkerId === 0 || (int) $worker['id'] === $selectedWorkerId);
}));
$summaryWorkerCount = count($filteredDashboardWorkers);
$summaryPageCount = max(1, (int) ceil($summaryWorkerCount / $summaryPageSize));
$summaryPage = min($summaryPageCount, max(1, (int) ($_GET['pagina'] ?? 1)));
$pageWorkers = array_slice($filteredDashboardWorkers, ($summaryPage - 1) * $summaryPageSize, $summaryPageSize);
$pageWorkerIds = array_map('intval', array_column($pageWorkers, 'id'));
$holidayDoubleDisabled = $pageWorkerIds
    ? attendance_holiday_double_disabled_between($rangeStart, $rangeEnd, $pageWorkerIds)
    : [];

// Guardar solo los cinco totales generales; las marcaciones de la página se consultan de nuevo.
$summaryCacheKey = hash('sha256', implode('|', ['segment-continuity-v3', $rangeStart, $rangeEnd, $selectedCompanyId, $selectedWorkerId, $attendanceLiveVersion, $regimeLiveVersion]));
$summaryCache = $_SESSION['attendance_dashboard_totals'][$summaryCacheKey] ?? null;
$hasSummaryCache = is_array($summaryCache)
    && isset($summaryCache['expires'], $summaryCache['totals'])
    && (int) $summaryCache['expires'] >= time()
    && empty($_GET['refresh_totals']);

$rangeDates = [];
$cursor = new DateTimeImmutable($rangeStart);
$lastDate = new DateTimeImmutable($rangeEnd);
while ($cursor <= $lastDate) {
    $rangeDates[] = $cursor->format('Y-m-d');
    $cursor = $cursor->modify('+1 day');
}
$rangeSpansMonths = substr($rangeStart, 0, 7) !== substr($rangeEnd, 0, 7);

$monthStart = $rangeStart;
$monthEnd = $rangeEnd;
$daysInMonth = count($rangeDates);
$weekdayAbbreviations = [
    1 => 'LU',
    2 => 'MA',
    3 => 'MI',
    4 => 'JU',
    5 => 'VI',
    6 => 'SA',
    7 => 'DO',
];

function cp_time(?string $time): string
{
    return $time ? substr($time, 0, 5) : '-';
}

function cp_attendance_label(?string $status): string
{
    return match ($status) {
        'puntual' => 'Puntual',
        'tardanza' => 'Tardanza',
        'salida_valida' => 'Salida',
        'salida_anticipada' => 'Salida anticipada',
        'fuera_del_radio' => 'Fuera de radio',
        'dentro_del_radio' => 'Dentro del radio',
        default => $status ? ucfirst(str_replace('_', ' ', $status)) : 'Pendiente',
    };
}

function cp_badge_class(?string $status): string
{
    return match ($status) {
        'puntual', 'completo' => 'text-bg-success',
        'salida_valida' => 'text-bg-primary',
        'tardanza', 'en_jornada' => 'text-bg-warning',
        'salida_anticipada' => 'text-bg-early-exit',
        'fuera_del_radio', 'ausente' => 'text-bg-danger',
        default => 'text-bg-secondary',
    };
}

$scheduleDaysBySchedule = [];
$scheduleDayRows = db()->query('SELECT schedule_id, day_of_week, entry_time, entry_start, exit_time, exit_start, tolerance_minutes
    FROM attendance_schedule_days
    WHERE status = 1')->fetchAll();
foreach ($scheduleDayRows as $scheduleDayRow) {
    $scheduleDaysBySchedule[(int) $scheduleDayRow['schedule_id']][(int) $scheduleDayRow['day_of_week']] = $scheduleDayRow;
}
$programmedDaysByWorker = [];
$programmedDaysByAssignment = [];
try {
    $programWorkerClause = $hasSummaryCache ? ' AND worker_id IN (' . implode(',', $pageWorkerIds ?: [0]) . ')' : '';
    $programStmt = db()->prepare("SELECT id, worker_id, assignment_id, program_date, schedule_id,
            entry_time, entry_start, entry_end, exit_time, tolerance_minutes FROM attendance_programs
        WHERE status='programada' AND program_date BETWEEN :date_from AND :date_to $programWorkerClause ORDER BY id");
    $programStmt->execute(['date_from'=>min($monthStart,$today),'date_to'=>max($monthEnd,$today)]);
    foreach ($programStmt->fetchAll() as $programRow) {
        $programmedDaysByWorker[(int)$programRow['worker_id']][(string)$programRow['program_date']] = $programRow;
        $programmedDaysByAssignment[(int)$programRow['worker_id']][(string)$programRow['program_date']][(int)$programRow['assignment_id']] = $programRow;
    }
} catch (Throwable $error) {
    $programmedDaysByWorker = [];
    $programmedDaysByAssignment = [];
}

function dashboard_attendance_incidents(array $worker, ?array $program, ?array $entry, ?array $exit, array $scheduleDays, int $weekday): array
{
    $scheduleId = (int) ($entry['schedule_id'] ?? $exit['schedule_id'] ?? $program['schedule_id'] ?? $worker['schedule_id']);
    $day = attendance_report_effective_schedule_day($worker, $program, $entry, $exit, $scheduleDays, $weekday);
    $late = ($entry['status'] ?? '') === 'tardanza';
    $earlyExit = ($exit['status'] ?? '') === 'salida_anticipada';
    if ($day) {
        $officialEntry = (string) ($day['entry_time'] ?? $day['entry_start'] ?? '');
        $officialExit = (string) ($day['exit_time'] ?? $day['exit_start'] ?? '');
        if ($entry && $officialEntry !== '') {
            $late = attendance_report_signed_minutes($officialEntry, (string) $entry['time']) > max(0, (int) ($day['tolerance_minutes'] ?? 0));
            if ($entry['administrative'] && $entry['status'] === 'puntual') $late = false;
        }
        if ($exit && $officialExit !== '') {
            $earlyExit = attendance_report_signed_minutes((string) $exit['time'], $officialExit) > 0;
        }
    }
    return [$scheduleId, $late, $earlyExit];
}

$calendarEvents = attendance_calendar_events_between($monthStart, $monthEnd);
$matrixWorkerClause = ($hasSummaryCache || $personalView)
    ? 'AND w.id IN (' . implode(',', $pageWorkerIds ?: [0]) . ')'
    : '';
$stmt = db()->prepare("SELECT
        w.id AS worker_id,
        w.company_id,
        w.full_name,
        c.name AS company,
        aa.schedule_id,
        aa.location_id AS assignment_location_id,
        aa.project_id AS assignment_project_id,
        aa.valid_from AS assignment_valid_from,
        aa.valid_until AS assignment_valid_until,
        aa.valid_from AS assignment_start_date,
        am.mark_date,
        am.assignment_id AS mark_assignment_id,
        am.mark_type,
        am.mark_time,
        am.marked_at,
        am.schedule_id AS mark_schedule_id,
        am.project_id AS mark_project_id,
        am.final_status,
        am.location_status,
        am.location_id AS mark_location_id,
        l.name AS location_name
    FROM workers w
    LEFT JOIN companies c ON c.id = w.company_id
    LEFT JOIN attendance_assignments aa ON aa.id = (
        SELECT MAX(active_assignment.id)
        FROM attendance_assignments active_assignment
        WHERE active_assignment.worker_id = w.id
          AND active_assignment.status = 1
    )
    LEFT JOIN attendance_marks am ON am.worker_id = w.id
        AND am.mark_date BETWEEN :month_start AND :month_end
    LEFT JOIN attendance_locations l ON l.id = am.location_id
    WHERE (:filter_company = 0 OR w.company_id = :company_id)
      AND (:filter_worker = 0 OR w.id = :worker_id)
      $matrixWorkerClause
    ORDER BY w.full_name, w.id, am.mark_date, am.mark_type, am.mark_time, am.id");
$stmt->execute([
    'month_start' => $monthStart,
    'month_end' => $monthEnd,
    'filter_company' => $selectedCompanyId,
    'company_id' => $selectedCompanyId,
    'filter_worker' => $selectedWorkerId,
    'worker_id' => $selectedWorkerId,
]);
$matrixRows = [];
foreach ($stmt->fetchAll() as $row) {
    $workerId = (int) $row['worker_id'];
    $matrixRows[$workerId] ??= [
        'name' => (string) $row['full_name'],
        'company' => (string) ($row['company'] ?? ''),
        'worker_id' => $workerId,
        'company_id' => (int) ($row['company_id'] ?? 0),
        'schedule_id' => (int) ($row['schedule_id'] ?? 0),
        'assignment_location_id' => (int) ($row['assignment_location_id'] ?? 0),
        'assignment_project_id' => (int) ($row['assignment_project_id'] ?? 0),
        'assignment_valid_from' => (string) ($row['assignment_valid_from'] ?? ''),
        'assignment_valid_until' => (string) ($row['assignment_valid_until'] ?? ''),
        'assignment_start_date' => (string) ($row['assignment_start_date'] ?? ''),
        'days' => [],
    ];

    if (!empty($row['mark_date'])) {
        $markDate = (string) $row['mark_date'];
        $markType = (string) $row['mark_type'];
        $hasExtremeMark = isset($matrixRows[$workerId]['days'][$markDate][$markType]);
        if ($markType !== 'entrada' || !$hasExtremeMark) {
            $matrixRows[$workerId]['days'][$markDate][$markType] = [
                'time' => cp_time($row['mark_time'] ?? null),
                'marked_at' => (string) ($row['marked_at'] ?? ''),
                'status' => (string) ($row['final_status'] ?? ''),
                'administrative' => ($row['location_status'] ?? '') === 'registro_administrativo',
                'location' => (string) ($row['location_name'] ?? ''),
                'location_id' => (int) ($row['mark_location_id'] ?? 0),
                'schedule_id' => (int) ($row['mark_schedule_id'] ?? 0),
                'assignment_id' => (int) ($row['mark_assignment_id'] ?? 0),
                'project_id' => (int) ($row['mark_project_id'] ?? 0),
            ];
        }
    }
}
$extraDayData = attendance_extra_day_dates(db(), array_keys($matrixRows), $monthStart, $monthEnd, true);
$extraDaysByWorkerDate = $extraDayData['dates'];
$programmedExtraDaysByWorkerDate = $extraDayData['programmed'];
$extraDaysAvailable = $extraDayData['available'];
$restJustificationsByWorkerDate = [];
if ($matrixRows && attendance_report_rest_justifications_available()) {
    foreach (array_chunk(array_keys($matrixRows), 500) as $workerIds) {
        $placeholders = implode(',', array_fill(0, count($workerIds), '?'));
        $justificationStmt = db()->prepare("SELECT worker_id, rest_date
            FROM attendance_rest_justifications
            WHERE rest_date BETWEEN ? AND ? AND worker_id IN ($placeholders)");
        $justificationStmt->execute([$monthStart, $monthEnd, ...$workerIds]);
        foreach ($justificationStmt->fetchAll() as $justificationRow) {
            $restJustificationsByWorkerDate[(int) $justificationRow['worker_id']][(string) $justificationRow['rest_date']] = true;
        }
    }
}
$laborCycleDates = [];
try {
    $laborCycleDates = attendance_labor_cycle_range(
        attendance_labor_cycle_history(db(), array_keys($matrixRows), $monthEnd), $monthStart, $monthEnd
    );
} catch (PDOException $error) {
    if ($error->getCode() !== '42S02') throw $error;
}
$signedReportWorkers = [];
if (is_admin() && $matrixRows) {
    foreach (array_chunk(array_keys($matrixRows), 500) as $workerIds) {
        $placeholders = implode(',', array_fill(0, count($workerIds), '?'));
        $signedStmt = db()->prepare("SELECT worker_id FROM attendance_report_month_closures
            WHERE report_month = ? AND worker_id IN ($placeholders)
              AND (admin_closed_at IS NOT NULL OR staff_closed_at IS NOT NULL)");
        $signedStmt->execute([substr($monthStart, 0, 7), ...$workerIds]);
        foreach ($signedStmt->fetchAll(PDO::FETCH_COLUMN) as $signedWorkerId) $signedReportWorkers[(int) $signedWorkerId] = true;
    }
}

$manualDayOverrides = [];
try {
    $overrideWorkerClause = $hasSummaryCache ? ' AND o.worker_id IN (' . implode(',', $pageWorkerIds ?: [0]) . ')' : '';
    $overrideStmt = db()->prepare("SELECT o.*, u.name AS administrator
        FROM attendance_manual_day_overrides o
        LEFT JOIN users u ON u.id = o.adjusted_by_user_id
        WHERE o.mark_date BETWEEN :date_from AND :date_to $overrideWorkerClause");
    $overrideStmt->execute(['date_from' => $monthStart, 'date_to' => $monthEnd]);
    foreach ($overrideStmt->fetchAll() as $overrideRow) {
        $manualDayOverrides[(int) $overrideRow['worker_id']][(string) $overrideRow['mark_date']] = $overrideRow;
    }
} catch (Throwable $error) {
    $manualDayOverrides = [];
}
$manualAdjustmentsByWorkerDate = [];
try {
    $auditWorkerClause = $hasSummaryCache ? ' AND a.worker_id IN (' . implode(',', $pageWorkerIds ?: [0]) . ')' : '';
    $manualAuditStmt = db()->prepare("SELECT a.worker_id, a.mark_date, a.created_at, a.reason, u.name AS administrator
        FROM attendance_manual_adjustments a
        LEFT JOIN users u ON u.id = a.adjusted_by_user_id
        WHERE a.mark_date BETWEEN :date_from AND :date_to
          $auditWorkerClause
          AND a.id = (
              SELECT MAX(last_adjustment.id)
              FROM attendance_manual_adjustments last_adjustment
              WHERE last_adjustment.worker_id = a.worker_id
                AND last_adjustment.mark_date = a.mark_date
          )");
    $manualAuditStmt->execute(['date_from' => $monthStart, 'date_to' => $monthEnd]);
    foreach ($manualAuditStmt->fetchAll() as $auditRow) {
        $manualAdjustmentsByWorkerDate[(int) $auditRow['worker_id']][(string) $auditRow['mark_date']] = $auditRow;
    }
} catch (Throwable $error) {
    $manualAdjustmentsByWorkerDate = [];
}
foreach ($manualDayOverrides as $overrideWorkerId => $overrideDates) {
    foreach ($overrideDates as $overrideDate => $overrideRow) {
        $manualAdjustmentsByWorkerDate[$overrideWorkerId][$overrideDate] = [
            'administrator' => $overrideRow['administrator'] ?? '',
            'created_at' => $overrideRow['updated_at'] ?? $overrideRow['created_at'] ?? null,
            'reason' => $overrideRow['reason'] ?? '',
        ];
    }
}
try {
    $calendarAudit = db()->prepare("SELECT a.worker_id, a.calendar_date, a.created_at, a.reason,
            u.name AS administrator
        FROM attendance_calendar_corrections a
        LEFT JOIN users u ON u.id = a.adjusted_by_user_id
        WHERE a.calendar_date BETWEEN :date_from AND :date_to
          $auditWorkerClause
          AND a.id = (SELECT MAX(last_a.id) FROM attendance_calendar_corrections last_a
              WHERE last_a.worker_id = a.worker_id AND last_a.calendar_date = a.calendar_date)");
    $calendarAudit->execute(['date_from' => $monthStart, 'date_to' => $monthEnd]);
    foreach ($calendarAudit->fetchAll() as $auditRow) {
        if (isset($manualDayOverrides[(int) $auditRow['worker_id']][(string) $auditRow['calendar_date']])) continue;
        $manualAdjustmentsByWorkerDate[(int) $auditRow['worker_id']][(string) $auditRow['calendar_date']] = $auditRow;
    }
} catch (PDOException $error) {
    if ($error->getCode() !== '42S02') throw $error;
}
$dashboardSegmentTotals = [];
$dashboardSegmentPairs = [];
require_once __DIR__ . '/../../includes/attendance_daily_result_overrides.php';
$dashboardDailyResults = attendance_daily_result_overrides(db(), array_keys($matrixRows), $monthStart, $monthEnd);
$dailySegmentLocationOverrides = [];
$purchasedDayRanges = [];
if ($matrixRows && attendance_purchase_ranges_available()) {
    foreach (array_chunk(array_keys($matrixRows), 400) as $workerIds) {
        $placeholders=implode(',',array_fill(0,count($workerIds),'?'));
        $rangeStmt=db()->prepare("SELECT worker_id,purchase_date,purchase_end_date FROM attendance_hour_purchases WHERE worker_id IN ($placeholders) AND purchase_unit='day' AND purchase_end_date IS NOT NULL AND purchase_date<=? AND purchase_end_date>=?");
        $rangeStmt->execute([...$workerIds,$monthEnd,$monthStart]);
        foreach ($rangeStmt as $range) {
            $from=max($monthStart,(string)$range['purchase_date']); $to=min($monthEnd,(string)$range['purchase_end_date']);
            for ($date=new DateTimeImmutable($from);$date->format('Y-m-d')<=$to;$date=$date->modify('+1 day')) $purchasedDayRanges[(int)$range['worker_id']][$date->format('Y-m-d')]=true;
        }
    }
}
if ($matrixRows && attendance_segments_schema_available(db())) {
    $dashboardSegments = attendance_segment_records_for_period(db(), array_keys($matrixRows), $monthStart, $monthEnd);
    $dashboardSegmentTotals = attendance_segment_daily_totals($dashboardSegments, $scheduleDaysBySchedule);
    $dashboardSegmentPairs = attendance_segment_pairs_by_day($dashboardSegments, $dashboardSegmentTotals);
    require_once __DIR__ . '/../../includes/attendance_daily_segment_locations.php';
    $dailySegmentLocationOverrides = attendance_daily_segment_locations(db(), array_keys($matrixRows), $monthStart, $monthEnd);
    attendance_apply_daily_segment_locations($dashboardSegmentPairs, $dailySegmentLocationOverrides);
    require_once __DIR__ . '/../../includes/attendance_daily_segment_projects.php';
    attendance_apply_daily_segment_projects($dashboardSegmentPairs, attendance_daily_segment_projects(db(), array_keys($matrixRows), $monthStart, $monthEnd));
}
// Inicio de cada secuencia mostrada, con las mismas exclusiones de la matriz.
$dashboardSegmentVisibleStarts = [];
foreach ($dashboardSegmentPairs as $segmentWorkerId => $days) {
    if (!isset($matrixRows[$segmentWorkerId])) continue;
    $segmentWorker = $matrixRows[$segmentWorkerId];
    ksort($days);
    $lastDates = [];
    $runStarts = [];
    foreach ($days as $segmentDate => $pairs) {
        $event = attendance_calendar_resolve_event($calendarEvents, $segmentDate, (int) $segmentWorkerId, (int) $segmentWorker['company_id']);
        $absence = !$event && isset($manualDayOverrides[(int) $segmentWorkerId][$segmentDate]);
        $eventType = (string) ($event['event_type'] ?? '');
        $cycle = $laborCycleDates[(int) $segmentWorkerId][$segmentDate]['cycle'] ?? null;
        if ($absence || (attendance_calendar_overrides_marks($eventType, $event) && !($cycle && $eventType === 'rest'))) continue;
        foreach ($pairs as $pair) {
            $entryId = (int) ($pair['entry_mark_id'] ?? 0);
            if (!$entryId) continue;
            $previousDate = date('Y-m-d', strtotime($segmentDate . ' -1 day'));
            if (($lastDates[$entryId] ?? '') !== $previousDate) $runStarts[$entryId] = $segmentDate;
            $lastDates[$entryId] = $segmentDate;
            $dashboardSegmentVisibleStarts[(int) $segmentWorkerId][$segmentDate][$entryId] = $runStarts[$entryId];
        }
    }
}
$dailyProjectOverrides = [];
$manualFieldHighlights = [];
$regimeCorrections = [];
try {
    foreach (array_chunk(array_keys($matrixRows), 400) as $ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("SELECT DISTINCT worker_id, work_date FROM attendance_labor_regime_audit WHERE worker_id IN ($marks) AND work_date BETWEEN ? AND ?");
        $stmt->execute([...$ids, $monthStart, $monthEnd]);
        foreach ($stmt as $item) $regimeCorrections[(int) $item['worker_id']][(string) $item['work_date']] = true;
    }
} catch (PDOException $error) {
    if ($error->getCode() !== '42S02') throw $error;
}
try {
    foreach (array_chunk(array_keys($matrixRows), 400) as $ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $dailyProjectStmt = db()->prepare("SELECT worker_id, work_date, project_id FROM attendance_daily_project_overrides WHERE worker_id IN ($marks) AND work_date BETWEEN ? AND ?");
        $dailyProjectStmt->execute([...$ids, $monthStart, $monthEnd]);
        foreach ($dailyProjectStmt as $item) $dailyProjectOverrides[(int) $item['worker_id']][(string) $item['work_date']] = (int) ($item['project_id'] ?? 0);
    }
} catch (PDOException $error) {
    if ($error->getCode() !== '42S02') throw $error;
}
try {
    foreach (array_chunk(array_keys($matrixRows), 400) as $ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $highlightStmt = db()->prepare("SELECT worker_id,work_date,entry_mark_id,exit_mark_id,fields_json FROM attendance_manual_field_highlights WHERE worker_id IN ($marks) AND work_date BETWEEN ? AND ?");
        $highlightStmt->execute([...$ids, $monthStart, $monthEnd]);
        foreach ($highlightStmt as $item) $manualFieldHighlights[(int) $item['worker_id']][(string) $item['work_date']][] = [
            'entry_id' => (int) $item['entry_mark_id'], 'exit_id' => (int) $item['exit_mark_id'],
            'fields' => json_decode((string) $item['fields_json'], true) ?: [],
        ];
    }
} catch (PDOException $error) {
    if ($error->getCode() !== '42S02') throw $error;
}
$indicatorSources = [
    ['attendance_daily_segment_projects', 'project'],
    ['attendance_daily_segment_locations', null],
    ['attendance_daily_project_overrides', 'daily_project'],
    ['attendance_daily_result_overrides', 'result'],
];
foreach ($indicatorSources as [$table, $field]) {
    try {
        foreach (array_chunk(array_keys($matrixRows), 400) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = db()->prepare("SELECT a.*,u.name AS administrator FROM $table a LEFT JOIN users u ON u.id=a.updated_by_user_id WHERE a.worker_id IN ($marks) AND a.work_date BETWEEN ? AND ?");
            $stmt->execute([...$ids,$monthStart,$monthEnd]);
            foreach ($stmt as $item) {
                $wid=(int)$item['worker_id']; $date=(string)$item['work_date'];
                $previous=$manualAdjustmentsByWorkerDate[$wid][$date]['created_at'] ?? '';
                if ((string)$item['updated_at'] > (string)$previous) $manualAdjustmentsByWorkerDate[$wid][$date]=['administrator'=>$item['administrator'],'created_at'=>$item['updated_at'],'reason'=>'Corrección de asistencia'];
                $entry=(int)($item['entry_mark_id'] ?? 0);
                if ($entry) {
                    $key=$field ?? ($item['mark_type'] === 'entrada' ? 'entry_location' : 'exit_location');
                    $found=false;
                    foreach ($manualFieldHighlights[$wid][$date] ?? [] as $i=>$record) if ($record['entry_id'] === $entry) { $manualFieldHighlights[$wid][$date][$i]['fields'][]=$key; $found=true; break; }
                    if (!$found) $manualFieldHighlights[$wid][$date][]=['entry_id'=>$entry,'exit_id'=>0,'fields'=>[$key]];
                } elseif ($field === 'daily_project') {
                    $manualFieldHighlights[$wid][$date][]=['entry_id'=>0,'exit_id'=>0,'fields'=>['project']];
                }
            }
        }
    } catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
}
$matrixSummary = [];
foreach ($matrixRows as $workerId => $worker) {
    $matrixSummary[$workerId] = [
        'name' => (string) $worker['name'],
        'company' => (string) $worker['company'],
        'attendances' => 0,
        'late' => 0,
        'early_exit' => 0,
        'late_early_exit' => 0,
        'absences' => 0,
    ];
}

$attendancePeriodTotals = [
    'attendances' => 0,
    'late' => 0,
    'early_exit' => 0,
    'late_early_exit' => 0,
    'absences' => 0,
];

foreach ($matrixRows as $workerId => $worker) {
    foreach ($rangeDates as $cellDate) {
        $cell = $worker['days'][$cellDate] ?? [];
        $entry = $cell['entrada'] ?? null;
        $exit = $cell['salida'] ?? null;
        $calendarEvent = attendance_calendar_resolve_event(
            $calendarEvents, $cellDate, (int) $worker['worker_id'], (int) $worker['company_id']
        );
        $manualAbsence = !$calendarEvent && isset($manualDayOverrides[$workerId][$cellDate]);
        $summaryCycle = $laborCycleDates[$workerId][$cellDate]['cycle'] ?? null;
        $summaryEventType = (string) ($calendarEvent['event_type'] ?? '');
        if ($manualAbsence || (attendance_calendar_overrides_marks($summaryEventType, $calendarEvent)
            && !($summaryCycle && $summaryEventType === 'rest'))) { $entry = null; $exit = null; }
        $segmentWorked = !$manualAbsence
            && (!attendance_calendar_overrides_marks($summaryEventType, $calendarEvent) || ($summaryCycle && $summaryEventType === 'rest'))
            && (int) ($dashboardSegmentTotals[$workerId][$cellDate]['gross_minutes'] ?? 0) > 0;
        $weekdayNumber = (int) date('N', strtotime($cellDate));
        $markedAssignmentId = (int) ($entry['assignment_id'] ?? $exit['assignment_id'] ?? 0);
        $dayProgram = $markedAssignmentId > 0
            ? ($programmedDaysByAssignment[(int) $worker['worker_id']][$cellDate][$markedAssignmentId] ?? null)
            : ($programmedDaysByWorker[(int) $worker['worker_id']][$cellDate] ?? null);
        [$scheduleId, $isLate, $isEarlyExit] = dashboard_attendance_incidents(
            $worker, $dayProgram,
            $entry, $exit, $scheduleDaysBySchedule, $weekdayNumber
        );
        $assignmentStartDate = (string) $worker['assignment_start_date'];
        $isNonWorkingDay = attendance_calendar_is_non_working_event((string) ($calendarEvent['event_type'] ?? ''));
        $isAssignedPeriod = $scheduleId > 0
            && $assignmentStartDate !== ''
            && $cellDate >= $assignmentStartDate
            && ($worker['assignment_valid_until'] === '' || $cellDate <= $worker['assignment_valid_until']);
        $isWeeklyScheduled = isset($scheduleDaysBySchedule[$scheduleId][$weekdayNumber]);
        $isExplicitlyProgrammed = isset($programmedDaysByWorker[(int)$worker['worker_id']][$cellDate]);
        $isScheduledDay = !$isNonWorkingDay && ($isExplicitlyProgrammed || ($isAssignedPeriod && $isWeeklyScheduled));
        $isAbsence = $manualAbsence || (!$entry && !$exit && !$segmentWorked && $cellDate < $today && $isScheduledDay);

        $attendanceCode = '';
        $laborCycle = $laborCycleDates[$workerId][$cellDate]['cycle'] ?? null;
        if ($laborCycle && ($laborCycle['rest'] || $laborCycle['transition']) && !$manualAbsence && !$entry && !$exit && !$segmentWorked) {
            $attendanceCode = '';
        } elseif ($isAbsence) {
            $attendanceCode = 'F';
        } elseif ($entry || $exit || $segmentWorked) {
            if ($isLate && $isEarlyExit) {
                $attendanceCode = 'ATSA';
            } elseif ($isLate) {
                $attendanceCode = 'T';
            } elseif ($isEarlyExit) {
                $attendanceCode = 'ASA';
            } else {
                $attendanceCode = 'A';
            }
        }

        $summaryKey = match ($attendanceCode) {
            'A' => 'attendances',
            'T' => 'late',
            'ASA' => 'early_exit',
            'ATSA' => 'late_early_exit',
            'F' => 'absences',
            default => null,
        };
        if ($laborCycle && ($entry || $exit || $segmentWorked)) $summaryKey = 'attendances';

        if ($summaryKey !== null) {
            $matrixSummary[$workerId][$summaryKey]++;
            $attendancePeriodTotals[$summaryKey]++;
        }
    }
}

if ($hasSummaryCache) {
    $attendancePeriodTotals = $summaryCache['totals'];
} else {
    $_SESSION['attendance_dashboard_totals'][$summaryCacheKey] = [
        'expires' => time() + 30,
        'totals' => $attendancePeriodTotals,
    ];
    if (count($_SESSION['attendance_dashboard_totals']) > 20) {
        $_SESSION['attendance_dashboard_totals'] = array_slice($_SESSION['attendance_dashboard_totals'], -20, null, true);
    }
    $pageWorkerSet = array_fill_keys($pageWorkerIds, true);
    $matrixRows = array_intersect_key($matrixRows, $pageWorkerSet);
    $matrixSummary = array_intersect_key($matrixSummary, $pageWorkerSet);
}

$summaryPageUrl = static fn (int $page): string => '?' . http_build_query([
    'desde' => $rangeStart,
    'hasta' => $rangeEnd,
    'empresa_id' => $selectedCompanyId,
    'trabajador_id' => $selectedWorkerId,
    'pagina' => $page,
]);

require __DIR__ . '/../../includes/header.php';
?>
<div class="page-title dashboard-title">
    <div>
        <h1>Dashboard de asistencia</h1>
        <p>Resumen operativo de asistencias, faltas, tardanzas y cobertura diaria.</p>
    </div>
    <form class="attendance-dashboard-filters" method="get">
        <?php if ($personalView): ?><input type="hidden" name="empresa_id" value="<?= $selectedCompanyId ?>"><input type="hidden" name="trabajador_id" value="<?= $selectedWorkerId ?>"><?php endif; ?>
        <div class="attendance-filter-company">
            <label class="form-label small fw-bold text-muted" for="attendanceCompanyFilter">Por empresa</label>
            <select class="form-select select2-searchable" id="attendanceCompanyFilter" name="empresa_id" <?= $personalView ? 'disabled' : '' ?>
                data-placeholder="Todas las empresas" data-no-results="No se encontraron empresas">
                <option value="0">Todas las empresas</option>
                <?php foreach ($dashboardCompanies as $company): ?>
                    <option value="<?= (int) $company['id'] ?>" <?= $selectedCompanyId === (int) $company['id'] ? 'selected' : '' ?>>
                        <?= e($company['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="attendance-filter-worker">
            <label class="form-label small fw-bold text-muted" for="attendanceWorkerFilter">Por trabajador</label>
            <select class="form-select select2-searchable" id="attendanceWorkerFilter" name="trabajador_id" <?= $personalView ? 'disabled' : '' ?>
                data-placeholder="Todo el personal" data-no-results="No se encontraron trabajadores">
                <option value="0">Todo el personal</option>
                <?php foreach ($dashboardWorkers as $worker): ?>
                    <option value="<?= (int) $worker['id'] ?>" data-company-id="<?= (int) $worker['company_id'] ?>"
                        <?= $selectedWorkerId === (int) $worker['id'] ? 'selected' : '' ?>>
                        <?= e($worker['full_name'] . ' - ' . $worker['document_number']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label small fw-bold text-muted" for="attendanceDateFrom">Desde</label>
            <input class="form-control" id="attendanceDateFrom" type="date" name="desde" value="<?= e($rangeStart) ?>" required>
        </div>
        <div>
            <label class="form-label small fw-bold text-muted" for="attendanceDateTo">Hasta</label>
            <input class="form-control" id="attendanceDateTo" type="date" name="hasta" value="<?= e($rangeEnd) ?>" required>
        </div>
        <button class="btn btn-primary attendance-filter-submit" type="submit"><i class="fa-solid fa-filter me-2"></i>Filtrar</button>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const companyField = document.getElementById('attendanceCompanyFilter');
    const workerField = document.getElementById('attendanceWorkerFilter');
    if (!companyField || !workerField) return;

    const workers = Array.from(workerField.options).slice(1).map((option) => ({
        value: option.value,
        label: option.textContent.trim(),
        companyId: option.dataset.companyId || '0'
    }));

    const refreshWorkers = (keepSelection = false) => {
        const companyId = companyField.value;
        const previousValue = keepSelection ? workerField.value : '0';
        const visibleWorkers = companyId === '0'
            ? workers
            : workers.filter((worker) => worker.companyId === companyId);

        workerField.replaceChildren(new Option('Todo el personal', '0'));
        visibleWorkers.forEach((worker) => {
            workerField.add(new Option(
                worker.label,
                worker.value,
                false,
                worker.value === previousValue
            ));
        });

        if (!visibleWorkers.some((worker) => worker.value === previousValue)) {
            workerField.value = '0';
        }

        if (window.jQuery && window.jQuery.fn.select2) {
            window.jQuery(workerField).trigger('change.select2');
        }
    };

    refreshWorkers(true);
    if (window.jQuery) {
        window.jQuery(companyField).on('change.attendanceDashboard', () => refreshWorkers(false));
    } else {
        companyField.addEventListener('change', () => refreshWorkers(false));
    }
});
</script>

<div class="attendance-kpi-grid attendance-kpi-grid-five mb-3" id="attendanceLiveKpis" data-live-version="<?= $attendanceLiveVersion ?>">
    <div class="attendance-kpi-card kpi-green">
        <span>Asistencias</span>
        <strong><?= $attendancePeriodTotals['attendances'] ?></strong>
        <small>Jornadas sin incidencias</small>
        <i class="fa-solid fa-circle-check"></i>
    </div>
    <div class="attendance-kpi-card kpi-red">
        <span>Faltas</span>
        <strong><?= $attendancePeriodTotals['absences'] ?></strong>
        <small>Ausencias del periodo</small>
        <i class="fa-solid fa-user-xmark"></i>
    </div>
    <div class="attendance-kpi-card kpi-green">
        <span>Tardanzas</span>
        <strong><?= $attendancePeriodTotals['late'] ?></strong>
        <small>Entradas fuera de tolerancia</small>
        <i class="fa-solid fa-clock"></i>
    </div>
    <div class="attendance-kpi-card kpi-green">
        <span>Asisti&oacute; con salida anticipada</span>
        <strong><?= $attendancePeriodTotals['early_exit'] ?></strong>
        <small>Salidas antes del horario</small>
        <i class="fa-solid fa-arrow-right-from-bracket"></i>
    </div>
    <div class="attendance-kpi-card kpi-green">
        <span>Asistió con tardanza y salida anticipada</span>
        <strong><?= $attendancePeriodTotals['late_early_exit'] ?></strong>
        <small>Jornadas con ambas incidencias</small>
        <i class="fa-solid fa-triangle-exclamation"></i>
    </div>
</div>

<div class="attendance-dashboard-content">
<div class="work-panel attendance-dashboard-matrix" id="attendanceLiveMatrix">
    <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
        <h2 class="mb-0">Matriz mensual</h2>
        <span class="text-muted small"><?= e(date('d/m/Y', strtotime($monthStart))) ?> - <?= e(date('d/m/Y', strtotime($monthEnd))) ?> · Página <?= $summaryPage ?> de <?= $summaryPageCount ?></span>
    </div>
    <div class="attendance-matrix-legend mb-3" aria-label="Leyenda de la matriz mensual">
        <span class="legend-attended"><strong>A</strong> Asisti&oacute;</span>
        <span class="legend-extra-day"><strong>DE</strong> Día Extra (numerado por trabajador)</span>
        <span class="legend-purchased-day"><strong>DC</strong> Día comprado</span>
        <span class="legend-absent"><strong>F</strong> Falta</span>
        <span class="legend-attendance-warning"><strong>T</strong> Tarde</span>
        <span class="legend-early-exit"><strong>ASA</strong> Asisti&oacute; con salida anticipada</span>
        <span class="legend-attendance-critical"><strong>ATSA</strong> Asistió con tardanza y salida anticipada</span>
        <span class="legend-vacation"><strong>VAC</strong> Vacaciones</span>
        <span class="legend-permission"><strong>PER</strong> Permiso</span>
        <span class="legend-rest"><strong>D</strong> Descanso</span>
        <span class="legend-rest-justified"><strong>DJ</strong> Descanso justificado</span>
        <span class="legend-holiday"><strong>FER</strong> Feriado</span>
        <span class="legend-worked-holiday"><strong>A-<b>FER</b></strong> Trabajo en feriado</span>
        <span class="legend-worked-non-working"><strong>A-<b>NL</b></strong> Trabajo en día no laborable</span>
        <span class="legend-mobilization"><strong>M</strong> Movilización</span>
        <span class="legend-non-working"><strong>NL</strong> No laborable</span>
    </div>
    <div class="table-responsive attendance-matrix-wrap">
                <table class="table table-sm attendance-matrix" style="--matrix-days: <?= count($rangeDates) ?>;">
            <thead>
            <tr>
                <th class="matrix-person">Personal</th>
                <?php foreach ($rangeDates as $dayDate): ?>
                    <?php
                    $weekdayNumber = (int) date('N', strtotime($dayDate));
                    $dayLabel = $rangeSpansMonths ? date('j/n', strtotime($dayDate)) : date('j', strtotime($dayDate));
                    ?>
                    <th class="matrix-day-heading">
                        <span class="matrix-weekday"><?= e($weekdayAbbreviations[$weekdayNumber]) ?></span>
                        <span class="matrix-day-number"><?= e($dayLabel) ?></span>
                    </th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($matrixRows as $worker): ?>
                <tr>
                    <td class="matrix-person">
                        <strong><?= e($worker['name']) ?></strong>
                        <span><?= e($worker['company']) ?></span>
                    </td>
                    <?php foreach ($rangeDates as $cellDate): ?>
                        <?php
                        $cell = $worker['days'][$cellDate] ?? [];
                        $entry = $cell['entrada'] ?? null;
                        $exit = $cell['salida'] ?? null;
                        $calendarEvent = attendance_calendar_resolve_event(
                            $calendarEvents, $cellDate, (int) $worker['worker_id'], (int) $worker['company_id']
                        );
                        $manualOverride = $calendarEvent ? null : ($manualDayOverrides[(int) $worker['worker_id']][$cellDate] ?? null);
                        $manualAbsence = $manualOverride !== null;
                        $cellCycle = $laborCycleDates[(int) $worker['worker_id']][$cellDate]['cycle'] ?? null;
                        $cellEventType = (string) ($calendarEvent['event_type'] ?? '');
                        if ($manualAbsence || (attendance_calendar_overrides_marks($cellEventType, $calendarEvent)
                            && !($cellCycle && $cellEventType === 'rest'))) { $entry = null; $exit = null; }
                        $segmentWorked = !$manualAbsence
                            && (!attendance_calendar_overrides_marks($cellEventType, $calendarEvent) || ($cellCycle && $cellEventType === 'rest'))
                            && (int) ($dashboardSegmentTotals[(int) $worker['worker_id']][$cellDate]['gross_minutes'] ?? 0) > 0;
                        $cellPairs = !$manualAbsence
                            && (!attendance_calendar_overrides_marks($cellEventType, $calendarEvent) || ($cellCycle && $cellEventType === 'rest'))
                            ? ($dashboardSegmentPairs[(int) $worker['worker_id']][$cellDate] ?? []) : [];
                        // Solo los datos que usa el modal: no repetir horarios ni estados internos en el HTML.
                        $cellPairDetails = array_map(static fn(array $pair): array => array_intersect_key($pair, array_flip([
                            'entry_mark_id', 'exit_mark_id', 'entry_at', 'exit_at', 'entry_location', 'exit_location',
                            'work_date', 'net_minutes_on_date', 'entry_project_id', 'entry_project_name', 'project_corrected',
                        ])), $cellPairs);
                        foreach ($cellPairDetails as &$pairDetail) {
                            $pairDetail['visible_start'] = $dashboardSegmentVisibleStarts[(int) $worker['worker_id']][$cellDate][(int) ($pairDetail['entry_mark_id'] ?? 0)] ?? $cellDate;
                        }
                        unset($pairDetail);
                        $continuationOnly = $segmentWorked && !$entry && !$exit;
                        $weekdayNumber = (int) date('N', strtotime($cellDate));
                        $markedAssignmentId = (int) ($entry['assignment_id'] ?? $exit['assignment_id'] ?? 0);
                        $dayProgram = $markedAssignmentId > 0
                            ? ($programmedDaysByAssignment[(int) $worker['worker_id']][$cellDate][$markedAssignmentId] ?? null)
                            : ($programmedDaysByWorker[(int) $worker['worker_id']][$cellDate] ?? null);
                        [$scheduleId, $isLate, $isEarlyExit] = dashboard_attendance_incidents(
                            $worker, $dayProgram,
                            $entry, $exit, $scheduleDaysBySchedule, $weekdayNumber
                        );
                        $assignmentStartDate = (string) $worker['assignment_start_date'];
                        $calendarEventType = (string) ($calendarEvent['event_type'] ?? '');
                        $isNonWorkingDay = attendance_calendar_is_non_working_event($calendarEventType);
                        $isAssignedPeriod = $scheduleId > 0
                            && $assignmentStartDate !== ''
                            && $cellDate >= $assignmentStartDate
                            && ($worker['assignment_valid_until'] === '' || $cellDate <= $worker['assignment_valid_until']);
                        $isWeeklyScheduled = isset($scheduleDaysBySchedule[$scheduleId][$weekdayNumber]);
                        $isExplicitlyProgrammed = isset($programmedDaysByWorker[(int)$worker['worker_id']][$cellDate]);
                        $isRestDay = $isAssignedPeriod
                            && !$calendarEvent
                            && !$isWeeklyScheduled
                            && !$isExplicitlyProgrammed;
                        $isScheduledDay = !$isNonWorkingDay && ($isExplicitlyProgrammed || ($isAssignedPeriod && $isWeeklyScheduled));
                        $isAbsence = $manualAbsence || (!$entry && !$exit && !$segmentWorked && $cellDate < $today && $isScheduledDay);
                        $calendarOnlyHoliday = attendance_calendar_holiday_display($calendarEventType, $entry, $exit, 'status');
                        $attendanceCode = '';
                        $attendanceLabel = '';
                        $incidents = [];
                        $laborCycle = $laborCycleDates[(int) $worker['worker_id']][$cellDate]['cycle'] ?? null;

                        if ($calendarOnlyHoliday) {
                            $attendanceLabel = 'Feriado';
                        } elseif ($laborCycle && ($laborCycle['rest'] || $laborCycle['transition'])
                            && ($calendarEventType === '' || $calendarEventType === 'rest') && !$manualAbsence && !$entry && !$exit && !$segmentWorked) {
                            $attendanceCode = $laborCycle['code'];
                            $attendanceLabel = $laborCycle['transition'] ? 'Día de transición del régimen 21×7' : 'Descanso del régimen 21×7';
                        } elseif ($isAbsence) {
                            $attendanceCode = 'F';
                            $attendanceLabel = 'Faltó';
                            $incidents[] = $manualAbsence ? ('Falta administrativa: ' . (string) ($manualOverride['reason'] ?? '')) : 'No registró asistencia';
                        } elseif ($entry || $exit || $segmentWorked) {
                            if ($isLate) $incidents[] = 'Tardanza';
                            if ($isEarlyExit) $incidents[] = 'Salida anticipada';
                            if (!$entry && !$segmentWorked) $incidents[] = 'Entrada no registrada';
                            if (!$exit && !$segmentWorked) $incidents[] = 'Salida no registrada';
                            if ($continuationOnly) $incidents[] = 'Jornada iniciada en otra fecha';

                            if ($isLate && $isEarlyExit) {
                                $attendanceCode = 'ATSA';
                                $attendanceLabel = 'Asistió con tardanza y salida anticipada';
                            } elseif ($isLate) {
                                $attendanceCode = 'T';
                                $attendanceLabel = 'Asistió con tardanza';
                            } elseif ($isEarlyExit) {
                                $attendanceCode = 'ASA';
                                $attendanceLabel = 'Asistió con salida anticipada';
                            } else {
                                $attendanceCode = 'A';
                                $attendanceLabel = 'Asistió sin incidencias';
                            }
                        }
                        if ($laborCycle && ($entry || $exit || $segmentWorked) && !$manualAbsence && !$calendarOnlyHoliday) {
                            $attendanceCode = $laborCycle['code'];
                            $attendanceLabel = 'Régimen 21×7 · ' . $laborCycle['code'] . ' · con marcación';
                            $incidents = [];
                        }

                        $manualResult = $dashboardDailyResults[(int) $worker['worker_id']][$cellDate] ?? null;
                        if (!$manualAbsence && !$calendarEvent && !$laborCycle && ($entry || $exit || $segmentWorked) && in_array($manualResult, ['puntual','tardanza'], true)) {
                            $attendanceCode = $manualResult === 'puntual' ? 'A' : 'T';
                            $attendanceLabel = $manualResult === 'puntual' ? 'Asistió sin incidencias' : 'Asistió con tardanza';
                        }

                        $restJustified = isset($restJustificationsByWorkerDate[(int) $worker['worker_id']][$cellDate])
                            && ($attendanceCode === 'D' || ($attendanceCode === '' && $calendarEventType === 'rest'));
                        if ($restJustified) {
                            $attendanceCode = 'DJ';
                            $attendanceLabel = 'Descanso justificado';
                        }
                        $baseAttendanceCode = $attendanceCode;
                        $editableNonWorking = $calendarEventType === 'non_working' && isset($calendarEvent['non_working_double_enabled']);
                        $extraDayNumber = (int) ($extraDaysByWorkerDate[(int) $worker['worker_id']][$cellDate] ?? 0);
                        $isExtraDay = $extraDayNumber > 0 && ($entry || $exit || $segmentWorked) && !$manualAbsence
                            && $calendarEventType === '';
                        if ($isExtraDay) {
                            $attendanceCode = 'DE' . $extraDayNumber;
                            $attendanceLabel = 'Día Extra ' . $extraDayNumber;
                        }
                        $isMobilization = false;
                        if (!$manualAbsence) {
                            $overrides = $dailyProjectOverrides[(int) $worker['worker_id']] ?? [];
                            $eligiblePairs = array_values(array_filter($cellPairs, static fn(array $pair): bool =>
                                ($pair['work_date'] ?? '') === $cellDate || !empty($pair['project_corrected'])
                            ));
                            if ($eligiblePairs) {
                                usort($eligiblePairs, static fn(array $a, array $b): int =>
                                    strcmp((string) ($a['entry_at'] ?? ''), (string) ($b['entry_at'] ?? ''))
                                    ?: ((int) ($a['entry_mark_id'] ?? 0) <=> (int) ($b['entry_mark_id'] ?? 0))
                                );
                                $lastPair = $eligiblePairs[count($eligiblePairs) - 1];
                                $projectId = (int) ($lastPair['entry_project_id'] ?? 0);
                                // En una sola marcación se conserva la corrección diaria anterior.
                                if (count($eligiblePairs) === 1 && empty($lastPair['project_corrected']) && array_key_exists($cellDate, $overrides)) {
                                    $projectId = (int) $overrides[$cellDate];
                                }
                                $isMobilization = isset($mobilizationProjectIds[$projectId]);
                            } elseif (!$cellPairs && array_key_exists($cellDate, $overrides)) {
                                $isMobilization = isset($mobilizationProjectIds[$overrides[$cellDate]]);
                            } elseif (!$cellPairs) {
                                $lastMark = $exit ?: $entry;
                                $isMobilization = isset($mobilizationProjectIds[(int) ($lastMark['project_id'] ?? 0)]);
                            }
                        }
                        if ($calendarEventType === 'holiday') {
                            $attendanceCode = attendance_calendar_worked_on_date($entry, $exit, $segmentWorked) ? 'A-FER' : 'FER';
                            $attendanceLabel = $attendanceCode === 'A-FER' ? 'Trabajo en feriado' : 'Feriado';
                            $isMobilization = false;
                        } elseif ($editableNonWorking) {
                            $attendanceCode = attendance_calendar_worked_on_date($entry, $exit, $segmentWorked) ? 'A-NL' : 'NL';
                            $attendanceLabel = $attendanceCode === 'A-NL' ? 'Trabajo en día no laborable' : 'No laborable';
                            $isMobilization = false;
                        }
                        if ($isMobilization) {
                            $attendanceCode = 'M';
                            $attendanceLabel = 'Movilización';
                        }
                        $isPurchasedDay = isset($purchasedDayRanges[(int)$worker['worker_id']][$cellDate]);
                        if ($isPurchasedDay) {
                            $attendanceCode = 'DC';
                            $attendanceLabel = 'Día comprado';
                        }

                        $cellClass = preg_match('/^DE[1-9][0-9]*$/', $attendanceCode) ? 'matrix-extra-day' : match ($attendanceCode) {
                            'F' => 'matrix-absent',
                            'T' => 'matrix-attendance-warning',
                            'ASA' => 'matrix-early-exit',
                            'ATSA' => 'matrix-attendance-critical',
                            'A' => 'matrix-ok',
                            'A-FER' => 'matrix-worked-holiday',
                            'A-NL' => 'matrix-worked-non-working',
                            'DJ' => 'matrix-rest-justified',
                            default => match ($calendarEventType) {
                                'vacation' => 'matrix-vacation',
                                'permission' => 'matrix-permission',
                                'rest' => 'matrix-rest',
                                'holiday' => 'matrix-holiday',
                                'non_working' => 'matrix-non-working',
                                default => 'matrix-empty',
                            },
                        };
                        if ($laborCycle && $attendanceCode === $laborCycle['code']) {
                            $cellClass = $laborCycle['rest'] ? 'matrix-rest' : ($laborCycle['transition'] ? 'matrix-non-working' : 'matrix-ok');
                        }
                        if ($isMobilization) $cellClass = 'matrix-mobilization';
                        if ($isPurchasedDay) $cellClass = 'matrix-purchased-day';
                        if (!$isAssignedPeriod && $attendanceCode === '' && !$calendarEvent) {
                            $cellClass = 'matrix-empty';
                        }
                        $calendarLabel = $calendarEvent
                            ? attendance_calendar_event_label($calendarEventType)
                            : (!$isAssignedPeriod
                                ? 'Sin asignación activa para esta fecha'
                                : ($isRestDay ? 'Sin horario configurado' : 'Sin marcaciones'));
                        $detailLabel = $attendanceLabel ?: $calendarLabel;
                        $calendarScope = $calendarEvent ? match ((string) ($calendarEvent['scope_type'] ?? 'all')) {
                            'worker' => 'Individual',
                            'company' => 'Empresa: ' . (string) ($calendarEvent['company_name'] ?? '-'),
                            default => 'Todo el personal',
                        } : '';
                        $detailIncidents = $calendarEvent
                            ? (string) ($calendarEvent['name'] ?? 'Sin incidencias') . ' · ' . $calendarScope . ' · Registro #' . (int) $calendarEvent['id']
                            : (!$isAssignedPeriod
                                ? 'No aplica'
                                : ($incidents ? implode(' / ', $incidents) : 'Sin incidencias'));
                        $manualAudit = isset($manualDayOverrides[(int) $worker['worker_id']][$cellDate]) && $calendarEvent
                            ? null : ($manualAdjustmentsByWorkerDate[(int) $worker['worker_id']][$cellDate] ?? null);
                        $manualCorrectionAllowed = is_admin() && !$continuationOnly && ($cellDate < $today || ($cellDate === $today && ($entry || $exit)));
                        $entryLocation = (string) ($entry['location'] ?? '');
                        $exitLocation = (string) ($exit['location'] ?? '');
                        if (count($cellPairs) === 1) {
                            $entryLocation = (string) ($cellPairs[0]['entry_location'] ?? $entryLocation);
                            $exitLocation = (string) ($cellPairs[0]['exit_location'] ?? $exitLocation);
                        }
                        $markedScheduleId = (int) ($entry['schedule_id'] ?? $exit['schedule_id'] ?? 0);
                        $markedProjectId = (int) ($entry['project_id'] ?? 0) ?: (int) ($exit['project_id'] ?? 0);
                        $displayScheduleId = $markedScheduleId ?: $scheduleId;
                        $markedScheduleLabel = $displayScheduleId > 0
                            ? ($markedScheduleLabels[$displayScheduleId][(int) date('N', strtotime($cellDate))]
                                ?? $markedScheduleLabels[$displayScheduleId][0]
                                ?? 'Horario registrado no disponible')
                            : 'Sin horario registrado';
                        if ($entry && $exit && (int) ($entry['schedule_id'] ?? 0) !== (int) ($exit['schedule_id'] ?? 0)) {
                            $markedScheduleLabel .= ' · La salida tiene otro horario';
                        }
                        ?>
                        <td class="<?= e($cellClass) ?> js-attendance-matrix-cell"
                            role="button"
                            tabindex="0"
                            data-date="<?= e(date('d/m/Y', strtotime($cellDate))) ?>"
                            data-date-iso="<?= e($cellDate) ?>"
                            data-segment-pairs="<?= e(json_encode($cellPairDetails, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"
                            data-segment-net-minutes="<?= (int) ($dashboardSegmentTotals[(int) $worker['worker_id']][$cellDate]['net_minutes'] ?? 0) ?>"
                            data-segment-gross-minutes="<?= (int) ($dashboardSegmentTotals[(int) $worker['worker_id']][$cellDate]['gross_minutes'] ?? 0) ?>"
                            data-segment-lunch-minutes="<?= (int) ($dashboardSegmentTotals[(int) $worker['worker_id']][$cellDate]['break_minutes'] ?? 0) ?>"
                            data-continuation-only="<?= $continuationOnly ? '1' : '0' ?>"
                            data-worker-id="<?= (int) $worker['worker_id'] ?>"
                            data-report-signed="<?= isset($signedReportWorkers[(int) $worker['worker_id']]) ? '1' : '0' ?>"
                            data-assigned="<?= $isAssignedPeriod && $worker['assignment_valid_from'] <= $cellDate && ($worker['assignment_valid_until'] === '' || $worker['assignment_valid_until'] >= $cellDate) ? '1' : '0' ?>"
                            data-schedule-id="<?= $scheduleId ?>"
                            data-manual-enabled="<?= $manualCorrectionAllowed ? '1' : '0' ?>"
                            data-manual-lock="<?= $cellDate === $today ? 'today' : ($cellDate > $today ? 'future' : '') ?>"
                            data-adjusted-by="<?= e((string) ($manualAudit['administrator'] ?? '')) ?>"
                            data-adjusted-at="<?= $manualAudit ? e(date('d/m/Y H:i', strtotime((string) $manualAudit['created_at']))) : '' ?>"
                            data-manual-reason="<?= e((string) ($manualAudit['reason'] ?? '')) ?>"
                            data-worker="<?= e($worker['name']) ?>"
                            data-company="<?= e($worker['company']) ?>"
                            data-entry="<?= e($entry['time'] ?? '-') ?>"
                            data-exit="<?= e($exit['time'] ?? '-') ?>"
                            data-entry-location="<?= e($entryLocation ?: '-') ?>"
                            data-exit-location="<?= e($exitLocation ?: '-') ?>"
                            data-entry-administrative="<?= !empty($entry['administrative']) ? '1' : '0' ?>"
                            data-exit-administrative="<?= !empty($exit['administrative']) ? '1' : '0' ?>"
                            data-entry-location-id="<?= (int) ($entry['location_id'] ?? $worker['assignment_location_id']) ?>"
                            data-exit-location-id="<?= (int) ($exit['location_id'] ?? $worker['assignment_location_id']) ?>"
                            data-entry-schedule-id="<?= (int) ($entry['schedule_id'] ?? 0) ?>"
                            data-marked-schedule-id="<?= $markedScheduleId ?>"
                            data-marked-schedule-label="<?= e($markedScheduleLabel) ?>"
                            data-marked-project-id="<?= $markedProjectId ?>"
                            data-calendar-type="<?= e($calendarEventType) ?>"
                            data-non-working-editable="<?= $editableNonWorking ? '1' : '0' ?>"
                            data-labor-regime="<?= $laborCycle ? '21x7' : 'regular' ?>"
                            data-labor-cycle-code="<?= e((string) ($laborCycle['code'] ?? '')) ?>"
                            data-holiday-double-enabled="<?= ($editableNonWorking ? !(bool) $calendarEvent['non_working_double_enabled'] : isset($holidayDoubleDisabled[(int) $worker['worker_id']][$cellDate])) ? '0' : '1' ?>"
                            data-calendar-name="<?= e((string) ($calendarEvent['name'] ?? '')) ?>"
                            data-entry-project-id="<?= (int) ($entry['project_id'] ?? 0) ?>"
                            data-daily-project-id="<?= e(array_key_exists($cellDate, $dailyProjectOverrides[(int) $worker['worker_id']] ?? []) ? (string) $dailyProjectOverrides[(int) $worker['worker_id']][$cellDate] : '') ?>"
                            data-field-highlights="<?= e(json_encode($manualFieldHighlights[(int) $worker['worker_id']][$cellDate] ?? null, JSON_UNESCAPED_UNICODE)) ?>"
                            data-regime-corrected="<?= !empty($regimeCorrections[(int) $worker['worker_id']][$cellDate]) ? '1' : '0' ?>"
                            data-assignment-project-id="<?= (int) $worker['assignment_project_id'] ?>"
                            data-code="<?= e($attendanceCode ?: attendance_calendar_event_abbreviation($calendarEventType)) ?>"
                            data-base-code="<?= e($baseAttendanceCode) ?>"
                            data-day-type="<?= isset($programmedExtraDaysByWorkerDate[(int) $worker['worker_id']][$cellDate]) ? 'extra' : 'regular' ?>"
                            data-day-type-available="<?= $extraDaysAvailable ? '1' : '0' ?>"
                            data-manual-absence="<?= $manualAbsence ? '1' : '0' ?>"
                            data-status="<?= e(strip_tags($detailLabel)) ?>"
                            data-incidents="<?= e($detailIncidents) ?>"
                            aria-label="Ver detalle de <?= e($worker['name']) ?> del <?= e(date('d/m/Y', strtotime($cellDate))) ?>">
                            <?php if ($attendanceCode !== ''): ?>
                                <span title="<?= e(strip_tags($attendanceLabel)) ?>"><?php if (in_array($attendanceCode, ['A-FER', 'A-NL'], true)): ?>A-<b><?= e(substr($attendanceCode, 2)) ?></b><?php else: ?><?= e($attendanceCode) ?><?php endif; ?></span>
                            <?php elseif ($isNonWorkingDay): ?>
                                <span title="<?= e($detailIncidents) ?>"><?= e(attendance_calendar_event_abbreviation($calendarEventType)) ?></span>
                            <?php elseif (!$isAssignedPeriod): ?>
                                <span title="Sin asignación activa para esta fecha">-</span>
                            <?php elseif ($isRestDay): ?>
                                <span title="Sin horario configurado">-</span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$matrixRows): ?>
                <tr><td colspan="<?= $daysInMonth + 1 ?>" class="text-muted">No hay datos para mostrar.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<section class="work-panel attendance-monthly-summary" id="attendanceLiveSummary" aria-labelledby="attendanceMonthlySummaryTitle">
        <div class="attendance-monthly-summary-header">
            <div>
                <h3 id="attendanceMonthlySummaryTitle">Resumen por fechas seleccionadas</h3>
                <p>Totales por trabajador durante el periodo seleccionado.</p>
            </div>
            <span><?= $summaryWorkerCount ?> trabajador<?= $summaryWorkerCount === 1 ? '' : 'es' ?></span>
        </div>

        <div class="table-responsive attendance-monthly-summary-wrap">
            <table class="attendance-monthly-summary-table">
                <thead>
                <tr>
                    <th>Personal</th>
                    <th>Asistencias</th>
                    <th>Tardanzas</th>
                    <th>Faltas</th>
                    <th>Asisti&oacute; con salida anticipada</th>
                    <th>Asistió con tardanza y salida anticipada</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($matrixSummary as $summary): ?>
                    <tr>
                        <td class="attendance-summary-worker">
                            <strong><?= e($summary['name']) ?></strong>
                            <span><?= e($summary['company']) ?></span>
                        </td>
                        <td>
                            <span class="attendance-summary-metric metric-attendance">
                                <i class="fa-solid fa-check" aria-hidden="true"></i>
                                <strong><?= (int) $summary['attendances'] ?></strong>
                            </span>
                        </td>
                        <td>
                            <span class="attendance-summary-metric metric-late">
                                <i class="fa-solid fa-clock" aria-hidden="true"></i>
                                <strong><?= (int) $summary['late'] ?></strong>
                            </span>
                        </td>
                        <td>
                            <span class="attendance-summary-metric metric-absence">
                                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                                <strong><?= (int) $summary['absences'] ?></strong>
                            </span>
                        </td>
                        <td>
                            <span class="attendance-summary-metric metric-early-exit">
                                <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
                                <strong><?= (int) $summary['early_exit'] ?></strong>
                            </span>
                        </td>
                        <td>
                            <span class="attendance-summary-metric metric-late-early-exit">
                                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                <strong><?= (int) $summary['late_early_exit'] ?></strong>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$matrixSummary): ?>
                    <tr>
                        <td colspan="6" class="attendance-summary-empty">No hay datos para resumir.</td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <div class="attendance-summary-pagination" aria-label="Paginación de la matriz y el resumen">
            <span>Mostrando <?= $summaryWorkerCount ? (($summaryPage - 1) * $summaryPageSize + 1) : 0 ?>–<?= min($summaryPage * $summaryPageSize, $summaryWorkerCount) ?> de <?= $summaryWorkerCount ?> trabajadores</span>
            <?php if ($summaryPageCount > 1): ?>
                <nav class="d-flex align-items-center gap-2" aria-label="Páginas de trabajadores">
                    <?php if ($summaryPage > 1): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($summaryPageUrl($summaryPage - 1)) ?>">Anterior</a><?php endif; ?>
                    <span class="small fw-semibold">Página <?= $summaryPage ?> de <?= $summaryPageCount ?></span>
                    <?php if ($summaryPage < $summaryPageCount): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($summaryPageUrl($summaryPage + 1)) ?>">Siguiente</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>
    </section>
</div>

<div class="modal fade" id="attendanceAdditionalSegmentsModal" tabindex="-1" aria-labelledby="attendanceAdditionalSegmentsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header"><div><h2 class="modal-title fs-5" id="attendanceAdditionalSegmentsTitle">Tramos adicionales</h2><small class="text-muted" id="attendanceAdditionalSegmentsSubtitle"></small></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
            <div class="modal-body"><div class="row g-3" id="attendanceAdditionalSegmentsList"></div></div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Volver al detalle</button></div>
        </div>
    </div>
</div>
<div class="modal fade" id="attendanceMatrixDetailModal" tabindex="-1" aria-labelledby="attendanceMatrixDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable attendance-matrix-modal-dialog">
        <div class="modal-content attendance-matrix-detail-modal">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title" id="attendanceMatrixDetailTitle">Detalle de asistencia</h2>
                    <small class="text-muted" id="matrixDetailDate"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <div class="attendance-detail-layout">
                    <section class="attendance-detail-overview" aria-label="Resumen de asistencia">
                        <div class="attendance-detail-person"><span class="attendance-detail-person-icon"><i class="fa-solid fa-user-check"></i></span><div><strong id="matrixDetailWorker"></strong><span id="matrixDetailCompany"></span></div></div>
                        <div class="attendance-detail-status"><span class="badge" id="matrixDetailBadge"></span><strong id="matrixDetailStatus"></strong></div>
                        <dl class="attendance-detail-grid mb-0">
                            <dt><i class="fa-regular fa-clock"></i> Entrada</dt><dd><span id="matrixDetailEntry"></span><small class="d-none text-primary" id="matrixDetailEntrySource"> · Registro administrativo</small></dd>
                            <dt><i class="fa-solid fa-location-dot"></i> Lugar de entrada</dt><dd id="matrixDetailEntryLocation"></dd>
                            <dt><i class="fa-solid fa-arrow-right-from-bracket"></i> Salida</dt><dd><span id="matrixDetailExit"></span><small class="d-none text-primary" id="matrixDetailExitSource"> · Registro administrativo</small></dd>
                            <dt><i class="fa-solid fa-location-dot"></i> Lugar de salida</dt><dd id="matrixDetailExitLocation"></dd>
                            <dt><i class="fa-solid fa-circle-info"></i> Incidencias</dt><dd id="matrixDetailIncidents"></dd>
                        </dl>
                        <div class="alert alert-primary py-2 px-3 mt-3 mb-0 small d-none" id="matrixContinuedSegmentNotice" role="note"></div>
                        <button type="button" class="btn btn-outline-primary btn-sm mt-3 d-none" id="matrixViewAdditionalSegments"><i class="fa-solid fa-list me-1" aria-hidden="true"></i>Ver tramos</button>
                        <?php if (is_admin()): ?><div class="attendance-manual-audit d-none" id="matrixManualAudit"><span><i class="fa-solid fa-shield-halved"></i></span><div><small>Última actualización administrativa</small><strong id="matrixManualAuditUser"></strong><time id="matrixManualAuditDate"></time><p class="attendance-manual-audit-reason d-none" id="matrixManualAuditReason"></p></div></div><?php endif; ?>
                    </section>
                    <?php if (is_admin()): ?>
                    <div class="attendance-detail-controls">
                    <div class="alert alert-warning d-none" id="matrixClosedReportWarning" role="status">Este mes ya tiene un cierre. Si guarda una corrección, el reporte se actualizará y ambas partes deberán cerrarlo nuevamente. Los cierres anteriores quedarán auditados.</div>
                    <div class="attendance-manual-locked d-none" id="matrixManualLocked" role="status">
                        <span><i class="fa-solid fa-calendar-day"></i></span>
                        <div><strong>Corrección aún no disponible</strong><p id="matrixManualLockedMessage">La jornada actual todavía está en curso.</p><small>Podrá corregirse a partir del día siguiente.</small></div>
                    </div>
                    <button class="btn btn-outline-primary btn-sm d-none mb-3" type="button" id="matrixAdminMarkOpen"><i class="fa-solid fa-user-clock me-1"></i>Registrar marcación administrativa de hoy</button>
                    <form id="attendanceManualCorrectionForm" class="attendance-manual-form">
                        <input type="hidden" name="worker_id" id="matrixManualWorkerId"><input type="hidden" name="mark_date" id="matrixManualDate">
                        <div class="attendance-manual-heading"><span><i class="fa-solid fa-user-clock"></i></span><div><strong>Corrección administrativa</strong><small>Actualice los datos de la asistencia.</small></div></div>
                        <div class="mb-3 d-none" id="matrixManualPairWrap" hidden><label class="form-label fw-semibold" for="matrixManualPair">Tramo a corregir</label><select class="form-select" id="matrixManualPair"></select><small class="text-muted">La entrada y salida de cada opción pertenecen al mismo tramo.</small></div>
                        <input type="hidden" name="entry_mark_id" id="matrixManualEntryMarkId"><input type="hidden" name="exit_mark_id" id="matrixManualExitMarkId">
                        <fieldset class="attendance-result-choice"><legend>Resultado de asistencia</legend><div class="attendance-result-options">
                            <label class="attendance-result-option result-on-time" for="matrixManualResultPunctual"><input type="radio" name="attendance_result" id="matrixManualResultPunctual" value="puntual" required><span><i class="fa-solid fa-circle-check"></i><strong>Asistió sin incidencias</strong></span></label>
                            <label class="attendance-result-option result-late" for="matrixManualResultLate"><input type="radio" name="attendance_result" id="matrixManualResultLate" value="tardanza" required><span><i class="fa-solid fa-clock"></i><strong>Asistió con tardanza</strong></span></label>
                            <label class="attendance-result-option result-absent" for="matrixManualResultAbsent"><input type="radio" name="attendance_result" id="matrixManualResultAbsent" value="falta" required><span><i class="fa-solid fa-user-xmark"></i><strong>Faltó</strong></span></label>
                        </div></fieldset>
                        <div class="attendance-day-type" id="matrixDayTypeSection">
                            <label class="form-label fw-semibold" for="matrixDayType">Tipo de día</label>
                            <div class="attendance-day-type-row"><select class="form-select" id="matrixDayType">
                                <option value="regular">Día Regular</option>
                                <option value="extra">Día Extra</option>
                            </select><span class="attendance-day-type-hint" id="matrixDayTypeHint">Se numera por fecha para cada trabajador (DE1, DE2...).</span></div>
                        </div>
                        <div class="attendance-manual-calendar mt-3 d-none" id="matrixManualCalendarSection">
                            <div class="attendance-calendar-label"><label class="form-label fw-semibold" for="matrixManualCalendarType">Calendario laboral</label><button class="attendance-holiday-info-button d-none" type="button" id="matrixHolidayInfoButton" aria-label="Información sobre el cálculo en feriado" title="Cómo se calculan las horas en feriado"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i></button><label class="attendance-holiday-double-switch d-none" id="matrixHolidayDoubleWrap" for="matrixHolidayDoubleEnabled"><input class="form-check-input" type="checkbox" id="matrixHolidayDoubleEnabled" role="switch" checked><span id="matrixHolidayDoubleLabel">Duplicar horas</span></label></div>
                            <select class="form-select" id="matrixManualCalendarType" name="calendar_event_type">
                                <option value="">Sin cambio en calendario laboral</option>
                                <option value="vacation">Vacaciones</option>
                                <option value="rest">Descanso</option>
                                <option value="holiday">Feriado</option>
                                <option value="non_working">No laborable</option>
                            </select>
                            <div class="mt-2 d-none" id="matrixManualRestKindField">
                                <label class="form-label fw-semibold" for="matrixManualRestKind">Tipo de descanso</label>
                                <select class="form-select" id="matrixManualRestKind" name="rest_kind" disabled>
                                    <option value="">Seleccione una modalidad</option>
                                    <option value="hours">A cuenta de horas</option>
                                    <option value="regime">Régimen laboral</option>
                                </select>
                            </div>
                            <small class="text-muted mt-2" id="matrixCalendarHint">El feriado muestra A-FER cuando hay trabajo registrado. Los demás feriados muestran FER.</small>
                            <small class="text-muted mt-2 d-none" id="matrixNonWorkingHint">Complete la entrada y la salida para mostrar A-NL. Si no hay trabajo registrado, se muestra NL.</small>
                        </div>
                        <div class="attendance-manual-fields">
                            <div class="attendance-manual-schedule"><div class="attendance-exit-label"><label class="form-label" for="matrixManualScheduleSelect">Horario de la marcación</label><button class="btn btn-outline-primary btn-sm d-none" type="button" id="matrixPermitScheduleEdit"><i class="fa-solid fa-pen me-1"></i>Permitir editar</button></div><strong id="matrixManualSchedule">Sin horario registrado</strong><div class="d-none" id="matrixManualScheduleEditor"><select class="form-select select2-searchable" name="schedule_id" id="matrixManualScheduleSelect" data-placeholder="Buscar horario" data-no-results="No se encontraron horarios" required disabled><option value="">Seleccione un horario</option><?php foreach ($markedScheduleLabels as $scheduleId => $labels): ?><option value="<?= (int) $scheduleId ?>" <?= isset($activeScheduleIds[(int) $scheduleId]) ? '' : 'disabled' ?>><?= e($labels[0]) ?></option><?php endforeach; ?></select></div></div>
                            <div class="attendance-exit-date-fields">
                            <div class="attendance-mark-input"><label class="form-label" for="matrixManualExitDay">Día de la salida</label><select class="form-select" name="exit_day_offset" id="matrixManualExitDay"><option value="0">El mismo día de la entrada</option><option value="1">Al día siguiente de la entrada</option></select></div>
                            <div class="attendance-mark-input d-none" id="matrixManualExitDateWrap"><label class="form-label" for="matrixManualExitDate">Fecha real de salida</label><input class="form-control" type="date" id="matrixManualExitDate" name="exit_date" max="<?= e($today) ?>" disabled></div>
                            </div>
                            <div class="attendance-manual-location attendance-manual-project attendance-mark-input"><label class="form-label" for="matrixManualProject">Proyecto</label><select class="form-select select2-searchable" name="project_id" id="matrixManualProject" data-placeholder="Buscar proyecto" data-no-results="No se encontraron proyectos"><option value="">Sin proyecto</option><?php foreach ($correctionProjects as $project): ?><option value="<?= (int) $project['id'] ?>" <?= (int) $project['status'] === 1 ? '' : 'disabled' ?>><?= e($project['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="attendance-mark-input"><label class="form-label" for="matrixManualEntry">Primera entrada</label><input class="form-control" type="time" name="entry_time" id="matrixManualEntry"></div>
                            <div class="attendance-mark-input"><div class="attendance-exit-label"><label class="form-label" for="matrixManualExit">Última salida</label><button class="btn btn-outline-primary btn-sm d-none" type="button" id="matrixPermitExitEdit"><i class="fa-solid fa-pen me-1"></i>Permitir editar</button></div><input class="form-control" type="time" name="exit_time" id="matrixManualExit"><input type="hidden" name="allow_today_exit" id="matrixAllowTodayExit" value="0"></div>
                            <div class="attendance-manual-location attendance-mark-input"><label class="form-label" for="matrixManualEntryLocation">Lugar de marcación de entrada</label><select class="form-select select2-searchable" name="entry_location_id" id="matrixManualEntryLocation" data-placeholder="Buscar lugar de entrada" data-no-results="No se encontraron lugares"><option value="">Seleccione un lugar</option><?php foreach ($attendanceLocations as $location): ?><option value="<?= (int) $location['id'] ?>"><?= e($location['name']) ?></option><?php endforeach; ?></select></div>
                            <div class="attendance-manual-location attendance-mark-input"><label class="form-label" for="matrixManualExitLocation">Lugar de marcación de salida</label><select class="form-select select2-searchable" name="exit_location_id" id="matrixManualExitLocation" data-placeholder="Buscar lugar de salida" data-no-results="No se encontraron lugares"><option value="">Seleccione un lugar</option><?php foreach ($attendanceLocations as $location): ?><option value="<?= (int) $location['id'] ?>"><?= e($location['name']) ?></option><?php endforeach; ?></select></div>
                        </div>
                    </form>
                    <form id="attendanceLaborRegimeForm" class="attendance-labor-regime-form">
                        <div class="attendance-manual-heading"><span><i class="fa-solid fa-user-gear"></i></span><div><strong>Corregir régimen laboral</strong><small>Regular interrumpe el ciclo; 21×7 lo inicia o continúa. Las marcaciones se conservan.</small></div></div>
                        <div class="attendance-labor-regime-fields">
                            <div><label class="form-label" for="matrixLaborRegime">Régimen</label><select class="form-select" id="matrixLaborRegime" name="regime"><option value="regular">Regular</option><option value="21x7">21×7</option></select></div>
                            <div><label class="form-label" for="matrixLaborReason">Motivo del cambio de régimen</label><input class="form-control" id="matrixLaborReason" name="reason" maxlength="500" placeholder="Solo si cambia el régimen"></div>
                        </div>
                        <div class="attendance-manual-reason mt-2"><label class="form-label" for="matrixManualReason">Observación</label><textarea class="form-control" name="reason" id="matrixManualReason" form="attendanceManualCorrectionForm" rows="2" maxlength="500" required placeholder="Ej.: El servidor no estuvo disponible durante el ingreso."></textarea></div>
                        <div class="attendance-labor-regime-actions"><small><i class="fa-solid fa-lock"></i> Se guardarán solo los cambios realizados.</small><button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk me-1"></i>Guardar cambios</button></div>
                    </form>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cerrar</button>
            </div>
        </div>
    </div>
</div>
<?php if (is_admin()): ?>
<div class="modal fade" id="attendanceAdminMarkModal" tabindex="-1" aria-labelledby="attendanceAdminMarkTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable admin-mark-dialog">
        <form class="modal-content admin-mark-modal" id="attendanceAdminMarkForm">
            <div class="modal-header">
                <div><h2 class="modal-title fs-5" id="attendanceAdminMarkTitle">Marcación administrativa de hoy</h2><small class="text-muted" id="adminMarkWorkerLabel"></small></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
                <div class="modal-body">
                    <input type="hidden" name="worker_id" id="adminMarkWorkerId">
                    <input type="hidden" name="mark_date" id="adminMarkDate">
                    <div class="d-flex flex-wrap gap-2 mb-3" id="adminMarkStatus" aria-live="polite"></div>
                    <div class="alert alert-warning d-none" id="adminMarkClosedReportWarning">Este mes ya tiene un cierre. Al guardar, el reporte se actualizará y ambas partes deberán cerrarlo nuevamente.</div>
                    <fieldset class="attendance-result-choice" id="adminMarkResultGroup"><legend>Resultado de asistencia</legend><div class="attendance-result-options">
                        <label class="attendance-result-option result-on-time"><input type="radio" name="attendance_result" value="puntual" checked required><span><i class="fa-solid fa-circle-check"></i><strong>Asistió sin incidencias</strong></span></label>
                        <label class="attendance-result-option result-late"><input type="radio" name="attendance_result" value="tardanza" required><span><i class="fa-solid fa-clock"></i><strong>Asistió con tardanza</strong></span></label>
                        <label class="attendance-result-option result-absent"><input type="radio" name="attendance_result" value="falta" required><span><i class="fa-solid fa-user-xmark"></i><strong>Faltó</strong></span></label>
                    </div></fieldset>
                    <small class="d-block text-muted mb-3" id="adminMarkResultHelp">La falta se registra sin crear una marcación; las marcaciones existentes se conservan.</small>
                    <div class="mb-3"><label class="form-label" for="adminMarkType">Tipo de marcación</label><select class="form-select" name="mark_type" id="adminMarkType" required><option value="entrada">Entrada</option><option value="salida">Salida</option></select></div>
                    <div class="row g-3">
                        <div class="col-sm-6"><label class="form-label" for="adminMarkTime">Hora</label><input class="form-control" type="time" name="mark_time" id="adminMarkTime" required></div>
                        <div class="col-sm-6"><label class="form-label" for="adminMarkSchedule">Horario</label><select class="form-select select2-searchable" name="schedule_id" id="adminMarkSchedule" data-placeholder="Buscar horario" data-no-results="No se encontraron horarios" required><option value="">Seleccione un horario</option><?php foreach ($adminMarkSchedules as $schedule): ?><option value="<?= (int) $schedule['id'] ?>"><?= e($schedule['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-sm-6"><label class="form-label" for="adminMarkLocation">Lugar de marcación</label><select class="form-select" name="location_id" id="adminMarkLocation" required><option value="">Seleccione un lugar</option><?php foreach ($attendanceLocations as $location): ?><option value="<?= (int) $location['id'] ?>"><?= e($location['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-sm-6"><label class="form-label" for="adminMarkProject">Proyecto</label><select class="form-select select2-searchable" name="project_id" id="adminMarkProject" data-placeholder="Buscar proyecto" data-no-results="No se encontraron proyectos" required><option value="">Seleccione un proyecto</option><?php foreach ($adminMarkProjects as $project): ?><option value="<?= (int) $project['id'] ?>"><?= e($project['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12"><label class="form-label" for="adminMarkReason">Motivo</label><textarea class="form-control" name="reason" id="adminMarkReason" rows="2" maxlength="500" required placeholder="Indique por qué el trabajador no pudo marcar personalmente."></textarea></div>
                        <div class="col-12"><label class="form-label" for="adminMarkLaborRegime">Régimen laboral</label><select class="form-select" name="labor_regime" id="adminMarkLaborRegime"><option value="regular">Regular</option><option value="21x7">21×7</option></select><small class="text-muted">Se conserva el régimen actual si no lo cambia.</small></div>
                        <div class="col-12 d-none" id="adminMarkLaborReasonGroup"><label class="form-label" for="adminMarkLaborReason">Motivo del cambio de régimen</label><input class="form-control" name="labor_reason" id="adminMarkLaborReason" maxlength="500" placeholder="Indique por qué cambia el régimen laboral"></div>
                    </div>
                </div>
                <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cerrar</button><button class="btn btn-primary" type="submit">Guardar marcación</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
