<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';

$options = getopt('', ['worker:', 'from:', 'to:', 'apply']);
$workerId = filter_var($options['worker'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$from = (string) ($options['from'] ?? '');
$to = (string) ($options['to'] ?? '');
$validDate = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date;
};
if (!$workerId || !$validDate($from) || !$validDate($to) || $from > $to
    || (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 366) {
    fwrite(STDERR, "Uso: php tools/attendance_segments_legacy.php --worker=ID --from=YYYY-MM-DD --to=YYYY-MM-DD [--apply]\n");
    exit(1);
}
$apply = array_key_exists('apply', $options);
$pdo = db();
if ($apply && !attendance_segments_schema_available($pdo)) {
    fwrite(STDERR, "Ejecute database/attendance_work_segments.sql antes de importar.\n");
    exit(1);
}
$query = $pdo->prepare('SELECT id,worker_id,mark_date,marked_at,mark_type,location_id
    FROM attendance_marks WHERE worker_id=? AND mark_date BETWEEN ? AND ? ORDER BY mark_date,marked_at,id');
$query->execute([$workerId, $from, $to]);
$byDate = [];
foreach ($query as $row) $byDate[$row['mark_date']][] = $row;
$counts = ['mode' => $apply ? 'apply' : 'preview', 'days' => count($byDate),
    'segments' => 0, 'open_segments' => 0, 'movements' => 0, 'review_days' => 0, 'imported_days' => 0];
foreach ($byDate as $date => $marks) {
    $plan = attendance_segments_plan_legacy($marks);
    $counts['segments'] += count($plan['segments']);
    foreach ($plan['segments'] as $segment) {
        if ($segment['exit_mark_id'] === null) $counts['open_segments']++;
        foreach ($segment['marks'] as $event) if ($event['event_kind'] === 'movement') $counts['movements']++;
    }
    if ($plan['issues']) { $counts['review_days']++; continue; }
    if (!$apply) continue;
    try {
        $pdo->beginTransaction();
        $result = attendance_segments_import_legacy_day($pdo, $workerId, (string) $date);
        if (!$result['imported']) {
            $pdo->rollBack();
            $counts['review_days']++;
            continue;
        }
        $pdo->commit();
        $counts['imported_days']++;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        fwrite(STDERR, "Importación detenida: no se guardaron los vínculos de la fecha en conflicto. Revise las asociaciones existentes.\n");
        exit(1);
    }
}
echo json_encode($counts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
