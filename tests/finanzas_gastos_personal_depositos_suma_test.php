<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

$pdo = db();
$token = 'SUMA_DEPOSITOS_' . bin2hex(random_bytes(5));
$previousUser = $_SESSION['user'] ?? null;
$previousGet = $_GET;
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $workerId = (int) $pdo->lastInsertId();
    $deposit = $pdo->prepare('INSERT INTO finance_personal_deposits(deposit_date,creditor,amount,payment_method,worker_id) VALUES(?,?,?,?,?)');
    $deposit->execute(['2026-12-01', $token, '100.00', 'Transferencia', $workerId]);
    $deposit->execute(['2026-12-01', $token, '50.00', 'Transferencia', $workerId]);
    $pdo->prepare('INSERT INTO finance_personal_per_diem_edits(worker_id,mark_date,deposit_adjustment,observations) VALUES(?,?,?,\'\')')
        ->execute([$workerId, '2026-12-01', '25.00']);
    $_SESSION['user'] = ['id' => 0, 'role' => 'Administrador', 'name' => 'Prueba ficticia', 'email' => 'prueba@example.invalid'];
    $_GET = ['trabajador_id' => $workerId, 'periodo' => 'mes', 'mes' => '2026-12'];
    ob_start();
    include __DIR__ . '/../modulos/finanzas/gastos_personal.php';
    $screen = (string) ob_get_clean();
    if (($depositsByDate['2026-12-01'] ?? null) !== 17500
        || ($remainingByDate['2026-12-01'] ?? null) !== 17500
        || $periodDepositTotalCents !== 17500
        || !str_contains($screen, 'data-deposit-adjustment="25.00" data-deposit-base="150.00"')
        || !str_contains($screen, 'S/ 175.00')) {
        throw new RuntimeException('Los depósitos originales y el adicional deben sumarse en la fila, el total y el saldo.');
    }
} finally {
    if (ob_get_level() > 0) ob_end_clean();
    $pdo->rollBack();
    $_GET = $previousGet;
    if ($previousUser === null) unset($_SESSION['user']); else $_SESSION['user'] = $previousUser;
}
echo "Depósitos originales y adicional: suma verificada; datos ficticios revertidos.\n";
