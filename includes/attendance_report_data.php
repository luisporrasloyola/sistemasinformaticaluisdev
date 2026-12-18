<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/attendance_calendar.php';
require_once __DIR__ . '/attendance_report_daily.php';
require_once __DIR__ . '/attendance_labor_cycle.php';
require_once __DIR__ . '/attendance_report_hours.php';
require_once __DIR__ . '/attendance_holiday_double.php';
require_once __DIR__ . '/attendance_extra_day_dates.php';
require_once __DIR__ . '/attendance_segment_time.php';
require_once __DIR__ . '/attendance_daily_segment_locations.php';
require_once __DIR__ . '/attendance_daily_segment_projects.php';
require_once __DIR__ . '/attendance_daily_result_overrides.php';
require_once __DIR__ . '/attendance_segment_overtime.php';
require_once __DIR__ . '/attendance_report_period.php';

function attendance_report_time(?string $time): string
{
    return $time ? substr($time, 0, 5) : '-';
}

/** Fecha real del evento; no confundir con el día de inicio de la jornada. */
function attendance_report_stamp_date(string $stamp): string
{
    return $stamp !== '' ? (new DateTimeImmutable($stamp))->format('d/m/Y') : '-';
}

/** Oculta filas pendientes sin marcación ni programación explícita; conserva días especiales. */
function attendance_report_visible_rows(array $rows): array
{
    return array_values(array_filter($rows, static fn(array $row): bool =>
        (string)($row['state_key'] ?? '') !== 'pending'
        || !empty($row['explicit_program'])
        || !empty($row['calendar_event_type'])
        || !empty($row['segment_worked'])
        || !empty($row['mark_pairs'])
        || !empty($row['purchased_day'])
    ));
}

/** Distingue una marcación real de la continuidad de un tramo en otra fecha. */
function attendance_report_pair_display(array $pair, string $date, string $type): array
{
    $stamp = (string) ($pair[$type . '_at'] ?? '');
    if ($stamp === '') return ['time' => '-', 'detail' => 'Sin salida registrada'];
    $actualDate = substr($stamp, 0, 10);
    if ($actualDate === $date) {
        return ['time' => (string) $pair[$type . '_time'], 'detail' => attendance_report_stamp_date($stamp)];
    }
    // La hora representa el límite de la fecha de la fila, no una marcación nueva.
    return ['time' => $type === 'entry' ? '00:00' : '24:00',
        'detail' => attendance_report_stamp_date($date)];
}

function attendance_report_trips_by_date(array $trips): array
{
    $byDate = [];
    foreach ($trips as $trip) {
        $byDate[(string) $trip['trip_date']][] = $trip;
    }
    foreach ($byDate as &$dayTrips) {
        usort($dayTrips, static fn (array $a, array $b): int => strcmp((string) $a['started_at'], (string) $b['started_at']));
    }
    unset($dayTrips);
    return $byDate;
}

/** Vincula cada desplazamiento únicamente al tramo que contiene su inicio. */
function attendance_report_trips_by_pair(array $trips, array $pairs): array
{
    $grouped = [];
    $unmatched = [];
    foreach ($trips as $trip) {
        $started = (string) ($trip['started_at'] ?? '');
        $match = null;
        foreach ($pairs as $pair) {
            $entry = (string) ($pair['entry_at'] ?? '');
            $exit = (string) ($pair['exit_at'] ?? '');
            if ($started !== '' && $entry !== '' && $started >= $entry && ($exit === '' || $started < $exit)) {
                if ($match === null || $entry > (string) $match['entry_at']) $match = $pair;
            }
        }
        if ($match && !empty($match['entry_mark_id'])) $grouped[(int) $match['entry_mark_id']][] = $trip;
        else $unmatched[] = $trip;
    }
    return ['pairs' => $grouped, 'unmatched' => $unmatched];
}

/** Solo muestra una entrada cuando la llegada al destino mostrado está confirmada. */
function attendance_report_trip_arrival_label(array $trip): string
{
    if (empty($trip['ended_at']) || ($trip['completion_type'] ?? '') === 'returned_without_arrival') return '';
    if (!in_array((string)($trip['status'] ?? ''), ['finalizado', 'registrado'], true)) return '';
    if (($trip['status'] ?? '') !== 'registrado') {
        $first = (int)($trip['first_destination_location_id'] ?? 0);
        $last = (int)($trip['last_location_id'] ?? 0);
        if ($last && (!$first || $first !== $last)) return '';
    }
    $timestamp = strtotime((string)$trip['ended_at']);
    if ($timestamp === false) return '';
    return 'E: ' . date('H:i', $timestamp) . (date('Y-m-d', $timestamp) !== (string)($trip['trip_date'] ?? '') ? ' · ' . date('d/m/Y', $timestamp) : '');
}

function attendance_report_rest_justifications_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try {
        db()->query('SELECT id FROM attendance_rest_justifications LIMIT 1');
        return $available = true;
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') return $available = false;
        throw $error;
    }
}

function attendance_report_hour_adjustments_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try { db()->query('SELECT worker_id FROM attendance_worked_hour_adjustments LIMIT 0'); return $available = true; }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return $available = false; throw $error; }
}

function attendance_report_worked_doublings_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try {
        db()->query('SELECT worker_id FROM attendance_worked_hour_doublings LIMIT 1');
        return $available = true;
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') return $available = false;
        throw $error;
    }
}

/** Detalle auditable de las horas compradas dentro del período exportado. */
function attendance_report_hour_purchase_days_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try {
        db()->query('SELECT purchase_unit, quantity_decimal FROM attendance_hour_purchases LIMIT 1');
        return $available = true;
    } catch (PDOException $error) {
        if (in_array($error->getCode(), ['42S02', '42S22'], true)) return $available = false;
        throw $error;
    }
}

function attendance_purchase_ranges_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try { db()->query('SELECT purchase_end_date FROM attendance_hour_purchases LIMIT 0'); return $available = true; }
    catch (PDOException $error) { if (in_array($error->getCode(), ['42S02','42S22'], true)) return $available = false; throw $error; }
}

function attendance_report_hour_purchases(int $workerId, string $dateFrom, string $dateTo): array
{
    if ($workerId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)
        || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) || $dateFrom > $dateTo) {
        return [];
    }

    try {
        $daysAvailable = attendance_report_hour_purchase_days_available();
        $fields = $daysAvailable
            ? 'p.id, p.purchase_date, p.purchase_unit, p.quantity_decimal, p.hours_decimal, p.hourly_rate,'
            : "p.id, p.purchase_date, 'hour' AS purchase_unit, p.hours_decimal AS quantity_decimal, p.hours_decimal, p.hourly_rate,";
        $fields .= attendance_purchase_ranges_available() ? 'p.purchase_end_date,' : 'NULL AS purchase_end_date,';
        $stmt = db()->prepare('SELECT ' . $fields . '
                p.total_amount, p.purchased_minutes, COALESCE(u.name, \'\') AS registered_by
            FROM attendance_hour_purchases p
            LEFT JOIN users u ON u.id = p.registered_by_user_id
            WHERE p.worker_id = ? AND p.purchase_date BETWEEN ? AND ?
            ORDER BY p.purchase_date DESC, p.id DESC');
        $stmt->execute([$workerId, $dateFrom, $dateTo]);
        return $stmt->fetchAll();
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') {
            return [];
        }
        throw $error;
    }
}

/** Descuentos de horas registrados en el período. */
function attendance_report_hour_discount_days_available(): bool
{
    static $available = null;
    if ($available !== null) return $available;
    try {
        db()->query('SELECT discount_unit, quantity_decimal FROM attendance_hour_discounts LIMIT 1');
        return $available = true;
    } catch (PDOException $error) {
        if (in_array($error->getCode(), ['42S02', '42S22'], true)) return $available = false;
        throw $error;
    }
}

function attendance_report_hour_discounts(int $workerId, string $dateFrom, string $dateTo): array
{
    if ($workerId <= 0 || $dateFrom > $dateTo) return [];
    try {
        $daysAvailable = attendance_report_hour_discount_days_available();
        $fields = $daysAvailable
            ? 'd.id, d.discount_date, d.discount_unit, d.quantity_decimal, d.hours_decimal, d.hourly_rate,'
            : "d.id, d.discount_date, 'hour' AS discount_unit, d.hours_decimal AS quantity_decimal, d.hours_decimal, d.hourly_rate,";
        $stmt = db()->prepare('SELECT ' . $fields . '
                d.total_amount, d.discounted_minutes, COALESCE(u.name, \'\') AS registered_by
            FROM attendance_hour_discounts d LEFT JOIN users u ON u.id = d.registered_by_user_id
            WHERE d.worker_id = ? AND d.discount_date BETWEEN ? AND ?
            ORDER BY d.discount_date DESC, d.id DESC');
        $stmt->execute([$workerId, $dateFrom, $dateTo]);
        return $stmt->fetchAll();
    } catch (PDOException $error) {
        if ($error->getCode() === '42S02') return [];
        throw $error;
    }
}

function attendance_report_minutes_label(int $minutes): string
{
    $minutes = max(0, $minutes);
    $hours = intdiv($minutes, 60);
    $remaining = $minutes % 60;
    return $hours > 0 ? $hours . ' h ' . str_pad((string) $remaining, 2, '0', STR_PAD_LEFT) . ' m' : $remaining . ' min';
}

function attendance_report_state(string $key): array
{
    return match ($key) {
        'attended' => ['code' => 'A', 'label' => 'Asistió', 'class' => 'legend-attended'],
        'late' => ['code' => 'T', 'label' => 'Tarde', 'class' => 'legend-attendance-warning'],
        'early_exit' => ['code' => 'ASA', 'label' => 'Asistió con salida anticipada', 'class' => 'legend-early-exit'],
        'late_early_exit' => ['code' => 'ATSA', 'label' => 'Asistió con tardanza y salida anticipada', 'class' => 'legend-attendance-critical'],
        'absent' => ['code' => 'F', 'label' => 'Falta', 'class' => 'legend-absent'],
        'vacation' => ['code' => 'VAC', 'label' => 'Vacaciones', 'class' => 'legend-vacation'],
        'permission' => ['code' => 'PER', 'label' => 'Permiso', 'class' => 'legend-permission'],
        'rest' => ['code' => 'D', 'label' => 'Descanso', 'class' => 'legend-rest'],
        'rest_justified' => ['code' => 'DJ', 'label' => 'Descanso justificado', 'class' => 'legend-rest-justified'],
        'unscheduled' => ['code' => 'SHC', 'label' => 'Sin horario configurado', 'class' => 'report-state-unscheduled'],
        'holiday' => ['code' => 'FER', 'label' => 'Feriado', 'class' => 'legend-holiday'],
        'worked_holiday' => ['code' => 'A-FER', 'label' => 'Trabajo en feriado', 'class' => 'legend-worked-holiday'],
        'worked_non_working' => ['code' => 'A-NL', 'label' => 'Trabajo en día no laborable', 'class' => 'legend-non-working'],
        'non_working' => ['code' => 'NL', 'label' => 'No laborable', 'class' => 'legend-non-working'],
        'incomplete' => ['code' => 'MI', 'label' => 'Marcación incompleta', 'class' => 'report-state-incomplete'],
        default => ['code' => 'PEN', 'label' => 'Pendiente', 'class' => 'report-state-pending'],
    };
}

function attendance_report_journey_state(?string $key): array
{
    return match ($key) {
        'pending' => ['label' => 'Pendiente', 'class' => 'journey-state-pending'],
        'active' => ['label' => 'En jornada', 'class' => 'journey-state-active'],
        'completed' => ['label' => 'Finalizada', 'class' => 'journey-state-completed'],
        'exit_pending' => ['label' => 'Salida pendiente', 'class' => 'journey-state-exit-pending'],
        'exit_incomplete' => ['label' => 'Salida incompleta', 'class' => 'journey-state-exit-incomplete'],
        default => ['label' => '—', 'class' => 'journey-state-na'],
    };
}

function attendance_report_diff_minutes(string $start, string $end): int
{
    // El reporte muestra HH:mm; calcular con esos mismos minutos evita diferencias
    // de un minuto cuando las marcaciones guardan segundos distintos.
    $startTimestamp = strtotime('2000-01-01 ' . substr($start, 0, 5));
    $endTimestamp = strtotime('2000-01-01 ' . substr($end, 0, 5));
    if ($startTimestamp === false || $endTimestamp === false) return 0;
    if ($endTimestamp < $startTimestamp) $endTimestamp += 86400;
    return max(0, (int) floor(($endTimestamp - $startTimestamp) / 60));
}

function attendance_report_signed_minutes(string $start, string $end): int
{
    $startTimestamp = strtotime('2000-01-01 ' . $start);
    $endTimestamp = strtotime('2000-01-01 ' . $end);
    if ($startTimestamp === false || $endTimestamp === false) return 0;
    return (int) floor(($endTimestamp - $startTimestamp) / 60);
}

function attendance_report_exit_is_early(string $scheduledEntry, string $scheduledExit, string $actualExit): bool
{
    $start = strtotime('2000-01-01 ' . $scheduledEntry);
    $end = strtotime('2000-01-01 ' . $scheduledExit);
    $actual = strtotime('2000-01-01 ' . $actualExit);
    if ($start === false || $end === false || $actual === false) return false;
    if ($end <= $start) {
        $end += 86400;
        if ($actual < $start && $actual - strtotime('2000-01-01 00:00:00') < 43200) $actual += 86400;
    }
    return $actual < $end;
}

function attendance_report_effective_schedule_day(array $assignment, ?array $program, ?array $entry, ?array $exit, array $scheduleDaysBySchedule, int $weekday): ?array
{
    $markedScheduleId = (int) ($entry['schedule_id'] ?? $exit['schedule_id'] ?? 0);
    if ($markedScheduleId > 0) {
        if ($program && (int) ($program['schedule_id'] ?? 0) === $markedScheduleId) {
            return [
                'entry_time' => $program['entry_time'], 'entry_start' => $program['entry_start'],
                'entry_end' => $program['entry_end'], 'exit_time' => $program['exit_time'],
                'exit_start' => $program['exit_time'], 'exit_end' => $program['exit_time'],
                'tolerance_minutes' => $program['tolerance_minutes'],
                'break_start' => null, 'break_end' => null,
            ];
        }
        return $scheduleDaysBySchedule[$markedScheduleId][$weekday] ?? null;
    }
    if ($program) {
        return [
            'entry_time' => $program['entry_time'], 'entry_start' => $program['entry_start'],
            'entry_end' => $program['entry_end'], 'exit_time' => $program['exit_time'],
            'exit_start' => $program['exit_time'], 'exit_end' => $program['exit_time'],
            'tolerance_minutes' => $program['tolerance_minutes'],
            'break_start' => null, 'break_end' => null,
        ];
    }
    return $scheduleDaysBySchedule[(int) $assignment['schedule_id']][$weekday] ?? null;
}

/** @return array{early_eligible: bool, early_minutes: int, exit_minutes: int} */
function attendance_report_overtime_components(string $scheduledEntry, string $scheduledExit, ?string $actualEntry, ?string $actualExit, bool $earlyAuthorized): array
{
    $result = ['early_eligible' => false, 'exit_after_schedule' => false, 'early_minutes' => 0, 'exit_minutes' => 0];
    if ($scheduledEntry === '' || $scheduledExit === '') return $result;

    $day = strtotime('2000-01-01 00:00:00');
    $entryStart = strtotime('2000-01-01 ' . $scheduledEntry);
    $exitStart = strtotime('2000-01-01 ' . $scheduledExit);
    $entryMark = $actualEntry ? strtotime('2000-01-01 ' . $actualEntry) : false;
    $exitMark = $actualExit ? strtotime('2000-01-01 ' . $actualExit) : false;
    if ($day === false || $entryStart === false || $exitStart === false) return $result;

    $overnight = $exitStart <= $entryStart;
    if ($overnight) {
        $exitStart += 86400;
        // En una jornada nocturna, las marcaciones de madrugada pertenecen al día siguiente.
        if ($entryMark !== false && $entryMark < $entryStart && $entryMark - $day < 43200) $entryMark += 86400;
        if ($exitMark !== false && $exitMark < $entryStart && $exitMark - $day < 43200) $exitMark += 86400;
    }
    if ($exitMark !== false && $entryMark !== false && $exitMark < $entryMark) $exitMark += 86400;

    $result['early_eligible'] = $entryMark !== false && $entryMark < $entryStart;
    if ($earlyAuthorized && $result['early_eligible']) {
        // La pantalla muestra HH:mm: 22:11:55 se presenta como 22:11 y hasta 22:15 son 4 min.
        $result['early_minutes'] = (int) ceil(($entryStart - $entryMark) / 60);
    }
    if ($exitMark !== false) {
        $result['exit_after_schedule'] = $exitMark > $exitStart;
        $minutesAfterExit = (int) floor(($exitMark - $exitStart) / 60);
        $result['exit_minutes'] = $exitMark > $exitStart + 15 * 60 ? max(0, $minutesAfterExit) : 0;
    }
    return $result;
}

/** Trabajo registrado en feriado: la jornada completa se duplica solo con entrada y salida. */
function attendance_report_holiday_worked_minutes(int $scheduledMinutes, bool $completed): int
{
    return $completed ? 2 * max(0, $scheduledMinutes) : 0;
}

function attendance_report_early_credit(int $authorizedMinutes, bool $holiday): int
{
    return max(0, $authorizedMinutes) * ($holiday ? 2 : 1);
}

/** Una sola hora de almuerzo por jornada completa, después de cualquier duplicación de feriado. */
function attendance_report_worked_after_lunch(int $workedMinutes, bool $completed): int
{
    return $completed && $workedMinutes > 60 ? $workedMinutes - 60 : max(0, $workedMinutes);
}

function attendance_report_note(int $workerId, string $dateFrom, string $dateTo): ?array
{
    try {
        $stmt = db()->prepare('SELECT observation, responsible_name, updated_at
            FROM attendance_report_notes
            WHERE worker_id = :worker_id AND date_from = :date_from AND date_to = :date_to
            LIMIT 1');
        $stmt->execute(['worker_id' => $workerId, 'date_from' => $dateFrom, 'date_to' => $dateTo]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function attendance_report_build(string $dateFrom, string $dateTo, int $workerId = 0): array
{
    $today = date('Y-m-d');
    $nowTime = date('H:i:s');

    $workersSql = "SELECT w.id, w.full_name, w.document_type, w.document_number, w.company_id,
            w.signature_path, c.name AS company,
            GROUP_CONCAT(DISTINCT p.name ORDER BY p.name SEPARATOR ', ') AS positions
        FROM workers w
        LEFT JOIN companies c ON c.id = w.company_id
        LEFT JOIN worker_positions wp ON wp.worker_id = w.id
        LEFT JOIN positions p ON p.id = wp.position_id
        WHERE 1 = 1" . ($workerId > 0 ? ' AND w.id = :worker_id' : '') . "
        GROUP BY w.id
        ORDER BY w.full_name";
    $stmt = db()->prepare($workersSql);
    $stmt->execute($workerId > 0 ? ['worker_id' => $workerId] : []);
    $workers = $stmt->fetchAll();

    $extraDayData = attendance_extra_day_dates(db(), array_column($workers, 'id'), $dateFrom, $dateTo);
    $extraDaysByWorker = $extraDayData['dates'];

    $restJustifications = [];
    if ($workers && attendance_report_rest_justifications_available()) {
        try {
            $justificationWorkerIds = array_map(static fn(array $worker): int => (int) $worker['id'], $workers);
            $placeholders = implode(',', array_fill(0, count($justificationWorkerIds), '?'));
            $stmt = db()->prepare("SELECT worker_id, rest_date, file_path, original_file_name
                FROM attendance_rest_justifications
                WHERE worker_id IN ({$placeholders}) AND rest_date BETWEEN ? AND ?");
            $stmt->execute([...$justificationWorkerIds, $dateFrom, $dateTo]);
            foreach ($stmt->fetchAll() as $justification) {
                $restJustifications[(int) $justification['worker_id']][(string) $justification['rest_date']] = $justification;
            }
        } catch (PDOException $error) { throw $error; }
    }

    $assignmentByWorker = [];
    $assignmentsByWorker = [];
    $assignmentsById = [];
    if ($workers) {
        $ids = array_map(static fn(array $worker): int => (int) $worker['id'], $workers);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("SELECT aa.*, aa.valid_from AS assignment_start_date,
                CASE WHEN aa.deactivated_at IS NOT NULL
                    THEN LEAST(COALESCE(aa.valid_until, DATE(aa.deactivated_at)), DATE(aa.deactivated_at))
                    ELSE aa.valid_until END AS assignment_end_date,
                s.name AS schedule_name, l.name AS location_name, l.address AS location_address,
                ap.name AS assigned_client_name
            FROM attendance_assignments aa
            JOIN attendance_schedules s ON s.id = aa.schedule_id
            JOIN attendance_locations l ON l.id = aa.location_id
            LEFT JOIN attendance_projects ap ON ap.id = aa.project_id
            WHERE aa.worker_id IN ({$placeholders})
            ORDER BY aa.worker_id, aa.created_at, aa.id");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $assignment) {
            $assignmentId = (int) $assignment['id'];
            $assignmentWorkerId = (int) $assignment['worker_id'];
            $assignmentsById[$assignmentId] = $assignment;
            $assignmentsByWorker[$assignmentWorkerId][] = $assignment;
            if ((int) $assignment['status'] === 1) {
                $assignmentByWorker[$assignmentWorkerId] = $assignment;
            }
        }
    }

    $scheduleNames = [];
    foreach (db()->query('SELECT id, name FROM attendance_schedules')->fetchAll() as $schedule) {
        $scheduleNames[(int) $schedule['id']] = (string) $schedule['name'];
    }
    $scheduleDaysBySchedule = [];
    foreach (db()->query("SELECT schedule_id, day_of_week, entry_time, entry_start, entry_end,
            exit_time, exit_start, exit_end, tolerance_minutes
        FROM attendance_schedule_days WHERE status = 1")->fetchAll() as $scheduleDay) {
        $scheduleDaysBySchedule[(int) $scheduleDay['schedule_id']][(int) $scheduleDay['day_of_week']] = $scheduleDay;
    }

    $segmentTotals = [];
    $segmentPairsByDay = [];
    $segmentAssignments = [];
    $segmentScheduleDays = [];
    if ($workers && (int) db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_work_segments'")->fetchColumn()) {
        $segmentRecords = attendance_segment_records_for_period(db(), array_column($workers, 'id'), $dateFrom, $dateTo);
        $segmentTotals = attendance_segment_daily_totals($segmentRecords, $scheduleDaysBySchedule);
        $segmentPairsByDay = attendance_segment_pairs_by_day($segmentRecords, $segmentTotals);
        attendance_apply_daily_segment_locations($segmentPairsByDay, attendance_daily_segment_locations(db(), array_column($workers, 'id'), $dateFrom, $dateTo));
        attendance_apply_daily_segment_projects($segmentPairsByDay, attendance_daily_segment_projects(db(), array_column($workers, 'id'), $dateFrom, $dateTo));
        foreach ($segmentRecords as $record) {
            if (empty($record['exit_at'])) continue;
            $cursor = (string) $record['entry_at'];
            $lastDate = date('Y-m-d', strtotime((string) $record['exit_at']) - 1);
            for ($date = substr($cursor, 0, 10); $date <= $lastDate; $date = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')) {
                $segmentAssignments[(int) $record['worker_id']][$date] = (int) $record['assignment_id'];
                $segmentScheduleDays[(int) $record['worker_id']][$date] =
                    $scheduleDaysBySchedule[(int) $record['schedule_id']][(int) (new DateTimeImmutable((string) $record['work_date']))->format('N')] ?? null;
            }
        }
    }

    $programsByWorkerDateAssignment = [];
    try {
        $programParams = ['date_from'=>$dateFrom,'date_to'=>$dateTo];
        $programSql = "SELECT * FROM attendance_programs WHERE status='programada' AND program_date BETWEEN :date_from AND :date_to";
        if ($workerId > 0) { $programSql .= ' AND worker_id=:worker_id'; $programParams['worker_id']=$workerId; }
        $stmt = db()->prepare($programSql); $stmt->execute($programParams);
        foreach ($stmt->fetchAll() as $program) {
            $programsByWorkerDateAssignment[(int)$program['worker_id']][(string)$program['program_date']][(int)$program['assignment_id']] = $program;
        }
    } catch (Throwable $error) {
        $programsByWorkerDateAssignment = [];
    }

    $marksByWorkerAndDateAndAssignment = [];
    $latestEntryProjectByWorkerAndDate = [];
    $quickAssignmentIds = [];
    $markParams = ['date_from' => $dateFrom, 'date_to' => $dateTo];
    $markSql = 'SELECT am.id, am.location_id, am.assignment_id, am.worker_id, am.mark_date, am.mark_type, am.mark_time, am.marked_at, am.project_id, am.schedule_id,
        am.schedule_status, am.final_status, am.observations, am.location_status,
        audit.reason AS administrative_reason, actor.name AS administrative_actor,
        l.name AS mark_location, p.name AS mark_project
        FROM attendance_marks am JOIN attendance_locations l ON l.id=am.location_id
        LEFT JOIN attendance_projects p ON p.id=am.project_id
        LEFT JOIN attendance_manual_adjustments audit ON audit.id = (
            SELECT MIN(a.id) FROM attendance_manual_adjustments a WHERE a.attendance_mark_id = am.id
        ) AND am.location_status = \'registro_administrativo\'
        LEFT JOIN users actor ON actor.id = audit.adjusted_by_user_id
        WHERE am.mark_date BETWEEN :date_from AND :date_to';
    if ($workerId > 0) {
        $markSql .= ' AND am.worker_id = :worker_id';
        $markParams['worker_id'] = $workerId;
    }
    $markSql .= ' ORDER BY am.mark_date, am.marked_at, am.id';
    $stmt = db()->prepare($markSql);
    $stmt->execute($markParams);
    foreach ($stmt->fetchAll() as $mark) {
        $reportWorkerId = (int) $mark['worker_id'];
        $reportMarkDate = (string) $mark['mark_date'];
        $reportAssignmentId = (int) $mark['assignment_id'];
        // Una nueva entrada puede tener otro proyecto; la primera entrada sigue
        // siendo la referencia para asistencia, pero no para el proyecto actual.
        if ($mark['mark_type'] === 'entrada' && (int) ($mark['project_id'] ?? 0) > 0 && trim((string) ($mark['mark_project'] ?? '')) !== '') {
            $latestEntryProjectByWorkerAndDate[$reportWorkerId][$reportMarkDate] = (string) $mark['mark_project'];
        }
        if ((int) ($mark['project_id'] ?? 0) > 0) {
            $quickKey = $reportWorkerId . '|' . $reportMarkDate;
            if (!isset($quickAssignmentIds[$quickKey])) {
                $quickAssignmentIds[$quickKey] = $reportAssignmentId;
            }
            $reportAssignmentId = $quickAssignmentIds[$quickKey];
        }
        $reportMarkType = (string) $mark['mark_type'];
        $hasExtremeMark = isset($marksByWorkerAndDateAndAssignment[$reportWorkerId][$reportMarkDate][$reportAssignmentId][$reportMarkType]);
        if ($reportMarkType !== 'entrada' || !$hasExtremeMark) {
            $marksByWorkerAndDateAndAssignment[$reportWorkerId][$reportMarkDate][$reportAssignmentId][$reportMarkType] = $mark;
        }
    }

    if ($quickAssignmentIds) {
        $canonicalQuickIds = array_fill_keys(array_values($quickAssignmentIds), true);
        foreach ($assignmentsByWorker as $assignmentWorkerId => $workerAssignments) {
            $assignmentsByWorker[$assignmentWorkerId] = array_values(array_filter(
                $workerAssignments,
                static function (array $assignment) use ($canonicalQuickIds): bool {
                    $isQuick = trim((string) ($assignment['instructions'] ?? '')) === 'Registro generado desde marcación directa.';
                    return !$isQuick || isset($canonicalQuickIds[(int) $assignment['id']]);
                }
            ));
        }
    }
    $latestManualComments = [];
    try {
        $manualParams = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        $manualSql = 'SELECT ama.worker_id, ama.mark_date, am.assignment_id,
                ama.reason, ama.created_at, u.name AS administrator
            FROM attendance_manual_adjustments ama
            JOIN attendance_marks am ON am.id = ama.attendance_mark_id
            LEFT JOIN users u ON u.id = ama.adjusted_by_user_id
            WHERE ama.mark_date BETWEEN :date_from AND :date_to
              AND ama.id = (
                  SELECT MAX(last_ama.id)
                  FROM attendance_manual_adjustments last_ama
                  JOIN attendance_marks last_am ON last_am.id = last_ama.attendance_mark_id
                  WHERE last_ama.worker_id = ama.worker_id
                    AND last_ama.mark_date = ama.mark_date
                    AND last_am.assignment_id = am.assignment_id
              )';
        if ($workerId > 0) {
            $manualSql .= ' AND ama.worker_id = :worker_id';
            $manualParams['worker_id'] = $workerId;
        }
        $manualStmt = db()->prepare($manualSql);
        $manualStmt->execute($manualParams);
        foreach ($manualStmt->fetchAll() as $manualComment) {
            $latestManualComments[(int) $manualComment['worker_id']][(string) $manualComment['mark_date']][(int) $manualComment['assignment_id']] = $manualComment;
        }
    } catch (Throwable $error) {
        // Mantiene compatible el reporte mientras la tabla de auditoría aún no haya sido migrada.
        if ($quickAssignmentIds) {
        $canonicalQuickIds = array_fill_keys(array_values($quickAssignmentIds), true);
        foreach ($assignmentsByWorker as $assignmentWorkerId => $workerAssignments) {
            $assignmentsByWorker[$assignmentWorkerId] = array_values(array_filter(
                $workerAssignments,
                static function (array $assignment) use ($canonicalQuickIds): bool {
                    $isQuick = trim((string) ($assignment['instructions'] ?? '')) === 'Registro generado desde marcación directa.';
                    return !$isQuick || isset($canonicalQuickIds[(int) $assignment['id']]);
                }
            ));
        }
    }
    $latestManualComments = [];
    }

    $dailyResultOverrides = attendance_daily_result_overrides(db(), array_column($workers, 'id'), $dateFrom, $dateTo);
    $manualDayOverrides = [];
    try {
        $overrideParams = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        $overrideSql = 'SELECT worker_id, mark_date, reason, adjusted_by_user_id, updated_at
            FROM attendance_manual_day_overrides
            WHERE mark_date BETWEEN :date_from AND :date_to';
        if ($workerId > 0) {
            $overrideSql .= ' AND worker_id = :worker_id';
            $overrideParams['worker_id'] = $workerId;
        }
        $overrideStmt = db()->prepare($overrideSql);
        $overrideStmt->execute($overrideParams);
        foreach ($overrideStmt->fetchAll() as $overrideRow) {
            $manualDayOverrides[(int) $overrideRow['worker_id']][(string) $overrideRow['mark_date']] = $overrideRow;
        }
    } catch (Throwable $error) {
        $manualDayOverrides = [];
    }
    $earlyOvertimeAuthorized = [];
    $workedHourDoublings = [];
    $workedHourAdjustments = [];
    if (attendance_report_hour_adjustments_available()) {
        $adjustStmt = db()->prepare('SELECT worker_id, work_date FROM attendance_worked_hour_adjustments WHERE work_date BETWEEN ? AND ?' . ($workerId > 0 ? ' AND worker_id = ?' : ''));
        $adjustStmt->execute($workerId > 0 ? [$dateFrom, $dateTo, $workerId] : [$dateFrom, $dateTo]);
        foreach ($adjustStmt as $adjustment) $workedHourAdjustments[(int) $adjustment['worker_id']][(string) $adjustment['work_date']] = true;
    }
    $laborRegimes = [];
    $laborCycleDates = [];
    try {
        $laborCycleDates = attendance_labor_cycle_range(
            attendance_labor_cycle_history(db(), array_column($workers, 'id'), $dateTo), $dateFrom, $dateTo
        );
        foreach ($laborCycleDates as $cycleWorkerId => $cycleDates) {
            foreach ($cycleDates as $cycleDate => $cycleState) {
                if ($cycleState['daily']) $laborRegimes[$cycleWorkerId][$cycleDate] = $cycleState['daily'];
            }
        }
    } catch (Throwable $error) {
        // Los registros anteriores a la migración conservan el régimen regular.
    }
    if ($workerId > 0) {
        try {
            $authorizationStmt = db()->prepare('SELECT work_date FROM attendance_early_overtime_authorizations WHERE worker_id = :worker_id AND work_date BETWEEN :date_from AND :date_to AND is_authorized = 1');
            $authorizationStmt->execute(['worker_id' => $workerId, 'date_from' => $dateFrom, 'date_to' => $dateTo]);
            foreach ($authorizationStmt->fetchAll() as $authorization) {
                $earlyOvertimeAuthorized[(string) $authorization['work_date']] = true;
            }
        } catch (Throwable $error) {
            // El reporte sigue disponible mientras se instala la migración de autorizaciones.
        }
        if (attendance_report_worked_doublings_available()) {
            $doublingStmt = db()->prepare('SELECT work_date FROM attendance_worked_hour_doublings WHERE worker_id = ? AND work_date BETWEEN ? AND ?');
            $doublingStmt->execute([$workerId, $dateFrom, $dateTo]);
            foreach ($doublingStmt->fetchAll(PDO::FETCH_COLUMN) as $doublingDate) {
                $workedHourDoublings[(string) $doublingDate] = true;
            }
        }
    }
    $calendarEvents = attendance_calendar_events_between($dateFrom, $dateTo);
    $holidayDoubleDisabled = attendance_holiday_double_disabled_between($dateFrom, $dateTo, array_map('intval', array_column($workers, 'id')));
    $segmentEarlyAuthorizations = $workerId > 0 ? [$workerId => $earlyOvertimeAuthorized] : [];
    foreach ($laborRegimes as $regimeWorkerId => $dates) {
        foreach ($dates as $regimeDate => $regime) {
            if (!empty($regime['allow_entry_overtime'])) {
                $segmentEarlyAuthorizations[$regimeWorkerId][$regimeDate] = true;
            }
        }
    }
    $segmentOvertimeDays = attendance_segment_overtime_by_day(
        $segmentRecords ?? [], $scheduleDaysBySchedule, $segmentTotals, $segmentEarlyAuthorizations
    );
    $rows = [];
    $periodStart = new DateTimeImmutable($dateFrom);
    $periodEnd = new DateTimeImmutable($dateTo);
    $weekdayLabels = [1 => 'Lun.', 2 => 'Mar.', 3 => 'Mié.', 4 => 'Jue.', 5 => 'Vie.', 6 => 'Sáb.', 7 => 'Dom.'];

    foreach ($workers as $worker) {
        $id = (int) $worker['id'];
        $workerAssignments = $assignmentsByWorker[$id] ?? [];
        if (!$workerAssignments) continue;
        $assignmentStart = new DateTimeImmutable((string) min(array_column($workerAssignments, 'assignment_start_date')));
        $cursor = $assignmentStart > $periodStart ? $assignmentStart : $periodStart;

        while ($cursor <= $periodEnd) {
            $date = $cursor->format('Y-m-d');
            $laborRegimeRow = $laborRegimes[$id][$date] ?? null;
            $laborCycle = $laborCycleDates[$id][$date]['cycle'] ?? null;
            $laborRegime = $laborCycle ? '21x7' : 'regular';
            $allowRegimeEntryExtra = $laborRegime === '21x7' && !empty($laborRegimeRow['allow_entry_overtime']);
            $allowRegimeExitExtra = $laborRegime === '21x7' && !empty($laborRegimeRow['allow_exit_overtime']);
            $weekday = (int) $cursor->format('N');
            $segmentDay = $segmentTotals[$id][$date] ?? null;
            $configuredSegmentDay = $segmentDay && empty($segmentDay['break_pending']);
            $segmentOvertimeDay = $segmentOvertimeDays[$id][$date] ?? null;

            $markedAssignmentsMap = $marksByWorkerAndDateAndAssignment[$id][$date] ?? [];
            $dateProgramsMap = $programsByWorkerDateAssignment[$id][$date] ?? [];
            $chosenAssignment = null;
            $dailyMarks = [];
            $entryAssignmentId = null;
            $exitAssignmentId = null;
            foreach ($markedAssignmentsMap as $markedAssignmentId => $assignmentMarks) {
                if (!isset($assignmentsById[$markedAssignmentId])) continue;
                if (isset($assignmentMarks['entrada']) &&
                    (!isset($dailyMarks['entrada']) || $assignmentMarks['entrada']['marked_at'] < $dailyMarks['entrada']['marked_at'])) {
                    $dailyMarks['entrada'] = $assignmentMarks['entrada'];
                    $entryAssignmentId = $markedAssignmentId;
                }
                if (isset($assignmentMarks['salida']) &&
                    (!isset($dailyMarks['salida']) || $assignmentMarks['salida']['marked_at'] > $dailyMarks['salida']['marked_at'])) {
                    $dailyMarks['salida'] = $assignmentMarks['salida'];
                    $exitAssignmentId = $markedAssignmentId;
                }
            }
            $markedAssignmentId = $entryAssignmentId ?? $exitAssignmentId;
            if ($markedAssignmentId !== null) {
                $chosenAssignment = $assignmentsById[$markedAssignmentId];
            } elseif ($configuredSegmentDay && isset($segmentAssignments[$id][$date])) {
                $chosenAssignment = $assignmentsById[$segmentAssignments[$id][$date]] ?? null;
            } elseif ($dateProgramsMap) {
                foreach ($dateProgramsMap as $programAssignmentId => $programCandidate) {
                    if (!isset($assignmentsById[$programAssignmentId])) continue;
                    if ($chosenAssignment === null || (int) $programCandidate['id'] > (int) ($dateProgramsMap[(int) $chosenAssignment['id']]['id'] ?? 0)) {
                        $chosenAssignment = $assignmentsById[$programAssignmentId];
                    }
                }
            }

            if ($chosenAssignment === null) {
                foreach ($workerAssignments as $candidate) {
                    if ((int) $candidate['status'] !== 1 || (string) $candidate['assignment_start_date'] > $date) continue;
                    $candidateEnd = (string) ($candidate['assignment_end_date'] ?? '');
                    if ($candidateEnd === '' || $date <= $candidateEnd) {
                        if ($chosenAssignment === null
                            || (string) $candidate['assignment_start_date'] > (string) $chosenAssignment['assignment_start_date']
                            || ((string) $candidate['assignment_start_date'] === (string) $chosenAssignment['assignment_start_date']
                                && (int) $candidate['id'] > (int) $chosenAssignment['id'])) {
                            $chosenAssignment = $candidate;
                        }
                    }
                }
            }

            if ($chosenAssignment === null) {
                $cursor = $cursor->modify('+1 day');
                continue;
            }

            foreach ([$chosenAssignment] as $assignment) {
                $aid = (int) $assignment['id'];
                $marks = $dailyMarks;
                $entry = $marks['entrada'] ?? null;
                $exit = $marks['salida'] ?? null;
                $calendarEvent = attendance_calendar_resolve_event($calendarEvents, $date, $id, (int) $worker['company_id']);
                $manualOverride = $calendarEvent ? null : ($manualDayOverrides[$id][$date] ?? null);
                // El día especial prevalece; las marcaciones permanecen intactas en la base.
                $calendarOverrideType = (string) ($calendarEvent['event_type'] ?? '');
                $calendarSuppressesMarks = attendance_calendar_overrides_marks($calendarOverrideType, $calendarEvent)
                    && !($laborCycle && $calendarOverrideType === 'rest');
                if ($manualOverride || $calendarSuppressesMarks) { $entry = null; $exit = null; }
                $activeSegmentDay = $configuredSegmentDay && !$manualOverride && !$calendarSuppressesMarks;
                $program = $dateProgramsMap[$aid] ?? null;
                $effectiveScheduleId = (int) ($entry['schedule_id'] ?? $exit['schedule_id'] ?? $program['schedule_id'] ?? $assignment['schedule_id']);
                $scheduleDay = attendance_report_effective_schedule_day($assignment, $program, $entry, $exit, $scheduleDaysBySchedule, $weekday);
                $exitScheduleDay = $exit
                    ? attendance_report_effective_schedule_day($assignment, $program, null, $exit, $scheduleDaysBySchedule, $weekday)
                    : $scheduleDay;
                if (!$entry && !$exit && $activeSegmentDay) {
                    $scheduleDay = $segmentScheduleDays[$id][$date] ?? $scheduleDay;
                }
                $eventType = (string) ($calendarEvent['event_type'] ?? '');
                $editableNonWorking = $eventType === 'non_working' && isset($calendarEvent['non_working_double_enabled']);
                $holidayDoubleEnabled = $editableNonWorking
                    ? (bool) $calendarEvent['non_working_double_enabled']
                    : ($eventType === 'holiday' && !isset($holidayDoubleDisabled[$id][$date]));
                $holidayCalendarOnlyMarks = attendance_calendar_holiday_display($eventType, $entry, $exit, 'final_status');
                $isNonWorking = attendance_calendar_is_non_working_event($eventType);
                $hasSchedule = $scheduleDay !== null;
                $isLate = $entry && (($entry['schedule_status'] ?? '') === 'tardanza' || ($entry['final_status'] ?? '') === 'tardanza');
                $isEarlyExit = $exit && (($exit['schedule_status'] ?? '') === 'salida_anticipada' || ($exit['final_status'] ?? '') === 'salida_anticipada');
                if ($scheduleDay) {
                    $scheduledEntry = (string) ($scheduleDay['entry_time'] ?? $scheduleDay['entry_start'] ?? '');
                    $scheduledExit = (string) ($scheduleDay['exit_time'] ?? $scheduleDay['exit_start'] ?? '');
                    if ($entry && $scheduledEntry !== '') {
                        $delay = attendance_report_signed_minutes($scheduledEntry, (string) $entry['mark_time']);
                        $isLate = $delay > max(0, (int) ($scheduleDay['tolerance_minutes'] ?? 0));
                        if (($entry['location_status'] ?? '') === 'registro_administrativo' && ($entry['final_status'] ?? '') === 'puntual') $isLate = false;
                    }
                    if ($exit && $exitScheduleDay) {
                        $exitScheduledEntry = (string) ($exitScheduleDay['entry_time'] ?? $exitScheduleDay['entry_start'] ?? '');
                        $exitScheduledExit = (string) ($exitScheduleDay['exit_time'] ?? $exitScheduleDay['exit_start'] ?? '');
                        if ($exitScheduledEntry !== '' && $exitScheduledExit !== '') {
                            $isEarlyExit = attendance_report_exit_is_early(
                                $exitScheduledEntry, $exitScheduledExit, (string) $exit['mark_time']
                            );
                        }
                    }
                }
                if ($laborCycle) { $isLate = false; $isEarlyExit = false; }

            if ($manualOverride) {
                $stateKey = 'absent';
            } elseif ($editableNonWorking) {
                $stateKey = attendance_calendar_worked_on_date($entry, $exit, $activeSegmentDay && $segmentDay['gross_minutes'] > 0)
                    ? 'worked_non_working' : 'non_working';
            } elseif ($holidayCalendarOnlyMarks) {
                $stateKey = 'holiday';
            } elseif ($entry || $exit || $activeSegmentDay && $segmentDay['gross_minutes'] > 0) {
                $stateKey = !$entry && !$exit && $activeSegmentDay ? 'attended' : (!$entry ? 'incomplete'
                    : ($isLate && $isEarlyExit ? 'late_early_exit'
                    : ($isLate ? 'late' : ($isEarlyExit ? 'early_exit' : 'attended'))));
            } elseif ($isNonWorking) {
                $stateKey = match ($eventType) {
                    'holiday' => 'holiday', 'vacation' => 'vacation', 'permission' => 'permission',
                    'rest' => 'rest', default => 'non_working',
                };
            } elseif ($laborCycle && ($laborCycle['rest'] || $laborCycle['transition']) && !$manualOverride) {
                $stateKey = 'rest';
            } elseif (!$hasSchedule) {
                $stateKey = 'unscheduled';
            } elseif ($date < $today) {
                $stateKey = 'absent';
            } else {
                $stateKey = 'pending';
            }

            $journeyKey = null;
            if ($exit || $activeSegmentDay && $segmentDay['gross_minutes'] > 0) {
                $journeyKey = 'completed';
            } elseif ($entry && $date < $today) {
                $journeyKey = 'exit_incomplete';
            } elseif ($entry && $date === $today) {
                $scheduledExit = (string) ($scheduleDay['exit_time'] ?? $scheduleDay['exit_start'] ?? $scheduleDay['exit_end'] ?? '');
                $journeyKey = $scheduledExit !== '' && $nowTime > $scheduledExit ? 'exit_pending' : 'active';
            } elseif ($hasSchedule && !$isNonWorking && !$laborCycle && $date >= $today) {
                $journeyKey = 'pending';
            }

            $workedMinutes = 0;
            $scheduledMinutes = 0;
            $lateMinutes = 0;
            $entryDelayMinutes = 0;
            $entryToleranceMinutes = 0;
            $toleranceObservation = '';
            $overtimeMinutes = 0;
            $holidayOvertimeMinutes = 0;
            $earlyOvertimeMinutes = 0;
            $exitOvertimeMinutes = 0;
            $accumulationOvertimeMinutes = 0;
            $earlyOvertimeEligible = false;
            $exitAfterSchedule = false;
            $scheduleLabel = '-';
            if ($scheduleDay) {
                $officialEntry = (string) ($scheduleDay['entry_time'] ?? $scheduleDay['entry_start'] ?? '');
                $officialExit = (string) ($scheduleDay['exit_time'] ?? $scheduleDay['exit_start'] ?? '');
                if ($officialEntry !== '' && $officialExit !== '') {
                    $scheduleLabel = attendance_report_time($officialEntry) . ' - ' . attendance_report_time($officialExit);
                }
                if ($officialEntry !== '' && $officialExit !== '') {
                    $scheduledMinutes = attendance_report_diff_minutes($officialEntry, $officialExit);
                }
                if ($entry && $officialEntry !== '') {
                    $entryDelayMinutes = max(0, attendance_report_signed_minutes($officialEntry, (string) $entry['mark_time']));
                    $entryToleranceMinutes = max(0,(int)($scheduleDay['tolerance_minutes'] ?? 0));
                    $lateMinutes = $entryDelayMinutes > $entryToleranceMinutes ? $entryDelayMinutes : 0;
                    if (($entry['location_status'] ?? '') === 'registro_administrativo' && ($entry['final_status'] ?? '') === 'puntual') {
                        $lateMinutes = 0;
                    }
                    if ($entryDelayMinutes > 0 && $entryDelayMinutes <= $entryToleranceMinutes && $lateMinutes === 0) {
                        $toleranceObservation = 'Puntual: llegó dentro de los '.$entryToleranceMinutes.' min de tolerancia (utilizó '.$entryDelayMinutes.' min)';
                    }
                }
            }
            if ($entry && $exit) {
                $workedMinutes = attendance_report_diff_minutes((string) $entry['mark_time'], (string) $exit['mark_time']);
            }
            // Tiempo bruto de los tramos cerrados que corresponden a esta fecha,
            // antes del almuerzo y de cualquier ajuste o multiplicador.
            $elapsedMinutes = $activeSegmentDay
                ? (int) $segmentDay['gross_minutes']
                : (($entry && $exit) ? $workedMinutes : null);
            if ($scheduleDay && ($entry || $exit)) {
                $components = attendance_report_overtime_components(
                    (string) ($scheduleDay['entry_time'] ?? $scheduleDay['entry_start'] ?? ''),
                    (string) ($scheduleDay['exit_time'] ?? $scheduleDay['exit_start'] ?? ''),
                    $entry ? (string) $entry['mark_time'] : null,
                    $exit ? (string) $exit['mark_time'] : null,
                    isset($earlyOvertimeAuthorized[$date]) || $allowRegimeEntryExtra
                );
                $earlyOvertimeEligible = $components['early_eligible'];
                $exitAfterSchedule = $components['exit_after_schedule'];
                $earlyOvertimeMinutes = $components['early_minutes'];
                $exitOvertimeMinutes = $components['exit_minutes'];
                $overtimeMinutes = $earlyOvertimeMinutes + $exitOvertimeMinutes;
            }
            if ($activeSegmentDay && $segmentOvertimeDay) {
                // En los regímenes especiales se conservan sus multiplicadores;
                // solo se limita cada componente al tiempo efectivamente trabajado.
                $earlyOvertimeEligible = (bool) $segmentOvertimeDay['early_eligible'];
                $exitAfterSchedule = (bool) $segmentOvertimeDay['exit_after_schedule'];
                $earlyOvertimeMinutes = (int) $segmentOvertimeDay['eligible_early_minutes'];
                $exitOvertimeMinutes = (int) $segmentOvertimeDay['eligible_exit_minutes'];
                $overtimeMinutes = $earlyOvertimeMinutes + $exitOvertimeMinutes;
            }
            if (($eventType === 'holiday' || $editableNonWorking) && $entry && $scheduleDay) {
                $holidayMinutes = attendance_holiday_apply_multiplier(
                    $workedMinutes, $earlyOvertimeMinutes, $exitOvertimeMinutes, $holidayDoubleEnabled
                );
                $workedMinutes = $holidayMinutes['worked_minutes'];
                $earlyOvertimeMinutes = $holidayMinutes['early_overtime_minutes'];
                $exitOvertimeMinutes = $holidayMinutes['exit_overtime_minutes'];
                $overtimeMinutes = $holidayOvertimeMinutes + $earlyOvertimeMinutes + $exitOvertimeMinutes;
            }
            if ($laborRegime === '21x7') {
                $lateMinutes = 0;
                $holidayOvertimeMinutes = 0;
                if (!$allowRegimeEntryExtra) $earlyOvertimeMinutes = 0;
                if (!$allowRegimeExitExtra) $exitOvertimeMinutes = 0;
                $overtimeMinutes = $earlyOvertimeMinutes + $exitOvertimeMinutes;
            }
            // Un feriado sin marcaciones no representa horas trabajadas.
            $holidayScheduleCredit = false;
            $completedForLunch = (bool) ($entry && $exit);
            $lunchDeductionMinutes = $completedForLunch && $workedMinutes > 60 ? 60 : 0;
            $workedMinutes = attendance_report_worked_after_lunch($workedMinutes, $completedForLunch);
            if ($activeSegmentDay) {
                $workedMinutes = (int) $segmentDay['net_minutes'];
                $lunchDeductionMinutes = (int) $segmentDay['break_minutes'];
            }
            if ($holidayCalendarOnlyMarks) $lateMinutes = 0;
            $baseWorkedMinutes = $workedMinutes;
            $hourAdjustmentSelected = !empty($workedHourAdjustments[$id][$date]);
            $hourAdjustmentApplied = $hourAdjustmentSelected && $workedMinutes > 0 && (($entry && $exit) || $activeSegmentDay);
            $workedDoubleSelected = isset($workedHourDoublings[$date]);
            $extraDayNumber = (int) ($extraDaysByWorker[$id][$date] ?? 0);
            $extraDay = $extraDayNumber > 0 && ($entry || $exit || $activeSegmentDay) && $date < $today
                && $eventType === '' && !$manualOverride;
            $extraDayMinutes = 0;
            if ($extraDay) {
                // DE acredita el tiempo neto real completo, sin sumar otra vez entrada o salida.
                $extraDayMinutes = $workedMinutes;
                $holidayOvertimeMinutes = 0;
                $earlyOvertimeMinutes = 0;
                $exitOvertimeMinutes = 0;
                $overtimeMinutes = $extraDayMinutes;
            }
            if ($activeSegmentDay && $segmentOvertimeDay && !$extraDay && $laborRegime === 'regular'
                && $eventType === '' && !$manualOverride) {
                $earlyOvertimeMinutes = (int) $segmentOvertimeDay['early_minutes'];
                $exitOvertimeMinutes = (int) $segmentOvertimeDay['exit_minutes'];
                $accumulationOvertimeMinutes = (int) $segmentOvertimeDay['accumulation_minutes'];
                $overtimeMinutes = (int) $segmentOvertimeDay['total_minutes'];
            }
            // La selección histórica por trabajador y fecha ahora duplica solo las horas extras.
            $baseOvertimeMinutes = $overtimeMinutes;
            $overtimeDoubleApplied = ($entry && $exit || $activeSegmentDay)
                && $baseOvertimeMinutes > 0 && $workedDoubleSelected;
            if ($overtimeDoubleApplied) {
                $holidayOvertimeMinutes *= 2;
                $earlyOvertimeMinutes *= 2;
                $exitOvertimeMinutes *= 2;
                $accumulationOvertimeMinutes *= 2;
                $extraDayMinutes *= 2;
                $overtimeMinutes = $baseOvertimeMinutes * 2;
            }
            // Ajuste administrativo de horas trabajadas; no modifica las marcaciones ni la base de horas extras.
            if ($hourAdjustmentApplied) $workedMinutes += 60;

            $latestManualComment = $latestManualComments[$id][$date][$aid] ?? null;
            if ($manualOverride) {
                $reason = trim((string) ($manualOverride['reason'] ?? ''));
                $observation = $reason !== '' ? $reason : '-';
            } elseif ($latestManualComment) {
                $reason = trim((string) ($latestManualComment['reason'] ?? ''));
                $observation = $reason !== '' ? $reason : '-';
            } else {
                $observations = array_values(array_filter([
                    trim((string) ($entry['observations'] ?? '')),
                    trim((string) ($exit['observations'] ?? '')),
                    $toleranceObservation,
                    $lateMinutes > 0 ? $lateMinutes . ' min de tardanza' : '',
                    $journeyKey === 'exit_incomplete' ? 'Salida no registrada' : '',
                ]));
                $observation = $observations ? implode(' · ', array_unique($observations)) : '-';
            }
            $manualResult = $dailyResultOverrides[$id][$date] ?? null;
            if (!$manualOverride && $eventType === '' && !$laborCycle && ($entry || $exit || $activeSegmentDay) && in_array($manualResult, ['puntual','tardanza'], true)) {
                $stateKey = $manualResult === 'puntual' ? 'attended' : 'late';
                if ($manualResult === 'puntual') $lateMinutes = 0;
            }
            $displayStateKey = $stateKey;
            if ($eventType === 'holiday') {
                $displayStateKey = attendance_calendar_worked_on_date($entry, $exit, $activeSegmentDay && $segmentDay['gross_minutes'] > 0)
                    ? 'worked_holiday' : 'holiday';
            }
            $state = attendance_report_state($displayStateKey);
            $journey = attendance_report_journey_state($journeyKey);
            $entryLocation = $manualOverride ? '-' : (string) ($entry['mark_location'] ?? '-');
            $exitLocation = $manualOverride ? '-' : (string) ($exit['mark_location'] ?? '-');
            $journeyLocations = $entryLocation === $exitLocation ? $entryLocation : $entryLocation . ' → ' . $exitLocation;
            $rows[] = [
                'worker_id' => $id, 'date' => $date, 'weekday' => $weekdayLabels[$weekday],
                'assignment_id' => (int) $assignment['id'],
                'worker' => (string) $worker['full_name'], 'document' => (string) $worker['document_number'],
                'company' => (string) ($worker['company'] ?? ''),
                'entry' => attendance_report_time($entry['mark_time'] ?? null),
                'exit' => attendance_report_time($exit['mark_time'] ?? null),
                'entry_at' => (string) ($entry['marked_at'] ?? ''),
                'exit_at' => (string) ($exit['marked_at'] ?? ''),
                'exit_next_day' => $exit && substr((string) ($exit['marked_at'] ?? ''), 0, 10) > $date,
                'entry_administrative' => ($entry['location_status'] ?? '') === 'registro_administrativo',
                'exit_administrative' => ($exit['location_status'] ?? '') === 'registro_administrativo',
                'entry_administrative_actor' => (string) ($entry['administrative_actor'] ?? ''),
                'exit_administrative_actor' => (string) ($exit['administrative_actor'] ?? ''),
                'entry_administrative_reason' => (string) ($entry['administrative_reason'] ?? ''),
                'exit_administrative_reason' => (string) ($exit['administrative_reason'] ?? ''),
                'schedule' => $scheduleLabel,
                'explicit_program' => !empty($dateProgramsMap),
                'schedule_id' => $effectiveScheduleId,
                'scheduled_entry' => $hasSchedule ? attendance_report_time($scheduleDay['entry_time'] ?? $scheduleDay['entry_start'] ?? null) : '-',
                'tolerance_minutes' => $hasSchedule ? max(0,(int)($scheduleDay['tolerance_minutes'] ?? 0)) : null,
                'location' => $journeyLocations,
                'entry_location' => $entryLocation, 'exit_location' => $exitLocation,
                'entry_mark_id' => (int) ($entry['id'] ?? 0), 'exit_mark_id' => (int) ($exit['id'] ?? 0),
                'entry_location_id' => (int) ($entry['location_id'] ?? 0), 'exit_location_id' => (int) ($exit['location_id'] ?? 0),
                'state_key' => $extraDay && !$entry && !$exit ? 'extra_day' : $stateKey,
                'manual_absence' => (bool) $manualOverride,
                'state_code' => $extraDay ? 'DE' . $extraDayNumber : ($laborCycle && !$manualOverride && (($entry || $exit) || (($eventType === '' || $eventType === 'rest') && ($laborCycle['rest'] || $laborCycle['transition']))) ? $laborCycle['code'] : $state['code']),
                'state_label' => $extraDay ? 'Día Extra ' . $extraDayNumber : ($laborCycle && !$manualOverride && (($entry || $exit) || (($eventType === '' || $eventType === 'rest') && ($laborCycle['rest'] || $laborCycle['transition'])))
                    ? ('Régimen 21×7 · ' . $laborCycle['code'] . ($entry || $exit ? ' · con marcación' : '')) : $state['label']),
                'state_class' => $extraDay ? 'report-state-extra-day' : ($laborCycle && $laborCycle['rest'] && ($eventType === '' || $eventType === 'rest') ? 'report-state-rest' : $state['class']),
                'journey_key' => $journeyKey, 'journey_label' => $journey['label'], 'journey_class' => $journey['class'],
                'worked_minutes' => $workedMinutes, 'base_worked_minutes' => $baseWorkedMinutes,
                'elapsed_minutes' => $elapsedMinutes,
                'hour_adjustment_selected' => $hourAdjustmentSelected, 'hour_adjustment_applied' => $hourAdjustmentApplied,
                'segment_worked' => (bool) ($activeSegmentDay && $segmentDay['gross_minutes'] > 0),
                'mark_pairs' => !$manualOverride && !$calendarSuppressesMarks
                    ? ($segmentPairsByDay[$id][$date] ?? []) : [],
                'break_configuration_pending' => (bool) ($segmentDay && !empty($segmentDay['break_pending'])),
                'overtime_double_selected' => $workedDoubleSelected,
                'overtime_double_applied' => (bool) $overtimeDoubleApplied,
                'base_overtime_minutes' => $baseOvertimeMinutes, 'scheduled_minutes' => $scheduledMinutes,
                'accumulation_overtime_minutes' => $accumulationOvertimeMinutes,
                'extra_day' => (bool) $extraDay, 'extra_day_minutes' => $extraDayMinutes,
                'holiday_schedule_credit' => $holidayScheduleCredit,
                'lunch_deduction_minutes' => $lunchDeductionMinutes,
                'late_minutes' => $lateMinutes, 'overtime_minutes' => $overtimeMinutes,
                'labor_regime' => $laborRegime,
                'labor_cycle_code' => $laborCycle['code'] ?? null,
                'regime_entry_overtime_allowed' => $allowRegimeEntryExtra,
                'regime_exit_overtime_allowed' => $allowRegimeExitExtra,
                'holiday_overtime_minutes' => $holidayOvertimeMinutes,
                'early_overtime_eligible' => $earlyOvertimeEligible,
                'exit_after_schedule' => $exitAfterSchedule,
                'early_overtime_authorized' => isset($earlyOvertimeAuthorized[$date]),
                'early_overtime_minutes' => $earlyOvertimeMinutes,
                'exit_overtime_minutes' => $exitOvertimeMinutes,
                'project' => $manualOverride ? '-' : (trim((string) (($entry || $exit)
                    ? ($latestEntryProjectByWorkerAndDate[$id][$date] ?? $entry['mark_project'] ?? $exit['mark_project'] ?? '')
                    : ($assignment['assigned_client_name'] ?? $assignment['activity'] ?? ''))) ?: '-'),
                'observation' => $observation,
                'is_workday' => $hasSchedule && !$isNonWorking,
                'calendar_event_id' => (int) ($calendarEvent['id'] ?? 0),
                'calendar_event_type' => $eventType,
                'holiday_double_enabled' => $holidayDoubleEnabled,
                'holiday_double_applied' => $holidayDoubleEnabled && (bool) $scheduleDay
                    && ((bool) $entry || $holidayScheduleCredit),
                'calendar_event_name' => (string) ($calendarEvent['name'] ?? ''),
            ];
            }
            $cursor = $cursor->modify('+1 day');
        }
    }

    $reportedDays = [];
    foreach ($rows as $row) $reportedDays[(int) $row['worker_id']][(string) $row['date']] = true;
    // Una marcación de Día Extra puede existir sin horario ni asignación activa.
    foreach ($workers as $worker) {
        $id = (int) $worker['id'];
        foreach ($extraDaysByWorker[$id] ?? [] as $date => $extraDayNumber) {
            if ($date >= $today || isset($reportedDays[$id][$date]) || isset($manualDayOverrides[$id][$date])
                || !isset($marksByWorkerAndDateAndAssignment[$id][$date])) continue;
            if (attendance_calendar_resolve_event($calendarEvents, $date, $id, (int) $worker['company_id'])) continue;
            $extraCycle = $laborCycleDates[$id][$date]['cycle'] ?? null;
            $weekday = (int) (new DateTimeImmutable($date))->format('N');
            // Sin una jornada calculada no hay horas trabajadas que acreditar como extras.
            $extraMinutes = 0;
            $rows[] = [
                'worker_id' => $id, 'date' => $date, 'weekday' => $weekdayLabels[$weekday],
                'assignment_id' => 0, 'worker' => (string) $worker['full_name'],
                'document' => (string) $worker['document_number'], 'company' => (string) ($worker['company'] ?? ''),
                'entry' => '-', 'exit' => '-', 'exit_next_day' => false,
                'entry_administrative' => false, 'exit_administrative' => false,
                'entry_administrative_actor' => '', 'exit_administrative_actor' => '',
                'entry_administrative_reason' => '', 'exit_administrative_reason' => '',
                'schedule' => '-', 'schedule_id' => 0, 'scheduled_entry' => '-', 'tolerance_minutes' => null,
                'location' => '-', 'entry_location' => '-', 'exit_location' => '-',
                'state_key' => 'extra_day', 'state_code' => 'DE' . $extraDayNumber, 'state_label' => 'Día Extra ' . $extraDayNumber,
                'state_class' => 'report-state-extra-day', 'journey_key' => null, 'journey_label' => '-', 'journey_class' => '',
                'worked_minutes' => 0, 'base_worked_minutes' => 0, 'overtime_double_selected' => false,
                'overtime_double_applied' => false, 'base_overtime_minutes' => 0, 'scheduled_minutes' => 0, 'holiday_schedule_credit' => false,
                'lunch_deduction_minutes' => 0, 'late_minutes' => 0, 'overtime_minutes' => $extraMinutes,
                'extra_day' => true, 'extra_day_minutes' => $extraMinutes, 'labor_regime' => $extraCycle ? '21x7' : 'regular',
                'labor_cycle_code' => $extraCycle['code'] ?? null, 'holiday_overtime_minutes' => 0,
                'early_overtime_eligible' => false, 'early_overtime_authorized' => false,
                'early_overtime_minutes' => 0, 'exit_overtime_minutes' => 0,
                'project' => '-', 'observation' => 'Día Extra registrado administrativamente',
                'is_workday' => true, 'calendar_event_id' => 0, 'calendar_event_type' => '',
                'holiday_double_enabled' => false, 'holiday_double_applied' => false,
                'calendar_event_name' => '',
            ];
            $reportedDays[$id][$date] = true;
        }
    }
    foreach ($workers as $worker) {
        $id = (int) $worker['id'];
        foreach ($manualDayOverrides[$id] ?? [] as $date => $override) {
            if (isset($reportedDays[$id][$date])) continue;
            $weekday = (int) (new DateTimeImmutable($date))->format('N');
            $calendarEvent = attendance_calendar_resolve_event($calendarEvents, $date, $id, (int) $worker['company_id']);
            $eventType = (string) ($calendarEvent['event_type'] ?? '');
            $stateKey = match ($eventType) {
                'holiday' => 'holiday', 'vacation' => 'vacation', 'permission' => 'permission',
                'rest' => 'rest', 'non_working' => 'non_working', default => 'absent',
            };
            $state = attendance_report_state($stateKey);
            $rows[] = [
                'worker_id'=>$id, 'date'=>$date, 'weekday'=>$weekdayLabels[$weekday],
                'assignment_id'=>0, 'worker'=>(string) $worker['full_name'],
                'document'=>(string) $worker['document_number'], 'company'=>(string) ($worker['company'] ?? ''),
                'entry'=>'-', 'exit'=>'-', 'entry_administrative'=>false, 'exit_administrative'=>false,
                'exit_next_day'=>false,
                'entry_administrative_actor'=>'', 'exit_administrative_actor'=>'',
                'entry_administrative_reason'=>'', 'exit_administrative_reason'=>'',
                'schedule'=>'-', 'schedule_id'=>0, 'scheduled_entry'=>'-', 'tolerance_minutes'=>null, 'location'=>'-',
                'entry_location'=>'-', 'exit_location'=>'-',
                'state_key'=>$stateKey, 'state_code'=>$state['code'],
                'state_label'=>$state['label'], 'state_class'=>$state['class'],
                'journey_key'=>null, 'journey_label'=>'-', 'journey_class'=>'',
                'worked_minutes'=>0, 'scheduled_minutes'=>0, 'late_minutes'=>0, 'overtime_minutes'=>0,
                'holiday_overtime_minutes'=>0,
                'early_overtime_eligible'=>false, 'early_overtime_authorized'=>isset($earlyOvertimeAuthorized[$date]),
                'early_overtime_minutes'=>0, 'exit_overtime_minutes'=>0,
                'project'=>'-', 'observation'=>$calendarEvent ? (string) ($calendarEvent['name'] ?? '-') : (string) ($override['reason'] ?? '-'), 'is_workday'=>$calendarEvent === null,
                'calendar_event_id'=>(int) ($calendarEvent['id'] ?? 0),
                'calendar_event_type'=>$eventType,
                'calendar_event_name'=>(string) ($calendarEvent['name'] ?? ''),
            ];
        }
    }

    // Un día individual de calendario también debe figurar si no hubo asignación en esa fecha.
    $reportedDatesByWorker = [];
    foreach ($rows as $row) $reportedDatesByWorker[(int) $row['worker_id']][(string) $row['date']] = true;
    foreach ($workers as $worker) {
        $id = (int) $worker['id'];
        foreach ($calendarEvents as $date => $events) {
            if (isset($reportedDatesByWorker[$id][$date])) continue;
            $event = attendance_calendar_resolve_event($calendarEvents, $date, $id, (int) $worker['company_id']);
            if (!$event || (string) $event['scope_type'] !== 'worker'
                || !attendance_calendar_overrides_marks((string) $event['event_type'])) continue;
            $stateKey = match ((string) $event['event_type']) {
                'vacation' => 'vacation', 'rest' => 'rest', default => 'non_working',
            };
            $state = attendance_report_state($stateKey);
            $weekday = (int) (new DateTimeImmutable($date))->format('N');
            $rows[] = [
                'worker_id' => $id, 'date' => $date, 'weekday' => $weekdayLabels[$weekday],
                'assignment_id' => 0, 'worker' => (string) $worker['full_name'],
                'document' => (string) $worker['document_number'], 'company' => (string) ($worker['company'] ?? ''),
                'entry' => '-', 'exit' => '-', 'exit_next_day' => false,
                'entry_administrative' => false, 'exit_administrative' => false,
                'entry_administrative_actor' => '', 'exit_administrative_actor' => '',
                'entry_administrative_reason' => '', 'exit_administrative_reason' => '',
                'schedule' => '-', 'schedule_id' => 0, 'scheduled_entry' => '-',
                'tolerance_minutes' => null, 'location' => '-', 'entry_location' => '-', 'exit_location' => '-',
                'state_key' => $stateKey, 'state_code' => $state['code'],
                'state_label' => $state['label'], 'state_class' => $state['class'],
                'journey_key' => null, 'journey_label' => '-', 'journey_class' => '',
                'worked_minutes' => 0, 'scheduled_minutes' => 0, 'holiday_schedule_credit' => false,
                'lunch_deduction_minutes' => 0, 'late_minutes' => 0, 'overtime_minutes' => 0,
                'holiday_overtime_minutes' => 0, 'early_overtime_eligible' => false,
                'early_overtime_authorized' => false, 'early_overtime_minutes' => 0,
                'exit_overtime_minutes' => 0, 'project' => '-', 'observation' => (string) $event['name'],
                'is_workday' => false, 'calendar_event_id' => (int) $event['id'],
                'calendar_event_type' => (string) $event['event_type'],
                'holiday_double_enabled' => false, 'holiday_double_applied' => false,
                'calendar_event_name' => (string) $event['name'],
            ];
        }
    }

    // La autorización se concede por trabajador y fecha: una entrada anticipada no debe duplicarse
    // cuando el reporte contiene varias asignaciones para la misma jornada.
    $bestEarlyRowByDay = [];
    foreach ($rows as $index => &$row) {
        $minutes = (int) ($row['early_overtime_minutes'] ?? 0);
        if ($minutes <= 0) continue;
        $key = (int) $row['worker_id'] . '|' . (string) $row['date'];
        if (isset($bestEarlyRowByDay[$key])) {
            $previousIndex = $bestEarlyRowByDay[$key];
            if ($minutes <= (int) $rows[$previousIndex]['early_overtime_minutes']) {
                $row['early_overtime_minutes'] = 0;
                $row['overtime_minutes'] = (int) $row['holiday_overtime_minutes']
                    + (int) $row['exit_overtime_minutes']
                    + (int) ($row['accumulation_overtime_minutes'] ?? 0)
                    + (int) ($row['extra_day_minutes'] ?? 0);
                continue;
            }
            $rows[$previousIndex]['early_overtime_minutes'] = 0;
            $rows[$previousIndex]['overtime_minutes'] = (int) $rows[$previousIndex]['holiday_overtime_minutes']
                + (int) $rows[$previousIndex]['exit_overtime_minutes']
                + (int) ($rows[$previousIndex]['accumulation_overtime_minutes'] ?? 0)
                + (int) ($rows[$previousIndex]['extra_day_minutes'] ?? 0);
        }
        $bestEarlyRowByDay[$key] = $index;
    }
    unset($row);

    usort($rows, static function (array $a, array $b): int {
        $dateOrder = strcmp((string) $b['date'], (string) $a['date']);
        if ($dateOrder !== 0) return $dateOrder;

        $timeA = ($a['entry'] ?? '-') !== '-' ? (string) $a['entry'] : (($a['exit'] ?? '-') !== '-' ? (string) $a['exit'] : '00:00');
        $timeB = ($b['entry'] ?? '-') !== '-' ? (string) $b['entry'] : (($b['exit'] ?? '-') !== '-' ? (string) $b['exit'] : '00:00');
        return strcmp($timeB, $timeA) ?: strcasecmp((string) $a['worker'], (string) $b['worker']);
    });
    $selectedWorker = $workerId > 0 ? ($workers[0] ?? null) : null;
    foreach ($rows as &$row) {
        $justification = $restJustifications[(int) $row['worker_id']][(string) $row['date']] ?? null;
        $row['rest_justified'] = (string) ($row['state_key'] ?? '') === 'rest' && $justification !== null;
        $row['rest_justification_file_path'] = $row['rest_justified'] ? (string) $justification['file_path'] : '';
        $row['rest_justification_file_name'] = $row['rest_justified'] ? (string) $justification['original_file_name'] : '';
        if ($row['rest_justified']) {
            $state = attendance_report_state('rest_justified');
            $row['state_code'] = $state['code'];
            $row['state_label'] = $state['label'];
            $row['state_class'] = $state['class'];
        }
    }
    unset($row);

    if ($workerId > 0) {
        $standaloneLocations = attendance_daily_segment_locations(db(), [$workerId], $dateFrom, $dateTo);
        foreach ($rows as &$row) {
            if ((int) $row['worker_id'] !== $workerId || !empty($row['mark_pairs'])) continue;
            foreach (['entrada'=>'entry', 'salida'=>'exit'] as $type=>$prefix) {
                $override = $standaloneLocations[$workerId][(string) $row['date']][(int) ($row[$prefix.'_mark_id'] ?? 0)][$type] ?? null;
                if ($override) { $row[$prefix.'_location'] = (string) $override['name']; $row[$prefix.'_location_id'] = (int) $override['location_id']; }
            }
        }
        unset($row);
        try {
            $projectOverrideStmt = db()->prepare('SELECT o.work_date, o.project_id, p.name FROM attendance_daily_project_overrides o JOIN attendance_projects p ON p.id = o.project_id WHERE o.worker_id = ? AND o.work_date BETWEEN ? AND ?');
            $projectOverrideStmt->execute([$workerId, $dateFrom, $dateTo]);
            $dailyProjects = [];
            foreach ($projectOverrideStmt as $projectOverride) $dailyProjects[(string) $projectOverride['work_date']] = $projectOverride;
            foreach ($rows as &$row) {
                $override = $dailyProjects[(string) $row['date']] ?? null;
                if ((int) $row['worker_id'] === $workerId && $override && ($row['state_key'] ?? '') !== 'absent') {
                    $row['project'] = (string) $override['name'];
                    $row['daily_project_id'] = (int) $override['project_id'];
                }
            }
            unset($row);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
        }
    }
    if ($workerId > 0 && attendance_purchase_ranges_available()) {
        $purchasedDays = [];
        $purchaseStmt = db()->prepare("SELECT purchase_date,purchase_end_date FROM attendance_hour_purchases WHERE worker_id=? AND purchase_unit='day' AND purchase_end_date IS NOT NULL AND purchase_date<=? AND purchase_end_date>=?");
        $purchaseStmt->execute([$workerId, $dateTo, $dateFrom]);
        foreach ($purchaseStmt as $purchase) {
            $start = max($dateFrom, (string) $purchase['purchase_date']);
            $end = min($dateTo, (string) $purchase['purchase_end_date']);
            for ($day = new DateTimeImmutable($start); $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) $purchasedDays[$day->format('Y-m-d')] = true;
        }
        foreach ($rows as &$row) {
            if ((int) $row['worker_id'] !== $workerId || !isset($purchasedDays[(string) $row['date']])) continue;
            $row['purchased_day'] = true;
            $row['state_code'] = 'DC';
            $row['state_label'] = 'Día comprado';
            $row['state_class'] = 'report-state-purchased-day';
        }
        unset($row);
    }
    $individualRows = $workerId > 0 ? array_values(array_filter($rows, static fn(array $row): bool => $row['worker_id'] === $workerId)) : [];
    $classificationRows = $individualRows;
    if ($selectedWorker && !empty($assignmentsByWorker[$workerId])) {
        $firstAssignmentDate = min(array_column($assignmentsByWorker[$workerId], 'assignment_start_date'));
        $reportedDates = array_fill_keys(array_column($individualRows, 'date'), true);
        foreach (array_keys($calendarEvents) as $date) {
            if ($date < $firstAssignmentDate || isset($reportedDates[$date])) continue;
            $calendarEvent = attendance_calendar_resolve_event(
                $calendarEvents, $date, $workerId, (int) $selectedWorker['company_id']
            );
            if (!$calendarEvent) continue;
            $classificationRows[] = [
                'worker_id' => $workerId, 'date' => $date, 'entry' => '-', 'exit' => '-',
                'state_key' => (string) $calendarEvent['event_type'], 'journey_key' => null,
                'calendar_event_id' => (int) $calendarEvent['id'],
                'calendar_event_type' => (string) $calendarEvent['event_type'],
                'calendar_event_name' => (string) $calendarEvent['name'],
            ];
        }
    }
    $dailyReconciliation = attendance_report_reconcile_days($classificationRows);
    $monthlyDaySummary = attendance_report_summarize_monthly_days($dailyReconciliation['days']);
    $selectedAssignment = $workerId > 0 ? ($assignmentByWorker[$workerId] ?? null) : null;
    if ($workerId > 0 && $individualRows) {
        $periodAssignmentIds = array_values(array_unique(array_column($individualRows, 'assignment_id')));
        $periodScheduleIds = array_values(array_unique(array_filter(array_map('intval', array_column($individualRows, 'schedule_id')))));
        if (count($periodAssignmentIds) === 1) {
            $selectedAssignment = $assignmentsById[(int) $periodAssignmentIds[0]] ?? $selectedAssignment;
        } elseif (count($periodAssignmentIds) > 1) {
            $selectedAssignment = [
                'schedule_name' => 'Varios horarios (ver detalle)',
                'location_name' => 'Varios lugares (ver detalle)',
            ];
        }
        if ($selectedAssignment !== null) {
            $selectedAssignment['schedule_name'] = count($periodScheduleIds) === 1
                ? ($scheduleNames[$periodScheduleIds[0]] ?? 'Horario no disponible')
                : (count($periodScheduleIds) > 1 ? 'Varios horarios (ver detalle)' : ($selectedAssignment['schedule_name'] ?? 'Sin horario asignado'));
        }
    }
    $summary = ['workdays' => 0, 'attendances' => 0, 'late' => 0, 'absent' => 0, 'leaves' => 0, 'vacations' => 0, 'worked_minutes' => 0, 'late_minutes' => 0, 'holiday_overtime_minutes' => 0, 'early_overtime_minutes' => 0, 'exit_overtime_minutes' => 0, 'accumulation_overtime_minutes' => 0, 'extra_day_minutes' => 0, 'overtime_minutes' => 0, 'completed' => 0];
    foreach ($individualRows as $row) {
        if ($row['is_workday']) $summary['workdays']++;
        if (in_array($row['state_key'], ['attended', 'late', 'early_exit', 'late_early_exit', 'incomplete', 'extra_day'], true)) $summary['attendances']++;
        if (in_array($row['state_key'], ['late', 'late_early_exit'], true)) $summary['late']++;
        if ($row['state_key'] === 'absent') $summary['absent']++;
        if (in_array($row['state_key'], ['vacation', 'permission'], true)) $summary['leaves']++;
        if ($row['state_key'] === 'vacation') $summary['vacations']++;
        if ($row['journey_key'] === 'completed') $summary['completed']++;
        $summary['worked_minutes'] += $row['worked_minutes'];
        $summary['late_minutes'] += $row['late_minutes'];
        $summary['holiday_overtime_minutes'] += $row['holiday_overtime_minutes'];
        $summary['early_overtime_minutes'] += $row['early_overtime_minutes'];
        $summary['exit_overtime_minutes'] += $row['exit_overtime_minutes'];
        $summary['accumulation_overtime_minutes'] += $row['accumulation_overtime_minutes'] ?? 0;
        $summary['extra_day_minutes'] += $row['extra_day_minutes'] ?? 0;
        $summary['overtime_minutes'] += $row['overtime_minutes'];
    }
    $summary['punctuality'] = $summary['attendances'] > 0 ? round((($summary['attendances'] - $summary['late']) / $summary['attendances']) * 100, 1) : 0;
    $summary['compliance'] = $summary['attendances'] > 0 ? round(($summary['completed'] / $summary['attendances']) * 100, 1) : 0;

    $trips = [];
    if ($workerId > 0) {
        try {
            $stmt = db()->prepare("SELECT at.*, COALESCE(
                (SELECT origin_completion_location.name
                 FROM attendance_work_completions origin_completion
                 JOIN attendance_locations origin_completion_location ON origin_completion_location.id=origin_completion.location_id
                 WHERE origin_completion.worker_id=at.worker_id
                   AND origin_completion.work_date=at.trip_date
                   AND origin_completion.completed_at<=at.started_at
                   AND origin_completion.completed_at>=COALESCE(
                        (SELECT MAX(previous_trip.ended_at)
                         FROM attendance_trips previous_trip
                         WHERE previous_trip.worker_id=at.worker_id
                           AND previous_trip.trip_date=at.trip_date
                           AND previous_trip.status='finalizado'
                           AND previous_trip.ended_at<=at.started_at),
                        '1000-01-01 00:00:00')
                 ORDER BY origin_completion.completed_at DESC,origin_completion.id DESC LIMIT 1),
                (SELECT origin_trip_location.name
                 FROM attendance_trips origin_trip
                 JOIN attendance_locations origin_trip_location ON origin_trip_location.id=origin_trip.last_location_id
                 WHERE origin_trip.worker_id=at.worker_id
                   AND origin_trip.trip_date=at.trip_date
                   AND origin_trip.status='finalizado'
                   AND origin_trip.ended_at<=at.started_at
                 ORDER BY origin_trip.ended_at DESC,origin_trip.id DESC LIMIT 1),
                l.name
            ) AS location_name,
                (SELECT awc.activity FROM attendance_work_completions awc
                 WHERE awc.worker_id=at.worker_id
                   AND awc.work_date=at.trip_date
                   AND awc.location_id=COALESCE(at.last_location_id,at.first_destination_location_id)
                   AND (at.ended_at IS NULL OR awc.completed_at>=at.ended_at)
                 ORDER BY awc.completed_at,awc.id LIMIT 1) AS project_name,
                COALESCE(ap.entry_time,sd.entry_time,sd.entry_start) AS schedule_entry_time,
                COALESCE(ap.exit_time,sd.exit_time,sd.exit_start) AS schedule_exit_time
                FROM attendance_trips at
                JOIN attendance_assignments aa ON aa.id=at.assignment_id
                JOIN attendance_locations l ON l.id=aa.location_id
                LEFT JOIN attendance_programs ap ON ap.id=at.program_id
                LEFT JOIN attendance_schedule_days sd ON sd.schedule_id=COALESCE(ap.schedule_id,aa.schedule_id)
                    AND sd.day_of_week=WEEKDAY(at.trip_date)+1 AND sd.status=1
                WHERE at.worker_id=:worker_id AND at.trip_date BETWEEN :date_from AND :date_to ORDER BY at.started_at");
            $stmt->execute(['worker_id'=>$workerId,'date_from'=>$dateFrom,'date_to'=>$dateTo]);
            $trips = $stmt->fetchAll();
            foreach ($trips as &$trip) {
                $trip['schedule_label'] = $trip['schedule_entry_time'] && $trip['schedule_exit_time']
                    ? substr((string)$trip['schedule_entry_time'],0,5).' - '.substr((string)$trip['schedule_exit_time'],0,5)
                    : '-';
                $tripEnd = $trip['ended_at'] ? strtotime((string)$trip['ended_at']) : time();
                $tripStart = strtotime((string)$trip['started_at']);
                $trip['duration_label'] = attendance_report_minutes_label(max(0,(int)floor(($tripEnd-$tripStart)/60)));
            }
            unset($trip);
        } catch (Throwable $error) { $trips=[]; }

        try {
            $quickMarksStmt = db()->prepare("SELECT am.id, am.mark_date, am.marked_at, am.mark_type, am.location_id,
                    l.name AS location_name, p.name AS project_name,
                    COALESCE(sd.entry_time,sd.entry_start) AS schedule_entry_time,
                    COALESCE(sd.exit_time,sd.exit_start) AS schedule_exit_time
                FROM attendance_marks am
                JOIN attendance_locations l ON l.id=am.location_id
                LEFT JOIN attendance_projects p ON p.id=am.project_id
                LEFT JOIN attendance_schedule_days sd ON sd.schedule_id=am.schedule_id
                    AND sd.day_of_week=WEEKDAY(am.mark_date)+1 AND sd.status=1
                WHERE am.worker_id=:worker_id
                  AND am.mark_date BETWEEN :date_from AND :date_to
                  AND am.project_id IS NOT NULL
                ORDER BY am.mark_date,am.marked_at,am.id");
            $quickMarksStmt->execute(['worker_id'=>$workerId,'date_from'=>$dateFrom,'date_to'=>$dateTo]);
            $previousQuickEntry = [];
            foreach ($quickMarksStmt->fetchAll() as $quickMark) {
                $quickDate = (string) $quickMark['mark_date'];
                if ($quickMark['mark_type'] === 'salida') {
                    unset($previousQuickEntry[$quickDate]);
                    continue;
                }
                if ($quickMark['mark_type'] !== 'entrada') continue;
                if (isset($previousQuickEntry[$quickDate])) {
                    $previous = $previousQuickEntry[$quickDate];
                    $startTimestamp = strtotime((string) $previous['marked_at']);
                    $endTimestamp = strtotime((string) $quickMark['marked_at']);
                    $trips[] = [
                        'route_mark_id' => (int) $quickMark['id'],
                        'location_id' => (int) $quickMark['location_id'],
                        'trip_date' => $quickDate,
                        'started_at' => (string) $previous['marked_at'],
                        'ended_at' => (string) $quickMark['marked_at'],
                        'duration_label' => attendance_report_minutes_label(max(0,(int)floor(($endTimestamp-$startTimestamp)/60))),
                        'location_name' => (string) $previous['location_name'],
                        'first_destination' => (string) $quickMark['location_name'],
                        'project_name' => (string) ($quickMark['project_name'] ?? ''),
                        'schedule_label' => $quickMark['schedule_entry_time'] && $quickMark['schedule_exit_time']
                            ? substr((string)$quickMark['schedule_entry_time'],0,5).' - '.substr((string)$quickMark['schedule_exit_time'],0,5)
                            : '-',
                        'status' => 'registrado',
                        'completion_type' => null,
                        'exception_reason' => null,
                    ];
                }
                $previousQuickEntry[$quickDate] = $quickMark;
            }
            usort($trips, static fn(array $a,array $b):int => strcmp((string)$b['started_at'],(string)$a['started_at']));
        } catch (Throwable $error) {
            // Los desplazamientos históricos permanecen disponibles si aún no se migró project_id.
        }
    }

    return [
        'workers' => $workers, 'rows' => $rows, 'individual_rows' => $individualRows,
        'pending_break_dates' => $workerId > 0 ? array_values(array_filter(
            array_keys($segmentTotals[$workerId] ?? []),
            static fn(string $date): bool => $date >= $dateFrom && $date <= $dateTo
                && !empty($segmentTotals[$workerId][$date]['break_pending'])
        )) : [],
        'daily_classification' => $dailyReconciliation['days'],
        'monthly_day_summary' => $monthlyDaySummary,
        'duplicate_days' => $dailyReconciliation['duplicate_days'],
        'worker' => $selectedWorker, 'assignment' => $selectedAssignment, 'summary' => $summary,
        'note' => $workerId > 0 ? attendance_report_note($workerId, $dateFrom, $dateTo) : null,
        'trips' => $trips,
    ];
}

/**
 * Calcula el saldo histórico en una sola lectura hasta el mes solicitado.
 * El inicio es la primera asignación del trabajador; el saldo anterior es cero.
 *
 * @return array{months: array<string, array<string, int>>, current: array<string, int>, current_labels: array<string, string>}
 */
function attendance_report_build_hours_ledger(int $workerId, string $throughMonth, ?array $currentDays = null): array
{
    if ($workerId <= 0 || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $throughMonth)) {
        throw new InvalidArgumentException('Trabajador o mes inválido para el libro de horas.');
    }

    $stmt = db()->prepare('SELECT MIN(valid_from) FROM attendance_assignments WHERE worker_id = :worker_id');
    $stmt->execute(['worker_id' => $workerId]);
    $firstDate = $stmt->fetchColumn();
    $firstMonth = $firstDate ? substr((string) $firstDate, 0, 7) : $throughMonth;
    if ($firstMonth > $throughMonth) $firstMonth = $throughMonth;

    if ($currentDays === null) {
        $historical = attendance_report_build($firstMonth . '-01',
            (new DateTimeImmutable($throughMonth . '-01'))->format('Y-m-t'), $workerId);
        $days = $historical['daily_classification'];
    } else {
        $days = $currentDays;
        if ($firstMonth < $throughMonth) {
            $previousEnd = (new DateTimeImmutable($throughMonth . '-01'))->modify('-1 day')->format('Y-m-d');
            $historical = attendance_report_build($firstMonth . '-01', $previousEnd, $workerId);
            $days = array_merge($historical['daily_classification'], $days);
        }
    }
    $openingOverrides = [];
    $openingAdjustment = null;
    $adjustmentSchemaAvailable = true;
    if ($firstMonth <= '2026-10' && $throughMonth >= '2026-10') {
        try {
            $adjustmentStmt = db()->prepare("SELECT a.opening_minutes, a.reason, a.adjusted_at, u.name AS adjusted_by
                FROM attendance_hemp_opening_adjustments a
                LEFT JOIN users u ON u.id = a.adjusted_by_user_id
                WHERE a.worker_id = :worker_id AND a.report_month = '2026-10' LIMIT 1");
            $adjustmentStmt->execute(['worker_id' => $workerId]);
            $openingAdjustment = $adjustmentStmt->fetch() ?: null;
            if ($openingAdjustment) $openingOverrides['2026-10'] = (int) $openingAdjustment['opening_minutes'];
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
            $adjustmentSchemaAvailable = false;
        }
    }
    $purchasedMinutesByMonth = [];
    $purchaseSchemaAvailable = true;
    try {
        $purchasesStmt = db()->prepare('SELECT DATE_FORMAT(purchase_date, \'%Y-%m\') AS month_key, SUM(purchased_minutes) AS minutes
            FROM attendance_hour_purchases WHERE worker_id = ? AND purchase_date BETWEEN ? AND ? AND purchase_date <= CURDATE() GROUP BY month_key');
        $purchasesStmt->execute([$workerId, $firstMonth . '-01', (new DateTimeImmutable($throughMonth . '-01'))->format('Y-m-t')]);
        foreach ($purchasesStmt as $purchase) $purchasedMinutesByMonth[(string) $purchase['month_key']] = (int) $purchase['minutes'];
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
        $purchaseSchemaAvailable = false;
    }
    $discountedMinutesByMonth = [];
    $discountSchemaAvailable = true;
    try {
        $discountStmt = db()->prepare('SELECT DATE_FORMAT(discount_date, \'%Y-%m\') AS month_key, SUM(discounted_minutes) AS minutes
            FROM attendance_hour_discounts WHERE worker_id = ? AND discount_date BETWEEN ? AND ? AND discount_date <= CURDATE() GROUP BY month_key');
        $discountStmt->execute([$workerId, $firstMonth . '-01', (new DateTimeImmutable($throughMonth . '-01'))->format('Y-m-t')]);
        foreach ($discountStmt as $discount) $discountedMinutesByMonth[(string) $discount['month_key']] = (int) $discount['minutes'];
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
        $discountSchemaAvailable = false;
    }
    $months = attendance_report_hours_ledger($days, $firstMonth, $throughMonth, 0, null, $openingOverrides, $purchasedMinutesByMonth, $discountedMinutesByMonth);
    $current = $months[$throughMonth];
    $labels = [];
    foreach (['opening_minutes', 'worked_minutes', 'holiday_overtime_minutes', 'early_overtime_minutes', 'extra_day_minutes',
        'exit_overtime_minutes', 'accumulation_overtime_minutes', 'overtime_minutes', 'redeemed_minutes',
        'purchased_minutes', 'discounted_minutes', 'closing_minutes'] as $field) {
        $labels[$field] = attendance_report_hours_label($current[$field]);
    }
    return ['months' => $months, 'current' => $current, 'current_labels' => $labels,
        'opening_adjustment' => $openingAdjustment, 'adjustment_schema_available' => $adjustmentSchemaAvailable,
        'purchase_schema_available' => $purchaseSchemaAvailable, 'discount_schema_available' => $discountSchemaAvailable];
}
