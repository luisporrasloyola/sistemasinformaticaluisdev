<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_calendar.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_labor_regime_correction.php';

require_role('Administrador');
verify_csrf($_POST['csrf_token'] ?? null);

$workerId = (int) ($_POST['worker_id'] ?? 0);
$fromReport = ($_POST['source'] ?? '') === 'report';
$date = trim((string) ($_POST['mark_date'] ?? ''));
$type = trim((string) ($_POST['calendar_event_type'] ?? ''));
$restKind = trim((string) ($_POST['rest_kind'] ?? ''));
$reason = trim((string) ($_POST['reason'] ?? ''));
$requestedLaborRegime = trim((string) ($_POST['labor_regime'] ?? ''));
$laborReason = trim((string) ($_POST['labor_reason'] ?? ''));
$holidayDoubleEnabled = (string) ($_POST['holiday_double_enabled'] ?? '1');
$parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

if ($workerId <= 0 || !$parsedDate || $parsedDate->format('Y-m-d') !== $date
    || !in_array($type, ['vacation', 'rest', 'holiday', 'non_working'], true)
    || ($type === 'rest' && !in_array($restKind, ['hours', 'regime'], true))
    || (in_array($type, ['holiday', 'non_working'], true) && !in_array($holidayDoubleEnabled, ['0', '1'], true))
    || $reason === '' || mb_strlen($reason) > 500) {
    json_response(['ok' => false, 'message' => 'Revise el trabajador, la fecha, el tipo y la observación.'], 422);
}
if ($date >= date('Y-m-d')) {
    json_response(['ok' => false, 'message' => 'El calendario de asistencia solo puede corregirse en fechas anteriores.'], 409);
}
if ($fromReport) {
    require_module_access('control_personal.reporte_asistencias');
    require_once __DIR__ . '/../../includes/attendance_report_data.php';
}

$name = match ($type) {
    'vacation' => 'Vacaciones',
    'holiday' => 'Feriado',
    'non_working' => 'No laborable',
    default => $restKind === 'hours' ? 'A cuenta de horas' : 'Régimen laboral',
};

$pdo = db();
try {
    $pdo->beginTransaction();
    if ($fromReport) {
        attendance_report_assert_range_editable($workerId, $date, $date, $pdo, true);
        $row = attendance_report_build($date, $date, $workerId)['individual_rows'][0] ?? null;
        if (!$row || !empty($row['calendar_event_type']) || !empty($row['purchased_day']) || !empty($row['extra_day'])
            || ($row['labor_regime'] ?? 'regular') !== 'regular'
            || !in_array($row['state_key'], ['attended', 'late', 'early_exit', 'late_early_exit', 'absent', 'incomplete'], true)) {
            throw new DomainException('Esta jornada no admite cambios de calendario desde el reporte. Revísela en el dashboard.');
        }
    }
    attendance_report_reopen_for_correction($pdo, $workerId, $date, $date, $reason, (int) (current_user()['id'] ?? 0) ?: null);

    $worker = $pdo->prepare('SELECT id, company_id FROM workers WHERE id = :id LIMIT 1');
    $worker->execute(['id' => $workerId]);
    $workerRow = $worker->fetch();
    if (!$workerRow) throw new DomainException('El trabajador no existe.');

    // El calendario laboral identifica al trabajador, no a su asignación vigente.
    // Las marcaciones históricas se conservan para auditoría al cambiar el día.

    $current = attendance_calendar_resolve_event(
        attendance_calendar_events_between($date, $date), $date, $workerId, (int) $workerRow['company_id']
    );
    $absence = $pdo->prepare('SELECT id FROM attendance_manual_day_overrides WHERE worker_id = :worker AND mark_date = :date LIMIT 1');
    $absence->execute(['worker' => $workerId, 'date' => $date]);
    $hasAdministrativeAbsence = (bool) $absence->fetchColumn();
    if ($current && (string) $current['event_type'] === $type
        && ($type !== 'rest' || (string) $current['name'] === $name)
        && ($type !== 'non_working' || isset($current['non_working_double_enabled']))
        && !$hasAdministrativeAbsence) {
        if ($type === 'non_working') attendance_calendar_save_non_working_double($pdo, (int) $current['id'], $holidayDoubleEnabled === '1');
        if ($type === 'holiday') {
            $saveDouble = $pdo->prepare('INSERT INTO attendance_holiday_double_overrides
                (worker_id, work_date, double_enabled, changed_by_user_id)
                VALUES (:worker, :date, :enabled, :actor)
                ON DUPLICATE KEY UPDATE double_enabled = VALUES(double_enabled),
                    changed_by_user_id = VALUES(changed_by_user_id), updated_at = CURRENT_TIMESTAMP');
            $saveDouble->execute(['worker' => $workerId, 'date' => $date,
                'enabled' => (int) $holidayDoubleEnabled, 'actor' => (int) (current_user()['id'] ?? 0) ?: null]);
        }
        if ($requestedLaborRegime !== '') attendance_labor_regime_correct($pdo, $workerId, $date, $requestedLaborRegime, $laborReason, (int) (current_user()['id'] ?? 0) ?: null);
        $pdo->commit();
        json_response(['ok' => true, 'message' => 'El calendario laboral ya tiene esa clasificación para este día.']);
    }

    // Una corrección individual prevalece sobre los eventos generales sin alterarlos.
    // Las versiones individuales anteriores de un solo día se conservan inactivas.
    $disable = $pdo->prepare("UPDATE attendance_calendar_days SET status = 0
        WHERE scope_type = 'worker' AND worker_id = :worker AND calendar_date = :date
          AND (end_date IS NULL OR end_date = :end_date) AND status = 1");
    $disable->execute(['worker' => $workerId, 'date' => $date, 'end_date' => $date]);

    $insert = $pdo->prepare('INSERT INTO attendance_calendar_days
        (calendar_date, end_date, event_type, name, scope_type, company_id, worker_id, status, created_by_user_id)
        VALUES (:date, :end_date, :type, :name, \'worker\', NULL, :worker, 1, :actor)');
    $insert->execute([
        'date' => $date, 'end_date' => $date, 'type' => $type, 'name' => $name,
        'worker' => $workerId, 'actor' => (int) (current_user()['id'] ?? 0) ?: null,
    ]);

    if ($type === 'non_working') attendance_calendar_save_non_working_double($pdo, (int) $pdo->lastInsertId(), $holidayDoubleEnabled === '1');

    // Una falta administrativa previa no debe ocultar el nuevo día de calendario.
    $clearAbsence = $pdo->prepare('DELETE FROM attendance_manual_day_overrides WHERE worker_id = :worker AND mark_date = :date');
    $clearAbsence->execute(['worker' => $workerId, 'date' => $date]);

    $audit = $pdo->prepare('INSERT INTO attendance_calendar_corrections
        (worker_id, calendar_date, previous_event_type, previous_name, event_type, event_name, reason, adjusted_by_user_id)
        VALUES (:worker, :date, :previous_type, :previous_name, :type, :name, :reason, :actor)');
    $audit->execute([
        'worker' => $workerId, 'date' => $date,
        'previous_type' => $current['event_type'] ?? null,
        'previous_name' => $current['name'] ?? null,
        'type' => $type, 'name' => $name, 'reason' => $reason,
        'actor' => (int) (current_user()['id'] ?? 0) ?: null,
    ]);
    if ($type === 'holiday') {
        $saveDouble = $pdo->prepare('INSERT INTO attendance_holiday_double_overrides
            (worker_id, work_date, double_enabled, changed_by_user_id)
            VALUES (:worker, :date, :enabled, :actor)
            ON DUPLICATE KEY UPDATE double_enabled = VALUES(double_enabled),
                changed_by_user_id = VALUES(changed_by_user_id), updated_at = CURRENT_TIMESTAMP');
        $saveDouble->execute(['worker' => $workerId, 'date' => $date,
            'enabled' => (int) $holidayDoubleEnabled, 'actor' => (int) (current_user()['id'] ?? 0) ?: null]);
    }
    if ($requestedLaborRegime !== '') attendance_labor_regime_correct($pdo, $workerId, $date, $requestedLaborRegime, $laborReason, (int) (current_user()['id'] ?? 0) ?: null);
    $pdo->commit();
    json_response(['ok' => true, 'message' => 'El día se actualizó en el calendario laboral y en el reporte de asistencias. Las marcaciones anteriores se conservaron.']);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($error instanceof DomainException) {
        json_response(['ok' => false, 'message' => $error->getMessage()], 409);
    }
    error_log('Error al corregir calendario desde asistencia: ' . $error->getMessage());
    json_response(['ok' => false, 'message' => 'No se pudo guardar el día de calendario laboral.'], 500);
}
