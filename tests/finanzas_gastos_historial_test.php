<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/finanzas_personal_historial.php';
$pdo=db();
if (!personal_expense_audit_available($pdo)) throw new RuntimeException('Instale database/finance_personal_expense_audit.sql.');
$checks=0;
$check=static function(bool $ok,string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message); ++$checks;
};
$token='HISTORIAL_' . bin2hex(random_bytes(6));
$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workers(full_name,document_type,document_number) VALUES(?,?,?)')->execute([$token,'DNI',$token]);
    $worker=(int)$pdo->lastInsertId();
    $before=personal_expense_audit_snapshot($pdo,$worker,['2026-12-01','2026-12-02']);
    $pdo->prepare("INSERT INTO finance_personal_per_diem_edits(worker_id,mark_date,amount_override,honorarios,deposit_adjustment,observations)
        VALUES(?,'2026-12-01',30,10,5,'Prueba <texto>')")->execute([$worker]);
    $pdo->prepare("INSERT INTO finance_personal_additional_expenses(worker_id,mark_date,sort_order,amount,reason)
        VALUES(?,'2026-12-01',0,20,'Pasaje')")->execute([$worker]);
    $pdo->prepare("INSERT INTO finance_personal_honorarios_detalle(worker_id,mark_date,sort_order,amount,reason)
        VALUES(?,'2026-12-01',0,10,'Servicio')")->execute([$worker]);
    $actor=['id'=>0,'name'=>'Usuario de prueba','role'=>'Administrador'];
    personal_expense_audit_record($pdo,$worker,$before,$actor,'individual');
    $read=$pdo->prepare('SELECT * FROM finance_personal_expense_audit WHERE worker_id=? ORDER BY id');
    $read->execute([$worker]); $events=$read->fetchAll();
    $check(count($events)===1,'Solo auditar fechas con cambios.');
    $event=$events[0]; $changes=json_decode($event['changes_json'],true,512,JSON_THROW_ON_ERROR);
    $check($event['actor_name']===$actor['name'] && $event['actor_role']==='Administrador' && $event['edit_mode']==='individual','Identificar usuario, rol y tipo.');
    $check($changes['amount_override']===['before'=>null,'after'=>'30.00'],'Preservar viático anterior y nuevo.');
    $check($changes['deposit_adjustment']['after']==='5.00','Auditar ajustes de depósitos.');
    $check($changes['expenses']['after'][0]===['amount'=>'20.00','reason'=>'Pasaje'],'Conservar importes y motivos de gastos.');
    $check($changes['honorario_items']['after'][0]['reason']==='Servicio','Conservar detalle de honorarios.');
    $check($changes['observations']['after']==='Prueba <texto>','Conservar observaciones como texto.');
    $before=personal_expense_audit_snapshot($pdo,$worker,['2026-12-01','2026-12-02']);
    personal_expense_audit_record($pdo,$worker,$before,$actor,'masiva');
    $read->execute([$worker]);
    $check(count($read->fetchAll())===1,'Guardar sin cambios no agrega historial.');
    $pdo->prepare("UPDATE finance_personal_additional_expenses SET reason='Taxi' WHERE worker_id=?")->execute([$worker]);
    $pdo->prepare("INSERT INTO finance_personal_per_diem_edits(worker_id,mark_date,amount_override,observations) VALUES(?,'2026-12-02',0,'')")->execute([$worker]);
    personal_expense_audit_record($pdo,$worker,$before,$actor,'masiva');
    $read->execute([$worker]); $events=$read->fetchAll();
    $check(count($events)===3,'Una edición masiva registra cada fecha modificada.');
    $change=json_decode($events[1]['changes_json'],true,512,JSON_THROW_ON_ERROR);
    $check($change['expenses']['before'][0]['reason']==='Pasaje' && $change['expenses']['after'][0]['reason']==='Taxi','Distinguir modificación de motivos.');
    $change=json_decode($events[2]['changes_json'],true,512,JSON_THROW_ON_ERROR);
    $check($change['amount_override']['before']===null && $change['amount_override']['after']==='0.00','Distinguir cero explícito de importe automático.');
} finally { $pdo->rollBack(); }
$read=$pdo->prepare('SELECT COUNT(*) FROM finance_personal_expense_audit WHERE worker_id=?'); $read->execute([$worker]);
$check((int)$read->fetchColumn()===0,'El rollback de gastos revierte el historial.');
echo "Historial de gastos: $checks comprobaciones; datos ficticios revertidos.\n";
