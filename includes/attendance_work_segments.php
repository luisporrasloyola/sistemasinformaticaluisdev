<?php
declare(strict_types=1);

/** Fase 2: asociaciones explícitas. No crea ni altera marcaciones originales. */
function attendance_segments_schema_available(PDO $pdo): bool
{
    $stmt = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('attendance_work_segments','attendance_work_segment_marks')");
    return (int) $stmt->fetchColumn() === 2;
}

/**
 * Previsualiza históricos usando su mark_date original (incluido nocturno legado).
 * Repetir entrada en otro lugar mientras está abierto es traslado, no reingreso.
 * No adivina el cierre de días incompletos ni enlaza días distintos arbitrariamente.
 * @return array{segments: array, issues: array}
 */
function attendance_segments_plan_legacy(array $marks): array
{
    usort($marks, static fn(array $a, array $b): int =>
        [(int) $a['worker_id'], (string) $a['mark_date'], (string) $a['marked_at'], (int) $a['id']]
        <=> [(int) $b['worker_id'], (string) $b['mark_date'], (string) $b['marked_at'], (int) $b['id']]);
    $segments = [];
    $issues = [];
    $open = [];
    $lastLocation = [];
    $seen = [];
    foreach ($marks as $mark) {
        $id = (int) $mark['id'];
        $key = (int) $mark['worker_id'] . '|' . (string) $mark['mark_date'];
        if (isset($seen[$id])) {
            $issues[] = ['mark_id' => $id, 'code' => 'duplicate_input'];
            continue;
        }
        $seen[$id] = true;
        if ($mark['mark_type'] === 'entrada') {
            if (!isset($open[$key])) {
                $open[$key] = count($segments);
                $segments[] = ['worker_id' => (int) $mark['worker_id'], 'work_date' => (string) $mark['mark_date'],
                    'entry_mark_id' => $id, 'exit_mark_id' => null,
                    'marks' => [['mark_id' => $id, 'event_kind' => 'entry']]];
            } else {
                if (($lastLocation[$key] ?? null) === (int) $mark['location_id']) {
                    $issues[] = ['mark_id' => $id, 'code' => 'repeated_entry_same_location'];
                }
                $segments[$open[$key]]['marks'][] = ['mark_id' => $id, 'event_kind' => 'movement'];
            }
            $lastLocation[$key] = (int) $mark['location_id'];
        } elseif ($mark['mark_type'] === 'salida') {
            if (!isset($open[$key])) {
                $issues[] = ['mark_id' => $id, 'code' => 'exit_without_entry'];
                continue;
            }
            $segments[$open[$key]]['exit_mark_id'] = $id;
            $segments[$open[$key]]['marks'][] = ['mark_id' => $id, 'event_kind' => 'exit'];
            unset($open[$key], $lastLocation[$key]);
        } else {
            $issues[] = ['mark_id' => $id, 'code' => 'unknown_mark_type'];
        }
    }
    return ['segments' => $segments, 'issues' => $issues];
}

/** Un movimiento ya vinculado conserva su identidad aunque se haya corregido su lugar. */
function attendance_segments_ignore_linked_location_repetitions(PDO $pdo, array $plan): array
{
    $candidates = [];
    foreach ($plan['segments'] as $segment) {
        foreach ($segment['marks'] as $mark) {
            if ($mark['event_kind'] === 'movement') $candidates[(int)$mark['mark_id']] = (int)$segment['entry_mark_id'];
        }
    }
    $repeated = array_filter($plan['issues'], static fn(array $issue): bool => $issue['code'] === 'repeated_entry_same_location' && isset($candidates[(int)$issue['mark_id']]));
    if (!$repeated) return $plan;
    $ids = array_map(static fn(array $issue): int => (int)$issue['mark_id'], $repeated);
    $stmt = $pdo->prepare('SELECT mark_id,entry_mark_id FROM attendance_work_segment_marks WHERE event_kind=\'movement\' AND mark_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $confirmed = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $link) {
        $id = (int)$link['mark_id'];
        if (($candidates[$id] ?? 0) === (int)$link['entry_mark_id']) $confirmed[$id] = true;
    }
    $plan['issues'] = array_values(array_filter($plan['issues'], static fn(array $issue): bool => $issue['code'] !== 'repeated_entry_same_location' || !isset($confirmed[(int)$issue['mark_id']])));
    return $plan;
}

/**
 * Debe llamarse en la misma transacción que guarda la marcación.
 * El bloqueo del trabajador serializa asociaciones del mismo trabajador.
 * El llamador conserva el control de commit/rollback y valida GPS/permisos/cierres.
 * Retorna el id de entrada del tramo. Repetir la misma asociación es idempotente.
 */
function attendance_segments_attach(PDO $pdo, int $markId, string $kind, ?int $entryMarkId = null, bool $historical = false): int
{
    if (!$pdo->inTransaction()) throw new LogicException('El vínculo de tramo requiere una transacción.');
    if (!in_array($kind, ['entry', 'movement', 'exit'], true)) throw new InvalidArgumentException('Tipo de evento de tramo inválido.');
    $find = $pdo->prepare('SELECT * FROM attendance_marks WHERE id=?');
    $find->execute([$markId]);
    $mark = $find->fetch(PDO::FETCH_ASSOC);
    if (!$mark) throw new DomainException('La marcación no existe.');
    $worker = $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE');
    $worker->execute([(int) $mark['worker_id']]);
    $find = $pdo->prepare('SELECT * FROM attendance_marks WHERE id=? FOR UPDATE');
    $find->execute([$markId]);
    $mark = $find->fetch(PDO::FETCH_ASSOC);
    if (!$mark) throw new DomainException('La marcación ya no existe.');
    if (($kind === 'exit') !== ($mark['mark_type'] === 'salida')) throw new DomainException('El evento no corresponde al tipo de marcación.');
    if ($kind === 'entry') {
        if ($entryMarkId !== null && $entryMarkId !== $markId) throw new DomainException('La entrada debe iniciar su propio tramo.');
        $entryMarkId = $markId;
    } elseif (!$entryMarkId || $entryMarkId === $markId) {
        throw new DomainException('Seleccione la entrada original del tramo.');
    }
    $existing = $pdo->prepare('SELECT entry_mark_id,event_kind FROM attendance_work_segment_marks WHERE mark_id=?');
    $existing->execute([$markId]);
    $linked = $existing->fetch(PDO::FETCH_ASSOC);
    if ($linked) {
        if ((int) $linked['entry_mark_id'] !== $entryMarkId || $linked['event_kind'] !== $kind) {
            throw new DomainException('La marcación ya pertenece a otro evento o tramo.');
        }
        return $entryMarkId;
    }
    if ($kind === 'entry') {
        if (!$historical) {
            $open = $pdo->prepare("SELECT entry_mark_id FROM attendance_work_segments
                WHERE worker_id=? AND exit_mark_id IS NULL AND (capture_mode='live' OR work_date=?) LIMIT 1 FOR UPDATE");
            $open->execute([(int) $mark['worker_id'], $mark['mark_date']]);
            if ($open->fetchColumn()) throw new DomainException('Debe cerrar el tramo abierto antes de iniciar otro.');
        }
        $last = $pdo->prepare('SELECT s.exit_mark_id,x.marked_at AS exit_at
            FROM attendance_work_segments s JOIN attendance_marks e ON e.id=s.entry_mark_id
            LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id
            WHERE s.worker_id=?' . ($historical ? ' AND s.work_date=?' : " AND (s.capture_mode='live' OR s.work_date=?)") . '
            ORDER BY e.marked_at DESC,e.id DESC LIMIT 1 FOR UPDATE');
        $last->execute([(int) $mark['worker_id'], $mark['mark_date']]);
        $previous = $last->fetch(PDO::FETCH_ASSOC);
        if ($previous && (!$previous['exit_mark_id'] || $previous['exit_at'] > $mark['marked_at'])) {
            throw new DomainException('Existe un tramo abierto o superpuesto para esta fecha.');
        }
        $pdo->prepare('INSERT INTO attendance_work_segments(entry_mark_id,worker_id,work_date,capture_mode) VALUES(?,?,?,?)')
            ->execute([$markId, (int) $mark['worker_id'], $mark['mark_date'], $historical ? 'legacy' : 'live']);
    } else {
        $segment = $pdo->prepare('SELECT s.worker_id,s.exit_mark_id,e.marked_at AS entry_at
            FROM attendance_work_segments s JOIN attendance_marks e ON e.id=s.entry_mark_id
            WHERE s.entry_mark_id=? FOR UPDATE');
        $segment->execute([$entryMarkId]);
        $root = $segment->fetch(PDO::FETCH_ASSOC);
        if (!$root || (int) $root['worker_id'] !== (int) $mark['worker_id']) throw new DomainException('El tramo no pertenece al trabajador.');
        if ($root['exit_mark_id'] !== null) throw new DomainException('El tramo ya tiene una salida.');
        if ($mark['marked_at'] < $root['entry_at']) throw new DomainException('La marcación es anterior al inicio del tramo.');
        $latest = $pdo->prepare('SELECT m.marked_at,m.location_id,m.id
            FROM attendance_work_segment_marks l JOIN attendance_marks m ON m.id=l.mark_id
            WHERE l.entry_mark_id=? ORDER BY m.marked_at DESC,m.id DESC LIMIT 1');
        $latest->execute([$entryMarkId]);
        $previous = $latest->fetch(PDO::FETCH_ASSOC);
        if ($previous && [$mark['marked_at'], $markId] < [$previous['marked_at'], (int) $previous['id']]) {
            throw new DomainException('La marcación es anterior al último evento del tramo.');
        }
        if ($kind === 'movement' && (int) $previous['location_id'] === (int) $mark['location_id']) {
            throw new DomainException('Un cambio de lugar requiere otro lugar de marcación.');
        }
    }
    $pdo->prepare('INSERT INTO attendance_work_segment_marks(mark_id,entry_mark_id,event_kind) VALUES(?,?,?)')
        ->execute([$markId, $entryMarkId, $kind]);
    if ($kind === 'exit') {
        $close = $pdo->prepare('UPDATE attendance_work_segments SET exit_mark_id=? WHERE entry_mark_id=? AND exit_mark_id IS NULL');
        $close->execute([$markId, $entryMarkId]);
        if ($close->rowCount() !== 1) throw new DomainException('El tramo ya fue cerrado.');
    }
    return $entryMarkId;
}

/**
 * Importación explícita de una fecha histórica; no se ejecuta desde la pantalla.
 * Ante una secuencia ambigua no guarda vínculos de esa fecha.
 * No elimina ni cambia vínculos existentes incompatibles: exige revisión.
 */
function attendance_segments_import_legacy_day(PDO $pdo, int $workerId, string $date): array
{
    if (!$pdo->inTransaction()) throw new LogicException('La importación requiere una transacción.');
    $lock = $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE');
    $lock->execute([$workerId]);
    if (!$lock->fetchColumn()) throw new DomainException('El trabajador no existe.');
    $stmt = $pdo->prepare('SELECT id,worker_id,mark_date,marked_at,mark_type,location_id
        FROM attendance_marks WHERE worker_id=? AND mark_date=? ORDER BY marked_at,id FOR UPDATE');
    $stmt->execute([$workerId, $date]);
    $plan = attendance_segments_ignore_linked_location_repetitions($pdo, attendance_segments_plan_legacy($stmt->fetchAll(PDO::FETCH_ASSOC)));
    if ($plan['issues']) return $plan + ['imported' => false];
    foreach ($plan['segments'] as $segment) {
        foreach ($segment['marks'] as $event) {
            attendance_segments_attach($pdo, $event['mark_id'], $event['event_kind'], $segment['entry_mark_id'], true);
        }
    }
    return $plan + ['imported' => true];
}

/** Lectura agrupada de vínculos y evidencias originales; sin copias de fotos/GPS. */
function attendance_segments_marks_between(PDO $pdo, int $workerId, string $from, string $to): array
{
    $stmt = $pdo->prepare('SELECT m.*,l.entry_mark_id AS segment_entry_mark_id,l.event_kind
        FROM attendance_work_segments s JOIN attendance_work_segment_marks l ON l.entry_mark_id=s.entry_mark_id
        JOIN attendance_marks m ON m.id=l.mark_id
        WHERE s.worker_id=? AND s.work_date BETWEEN ? AND ? ORDER BY m.marked_at,m.id');
    $stmt->execute([$workerId, $from, $to]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Valida la jornada corregida y sus cruces con jornadas vecinas.
 * Un conflicto exclusivamente entre registros vecinos no pertenece a esta corrección.
 * El llamador mantiene el bloqueo del trabajador y revierte ante cualquier excepción.
 */
function attendance_segments_assert_chronology(PDO $pdo, int $workerId, string $workDate): void
{
    if (!attendance_segments_schema_available($pdo)) return;
    $from = (new DateTimeImmutable($workDate))->modify('-1 day')->format('Y-m-d');
    $to = (new DateTimeImmutable($workDate))->modify('+1 day')->format('Y-m-d');
    $stmt = $pdo->prepare('SELECT s.work_date,e.marked_at AS entry_at,x.marked_at AS exit_at
        FROM attendance_work_segments s
        JOIN attendance_marks e ON e.id=s.entry_mark_id
        LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id
        WHERE s.worker_id=? AND s.work_date BETWEEN ? AND ?
        ORDER BY e.marked_at,e.id');
    $stmt->execute([$workerId, $from, $to]);
    $previous = null;
    $previousTarget = null;
    $open = null;
    $openTarget = null;
    $formatTime = static fn(string $stamp): string => (new DateTimeImmutable($stamp))->format('d/m/Y H:i');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $segment) {
        $entry = (string) $segment['entry_at'];
        $exit = $segment['exit_at'] === null ? null : (string) $segment['exit_at'];
        $isTarget = $segment['work_date'] === $workDate;
        $pending = $isTarget ? $open : $openTarget;
        if ($pending !== null) {
            throw new DomainException('No se puede guardar: existe una entrada del ' . $formatTime($pending['entry_at'])
                . ' sin salida, anterior al tramo del ' . $formatTime($entry)
                . '. Complete o corrija ese tramo primero. No se guardaron los cambios.');
        }
        if ($exit !== null && $exit <= $entry) {
            if ($isTarget) {
                throw new DomainException('No se puede guardar: la salida del ' . $formatTime($exit)
                    . ' debe ser posterior a la entrada del ' . $formatTime($entry)
                    . '. Revise las horas y el día de salida. No se guardaron los cambios.');
            }
            continue;
        }
        // Conservar el cierre más lejano, no solo el último: detecta tramos anidados.
        $conflict = $isTarget ? $previous : $previousTarget;
        if ($conflict !== null && $entry < $conflict['exit_at']) {
            throw new DomainException('No se puede guardar: hay horarios que se cruzan. El tramo del '
                . $formatTime($entry) . ' a ' . ($exit === null ? 'sin salida' : $formatTime($exit))
                . ' coincide con el tramo del ' . $formatTime($conflict['entry_at']) . ' a '
                . $formatTime($conflict['exit_at'])
                . '. Revise las entradas y salidas de esas fechas. No se guardaron los cambios.');
        }
        if ($exit === null) {
            $open = $segment;
            if ($isTarget) $openTarget = $segment;
            continue;
        }
        if ($previous === null || $exit > $previous['exit_at']) $previous = $segment;
        if ($isTarget && ($previousTarget === null || $exit > $previousTarget['exit_at'])) $previousTarget = $segment;
    }
}
