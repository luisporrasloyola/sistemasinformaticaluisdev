<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/finanzas_personal_historial.php';
require_module_access('finanzas.gastos_personal');
header('Cache-Control: private, no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['ok'=>false,'message'=>'Método no permitido.'],405);
$workerId = filter_var($_GET['worker_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$date = (string)($_GET['mark_date'] ?? '');
$parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$date);
$before = filter_var($_GET['before'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
$eventId = filter_var($_GET['event_id'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
if (!$workerId || !$parsed || $parsed->format('Y-m-d') !== $date || $before === false || $eventId === false) json_response(['ok'=>false,'message'=>'Trabajador o fecha no válidos.'],422);
require_personal_own_worker((int)$workerId);
try {
    $events = [];
    $available = personal_expense_audit_available(db());
    if ($available) {
        $stmt = db()->prepare('SELECT id,actor_name,actor_role,edit_mode,changes_json,created_at FROM finance_personal_expense_audit
            WHERE worker_id=? AND mark_date=?' . ($before ? ' AND id < ?' : '') . ' ORDER BY id DESC LIMIT 21');
        $stmt->execute($before ? [$workerId,$date,$before] : [$workerId,$date]);
        foreach ($stmt as $row) {
            $row['changes'] = json_decode($row['changes_json'],true,512,JSON_THROW_ON_ERROR);
            unset($row['changes_json']); $events[]=$row;
        }
    }
    $more = count($events)>20;
    if ($more) array_pop($events);
    $selected = null;
    if ($available && $eventId && !$before) {
        $stmt=db()->prepare('SELECT id,actor_name,actor_role,edit_mode,changes_json,created_at FROM finance_personal_expense_audit WHERE id=? AND worker_id=? AND mark_date=?');
        $stmt->execute([$eventId,$workerId,$date]);
        $selected=$stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($selected) { $selected['changes']=json_decode($selected['changes_json'],true,512,JSON_THROW_ON_ERROR); unset($selected['changes_json']); }
    }
    json_response(['ok'=>true,'events'=>$events,'selected'=>$selected,'has_more'=>$more,
        'next_before'=>$more ? (int)end($events)['id'] : null]);
} catch (Throwable $error) {
    error_log('Personal expense history read failed: ' . get_class($error));
    json_response(['ok'=>false,'message'=>'No se pudo consultar el historial.'],500);
}
