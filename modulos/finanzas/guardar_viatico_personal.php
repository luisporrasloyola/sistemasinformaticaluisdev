<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/finanzas_depositos_personal_match.php';
require_once __DIR__ . '/../../includes/finanzas_personal_edicion_autorizacion.php';
require_once __DIR__ . '/../../includes/finanzas_personal_motivos_gastos.php';
require_once __DIR__ . '/../../includes/finanzas_personal_fechas_iniciales.php';
require_once __DIR__ . '/../../includes/finanzas_personal_historial.php';
require_module_access('finanzas.gastos_personal');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Método no permitido.'], 405);
verify_csrf($_POST['csrf_token'] ?? null);

$workerId = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (is_personal_role()) require_personal_own_worker((int) $workerId);
$markDate = (string) ($_POST['mark_date'] ?? '');
$amountText = trim((string) ($_POST['amount_override'] ?? ''));
$honorariosText = trim((string) ($_POST['honorarios'] ?? ''));
$honorarioItems = null;
if (isset($_POST['honorario_items'])) {
    $honorarioItems = json_decode((string) $_POST['honorario_items'], true);
    if (!is_array($honorarioItems) || !array_is_list($honorarioItems) || count($honorarioItems) > 30) {
        json_response(['ok' => false, 'message' => 'La lista de honorarios no es válida.'], 422);
    }
    $honorarioCents = 0;
    foreach ($honorarioItems as $item) {
        if (!is_array($item) || !is_scalar($item['amount'] ?? null) || !is_string($item['reason'] ?? null)
            || !preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', trim((string) $item['amount']))
            || (float) $item['amount'] > 999999.99 || mb_strlen(trim($item['reason'])) > 1000) {
            json_response(['ok' => false, 'message' => 'Revise los importes y motivos de honorarios.'], 422);
        }
        $honorarioCents += (int) round((float) $item['amount'] * 100);
    }
    if ($honorarioCents > 99999999) json_response(['ok' => false, 'message' => 'El total de honorarios excede el máximo permitido.'], 422);
    $honorariosText = $honorarioItems ? number_format($honorarioCents / 100, 2, '.', '') : '';
}
$additionalText = trim((string) ($_POST['additional_expense'] ?? ''));
$additionalReason = trim((string) ($_POST['additional_reason'] ?? ''));
$observations = trim((string) ($_POST['observations'] ?? ''));
$newObservation = trim((string) ($_POST['new_observation'] ?? ''));
$directObservations = isset($_POST['observations_direct']) ? trim((string) $_POST['observations_direct']) : null;
$reasonOnly = (string) ($_POST['reason_only'] ?? '') === '1';
$depositChanged = (string) ($_POST['deposit_changed'] ?? '') === '1';
$depositAdjustment = trim((string) ($_POST['deposit_adjustment'] ?? '0'));
if ($depositChanged && (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $depositAdjustment) || (float) $depositAdjustment > 999999999.99)) {
    json_response(['ok' => false, 'message' => 'Ingrese un importe adicional válido para depósitos.'], 422);
}
$expenseItems = null;
try {
    $linkedReasons = personal_expense_linked_reasons($_POST['linked_expenses'] ?? '[]');
} catch (InvalidArgumentException $error) {
    json_response(['ok' => false, 'message' => $error->getMessage()], 422);
}
if (isset($_POST['additional_expenses'])) {
    $expenseItems = json_decode((string) $_POST['additional_expenses'], true);
    if (!is_array($expenseItems) || !array_is_list($expenseItems) || count($expenseItems) > 30) {
        json_response(['ok' => false, 'message' => 'La lista de gastos adicionales no es válida.'], 422);
    }
    foreach ($expenseItems as $item) {
        if (!is_array($item) || !isset($item['amount'], $item['reason']) || !is_scalar($item['amount']) || !is_string($item['reason'])) {
            json_response(['ok' => false, 'message' => 'Revise los gastos adicionales.'], 422);
        }
        $expenseAmount = trim((string) $item['amount']);
        $expenseReason = trim($item['reason']);
        if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $expenseAmount) || (float) $expenseAmount > 999999.99 || mb_strlen($expenseReason) > 1000) {
            json_response(['ok' => false, 'message' => 'Cada gasto debe tener un importe válido; el motivo puede quedar vacío.'], 422);
        }
    }
}

if (!$workerId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $markDate) || DateTimeImmutable::createFromFormat('!Y-m-d', $markDate)?->format('Y-m-d') !== $markDate) {
    json_response(['ok' => false, 'message' => 'Trabajador o fecha no válidos.'], 422);
}
if ($amountText !== '' && (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $amountText) || (float) $amountText > 999999.99)) {
    json_response(['ok' => false, 'message' => 'Ingrese un importe válido de hasta dos decimales.'], 422);
}
if ($honorariosText !== '' && (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $honorariosText) || (float) $honorariosText > 999999.99)) {
    json_response(['ok' => false, 'message' => 'Ingrese honorarios válidos de hasta dos decimales.'], 422);
}
if ($additionalText !== '' && (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $additionalText) || (float) $additionalText > 999999.99)) {
    json_response(['ok' => false, 'message' => 'Ingrese un gasto adicional válido de hasta dos decimales.'], 422);
}
if (mb_strlen($additionalReason) > 1000 || ($additionalText === '' && $additionalReason !== '')) {
    json_response(['ok' => false, 'message' => 'Ingrese el importe del gasto adicional o quite su motivo.'], 422);
}
if ($directObservations !== null && mb_strlen($directObservations) > 10000) {
    json_response(['ok' => false, 'message' => 'La observación no puede superar los 10000 caracteres.'], 422);
}
if ($directObservations === null && (mb_strlen($newObservation) > 1000 || mb_strlen($observations) > 10000)) {
    json_response(['ok' => false, 'message' => 'La observación no puede superar su límite de caracteres.'], 422);
}

try {
    $mark = db()->prepare('SELECT 1 FROM attendance_marks WHERE worker_id = ? AND mark_date = ? LIMIT 1');
    $mark->execute([$workerId, $markDate]);
    if (!$mark->fetchColumn() && !personal_expense_is_initial_day($markDate)) {
        $depositStmt = db()->prepare('SELECT creditor, depositor, worker_id FROM finance_personal_deposits WHERE deposit_date = ?');
        $depositStmt->execute([$markDate]);
        $workers = personal_deposit_workers();
        $hasDeposit = false;
        foreach ($depositStmt as $deposit) {
            $isCreditor = $deposit['worker_id'] !== null ? (int) $deposit['worker_id'] === $workerId
                : personal_deposit_unique_worker_id((string) $deposit['creditor'], $workers) === $workerId;
            if ($isCreditor || personal_expense_depositor_worker_id((string) ($deposit['depositor'] ?? ''), $workers) === $workerId) {
                $hasDeposit = true;
                break;
            }
        }
        if (!$hasDeposit) json_response(['ok' => false, 'message' => 'No hay marcación ni depósito para esa fecha.'], 404);
    }

    if ($directObservations !== null) {
        $combined = $directObservations;
    } else {
        $author = trim((string) (current_user()['name'] ?? 'Usuario'));
        $entry = $newObservation === '' ? '' : date('d/m/Y H:i') . ' · ' . $author . ': ' . $newObservation;
        $combined = $entry === '' ? $observations : ($observations === '' ? $entry : $observations . "\n" . $entry);
    }
    if (mb_strlen($combined) > 10000) json_response(['ok' => false, 'message' => 'El campo de observaciones alcanzó su límite.'], 422);

    db()->beginTransaction();
    $auditBefore = personal_expense_audit_snapshot(db(), (int) $workerId, [$markDate]);
    $lockedRecord = personal_expense_locked_record(db(), (int) $workerId, [$markDate]);
    if ($lockedRecord !== null) {
        db()->rollBack();
        json_response(['ok' => false, 'message' => personal_expense_locked_message($lockedRecord)], 403);
    }
    if ($depositChanged) {
        $saveDepositAdjustment = db()->prepare('INSERT INTO finance_personal_per_diem_edits
            (worker_id, mark_date, amount_override, honorarios, additional_expense, additional_reason, observations, updated_by_user_id, deposit_adjustment)
            VALUES (?, ?, NULL, NULL, NULL, NULL, \'\', ?, ?)
            ON DUPLICATE KEY UPDATE deposit_adjustment = VALUES(deposit_adjustment)');
        $saveDepositAdjustment->execute([$workerId, $markDate, (int) (current_user()['id'] ?? 0) ?: null, number_format((float) $depositAdjustment, 2, '.', '')]);
    }
    if (!$reasonOnly) {
        $save = db()->prepare('INSERT INTO finance_personal_per_diem_edits (worker_id, mark_date, amount_override, honorarios, additional_expense, additional_reason, observations, updated_by_user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE amount_override = VALUES(amount_override), honorarios = VALUES(honorarios), additional_expense = VALUES(additional_expense), additional_reason = VALUES(additional_reason), observations = VALUES(observations), updated_by_user_id = VALUES(updated_by_user_id)');
        $save->execute([$workerId, $markDate, $amountText === '' ? null : number_format((float) $amountText, 2, '.', ''), $honorariosText === '' ? null : number_format((float) $honorariosText, 2, '.', ''), $expenseItems !== null || $additionalText === '' ? null : number_format((float) $additionalText, 2, '.', ''), $expenseItems !== null || $additionalReason === '' ? null : $additionalReason, $combined, (int) (current_user()['id'] ?? 0) ?: null]);
        if ($expenseItems !== null) {
            $delete = db()->prepare('DELETE FROM finance_personal_additional_expenses WHERE worker_id = ? AND mark_date = ?');
            $delete->execute([$workerId, $markDate]);
            $insert = db()->prepare('INSERT INTO finance_personal_additional_expenses (worker_id, mark_date, sort_order, amount, reason) VALUES (?, ?, ?, ?, ?)');
            foreach ($expenseItems as $index => $item) {
                $insert->execute([$workerId, $markDate, $index, number_format((float) $item['amount'], 2, '.', ''), trim($item['reason'])]);
            }
        }
        if ($honorarioItems !== null) {
            $deleteHonorarios = db()->prepare('DELETE FROM finance_personal_honorarios_detalle WHERE worker_id = ? AND mark_date = ?');
            $deleteHonorarios->execute([$workerId, $markDate]);
            $insertHonorarios = db()->prepare('INSERT INTO finance_personal_honorarios_detalle (worker_id, mark_date, sort_order, amount, reason) VALUES (?, ?, ?, ?, ?)');
            foreach ($honorarioItems as $index => $item) {
                $insertHonorarios->execute([$workerId, $markDate, $index, number_format((float) $item['amount'], 2, '.', ''), trim($item['reason'])]);
            }
        }
    }
    if ($linkedReasons) personal_expense_save_linked_reasons(db(), (int) $workerId, $markDate, $linkedReasons, personal_deposit_workers());
    personal_expense_audit_record(db(), (int) $workerId, $auditBefore, current_user() ?? [], 'individual');
    db()->commit();
    json_response(['ok' => true]);
} catch (DomainException $error) {
    if (db()->inTransaction()) db()->rollBack();
    json_response(['ok' => false, 'message' => $error->getMessage()], 409);
} catch (PDOException $error) {
    if (db()->inTransaction()) db()->rollBack();
    json_response(['ok' => false, 'message' => 'No se pudo guardar el viático.'], 500);
}
