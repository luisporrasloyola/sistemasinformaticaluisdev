<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_role('Administrador');
require_module_access('control_personal.dashboard');

$workerId = (int) ($_GET['worker_id'] ?? 0);
$date = (string) ($_GET['mark_date'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if ($workerId <= 0 || !$parsed || $parsed->format('Y-m-d') !== $date) {
    json_response(['ok' => false, 'message' => 'Trabajador o fecha inválidos.'], 422);
}
$pdo = db();
$available = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='attendance_work_segments'")->fetchColumn();
if (!$available) json_response(['ok' => true, 'pairs' => []]);
$stmt = $pdo->prepare('SELECT s.entry_mark_id,s.exit_mark_id,e.marked_at AS entry_at,
        x.marked_at AS exit_at,e.location_id AS entry_location_id,x.location_id AS exit_location_id,
        e.schedule_id, e.project_id
    FROM attendance_work_segments s
    JOIN attendance_marks e ON e.id=s.entry_mark_id
    LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id
    WHERE s.worker_id=? AND s.work_date=?
    ORDER BY e.marked_at,e.id');
$stmt->execute([$workerId, $date]);
$pairs = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $index => $row) {
    $pairs[] = [
        'number' => $index + 1,
        'entry_mark_id' => (int) $row['entry_mark_id'],
        'exit_mark_id' => (int) ($row['exit_mark_id'] ?? 0),
        'entry_time' => substr((string) $row['entry_at'], 11, 5),
        'entry_date' => substr((string) $row['entry_at'], 0, 10),
        'exit_date' => $row['exit_at'] ? substr((string) $row['exit_at'], 0, 10) : '',
        'exit_time' => $row['exit_at'] ? substr((string) $row['exit_at'], 11, 5) : '',
        'exit_next_day' => $row['exit_at'] && substr((string) $row['exit_at'], 0, 10) > $date,
        'entry_location_id' => (int) $row['entry_location_id'],
        'exit_location_id' => (int) ($row['exit_location_id'] ?? 0),
        'schedule_id' => (int) $row['schedule_id'],
        'project_id' => (int) ($row['project_id'] ?? 0),
    ];
}
json_response(['ok' => true, 'pairs' => $pairs]);
