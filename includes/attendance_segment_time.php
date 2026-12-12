<?php
declare(strict_types=1);

/** Une intervalos en segundos para impedir contar dos veces un minuto solapado. */
function attendance_segment_union(array $intervals): array
{
    usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $merged = [];
    foreach ($intervals as [$start, $end]) {
        if ($end <= $start) continue;
        $last = count($merged) - 1;
        if ($last >= 0 && $start <= $merged[$last][1]) {
            $merged[$last][1] = max($merged[$last][1], $end);
        } else {
            $merged[] = [$start, $end];
        }
    }
    return $merged;
}

function attendance_segment_seconds(array $intervals): int
{
    return array_sum(array_map(static fn(array $range): int => $range[1] - $range[0], $intervals));
}

function attendance_segment_intersection_seconds(array $left, array $right): int
{
    $seconds = 0;
    foreach (attendance_segment_union($left) as [$start, $end]) {
        foreach (attendance_segment_union($right) as [$otherStart, $otherEnd]) {
            $seconds += max(0, min($end, $otherEnd) - max($start, $otherStart));
        }
    }
    return $seconds;
}

/** Resta de intervalos ya ordenados; mantiene solo el trabajo efectivo. */
function attendance_segment_subtract(array $work, array $excluded): array
{
    $remaining = [];
    $excluded = attendance_segment_union($excluded);
    foreach (attendance_segment_union($work) as [$start, $end]) {
        $pieces = [[$start, $end]];
        foreach ($excluded as [$cutStart, $cutEnd]) {
            $next = [];
            foreach ($pieces as [$pieceStart, $pieceEnd]) {
                if ($cutEnd <= $pieceStart || $cutStart >= $pieceEnd) {
                    $next[] = [$pieceStart, $pieceEnd];
                    continue;
                }
                if ($pieceStart < $cutStart) $next[] = [$pieceStart, $cutStart];
                if ($cutEnd < $pieceEnd) $next[] = [$cutEnd, $pieceEnd];
            }
            $pieces = $next;
        }
        array_push($remaining, ...$pieces);
    }
    return $remaining;
}

/**
 * Recibe tramos completos y devuelve minutos brutos, refrigerio y netos por trabajador/fecha real.
 * De lunes a viernes aplica 60 minutos una sola vez por fecha al acumular
 * 510 minutos brutos. Los sábados no descuentan almuerzo.
 * Los domingos conservan el tratamiento anterior por turno.
 * La asignación central del descuento solo sirve para clasificar extras; no representa
 * una hora real de almuerzo ni requiere una franja configurada.
 */
function attendance_segment_daily_totals(array $segments, array $scheduleDays): array
{
    $work = [];
    $occurrences = [];
    $breaks = [];
    foreach ($segments as $segment) {
        $worker = (int) $segment['worker_id'];
        $entryAt = strtotime((string) $segment['entry_at']);
        $exitAt = strtotime((string) $segment['exit_at']);
        if (!$worker || $entryAt === false || $exitAt === false || $exitAt <= $entryAt) continue;
        $occurrence = $worker . '|' . (string) $segment['work_date'] . '|' . (int) $segment['schedule_id'];
        $occurrences[$occurrence][] = [$entryAt, $exitAt];
        for ($cursor = $entryAt; $cursor < $exitAt;) {
            $date = date('Y-m-d', $cursor);
            $next = strtotime($date . ' +1 day');
            $end = min($exitAt, $next);
            $work[$worker][$date][] = [$cursor, $end];
            $cursor = $end;
        }
    }
    foreach ($occurrences as $occurrence => $intervals) {
        $worker = (int) explode('|', $occurrence, 2)[0];
        $actual = attendance_segment_union($intervals);
        $remaining = min(3600, attendance_segment_seconds($actual));
        $middle = intdiv(attendance_segment_seconds($actual) - $remaining, 2);
        foreach ($actual as [$start, $end]) {
            $duration = $end - $start;
            if ($middle >= $duration) {
                $middle -= $duration;
                continue;
            }
            $cutStart = $start + $middle;
            $cutEnd = min($end, $cutStart + $remaining);
            for ($cursor = $cutStart; $cursor < $cutEnd;) {
                $date = date('Y-m-d', $cursor);
                $next = strtotime($date . ' +1 day');
                $pieceEnd = min($cutEnd, $next);
                $breaks[$worker][$date][] = [$cursor, $pieceEnd];
                $cursor = $pieceEnd;
            }
            $remaining -= $cutEnd - $cutStart;
            $middle = 0;
            if ($remaining === 0) break;
        }
    }
    $result = [];
    foreach ($work as $worker => $dates) {
        ksort($dates);
        foreach ($dates as $date => $intervals) {
            $actual = attendance_segment_union($intervals);
            $grossSeconds = attendance_segment_seconds($actual);
            // Cada tramo aporta únicamente minutos completos, como se muestra
            // en Tiempo. El tiempo superpuesto se acredita una sola vez.
            usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
            $credited = [];
            $gross = 0;
            foreach ($intervals as [$start, $end]) {
                $unique = attendance_segment_subtract([[$start, $end]], $credited);
                $gross += intdiv(attendance_segment_seconds($unique), 60);
                $credited[] = [$start, $end];
            }
            $breakWindows = attendance_segment_union($breaks[$worker][$date] ?? []);
            $weekday = (int) (new DateTimeImmutable($date))->format('N');
            if ($weekday <= 6) {
                $breakWindows = [];
                $remaining = $weekday <= 5 && $gross >= 510 ? 3600 : 0;
                $middle = intdiv($grossSeconds - $remaining, 2);
                foreach ($actual as [$start, $end]) {
                    if ($remaining === 0) break;
                    if ($middle >= $end - $start) { $middle -= $end - $start; continue; }
                    $cutStart = $start + $middle;
                    $cutEnd = min($end, $cutStart + $remaining);
                    $breakWindows[] = [$cutStart, $cutEnd];
                    $remaining -= $cutEnd - $cutStart;
                    $middle = 0;
                }
            }
            $breakSeconds = attendance_segment_intersection_seconds($actual, $breakWindows);
            $netIntervals = attendance_segment_subtract($actual, $breakWindows);
            $deduction = min($gross, intdiv($breakSeconds, 60));
            $net = max(0, $gross - $deduction);
            $result[$worker][$date] = [
                'gross_minutes' => $gross,
                'break_minutes' => $deduction,
                'net_minutes' => $net,
                'break_pending' => false,
                'net_intervals' => $netIntervals,
            ];
        }
    }
    return $result;
}

/** Lectura acotada a los tramos vinculados que pueden aportar tiempo al periodo. */
function attendance_segment_records_for_period(PDO $pdo, array $workerIds, string $from, string $to): array
{
    $workerIds = array_values(array_unique(array_filter(array_map('intval', $workerIds))));
    if (!$workerIds) return [];
    $records = [];
    foreach (array_chunk($workerIds, 400) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $pdo->prepare("SELECT s.worker_id,s.work_date,s.entry_mark_id,s.exit_mark_id,
                e.assignment_id,e.schedule_id,e.project_id AS entry_project_id,ep.name AS entry_project_name,e.marked_at AS entry_at,x.marked_at AS exit_at,
                e.location_status AS entry_location_status,x.location_status AS exit_location_status,
                e.location_id AS entry_location_id,x.location_id AS exit_location_id,
                le.name AS entry_location,lx.name AS exit_location
            FROM attendance_work_segments s
            JOIN attendance_marks e ON e.id=s.entry_mark_id
            LEFT JOIN attendance_marks x ON x.id=s.exit_mark_id
            LEFT JOIN attendance_locations le ON le.id=e.location_id
            LEFT JOIN attendance_locations lx ON lx.id=x.location_id
            LEFT JOIN attendance_projects ep ON ep.id=e.project_id
            WHERE s.worker_id IN ($marks) AND s.work_date <= ?
              AND (x.marked_at >= ? OR (x.id IS NULL AND s.work_date >= ?))
            ORDER BY s.worker_id,e.marked_at,s.entry_mark_id");
        $stmt->execute([...$chunk, $to, $from . ' 00:00:00', $from]);
        array_push($records, ...$stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    return $records;
}

/** Parejas completas distribuidas por fecha real, para pantalla y exportaciones. */
function attendance_segment_pairs_by_day(array $segments, array $dailyTotals): array
{
    $result = [];
    foreach ($segments as $segment) {
        $worker = (int) $segment['worker_id'];
        $entry = strtotime((string) $segment['entry_at']);
        $exit = strtotime((string) $segment['exit_at']);
        if ($entry === false) continue;
        if ($exit === false) {
            $date = (string) $segment['work_date'];
            $result[$worker][$date][] = [
                'entry_mark_id' => (int) ($segment['entry_mark_id'] ?? 0),
                'exit_mark_id' => 0,
                'entry_at' => (string) $segment['entry_at'],
                'exit_at' => '',
                'entry_time' => substr((string) $segment['entry_at'], 11, 5),
                'exit_time' => '-',
                'starts_previous_day' => false,
                'ends_next_day' => false,
                'entry_administrative' => ($segment['entry_location_status'] ?? '') === 'registro_administrativo',
                'exit_administrative' => false,
                'entry_location' => (string) ($segment['entry_location'] ?? ''),
                'exit_location' => '',
                'entry_location_id' => (int) ($segment['entry_location_id'] ?? 0),
                'exit_location_id' => 0,
                'work_date' => $date,
                'schedule_id' => (int) $segment['schedule_id'],
                'entry_project_id' => (int) ($segment['entry_project_id'] ?? 0),
                'entry_project_name' => (string) ($segment['entry_project_name'] ?? ''),
                'gross_minutes_on_date' => null,
                'net_minutes_on_date' => null,
            ];
            continue;
        }
        if ($exit <= $entry) continue;
        for ($cursor = $entry; $cursor < $exit;) {
            $date = date('Y-m-d', $cursor);
            $end = min($exit, strtotime($date . ' +1 day'));
            $day = $dailyTotals[$worker][$date] ?? [];
            $net = !empty($day['break_pending']) ? null : intdiv(
                attendance_segment_intersection_seconds([[$cursor, $end]], $day['net_intervals'] ?? []), 60
            );
            $result[$worker][$date][] = [
                'entry_mark_id' => (int) ($segment['entry_mark_id'] ?? 0),
                'exit_mark_id' => (int) ($segment['exit_mark_id'] ?? 0),
                'entry_at' => (string) $segment['entry_at'],
                'exit_at' => (string) $segment['exit_at'],
                'entry_time' => substr((string) $segment['entry_at'], 11, 5),
                'exit_time' => substr((string) $segment['exit_at'], 11, 5),
                'starts_previous_day' => substr((string) $segment['entry_at'], 0, 10) < $date,
                'ends_next_day' => substr((string) $segment['exit_at'], 0, 10) > $date,
                'entry_administrative' => ($segment['entry_location_status'] ?? '') === 'registro_administrativo',
                'exit_administrative' => ($segment['exit_location_status'] ?? '') === 'registro_administrativo',
                'entry_location' => (string) ($segment['entry_location'] ?? ''),
                'exit_location' => (string) ($segment['exit_location'] ?? ''),
                'entry_location_id' => (int) ($segment['entry_location_id'] ?? 0),
                'exit_location_id' => (int) ($segment['exit_location_id'] ?? 0),
                'work_date' => (string) $segment['work_date'],
                'schedule_id' => (int) $segment['schedule_id'],
                'entry_project_id' => (int) ($segment['entry_project_id'] ?? 0),
                'entry_project_name' => (string) ($segment['entry_project_name'] ?? ''),
                'gross_minutes_on_date' => intdiv($end - $cursor, 60),
                'net_minutes_on_date' => $net,
            ];
            $cursor = $end;
        }
    }
    foreach ($result as &$dates) {
        foreach ($dates as &$pairs) {
            usort($pairs, static fn(array $a, array $b): int =>
                [$a['entry_at'], $a['entry_mark_id']] <=> [$b['entry_at'], $b['entry_mark_id']]);
        }
        unset($pairs);
    }
    unset($dates);
    return $result;
}
