<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = db();
$token = 'SALDO_ARRASTRE_' . bin2hex(random_bytes(5));
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException($message);
    $checks++;
};
$previousUser = $_SESSION['user'] ?? null;
$previousGet = $_GET;
$workerId = 0;
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token . ' Prueba', 'DNI', $token]);
    $workerId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token]);
    $locationId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token]);
    $scheduleId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,valid_from,valid_until)
        VALUES(?,?,?,\'2026-11-01\',\'2027-02-28\')')->execute([$workerId, $locationId, $scheduleId]);
    $assignmentId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token . ' sin viático']);
    $noPerDiemId = (int) $pdo->lastInsertId();
    $mark = $pdo->prepare('INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,
        project_id,mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,distance_meters)
        VALUES(?,?,?,?,?,\'entrada\',?,\'08:00:00\',?,0,0,5,0)');
    foreach (['2026-11-29','2026-11-30'] as $date) {
        $mark->execute([$assignmentId,$workerId,$locationId,$scheduleId,$noPerDiemId,
            $date,$date . ' 08:00:00']);
    }
    $pdo->prepare('INSERT INTO finance_personal_monthly_balances(worker_id,balance_month,opening_balance)
        VALUES(?,\'2026-11-01\',200.00)')->execute([$workerId]);
    $pdo->prepare('INSERT INTO finance_personal_monthly_balances(worker_id,balance_month,opening_balance)
        VALUES(?,\'2026-10-01\',500.00)')->execute([$workerId]);
    $pdo->prepare('INSERT INTO finance_personal_per_diem_edits(worker_id,mark_date,deposit_adjustment)
        VALUES(?,\'2026-10-01\',50.00)')->execute([$workerId]);
    $savePerDiem = $pdo->prepare('INSERT INTO finance_personal_per_diem_edits(worker_id,mark_date,amount_override,observations)
        VALUES(?,?,?,\'\')');
    $savePerDiem->execute([$workerId, '2026-11-29', 2284.78]);
    foreach (['2026-12-01', '2026-12-02'] as $date) {
        $savePerDiem->execute([$workerId, $date, 20]);
    }

    $_SESSION['user'] = ['id'=>0,'role'=>'Administrador','name'=>'Prueba ficticia','email'=>'prueba@example.invalid'];
    $_GET = ['trabajador_id'=>$workerId,'periodo'=>'mes','mes'=>'2026-12'];
    ob_start();
    include __DIR__ . '/../modulos/finanzas/gastos_personal.php';
    $screen = (string) ob_get_clean();

    $check(array_keys($displayDays) === ['2026-12-02', '2026-12-01']
        && $displayDays['2026-12-01'] === null && $displayDays['2026-12-02'] === null,
        'Los días 1 y 2 deben mostrarse sin marcaciones y sin duplicarse.');
    $check(personal_expense_initial_days('2026-11-02', '2026-12-01') === ['2026-11-02', '2026-12-01'],
        'Un rango de fechas debe incluir solo los días iniciales comprendidos en él.');

    $check(personal_per_diem('ENEL - ORYGEN', '2026-12-02') === 20
        && personal_per_diem('ENEL - ORYGEN', '2026-12-03') === null,
        'El viático histórico de ENEL se conserva; las fechas nuevas son manuales.');

    $check($openingBalance === '-2084.78' && str_contains($screen, 'S/ -2,084.78'),
        'Diciembre debe mostrar el cierre de noviembre como saldo inicial.');
    $check(($remainingByDate['2026-12-01'] ?? null) === -210478
        && ($remainingByDate['2026-12-02'] ?? null) === -212478,
        'Los dos viáticos manuales sin marcación deben conservar los 78 céntimos del saldo anterior.');
    $check(str_contains($screen, 'S/ -2,104.78') && str_contains($screen, 'S/ -2,124.78'),
        'Las cifras de la pantalla coinciden con los cálculos diarios.');

    $ledger = personal_balance_ledger($workerId,
        ['2026-11-30','2026-12-01','2026-12-02'], ['2027-01','2027-02']);
    $check(($ledger['daily']['2026-11-30'] ?? null) === -208478,
        'Noviembre debe cerrar con S/ -2,084.78, aun si el último día no tiene gasto.');
    $check(($ledger['openings']['2026-12'] ?? null) === -208478
        && ($ledger['openings']['2027-01'] ?? null) === -212478
        && ($ledger['openings']['2027-02'] ?? null) === -212478,
        'El saldo debe continuar por meses sin actividad y cruzar de año.');
    $firstDays = personal_balance_ledger($workerId, ['2026-11-01','2026-11-02']);
    $check($firstDays['daily']['2026-11-01'] === 20000 && $firstDays['daily']['2026-11-02'] === 20000,
        'El saldo inicial debe verse desde el día 1, incluso sin movimientos ni ediciones.');
    $emptyJanuary = personal_balance_ledger($workerId, ['2027-01-01','2027-01-02']);
    $check($emptyJanuary['daily']['2027-01-01'] === -212478 && $emptyJanuary['daily']['2027-01-02'] === -212478,
        'Los días vacíos muestran también el saldo negativo arrastrado sin alterar el cierre.');
    $crossReset = personal_balance_ledger($workerId, ['2026-10-01','2026-11-29'], ['2026-11','2026-12']);
    $check($crossReset['daily']['2026-10-01'] === 55000
        && $crossReset['openings']['2026-11'] === 20000
        && $crossReset['openings']['2026-12'] === -208478,
        'Octubre conserva su saldo propio; noviembre usa su inicial manual incluso en una consulta cruzada.');
    $changeInitial = $pdo->prepare("UPDATE finance_personal_monthly_balances SET opening_balance=? WHERE worker_id=? AND balance_month='2026-11-01'");
    $changeInitial->execute([300, $workerId]);
    $changed = personal_balance_ledger($workerId, ['2026-11-29','2026-12-02'], ['2027-01']);
    $check($changed['daily']['2026-11-29'] === -198478
        && $changed['openings']['2026-12'] === -198478
        && $changed['openings']['2027-01'] === -202478,
        'Cambiar el inicial de noviembre actualiza sus registros y el arrastre de diciembre y enero.');
    $changeInitial->execute([200, $workerId]);

    $pdo->prepare('INSERT INTO finance_personal_deposits(deposit_date,creditor,amount,payment_method,worker_id)
        VALUES(\'2026-12-03\',?,30.00,\'Transferencia\',?)')
        ->execute([$token . ' Prueba', $workerId]);
    $withDeposit = personal_balance_ledger($workerId, ['2026-12-03'], ['2027-01']);
    $check(($withDeposit['daily']['2026-12-03'] ?? null) === -209478
        && ($withDeposit['openings']['2027-01'] ?? null) === -209478,
        'Un depósito aumenta el saldo y el nuevo cierre pasa a enero.');

    $pdo->prepare('INSERT INTO finance_personal_monthly_balances(worker_id,balance_month,opening_balance)
        VALUES(?,\'2027-01-01\',-10.00)')->execute([$workerId]);
    $override = personal_balance_ledger($workerId, [], ['2027-01','2027-02']);
    $check(($override['openings']['2027-01'] ?? null) === -1000
        && ($override['openings']['2027-02'] ?? null) === -1000,
        'Un saldo inicial manual negativo debe reemplazar el arrastre desde ese mes.');

    $pdo->prepare("DELETE FROM finance_personal_monthly_balances WHERE worker_id=? AND balance_month='2026-11-01'")
        ->execute([$workerId]);
    $withoutAnchor = personal_balance_ledger($workerId, ['2026-12-01']);
    $check(($withoutAnchor['openings']['2026-12'] ?? null) === -228478
        && ($withoutAnchor['daily']['2026-12-01'] ?? null) === -230478,
        'Sin saldo inicial guardado, los movimientos anteriores también se arrastran.');
    $withoutNovember = personal_balance_ledger($workerId, ['2026-10-01','2026-11-29'], ['2026-11','2026-12']);
    $check($withoutNovember['openings']['2026-11'] === null
        && $withoutNovember['daily']['2026-11-29'] === -228478
        && $withoutNovember['openings']['2026-12'] === -228478,
        'Sin inicial de noviembre no se recupera octubre: los movimientos de noviembre parten de cero.');
    $emptyUnregistered = personal_balance_ledger($workerId, ['2026-11-01']);
    $check(!isset($emptyUnregistered['daily']['2026-11-01']) && $emptyUnregistered['openings']['2026-11'] === null,
        'Una fila vacía no crea un saldo cero si todavía no existe inicial ni movimiento.');
    $projectStmt = $pdo->prepare('SELECT id FROM attendance_projects WHERE name=? LIMIT 1');
    $projectStmt->execute(['SHOUGANG - BEIJING']);
    $perDiemProject = (int) $projectStmt->fetchColumn();
    if (!$perDiemProject) {
        $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute(['SHOUGANG - BEIJING']);
        $perDiemProject = (int) $pdo->lastInsertId();
    }
    $pdo->prepare("INSERT INTO attendance_daily_project_overrides(worker_id,work_date,project_id) VALUES(?,'2026-11-30',?)")
        ->execute([$workerId, $perDiemProject]);
    $adjustedProject = personal_balance_ledger($workerId, ['2026-11-29','2026-11-30'], ['2026-12']);
    $check($adjustedProject['daily']['2026-11-29'] === $withoutNovember['daily']['2026-11-29']
        && $adjustedProject['openings']['2026-12'] === $withoutNovember['openings']['2026-12'] - 4000,
        'El proyecto corregido afecta el viático de su fecha y el saldo posterior, sin alterar el día anterior.');
    $entryStmt = $pdo->prepare("SELECT id FROM attendance_marks WHERE worker_id=? AND mark_date='2026-11-30' AND mark_type='entrada' LIMIT 1");
    $entryStmt->execute([$workerId]);
    $entryId = (int) $entryStmt->fetchColumn();
    $pdo->prepare("INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,distance_meters) VALUES(?,?,?,?,?,'salida','2026-11-30','12:00:00','2026-12-03 12:00:00',0,0,5,0)")
        ->execute([$assignmentId,$workerId,$locationId,$scheduleId,$noPerDiemId]);
    $exitId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO attendance_work_segments(entry_mark_id,worker_id,work_date,capture_mode,exit_mark_id) VALUES(?,?,'2026-11-30','legacy',?)")
        ->execute([$entryId,$workerId,$exitId]);
    $beforeContinuation = personal_balance_ledger($workerId, ['2026-12-02']);
    $pdo->prepare("INSERT INTO attendance_daily_project_overrides(worker_id,work_date,project_id) VALUES(?,'2026-12-02',?)")
        ->execute([$workerId,$perDiemProject]);
    $continuations = personal_continuation_per_diem_days($workerId, '2026-12-01', '2026-12-31',
        personal_daily_project_names($workerId, '2026-12-01', '2026-12-31'));
    $check(($continuations['2026-12-02'] ?? '') === 'SHOUGANG - BEIJING',
        'Una continuidad con proyecto diario debe generar viático aunque no tenga nueva marcación.');
    $continuedLedger = personal_balance_ledger($workerId, ['2026-12-02']);
    $check(($continuedLedger['daily']['2026-12-02'] ?? null) === $beforeContinuation['daily']['2026-12-02'],
        'Un viático manual conserva prioridad sobre el cálculo automático de la continuidad.');
    $pdo->prepare("UPDATE finance_personal_per_diem_edits SET amount_override=NULL WHERE worker_id=? AND mark_date='2026-12-02'")->execute([$workerId]);
    $automaticLedger = personal_balance_ledger($workerId, ['2026-12-02']);
    $check(($automaticLedger['daily']['2026-12-02'] ?? null) === $beforeContinuation['daily']['2026-12-02'] - 2000,
        'Sin viático manual, la continuidad aplica una vez el importe automático de S/ 40 en lugar de S/ 20.');
} finally {
    if (ob_get_level() > 0) ob_end_clean();
    $pdo->rollBack();
    $_GET = $previousGet;
    if ($previousUser === null) unset($_SESSION['user']); else $_SESSION['user'] = $previousUser;
}
$stmt = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE id=?');
$stmt->execute([$workerId]);
$check((int) $stmt->fetchColumn() === 0, 'No deben quedar trabajadores ficticios.');
echo "Arrastre de saldos: {$checks} verificaciones correctas; datos ficticios revertidos.\n";
