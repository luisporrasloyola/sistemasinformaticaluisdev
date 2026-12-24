<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('empresa_maquirenta.valorizaciones');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Método no permitido.'], 405);
verify_csrf($_POST['csrf_token'] ?? null);

$action = (string) ($_POST['accion'] ?? '');
try {
    if ($action === 'crear') {
        $name = trim((string) ($_POST['nombre'] ?? ''));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 100) json_response(['ok' => false, 'message' => 'Ingrese un nombre de hasta 100 caracteres.'], 422);
        $stmt = db()->prepare('INSERT INTO empresa_maquirenta_valorizacion_campos (nombre) VALUES (?)');
        $stmt->execute([$name]);
        json_response(['ok' => true]);
    }
    $tables = ['ventanilla' => 'empresa_maquirenta_charla_preoperacional', 'santa_rosa' => 'empresa_maquirenta_santa_rosa_charla_preoperacional'];
    $site = (string) ($_POST['sede'] ?? '');
    $record = filter_var($_POST['charla_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $field = filter_var($_POST['campo_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $value = trim((string) ($_POST['valor'] ?? ''));
    if ($action !== 'valor' || !isset($tables[$site]) || !$record || !$field || ($value !== '' && (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value) || (float) $value > 999999.99))) {
        json_response(['ok' => false, 'message' => 'Ingrese un importe válido.'], 422);
    }
    $stmt = db()->prepare("SELECT 1 FROM {$tables[$site]} c JOIN empresa_maquirenta_valorizacion_campos f ON f.id = ? LEFT JOIN empresa_maquirenta_valorizacion_bloqueos b ON b.central = ? AND b.charla_id = c.id WHERE c.id = ? AND COALESCE(b.bloqueado, 0) = 0");
    $stmt->execute([$field, $site, $record]);
    if (!$stmt->fetchColumn()) json_response(['ok' => false, 'message' => 'El registro no está disponible.'], 404);
    if ($value === '') {
        $stmt = db()->prepare('DELETE FROM empresa_maquirenta_valorizacion_campo_valores WHERE campo_id = ? AND central = ? AND charla_id = ?');
        $stmt->execute([$field, $site, $record]);
    } else {
        $stmt = db()->prepare('INSERT INTO empresa_maquirenta_valorizacion_campo_valores (campo_id, central, charla_id, valor) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
        $stmt->execute([$field, $site, $record, $value]);
    }
    json_response(['ok' => true, 'value' => $value]);
} catch (PDOException $e) {
    error_log('Error en campos adicionales de valorización: ' . $e->getCode());
    json_response(['ok' => false, 'message' => $e->getCode() === '23000' ? 'Ya existe un campo con ese nombre.' : 'No se pudo guardar el campo.'], 500);
}
