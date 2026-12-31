<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/attendance_report_data.php';
require_once __DIR__ . '/../../includes/attendance_report_closure.php';
require_once __DIR__ . '/../../includes/attendance_edit_indicators.php';
require_module_access('control_personal.reporte_asistencias');

$month = trim((string) ($_GET['mes'] ?? substr((string) ($_GET['desde'] ?? date('Y-m')), 0, 7)));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$dateFrom = $month . '-01';
$dateTo = (new DateTimeImmutable($dateFrom))->format('Y-m-t');
$personalView = is_personal_role();
$workerId = $personalView ? (int) (current_user_worker_id() ?? 0) : (int) ($_GET['trabajador_id'] ?? 0);
$companyId = $personalView ? 0 : max(0, (int) ($_GET['empresa_id'] ?? 0));

$companies = $personalView ? [] : db()->query('SELECT id, name FROM companies ORDER BY name')->fetchAll();
$companyIds = array_map('intval', array_column($companies, 'id'));
if ($companyId > 0 && !in_array($companyId, $companyIds, true)) $companyId = 0;
$catalogWhere = $personalView ? ' WHERE id = :worker_id' : '';
$catalogStmt = db()->prepare('SELECT id, company_id, full_name, document_number FROM workers' . $catalogWhere . ' ORDER BY full_name');
$catalogStmt->execute($personalView ? ['worker_id' => $workerId] : []);
$catalog = $catalogStmt->fetchAll();
if (!$personalView && $companyId > 0 && $workerId > 0) {
    $selectedWorker = array_values(array_filter($catalog, static fn(array $item): bool => (int) $item['id'] === $workerId))[0] ?? null;
    if (!$selectedWorker || (int) $selectedWorker['company_id'] !== $companyId) $workerId = 0;
}
$report = $workerId > 0 ? attendance_report_build($dateFrom, $dateTo, $workerId) : null;
$worker = $report['worker'] ?? null;
$closure = null;
$closureError = false;
if ($worker) {
    try {
        $closure = attendance_report_closure_status($workerId, $month);
        $closureError = (bool) ($closure['schema_missing'] ?? false);
    } catch (Throwable $error) {
        $closureError = true;
    }
}
$reportLocked = (bool) ($closure['fully_closed'] ?? false);
$lastRevision = null;
$reopenRequest = null;
$reopenSchemaAvailable = true;
if ($worker) {
    try {
        $revisionStmt = db()->prepare('SELECT r.created_at, r.correction_date, r.correction_reason, u.name AS corrected_by
            FROM attendance_report_revisions r LEFT JOIN users u ON u.id = r.corrected_by_user_id
            WHERE r.worker_id = ? AND r.report_month = ? ORDER BY r.id DESC LIMIT 1');
        $revisionStmt->execute([$workerId, $month]);
        $lastRevision = $revisionStmt->fetch() ?: null;
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
    try {
        $requestStmt = db()->prepare('SELECT r.status, r.reason, r.requested_at, r.approved_at,
                admin.name AS requested_by, staff.name AS approved_by
            FROM attendance_report_reopen_requests r
            LEFT JOIN users admin ON admin.id = r.requested_by_user_id
            LEFT JOIN users staff ON staff.id = r.approved_by_user_id
            WHERE r.worker_id = ? AND r.report_month = ? ORDER BY r.id DESC LIMIT 1');
        $requestStmt->execute([$workerId, $month]);
        $reopenRequest = $requestStmt->fetch() ?: null;
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
        $reopenSchemaAvailable = false;
    }
}
$canEditReport = !$personalView && !$reportLocked;
$canJustifyRest = $worker && is_admin() && !$reportLocked && !$closureError && attendance_report_rest_justifications_available();
$canDoubleWorked = $worker && is_admin() && !$reportLocked && !$closureError && attendance_report_worked_doublings_available();
$canAdjustWorked = $worker && is_admin() && !$reportLocked && !$closureError && attendance_report_hour_adjustments_available();
$canEditDailyProject = $worker && is_admin() && !$reportLocked && !$closureError;
$dailyProjectOptions = $canEditDailyProject ? db()->query('SELECT id, name FROM attendance_projects WHERE status = 1 ORDER BY name')->fetchAll() : [];
$dailyLocationOptions = $canEditDailyProject ? db()->query('SELECT id, name FROM attendance_locations WHERE status = 1 ORDER BY name')->fetchAll() : [];
$assignment = $report['assignment'] ?? null;
$summary = $report['summary'] ?? [];
$monthlyDays = $report['monthly_day_summary'][$month] ?? [];
$hoursBook = $worker ? attendance_report_build_hours_ledger($workerId, $month, $report['daily_classification']) : null;
$monthlyHours = $hoursBook['current'] ?? [];
$hourPurchases = $worker && ($hoursBook['purchase_schema_available'] ?? false)
    ? attendance_report_hour_purchases($workerId, $dateFrom, $dateTo)
    : [];
$scheduledPurchases = array_values(array_filter($hourPurchases, static fn(array $purchase): bool => (string) $purchase['purchase_date'] > date('Y-m-d')));
$hourDiscounts = $worker && ($hoursBook['discount_schema_available'] ?? false)
    ? attendance_report_hour_discounts($workerId, $dateFrom, $dateTo)
    : [];
$scheduledDiscounts = array_values(array_filter($hourDiscounts, static fn(array $discount): bool => (string) $discount['discount_date'] > date('Y-m-d')));
$discountDaysAvailable = $worker && attendance_report_hour_discount_days_available();
$canBuyHours = $worker && is_admin() && !$reportLocked && !$closureError && $dateFrom <= date('Y-m-d') && ($hoursBook['purchase_schema_available'] ?? false);
$canDiscountHours = $worker && is_admin() && !$reportLocked && !$closureError && $dateFrom <= date('Y-m-d') && ($hoursBook['discount_schema_available'] ?? false);
if ($canBuyHours || $canDiscountHours) {
    $laterClosedStmt = db()->prepare('SELECT 1 FROM attendance_report_month_closures WHERE worker_id = ? AND report_month > ? AND admin_closed_at IS NOT NULL AND staff_closed_at IS NOT NULL LIMIT 1');
    $laterClosedStmt->execute([$workerId, $month]);
    $laterClosed = (bool) $laterClosedStmt->fetchColumn();
    $canBuyHours = $canBuyHours && !$laterClosed;
    $canDiscountHours = $canDiscountHours && !$laterClosed;
}
$hempAdjustment = $month === '2026-10' ? ($hoursBook['opening_adjustment'] ?? null) : null;
$canEditHemp = $worker && $month === '2026-10' && is_admin() && !$reportLocked && !$closureError
    && ($hoursBook['adjustment_schema_available'] ?? false);
if ($canEditHemp) {
    try {
        $laterClosure = db()->prepare("SELECT 1 FROM attendance_report_month_closures
            WHERE worker_id=:worker_id AND report_month>'2026-10'
              AND admin_closed_at IS NOT NULL AND staff_closed_at IS NOT NULL LIMIT 1");
        $laterClosure->execute(['worker_id' => $workerId]);
        $canEditHemp = !$laterClosure->fetchColumn();
    } catch (Throwable $error) {
        $canEditHemp = false;
    }
}
$completedDays = 0;
foreach ($report['daily_classification'] ?? [] as $classifiedDay) {
    if (!empty($classifiedDay['worked'])
        && (!empty($classifiedDay['has_exit']) || !empty($classifiedDay['segment_worked']))) $completedDays++;
}
$workedDays = (int) ($monthlyDays['worked'] ?? 0);
$punctuality = $workedDays > 0 ? round(100 * ($workedDays - (int) ($monthlyDays['late'] ?? 0)) / $workedDays) : 0;
$completion = $workedDays > 0 ? round(100 * $completedDays / $workedDays) : 0;
$monthNames = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$monthLabel = $monthNames[(int) substr($month, 5, 2)] . ' ' . substr($month, 0, 4);
$previousDate = (new DateTimeImmutable($dateFrom))->modify('-1 month');
$previousMonthLabel = $monthNames[(int) $previousDate->format('n')] . ' ' . $previousDate->format('Y');
$rows = attendance_report_visible_rows($report['individual_rows'] ?? []);
$editIndicators = $worker ? attendance_edit_indicators(db(), $workerId, $dateFrom, $dateTo) : ['latest'=>[], 'fields'=>[]];
$regimeDays = [];
foreach ($rows as $regimeRow) {
    if (($regimeRow['labor_regime'] ?? 'regular') === '21x7'
        && (!empty($regimeRow['early_overtime_eligible']) || !empty($regimeRow['exit_after_schedule'])
            || !empty($regimeRow['regime_entry_overtime_allowed']) || !empty($regimeRow['regime_exit_overtime_allowed']))) {
        $regimeDays[(string) $regimeRow['date']] = $regimeRow;
    }
}
ksort($regimeDays);
$rowsPerPage = 20;
$totalRows = count($rows);
$totalPages = max(1, (int) ceil($totalRows / $rowsPerPage));
$currentPage = min($totalPages, max(1, (int) ($_GET['pagina'] ?? 1)));
$visibleRows = array_slice($rows, ($currentPage - 1) * $rowsPerPage, $rowsPerPage);
// Los extremos visibles dependen de las fechas que realmente conservan el tramo
// en el reporte; una falta u otra exclusión puede interrumpirlo.
$segmentDates = [];
foreach ($rows as $segmentRow) {
    foreach ($segmentRow['mark_pairs'] ?? [] as $pair) {
        $entryId = (int) ($pair['entry_mark_id'] ?? 0);
        if ($entryId > 0) $segmentDates[$entryId][(string) $segmentRow['date']] = true;
    }
}
// Cada línea corresponde a una pareja real que ocupa más de una fecha.
// Las líneas se asignan por intervalos para no mezclar tramos superpuestos.
$continuousSegments = [];
foreach ($visibleRows as $visibleRow) {
    foreach ($visibleRow['mark_pairs'] ?? [] as $pair) {
        if (empty($pair['entry_at']) || empty($pair['exit_at']) || empty($pair['entry_mark_id'])) continue;
        $start = substr((string) $pair['entry_at'], 0, 10);
        $endStamp = strtotime((string) $pair['exit_at']);
        if ($endStamp === false) continue;
        $end = date('Y-m-d', $endStamp - 1);
        if ($end <= $start) continue;
        $continuousSegments[(int) $pair['entry_mark_id']] = ['start' => $start, 'end' => $end, 'entry' => (string) $pair['entry_at'], 'exit' => (string) $pair['exit_at']];
    }
}
uasort($continuousSegments, static fn(array $a, array $b): int => strcmp($a['start'], $b['start']) ?: strcmp($a['end'], $b['end']));
$laneEnds = [];
foreach ($continuousSegments as &$segment) {
    $lane = 0;
    while (isset($laneEnds[$lane]) && $laneEnds[$lane] >= $segment['start']) $lane++;
    $segment['lane'] = $lane;
    $laneEnds[$lane] = $segment['end'];
}
unset($segment);
$segmentLaneCount = count($laneEnds);
$earlyOvertimeAuthorizations = [];
if ($worker && !$personalView) {
    try {
        $authorizationQuery = db()->prepare('SELECT work_date, authorized_by_name, authorized_at FROM attendance_early_overtime_authorizations WHERE worker_id = :worker_id AND work_date BETWEEN :date_from AND :date_to AND is_authorized = 1');
        $authorizationQuery->execute(['worker_id' => $workerId, 'date_from' => $dateFrom, 'date_to' => $dateTo]);
        foreach ($authorizationQuery->fetchAll() as $authorization) {
            $earlyOvertimeAuthorizations[(string) $authorization['work_date']] = $authorization;
        }
    } catch (Throwable $error) {
        $earlyOvertimeAuthorizations = [];
    }
}
$note = $report['note'] ?? null;
$trips = $report['trips'] ?? [];
$tripsByDate = attendance_report_trips_by_date($trips);
$query = http_build_query(['mes' => $month, 'desde' => $dateFrom, 'hasta' => $dateTo, 'empresa_id' => $companyId, 'trabajador_id' => $workerId]);

require __DIR__ . '/../../includes/header.php';
?>
<div class="page-title attendance-report-title">
    <div>
        <h1>Reporte individual de asistencia</h1>
        <p>Consulta, revisa y genera el informe detallado de cada trabajador.</p>
    </div>
    <?php if ($worker): ?>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-success" href="<?= APP_URL ?>/servicios/control_personal/descargar_reporte_asistencia_excel.php?<?= e($query) ?>"><i class="fa-solid fa-file-excel me-2"></i>Descargar Excel</a>
            <a class="btn btn-danger" href="<?= APP_URL ?>/servicios/control_personal/descargar_reporte_asistencia.php?<?= e($query) ?>"><i class="fa-solid fa-file-pdf me-2"></i>Descargar PDF</a>
        </div>
    <?php endif; ?>
</div>

<form class="dashboard-filters attendance-report-filters attendance-report-filters-simple" method="get">
    <div class="row g-3 align-items-end">
        <div class="col-md-6 col-xl-3">
            <label class="form-label" for="attendanceReportMonth">Mes y año</label>
            <input class="form-control" id="attendanceReportMonth" type="month" name="mes" value="<?= e($month) ?>" required>
        </div>
        <?php if (!$personalView): ?>
        <div class="col-md-6 col-xl-3">
            <label class="form-label" for="attendanceReportCompany">Empresa</label>
            <select class="form-select select2-searchable" id="attendanceReportCompany" name="empresa_id" data-placeholder="Buscar empresa" data-no-results="No se encontraron empresas">
                <option value="0">Todas las empresas</option>
                <?php foreach ($companies as $company): ?>
                    <option value="<?= (int) $company['id'] ?>" <?= $companyId === (int) $company['id'] ? 'selected' : '' ?>><?= e($company['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-md-6 col-xl-<?= $personalView ? '7' : '4' ?>">
            <label class="form-label">Trabajador</label>
            <?php if ($personalView): ?><input type="hidden" name="trabajador_id" value="<?= $workerId ?>"><?php endif; ?>
            <select class="form-select select2-searchable" id="attendanceReportWorker" name="trabajador_id" <?= $personalView ? 'disabled' : '' ?> data-placeholder="Buscar trabajador" data-no-results="No se encontraron trabajadores" required>
                <option value="">Seleccione un trabajador</option>
                <?php foreach ($catalog as $item): ?>
                    <option value="<?= (int) $item['id'] ?>" data-company-id="<?= (int) $item['company_id'] ?>" <?= $workerId === (int) $item['id'] ? 'selected' : '' ?>><?= e($item['full_name'] . ' - ' . $item['document_number']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-xl-2 d-grid">
            <button class="btn btn-primary text-nowrap" type="submit"><i class="fa-solid fa-magnifying-glass me-2"></i>Generar</button>
        </div>
    </div>
</form>
<?php if (!$personalView): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const company = document.getElementById('attendanceReportCompany');
    const worker = document.getElementById('attendanceReportWorker');
    if (!company || !worker) return;
    const workers = Array.from(worker.options).slice(1).map((option) => ({
        value: option.value,
        label: option.textContent.trim(),
        companyId: option.dataset.companyId || '0'
    }));
    const refreshWorkers = (keepSelection = false) => {
        const companyId = company.value;
        const selectedId = keepSelection ? worker.value : '';
        const visible = companyId === '0' ? workers : workers.filter((item) => item.companyId === companyId);
        worker.replaceChildren(new Option('Seleccione un trabajador', ''));
        visible.forEach((item) => worker.add(new Option(item.label, item.value, false, item.value === selectedId)));
        if (!visible.some((item) => item.value === selectedId)) worker.value = '';
        if (window.jQuery && window.jQuery.fn.select2) window.jQuery(worker).trigger('change.select2');
    };
    refreshWorkers(true);
    if (window.jQuery) {
        window.jQuery(company).on('change.attendanceReport', () => refreshWorkers(false));
    } else {
        company.addEventListener('change', () => refreshWorkers(false));
    }
});
</script>
<?php endif; ?>

<?php if (!$worker): ?>
    <section class="work-panel attendance-report-empty">
        <div class="attendance-report-empty-icon"><i class="fa-solid fa-file-circle-check"></i></div>
        <h2>Seleccione un trabajador</h2>
        <p>Indique el periodo y el trabajador para preparar su reporte individual de asistencia y descargarlo en PDF.</p>
    </section>
<?php else: ?>
<section class="work-panel individual-report-preview <?= $reportLocked ? 'report-is-locked' : '' ?>">
    <div class="individual-report-heading attendance-reference-heading">
        <div class="attendance-reference-person">
            <span class="report-eyebrow">REPORTE INDIVIDUAL</span>
            <h2><?= e($worker['full_name']) ?></h2>
            <p><?= e(date('d/m/Y', strtotime($dateFrom))) ?> al <?= e(date('d/m/Y', strtotime($dateTo))) ?></p>
        </div>
        <div class="attendance-reference-profile">
            <div><span>Documento:</span> <?= e(($worker['document_type'] ?: 'Documento') . ' - ' . $worker['document_number']) ?></div>
            <div><span>Empresa:</span> <?= e($worker['company'] ?: 'Sin empresa') ?></div>
            <div><span>Cargo:</span> <?= e($worker['positions'] ?: 'Sin cargo registrado') ?></div>
            <div><span>Horario:</span> <?= e($assignment['schedule_name'] ?? 'Sin horario asignado') ?></div>
        </div>
        <span class="report-record-count"><?= count($report['daily_classification']) ?> días registrados</span>
    </div>

    <div class="attendance-month-rates">
        <div><span>Puntualidad: <strong><?= $punctuality ?>%</strong></span></div>
        <div><span>Jornadas finalizadas: <strong><?= $completion ?>%</strong></span></div>
    </div>

    <div class="attendance-reference-days" aria-label="Resumen de días de <?= e($monthLabel) ?>">
        <div class="attendance-reference-workdays">
            <div class="attendance-reference-worked">Días trabajados: <strong><?= $workedDays ?></strong></div>
            <div class="attendance-reference-worktypes">
                <div>Asistencia regular<strong><?= (int) ($monthlyDays['regular'] ?? 0) ?></strong></div>
                <div>No concluidos<strong><?= (int) ($monthlyDays['incomplete'] ?? 0) ?></strong></div>
                <div>Tardanzas<strong><?= (int) ($monthlyDays['late'] ?? 0) ?></strong></div>
            </div>
        </div>
        <div class="attendance-reference-otherdays">
            <div>Feriados<strong><?= (int) ($monthlyDays['holiday'] ?? 0) ?> días</strong></div>
            <div>No laborables<strong><?= (int) ($monthlyDays['non_working'] ?? 0) ?> días</strong></div>
            <div>Vacaciones<strong><?= (int) ($monthlyDays['vacation'] ?? 0) ?> días</strong></div>
            <div>Faltas<strong><?= (int) ($monthlyDays['absent'] ?? 0) ?> días</strong></div>
        </div>
        <div class="attendance-reference-rest">
            <div class="attendance-reference-rest-total">Descansos: <strong><?= (int) ($monthlyDays['rest'] ?? 0) ?> días</strong></div>
            <div class="attendance-reference-rest-types">
                <div>A cuenta de horas<strong><?= (int) ($monthlyDays['rest_hours'] ?? 0) ?> días</strong></div>
                <div>Régimen laboral<strong><?= (int) ($monthlyDays['rest_regime'] ?? 0) ?> días</strong></div>
                <?php if (($monthlyDays['rest_regime_worked'] ?? 0) > 0): ?><div>Trabajados en descanso 21×7<strong><?= (int) $monthlyDays['rest_regime_worked'] ?> días</strong></div><?php endif; ?>
            </div>
            <?php if (($monthlyDays['rest_unclassified'] ?? 0) > 0): ?><div class="attendance-reference-rest-extra">Sin clasificar: <?= (int) $monthlyDays['rest_unclassified'] ?></div><?php endif; ?>
        </div>
    </div>
    <?php if (($monthlyDays['pending'] ?? 0) > 0): ?><p class="attendance-hours-note"><?= (int) $monthlyDays['pending'] ?> día(s) pendientes no se cuentan como faltas.</p><?php endif; ?>

    <div class="attendance-worked-total"><span>Horas trabajadas:</span><strong><?= e(attendance_report_hours_label((int) ($monthlyHours['worked_minutes'] ?? 0))) ?></strong></div>
    <div class="attendance-reference-hours">
        <div class="attendance-reference-hour-source">
            <div class="attendance-reference-hour-box">
                <span>H. canjeadas · <?= e($monthLabel) ?></span>
                <strong><?= e(attendance_report_hours_label((int) ($monthlyHours['redeemed_minutes'] ?? 0))) ?></strong>
                <small class="attendance-hemp-days"><?= e(attendance_report_days_label((int) ($monthlyHours['redeemed_minutes'] ?? 0))) ?></small>
                <small><?= (int) ($monthlyHours['redeemed_saturday_days'] ?? 0) ?> sábado(s) × 6 h + <?= (int) (($monthlyHours['redeemed_days'] ?? 0) - ($monthlyHours['redeemed_saturday_days'] ?? 0)) ?> otro(s) día(s) × 8 h 30 min</small>
            </div>
            <div class="attendance-reference-hour-box">
                <span>HEMP · <?= e($previousMonthLabel) ?></span>
                <div class="attendance-hemp-value"><strong><?= e(attendance_report_hours_label((int) ($monthlyHours['opening_minutes'] ?? 0))) ?></strong><?php if ($canEditHemp): ?><button class="attendance-hemp-edit" type="button" data-bs-toggle="modal" data-bs-target="#attendanceHempModal" aria-label="Editar HEMP de octubre" title="Editar HEMP de octubre"><i class="fa-solid fa-pen" aria-hidden="true"></i></button><?php endif; ?></div>
                <small class="attendance-hemp-days"><?= e(attendance_report_days_label((int) ($monthlyHours['opening_minutes'] ?? 0))) ?><?php if ($canEditHemp): ?> <button class="attendance-hemp-edit" type="button" data-bs-toggle="modal" data-bs-target="#attendanceHempModal" aria-label="Editar HEMP en días" title="Editar HEMP en días"><i class="fa-solid fa-pen" aria-hidden="true"></i></button><?php endif; ?></small>
                <small><?= $hempAdjustment ? 'Saldo ajustado para octubre; septiembre no cambia' : 'Saldo del mes anterior' ?></small>
            </div>
        </div>
        <div class="attendance-reference-hour-extras">
            <div class="attendance-reference-extra-parts">
                <div>Feriado ×2<strong><?= e(attendance_report_hours_label((int) ($monthlyHours['holiday_overtime_minutes'] ?? 0))) ?></strong></div>
                <div>Días Extra (DE)<strong><?= e(attendance_report_hours_label((int) ($monthlyHours['extra_day_minutes'] ?? 0))) ?></strong><small><?= (int) ($monthlyHours['extra_day_count'] ?? 0) ?> día(s) con horas · tiempo neto trabajado; ×2 si está activado</small></div>
                <div>Extra por entrada<strong><?= e(attendance_report_hours_label((int) ($monthlyHours['early_overtime_minutes'] ?? 0))) ?></strong></div>
                <div>Extra por salida<strong><?= e(attendance_report_hours_label((int) ($monthlyHours['exit_overtime_minutes'] ?? 0))) ?></strong></div>
                <div>Extra por acumulación<strong><?= e(attendance_report_hours_label((int) ($monthlyHours['accumulation_overtime_minutes'] ?? 0))) ?></strong></div>
            </div>
            <div class="attendance-reference-extra-total">
                <span>Horas extras · <?= e($monthLabel) ?></span>
                <strong><?= e(attendance_report_hours_label((int) ($monthlyHours['overtime_minutes'] ?? 0))) ?></strong>
            </div>
        </div>
        <div class="attendance-reference-hour-result">
            <span>Horas extras vigentes <button class="attendance-days-info" type="button" data-bs-toggle="modal" data-bs-target="#attendanceDaysCalculationModal" aria-label="Ver cómo se convierten las horas extras a días" title="¿Cómo se calculan los días?"><i class="fa-solid fa-circle-info" aria-hidden="true"></i></button></span>
            <strong><?= e(attendance_report_hours_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?></strong>
            <small class="attendance-hemp-days"><?= e(attendance_report_days_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?></small>
            <small>HEMP + extras del mes (incluye Días Extra) − horas canjeadas − horas compradas + horas descontadas</small>
        </div>
    </div>
    <div class="attendance-hour-panels mt-3">
    <div class="attendance-hour-purchases">
        <div class="attendance-hour-panel-header">
            <div><strong>Horas compradas · <?= e($monthLabel) ?></strong><span class="d-block text-muted small"><?= e(attendance_report_hours_label((int) ($monthlyHours['purchased_minutes'] ?? 0))) ?> descontadas del saldo vigente</span></div>
            <?php if ($canBuyHours): ?><div class="attendance-hour-action-buttons"><button class="btn attendance-schedule-button" type="button" data-bs-toggle="modal" data-bs-target="#attendancePurchaseScheduleModal"><i class="fa-solid fa-calendar-days me-1" aria-hidden="true"></i>Programaciones<?= $scheduledPurchases ? ' (' . count($scheduledPurchases) . ')' : '' ?></button><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#attendanceBuyHoursModal"><i class="fa-solid fa-cart-plus me-1" aria-hidden="true"></i>Comprar horas</button></div><?php endif; ?>
        </div>
        <?php if ($hourPurchases): ?><div class="table-responsive mt-2"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Cantidad</th><th>Precio</th><th>Total</th><th>Registrado por</th><?php if ($canBuyHours): ?><th>Acciones</th><?php endif; ?></tr></thead><tbody><?php foreach ($hourPurchases as $purchase): ?><?php $purchaseUnit = (string) ($purchase['purchase_unit'] ?? 'hour'); $purchaseIsDay = $purchaseUnit === 'day'; $purchaseQuantity = (float) ($purchase['quantity_decimal'] ?? $purchase['hours_decimal']); ?><tr><td><?= e(date('d/m/Y', strtotime((string) $purchase['purchase_date']))) ?><?php if (!empty($purchase['purchase_end_date'])): ?><br><small class="text-muted">al <?= e(date('d/m/Y', strtotime((string) $purchase['purchase_end_date']))) ?></small><?php endif; ?></td><td><?= e(number_format($purchaseQuantity, 2, '.', '')) ?> <?= $purchaseIsDay ? 'día(s)' : 'h' ?></td><td>S/ <?= e(number_format((float) $purchase['hourly_rate'], 2, '.', ',')) ?> <?= $purchaseIsDay ? 'por día' : 'por hora' ?></td><td><strong>S/ <?= e(number_format((float) $purchase['total_amount'], 2, '.', ',')) ?></strong></td><td><?= e((string) ($purchase['registered_by'] ?: '—')) ?></td><?php if ($canBuyHours): ?><td class="text-nowrap"><button class="btn btn-sm btn-outline-primary edit-hour-purchase" type="button" data-bs-toggle="modal" data-bs-target="#attendanceBuyHoursModal" data-id="<?= (int) $purchase['id'] ?>" data-date="<?= e((string) $purchase['purchase_date']) ?>" data-end="<?= e((string) ($purchase['purchase_end_date'] ?? '')) ?>" data-unit="<?= e($purchaseUnit) ?>" data-quantity="<?= e((string) $purchaseQuantity) ?>" data-rate="<?= e((string) $purchase['hourly_rate']) ?>" title="Editar compra" aria-label="Editar compra"><i class="fa-solid fa-pen" aria-hidden="true"></i></button> <button class="btn btn-sm btn-outline-danger delete-hour-purchase" type="button" data-id="<?= (int) $purchase['id'] ?>" data-hours="<?= e((string) $purchase['hours_decimal']) ?>" title="Eliminar compra" aria-label="Eliminar compra"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div>
    <div class="attendance-hour-purchases">
        <div class="attendance-hour-panel-header">
            <div><strong>Descuento · <?= e($monthLabel) ?></strong><span class="d-block text-muted small"><?= e(attendance_report_hours_label((int) ($monthlyHours['discounted_minutes'] ?? 0))) ?> sumadas al saldo de horas</span></div>
            <?php if ($canDiscountHours): ?><div class="attendance-hour-action-buttons"><button class="btn attendance-schedule-button" type="button" data-bs-toggle="modal" data-bs-target="#attendanceDiscountScheduleModal"><i class="fa-solid fa-calendar-days me-1" aria-hidden="true"></i>Programaciones<?= $scheduledDiscounts ? ' (' . count($scheduledDiscounts) . ')' : '' ?></button><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#attendanceDiscountModal"><i class="fa-solid fa-minus me-1" aria-hidden="true"></i>Nuevo descuento</button></div><?php endif; ?>
        </div>
        <?php if ($hourDiscounts): ?><div class="table-responsive mt-2"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Cantidad</th><th>Precio</th><th>Monto a descontar</th><th>Registrado por</th><?php if ($canDiscountHours): ?><th>Acciones</th><?php endif; ?></tr></thead><tbody><?php foreach ($hourDiscounts as $discount): ?><?php $discountUnit = (string) ($discount['discount_unit'] ?? 'hour'); $discountIsDay = $discountUnit === 'day'; $discountQuantity = (float) ($discount['quantity_decimal'] ?? $discount['hours_decimal']); ?><tr><td><?= e(date('d/m/Y', strtotime((string) $discount['discount_date']))) ?></td><td><?= e(number_format($discountQuantity, 2, '.', '')) ?> <?= $discountIsDay ? 'día(s)' : 'h' ?></td><td>S/ <?= e(number_format((float) $discount['hourly_rate'], 2, '.', ',')) ?> <?= $discountIsDay ? 'por día' : 'por hora' ?></td><td><strong>S/ <?= e(number_format((float) $discount['total_amount'], 2, '.', ',')) ?></strong></td><td><?= e((string) ($discount['registered_by'] ?: '—')) ?></td><?php if ($canDiscountHours): ?><td class="text-nowrap"><button class="btn btn-sm btn-outline-primary edit-hour-discount" type="button" data-bs-toggle="modal" data-bs-target="#attendanceDiscountModal" data-id="<?= (int) $discount['id'] ?>" data-date="<?= e((string) $discount['discount_date']) ?>" data-unit="<?= e($discountUnit) ?>" data-quantity="<?= e((string) $discountQuantity) ?>" data-rate="<?= e((string) $discount['hourly_rate']) ?>" title="Editar descuento" aria-label="Editar descuento"><i class="fa-solid fa-pen" aria-hidden="true"></i></button> <button class="btn btn-sm btn-outline-danger delete-hour-discount" type="button" data-id="<?= (int) $discount['id'] ?>" title="Eliminar descuento" aria-label="Eliminar descuento"><i class="fa-solid fa-trash" aria-hidden="true"></i></button></td><?php endif; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    </div>
    </div>
    <?php if (($monthlyHours['planned_redemption_days'] ?? 0) > 0): ?>
        <p class="attendance-hours-note"><?= (int) $monthlyHours['planned_redemption_days'] ?> día(s) «A cuenta de horas» programado(s) para fechas futuras; se descontarán al llegar esas fechas.</p>
    <?php endif; ?>

    <div id="detalle-diario"></div>
    <div class="attendance-report-controls">
    <?php if (!$personalView && !$reportLocked): ?>
    <div class="report-early-overtime-toolbar" id="reportEarlyOvertimeToolbar" data-worker-id="<?= (int) $workerId ?>" data-date-from="<?= e($dateFrom) ?>" data-date-to="<?= e($dateTo) ?>">
        <div><strong>Entrada anticipada autorizada</strong><small class="report-early-overtime-status" id="earlyOvertimeSelectionStatus" role="status"></small></div>
        <button class="btn btn-primary" type="button" id="saveEarlyOvertimeSelection"><i class="fa-solid fa-floppy-disk me-2"></i>Guardar selección</button>
    </div>
    <?php endif; ?>
    <?php if ($canAdjustWorked): ?>
    <div class="report-worked-double-toolbar" id="reportHourAdjustmentToolbar" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>">
        <div class="report-worked-double-copy">
            <strong><span class="report-worked-double-icon" aria-hidden="true"><i class="fa-solid fa-clock"></i></span>Agregar una hora</strong>
            <small id="hourAdjustmentStatus" role="status"></small>
        </div>
        <button class="btn btn-success" type="button" id="saveHourAdjustment" disabled>Guardar +1 h</button>
    </div>
    <?php endif; ?>
    <?php if ($canDoubleWorked): ?>
    <div class="report-worked-double-toolbar" id="reportWorkedDoubleToolbar" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>">
        <div class="report-worked-double-copy">
            <strong><span class="report-worked-double-icon" aria-hidden="true"><i class="fa-solid fa-clock-rotate-left"></i></span>Duplicar horas extras</strong>
            <small id="workedDoubleSelectionStatus" role="status"></small>
        </div>
        <button class="btn btn-success" type="button" id="saveWorkedDoubleSelection" disabled><i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>Guardar duplicación</button>
    </div>
    <?php endif; ?>
    </div>
    <div class="table-responsive attendance-daily-scroll" style="--continuous-gutter:<?= $segmentLaneCount ? 10 + $segmentLaneCount * 7 : 0 ?>px" role="region" aria-label="Detalle diario de asistencia" tabindex="0">
        <table class="table align-middle individual-report-table attendance-daily-grid">
            <thead><tr>
                <?php foreach ([
                    ['Fecha', 'fa-calendar-days', ''], ['Día', 'fa-calendar-day', ''],
                    ['Horario', 'fa-clock', ''], ['Tolerancia', 'fa-hourglass-half', ''],
                    ['Proyecto', 'fa-folder', ''], ['Lugar de entrada', 'fa-location-dot', 'is-entry'],
                    ['Lugar de salida', 'fa-location-dot', 'is-exit'], ['Entrada', 'fa-circle', 'is-entry'],
                    ['Salida', 'fa-circle', 'is-exit'], ['Tiempo', 'fa-stopwatch', ''],
                    ['Horas trabajadas', 'fa-briefcase', ''], ['Horas extras', 'fa-plus', ''],
                    ['Tardanza', 'fa-triangle-exclamation', ''], ['Est. de asist.', 'fa-circle-check', ''],
                    ['Estado de jornada', 'fa-calendar-check', ''],
                    ['Últ. modif. por', 'fa-user-pen', ''],
                ] as [$heading, $icon, $iconClass]): ?>
                    <th scope="col"><span class="attendance-heading-content"><i class="fa-solid <?= e($icon) ?> <?= e($iconClass) ?>" aria-hidden="true"></i><span><?= e($heading) ?></span></span></th>
                <?php endforeach; ?>
                <?php if (is_admin()): ?><th scope="col"><span class="attendance-heading-content"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i><span>Historial</span></span></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php $selectionShown = []; foreach ($visibleRows as $row): $dayTrips = $tripsByDate[(string) $row['date']] ?? []; $tripsForPairs = attendance_report_trips_by_pair($dayTrips, $row['mark_pairs'] ?? []); $earlyEligible = ($row['labor_regime'] ?? 'regular') === 'regular' && (bool) ($row['early_overtime_eligible'] ?? false) && !isset($selectionShown[(string) $row['date']]); if ($earlyEligible) $selectionShown[(string) $row['date']] = true; $earlyAuthorized = isset($earlyOvertimeAuthorizations[(string) $row['date']]); ?>
                <tr data-edit-date="<?= e((string)$row['date']) ?>" data-edit-pairs="<?= e(json_encode($row['mark_pairs'] ?? [], JSON_INVALID_UTF8_SUBSTITUTE)) ?>">
                    <td class="report-design-date<?= $segmentLaneCount ? ' has-continuous-segments' : '' ?>"><?php foreach ($row['mark_pairs'] ?? [] as $pair): $segment = $continuousSegments[(int) ($pair['entry_mark_id'] ?? 0)] ?? null; if (!$segment) continue; $segmentTitle = 'Tramo: ' . date('d/m/Y H:i', strtotime($segment['entry'])) . ' - ' . date('d/m/Y H:i', strtotime($segment['exit'])); ?><span class="report-continuous-line<?= empty($segmentDates[(int) $pair['entry_mark_id']][date('Y-m-d', strtotime($row['date'] . ' +1 day'))]) ? ' is-end' : '' ?><?= empty($segmentDates[(int) $pair['entry_mark_id']][date('Y-m-d', strtotime($row['date'] . ' -1 day'))]) ? ' is-start' : '' ?>" style="left:<?= -8 - ($segmentLaneCount - 1 - (int) $segment['lane']) * 7 ?>px" title="<?= e($segmentTitle) ?>" aria-label="<?= e($segmentTitle) ?>"></span><?php endforeach; ?><span><?= e(date('d/m', strtotime($row['date']))) ?></span><span><?= e(date('Y', strtotime($row['date']))) ?></span></td><td class="report-design-weekday"><span class="report-design-day <?= (int) date('N', strtotime($row['date'])) === 7 ? 'is-sunday' : '' ?>"><?= e($row['weekday']) ?></span></td><td class="attendance-time-cell report-design-schedule"><span><?= e($row['schedule']) ?></span><?php if (($row['schedule'] ?? '-') !== '-' && (int) ($row['scheduled_minutes'] ?? 0) > 0): ?><small>(<?= e(attendance_report_minutes_label((int) $row['scheduled_minutes'])) ?>)</small><?php endif; ?></td><td class="report-design-tolerance"><?php if ($row['tolerance_minutes'] !== null): ?><span><?= (int) $row['tolerance_minutes'] ?> min</span><?php else: ?>-<?php endif; ?></td><td class="report-design-project"><?php if (count($row['mark_pairs'] ?? []) > 1): ?><span class="report-segment-count-space" aria-hidden="true"></span><?php foreach (array_reverse($row['mark_pairs']) as $projectPair): ?><span class="report-pair-project"><?php if ($canEditDailyProject && !empty($projectPair['entry_mark_id'])): $pairProjectId = (int) ($projectPair['entry_project_id'] ?? 0); $pairProjectName = trim((string) ($projectPair['entry_project_name'] ?? '')); $pairProjectFound = false; foreach ($dailyProjectOptions as $projectOption) { if ((int) $projectOption['id'] === $pairProjectId) { $pairProjectFound = true; break; } } ?><select class="report-segment-project" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" data-entry-mark-id="<?= (int) $projectPair['entry_mark_id'] ?>" aria-label="Proyecto del tramo"><option value="<?= $pairProjectId ?>" <?= !$pairProjectFound ? 'selected' : '' ?> disabled><?= e($pairProjectName ?: 'Sin proyecto') ?></option><?php foreach ($dailyProjectOptions as $projectOption): ?><option value="<?= (int) $projectOption['id'] ?>" <?= (int) $projectOption['id'] === $pairProjectId ? 'selected' : '' ?>><?= e($projectOption['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= e(trim((string) ($projectPair['entry_project_name'] ?? '')) ?: 'Sin proyecto') ?><?php endif; ?></span><?php endforeach; else: ?><?php if ($canEditDailyProject && ($row['state_key'] ?? '') !== 'absent'): $currentProjectName = (string) ($row['project'] ?? '-'); $currentProjectId = (int) ($row['daily_project_id'] ?? 0); $matchedProject = false; foreach ($dailyProjectOptions as $option) { if ($currentProjectId ? (int) $option['id'] === $currentProjectId : strcasecmp((string) $option['name'], $currentProjectName) === 0) { $matchedProject = true; break; } } ?><select class="report-daily-project" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" aria-label="Proyecto del <?= e(date('d/m/Y', strtotime((string) $row['date']))) ?>"><option value="" <?= !$matchedProject ? 'selected' : '' ?> disabled><?= e($currentProjectName) ?></option><?php foreach ($dailyProjectOptions as $option): ?><option value="<?= (int) $option['id'] ?>" <?= ($currentProjectId ? (int) $option['id'] === $currentProjectId : strcasecmp((string) $option['name'], $currentProjectName) === 0) ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= ($row['state_key'] ?? '') === 'absent' ? '-' : e($row['project'] ?? '-') ?><?php endif; ?><?php endif; ?></td><td class="report-segment-location is-entry"><?php if (!empty($row['mark_pairs'])): ?><?php if (count($row['mark_pairs']) > 1): ?><span class="report-segment-count"><?= count($row['mark_pairs']) ?> tramos</span><?php endif; ?><?php foreach (array_reverse($row['mark_pairs']) as $pair): ?><span class="report-pair-location"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><?php if ($canEditDailyProject && !empty($pair['entry_mark_id'])): ?><select class="report-daily-location" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" data-entry-mark-id="<?= (int) $pair['entry_mark_id'] ?>" data-mark-type="entrada" aria-label="Lugar de entrada del tramo"><option value="" disabled>Seleccione lugar</option><?php $locationFound=false; foreach ($dailyLocationOptions as $option) { if ((int) $option['id'] === (int) ($pair['entry_location_id'] ?? 0)) { $locationFound=true; break; } } if (!$locationFound): ?><option value="<?= (int) ($pair['entry_location_id'] ?? 0) ?>" selected disabled><?= e($pair['entry_location'] ?: '-') ?></option><?php endif; ?><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>" <?= (int) $option['id'] === (int) ($pair['entry_location_id'] ?? 0) ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= e($pair['entry_location'] ?: '-') ?><?php endif; ?><?php foreach ($tripsForPairs['pairs'][(int) $pair['entry_mark_id']] ?? [] as $trip): ?><span class="report-route-step"><span class="report-route-arrow" aria-hidden="true">&rarr;</span><?php if ($canEditDailyProject && (!empty($trip['route_mark_id']) || !empty($trip['id']))): ?><button type="button" class="report-route-edit" data-kind="<?= !empty($trip['route_mark_id']) ? 'mark' : 'trip' ?>" data-id="<?= (int) ($trip['route_mark_id'] ?? $trip['id']) ?>" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $trip['trip_date']) ?>" data-location-id="<?= (int) ($trip['location_id'] ?? $trip['first_destination_location_id'] ?? 0) ?>" data-options="<?= e(json_encode($dailyLocationOptions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"><?= e($trip['first_destination']) ?></button><?php else: ?><?= e($trip['first_destination']) ?><?php endif; ?><?php $arrivalLabel = attendance_report_trip_arrival_label($trip); if ($arrivalLabel !== ''): ?> <small class="report-route-arrival"> <?= e($arrivalLabel) ?></small><?php endif; ?></span><?php endforeach; ?></span><?php endforeach; ?><?php else: ?><?php if (!empty($row['entry_location']) && $row['entry_location'] !== '-'): ?><span class="report-pair-location"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><?php if ($canEditDailyProject && !empty($row['entry_mark_id'])): ?><select class="report-daily-location" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" data-entry-mark-id="<?= (int) $row['entry_mark_id'] ?>" data-mark-type="entrada" aria-label="Lugar de entrada"><option value="<?= (int) $row['entry_location_id'] ?>" selected disabled><?= e($row['entry_location']) ?></option><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= e($row['entry_location']) ?><?php endif; ?></span><?php else: ?>-<?php endif; ?><?php endif; ?><?php foreach ($tripsForPairs['unmatched'] as $trip): ?><span class="report-route-step" title="Desplazamiento sin tramo vinculado"><span class="report-route-arrow" aria-hidden="true">&rarr;</span><?php if ($canEditDailyProject && (!empty($trip['route_mark_id']) || !empty($trip['id']))): ?><button type="button" class="report-route-edit" data-kind="<?= !empty($trip['route_mark_id']) ? 'mark' : 'trip' ?>" data-id="<?= (int) ($trip['route_mark_id'] ?? $trip['id']) ?>" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $trip['trip_date']) ?>" data-location-id="<?= (int) ($trip['location_id'] ?? $trip['first_destination_location_id'] ?? 0) ?>" data-options="<?= e(json_encode($dailyLocationOptions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"><?= e($trip['first_destination']) ?></button><?php else: ?><?= e($trip['first_destination']) ?><?php endif; ?><?php $arrivalLabel = attendance_report_trip_arrival_label($trip); if ($arrivalLabel !== ''): ?> <small class="report-route-arrival"> <?= e($arrivalLabel) ?></small><?php endif; ?></span><?php endforeach; ?></td><td class="report-segment-location is-exit"><?php if (!empty($row['mark_pairs'])): ?><?php if (count($row['mark_pairs']) > 1): ?><span class="report-segment-count-space" aria-hidden="true"></span><?php endif; ?><?php foreach (array_reverse($row['mark_pairs']) as $pair): ?><span class="report-pair-location"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><?php if ($canEditDailyProject && !empty($pair['exit_mark_id'])): ?><select class="report-daily-location" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" data-entry-mark-id="<?= (int) $pair['entry_mark_id'] ?>" data-mark-type="salida" aria-label="Lugar de salida del tramo"><option value="" disabled>Seleccione lugar</option><?php $locationFound=false; foreach ($dailyLocationOptions as $option) { if ((int) $option['id'] === (int) ($pair['exit_location_id'] ?? 0)) { $locationFound=true; break; } } if (!$locationFound): ?><option value="<?= (int) ($pair['exit_location_id'] ?? 0) ?>" selected disabled><?= e($pair['exit_location'] ?: '-') ?></option><?php endif; ?><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>" <?= (int) $option['id'] === (int) ($pair['exit_location_id'] ?? 0) ? 'selected' : '' ?>><?= e($option['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= e($pair['exit_location'] ?: '-') ?><?php endif; ?></span><?php endforeach; ?><?php else: ?><?php if (!empty($row['exit_location']) && $row['exit_location'] !== '-'): ?><span class="report-pair-location"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><?php if ($canEditDailyProject && !empty($row['exit_mark_id'])): ?><select class="report-daily-location" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>" data-entry-mark-id="<?= (int) $row['exit_mark_id'] ?>" data-mark-type="salida" aria-label="Lugar de salida"><option value="<?= (int) $row['exit_location_id'] ?>" selected disabled><?= e($row['exit_location']) ?></option><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select><?php else: ?><?= e($row['exit_location']) ?><?php endif; ?></span><?php else: ?>-<?php endif; ?><?php endif; ?></td>
                    <td class="attendance-time-cell report-segment-time is-entry"><?php if (count($row['mark_pairs'] ?? []) > 1): ?><span class="report-segment-count-space" aria-hidden="true"></span><?php endif; ?><?php if (!empty($row['mark_pairs'])): foreach (array_reverse($row['mark_pairs']) as $pair): ?><span class="report-pair-mark d-block text-nowrap" title="<?= e($pair['entry_at'] . ' · ' . $pair['entry_location']) ?>"><?php $displayTime = attendance_report_pair_display($pair, (string) $row['date'], 'entry')['time']; if ($canEditDailyProject && !empty($pair['entry_mark_id']) && substr((string) $pair['entry_at'], 0, 10) === (string) $row['date']): ?><input type="time" class="report-edit-mark-time" value="<?= e($displayTime) ?>" data-worker-id="<?= (int) $workerId ?>" data-mark-id="<?= (int) $pair['entry_mark_id'] ?>" data-work-date="<?= e((string) $row['date']) ?>" aria-label="Hora de entrada"><?php else: ?><?= e($displayTime) ?><?php endif; ?><?= $pair['entry_administrative'] ? ' <small class="text-primary">Adm.</small>' : '' ?></span><?php endforeach; else: ?><?php if ($canEditDailyProject && !empty($row['entry_mark_id']) && substr((string) ($row['entry_at'] ?? ''), 0, 10) === (string) $row['date']): ?><input type="time" class="report-edit-mark-time" value="<?= e($row['entry']) ?>" data-worker-id="<?= (int) $workerId ?>" data-mark-id="<?= (int) $row['entry_mark_id'] ?>" data-work-date="<?= e((string) $row['date']) ?>" aria-label="Hora de entrada"><?php else: ?><?= e($row['entry']) ?><?php endif; ?><?php if ($row['entry_administrative']): ?><small class="d-block text-primary">Administrativa</small><?php endif; ?><?php endif; ?></td><td class="attendance-time-cell report-segment-time is-exit"><?php if (count($row['mark_pairs'] ?? []) > 1): ?><span class="report-segment-count-space" aria-hidden="true"></span><?php endif; ?><?php if (!empty($row['mark_pairs'])): foreach (array_reverse($row['mark_pairs']) as $pair): ?><span class="report-pair-mark d-block text-nowrap" title="<?= e($pair['exit_at'] . ' · ' . $pair['exit_location']) ?>"><?php $displayTime = attendance_report_pair_display($pair, (string) $row['date'], 'exit')['time']; if ($canEditDailyProject && !empty($pair['exit_mark_id']) && substr((string) $pair['exit_at'], 0, 10) === (string) $row['date']): ?><input type="time" class="report-edit-mark-time" value="<?= e($displayTime) ?>" data-worker-id="<?= (int) $workerId ?>" data-mark-id="<?= (int) $pair['exit_mark_id'] ?>" data-work-date="<?= e((string) $row['date']) ?>" aria-label="Hora de salida"><?php elseif ($canEditDailyProject && $displayTime === '24:00' && !empty($pair['exit_mark_id']) && substr((string) $pair['exit_at'], 0, 10) > (string) $row['date']): ?><button type="button" class="report-correct-boundary-exit" data-worker-id="<?= (int) $workerId ?>" data-mark-id="<?= (int) $pair['exit_mark_id'] ?>" data-work-date="<?= e((string) $row['date']) ?>" title="Corregir la salida a esta fecha">24:00</button><?php else: ?><?= e($displayTime) ?><?php endif; ?><?= $pair['exit_administrative'] ? ' <small class="text-primary">Adm.</small>' : '' ?></span><?php endforeach; else: ?><?php if ($canEditDailyProject && !empty($row['exit_mark_id']) && substr((string) ($row['exit_at'] ?? ''), 0, 10) === (string) $row['date']): ?><input type="time" class="report-edit-mark-time" value="<?= e($row['exit']) ?>" data-worker-id="<?= (int) $workerId ?>" data-mark-id="<?= (int) $row['exit_mark_id'] ?>" data-work-date="<?= e((string) $row['date']) ?>" aria-label="Hora de salida"><?php else: ?><?= e($row['exit']) ?><?php endif; ?><?php if ($row['exit_administrative']): ?><small class="d-block text-primary">Administrativa</small><?php endif; ?><?php endif; ?></td>
                    <td class="attendance-time-cell text-nowrap report-segment-duration" title="Tiempo de cada tramo en esta fecha, antes del almuerzo"><?php if (count($row['mark_pairs'] ?? []) > 1): ?><span class="report-segment-count-space" aria-hidden="true"></span><?php endif; ?><?php if (!empty($row['mark_pairs'])): foreach (array_reverse($row['mark_pairs']) as $pair): ?><span class="report-pair-duration d-block"><?= isset($pair['gross_minutes_on_date']) ? e(attendance_report_minutes_label((int) $pair['gross_minutes_on_date'])) : '-' ?></span><?php endforeach; else: ?><?= isset($row['elapsed_minutes']) ? e(attendance_report_minutes_label((int) $row['elapsed_minutes'])) : '-' ?><?php endif; ?></td>
                    <td class="attendance-time-cell report-worked-cell">
                        <?php $hasWorkedTotal = ($row['entry'] !== '-' && $row['exit'] !== '-') || !empty($row['segment_worked']) || !empty($row['holiday_schedule_credit']); ?>
                        <?php if ($hasWorkedTotal): ?><strong class="report-worked-total"><?= e(attendance_report_minutes_label((int) $row['worked_minutes'])) ?></strong><?php else: ?>-<?php endif; ?>
                        <?php if (!empty($row['lunch_deduction_minutes'])): ?><small class="report-worked-break<?= !empty($row['hour_adjustment_applied']) ? ' is-offset' : '' ?>">− <?= e(attendance_report_minutes_label((int) $row['lunch_deduction_minutes'])) ?> (break)</small><?php endif; ?>
                        <?php if ($canAdjustWorked && (((int) ($row['base_worked_minutes'] ?? 0) > 0 && (($row['entry'] !== '-' && $row['exit'] !== '-') || !empty($row['segment_worked']))) || !empty($row['hour_adjustment_selected']))): ?>
                        <label class="report-worked-hour-control" title="Agregar una hora a las horas trabajadas de esta fecha"><input type="checkbox" class="form-check-input hour-adjustment-day" value="<?= e((string) $row['date']) ?>" data-saved="<?= !empty($row['hour_adjustment_selected']) ? '1' : '0' ?>" <?= !empty($row['hour_adjustment_selected']) ? 'checked' : '' ?> aria-label="Agregar una hora al <?= e(date('d/m/Y', strtotime((string) $row['date']))) ?>"><span>+1</span></label>
                        <?php endif; ?>
                    </td>
                    <td class="report-overtime-cell<?= !empty($row['overtime_double_applied']) ? ' report-worked-double-active' : '' ?>">
                        <?php if ($canDoubleWorked && (((($row['entry'] !== '-' && $row['exit'] !== '-') || !empty($row['segment_worked'])) && (int) ($row['base_overtime_minutes'] ?? 0) > 0) || !empty($row['overtime_double_selected']))): ?>
                        <label class="report-overtime-double-control" title="<?= empty($row['overtime_double_applied']) && !empty($row['overtime_double_selected']) ? 'Sin efecto hasta que la fecha tenga tramos cerrados y horas extras' : 'Duplicar las horas extras de esta fecha' ?>">
                            <input type="checkbox" class="form-check-input worked-double-day" value="<?= e((string) $row['date']) ?>" data-saved="<?= !empty($row['overtime_double_selected']) ? '1' : '0' ?>" <?= !empty($row['overtime_double_selected']) ? 'checked' : '' ?> aria-label="Duplicar horas extras del <?= e(date('d/m/Y', strtotime((string) $row['date']))) ?>"><span>×2</span>
                        </label>
                        <?php endif; ?>
                        <strong class="report-overtime-total"><?= $row['overtime_minutes'] > 0 ? e(attendance_report_minutes_label((int) $row['overtime_minutes'])) : '-' ?></strong>
                        <?php if ($row['overtime_minutes'] > 0): ?>
                        <small class="report-overtime-breakdown" title="Horas extras por entrada y salida">E: <?= e(attendance_report_minutes_label((int) $row['early_overtime_minutes'])) ?> / S: <?= e(attendance_report_minutes_label((int) $row['exit_overtime_minutes'])) ?></small>
                        <?php endif; ?>
                        <?php if (!$personalView && !$reportLocked && $earlyEligible): ?>
                        <div class="report-early-overtime-control"><input class="form-check-input early-overtime-day" type="checkbox" value="<?= e($row['date']) ?>" data-authorized="<?= $earlyAuthorized ? '1' : '0' ?>" aria-label="<?= $earlyAuthorized ? 'Retirar' : 'Autorizar' ?> entrada anticipada del <?= e(date('d/m/Y', strtotime($row['date']))) ?>" title="<?= $earlyAuthorized ? e('Autorizado por ' . $earlyOvertimeAuthorizations[(string) $row['date']]['authorized_by_name'] . ' el ' . $earlyOvertimeAuthorizations[(string) $row['date']]['authorized_at'] . '. Marque para retirar.') : 'Marque para autorizar la entrada anticipada' ?>"></div>
                        <?php endif; ?>

                    </td>
                    <td class="report-lateness-cell"><?= $row['late_minutes'] > 0 ? e(attendance_report_minutes_label((int) $row['late_minutes'])) : '-' ?></td>
                    <td class="report-rest-state-cell"><?php if ($canEditDailyProject && empty($row['purchased_day']) && (string) $row['date'] <= date('Y-m-d') && empty($row['calendar_event_type']) && ($row['labor_regime'] ?? 'regular') === 'regular' && in_array((string) ($row['state_key'] ?? ''), ['attended','late','early_exit','late_early_exit','absent','incomplete'], true)): $statusValue = match ((string) $row['state_key']) { 'attended' => 'puntual', 'late' => 'tardanza', 'absent' => 'falta', default => '' }; ?>
                        <button type="button" class="attendance-report-state report-state-code-only report-result-select <?= e($row['state_class']) ?>"
                            data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e((string) $row['date']) ?>"
                            data-current-result="<?= e($statusValue) ?>" data-state-label="<?= e($row['state_label']) ?>"
                            data-calendar-allowed="<?= (string) $row['date'] < date('Y-m-d') ? '1' : '0' ?>"
                            aria-controls="reportResultMenu" aria-expanded="false"
                            title="<?= e($row['state_label']) ?>" aria-label="<?= e($row['state_label'] . ' del ' . date('d/m/Y', strtotime((string) $row['date'])) . '. Cambiar estado') ?>">
                            <strong><?= e($row['state_code']) ?></strong>
                        </button>
                    <?php elseif (($row['state_code'] ?? '') !== 'PEN'): ?><span class="attendance-report-state report-state-code-only <?= e($row['state_class']) ?>" title="<?= e($row['state_label']) ?>" aria-label="<?= e($row['state_label']) ?>"><strong><?= e($row['state_code']) ?></strong></span><?php endif; ?><?php if (!empty($row['rest_justification_file_path'])): ?><a class="report-rest-file-link" href="<?= e(APP_URL . '/' . ltrim((string) $row['rest_justification_file_path'], '/')) ?>" target="_blank" rel="noopener" title="Ver justificante: <?= e((string) $row['rest_justification_file_name']) ?>" aria-label="Ver justificante del descanso"><i class="fa-solid fa-paperclip" aria-hidden="true"></i></a><?php endif; ?><?php if ($canJustifyRest && (string) $row['state_key'] === 'rest'): ?><button class="btn btn-sm report-rest-justify-button" type="button" data-bs-toggle="modal" data-bs-target="#restJustificationModal" data-worker-id="<?= (int) $workerId ?>" data-rest-date="<?= e((string) $row['date']) ?>" data-file-url="<?= !empty($row['rest_justification_file_path']) ? e(APP_URL . '/' . ltrim((string) $row['rest_justification_file_path'], '/')) : '' ?>" data-file-name="<?= e((string) ($row['rest_justification_file_name'] ?? '')) ?>" title="<?= !empty($row['rest_justified']) ? 'Reemplazar justificante' : 'Adjuntar justificante' ?>"><i class="fa-solid <?= !empty($row['rest_justified']) ? 'fa-arrows-rotate' : 'fa-file-arrow-up' ?>" aria-hidden="true"></i></button><?php endif; ?></td>
                    <td><span class="journey-state <?= e($row['journey_class']) ?>"><?= e($row['journey_label']) ?></span></td>
                    <?php $editorName = trim((string)($editIndicators['latest'][(string)$row['date']]['name'] ?? '')); $editorParts = preg_split('/\s+/u', $editorName, -1, PREG_SPLIT_NO_EMPTY) ?: []; $editorShort = count($editorParts) > 1 ? $editorParts[0] . ' ' . $editorParts[count($editorParts) >= 4 ? count($editorParts) - 2 : 1] : ($editorParts[0] ?? '—'); ?>
                    <td class="report-last-editor" title="<?= e($editorName) ?>"><?php if (count($editorParts) > 1): ?><span><?= e($editorParts[0]) ?></span><span><?= e($editorParts[count($editorParts) >= 4 ? count($editorParts) - 2 : 1]) ?></span><?php else: ?><?= e($editorShort) ?><?php endif; ?></td>
                    <?php if (is_admin()): ?><td><button type="button" class="btn btn-sm btn-outline-primary report-history-open" data-date="<?= e((string)$row['date']) ?>" data-worker="<?= (int)$workerId ?>" title="Ver historial de cambios" aria-label="Ver historial del <?= e(date('d/m/Y',strtotime($row['date']))) ?>"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i></button></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="<?= is_admin() ? 17 : 16 ?>" class="text-center text-muted py-4">No hay jornadas para este trabajador en el periodo seleccionado.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (is_admin()): ?>
    <div class="modal fade attendance-history-modal" id="attendanceChangeHistory" tabindex="-1" aria-labelledby="attendanceChangeHistoryTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><div><h2 class="modal-title h5" id="attendanceChangeHistoryTitle"><i class="fa-solid fa-clock-rotate-left me-2" aria-hidden="true"></i>Historial de cambios</h2><small class="text-muted" id="attendanceChangeHistoryDate"></small></div><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><div id="attendanceChangeHistoryList" aria-live="polite"></div></div><div class="modal-footer"><button class="btn btn-outline-secondary btn-sm" type="button" id="attendanceHistoryPrevious">Anterior</button><span class="small" id="attendanceHistoryPage"></span><button class="btn btn-outline-secondary btn-sm" type="button" id="attendanceHistoryNext">Siguiente</button><button class="btn btn-secondary" type="button" data-bs-dismiss="modal">Cerrar</button></div></div></div></div>
    <script>
    (() => {
        const element=document.getElementById('attendanceChangeHistory'), list=document.getElementById('attendanceChangeHistoryList');
        const previous=document.getElementById('attendanceHistoryPrevious'), next=document.getElementById('attendanceHistoryNext'), pageLabel=document.getElementById('attendanceHistoryPage');
        let worker='', date='', page=1, sequence=0;
        async function load() {
            const request=++sequence; list.textContent='Cargando historial…'; previous.disabled=true; next.disabled=true;
            try {
                const params=new URLSearchParams({worker_id:worker,date,page:String(page)});
                const response=await fetch(<?= json_encode(APP_URL . '/servicios/control_personal/historial_asistencia.php') ?>+'?'+params,{credentials:'same-origin'});
                const data=await response.json(); if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo cargar el historial.');
                if (request!==sequence) return;
                list.replaceChildren();
                if (!data.history_ready) { const alert=document.createElement('div'); alert.className='alert alert-warning'; alert.textContent='El historial completo aún no está instalado. Se muestran las correcciones de marcaciones disponibles.'; list.append(alert); }
                if (!data.items.length) { const empty=document.createElement('p'); empty.className='text-muted mb-0'; empty.textContent='No hay cambios registrados para esta fecha.'; list.append(empty); }
                data.items.forEach(item => {
                    const card=document.createElement('article'); card.className='attendance-history-event';
                    const header=document.createElement('header');
                    const actor=document.createElement('span'); actor.textContent='Modificado por: '+(item.actor || 'No disponible');
                    const time=document.createElement('span'); const parts=(item.created_at || '').split(' '); const d=(parts[0] || '').split('-'); time.textContent=(d.length===3 ? `${d[2]}/${d[1]}/${d[0]}` : parts[0])+' '+(parts[1] || ''); header.append(actor,time);
                    const table=document.createElement('table');
                    const headings=table.createTHead().insertRow();
                    ['Campo modificado','Antes','Después'].forEach(label=>{const th=document.createElement('th');th.scope='col';th.textContent=label;headings.append(th);});
                    const row=table.createTBody().insertRow();
                    [item.field_name || 'Corrección',item.before_value || '—',item.after_value || '—'].forEach(value=>{const cell=document.createElement('td');cell.textContent=value;row.append(cell);});
                    card.append(header,table);
                    list.append(card);
                });
                previous.disabled=page<=1; next.disabled=!data.has_next; pageLabel.textContent='Página '+page;
            } catch (error) { if (request===sequence) list.textContent=error.message || 'No se pudo cargar el historial.'; }
        }
        const workerName=<?= json_encode((string)($worker['full_name'] ?? ''),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        document.querySelectorAll('.report-history-open').forEach(button=>button.addEventListener('click',()=>{worker=button.dataset.worker;date=button.dataset.date;page=1;const d=date.split('-');const displayDate=d.length===3 ? `${d[2]}/${d[1]}/${d[0]}` : date;document.getElementById('attendanceChangeHistoryDate').textContent=[workerName,displayDate].filter(Boolean).join(' · ');bootstrap.Modal.getOrCreateInstance(element).show();load();}));
        previous.addEventListener('click',()=>{if(page>1){page--;load();}}); next.addEventListener('click',()=>{page++;load();});
    })();
    </script>
    <?php endif; ?>

    <script>
    (() => {
        const fields = <?= json_encode($editIndicators['fields'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
        document.querySelectorAll('.attendance-daily-grid tbody tr[data-edit-date]').forEach(row => {
            const saved = fields[row.dataset.editDate] || {};
            let pairs = [];
            try { pairs = JSON.parse(row.dataset.editPairs || '[]'); } catch (_) {}
            const mark = node => node?.classList.add('report-manual-edited');
            (saved[0] || []).forEach(field => {
                if (field === 'project') mark(row.querySelector('.report-daily-project'));
                if (field === 'result') mark(row.querySelector('.report-result-select'));
            });
            Object.entries(saved).forEach(([id, changed]) => {
                if (id === '0') return;
                const pair = pairs.find(item => String(item.entry_mark_id) === id);
                changed.forEach(field => {
                    if (field === 'project') mark(row.querySelector(`.report-segment-project[data-entry-mark-id="${id}"]`) || (pairs.length === 1 ? row.querySelector('.report-daily-project') : null));
                    if (field === 'entry_location' || field === 'exit_location') mark(row.querySelector(`.report-daily-location[data-entry-mark-id="${id}"][data-mark-type="${field === 'entry_location' ? 'entrada' : 'salida'}"]`));
                    if (pair && (field === 'entry_time' || field === 'exit_time')) mark(row.querySelector(`.report-edit-mark-time[data-mark-id="${field === 'entry_time' ? pair.entry_mark_id : pair.exit_mark_id}"]`));
                });
            });
        });
    })();
    </script>

    <?php if ($canJustifyRest): ?>
    <div class="modal fade" id="restJustificationModal" tabindex="-1" aria-labelledby="restJustificationTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content report-rest-justification-modal" id="restJustificationForm" action="<?= APP_URL ?>/servicios/control_personal/guardar_justificante_descanso.php" method="post" enctype="multipart/form-data">
                <div class="modal-header"><div><h2 class="modal-title h5 mb-1" id="restJustificationTitle">Justificar descanso</h2><p class="mb-0 small text-muted" id="restJustificationDate"></p></div><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
                <div class="modal-body">
                    <div class="report-rest-justification-intro"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><strong>El descanso cambiará a DJ</strong><span>El descanso justificado deja de sumar como descanso y no descuenta horas ni días del saldo vigente.</span></div></div>
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="worker_id" id="restJustificationWorkerId"><input type="hidden" name="rest_date" id="restJustificationRestDate">
                    <label class="form-label fw-semibold" for="restJustificationFile">Archivo justificable</label>
                    <input class="form-control" id="restJustificationFile" name="justification_file" type="file" accept="application/pdf,image/jpeg,image/png,image/webp" required>
                    <div class="form-text">PDF, JPG, PNG o WEBP. Máximo 10 MB.</div>
                    <a class="report-rest-current-file d-none" id="restJustificationCurrentFile" target="_blank" rel="noopener"><i class="fa-solid fa-paperclip me-1" aria-hidden="true"></i>Ver archivo actual</a>
                </div>
                <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-success" id="restJustificationSubmit" type="submit"><i class="fa-solid fa-cloud-arrow-up me-2" aria-hidden="true"></i>Guardar justificante</button></div>
            </form>
        </div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const modal = document.getElementById('restJustificationModal');
        const form = document.getElementById('restJustificationForm');
        if (!modal || !form) return;
        const worker = document.getElementById('restJustificationWorkerId');
        const date = document.getElementById('restJustificationRestDate');
        const caption = document.getElementById('restJustificationDate');
        const currentFile = document.getElementById('restJustificationCurrentFile');
        const submit = document.getElementById('restJustificationSubmit');
        modal.addEventListener('show.bs.modal', event => {
            const trigger = event.relatedTarget;
            form.reset();
            worker.value = trigger?.dataset.workerId || '';
            date.value = trigger?.dataset.restDate || '';
            const dateParts = date.value.split('-');
            caption.textContent = dateParts.length === 3 ? `Descanso del ${dateParts[2]}/${dateParts[1]}/${dateParts[0]}` : '';
            const fileUrl = trigger?.dataset.fileUrl || '';
            const fileName = trigger?.dataset.fileName || 'archivo actual';
            currentFile.classList.toggle('d-none', !fileUrl);
            currentFile.href = fileUrl || '#';
            currentFile.lastChild.textContent = `Ver archivo actual: ${fileName}`;
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const file = form.elements.justification_file.files[0];
            if (!file) { Swal.fire('Adjunte un archivo', 'Seleccione un PDF o imagen para justificar el descanso.', 'info'); return; }
            submit.disabled = true;
            try {
                const response = await fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
                const data = await response.json();
                if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el justificante.');
                bootstrap.Modal.getInstance(modal)?.hide();
                await Swal.fire({ icon: 'success', title: 'Descanso justificado', text: data.message, timer: 2200, showConfirmButton: false });
                window.location.reload();
            } catch (error) {
                Swal.fire('No se pudo guardar', error.message || 'Inténtelo nuevamente.', 'warning');
                submit.disabled = false;
            }
        });
    });
    </script>
    <?php endif; ?>

    <?php if ($totalPages > 1): ?>
    <nav class="report-pagination" aria-label="Páginas del detalle diario">
        <span>Mostrando <?= (($currentPage - 1) * $rowsPerPage) + 1 ?>–<?= min($currentPage * $rowsPerPage, $totalRows) ?> de <?= $totalRows ?> registros</span>
        <div class="report-pagination-actions">
            <?php if ($currentPage > 1): ?><a class="btn btn-outline-secondary btn-sm" href="?<?= e($query) ?>&amp;pagina=<?= $currentPage - 1 ?>#detalle-diario">Anterior</a><?php endif; ?>
            <span>Página <?= $currentPage ?> de <?= $totalPages ?></span>
            <?php if ($currentPage < $totalPages): ?><a class="btn btn-outline-secondary btn-sm" href="?<?= e($query) ?>&amp;pagina=<?= $currentPage + 1 ?>#detalle-diario">Siguiente</a><?php endif; ?>
        </div>
    </nav>
    <?php endif; ?>

    <?php if ($trips): ?>
    <div class="individual-report-section-title mt-4"><h3>Desplazamientos laborales</h3><p>Recorridos realizados entre lugares durante la jornada laboral.</p></div>
    <div class="table-responsive">
        <table class="table align-middle individual-report-table">
            <thead><tr><th>Fecha</th><th>Horario</th><th>Inicio</th><th>Fin</th><th>Duración</th><th>Origen</th><th>Destino</th><th>Proyecto</th><th>Estado</th></tr></thead>
            <tbody><?php foreach ($trips as $trip): ?><tr>
                <td><?= e(date('d/m/Y', strtotime($trip['trip_date']))) ?></td>
                <td class="text-nowrap"><?= e($trip['schedule_label']) ?></td>
                <td><?= e(date('H:i', strtotime($trip['started_at']))) ?></td>
                <td><?= $trip['ended_at'] ? e(date('H:i', strtotime($trip['ended_at']))) : '-' ?></td>
                <td class="text-nowrap"><?= e($trip['duration_label']) ?></td>
                <td><?= e($trip['location_name']) ?></td><td><?= e($trip['first_destination']) ?></td><td><?= e($trip['project_name'] ?: (($trip['status'] ?? '') !== 'finalizado' ? 'Pendiente' : '-')) ?><?php if (($trip['completion_type'] ?? '') === 'returned_without_arrival'): ?><small class="d-block text-warning-emphasis mt-1"><strong>Llegada no confirmada:</strong> <?= e($trip['exception_reason'] ?: 'Sin detalle') ?></small><?php endif; ?></td>
                <?php
                    $tripIncident = ($trip['completion_type'] ?? '') === 'returned_without_arrival';
                    $tripRegistered = ($trip['status'] ?? '') === 'registrado';
                    $tripBadgeClass = $tripRegistered || (($trip['status'] ?? '') === 'finalizado' && !$tripIncident) ? 'text-bg-success' : 'text-bg-warning';
                    $tripStatusLabel = $tripRegistered ? 'Registrado' : (($trip['status'] ?? '') !== 'finalizado' ? 'En curso' : ($tripIncident ? 'Regreso con incidencia' : 'Finalizado'));
                ?>
                <td><span class="badge <?= e($tripBadgeClass) ?>"><?= e($tripStatusLabel) ?></span></td>
            </tr><?php endforeach; ?></tbody>
        </table>
    </div>
    <?php endif; ?>

    <?php if ($regimeDays): ?>
    <details class="work-panel report-regime-details mb-3">
        <summary>Régimen laboral 21×7 <span class="report-regime-count"><?= count($regimeDays) ?> fechas</span></summary>
        <div class="report-regime-content">
            <p class="text-muted small mb-3">Las horas extras de entrada y salida no se contabilizan salvo autorización del administrador para cada fecha.</p>
            <?php foreach ($regimeDays as $regimeDate => $regimeDay): ?>
                <div class="d-flex flex-wrap align-items-center gap-3 py-2 border-top regime-overtime-day" data-worker-id="<?= (int) $workerId ?>" data-work-date="<?= e($regimeDate) ?>">
                    <strong><?= e(date('d/m/Y', strtotime($regimeDate))) ?></strong>
                    <?php if (is_admin() && !$reportLocked): ?>
                        <label class="form-check-label"><input class="form-check-input me-1 regime-entry-extra" type="checkbox" <?= !empty($regimeDay['regime_entry_overtime_allowed']) ? 'checked' : '' ?>>Autorizar entrada</label>
                        <label class="form-check-label"><input class="form-check-input me-1 regime-exit-extra" type="checkbox" <?= !empty($regimeDay['regime_exit_overtime_allowed']) ? 'checked' : '' ?>>Autorizar salida</label>
                        <button class="btn btn-sm btn-outline-primary save-regime-extra" type="button">Guardar</button>
                    <?php else: ?>
                        <span class="small">Entrada: <?= !empty($regimeDay['regime_entry_overtime_allowed']) ? 'autorizada' : 'sin autorizar' ?> · Salida: <?= !empty($regimeDay['regime_exit_overtime_allowed']) ? 'autorizada' : 'sin autorizar' ?></span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </details>
    <?php endif; ?>
    <?php if (!$personalView && !$reportLocked): ?>
    <div class="individual-report-bottom">
        <form id="attendanceReportNoteForm" class="report-note-card report-note-card-full">
            <input type="hidden" name="worker_id" value="<?= (int) $worker['id'] ?>"><input type="hidden" name="date_from" value="<?= e($dateFrom) ?>"><input type="hidden" name="date_to" value="<?= e($dateTo) ?>">
            <label for="reportObservation">Observación general del responsable</label>
            <textarea id="reportObservation" name="observation" rows="4" maxlength="3000" placeholder="Registre aclaraciones, incidencias justificadas o comentarios para este reporte."><?= e($note['observation'] ?? '') ?></textarea>
            <div><small><?= $note ? 'Última actualización: ' . e(date('d/m/Y H:i', strtotime($note['updated_at']))) : 'Esta observación aparecerá en el PDF.' ?></small><button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk me-2"></i>Guardar observación</button></div>
        </form>
    </div>
    <?php else: ?>
    <div class="report-note-card report-note-card-full mt-3">
        <label>Observación general del responsable</label>
        <p class="mb-0"><?= nl2br(e($note['observation'] ?? 'Sin observaciones.')) ?></p>
    </div>
    <?php endif; ?>
    <section class="attendance-month-closure" aria-label="Cierre del reporte mensual">
        <div class="attendance-month-closure-heading">
            <h3>Cierre del reporte · <?= e(ucfirst($monthLabel)) ?></h3>
            <p>El administrador y el trabajador confirman por separado. Una corrección administrativa posterior requerirá que ambos vuelvan a cerrar el mes.</p>
        </div>
        <?php if ($closureError): ?>
            <p class="alert alert-warning mb-0">No se pudo consultar el cierre. Instale la actualización SQL del cierre mensual.</p>
        <?php else: ?>
            <div class="attendance-month-closure-cards">
                <div class="attendance-month-closure-card <?= !empty($closure['admin_closed_at']) ? 'is-closed' : '' ?>">
                    <span class="attendance-month-closure-role">Administrador</span>
                    <?php if (!empty($closure['admin_closed_at'])): ?>
                        <strong><i class="fa-solid fa-circle-check"></i> Cerrado por el administrador</strong>
                        <small><?= e($closure['admin_name'] ?: 'Administrador') ?> · <?= e(date('d/m/Y H:i', strtotime($closure['admin_closed_at']))) ?></small>
                    <?php elseif (is_admin()): ?>
                        <button class="btn btn-primary js-close-attendance-month" type="button" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>" data-role="administrador">Cerrar como administrador</button>
                    <?php else: ?>
                        <button class="btn btn-outline-secondary" type="button" disabled aria-label="Solo el administrador puede cerrar esta parte">Pendiente: cierre del administrador</button>
                    <?php endif; ?>
                </div>
                <div class="attendance-month-closure-card <?= !empty($closure['staff_closed_at']) ? 'is-closed' : '' ?>">
                    <span class="attendance-month-closure-role">Trabajador</span>
                    <?php if (!empty($closure['staff_closed_at'])): ?>
                        <strong><i class="fa-solid fa-circle-check"></i> Cerrado por el trabajador</strong>
                        <small><?= e($closure['staff_name'] ?: 'Trabajador') ?> · <?= e(date('d/m/Y H:i', strtotime($closure['staff_closed_at']))) ?></small>
                    <?php elseif ($personalView): ?>
                        <button class="btn btn-primary js-close-attendance-month" type="button" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>" data-role="trabajador">Cerrar como trabajador</button>
                    <?php else: ?>
                        <button class="btn btn-outline-secondary" type="button" disabled aria-label="Solo el trabajador puede cerrar esta parte">Pendiente: cierre del trabajador</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($reportLocked && $reopenSchemaAvailable): ?>
                <div class="alert alert-info mt-3 mb-0">
                    <?php if (($reopenRequest['status'] ?? '') === 'pending'): ?>
                        <strong>Reapertura solicitada por <?= e((string) ($reopenRequest['requested_by'] ?: 'el administrador')) ?>.</strong>
                        <span>Motivo: <?= e((string) $reopenRequest['reason']) ?>. El reporte permanece cerrado hasta que el trabajador acepte.</span>
                        <?php if ($personalView): ?><button class="btn btn-primary btn-sm ms-2 js-reopen-attendance-month" type="button" data-action="approve" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>">Aceptar reapertura</button><?php endif; ?>
                    <?php elseif (is_admin()): ?>
                        <span>Si ambas partes desean revisar este mes, solicite su reapertura al trabajador.</span>
                        <button class="btn btn-outline-primary btn-sm ms-2 js-reopen-attendance-month" type="button" data-action="request" data-worker-id="<?= (int) $workerId ?>" data-month="<?= e($month) ?>">Solicitar reapertura</button>
                    <?php else: ?>
                        <span>El administrador puede iniciar una solicitud de reapertura de este mes.</span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if (!$reportLocked && ($reopenRequest['status'] ?? '') === 'approved'): ?><p class="alert alert-info mt-3 mb-0">Reporte reabierto por acuerdo del administrador y el trabajador. Revise los cambios y vuelva a cerrarlo cuando corresponda.</p><?php endif; ?>
            <?php if ($lastRevision): ?><p class="alert alert-warning mt-3 mb-0"><i class="fa-solid fa-clock-rotate-left me-1"></i> Este reporte se corrigió después de un cierre el <?= e(date('d/m/Y H:i', strtotime((string) $lastRevision['created_at']))) ?> por <?= e((string) ($lastRevision['corrected_by'] ?: 'un administrador')) ?>. <?= $reportLocked ? 'Ambas partes ya confirmaron la versión actual.' : 'La versión actual requiere un nuevo cierre de ambas partes.' ?></p><?php endif; ?>
            <?php if ($reportLocked): ?><p class="attendance-month-closure-complete"><i class="fa-solid fa-lock"></i> Reporte cerrado por ambas partes. Las correcciones administrativas reabrirán el mes y quedarán auditadas.</p><?php endif; ?>
        <?php endif; ?>
    </section>
</section>
<?php if ($canBuyHours): ?>
<div class="modal fade" id="attendanceBuyHoursModal" tabindex="-1" aria-labelledby="attendanceBuyHoursTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5" id="attendanceBuyHoursTitle">Comprar horas</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <form id="attendanceBuyHoursForm">
            <div class="modal-body">
                <input type="hidden" name="worker_id" value="<?= (int) $workerId ?>">
                <input type="hidden" name="report_month" value="<?= e($month) ?>">
                <input type="hidden" name="purchase_id" value="">
                <p class="mb-2"><strong><?= e((string) $worker['full_name']) ?></strong></p>
                <p class="small text-muted" id="attendancePurchaseBalanceHint" data-current="<?= e(attendance_report_hours_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?>">Saldo vigente: <?= e(attendance_report_hours_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?>. Las horas compradas se descontarán de este saldo.</p>
                <input type="hidden" id="attendancePurchaseCurrentMinutes" value="<?= (int) ($monthlyHours['closing_minutes'] ?? 0) ?>">
                <div class="row g-2"><div class="col-sm-6"><label class="form-label" for="attendancePurchaseDate" id="attendancePurchaseDateLabel">Fecha de compra o programación</label><input class="form-control" id="attendancePurchaseDate" name="purchase_date" type="date" min="<?= e($dateFrom) ?>" max="<?= e($dateTo) ?>" value="<?= e(min($dateTo, date('Y-m-d'))) ?>" required></div><div class="col-sm-6 d-none" id="attendancePurchaseEndWrap"><label class="form-label" for="attendancePurchaseEnd">Fecha fin</label><input class="form-control" id="attendancePurchaseEnd" name="purchase_end_date" type="date"></div></div>
                <div class="row g-2 mt-1"><div class="col-sm-4"><label class="form-label" for="attendancePurchaseUnit">Comprar por</label><select class="form-select" id="attendancePurchaseUnit" name="purchase_unit"><option value="hour">Horas</option><option value="day">Días</option></select></div><div class="col-sm-4"><label class="form-label" for="attendancePurchaseQuantity" id="attendancePurchaseQuantityLabel">Horas (decimal)</label><input class="form-control" id="attendancePurchaseQuantity" name="quantity_decimal" type="number" min="0.01" max="9999.99" step="0.01" inputmode="decimal" placeholder="22.27" required></div><div class="col-sm-4"><label class="form-label" for="attendancePurchaseRate" id="attendancePurchaseRateLabel">Precio por hora (S/)</label><input class="form-control" id="attendancePurchaseRate" name="hourly_rate" type="number" min="0.01" max="999999.99" step="0.01" inputmode="decimal" placeholder="15.00" required></div></div>
                <p class="form-text mb-0 mt-2" id="attendancePurchaseUnitHint">El importe se calcula por horas y las horas compradas se descuentan del saldo vigente.</p>
                <div class="small mt-2" id="attendancePurchaseImpact" aria-live="polite"></div>
                <div class="attendance-purchase-total mt-3"><span>Total a pagar</span><strong id="attendancePurchaseTotal">S/ 0.00</strong></div>
            </div>
            <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" id="attendancePurchaseSubmit">Guardar compra</button></div>
        </form>
    </div></div>
</div>
<?php endif; ?>
<?php if ($canBuyHours): ?>
<div class="modal fade" id="attendancePurchaseScheduleModal" tabindex="-1" aria-labelledby="attendancePurchaseScheduleTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="attendancePurchaseScheduleTitle">Compras programadas</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><p class="text-muted small">Se aplican en la fecha programada. Antes de esa fecha no reducen el saldo de horas ni de días.</p><?php if ($scheduledPurchases): ?><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Cantidad</th><th>Total</th><th class="text-end">Acciones</th></tr></thead><tbody><?php foreach ($scheduledPurchases as $purchase): ?><?php $scheduledDay = (string) ($purchase['purchase_unit'] ?? 'hour') === 'day'; $scheduledQuantity = (float) ($purchase['quantity_decimal'] ?? $purchase['hours_decimal']); ?><tr><td><?= e(date('d/m/Y', strtotime((string) $purchase['purchase_date']))) ?><?php if (!empty($purchase['purchase_end_date'])): ?><br><small class="text-muted">al <?= e(date('d/m/Y', strtotime((string) $purchase['purchase_end_date']))) ?></small><?php endif; ?></td><td><?= e(number_format($scheduledQuantity, 2, '.', '')) ?> <?= $scheduledDay ? 'día(s)' : 'h' ?></td><td>S/ <?= e(number_format((float) $purchase['total_amount'], 2, '.', ',')) ?></td><td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary edit-hour-purchase" type="button" data-bs-dismiss="modal" data-bs-toggle="modal" data-bs-target="#attendanceBuyHoursModal" data-id="<?= (int) $purchase['id'] ?>" data-date="<?= e((string) $purchase['purchase_date']) ?>" data-end="<?= e((string) ($purchase['purchase_end_date'] ?? '')) ?>" data-unit="<?= e((string) ($purchase['purchase_unit'] ?? 'hour')) ?>" data-quantity="<?= e((string) $scheduledQuantity) ?>" data-rate="<?= e((string) $purchase['hourly_rate']) ?>" title="Editar programación" aria-label="Editar programación"><i class="fa-solid fa-pen"></i></button> <button class="btn btn-sm btn-outline-danger delete-hour-purchase" type="button" data-id="<?= (int) $purchase['id'] ?>" data-hours="<?= e((string) $purchase['hours_decimal']) ?>" title="Eliminar programación" aria-label="Eliminar programación"><i class="fa-solid fa-trash"></i></button></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="text-center text-muted py-4">No hay compras programadas para fechas futuras en este mes.</div><?php endif; ?></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal" data-bs-toggle="modal" data-bs-target="#attendanceBuyHoursModal"><i class="fa-solid fa-plus me-1"></i>Nueva programación</button></div></div></div></div>
<?php endif; ?>
<?php if ($canDiscountHours): ?>
<div class="modal fade" id="attendanceDiscountScheduleModal" tabindex="-1" aria-labelledby="attendanceDiscountScheduleTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="attendanceDiscountScheduleTitle">Descuentos programados</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><p class="text-muted small">Se aplican en la fecha programada. Antes de esa fecha no suman horas ni días al saldo vigente.</p><?php if ($scheduledDiscounts): ?><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Fecha</th><th>Cantidad</th><th>Total</th><th class="text-end">Acciones</th></tr></thead><tbody><?php foreach ($scheduledDiscounts as $discount): ?><?php $scheduledDiscountDay = (string) ($discount['discount_unit'] ?? 'hour') === 'day'; $scheduledDiscountQuantity = (float) ($discount['quantity_decimal'] ?? $discount['hours_decimal']); ?><tr><td><?= e(date('d/m/Y', strtotime((string) $discount['discount_date']))) ?></td><td><?= e(number_format($scheduledDiscountQuantity, 2, '.', '')) ?> <?= $scheduledDiscountDay ? 'día(s)' : 'h' ?></td><td>S/ <?= e(number_format((float) $discount['total_amount'], 2, '.', ',')) ?></td><td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-primary edit-hour-discount" type="button" data-bs-dismiss="modal" data-bs-toggle="modal" data-bs-target="#attendanceDiscountModal" data-id="<?= (int) $discount['id'] ?>" data-date="<?= e((string) $discount['discount_date']) ?>" data-unit="<?= e((string) ($discount['discount_unit'] ?? 'hour')) ?>" data-quantity="<?= e((string) $scheduledDiscountQuantity) ?>" data-rate="<?= e((string) $discount['hourly_rate']) ?>" title="Editar programación" aria-label="Editar programación"><i class="fa-solid fa-pen"></i></button> <button class="btn btn-sm btn-outline-danger delete-hour-discount" type="button" data-id="<?= (int) $discount['id'] ?>" title="Eliminar programación" aria-label="Eliminar programación"><i class="fa-solid fa-trash"></i></button></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><div class="text-center text-muted py-4">No hay descuentos programados para fechas futuras en este mes.</div><?php endif; ?></div><div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal" data-bs-toggle="modal" data-bs-target="#attendanceDiscountModal"><i class="fa-solid fa-plus me-1"></i>Nueva programación</button></div></div></div></div>
<div class="modal fade" id="attendanceDiscountModal" tabindex="-1" aria-labelledby="attendanceDiscountTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5" id="attendanceDiscountTitle">Nuevo descuento</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <form id="attendanceDiscountForm"><div class="modal-body">
            <input type="hidden" name="worker_id" value="<?= (int) $workerId ?>"><input type="hidden" name="report_month" value="<?= e($month) ?>"><input type="hidden" name="discount_id" value="">
            <p class="mb-2"><strong><?= e((string) $worker['full_name']) ?></strong></p>
            <p class="small text-muted" id="attendanceDiscountBalanceHint" data-current="<?= e(attendance_report_hours_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?>">Horas extras vigentes: <?= e(attendance_report_hours_label((int) ($monthlyHours['closing_minutes'] ?? 0))) ?>.</p>
            <label class="form-label" for="attendanceDiscountDate">Fecha de descuento o programación</label><input class="form-control" id="attendanceDiscountDate" name="discount_date" type="date" min="<?= e($dateFrom) ?>" max="<?= e($dateTo) ?>" value="<?= e(min($dateTo, date('Y-m-d'))) ?>" required>
            <div class="row g-2 mt-1"><div class="col-sm-4"><label class="form-label" for="attendanceDiscountUnit">Descontar por</label><select class="form-select" id="attendanceDiscountUnit" name="discount_unit"><option value="hour">Horas</option><option value="day"<?= $discountDaysAvailable ? '' : ' disabled' ?>>Días</option></select></div><div class="col-sm-4"><label class="form-label" for="attendanceDiscountQuantity" id="attendanceDiscountQuantityLabel">Cantidad de horas</label><input class="form-control" id="attendanceDiscountQuantity" name="quantity_decimal" type="number" min="0.01" max="9999.99" step="0.01" inputmode="decimal" placeholder="10.00" required></div><div class="col-sm-4"><label class="form-label" for="attendanceDiscountRate" id="attendanceDiscountRateLabel">Monto de la hora (S/)</label><input class="form-control" id="attendanceDiscountRate" name="hourly_rate" type="number" min="0.01" max="999999.99" step="0.01" inputmode="decimal" placeholder="15.00" required></div></div>
            <p class="form-text mb-0 mt-2" id="attendanceDiscountUnitHint">El importe se calcula por horas y se sumará el equivalente al saldo vigente.</p>
            <div class="attendance-purchase-total mt-3"><span>Monto a descontar</span><strong id="attendanceDiscountTotal">S/ 0.00</strong></div>
        </div><div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit" id="attendanceDiscountSubmit">Guardar descuento</button></div></form>
    </div></div>
</div>
<?php endif; ?>
<?php if ($canEditHemp): ?>
<div class="modal fade" id="attendanceHempModal" tabindex="-1" aria-labelledby="attendanceHempModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h2 class="modal-title h5" id="attendanceHempModalTitle">Ajustar HEMP de octubre de 2026</h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <form id="attendanceHempForm">
            <div class="modal-body">
                <input type="hidden" name="worker_id" value="<?= (int) $workerId ?>"><input type="hidden" name="month" value="2026-10">
                <p class="text-muted small">Corrige solo el saldo inicial de octubre. Las horas extras vigentes y los saldos de los meses siguientes se recalcularán automáticamente; septiembre y las marcaciones no cambian.</p>
                <div class="row g-2"><div class="col-6"><label class="form-label" for="hempHours">Horas</label><input class="form-control" type="number" id="hempHours" name="hours" min="0" max="9999" step="1" value="<?= intdiv(max(0, (int) ($monthlyHours['opening_minutes'] ?? 0)), 60) ?>" required></div><div class="col-6"><label class="form-label" for="hempMinutes">Minutos</label><input class="form-control" type="number" id="hempMinutes" name="minutes" min="0" max="59" step="1" value="<?= max(0, (int) ($monthlyHours['opening_minutes'] ?? 0)) % 60 ?>" required></div></div>
                <label class="form-label mt-3" for="hempDays">Días (8 h 30 min por día)</label><input class="form-control" type="number" id="hempDays" min="0" max="1176.4" step="0.1" value="<?= e(number_format(((int) ($monthlyHours['opening_minutes'] ?? 0)) / 510, 1, '.', '')) ?>"><div class="form-text">Al editar los días, se convertirán a horas y minutos; el saldo se guarda con precisión de minutos.</div>
                <label class="form-label mt-3" for="hempReason">Motivo del ajuste</label><textarea class="form-control" id="hempReason" name="reason" maxlength="500" rows="3" required placeholder="Explique por qué se corrige el saldo inicial"></textarea>
                <?php if ($hempAdjustment): ?><p class="small text-muted mt-2 mb-0">Último ajuste: <?= e((string) ($hempAdjustment['adjusted_by'] ?? 'Administrador')) ?> · <?= e(date('d/m/Y H:i', strtotime((string) $hempAdjustment['adjusted_at']))) ?></p><?php endif; ?>
            </div>
            <div class="modal-footer"><button class="btn btn-outline-secondary" type="button" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Guardar ajuste</button></div>
        </form>
    </div></div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php if ($canEditDailyProject): ?>
<div id="reportResultMenu" class="report-result-menu" role="group" aria-label="Cambiar estado de asistencia" hidden>
    <div data-result-panel="main">
        <small class="report-result-current" data-current-status></small>
        <button type="button" data-result="puntual">Asistió sin incidencias</button>
        <button type="button" data-result="tardanza">Asistió con tardanza</button>
        <button type="button" data-result-next="absence">Faltó <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
    </div>
    <div data-result-panel="absence" hidden>
        <button type="button" class="report-result-back" data-result-next="main"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Estado de asistencia</button>
        <button type="button" data-result="falta">Registrar falta</button>
        <button type="button" data-calendar-type="vacation">Vacaciones</button>
        <button type="button" data-calendar-type="holiday">Feriado</button>
        <button type="button" data-calendar-type="non_working">No laborable</button>
        <button type="button" data-result-next="rest">Descanso <i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
    </div>
    <div data-result-panel="rest" hidden>
        <button type="button" class="report-result-back" data-result-next="absence"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Descanso</button>
        <button type="button" data-calendar-type="rest" data-rest-kind="hours">A cuenta de horas</button>
        <button type="button" data-calendar-type="rest" data-rest-kind="regime">Régimen laboral</button>
    </div>
</div>
<div class="modal fade" id="reportCalendarCorrectionModal" tabindex="-1" aria-labelledby="reportCalendarCorrectionTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="reportCalendarCorrectionForm">
        <div class="modal-header">
            <div><h2 class="modal-title fs-5" id="reportCalendarCorrectionTitle"></h2><small class="text-muted" id="reportCalendarCorrectionDate"></small></div>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>
        <div class="modal-body">
            <input type="hidden" name="source" value="report">
            <input type="hidden" name="worker_id">
            <input type="hidden" name="mark_date">
            <input type="hidden" name="calendar_event_type">
            <input type="hidden" name="rest_kind">
            <div class="form-check form-switch mb-3" id="reportCalendarDoubleGroup" hidden>
                <input type="checkbox" class="form-check-input" role="switch" id="reportCalendarDouble" checked>
                <label for="reportCalendarDouble" class="form-check-label">Duplicar horas</label>
            </div>
            <label class="form-label" for="reportCalendarReason">Observación</label>
            <textarea class="form-control" id="reportCalendarReason" name="reason" rows="3" maxlength="500" required></textarea>
            <div class="text-danger small mt-2" data-calendar-error role="alert" hidden></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
            <button type="submit" class="btn btn-primary">Guardar cambios</button>
        </div>
    </form></div>
</div>
<div class="modal fade" id="reportNewAttendanceModal" tabindex="-1" aria-labelledby="reportNewAttendanceTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="reportNewAttendanceForm">
        <div class="modal-header"><div><h2 class="modal-title fs-5" id="reportNewAttendanceTitle">Registrar asistencia</h2><small class="text-muted" id="reportNewAttendanceDate"></small></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
        <div class="modal-body">
            <p class="small text-muted">Ingrese las horas y los lugares reales de esta jornada.</p>
            <input type="hidden" name="worker_id"><input type="hidden" name="mark_date"><input type="hidden" name="attendance_result"><input type="hidden" name="reason" value="Registro desde reporte de asistencia">
            <div class="row g-3">
                <div class="col-sm-6"><label class="form-label" for="reportNewEntry">Entrada</label><input class="form-control" type="time" id="reportNewEntry" name="entry_time" required></div>
                <div class="col-sm-6"><label class="form-label" for="reportNewExit">Salida</label><input class="form-control" type="time" id="reportNewExit" name="exit_time"></div>
                <div class="col-sm-6"><label class="form-label" for="reportNewEntryLocation">Lugar de entrada</label><select class="form-select" id="reportNewEntryLocation" name="entry_location_id" required><option value="">Seleccione un lugar</option><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-sm-6"><label class="form-label" for="reportNewExitLocation">Lugar de salida</label><select class="form-select" id="reportNewExitLocation" name="exit_location_id"><option value="">Seleccione un lugar</option><?php foreach ($dailyLocationOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-sm-6"><label class="form-label" for="reportNewExitDate">Día de salida</label><select class="form-select" id="reportNewExitDate" name="exit_day_offset"><option value="0">Mismo día</option><option value="1">Día siguiente</option></select></div>
                <div class="col-sm-6"><label class="form-label" for="reportNewProject">Proyecto</label><select class="form-select" id="reportNewProject" name="project_id"><option value="">Sin proyecto</option><?php foreach ($dailyProjectOptions as $option): ?><option value="<?= (int) $option['id'] ?>"><?= e($option['name']) ?></option><?php endforeach; ?></select></div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">Guardar asistencia</button></div>
    </form></div>
</div>
<?php endif; ?>
<?php if ($worker): ?>
<?php
$calculationMinutes = (int) ($monthlyHours['closing_minutes'] ?? 0);
$calculationWholeHours = intdiv($calculationMinutes, 60);
$calculationRemainingMinutes = $calculationMinutes % 60;
$calculationNumber = static fn(float $value): string => rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
?>
<div class="modal fade" id="attendanceDaysCalculationModal" tabindex="-1" aria-labelledby="attendanceDaysCalculationTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="attendanceDaysCalculationTitle">¿Cómo se calculan los días?</h2>
                <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p>Tu saldo en este reporte es <strong><?= e(attendance_report_hours_label($calculationMinutes)) ?></strong>.</p>
                <ol class="attendance-days-calculation">
                    <li><strong>Base: un día de lunes a viernes.</strong><div>8 h 30 min = <b>8.5 horas</b> (30 ÷ 60 = 0.5).</div></li>
                    <li><strong>Convierte los minutos a horas.</strong><div><?= $calculationRemainingMinutes ?> ÷ 60 = <b><?= e($calculationNumber($calculationRemainingMinutes / 60)) ?> horas</b>.</div></li>
                    <li><strong>Suma las horas completas.</strong><div><?= $calculationWholeHours ?> + <?= $calculationRemainingMinutes < 0 ? '(' : '' ?><?= e($calculationNumber($calculationRemainingMinutes / 60)) ?><?= $calculationRemainingMinutes < 0 ? ')' : '' ?> = <b><?= e($calculationNumber($calculationMinutes / 60)) ?> horas</b>.</div></li>
                    <li><strong>Divide entre lo que dura un día.</strong><div><?= e($calculationNumber($calculationMinutes / 60)) ?> ÷ 8.5 = <b><?= e($calculationNumber($calculationMinutes / 510)) ?> días</b> (aproximadamente).</div></li>
                    <li><strong>Redondea a un decimal.</strong><div>Resultado: <b><?= e(attendance_report_days_label($calculationMinutes)) ?></b>.</div></li>
                </ol>
                <div class="alert alert-info small mb-0"><strong>Horas extras vigentes</strong> = HEMP (saldo anterior) + horas extras del mes (incluye Días Extra) − horas canjeadas − horas compradas + horas descontadas.</div>
                <?php if ($calculationMinutes < 0): ?><p class="small text-danger mt-2 mb-0">El signo negativo indica que el saldo está por debajo de cero.</p><?php endif; ?>
            </div>
            <div class="modal-footer"><button class="btn btn-primary" type="button" data-bs-dismiss="modal">Entendido</button></div>
        </div>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
