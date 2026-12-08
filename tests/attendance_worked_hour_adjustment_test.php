<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/attendance_report_data.php';
$pdo = db();
$candidates = $pdo->query("SELECT worker_id, mark_date FROM attendance_marks WHERE mark_type IN ('entrada','salida') AND mark_date < CURDATE() GROUP BY worker_id, mark_date HAVING COUNT(DISTINCT mark_type) = 2 ORDER BY mark_date DESC LIMIT 100")->fetchAll();
foreach ($candidates as $candidate) {
    $worker = (int) $candidate['worker_id']; $date = (string) $candidate['mark_date'];
    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE FROM attendance_worked_hour_adjustments WHERE worker_id = ? AND work_date = ?');
        $delete->execute([$worker, $date]);
        $before = attendance_report_build($date, $date, $worker);
        $eligible = array_filter($before['individual_rows'], static fn($r) => ($r['base_worked_minutes'] ?? 0) > 0 && (($r['entry'] !== '-' && $r['exit'] !== '-') || !empty($r['segment_worked'])));
        if (count($eligible) !== 1) continue;
        $pdo->prepare('INSERT INTO attendance_worked_hour_adjustments (worker_id, work_date) VALUES (?, ?)')->execute([$worker, $date]);
        $after = attendance_report_build($date, $date, $worker);
        if ($after['summary']['worked_minutes'] !== $before['summary']['worked_minutes'] + 60 || $after['summary']['overtime_minutes'] !== $before['summary']['overtime_minutes']) throw new RuntimeException('El ajuste no coincide con los totales esperados.');
        $delete->execute([$worker, $date]);
        $restored = attendance_report_build($date, $date, $worker);
        if ($restored['summary']['worked_minutes'] !== $before['summary']['worked_minutes']) throw new RuntimeException('No se restauró el total.');
        $verified = true;
        break;
    } finally { $pdo->rollBack(); }
}
if (empty($verified)) throw new RuntimeException('No se encontró una jornada elegible para la prueba.');
echo "OK: ajuste, total y reversión verificados; transacción revertida.\n";
