<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('control_personal.reporte_asistencias');
header('Content-Type: application/json; charset=utf-8');
if (!is_admin()) json_response(['ok'=>false,'message'=>'No tiene acceso al historial.'],403);
$worker=filter_var($_GET['worker_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$date=(string)($_GET['date'] ?? '');
$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
$page=max(1,min(10000,(int)($_GET['page'] ?? 1)));
if (!$worker || !$parsed || $parsed->format('Y-m-d') !== $date) json_response(['ok'=>false,'message'=>'Datos inválidos.'],422);
try {
    $pdo=db();
    $exists=$pdo->query("SHOW TABLES LIKE 'attendance_report_change_history'")->fetchColumn() !== false;
    $queries=["SELECT a.id, a.created_at, u.name AS actor, CONCAT('Marcación: ',a.mark_type) AS field_name, CONCAT_WS(' · ',IF(a.previous_time IS NULL,NULL,CONCAT('Hora: ',TIME_FORMAT(a.previous_time,'%H:%i'))),pl.name,a.previous_status) AS before_value, CONCAT_WS(' · ',IF(a.new_time IS NULL,NULL,CONCAT('Hora: ',TIME_FORMAT(a.new_time,'%H:%i'))),nl.name,a.new_status) AS after_value,a.reason FROM attendance_manual_adjustments a LEFT JOIN users u ON u.id=a.adjusted_by_user_id LEFT JOIN attendance_locations pl ON pl.id=a.previous_location_id LEFT JOIN attendance_locations nl ON nl.id=a.new_location_id WHERE a.worker_id=:w1 AND a.mark_date=:d1"];
    $params=['w1'=>(int)$worker,'d1'=>$date];
    $queries[]="SELECT c.id,c.created_at,u.name AS actor,'Calendario laboral' AS field_name,COALESCE(c.previous_name,c.previous_event_type) AS before_value,COALESCE(c.event_name,c.event_type) AS after_value,c.reason FROM attendance_calendar_corrections c LEFT JOIN users u ON u.id=c.adjusted_by_user_id WHERE c.worker_id=:wc AND c.calendar_date=:dc";
    $params+=['wc'=>(int)$worker,'dc'=>$date];
    if ($exists) {
        $queries[]="SELECT h.id,h.created_at,u.name AS actor,h.field_name,h.before_value,h.after_value,NULL AS reason FROM attendance_report_change_history h LEFT JOIN users u ON u.id=h.actor_id WHERE h.worker_id=:w2 AND h.work_date=:d2";
        $params+=['w2'=>(int)$worker,'d2'=>$date];
    }
    $offset=($page-1)*20;
    $stmt=$pdo->prepare('SELECT * FROM ('.implode(' UNION ALL ',$queries).') history ORDER BY created_at DESC,id DESC LIMIT 21 OFFSET '.(int)$offset);
    $stmt->execute($params); $rows=$stmt->fetchAll(); $hasNext=count($rows)>20;
    json_response(['ok'=>true,'items'=>array_slice($rows,0,20),'page'=>$page,'has_next'=>$hasNext,'history_ready'=>$exists]);
} catch (Throwable $e) { error_log('Historial de asistencia: '.$e->getMessage()); json_response(['ok'=>false,'message'=>'No se pudo cargar el historial.'],500); }
