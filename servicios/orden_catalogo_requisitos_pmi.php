<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_role('Administrador');
require_module_access('requisitos.pmi_individual');

header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    json_response(['ok' => false, 'message' => 'Método no permitido.'], 405);
}
if ($method === 'POST') {
    verify_csrf($_POST['csrf_token'] ?? null);
}

$pdo = db();
try {
    if ($method === 'POST') {
        $pdo->beginTransaction();
    }
    $rows = $pdo->query('SELECT id, name, pmi_sort_order FROM requirements_catalog WHERE status = 1
        ORDER BY (pmi_sort_order = 0), pmi_sort_order, name, id' . ($method === 'POST' ? ' FOR UPDATE' : ''))->fetchAll();
    $ids = array_map('intval', array_column($rows, 'id'));
    $version = hash('sha256', implode(',', $ids));
    if ($method === 'GET') {
        json_response(['ok' => true, 'rows' => $rows, 'version' => $version]);
    }

    $order = json_decode((string) ($_POST['order'] ?? ''), true);
    if (!is_array($order) || !array_is_list($order) || array_filter($order, 'is_int') !== $order) {
        $pdo->rollBack();
        json_response(['ok' => false, 'message' => 'El orden recibido no es válido.'], 422);
    }

    $submittedIds = $order;
    sort($submittedIds);
    sort($ids);
    if (($_POST['version'] ?? '') !== $version || $submittedIds !== $ids) {
        $pdo->rollBack();
        json_response(['ok' => false, 'message' => 'El catálogo cambió. Cierre y vuelva a abrir para cargar el orden actual.'], 409);
    }

    $previousRanks = array_column($rows, 'pmi_sort_order', 'id');
    $update = $pdo->prepare('UPDATE requirements_catalog SET pmi_sort_order = ? WHERE id = ?');
    $changed = false;
    foreach ($order as $index => $id) {
        $rank = $index + 1;
        if ((int) $previousRanks[$id] !== $rank) {
            $update->execute([$rank, $id]);
            $changed = true;
        }
    }
    if ($changed) {
        $pdo->exec('DELETE FROM pmi_requirement_local_orders');
    }
    $pdo->commit();
    json_response(['ok' => true]);
} catch (PDOException $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (in_array((string) $error->getCode(), ['42S22', '42S02'], true)) {
        json_response(['ok' => false, 'message' => 'Falta instalar la actualización del orden de requisitos.'], 503);
    }
    error_log('Orden del catálogo PMI: ' . $error->getCode());
    json_response(['ok' => false, 'message' => 'No se pudo procesar el orden de requisitos.'], 500);
}
