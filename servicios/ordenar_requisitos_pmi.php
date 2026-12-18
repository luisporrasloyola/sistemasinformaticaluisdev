<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_role('Administrador');
require_module_access('requisitos.pmi_individual');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Método no permitido.'], 405);
verify_csrf($_POST['csrf_token'] ?? null);

$workerId = filter_var($_POST['worker_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$positionId = filter_var($_POST['position_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$restoreCatalogOrder = ($_POST['action'] ?? '') === 'restore_catalog_order';
$recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$kind = (string) ($_POST['kind'] ?? '');
$direction = (string) ($_POST['direction'] ?? '');
$targetId = filter_var($_POST['target_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$targetKind = (string) ($_POST['target_kind'] ?? '');
$placement = (string) ($_POST['placement'] ?? '');
$dragMove = $targetId && in_array($targetKind, ['folder', 'record'], true) && in_array($placement, ['before', 'after'], true);
$insideMove = $targetId && $targetKind === 'folder' && $kind === 'record' && $placement === 'inside';
$outsidePlacement = (string) ($_POST['outside_placement'] ?? '');
$outsideMove = $kind === 'record' && $placement === 'outside' && in_array($outsidePlacement, ['before', 'after', 'end'], true)
    && ($outsidePlacement === 'end' || ($targetId && in_array($targetKind, ['folder', 'record'], true)));
$validMove = $recordId && in_array($kind, ['folder', 'record'], true)
    && ($dragMove || $insideMove || $outsideMove || in_array($direction, ['up', 'down'], true));
if (!$workerId || !$positionId || (!$restoreCatalogOrder && !$validMove)) {
    json_response(['ok' => false, 'message' => 'Movimiento inválido.'], 422);
}


require_once __DIR__ . '/../includes/pmi_requirement_order.php';
require_once __DIR__ . '/../includes/pmi_requirement_folder_move.php';

$pdo = db();
try {
    $pdo->beginTransaction();
    $position = $pdo->prepare('SELECT 1 FROM worker_positions WHERE worker_id = ? AND position_id = ? FOR UPDATE');
    $position->execute([$workerId, $positionId]);
    if (!$position->fetchColumn()) throw new RuntimeException('El puesto no pertenece al trabajador.');
    if ($restoreCatalogOrder) {
        pmi_requirement_restore_catalog_order($pdo, (int) $workerId, (int) $positionId);
        $pdo->commit();
        json_response(['ok' => true]);
    }
    $localScopes = [];
    $saveLocalOrder = null;
    try {
        $scopeQuery = $pdo->prepare('SELECT scope_id FROM pmi_requirement_local_orders WHERE worker_id = ? AND position_id = ?');
        $scopeQuery->execute([$workerId, $positionId]);
        $localScopes = array_fill_keys($scopeQuery->fetchAll(PDO::FETCH_COLUMN), true);
        $saveLocalOrder = $pdo->prepare('INSERT IGNORE INTO pmi_requirement_local_orders (worker_id, position_id, scope_id) VALUES (?, ?, ?)');
    } catch (PDOException $error) {
        if ((string) $error->getCode() !== '42S02') {
            throw $error;
        }
    }
    $useRootCatalogOrder = $saveLocalOrder !== null && !isset($localScopes[0]);
    if ($insideMove || $outsideMove) {
        $permission = $pdo->prepare('SELECT requirement_id FROM worker_requirements WHERE id = ? AND worker_id = ? AND position_id = ?');
        $permission->execute([$recordId, $workerId, $positionId]);
        $requirementId = $permission->fetchColumn();
        if (!$requirementId || !current_user_can_document('requisitos.pmi_individual', (int) $requirementId, 'upload')) {
            throw new DomainException('No tiene permiso para organizar este requisito.');
        }
        if ($insideMove) {
            pmi_requirement_add_to_folder($pdo, (int) $workerId, (int) $positionId, (int) $recordId, (int) $targetId, $useRootCatalogOrder);
        } else {
            pmi_requirement_remove_from_folder($pdo, (int) $workerId, (int) $positionId, (int) $recordId, $targetKind, (int) $targetId, $outsidePlacement, $useRootCatalogOrder);
            $saveLocalOrder?->execute([$workerId, $positionId, 0]);
        }
        $pdo->commit();
        json_response($insideMove ? ['ok' => true, 'folder_id' => (int) $targetId] : ['ok' => true]);
    }

    if ($kind === 'folder') {
        $folderExists = $pdo->prepare('SELECT 1 FROM pmi_requirement_folders WHERE id = ? AND worker_id = ? AND position_id = ?');
        $folderExists->execute([$recordId, $workerId, $positionId]);
        if (!$folderExists->fetchColumn()) throw new RuntimeException('La carpeta ya no pertenece a este puesto.');
    }
    if ($kind === 'record') {
        $scope = $pdo->prepare('SELECT fi.folder_id FROM worker_requirements wr LEFT JOIN pmi_requirement_folder_items fi ON fi.requirement_record_id = wr.id WHERE wr.id = ? AND wr.worker_id = ? AND wr.position_id = ?');
        $scope->execute([$recordId, $workerId, $positionId]);
        $folderId = $scope->fetchColumn();
        if ($folderId === false) throw new RuntimeException('El requisito ya no pertenece a este puesto.');
    }
    if ($kind === 'folder' || $folderId === null) {
        $foldersStmt = $pdo->prepare('SELECT id, sort_order FROM pmi_requirement_folders f WHERE worker_id = ? AND position_id = ? AND EXISTS (SELECT 1 FROM pmi_requirement_folder_items fi WHERE fi.folder_id = f.id) ORDER BY CASE WHEN sort_order = 0 THEN 2147483647 ELSE sort_order END, name, id FOR UPDATE');
        $foldersStmt->execute([$workerId, $positionId]);
        $topLevel = [];
        foreach ($foldersStmt as $row) $topLevel[] = ['kind' => 'folder', 'id' => (int) $row['id'], 'sort_order' => (int) $row['sort_order']];
        $catalogOrder = $useRootCatalogOrder ? 'CASE WHEN rc.status = 1 THEN rc.pmi_sort_order ELSE 0 END' : '0';
        $recordsStmt = $pdo->prepare("SELECT wr.id, wr.sort_order, $catalogOrder AS catalog_order FROM worker_requirements wr LEFT JOIN pmi_requirement_folder_items fi ON fi.requirement_record_id = wr.id JOIN requirements_catalog rc ON rc.id = wr.requirement_id WHERE wr.worker_id = ? AND wr.position_id = ? AND fi.folder_id IS NULL ORDER BY CASE WHEN wr.sort_order = 0 THEN 2147483647 ELSE wr.sort_order END, rc.name, wr.id FOR UPDATE");
        $recordsStmt->execute([$workerId, $positionId]);
        foreach ($recordsStmt as $row) $topLevel[] = ['kind' => 'record', 'id' => (int) $row['id'], 'sort_order' => (int) $row['sort_order'], 'catalog_order' => (int) $row['catalog_order']];
        usort($topLevel, static function (array $left, array $right): int {
            $leftOrder = $left['sort_order'] ?: PHP_INT_MAX;
            $rightOrder = $right['sort_order'] ?: PHP_INT_MAX;
            return ($leftOrder <=> $rightOrder) ?: ($left['kind'] === $right['kind'] ? 0 : ($left['kind'] === 'folder' ? -1 : 1));
        });
        $topLevel = pmi_order_catalog_records($topLevel);
        $index = null;
        foreach ($topLevel as $offset => $item) {
            if ($item['kind'] === $kind && $item['id'] === (int) $recordId) { $index = $offset; break; }
        }
        if ($index === null) throw new RuntimeException('El elemento ya no está disponible. Actualice la página.');
        $other = pmi_order_destination($topLevel, $index, $direction, (bool) $dragMove, (int) $targetId, $targetKind, $placement);
        if ($other < 0 || $other >= count($topLevel)) throw new RuntimeException('El elemento ya está en el extremo de la lista.');
        $previousOrder = $topLevel;
        $separatorsStmt = $pdo->prepare("SELECT id, scope_type, after_item_id FROM pmi_requirement_separators WHERE worker_id = ? AND position_id = ? AND scope_id = 0 AND scope_type IN ('folders', 'ungrouped') FOR UPDATE");
        $separatorsStmt->execute([$workerId, $positionId]);
        $separators = $separatorsStmt->fetchAll(PDO::FETCH_ASSOC);
        $parkSeparator = $pdo->prepare('UPDATE pmi_requirement_separators SET after_item_id = ? WHERE id = ?');
        foreach ($separators as $offset => $separator) $parkSeparator->execute([4294967295 - $offset, (int) $separator['id']]);
        $topLevel = pmi_order_insert($topLevel, $index, $other);
        pmi_requirement_write_root_order($pdo, (int) $workerId, (int) $positionId, $topLevel);
        $moveSeparator = $pdo->prepare('UPDATE pmi_requirement_separators SET scope_type = ?, after_item_id = ? WHERE id = ?');
        foreach ($separators as $separator) {
            $anchor = ['kind' => $separator['scope_type'] === 'folders' ? 'folder' : 'record', 'id' => (int) $separator['after_item_id']];
            foreach ($previousOrder as $offset => $previousItem) {
                if ($previousItem['kind'] === $anchor['kind'] && $previousItem['id'] === $anchor['id']) { $anchor = $topLevel[$offset]; break; }
            }
            $moveSeparator->execute([$anchor['kind'] === 'folder' ? 'folders' : 'ungrouped', $anchor['id'], (int) $separator['id']]);
        }
        $saveLocalOrder?->execute([$workerId, $positionId, 0]);
        $pdo->commit();
        json_response(['ok' => true]);
    } else {
        $catalogOrder = $saveLocalOrder !== null && !isset($localScopes[(int) $folderId])
            ? 'CASE WHEN rc.status = 1 AND rc.pmi_sort_order > 0 THEN rc.pmi_sort_order ELSE 2147483647 END, '
            : '';
        $stmt = $pdo->prepare("SELECT wr.id FROM pmi_requirement_folder_items fi JOIN worker_requirements wr ON wr.id = fi.requirement_record_id JOIN requirements_catalog rc ON rc.id = wr.requirement_id WHERE fi.folder_id = ? AND wr.worker_id = ? AND wr.position_id = ? ORDER BY {$catalogOrder}CASE WHEN fi.sort_order = 0 THEN 2147483647 ELSE fi.sort_order END, rc.name, wr.id FOR UPDATE");
        $stmt->execute([(int) $folderId, $workerId, $positionId]);
        $update = $pdo->prepare('UPDATE pmi_requirement_folder_items SET sort_order = ? WHERE requirement_record_id = ? AND folder_id = ?');
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $index = array_search((int) $recordId, $ids, true);
    if ($index === false) throw new RuntimeException('El elemento ya no está disponible. Actualice la página.');
    $other = pmi_order_destination(array_map(static fn(int $id): array => ['kind' => 'record', 'id' => $id], $ids), $index, $direction, (bool) $dragMove, (int) $targetId, $targetKind, $placement);
    if ($other < 0 || $other >= count($ids)) throw new RuntimeException('El elemento ya está en el extremo de la lista.');
    $previousIds = $ids;
    $separatorScope = 'folder';
    $separatorScopeId = (int) $folderId;
    $separatorQuery = $pdo->prepare('SELECT id, after_item_id FROM pmi_requirement_separators WHERE worker_id = ? AND position_id = ? AND scope_type = ? AND scope_id = ? FOR UPDATE');
    $separatorQuery->execute([$workerId, $positionId, $separatorScope, $separatorScopeId]);
    $separatorsToMove = $separatorQuery->fetchAll(PDO::FETCH_ASSOC);
    if ($separatorsToMove) {
        // Apartar primero los anclajes evita conflictos con la clave única durante el intercambio.
        $parkSeparator = $pdo->prepare('UPDATE pmi_requirement_separators SET after_item_id = ? WHERE id = ?');
        foreach ($separatorsToMove as $offset => $separator) {
            $parkSeparator->execute([4294967295 - $offset, (int) $separator['id']]);
        }
    }
    $ids = pmi_order_insert($ids, $index, $other);
    foreach ($ids as $order => $id) {
        $update->execute([$order + 1, $id, (int) $folderId]);
    }
    if ($separatorsToMove) {
        $moveSeparator = $pdo->prepare('UPDATE pmi_requirement_separators SET after_item_id = ? WHERE id = ?');
        foreach ($separatorsToMove as $separator) {
            $previousIndex = array_search((int) $separator['after_item_id'], $previousIds, true);
            $newAnchor = $previousIndex === false ? (int) $separator['after_item_id'] : $ids[$previousIndex];
            $moveSeparator->execute([$newAnchor, (int) $separator['id']]);
        }
    }
    $saveLocalOrder?->execute([$workerId, $positionId, (int) $folderId]);
    $pdo->commit();
    json_response(['ok' => true]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($restoreCatalogOrder && $e instanceof PDOException) {
        if (in_array((string) $e->getCode(), ['42S02', '42S22'], true)) {
            json_response(['ok' => false, 'message' => 'Falta instalar la actualización del orden de requisitos.'], 503);
        }
        error_log('Restaurar orden PMI: ' . $e->getCode());
        json_response(['ok' => false, 'message' => 'No se pudo restaurar el orden de requisitos.'], 500);
    }
    json_response(['ok' => false, 'message' => $e->getMessage()], 400);
}
