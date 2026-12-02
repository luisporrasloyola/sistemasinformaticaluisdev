<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';

$checks = 0;
function segment_check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}
function segment_reject(callable $action, string $message): void
{
    try { $action(); } catch (DomainException | LogicException $e) { segment_check(true, $message); return; }
    throw new RuntimeException($message);
}
function fake_segment_mark(int $id, string $type, string $time, int $location = 1, string $date = '2026-11-25', int $worker = 1): array
{
    return ['id' => $id, 'worker_id' => $worker, 'mark_date' => $date,
        'marked_at' => $time, 'mark_type' => $type, 'location_id' => $location];
}

$plan = attendance_segments_plan_legacy([
    fake_segment_mark(1, 'entrada', '2026-11-25 08:00:00'),
    fake_segment_mark(2, 'entrada', '2026-11-25 09:00:00', 2),
    fake_segment_mark(3, 'salida', '2026-11-25 11:00:00', 2),
    fake_segment_mark(4, 'entrada', '2026-11-25 15:00:00', 2),
    fake_segment_mark(5, 'salida', '2026-11-25 18:00:00', 2),
]);
segment_check(count($plan['segments']) === 2 && !$plan['issues'], 'Two real intervals must remain separate.');
segment_check($plan['segments'][0]['marks'][1]['event_kind'] === 'movement', 'Open-interval arrival is a movement.');
segment_check($plan['segments'][1]['entry_mark_id'] === 4, 'Same-place return after exit is a new entry.');
$night = attendance_segments_plan_legacy([
    fake_segment_mark(1, 'entrada', '2026-11-25 19:00:00'),
    fake_segment_mark(2, 'salida', '2026-11-26 07:00:00'),
]);
segment_check($night['segments'][0]['exit_mark_id'] === 2, 'Legacy overnight work_date must be preserved.');
$incomplete = attendance_segments_plan_legacy([
    fake_segment_mark(1, 'entrada', '2026-11-25 08:00:00'),
    fake_segment_mark(2, 'salida', '2026-11-26 07:00:00', 1, '2026-11-26'),
]);
segment_check($incomplete['segments'][0]['exit_mark_id'] === null, 'Do not invent a cross-day pairing.');
segment_check($incomplete['issues'][0]['code'] === 'exit_without_entry', 'Orphan exit must require review.');
$duplicate = attendance_segments_plan_legacy([
    fake_segment_mark(1, 'entrada', '2026-11-25 08:00:00'),
    fake_segment_mark(2, 'entrada', '2026-11-25 09:00:00'),
]);
segment_check($duplicate['issues'][0]['code'] === 'repeated_entry_same_location', 'Ambiguous repeated entries must require review.');
$twoWorkers = attendance_segments_plan_legacy([
    fake_segment_mark(1, 'entrada', '2026-11-25 08:00:00'),
    fake_segment_mark(2, 'salida', '2026-11-25 11:00:00', 1, '2026-11-25', 2),
]);
segment_check($twoWorkers['segments'][0]['exit_mark_id'] === null && count($twoWorkers['issues']) === 1, 'Workers must not mix.');

$pdo = db();
if (!attendance_segments_schema_available($pdo)) throw new RuntimeException('Apply database/attendance_work_segments.sql before this test.');
segment_reject(static fn() => attendance_segments_attach($pdo, 1, 'entry'), 'Association must require a transaction.');
$originalCount = (int) $pdo->query('SELECT COUNT(*) FROM attendance_marks')->fetchColumn();
$originalSegments = (int) $pdo->query('SELECT COUNT(*) FROM attendance_work_segments')->fetchColumn();
$token = 'SEGTEST_' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token, 'DNI', $token]);
    $worker = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')
        ->execute([$token . '_other', 'DNI', $token . '_other']);
    $other = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token . '_A']);
    $placeA = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_locations(name,latitude,longitude) VALUES(?,0,0)')->execute([$token . '_B']);
    $placeB = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_schedules(name) VALUES(?)')->execute([$token]);
    $schedule = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO attendance_projects(name) VALUES(?)')->execute([$token]);
    $project = (int) $pdo->lastInsertId();
    $assignment = $pdo->prepare('INSERT INTO attendance_assignments(worker_id,location_id,schedule_id,valid_from,status) VALUES(?,?,?,\'2026-01-01\',0)');
    $assignment->execute([$worker, $placeA, $schedule]);
    $assignmentId = (int) $pdo->lastInsertId();
    $assignment->execute([$other, $placeA, $schedule]);
    $otherAssignmentId = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare("INSERT INTO attendance_marks(assignment_id,worker_id,location_id,schedule_id,project_id,
        mark_type,mark_date,mark_time,marked_at,latitude,longitude,accuracy_meters,photo_path,observations)
        VALUES(?,?,?,?,?,?,?,?,?,-12.12345678,-77.12345678,5,?,?)");
    $add = static function (string $type, string $timestamp, int $location, ?string $date = null, bool $otherWorker = false)
        use ($insert, $pdo, $worker, $other, $assignmentId, $otherAssignmentId, $schedule, $project, $token): int {
        $insert->execute([$otherWorker ? $otherAssignmentId : $assignmentId, $otherWorker ? $other : $worker,
            $location, $schedule, $project, $type, $date ?? substr($timestamp, 0, 10), substr($timestamp, 11),
            $timestamp, 'fixture/' . $token . '.jpg', 'Fictitious evidence; no file created']);
        return (int) $pdo->lastInsertId();
    };
    $entry = $add('entrada', '2026-11-25 08:00:00', $placeA);
    $move = $add('entrada', '2026-11-25 09:00:00', $placeB);
    $exit = $add('salida', '2026-11-25 11:00:00', $placeB);
    $return = $add('entrada', '2026-11-25 15:00:00', $placeB);
    $returnExit = $add('salida', '2026-11-25 18:00:00', $placeB);
    $raw = $pdo->prepare('SELECT * FROM attendance_marks WHERE worker_id=? ORDER BY id');
    $raw->execute([$worker]);
    $before = $raw->fetchAll(PDO::FETCH_ASSOC);
    segment_check(attendance_segments_attach($pdo, $entry, 'entry') === $entry, 'Entry link failed.');
    segment_check(attendance_segments_attach($pdo, $entry, 'entry') === $entry, 'Entry retry must be idempotent.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $exit, 'movement', $entry), 'An exit must not be classified as movement.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $move, 'movement', 0), 'Movement requires an existing root.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $return, 'entry'), 'New entry must not overlap an open interval.');
    $nextDayOpen = $add('entrada', '2026-11-26 08:00:00', $placeA);
    segment_reject(static fn() => attendance_segments_attach($pdo, $nextDayOpen, 'entry'), 'An open interval must remain open across midnight.');
    segment_check(attendance_segments_attach($pdo, $move, 'movement', $entry) === $entry, 'Movement must stay in original segment.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $move, 'entry'), 'Movement must not also start another segment.');
    $samePlace = $add('entrada', '2026-11-25 10:00:00', $placeB);
    segment_reject(static fn() => attendance_segments_attach($pdo, $samePlace, 'movement', $entry), 'Same-place movement must be rejected.');
    $wrongWorker = $add('salida', '2026-11-25 10:00:00', $placeB, null, true);
    segment_reject(static fn() => attendance_segments_attach($pdo, $wrongWorker, 'exit', $entry), 'Another worker must not close this segment.');
    $earlier = $add('salida', '2026-11-25 07:00:00', $placeA);
    segment_reject(static fn() => attendance_segments_attach($pdo, $earlier, 'exit', $entry), 'Exit before entry must be rejected.');
    segment_check(attendance_segments_attach($pdo, $exit, 'exit', $entry) === $entry, 'Exit link failed.');
    segment_check(attendance_segments_attach($pdo, $exit, 'exit', $entry) === $entry, 'Exit retry must be idempotent.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $returnExit, 'exit', $entry), 'Segment must not have two exits.');
    segment_check(attendance_segments_attach($pdo, $return, 'entry') === $return, 'Same-day same-place return must create a new segment.');
    segment_check(attendance_segments_attach($pdo, $returnExit, 'exit', $return) === $return, 'Return exit failed.');
    segment_reject(static fn() => attendance_segments_attach($pdo, $exit, 'exit', $return), 'An exit must not be reused by another segment.');
    $loaded = attendance_segments_marks_between($pdo, $worker, '2026-11-25', '2026-11-25');
    segment_check(count($loaded) === 5 && $loaded[1]['event_kind'] === 'movement', 'Grouped segment read differs.');
    segment_check($loaded[0]['photo_path'] === 'fixture/' . $token . '.jpg' && $loaded[0]['project_id'] == $project
        && $loaded[0]['schedule_id'] == $schedule && $loaded[0]['latitude'] === '-12.12345678', 'Evidence must come from original mark.');
    $raw->execute([$worker]);
    $after = array_values(array_filter($raw->fetchAll(PDO::FETCH_ASSOC), static fn(array $r): bool => in_array($r['id'], array_column($before, 'id'))));
    segment_check($before === $after, 'Associations must not mutate original mark fields.');

    $nightEntry = $add('entrada', '2026-11-27 19:00:00', $placeA);
    $nightExit = $add('salida', '2026-11-28 07:00:00', $placeA, '2026-11-27');
    attendance_segments_attach($pdo, $nightEntry, 'entry');
    attendance_segments_attach($pdo, $nightExit, 'exit', $nightEntry);
    $nightRows = attendance_segments_marks_between($pdo, $worker, '2026-11-27', '2026-11-27');
    segment_check(count($nightRows) === 2 && $nightRows[1]['marked_at'] === '2026-11-28 07:00:00'
        && $nightRows[1]['mark_date'] === '2026-11-27', 'Overnight evidence/date must remain intact.');

    $legacyEntry = $add('entrada', '2026-11-29 08:00:00', $placeA);
    $legacyMove = $add('entrada', '2026-11-29 09:00:00', $placeB);
    $legacyExit = $add('salida', '2026-11-29 11:00:00', $placeB);
    $import = attendance_segments_import_legacy_day($pdo, $worker, '2026-11-29');
    segment_check($import['imported'] && count($import['segments']) === 1, 'Explicit unambiguous legacy import failed.');
    $importAgain = attendance_segments_import_legacy_day($pdo, $worker, '2026-11-29');
    segment_check($importAgain['imported'] && count(attendance_segments_marks_between($pdo, $worker, '2026-11-29', '2026-11-29')) === 3, 'Legacy import must be idempotent.');
    $add('salida', '2026-11-30 12:00:00', $placeA);
    $ambiguous = attendance_segments_import_legacy_day($pdo, $worker, '2026-11-30');
    segment_check(!$ambiguous['imported'] && $ambiguous['issues'][0]['code'] === 'exit_without_entry', 'Orphan historical exit must remain unmodified.');
    segment_check(attendance_segments_marks_between($pdo, $worker, '2026-11-30', '2026-11-30') === [], 'Ambiguous day must not be imported.');
    $unclosed = $add('entrada', '2026-12-01 08:00:00', $placeA);
    $openImport = attendance_segments_import_legacy_day($pdo, $worker, '2026-12-01');
    segment_check($openImport['imported'] && $openImport['segments'][0]['exit_mark_id'] === null, 'Incomplete legacy day must not acquire a fake exit.');
    $closedImport = attendance_segments_import_legacy_day($pdo, $worker, '2026-11-29');
    segment_check($closedImport['imported'], 'Legacy review must not merge different days.');
    $pdo->exec('SAVEPOINT phase2_atomic');
    $atomic = $add('entrada', '2026-12-02 08:00:00', $placeA);
    attendance_segments_attach($pdo, $atomic, 'entry', null, true);
    $pdo->exec('ROLLBACK TO SAVEPOINT phase2_atomic');
    segment_check(attendance_segments_marks_between($pdo, $worker, '2026-12-02', '2026-12-02') === [], 'Rollback must undo all interval associations.');
} finally {
    $pdo->rollBack();
}
segment_check((int) $pdo->query('SELECT COUNT(*) FROM attendance_marks')->fetchColumn() === $originalCount, 'Fixture marks were not rolled back.');
segment_check((int) $pdo->query('SELECT COUNT(*) FROM attendance_work_segments')->fetchColumn() === $originalSegments, 'Fixture segments were not rolled back.');
$left = $pdo->prepare('SELECT COUNT(*) FROM workers WHERE full_name LIKE ?');
$left->execute([$token . '%']);
segment_check((int) $left->fetchColumn() === 0, 'Fixture workers survived rollback.');
echo 'Phase 2: ' . $checks . ' checks passed. Fictitious database records rolled back; no photo files created.' . PHP_EOL;
