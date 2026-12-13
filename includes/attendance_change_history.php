<?php
declare(strict_types=1);

/** Se ejecuta dentro de la misma transacción que la corrección. */
function attendance_change_log(PDO $pdo, int $workerId, string $date, ?int $actorId, string $field, ?string $before, ?string $after): void
{
    if ($before === $after) return;
    try {
        $stmt=$pdo->prepare('INSERT INTO attendance_report_change_history(worker_id,work_date,actor_id,field_name,before_value,after_value) VALUES(?,?,?,?,?,?)');
        $stmt->execute([$workerId,$date,$actorId,$field,$before,$after]);
    } catch (PDOException $error) {
        if ($error->getCode() !== '42S02') throw $error;
    }
}
