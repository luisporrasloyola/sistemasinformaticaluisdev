<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/attendance_work_segments.php';

// Solo tablas TEMPORARY de esta conexión: nunca escribe en datos del cliente.
$pdo = db();
if (!attendance_segments_schema_available($pdo)) {
    throw new RuntimeException('La base local necesita el esquema de tramos para ejecutar esta prueba.');
}
$pdo->exec('CREATE TEMPORARY TABLE attendance_marks (
    id INT PRIMARY KEY, marked_at DATETIME NOT NULL) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE attendance_work_segments (
    entry_mark_id INT PRIMARY KEY, exit_mark_id INT NULL, worker_id INT NOT NULL,
    work_date DATE NOT NULL, KEY worker_date(worker_id,work_date)) ENGINE=InnoDB');
$pdo->beginTransaction();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};
$load = static function (array $segments) use ($pdo): void {
    $pdo->exec('DELETE FROM attendance_work_segments');
    $pdo->exec('DELETE FROM attendance_marks');
    $mark = $pdo->prepare('INSERT INTO attendance_marks(id,marked_at) VALUES(?,?)');
    $pair = $pdo->prepare('INSERT INTO attendance_work_segments VALUES(?,?,?,?)');
    $id = 0;
    foreach ($segments as $s) {
        $entryId = ++$id;
        $mark->execute([$entryId, $s[1]]);
        $exitId = null;
        if ($s[2] !== null) {
            $exitId = ++$id;
            $mark->execute([$exitId, $s[2]]);
        }
        $pair->execute([$entryId, $exitId, $s[3] ?? 1, $s[0]]);
    }
};
$validate = static function () use ($pdo): void {
    attendance_segments_assert_chronology($pdo, 1, '2026-12-03');
};
$reject = static function (array $segments, array $words) use ($load, $validate, $check): void {
    $load($segments);
    try {
        $validate();
    } catch (DomainException $e) {
        foreach ($words as $word) $check(str_contains($e->getMessage(), $word), 'Falta detalle del conflicto: ' . $word);
        $check(str_contains($e->getMessage(), 'No se guardaron los cambios.'), 'Debe aclarar que se revierte.');
        return;
    }
    throw new RuntimeException('No se rechazó el conflicto real.');
};
$target = ['2026-12-03', '2026-12-03 08:00:00', '2026-12-03 17:30:00'];
$neighborA = ['2026-12-02', '2026-12-02 08:00:00', '2026-12-02 17:30:00'];
$neighborB = ['2026-12-02', '2026-12-02 10:00:00', '2026-12-02 12:00:00'];
try {
    $load([]);
    $validate();
    $check(true, 'Una fecha sin tramos no tiene cruces.');

    // Caso reportado: la hora visible era correcta, pero la fecha de salida no.
    $reject([['2026-12-02', '2026-12-02 07:30:00', '2026-12-03 17:30:00'], $target],
        ['02/12/2026 07:30', '03/12/2026 17:30']);
    $pdo->exec("UPDATE attendance_marks SET marked_at='2026-12-02 17:30:00' WHERE id=2");
    $validate();
    $check(true, 'Corregir la fecha de salida del 02/12 permite guardar el 03/12 sin eliminar la validación.');

    // Reproduce el falso bloqueo original: 03/12 vacío y cruces solo en 02/12.
    $load([$neighborA, $neighborB]);
    $validate();
    $check(true, 'Los conflictos exclusivamente vecinos no bloquean una fecha vacía.');
    $load([$neighborA, $neighborB, $target]);
    $validate();
    $check(true, 'Una jornada nueva válida no depende de corregir cruces ajenos.');
    $load([$target, ['2026-12-04', '2026-12-04 08:00:00', '2026-12-04 17:00:00'],
        ['2026-12-04', '2026-12-04 09:00:00', '2026-12-04 11:00:00']]);
    $validate();
    $check(true, 'Tampoco bloquea por conflictos exclusivos del día siguiente.');

    $reject([$target, ['2026-12-03', '2026-12-03 16:00:00', '2026-12-03 18:00:00']],
        ['horarios que se cruzan', '03/12/2026 08:00', '03/12/2026 17:30', '03/12/2026 16:00', '03/12/2026 18:00']);
    $reject([['2026-12-02', '2026-12-02 22:00:00', '2026-12-03 09:00:00'], $target],
        ['02/12/2026 22:00', '03/12/2026 09:00', '03/12/2026 08:00']);
    $reject([['2026-12-03', '2026-12-03 22:00:00', '2026-12-04 09:00:00'],
        ['2026-12-04', '2026-12-04 08:00:00', '2026-12-04 17:30:00']],
        ['03/12/2026 22:00', '04/12/2026 09:00', '04/12/2026 08:00']);

    // El intervalo más largo no debe perderse ante uno anidado de otra fecha.
    $reject([['2026-12-02', '2026-12-02 08:00:00', '2026-12-03 10:00:00'], $neighborB, $target],
        ['02/12/2026 08:00', '03/12/2026 10:00', '03/12/2026 08:00']);

    $load([['2026-12-02', '2026-12-02 22:00:00', '2026-12-03 08:00:00'], $target]);
    $validate();
    $check(true, 'Los horarios contiguos no se superponen.');
    $load([$target, ['2026-12-03', '2026-12-03 18:00:00', null]]);
    $validate();
    $check(true, 'El último tramo puede estar abierto.');
    $reject([['2026-12-02', '2026-12-02 08:00:00', null], $target],
        ['entrada del 02/12/2026 08:00 sin salida', '03/12/2026 08:00', 'Complete o corrija']);
    $reject([['2026-12-03', '2026-12-03 08:00:00', '2026-12-03 07:00:00']],
        ['salida del 03/12/2026 07:00', 'entrada del 03/12/2026 08:00']);
    $load([$target, ['2026-12-03', '2026-12-03 09:00:00', '2026-12-03 18:00:00', 2]]);
    $validate();
    $check(true, 'No mezclar trabajadores.');

    $pdo->exec('SAVEPOINT correction_rollback');
    $pdo->exec("UPDATE attendance_marks SET marked_at='2026-12-03 07:00:00' WHERE id=2");
    try { $validate(); throw new RuntimeException('La corrección inválida debe fallar.'); }
    catch (DomainException) { $pdo->exec('ROLLBACK TO SAVEPOINT correction_rollback'); }
    $check($pdo->query('SELECT marked_at FROM attendance_marks WHERE id=2')->fetchColumn() === $target[2],
        'El rollback debe conservar la marcación original.');
    $validate();
    $validate();
    $check(true, 'La validación repetida no altera datos.');
} finally {
    $pdo->rollBack();
    $pdo->exec('DROP TEMPORARY TABLE attendance_work_segments,attendance_marks');
}
echo "OK: $checks comprobaciones; solo tablas temporales, cambios revertidos.\n";
