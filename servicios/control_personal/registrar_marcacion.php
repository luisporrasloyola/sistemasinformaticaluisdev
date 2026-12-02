<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/attendance_quick_marking.php';
require_module_access('control_personal.control_asistencia');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['ok' => false, 'message' => 'Metodo no permitido.'], 405);
verify_csrf($_POST['csrf_token'] ?? null);

$input = $_POST;
if (is_personal_role()) $input['worker_id'] = (int) current_user_worker_id();
$photo = null;
try {
    $result = attendance_quick_save(db(), $input, new DateTimeImmutable(), static function () use (&$photo, $input): string {
        $data = (string) ($input['photo_data'] ?? '');
        if (!preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,/', $data, $match)) throw new DomainException('Debe capturar una fotografia para marcar asistencia.');
        $binary = base64_decode(substr($data, strpos($data, ',') + 1), true);
        if ($binary === false || strlen($binary) > MAX_UPLOAD_SIZE || !@getimagesizefromstring($binary)) throw new DomainException('No se pudo procesar la fotografia.');
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'marcaciones';
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('No se pudo preparar la fotografia.');
        $ext = $match[1] === 'jpeg' ? 'jpg' : $match[1];
        $photo = 'archivos/marcaciones/' . bin2hex(random_bytes(16)) . '.' . $ext;
        if (file_put_contents($dir . DIRECTORY_SEPARATOR . basename($photo), $binary) === false) throw new RuntimeException('No se pudo guardar la fotografia.');
        return $photo;
    }, (int) (current_user()['id'] ?? 0) ?: null);
    json_response($result);
} catch (Throwable $error) {
    if ($photo) {
        $path = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'marcaciones' . DIRECTORY_SEPARATOR . basename($photo);
        if (is_file($path)) @unlink($path);
    }
    if ($error instanceof DomainException) json_response(['ok' => false, 'refresh_state' => true, 'message' => $error->getMessage()], 409);
    error_log('Error al registrar marcacion por tramos: ' . get_class($error));
    json_response(['ok' => false, 'message' => 'No se pudo registrar la marcacion. Actualice el estado antes de volver a intentarlo.', 'refresh_state' => true], 500);
}
