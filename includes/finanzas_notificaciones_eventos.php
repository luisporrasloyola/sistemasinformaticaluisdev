<?php
declare(strict_types=1);
function finance_notification_record(PDO $pdo,string $category,int $id,string $subject,string $date,array $before,array $after,array $labels): void
{
    if (!$pdo->inTransaction()) throw new LogicException('La notificación requiere una transacción.');
    $fields=[];
    foreach ($labels as $key=>$label) if ((string)($before[$key] ?? '') !== (string)($after[$key] ?? '')) $fields[]=$label;
    if (!$fields) return;
    $stmt=$pdo->prepare('INSERT INTO finance_notification_events(category,record_id,subject,event_date,actor_name,fields_json) VALUES(?,?,?,?,?,?)');
    $stmt->execute([$category,$id,mb_substr($subject,0,180),$date,mb_substr((string)(current_user()['name'] ?? 'Usuario'),0,180),json_encode($fields,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
}
