<?php
declare(strict_types=1);

function personal_expense_audit_available(PDO $pdo): bool
{
    try { $pdo->query('SELECT id FROM finance_personal_expense_audit LIMIT 0'); return true; }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return false; throw $error; }
}

/** Una lectura por tabla para todo el lote, dentro de la misma transacción del guardado. */
function personal_expense_audit_snapshot(PDO $pdo, int $workerId, array $dates): array
{
    if (!$pdo->inTransaction()) throw new LogicException('La auditoría requiere una transacción.');
    static $schemaChecked = false;
    if (!$schemaChecked) {
        if (!personal_expense_audit_available($pdo)) throw new DomainException('Instale database/finance_personal_expense_audit.sql antes de guardar cambios.');
        $schemaChecked = true;
    }
    $pdo->prepare('SELECT id FROM workers WHERE id=? FOR UPDATE')->execute([$workerId]);
    $dates = array_values(array_unique($dates));
    if (!$dates || count($dates) > 400) throw new InvalidArgumentException('Fechas de auditoría inválidas.');
    $states = [];
    foreach ($dates as $date) $states[$date] = [
        'amount_override'=>null, 'honorarios'=>null, 'deposit_adjustment'=>'0.00',
        'observations'=>'', 'additional_expense'=>null, 'additional_reason'=>null,
        'expenses'=>[], 'honorario_items'=>[], 'linked_reasons'=>[],
    ];
    $marks = implode(',', array_fill(0, count($dates), '?'));
    $params = [$workerId, ...$dates];
    $stmt = $pdo->prepare("SELECT mark_date,amount_override,honorarios,deposit_adjustment,observations,additional_expense,additional_reason
        FROM finance_personal_per_diem_edits WHERE worker_id=? AND mark_date IN ($marks)");
    $stmt->execute($params);
    foreach ($stmt as $row) {
        $date = $row['mark_date']; unset($row['mark_date']);
        $states[$date] = array_replace($states[$date], $row);
    }
    foreach (['finance_personal_additional_expenses'=>'expenses', 'finance_personal_honorarios_detalle'=>'honorario_items'] as $table=>$key) {
        $stmt = $pdo->prepare("SELECT mark_date,amount,reason FROM $table WHERE worker_id=? AND mark_date IN ($marks) ORDER BY mark_date,sort_order,id");
        $stmt->execute($params);
        foreach ($stmt as $row) $states[$row['mark_date']][$key][] = ['amount'=>$row['amount'], 'reason'=>$row['reason']];
    }
    $stmt = $pdo->prepare("SELECT d.deposit_date,r.deposit_id,r.reason FROM finance_personal_expense_reasons r
        JOIN finance_personal_deposits d ON d.id=r.deposit_id WHERE r.worker_id=? AND d.deposit_date IN ($marks) ORDER BY d.deposit_date,r.deposit_id");
    $stmt->execute($params);
    foreach ($stmt as $row) $states[$row['deposit_date']]['linked_reasons'][] = ['deposit_id'=>(int)$row['deposit_id'], 'reason'=>$row['reason']];
    return $states;
}

function personal_expense_audit_changes(array $before, array $after): array
{
    $changes = [];
    foreach ($after as $field=>$value) {
        if (($before[$field] ?? null) !== $value) $changes[$field] = ['before'=>$before[$field] ?? null, 'after'=>$value];
    }
    return $changes;
}

/** No registra guardados sin cambios. El rollback de gastos revierte también su auditoría. */
function personal_expense_audit_record(PDO $pdo, int $workerId, array $before, array $actor, string $mode): void
{
    $after = personal_expense_audit_snapshot($pdo, $workerId, array_keys($before));
    $save = $pdo->prepare('INSERT INTO finance_personal_expense_audit
        (worker_id,mark_date,actor_user_id,actor_name,actor_role,edit_mode,changes_json) VALUES(?,?,?,?,?,?,?)');
    foreach ($after as $date=>$state) {
        $changes = personal_expense_audit_changes($before[$date], $state);
        if (!$changes) continue;
        $save->execute([$workerId,$date,(int)($actor['id'] ?? 0) ?: null,
            mb_substr((string)($actor['name'] ?? 'Usuario'),0,180),mb_substr((string)($actor['role'] ?? ''),0,80),$mode,
            json_encode($changes,JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
    }
}
