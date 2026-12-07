<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
header('Cache-Control: private, no-store');
$category=(string)($_REQUEST['category'] ?? '');
$modules=['depositos'=>'finanzas.depositos_personal','pagos'=>'finanzas.pagos_pendientes'];
if (!isset($modules[$category])) json_response(['ok'=>false,'message'=>'Categoría inválida.'],422);
require_module_access($modules[$category]);
// Depósitos históricos pueden carecer de un vínculo inequívoco al trabajador.
if (is_personal_role()) json_response(['ok'=>false,'message'=>'Acceso no disponible.'],403);
$userId=(int)(current_user()['id'] ?? 0);
if (!$userId) json_response(['ok'=>false],403);
try {
    $latestStmt=db()->prepare('SELECT COALESCE(MAX(id),0) FROM finance_notification_events WHERE category=?');
    $latestStmt->execute([$category]); $latest=(int)$latestStmt->fetchColumn();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        verify_csrf($_POST['csrf_token'] ?? null);
        $seen=filter_var($_POST['last_seen_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if ($seen===false) json_response(['ok'=>false],422);
        $stmt=db()->prepare('INSERT INTO finance_notification_source_reads(user_id,category,last_seen_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_seen_id=GREATEST(last_seen_id,VALUES(last_seen_id))');
        $stmt->execute([$userId,$category,min($seen,$latest)]); json_response(['ok'=>true]);
    }
    if ($_SERVER['REQUEST_METHOD']!=='GET') json_response(['ok'=>false],405);
    $stmt=db()->prepare('SELECT last_seen_id FROM finance_notification_source_reads WHERE user_id=? AND category=?'); $stmt->execute([$userId,$category]); $seen=(int)$stmt->fetchColumn();
    $stmt=db()->prepare('SELECT COUNT(*) FROM (SELECT id FROM finance_notification_events WHERE category=? AND id>? LIMIT 100) pending'); $stmt->execute([$category,$seen]); $unread=(int)$stmt->fetchColumn();
    if (($_GET['status'] ?? '')==='1') json_response(['ok'=>true,'latest'=>$latest,'unread'=>$unread]);
    $before=filter_var($_GET['before'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]); $query=trim((string)($_GET['q'] ?? ''));
    if ($before===false || mb_strlen($query)>80) json_response(['ok'=>false],422);
    $sql='SELECT id,record_id,subject,event_date,actor_name,fields_json,created_at FROM finance_notification_events WHERE category=?'; $params=[$category];
    if ($before) { $sql.=' AND id<?'; $params[]=$before; }
    if ($query!=='') { $sql.=" AND subject LIKE ? ESCAPE '!'"; $params[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%'; }
    $stmt=db()->prepare($sql.' ORDER BY id DESC LIMIT 11'); $stmt->execute($params); $events=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $more=count($events)>10; if ($more) array_pop($events);
    foreach ($events as &$event) { $event['fields']=json_decode($event['fields_json'],true) ?: []; unset($event['fields_json']); } unset($event);
    json_response(['ok'=>true,'events'=>$events,'latest'=>$latest,'unread'=>$unread,'last_seen_id'=>$seen,'has_more'=>$more,'next_before'=>$more?(int)end($events)['id']:null]);
} catch (Throwable $error) { error_log('Finance source notifications: '.get_class($error)); json_response(['ok'=>false,'message'=>'No se pudieron cargar las notificaciones.'],500); }
