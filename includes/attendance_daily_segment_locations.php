<?php
declare(strict_types=1);

/** Correcciones por fecha y tramo; no altera las marcaciones originales. */
function attendance_daily_segment_locations(PDO $pdo, array $workerIds, string $from, string $to): array
{
    $workerIds = array_values(array_unique(array_filter(array_map('intval', $workerIds))));
    if (!$workerIds) return [];
    $result = [];
    try {
        foreach (array_chunk($workerIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("SELECT o.worker_id,o.work_date,o.entry_mark_id,o.mark_type,o.location_id,l.name FROM attendance_daily_segment_locations o JOIN attendance_locations l ON l.id=o.location_id WHERE o.worker_id IN ($placeholders) AND o.work_date BETWEEN ? AND ?");
            $stmt->execute([...$chunk, $from, $to]);
            foreach ($stmt as $row) $result[(int) $row['worker_id']][(string) $row['work_date']][(int) $row['entry_mark_id']][(string) $row['mark_type']] = $row;
        }
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
    return $result;
}

function attendance_apply_daily_segment_locations(array &$pairsByDay, array $overrides): void
{
    foreach ($pairsByDay as $worker => &$dates) foreach ($dates as $date => &$pairs) foreach ($pairs as &$pair) {
        foreach (['entrada' => 'entry', 'salida' => 'exit'] as $type => $prefix) {
            $override = $overrides[$worker][$date][(int) $pair['entry_mark_id']][$type] ?? null;
            if ($override) {
                $pair[$prefix . '_location'] = (string) $override['name'];
                $pair[$prefix . '_location_id'] = (int) $override['location_id'];
            }
        }
    }
    unset($dates, $pairs, $pair);
}
