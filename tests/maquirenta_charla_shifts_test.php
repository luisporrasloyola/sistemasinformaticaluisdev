<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

function shift_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

// Ejecuta las consultas reales de pantalla y Excel, sin sus cabeceras ni descargas.
function shift_valuation_groups(string $shift, bool $excel = false, string $testSite = 'ventanilla'): array
{
    $_GET = ['mes' => '2090-01', 'sede' => $testSite, 'turno' => $shift];
    $file = $excel ? '/servicios/empresa_maquirenta/descargar_valorizaciones_excel.php' : '/modulos/empresa_maquirenta/valorizaciones.php';
    $source = file_get_contents(dirname(__DIR__) . $file);
    $start = strpos($source, $excel ? '$site = ' : '$month = ');
    $end = strpos($source, $excel ? '$clean = ' : 'function valuation_input_number');
    eval(substr($source, $start, $end - $start));
    return $groups;
}

$pdo = db();
$testSite = (string) ($argv[1] ?? 'ventanilla');
shift_check(in_array($testSite, ['ventanilla', 'santa_rosa'], true), 'Invalid test site.');
$tablePrefix = $testSite === 'santa_rosa' ? 'empresa_maquirenta_santa_rosa_charla_preoperacional' : 'empresa_maquirenta_charla_preoperacional';
$pdo->beginTransaction();
try {
    $name = 'TestTurno_' . bin2hex(random_bytes(5));
    $insertMachine = $pdo->prepare('INSERT INTO ' . $tablePrefix . '_maquinarias(nombre,turno) VALUES (?,?)');
    $insertRecord = $pdo->prepare('INSERT INTO ' . $tablePrefix . '(maquinaria_tipo_id,fecha) VALUES (?,?)');
    $recordIds = [];
    foreach (['dia', 'noche'] as $shift) {
        $insertMachine->execute([$name, $shift]);
        $machineId = (int) $pdo->lastInsertId();
        $insertRecord->execute([$machineId, '2090-01-10']);
        $recordIds[$shift] = (int) $pdo->lastInsertId();
        $tariff = $shift === 'dia' ? 50 : 75;
        $pdo->prepare("INSERT INTO empresa_maquirenta_valorizacion_supervisor(central,fecha,turno,tarifa_supervisor) VALUES (?,'2090-01-10',?,?) ON DUPLICATE KEY UPDATE tarifa_supervisor=VALUES(tarifa_supervisor)")->execute([$testSite, $shift, $tariff]);
        $pdo->prepare("INSERT INTO empresa_maquirenta_valorizacion_detalles(central,fecha,turno,descuento) VALUES (?,'2090-01-10',?,?) ON DUPLICATE KEY UPDATE descuento=VALUES(descuento)")->execute([$testSite, $shift, $tariff]);
        $pdo->prepare("INSERT INTO empresa_maquirenta_valorizacion_ajustes_dia(central,fecha,turno,costo_supervisor,total) VALUES (?,'2090-01-10',?,?,?) ON DUPLICATE KEY UPDATE costo_supervisor=VALUES(costo_supervisor),total=VALUES(total)")->execute([$testSite, $shift, $tariff, $tariff * 10]);
    }
    foreach ([false, true] as $excel) {
        foreach (['dia', 'noche', 'ambos'] as $shift) {
            $found = [];
            $groupCount = 0;
            foreach (shift_valuation_groups($shift, $excel, $testSite) as $group) {
                $matched = false;
                foreach ($group as $row) {
                    if ($row['equipo'] !== $name) continue;
                    $found[] = $row['turno'];
                    $expected = $row['turno'] === 'dia' ? 50 : 75;
                    shift_check((float) $row['tarifa_supervisor'] === (float) $expected, 'Supervisor leaked between shifts.');
                    shift_check((float) $row['descuento'] === (float) $expected, 'Discount leaked between shifts.');
                    shift_check((float) $row['ajuste_total'] === (float) ($expected * 10), 'Total adjustment leaked between shifts.');
                    $matched = true;
                }
                if ($matched) $groupCount++;
            }
            sort($found);
            shift_check($found === ($shift === 'ambos' ? ['dia', 'noche'] : [$shift]), 'Shift filter failed in ' . ($excel ? 'Excel' : 'screen'));
            shift_check($groupCount === ($shift === 'ambos' ? 2 : 1), 'Day and night were merged in one daily group.');
        }
    }
    echo "OK: same machinery/date in both shifts, independent rates/discounts/totals, day/night/both filters and Excel verified. All test records rolled back.\n";
} finally {
    $pdo->rollBack();
}
