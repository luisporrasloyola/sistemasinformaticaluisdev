<?php
declare(strict_types=1);
function attendance_daily_result_overrides(PDO $pdo, array $workerIds, string $from, string $to): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $workerIds))));
    if (!$ids) return [];
    $result = [];
    try {
        foreach (array_chunk($ids,400) as $chunk) {
            $marks = implode(',',array_fill(0,count($chunk),'?'));
            $stmt = $pdo->prepare("SELECT worker_id,work_date,attendance_result FROM attendance_daily_result_overrides WHERE worker_id IN ($marks) AND work_date BETWEEN ? AND ?");
            $stmt->execute([...$chunk,$from,$to]);
            foreach ($stmt as $row) $result[(int)$row['worker_id']][(string)$row['work_date']] = (string)$row['attendance_result'];
        }
    } catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
    return $result;
}
