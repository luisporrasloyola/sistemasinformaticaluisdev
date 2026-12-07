<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('finanzas.gastos_personal');
header('Cache-Control: private, no-store');
$userId = (int)(current_user()['id'] ?? 0);
if ($userId <= 0) json_response(['ok'=>false,'message'=>'Sesión inválida.'],403);
$ownWorker = is_personal_role() ? (int)(current_user_worker_id() ?? 0) : 0;
if (is_personal_role() && !$ownWorker) json_response(['ok'=>false,'message'=>'Sin trabajador vinculado.'],403);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf($_POST['csrf_token'] ?? null);
        $seen = filter_var($_POST['last_seen_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($seen === false) json_response(['ok'=>false,'message'=>'Identificador inválido.'],422);
        $maximum = db()->prepare('SELECT COALESCE(MAX(id),0) FROM finance_personal_expense_audit' . ($ownWorker ? ' WHERE worker_id=?' : ''));
        $maximum->execute($ownWorker ? [$ownWorker] : []);
        $seen = min($seen,(int)$maximum->fetchColumn());
        $save=db()->prepare('INSERT INTO finance_personal_notification_reads(user_id,last_seen_id) VALUES(?,?) ON DUPLICATE KEY UPDATE last_seen_id=GREATEST(last_seen_id,VALUES(last_seen_id))');
        $save->execute([$userId,$seen]);
        json_response(['ok'=>true]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['ok'=>false,'message'=>'Método no permitido.'],405);
    $read=db()->prepare('SELECT last_seen_id FROM finance_personal_notification_reads WHERE user_id=?');
    $read->execute([$userId]); $seen=(int)$read->fetchColumn();
    $count=db()->prepare('SELECT COUNT(*) FROM (SELECT a.id FROM finance_personal_expense_audit a WHERE a.id>?' . ($ownWorker ? ' AND a.worker_id=?' : '') . ' LIMIT 100) unread_events');
    $count->execute($ownWorker ? [$seen,$ownWorker] : [$seen]);
    $unread=(int)$count->fetchColumn();
    $max=db()->prepare('SELECT COALESCE(MAX(id),0) FROM finance_personal_expense_audit' . ($ownWorker ? ' WHERE worker_id=?' : ''));
    $max->execute($ownWorker ? [$ownWorker] : []); $latest=(int)$max->fetchColumn();
    if (($_GET['status'] ?? '') === '1') json_response(['ok'=>true,'unread'=>$unread,'latest'=>$latest]);
    $query=trim((string)($_GET['q'] ?? ''));
    $before=filter_var($_GET['before'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if (mb_strlen($query)>80 || $before===false) json_response(['ok'=>false,'message'=>'Búsqueda inválida.'],422);
    $conditions=[];
    $params=$ownWorker ? [$ownWorker] : [];
    if ($ownWorker) $conditions[]='a.worker_id=?';
    if ($before) { $conditions[]='a.id<?'; $params[]=$before; }
    if ($query !== '') { $conditions[]="w.full_name LIKE ? ESCAPE '!'"; $params[]='%' . str_replace(['!','%','_'],['!!','!%','!_'],$query) . '%'; }
    $where=$conditions ? ' WHERE ' . implode(' AND ',$conditions) : '';
    $stmt=db()->prepare('SELECT a.id,a.worker_id,a.mark_date,a.actor_name,a.created_at,a.changes_json,w.full_name FROM finance_personal_expense_audit a JOIN workers w ON w.id=a.worker_id' . $where . ' ORDER BY a.id DESC LIMIT 11');
    $stmt->execute($params); $events=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $more=count($events)>10; if ($more) array_pop($events);
    $labels=['amount_override'=>'Viáticos','honorarios'=>'Honorarios','honorario_items'=>'Honorarios','expenses'=>'Gastos adicionales','additional_expense'=>'Gastos adicionales','additional_reason'=>'Motivo de gasto','observations'=>'Observaciones','deposit_adjustment'=>'Depósitos adicionales','linked_reasons'=>'Motivo de transferencia'];
    foreach ($events as &$event) {
        $changes=json_decode((string)$event['changes_json'],true);
        $fields=[];
        foreach (array_keys(is_array($changes) ? $changes : []) as $field) if (isset($labels[$field])) $fields[$labels[$field]]=true;
        $event['fields']=array_keys($fields);
        unset($event['changes_json']);
    }
    unset($event);
    json_response(['ok'=>true,'events'=>$events,'unread'=>$unread,'latest'=>$latest,'has_more'=>$more,'next_before'=>$more ? (int)end($events)['id'] : null,'last_seen_id'=>$seen]);
} catch (Throwable $error) {
    error_log('Finance notification error: ' . get_class($error));
    json_response(['ok'=>false,'message'=>'No se pudieron cargar las notificaciones de Finanzas.'],500);
}
