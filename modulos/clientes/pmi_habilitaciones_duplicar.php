<?php
// Se ejecuta únicamente desde el controlador autenticado de habilitaciones.
$pdo = db();
$copies = [];
$copyFile = static function (?string $path) use (&$copies): ?string {
    if (!$path) return null;
    $root = realpath(UPLOAD_PATH);
    $source = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
    if (!$root || !$source || !is_file($source) || !str_starts_with($source, $root . DIRECTORY_SEPARATOR)) {
        throw new DomainException('No se encontró un archivo de la habilitación; no se creó la copia.');
    }
    $extension = pathinfo($source, PATHINFO_EXTENSION);
    $destination = dirname($source) . DIRECTORY_SEPARATOR . 'copia_' . bin2hex(random_bytes(16)) . ($extension !== '' ? '.' . $extension : '');
    if (!copy($source, $destination)) throw new DomainException('No se pudo copiar un archivo; no se creó la habilitación.');
    $relative = 'archivos/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($destination, strlen($root) + 1));
    $copies[] = $relative;
    return $relative;
};
try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM client_pmi_habilitations WHERE id=? AND client_id=? AND project_id=? AND is_hidden=0 FOR UPDATE');
    $stmt->execute([$id, $clientId, $projectId]);
    $source = $stmt->fetch();
    if (!$source) throw new DomainException('Habilitación no encontrada.');
    $members = [$source];
    $title = $source['group_title'];
    if ($source['area'] === 'personal' && $source['habilitation_type'] === 'grupal') {
        $stmt = $pdo->prepare("SELECT * FROM client_pmi_habilitations WHERE client_id=? AND project_id=? AND area='personal' AND habilitation_type='grupal' AND group_title=? AND is_hidden=0 ORDER BY id FOR UPDATE");
        $stmt->execute([$clientId, $projectId, $title]);
        $members = $stmt->fetchAll();
        $base = mb_substr((string) $title, 0, 130);
        $n = 1;
        $check = $pdo->prepare("SELECT 1 FROM client_pmi_habilitations WHERE client_id=? AND project_id=? AND area='personal' AND habilitation_type='grupal' AND group_title=? AND is_hidden=0 LIMIT 1");
        do { $newTitle = $base . ' - Copia' . ($n > 1 ? ' ' . $n : ''); $check->execute([$clientId, $projectId, $newTitle]); ++$n; } while ($check->fetchColumn());
        $title = $newTitle;
    }
    $insert = $pdo->prepare('INSERT INTO client_pmi_habilitations (client_id,project_id,area,subject_id,habilitation_type,group_title,has_pass,pass_file_path,has_validity,registration_date,start_date,end_date,registered_by_user_id,pass_registration_date,pass_start_date,pass_end_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $fileMap = [];
    foreach ($members as $member) {
        $pass = $member['pass_file_path'];
        if ($pass && !isset($fileMap[$pass])) $fileMap[$pass] = $copyFile($pass);
        $insert->execute([$clientId,$projectId,$member['area'],$member['subject_id'],$member['habilitation_type'],$title,$member['has_pass'],$pass ? $fileMap[$pass] : null,$member['has_validity'],$member['registration_date'],$member['start_date'],$member['end_date'],(int) ($_SESSION['user']['id'] ?? 0) ?: null,$member['pass_registration_date'],$member['pass_start_date'],$member['pass_end_date']]);
        $newId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO client_pmi_habilitation_positions (habilitation_id,position_id) SELECT ?,position_id FROM client_pmi_habilitation_positions WHERE habilitation_id=?')->execute([$newId,$member['id']]);
        foreach (['client_pmi_habilitation_formats' => ['catalog_id'], 'client_pmi_custom_requirement_records' => ['position_id','requirement_id']] as $table => $keys) {
            $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE habilitation_id=?");
            $stmt->execute([$member['id']]);
            foreach ($stmt->fetchAll() as $record) {
                $columns = array_merge(['habilitation_id'], $keys, ['registration_date','start_date','end_date','file_path','registered_by_user_id']);
                $values = [$newId];
                foreach ($keys as $key) $values[] = $record[$key];
                array_push($values, $record['registration_date'], $record['start_date'], $record['end_date'], $copyFile($record['file_path']), $record['registered_by_user_id']);
                $pdo->prepare('INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')')->execute($values);
            }
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    foreach ($copies as $path) delete_uploaded_file($path);
    if ($e instanceof DomainException) throw $e;
    throw new DomainException('No se pudo duplicar la habilitación. Verifique los archivos y vuelva a intentarlo.');
}
