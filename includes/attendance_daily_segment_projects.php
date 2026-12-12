<?php
declare(strict_types=1);

/** Carga correcciones por fecha y tramo con consultas acotadas. */
function attendance_daily_segment_projects(PDO $pdo, array $workerIds, string $from, string $to): array
{
    $workerIds = array_values(array_unique(array_filter(array_map('intval', $workerIds))));
    $result = [];
    try {
        foreach (array_chunk($workerIds, 400) as $chunk) {
            $slots = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $pdo->prepare("SELECT o.worker_id,o.work_date,o.entry_mark_id,o.project_id,p.name FROM attendance_daily_segment_projects o JOIN attendance_projects p ON p.id=o.project_id WHERE o.worker_id IN ($slots) AND o.work_date BETWEEN ? AND ?");
            $stmt->execute([...$chunk, $from, $to]);
            foreach ($stmt as $row) $result[(int) $row['worker_id']][(string) $row['work_date']][(int) $row['entry_mark_id']] = $row;
        }
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
    return $result;
}

function attendance_apply_daily_segment_projects(array &$pairsByDay, array $overrides): void
{
    foreach ($pairsByDay as $worker => &$dates) foreach ($dates as $date => &$pairs) foreach ($pairs as &$pair) {
        $override = $overrides[$worker][$date][(int) $pair['entry_mark_id']] ?? null;
        if ($override) {
            $pair['entry_project_id'] = (int) $override['project_id'];
            $pair['entry_project_name'] = (string) $override['name'];
            $pair['project_corrected'] = true;
        }
    }
    unset($dates, $pairs, $pair);
}
