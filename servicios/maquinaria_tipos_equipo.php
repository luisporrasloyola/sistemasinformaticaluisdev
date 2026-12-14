<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_module_access('maquinaria.datos_generales');
verify_csrf($_POST['csrf_token'] ?? null);

$action = (string) ($_POST['action'] ?? '');
if ($action === 'add') {
    $name = preg_replace('/\s+/u', ' ', trim((string) ($_POST['name'] ?? ''))) ?? '';
    if ($name === '' || mb_strlen($name, 'UTF-8') > 150) json_response(['ok'=>false, 'message'=>'Ingrese un nombre de hasta 150 caracteres.'], 400);
    $stmt = db()->prepare('INSERT INTO maquinaria_tipos_equipo (nombre, activo) VALUES (?, 1) ON DUPLICATE KEY UPDATE activo=1, id=LAST_INSERT_ID(id)');
    $stmt->execute([$name]);
    $stmt = db()->prepare('SELECT nombre FROM maquinaria_tipos_equipo WHERE id=?');
    $stmt->execute([(int) db()->lastInsertId()]);
    json_response(['ok'=>true, 'name'=>$stmt->fetchColumn()]);
}
if ($action === 'delete') {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '') json_response(['ok'=>false, 'message'=>'Seleccione un equipo del catálogo.'], 400);
    $stmt = db()->prepare('UPDATE maquinaria_tipos_equipo SET activo=0 WHERE nombre=? AND activo=1');
    $stmt->execute([$name]);
    if (!$stmt->rowCount()) json_response(['ok'=>false, 'message'=>'El equipo no está en el catálogo.'], 404);
    json_response(['ok'=>true]);
}
json_response(['ok'=>false, 'message'=>'Acción no válida.'], 400);
