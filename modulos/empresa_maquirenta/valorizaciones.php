<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('empresa_maquirenta.valorizaciones');

$month = (string) ($_GET['mes'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
$site = (string) ($_GET['sede'] ?? 'ventanilla');
if (!in_array($site, ['ventanilla', 'santa_rosa', 'consolidado'], true)) $site = 'ventanilla';
$siteName = ['ventanilla' => 'Ventanilla', 'santa_rosa' => 'Santa Rosa', 'consolidado' => 'ambas centrales'][$site];
$shift = (string) ($_GET['turno'] ?? 'dia');
if (!in_array($shift, ['dia', 'noche', 'ambos'], true)) $shift = 'dia';
$showExcluded = is_admin() && ($_GET['mostrar_excluidos'] ?? '') === '1';
$sources = [
    'ventanilla' => ['charla' => 'empresa_maquirenta_charla_preoperacional', 'equipment' => 'empresa_maquirenta_charla_preoperacional_maquinarias', 'name' => 'Ventanilla'],
    'santa_rosa' => ['charla' => 'empresa_maquirenta_santa_rosa_charla_preoperacional', 'equipment' => 'empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias', 'name' => 'Santa Rosa'],
];
$start = $month . '-01';
$end = (new DateTimeImmutable($start))->format('Y-m-t');
$dateFrom = trim((string) ($_GET['desde'] ?? ''));
$dateTo = trim((string) ($_GET['hasta'] ?? ''));
$periodMode = ($dateFrom !== '' || $dateTo !== '') ? 'rango' : 'mes';
$filterError = '';
$rangeActive = false;
if ($dateFrom !== '' || $dateTo !== '') {
    $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
    $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
    if (!$fromDate || !$toDate || $fromDate->format('Y-m-d') !== $dateFrom || $toDate->format('Y-m-d') !== $dateTo) {
        $filterError = 'Seleccione ambas fechas válidas para filtrar.';
    } elseif ($fromDate > $toDate) {
        $filterError = 'La fecha «Desde» no puede ser posterior a «Hasta».';
    } elseif ($fromDate->diff($toDate)->days > 366) {
        $filterError = 'Seleccione un período máximo de 366 días.';
    } else {
        $start = $dateFrom;
        $end = $dateTo;
        $rangeActive = true;
    }
}
$chipFilter = ['mes' => $month, 'turno' => $shift];
if ($showExcluded) $chipFilter['mostrar_excluidos'] = '1';
if ($rangeActive) {
    $chipFilter['desde'] = $dateFrom;
    $chipFilter['hasta'] = $dateTo;
}
$selectedSources = $site === 'consolidado' ? $sources : [$site => $sources[$site]];
$queries = [];
$parameters = [];
foreach ($selectedSources as $sourceKey => $source) {
    $queries[] = "SELECT c.id, c.fecha, m.turno, m.nombre AS equipo_original, COALESCE(NULLIF(v.nombre_equipo, ''), m.nombre) AS equipo, COALESCE(u.name, 'Sin usuario') AS registrado_por,
        v.horas_trabajo, v.tarifa_equipo, v.movilizacion_desmovilizacion, s.tarifa_supervisor, d.descuento, d.observaciones,
        ae.costo_equipo AS ajuste_equipo, ad.costo_supervisor AS ajuste_supervisor, ad.total AS ajuste_total,
        COALESCE(b.bloqueado, 0) AS bloqueado,
        '{$source['name']}' AS central
        FROM {$source['charla']} c
        JOIN {$source['equipment']} m ON m.id = c.maquinaria_tipo_id
        LEFT JOIN users u ON u.id = c.registered_by_user_id
        LEFT JOIN empresa_maquirenta_valorizacion_equipos v ON v.central = '{$sourceKey}' AND v.charla_id = c.id
        LEFT JOIN empresa_maquirenta_valorizacion_supervisor s ON s.central = '{$sourceKey}' AND s.fecha = c.fecha AND s.turno = m.turno
        LEFT JOIN empresa_maquirenta_valorizacion_detalles d ON d.central = '{$sourceKey}' AND d.fecha = c.fecha AND d.turno = m.turno
        LEFT JOIN empresa_maquirenta_valorizacion_bloqueos b ON b.central = '{$sourceKey}' AND b.charla_id = c.id
        LEFT JOIN empresa_maquirenta_valorizacion_ajustes ae ON ae.central = '{$sourceKey}' AND ae.charla_id = c.id
        LEFT JOIN empresa_maquirenta_valorizacion_ajustes_dia ad ON ad.central = '{$sourceKey}' AND ad.fecha = c.fecha AND ad.turno = m.turno
        WHERE c.fecha BETWEEN ? AND ?" . ($showExcluded ? '' : ' AND COALESCE(b.bloqueado, 0) <> 1') . ($shift === 'ambos' ? '' : ' AND m.turno = ?');
    array_push($parameters, $start, $end);
    if ($shift !== 'ambos') $parameters[] = $shift;
}
$groups = [];
if ($queries) {
    $stmt = db()->prepare(implode(' UNION ALL ', $queries) . ' ORDER BY fecha DESC, central DESC, equipo, id');
    $stmt->execute($parameters);
    foreach ($stmt->fetchAll() as $record) $groups[$record['fecha'] . '|' . $record['central'] . '|' . $record['turno']][] = $record;
}
$approvalAvailable = false;
$approvalError = '';
$approved = false;
$approvedRecords = [];
$approvalPage = max(1, (int) ($_GET['pagina_aprobadas'] ?? 1));
$approvalPages = 1;
try {
    $approvalAvailable = (bool) db()->query("SHOW TABLES LIKE 'empresa_maquirenta_valorizaciones_aprobaciones'")->fetchColumn();
    if ($approvalAvailable) {
        $scope = [$site, $shift, $periodMode, $start, $end];
        $approvalStmt = db()->prepare('SELECT id FROM empresa_maquirenta_valorizaciones_aprobaciones WHERE central = ? AND turno = ? AND periodo_tipo = ? AND fecha_inicio = ? AND fecha_fin = ?');
        $approvalStmt->execute($scope);
        $approved = (bool) $approvalStmt->fetchColumn();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['valuation_approval'])) {
            verify_csrf($_POST['csrf_token'] ?? null);
            if (is_personal_role()) { http_response_code(403); exit('No tiene permiso para aprobar valorizaciones.'); }
            $action = (string) $_POST['valuation_approval'];
            $submittedScope = [$_POST['central'] ?? '', $_POST['turno'] ?? '', $_POST['periodo_tipo'] ?? '', $_POST['fecha_inicio'] ?? '', $_POST['fecha_fin'] ?? ''];
            $hasActiveRecords = false;
            foreach ($groups as $records) foreach ($records as $record) if (empty($record['bloqueado'])) $hasActiveRecords = true;
            if ($scope !== $submittedScope || $filterError !== '' || !in_array($action, ['aprobar', 'desaprobar'], true)) {
                $approvalError = 'El período seleccionado no coincide con el mostrado. Actualice la página e inténtelo nuevamente.';
            } elseif ($action === 'aprobar' && !$hasActiveRecords) {
                $approvalError = 'No se puede aprobar un período sin registros activos.';
            } else {
                if ($action === 'aprobar') {
                    $save = db()->prepare('INSERT INTO empresa_maquirenta_valorizaciones_aprobaciones (central, turno, periodo_tipo, fecha_inicio, fecha_fin, approved_by_user_id) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE approved_by_user_id = VALUES(approved_by_user_id), approved_at = CURRENT_TIMESTAMP');
                    $save->execute(array_merge($scope, [(int) (current_user()['id'] ?? 0) ?: null]));
                } else {
                    db()->prepare('DELETE FROM empresa_maquirenta_valorizaciones_aprobaciones WHERE central = ? AND turno = ? AND periodo_tipo = ? AND fecha_inicio = ? AND fecha_fin = ?')->execute($scope);
                }
                redirect('modulos/empresa_maquirenta/valorizaciones.php?' . http_build_query(['sede' => $site] + $chipFilter));
            }
        }
        $approvalPages = max(1, (int) ceil((int) db()->query('SELECT COUNT(*) FROM empresa_maquirenta_valorizaciones_aprobaciones')->fetchColumn() / 25));
        $approvalPage = min($approvalPage, $approvalPages);
        $offset = ($approvalPage - 1) * 25;
        $approvedRecords = db()->query('SELECT central, turno, periodo_tipo, fecha_inicio, fecha_fin FROM empresa_maquirenta_valorizaciones_aprobaciones ORDER BY approved_at DESC, id DESC LIMIT 25 OFFSET ' . $offset)->fetchAll();
    } else {
        $approvalError = 'Falta instalar la tabla de aprobaciones de valorizaciones.';
    }
} catch (PDOException $exception) {
    error_log('Error al gestionar aprobaciones de valorizaciones: ' . $exception->getMessage());
    $approvalAvailable = false;
    $approvalError = 'No se pudieron cargar las aprobaciones.';
}
$additionalFields = db()->query('SELECT id, nombre FROM empresa_maquirenta_valorizacion_campos ORDER BY id')->fetchAll();
$additionalValues = [];
if ($additionalFields && $groups) {
    $idsBySite = ['ventanilla' => [], 'santa_rosa' => []];
    foreach ($groups as $records) foreach ($records as $record) {
        $idsBySite[$record['central'] === 'Santa Rosa' ? 'santa_rosa' : 'ventanilla'][] = (int) $record['id'];
    }
    foreach ($idsBySite as $central => $ids) foreach (array_chunk(array_unique($ids), 500) as $chunk) {
        if (!$chunk) continue;
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $valuesStmt = db()->prepare("SELECT campo_id, charla_id, valor FROM empresa_maquirenta_valorizacion_campo_valores WHERE central = ? AND charla_id IN ($marks)");
        $valuesStmt->execute(array_merge([$central], $chunk));
        foreach ($valuesStmt as $item) $additionalValues[$central][$item['charla_id']][$item['campo_id']] = $item['valor'];
    }
}
$equipmentOptions = [];
// El filtro usa las maquinarias con registros de charla de la central y turno elegidos.
$equipmentQueries = [];
$equipmentParameters = [];
foreach ($selectedSources as $source) {
    $equipmentQueries[] = "SELECT m.nombre FROM {$source['equipment']} m
        WHERE m.estado = 1 AND EXISTS (SELECT 1 FROM {$source['charla']} c WHERE c.maquinaria_tipo_id = m.id)"
        . ($shift === 'ambos' ? '' : ' AND m.turno = ?');
    if ($shift !== 'ambos') $equipmentParameters[] = $shift;
}
if ($equipmentQueries) {
    $equipmentStmt = db()->prepare(implode(' UNION ', $equipmentQueries));
    $equipmentStmt->execute($equipmentParameters);
    foreach ($equipmentStmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $name = trim((string) $name);
        if ($name !== '') $equipmentOptions[mb_strtolower($name, 'UTF-8')] = $name;
    }
}
foreach ($groups as $records) foreach ($records as $record) {
    $name = trim((string) $record['equipo']);
    if ($name !== '') $equipmentOptions[mb_strtolower($name, 'UTF-8')] = $name;
}
natcasesort($equipmentOptions);
$valuationClients = db()->query("SELECT c.id, c.business_name, c.ruc, cc.name AS contact_name, cc.phone AS contact_phone
    FROM clients c
    LEFT JOIN client_contacts cc ON cc.id = (SELECT c2.id FROM client_contacts c2 WHERE c2.client_id = c.id ORDER BY c2.sort_order, c2.id LIMIT 1)
    ORDER BY c.business_name, c.id")->fetchAll();
function valuation_input_number(int|float|string $value): string
{
    $number = (string) $value;
    return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
}
require __DIR__ . '/../../includes/header.php';
?>
<style>
.valuation-parties{display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin:.65rem 0;padding:.7rem .8rem;border:1px solid #dbe6f5;border-radius:12px;background:#f8fbff;color:#18375e}
.valuation-party{min-width:0}.valuation-party+ .valuation-party{border-left:1px solid #dbe6f5;padding-left:.75rem}.valuation-party h2{font-size:.8rem;font-weight:700;margin:0 0 .4rem}.valuation-party p{font-size:.72rem;line-height:1.35;margin:.25rem 0}.valuation-party select.form-select{max-width:420px;min-height:30px;padding-top:.25rem;padding-bottom:.25rem;font-size:.72rem}.valuation-party strong{color:#102b52}
@media(max-width:640px){.valuation-parties{grid-template-columns:1fr}.valuation-party+ .valuation-party{border-left:0;border-top:1px solid #dbe6f5;padding:.75rem 0 0}}
.valuation-equipment-name{min-width:100px;width:100%;font-size:.72rem;padding:.3rem .35rem}
.valuation-equipment-bar{display:flex;align-items:center;gap:.5rem .75rem;flex-wrap:wrap;margin:.75rem 0;padding:.45rem .65rem;border:1px solid #e1e8f0;border-radius:10px;background:#fafbfd}
.valuation-equipment-filters{display:flex;align-items:center;gap:.3rem;flex-wrap:wrap}
.valuation-equipment-chip{display:inline-flex;align-items:center;justify-content:center;min-height:26px;border:1px solid #d4deeb;border-radius:6px;background:#fff;color:#52647c;font-size:.68rem;font-weight:650;padding:.2rem .5rem;cursor:pointer;transition:background-color .15s,border-color .15s,color .15s}
.valuation-equipment-chip:hover{border-color:#9cb4d1;background:#f2f6fa;color:#26466c}
.valuation-equipment-chip[aria-pressed="true"]{background:#e8f0fb;border-color:#9bbbe3;color:#1d4c84}
.valuation-equipment-chip:focus-visible{outline:2px solid #2563eb;outline-offset:2px}
.valuation-heading-details{display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
.valuation-heading-details>p{margin:0}
.valuation-shifts{display:flex;gap:.5rem;flex-wrap:wrap;margin:0;padding:0;border:0}
.valuation-shift-choice{display:inline-flex;align-items:center;gap:.45rem;padding:.4rem .75rem;border:1px solid #cbd8e8;border-radius:8px;background:#fff;color:#425575;font-size:.8rem;font-weight:700;cursor:pointer}
.valuation-shift-choice:has(input:checked){border-color:#2563eb;background:#eff6ff;color:#17427e}
.valuation-shift-choice input{margin:0;accent-color:#2563eb;cursor:pointer}
.valuation-shift-choice:focus-within{outline:2px solid #93c5fd;outline-offset:2px}
.valuation-toolbar{display:flex;align-items:end;justify-content:space-between;gap:1rem;flex-wrap:wrap;padding:1rem 1.1rem;border:1px solid #dbe6f5;border-radius:12px;background:linear-gradient(120deg,#f5f9ff,#fbfdff)}
.valuation-toolbar-sites{display:grid;gap:.45rem}
.valuation-toolbar-label{font-size:.69rem;font-weight:800;letter-spacing:.075em;text-transform:uppercase;color:#526c91}
.valuation-chip{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;min-height:38px;padding:.5rem .9rem;border:1px solid var(--chip-border);border-radius:9px;background:var(--chip-soft);color:var(--chip-color);font-size:.84rem;font-weight:700;text-decoration:none;transition:background-color .15s,border-color .15s,box-shadow .15s}
.valuation-chip:hover{border-color:var(--chip-color);background:var(--chip-hover);color:var(--chip-color)}
.valuation-chip:focus-visible{outline:3px solid #93c5fd;outline-offset:2px}
.valuation-chip.is-active{border-color:var(--chip-color);background:var(--chip-color);color:#fff;box-shadow:0 3px 9px rgba(15,23,42,.16)}
.valuation-chip--ventanilla{--chip-color:#2563eb;--chip-border:#bfdbfe;--chip-soft:#eff6ff;--chip-hover:#dbeafe}
.valuation-chip--santa-rosa{--chip-color:#078355;--chip-border:#a7e3c8;--chip-soft:#ecfdf5;--chip-hover:#d1fae5}
.valuation-chip--consolidado{--chip-color:#7c3aed;--chip-border:#d8b4fe;--chip-soft:#f7f0ff;--chip-hover:#ede2ff}
.valuation-period-form{width:max-content;max-width:100%;min-width:0}
.valuation-period-toolbar .valuation-period-form{width:100%}
.valuation-period-toolbar .valuation-period-fields{justify-content:flex-start}
.valuation-period-toolbar #valuationPdf{margin-left:auto}
.valuation-period-form .form-control,.valuation-period-form .form-select,.valuation-period-form .btn{min-height:38px}
.valuation-period-fields{display:flex;align-items:end;gap:.4rem;flex-wrap:nowrap;overflow-x:auto}
.valuation-period-fields [hidden]{display:none!important}
.valuation-period-fields #valuationMonth{width:180px}
.valuation-period-range{display:flex;align-items:end;gap:.4rem;flex-wrap:nowrap}
.valuation-period-range .form-control{width:140px;min-width:140px}
.valuation-period-choice,.valuation-period-fields .valuation-date-field{display:grid;gap:.3rem;margin:0;white-space:nowrap;font-size:.69rem;line-height:1.2;text-transform:uppercase;letter-spacing:.075em;color:#526c91;font-weight:800}
.valuation-period-form .valuation-period-select{width:145px;min-width:145px}
.valuation-period-form .btn{flex:none}
.valuation-toolbar{gap:.5rem;padding:.7rem .8rem}
.valuation-toolbar-sites{gap:.3rem}
.valuation-chip{min-height:32px;padding:.35rem .55rem;gap:.3rem;font-size:.72rem}
.valuation-period-fields{gap:.25rem}
.valuation-period-form .form-control,.valuation-period-form .form-select,.valuation-period-form .btn{min-height:32px;font-size:.72rem;padding:.3rem .4rem}
.valuation-period-form .valuation-period-select{width:112px;min-width:112px}
.valuation-period-range .form-control{width:120px;min-width:120px}
.valuation-period-fields #valuationMonth{width:145px}
.valuation-period-choice,.valuation-period-fields .valuation-date-field,.valuation-toolbar-label{font-size:.62rem}
@media (min-width: 1000px){
 .valuation-toolbar{flex-wrap:nowrap;align-items:end;gap:.3rem;padding:.55rem}
 .valuation-toolbar-sites{flex:none}
 .valuation-toolbar-sites nav{gap:.2rem!important;flex-wrap:nowrap!important}
 .valuation-chip{font-size:.63rem;padding:.3rem .38rem;gap:.2rem;min-height:30px;white-space:nowrap}
 .valuation-period-form{flex:1;width:auto}
 .valuation-period-fields{justify-content:flex-end;gap:.2rem;overflow:visible}
 .valuation-period-form .form-control,.valuation-period-form .form-select,.valuation-period-form .btn{font-size:.65rem;padding:.25rem .3rem;min-height:30px}
 .valuation-period-form .valuation-period-select{width:96px;min-width:96px}
 .valuation-period-range .form-control{width:108px;min-width:108px}
 .valuation-period-fields #valuationMonth{width:128px}
}
.valuation-table-wrap{border:1px solid #dbe4f0;border-radius:12px;overflow:auto}
.valuation-table{min-width:1680px;margin:0}
.valuation-table th{padding:.8rem .55rem;font-size:.7rem;line-height:1.3;text-transform:uppercase;letter-spacing:.025em;color:#425575;background:#f5f8fc;border-bottom:1px solid #cbd8e8;white-space:normal;vertical-align:middle}
.valuation-table td{padding:.55rem .55rem;vertical-align:middle;border-color:#e0e8f1;font-size:.84rem}
.valuation-table .valuation-number{width:38px;min-width:38px;padding-left:.2rem;padding-right:.2rem;text-align:center;font-variant-numeric:tabular-nums;font-weight:700;color:#52657f}
.valuation-table tbody tr:hover>*{box-shadow:none}
.valuation-table tbody tr:hover td:first-child{box-shadow:none}
.valuation-table .valuation-date-row td{padding:.58rem .7rem;border-top:2px solid #ccdced;border-bottom:1px solid #d5e1ee;font-weight:700}
.valuation-table .valuation-date-row td:nth-child(3){padding-left:.55rem}
.valuation-date-label{display:flex;align-items:center;gap:.55rem}
.valuation-count{display:inline-flex;align-items:center;border-radius:999px;padding:.12rem .55rem;font-size:.72rem;font-weight:650;background:#fff;border:1px solid currentColor}
.valuation-table .valuation-input{width:76px;min-width:76px;height:34px;text-align:right;padding:.35rem .5rem;background:#fff;border-color:#cad7e8;font-variant-numeric:tabular-nums}
.valuation-table .valuation-input:focus{border-color:#2563eb;box-shadow:0 0 0 .2rem rgba(37,99,235,.14)}
.valuation-table .valuation-discount{width:92px;min-width:92px}
.valuation-table .valuation-observations{width:180px;min-width:180px;min-height:54px;resize:vertical;font-size:.79rem;background:#fff;border-color:#cad7e8}
.valuation-table{min-width:1440px}
.valuation-table th{font-size:.64rem;padding:.65rem .4rem}
.valuation-table td{font-size:.76rem;padding:.45rem .4rem}
.valuation-table .valuation-input{width:68px;min-width:68px;height:30px;padding:.25rem .35rem;font-size:.75rem}
.valuation-table .valuation-cost-edit{width:88px;min-width:88px}
.valuation-table .valuation-discount{width:78px;min-width:78px}
.valuation-table .valuation-observations{width:150px;min-width:150px;min-height:46px;font-size:.73rem}
.valuation-table [data-day-total]{font-size:.85rem}
.valuation-count{font-size:.67rem}
.valuation-table .valuation-counted-cell{width:42px;min-width:42px;padding-left:.3rem;padding-right:.3rem;text-align:center}
.valuation-counted{display:inline-flex;align-items:center;justify-content:center;cursor:pointer}
.valuation-counted input,.valuation-count-all input{width:1.1rem;height:1.1rem;margin:0;accent-color:#078355;cursor:pointer}
.valuation-counted input:focus-visible{outline:3px solid #93c5fd;outline-offset:2px}
.valuation-count-all{display:flex;align-items:center;justify-content:center;gap:.4rem;cursor:pointer}
.valuation-table .valuation-equipment.is-blocked>td:not([rowspan]){background:#f3f5f8;color:#64748b}
.valuation-table .valuation-equipment.is-blocked .valuation-input:disabled{background:#edf0f4;color:#718096;opacity:1}
.valuation-table .valuation-equipment.is-blocked [data-equipment-cost]{color:#9a3652;font-weight:700}
.valuation-table .valuation-cost-edit{width:105px;min-width:105px;text-align:right;font-weight:700}
.valuation-money{white-space:nowrap;font-variant-numeric:tabular-nums;font-weight:700}
.valuation-supervisor-cost{text-align:center;border-left:1px solid #d4e3f1;border-right:1px solid #d4e3f1}
.valuation-table [data-day-total]{font-size:.98rem;font-weight:800;text-align:center}
.valuation-group-blue{--group-bg:#eaf2ff;--group-ink:#17427e}
.valuation-group-mint{--group-bg:#e4f5ef;--group-ink:#17634b}
.valuation-group-amber{--group-bg:#fff4df;--group-ink:#805600}
.valuation-group-violet{--group-bg:#f0ebff;--group-ink:#5b3a9d}
.valuation-group-rose{--group-bg:#fff0f1;--group-ink:#9a3652}
.valuation-group-cyan{--group-bg:#e8f7fa;--group-ink:#17677b}
.valuation-table .valuation-date-row td,.valuation-table .valuation-equipment td{background:var(--group-bg)}
.valuation-table .valuation-date-row td{color:var(--group-ink)}
.valuation-table .valuation-equipment .valuation-supervisor-cost{background:var(--group-bg)!important}
.valuation-table .valuation-equipment [data-day-total]{background:var(--group-bg)!important;color:var(--group-ink)}
.valuation-table .valuation-equipment .is-day-blocked{background:#f3f5f8!important;color:#64748b!important}
.valuation-table .valuation-equipment .is-day-blocked .valuation-discount:disabled{background:#edf0f4;color:#718096;opacity:1}
.valuation-total{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:1rem 1.2rem;border:1px solid #cbdcf4;border-radius:14px;background:linear-gradient(110deg,#f8fbff,#edf5ff);box-shadow:0 3px 12px rgba(30,64,175,.05);color:#143b6c}
.valuation-total-label{font-size:.96rem;font-weight:750;color:#153d70}
.valuation-total-amount{font-size:1.55rem;line-height:1.15;font-weight:800;font-variant-numeric:tabular-nums;color:#103e7d}
.valuation-save-status{min-height:1.25rem;font-size:.8rem;color:#52708f}
.valuation-save-status.is-error{color:#b42318}
.valuation-visibility{display:flex;justify-content:flex-end;align-items:center;flex-wrap:wrap;gap:.4rem;margin:.25rem 0 .75rem}
.valuation-visibility .btn{font-size:.7rem;line-height:1.25;padding:.3rem .5rem}
.valuation-visibility .btn-outline-secondary{background:#fff7e6;border-color:#e7b95e;color:#805315;font-weight:700;box-shadow:0 2px 6px rgba(128,83,21,.1)}
.valuation-visibility .btn-outline-secondary:hover,.valuation-visibility .btn-outline-secondary:focus-visible{background:#a66b16;border-color:#a66b16;color:#fff}
.valuation-table .valuation-input.valuation-cost-edit{width:88px;min-width:88px}
.valuation-table [data-day-total]{font-size:.85rem}
.valuation-table{min-width:1250px}
.valuation-table th{font-size:.58rem;line-height:1.15;padding:.48rem .28rem}
.valuation-table td{font-size:.68rem;padding:.32rem .28rem}
.valuation-table .valuation-number{width:28px;min-width:28px}
.valuation-table .valuation-counted-cell{width:31px;min-width:31px}
.valuation-counted input,.valuation-count-all input{width:.9rem;height:.9rem}
.valuation-table .valuation-input{width:55px;min-width:55px;height:27px;padding:.2rem .25rem;font-size:.68rem}
.valuation-table .valuation-input.valuation-cost-edit{width:72px;min-width:72px}
.valuation-table .valuation-discount{width:65px;min-width:65px}
.valuation-table .valuation-observations{width:125px;min-width:125px;min-height:38px;font-size:.68rem}
.valuation-table [data-day-total]{font-size:.75rem}
.valuation-table .valuation-date-row td{padding:.4rem .45rem}
.valuation-count{font-size:.62rem;padding:.08rem .4rem}
.valuation-table{min-width:1130px}
.valuation-table th{font-size:.55rem;padding:.4rem .2rem}
.valuation-table td{font-size:.64rem;padding:.27rem .2rem}
.valuation-table .valuation-input{width:49px;min-width:49px;height:25px;font-size:.64rem}
.valuation-table .valuation-input.valuation-cost-edit{width:65px;min-width:65px}
.valuation-table .valuation-discount{width:58px;min-width:58px}
.valuation-table .valuation-observations{width:110px;min-width:110px;min-height:35px;font-size:.64rem}
.valuation-table [data-day-total]{font-size:.7rem}
.valuation-table .valuation-input{width:76px;min-width:76px;font-variant-numeric:tabular-nums}
.valuation-table .valuation-input.valuation-cost-edit{width:92px;min-width:92px}
.valuation-table .valuation-input.valuation-discount{width:80px;min-width:80px}
.valuation-table thead th{font-size:.5rem;line-height:1.08;padding:.3rem .18rem;letter-spacing:0}
.valuation-table .valuation-date-row td:nth-child(3){padding:.35rem .2rem}
.valuation-date-label{display:flex;align-items:center;justify-content:flex-start;gap:.35rem;min-height:22px;white-space:nowrap;position:relative;left:-24px}
.valuation-date-label i{width:12px;flex:0 0 12px;text-align:center}
.valuation-date-label>span:not(.valuation-count){min-width:68px;font-variant-numeric:tabular-nums}
.valuation-date-label .valuation-count{min-height:19px;display:inline-flex;align-items:center;line-height:1;padding:.1rem .4rem}
@media(max-width:640px){.valuation-toolbar{align-items:stretch;padding:.85rem}.valuation-period-form{width:100%}.valuation-total{padding:.85rem;gap:.5rem}.valuation-total-amount{font-size:1.15rem}}
.valuation-tabs{display:flex;flex-wrap:wrap;gap:.5rem;margin:0 0 1rem}
.valuation-tab{border:1px solid #cbdaf1;border-radius:.55rem;background:#fff;color:#234676;padding:.55rem .85rem;font-size:.85rem;font-weight:600;transition:background .15s,border-color .15s,color .15s}
.valuation-tab:hover{background:#edf4ff;border-color:#8aaef1}
.valuation-tab[aria-selected="true"]{background:#2459e9;border-color:#2459e9;color:#fff}
.valuation-tab:focus-visible{outline:3px solid #91b6ff;outline-offset:2px}
.valuation-tab-panel[hidden],.valuation-shifts[hidden]{display:none!important}
.valuation-approved-empty{color:#687a92;text-align:center;padding:2rem 1rem;margin:0}
</style>
<div class="page-title"><div><h1 id="valuationPageTitle">Valorizaciones</h1><div class="valuation-heading-details"><p>Costos diarios según Charla preoperacional.</p>
    <fieldset class="valuation-shifts"><legend class="visually-hidden">Turno de valorización</legend>
        <label class="valuation-shift-choice" for="valuationDayShift"><input type="radio" id="valuationDayShift" name="turno" value="dia" form="valuationPeriodForm"<?= $shift === 'dia' ? ' checked' : '' ?>>Turno Día</label>
        <label class="valuation-shift-choice" for="valuationNightShift"><input type="radio" id="valuationNightShift" name="turno" value="noche" form="valuationPeriodForm"<?= $shift === 'noche' ? ' checked' : '' ?>>Turno Noche</label>
        <label class="valuation-shift-choice" for="valuationBothShifts"><input type="radio" id="valuationBothShifts" name="turno" value="ambos" form="valuationPeriodForm"<?= $shift === 'ambos' ? ' checked' : '' ?>>Ambos turnos</label>
    </fieldset>
</div></div></div>
<div class="valuation-tabs" role="tablist" aria-label="Secciones de valorizaciones">
    <button type="button" class="valuation-tab" role="tab" id="valuationTab" aria-controls="valuationPanel" aria-selected="true">Valorizaciones</button>
    <button type="button" class="valuation-tab" role="tab" id="valuationApprovedTab" aria-controls="valuationApprovedPanel" aria-selected="false" tabindex="-1">Valorizaciones aprobadas</button>
</div>
<section class="work-panel valuation-tab-panel" id="valuationPanel" role="tabpanel" aria-labelledby="valuationTab" data-period-start="<?= e($start) ?>" data-period-end="<?= e($end) ?>">
    <div class="valuation-toolbar valuation-period-toolbar mb-3">
        <form class="valuation-period-form" method="get" id="valuationPeriodForm">
            <input type="hidden" name="sede" value="<?= e($site) ?>">
            <?php if ($showExcluded): ?><input type="hidden" name="mostrar_excluidos" value="1"><?php endif; ?>
            <div class="valuation-period-fields">
                <label class="valuation-period-choice" for="valuationPeriodMode">Período <select class="form-select valuation-period-select" id="valuationPeriodMode"><option value="mes"<?= $periodMode === 'mes' ? ' selected' : '' ?>>Por mes</option><option value="rango"<?= $periodMode === 'rango' ? ' selected' : '' ?>>Entre fechas</option></select></label>
                <label class="valuation-date-field" for="valuationMonth" id="valuationMonthField"<?= $periodMode === 'rango' ? ' hidden' : '' ?>>Mes <input class="form-control" type="month" id="valuationMonth" name="mes" value="<?= e($month) ?>"<?= $periodMode === 'rango' ? '' : ' required' ?>></label>
                <div class="valuation-period-range" id="valuationPeriodRange"<?= $periodMode === 'mes' ? ' hidden' : '' ?>>
                    <label class="valuation-date-field" for="valuationFrom">Desde <input class="form-control" type="date" id="valuationFrom" name="desde" value="<?= e($dateFrom) ?>"<?= $periodMode === 'mes' ? ' disabled' : ' required' ?>></label>
                    <label class="valuation-date-field" for="valuationTo">Hasta <input class="form-control" type="date" id="valuationTo" name="hasta" value="<?= e($dateTo) ?>"<?= $periodMode === 'mes' ? ' disabled' : ' required' ?>></label>
                </div>
                <button class="btn btn-outline-primary" type="submit">Ver</button>
                <?php if (!is_personal_role()): ?><button type="button" class="btn <?= $approved ? 'btn-outline-danger' : 'btn-success' ?>" data-bs-toggle="modal" data-bs-target="#valuationApprovalModal" <?= (!$approvalAvailable || $filterError !== '' || (!$approved && !$groups)) ? 'disabled' : '' ?>><i class="fa-solid <?= $approved ? 'fa-circle-xmark' : 'fa-circle-check' ?>" aria-hidden="true"></i> <?= $approved ? 'Desaprobar' : 'Aprobar' ?></button><?php endif; ?>
                <button class="btn btn-primary" type="button" id="valuationPdf" data-site="<?= e($site) ?>" <?= $groups ? '' : 'disabled' ?>><i class="fa-solid fa-file-pdf" aria-hidden="true"></i> PDF Interno</button>
                <button class="btn btn-outline-primary" type="button" id="valuationClientPdf" data-site="<?= e($site) ?>" <?= $groups ? '' : 'disabled' ?>><i class="fa-solid fa-file-pdf" aria-hidden="true"></i> PDF Cliente</button>
                <?php if ($shift !== 'noche' || $groups): ?><a class="btn btn-outline-success" href="<?= e(APP_URL . '/servicios/empresa_maquirenta/descargar_valorizaciones_excel.php?' . http_build_query(['sede' => $site] + $chipFilter)) ?>" aria-label="Descargar valorizaciones visibles en Excel" title="Descargar valorizaciones visibles en Excel"><i class="fa-solid fa-file-excel" aria-hidden="true"></i></a><?php else: ?><span class="btn btn-outline-success disabled" aria-disabled="true" aria-label="Excel no disponible" title="Turno Noche aún no tiene registros"><i class="fa-solid fa-file-excel" aria-hidden="true"></i></span><?php endif; ?>
            </div>
        </form>
    </div>
    <?php if ($approvalError !== ''): ?><div class="alert alert-warning py-2" role="alert"><?= e($approvalError) ?></div><?php endif; ?>
    <div class="valuation-toolbar mb-3">
        <div class="valuation-toolbar-sites"><span class="valuation-toolbar-label">Central térmica</span><nav class="d-flex gap-2 flex-wrap" aria-label="Central térmica">
            <a class="valuation-chip valuation-chip--ventanilla<?= $site === 'ventanilla' ? ' is-active' : '' ?>" href="?<?= e(http_build_query(['sede' => 'ventanilla'] + $chipFilter)) ?>"<?= $site === 'ventanilla' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-industry" aria-hidden="true"></i>Ventanilla</a>
            <a class="valuation-chip valuation-chip--santa-rosa<?= $site === 'santa_rosa' ? ' is-active' : '' ?>" href="?<?= e(http_build_query(['sede' => 'santa_rosa'] + $chipFilter)) ?>"<?= $site === 'santa_rosa' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-industry" aria-hidden="true"></i>Santa Rosa</a>
            <a class="valuation-chip valuation-chip--consolidado<?= $site === 'consolidado' ? ' is-active' : '' ?>" href="?<?= e(http_build_query(['sede' => 'consolidado'] + $chipFilter)) ?>"<?= $site === 'consolidado' ? ' aria-current="page"' : '' ?>><i class="fa-solid fa-layer-group" aria-hidden="true"></i>Consolidado</a>
        </nav></div>

    </div>
    <?php if ($filterError !== ''): ?><div class="alert alert-warning py-2" role="alert"><?= e($filterError) ?> Se muestra el mes seleccionado.</div><?php endif; ?>
    <?php if ($equipmentOptions): ?>
    <div class="valuation-equipment-bar">
        <div class="valuation-equipment-filters" id="valuationEquipmentFilter" role="group" aria-label="Filtrar por maquinaria">
            <button type="button" class="valuation-equipment-chip" data-equipment-filter="" aria-pressed="true">Todas las maquinarias</button>
            <?php foreach ($equipmentOptions as $equipment): ?><button type="button" class="valuation-equipment-chip" data-equipment-filter="<?= e($equipment) ?>" aria-pressed="false"><?= e($equipment) ?></button><?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="valuation-parties">
        <div class="valuation-party">
            <h2>Cliente</h2>
            <label class="visually-hidden" for="valuationClient">Seleccionar cliente</label>
            <select class="form-select form-select-sm" id="valuationClient">
                <option value="">Seleccione un cliente</option>
                <?php foreach ($valuationClients as $client): ?>
                    <option value="<?= (int) $client['id'] ?>" data-ruc="<?= e((string) ($client['ruc'] ?? '')) ?>" data-contact="<?= e(trim((string) ($client['contact_name'] ?? ''))) ?>" data-phone="<?= e(trim((string) ($client['contact_phone'] ?? ''))) ?>"><?= e((string) $client['business_name']) ?></option>
                <?php endforeach; ?>
            </select>
            <p><strong>RUC:</strong> <span id="valuationClientRuc">—</span></p>
            <p><strong>Contacto:</strong> <span id="valuationClientContact">—</span></p>
        </div>
        <div class="valuation-party">
            <h2>Proveedor</h2>
            <p><strong>LIFE EQUIPOS INDUSTRIALES SAC</strong></p>
            <p><strong>RUC:</strong> 20603633441</p>
        </div>
    </div>
    <script>
    document.getElementById('valuationClient').addEventListener('change', function () {
        const option = this.selectedOptions[0];
        document.getElementById('valuationClientRuc').textContent = option.dataset.ruc || '—';
        document.getElementById('valuationClientContact').textContent = [option.dataset.contact, option.dataset.phone].filter(Boolean).join(' · ') || '—';
    });
    </script>
    <div class="valuation-visibility"><button type="button" class="btn btn-sm btn-outline-primary valuation-add-field" data-bs-toggle="modal" data-bs-target="#valuationAddFieldModal"><i class="fa-solid fa-plus"></i> Agregar campo</button>
    <?php if (is_admin()): ?>
    <a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['sede' => $site] + array_diff_key($chipFilter, ['mostrar_excluidos' => true]) + ($showExcluded ? [] : ['mostrar_excluidos' => '1']))) ?>"><?= $showExcluded ? 'Ocultar desactivados' : 'Mostrar desactivados' ?></a>
    <?php endif; ?>
    </div>
    <?php if (!$groups): ?>
        <?php if ($shift === 'noche'): ?><p class="text-center text-muted py-5 mb-0">Turno Noche aún no tiene registros.</p><?php else: ?>
        <p class="text-center text-muted py-5 mb-0">No hay charlas preoperacionales de <?= e($siteName) ?> para <?= $rangeActive ? 'las fechas seleccionadas' : 'este mes' ?>.</p>
        <?php endif; ?>
    <?php else: ?>
    <div class="valuation-table-wrap"><table class="table valuation-table">
        <thead><tr><th class="valuation-number" scope="col">Nro.</th><th class="valuation-counted-cell" scope="col"><label class="valuation-count-all"><input type="checkbox" data-count-all aria-label="Contabilizar todos los registros visibles" title="Incluir o excluir todos los registros visibles"></label></th><th>Fecha</th><th>Equipo</th><th>Registrado por</th><th>Movilización y Desmovilización</th><?php foreach ($additionalFields as $field): ?><th data-extra-field-name><?= e($field['nombre']) ?></th><?php endforeach; ?><th>Horas de trabajo</th><th>Costo por hora del equipo</th><th>Costo hora supervisor + RT</th><th>Costo por día del equipo</th><th>Costo día supervisor + RT</th><th>Descuento</th><th>Total</th><th>Observaciones</th></tr></thead>
        <tbody>
        <?php
        $groupTones = ['blue', 'mint', 'amber', 'violet', 'rose', 'cyan'];
        $dayIndex = -1;
        $previousDate = null;
        $rowNumber = 0;
        foreach ($groups as $groupKey => $records):
            $date = (string) $records[0]['fecha'];
            if ($date !== $previousDate) {
                $dayIndex++;
                $previousDate = $date;
            }
            $displayDate = (new DateTimeImmutable($date))->format('d/m/Y');
            $groupTone = $groupTones[$dayIndex % count($groupTones)];
        ?>
            <tr class="valuation-date-row valuation-group-<?= $groupTone ?>" data-valuation-date="<?= e($groupKey) ?>"><td class="valuation-number" aria-hidden="true"></td><td class="valuation-counted-cell" aria-hidden="true"></td><td colspan="<?= 12 + count($additionalFields) ?>"><div class="valuation-date-label"><i class="fa-regular fa-calendar" aria-hidden="true"></i><span><?= e($displayDate) ?></span><span class="valuation-count"><?= $records[0]['turno'] === 'noche' ? 'Turno Noche' : 'Turno Día' ?></span><?php if ($site === 'consolidado'): ?><span class="valuation-count"><?= e($records[0]['central']) ?></span><?php endif; ?><span class="valuation-count"><?= count($records) ?> <?= count($records) === 1 ? 'equipo' : 'equipos' ?></span></div></td></tr>
            <?php foreach ($records as $index => $record):
                $equipmentName = mb_strtolower(trim((string) $record['equipo_original']), 'UTF-8');
                $defaultRate = str_contains($equipmentName, 'montacarga') ? 95
                    : (str_contains($equipmentName, 'tijeral') ? 80 : 125);
                $blocked = (int) $record['bloqueado'] === 1;
            ?>
            <tr class="valuation-equipment valuation-group-<?= $groupTone ?><?= $blocked ? ' is-blocked' : '' ?>" data-equipment="<?= e($record['equipo']) ?>" data-site="<?= $record['central'] === 'Santa Rosa' ? 'santa_rosa' : 'ventanilla' ?>" data-group="<?= e($groupKey) ?>" data-source-id="<?= (int) $record['id'] ?>">
                <td class="valuation-number"><?= ++$rowNumber ?></td><td class="valuation-counted-cell"><label class="valuation-counted"><input type="checkbox" data-counted <?= $blocked ? '' : 'checked' ?> aria-label="Contabilizar <?= e($record['equipo']) ?> del <?= e($displayDate) ?> en <?= e($record['central']) ?>" title="<?= $blocked ? 'Excluido: marcar para contabilizar' : 'Incluido: desmarcar para excluir' ?>"></label></td><td><?= e($displayDate) ?></td><td><input class="form-control form-control-sm valuation-equipment-name" type="text" maxlength="150" required value="<?= e($record['equipo']) ?>" data-equipment-name aria-label="Equipo del <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td><td><?= e($record['registrado_por']) ?></td>
                <td><input class="form-control form-control-sm valuation-input" type="number" min="0" max="999999.99" step="0.01" value="<?= $record['movilizacion_desmovilizacion'] === null ? '' : e(valuation_input_number($record['movilizacion_desmovilizacion'])) ?>" data-mobilization aria-label="Movilización y Desmovilización de <?= e($record['equipo']) ?> el <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td>
                <?php $recordSite = $record['central'] === 'Santa Rosa' ? 'santa_rosa' : 'ventanilla'; foreach ($additionalFields as $field): $extra = $additionalValues[$recordSite][$record['id']][$field['id']] ?? null; ?><td><input class="form-control form-control-sm valuation-input" type="number" min="0" max="999999.99" step="0.01" data-extra-field="<?= (int) $field['id'] ?>" value="<?= $extra === null ? '' : e(valuation_input_number($extra)) ?>" aria-label="<?= e($field['nombre']) ?> de <?= e($record['equipo']) ?> el <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td><?php endforeach; ?>
                <td><input class="form-control form-control-sm valuation-input" type="number" min="0" max="24" step="0.25" value="<?= e(valuation_input_number($record['horas_trabajo'] ?? 8)) ?>" data-hours aria-label="Horas de <?= e($record['equipo']) ?> el <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td>
                <td><input class="form-control form-control-sm valuation-input" type="number" min="0" step="0.01" value="<?= e(valuation_input_number($record['tarifa_equipo'] ?? $defaultRate)) ?>" data-equipment-rate aria-label="Tarifa del equipo <?= e($record['equipo']) ?>" <?= $blocked ? 'disabled' : '' ?>></td>
                <td><input class="form-control form-control-sm valuation-input" type="number" min="0" step="0.01" value="<?= e(valuation_input_number($record['tarifa_supervisor'] ?? 50)) ?>" data-supervisor-rate aria-label="Tarifa supervisor y RT de <?= e($record['equipo']) ?> el <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td>
                <td><input class="form-control form-control-sm valuation-input valuation-cost-edit" type="number" min="0" max="999999.99" step="0.01" data-equipment-cost value="<?= e($record['ajuste_equipo'] === null ? '' : valuation_input_number($record['ajuste_equipo'])) ?>" data-override="<?= $record['ajuste_equipo'] === null ? '0' : '1' ?>" aria-label="Costo por día de <?= e($record['equipo']) ?> el <?= e($displayDate) ?>" <?= $blocked ? 'disabled' : '' ?>></td><?php if ($index === 0): ?><td class="valuation-supervisor-cost" rowspan="<?= count($records) ?>"><input class="form-control form-control-sm valuation-input valuation-cost-edit" type="number" min="0" max="999999.99" step="0.01" data-supervisor-cost value="<?= e($record['ajuste_supervisor'] === null ? '' : valuation_input_number($record['ajuste_supervisor'])) ?>" data-override="<?= $record['ajuste_supervisor'] === null ? '0' : '1' ?>" aria-label="Costo diario supervisor y RT del <?= e($displayDate) ?> en <?= e($record['central']) ?>"></td><td data-day-discount-cell rowspan="<?= count($records) ?>"><input class="form-control form-control-sm valuation-input valuation-discount" type="number" min="0" max="999999.99" step="0.01" value="<?= e(valuation_input_number($record['descuento'] ?? 0)) ?>" data-discount aria-label="Descuento del <?= e($displayDate) ?> en <?= e($record['central']) ?>"></td><td rowspan="<?= count($records) ?>"><input class="form-control form-control-sm valuation-input valuation-cost-edit" type="number" min="0" max="999999.99" step="0.01" data-day-total value="<?= e($record['ajuste_total'] === null ? '' : valuation_input_number($record['ajuste_total'])) ?>" data-override="<?= $record['ajuste_total'] === null ? '0' : '1' ?>" aria-label="Total del <?= e($displayDate) ?> en <?= e($record['central']) ?>"></td><td rowspan="<?= count($records) ?>"><textarea class="form-control form-control-sm valuation-observations" maxlength="1000" data-observations aria-label="Observaciones del <?= e($displayDate) ?> en <?= e($record['central']) ?>"><?= e((string) ($record['observaciones'] ?? '')) ?></textarea></td><?php endif; ?>
            </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="valuation-total mt-3"><span class="valuation-total-label"><?= $rangeActive ? 'Total del período' : 'Total del mes' ?></span><strong class="valuation-total-amount" id="valuationMonthTotal">—</strong></div>
    <div class="valuation-save-status mt-2" id="valuationSaveStatus" role="status" aria-live="polite"></div>
    <?php endif; ?>
</section>
<section class="work-panel valuation-tab-panel" id="valuationApprovedPanel" role="tabpanel" aria-labelledby="valuationApprovedTab" hidden>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr><th scope="col">Fecha</th><th scope="col">Central</th><th scope="col">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($approvedRecords as $item):
                $approvalLink = ['sede' => $item['central'], 'turno' => $item['turno'], 'mes' => substr($item['fecha_inicio'], 0, 7)];
                if ($item['periodo_tipo'] === 'rango') $approvalLink += ['desde' => $item['fecha_inicio'], 'hasta' => $item['fecha_fin']];
                $centralLabel = ['ventanilla' => 'Ventanilla', 'santa_rosa' => 'Santa Rosa', 'consolidado' => 'Ventanilla y Santa Rosa'][$item['central']] ?? $item['central'];
                $turnoLabel = ['dia' => 'Día', 'noche' => 'Noche', 'ambos' => 'Ambos turnos'][$item['turno']] ?? $item['turno'];
            ?>
                <tr>
                    <td><?= e(date('d/m/Y', strtotime($item['fecha_inicio']))) ?> - <?= e(date('d/m/Y', strtotime($item['fecha_fin']))) ?></td>
                    <td><?= e($centralLabel) ?> · <?= e($turnoLabel) ?></td>
                    <td class="text-nowrap">
                        <a class="btn btn-sm btn-outline-primary" href="?<?= e(http_build_query($approvalLink)) ?>" title="Ver valorización" aria-label="Ver valorización"><i class="fa-solid fa-eye" aria-hidden="true"></i></a>
                        <a class="btn btn-sm btn-outline-primary" href="?<?= e(http_build_query($approvalLink + ['pdf_interno' => '1'])) ?>" target="valuationApprovedPdfFrame" title="Descargar PDF interno" aria-label="Descargar PDF interno"><i class="fa-solid fa-file-pdf" aria-hidden="true"></i></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$approvedRecords): ?><tr><td colspan="3" class="valuation-approved-empty">No hay valorizaciones aprobadas.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <iframe name="valuationApprovedPdfFrame" title="Generación del PDF interno" hidden></iframe>
    <?php if ($approvalPages > 1): ?><nav class="d-flex justify-content-end align-items-center gap-2 mt-3" aria-label="Páginas de valorizaciones aprobadas"><?php if ($approvalPage > 1): ?><a class="btn btn-outline-secondary btn-sm" href="?<?= e(http_build_query(['pestana' => 'aprobadas', 'pagina_aprobadas' => $approvalPage - 1])) ?>">Anterior</a><?php endif; ?><span>Página <?= $approvalPage ?> de <?= $approvalPages ?></span><?php if ($approvalPage < $approvalPages): ?><a class="btn btn-outline-secondary btn-sm" href="?<?= e(http_build_query(['pestana' => 'aprobadas', 'pagina_aprobadas' => $approvalPage + 1])) ?>">Siguiente</a><?php endif; ?></nav><?php endif; ?>
</section>
<?php if (!is_personal_role()): ?>
<div class="modal fade" id="valuationApprovalModal" tabindex="-1" aria-labelledby="valuationApprovalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" method="post"><div class="modal-header"><h2 class="modal-title fs-5" id="valuationApprovalTitle"><?= $approved ? 'Desaprobar período' : 'Aprobar período' ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><p>¿Confirma que desea <?= $approved ? 'desaprobar' : 'aprobar' ?> este período?</p><p class="mb-1"><strong>Período:</strong> <?= e(date('d/m/Y', strtotime($start))) ?> - <?= e(date('d/m/Y', strtotime($end))) ?></p><p class="mb-1"><strong>Central:</strong> <?= e($siteName) ?></p><p class="mb-1"><strong>Turno:</strong> <?= e(['dia' => 'Día', 'noche' => 'Noche', 'ambos' => 'Ambos turnos'][$shift]) ?></p><p class="text-muted small mb-0">Incluye todas las maquinarias de esta selección.</p><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="valuation_approval" value="<?= $approved ? 'desaprobar' : 'aprobar' ?>"><?php foreach (['central' => $site, 'turno' => $shift, 'periodo_tipo' => $periodMode, 'fecha_inicio' => $start, 'fecha_fin' => $end] as $key => $value): ?><input type="hidden" name="<?= e($key) ?>" value="<?= e($value) ?>"><?php endforeach; ?></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn <?= $approved ? 'btn-danger' : 'btn-success' ?>"><?= $approved ? 'Desaprobar' : 'Aprobar' ?></button></div></form></div></div>
<?php endif; ?>
<script>
(() => {
    const tabs = [...document.querySelectorAll('.valuation-tab[role="tab"]')];
    const shifts = document.querySelector('.valuation-shifts');
    const title = document.getElementById('valuationPageTitle');
    function activate(tab, focus = false) {
        tabs.forEach(item => {
            const selected = item === tab;
            item.setAttribute('aria-selected', String(selected));
            item.tabIndex = selected ? 0 : -1;
            document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
        });
        if (shifts) shifts.hidden = tab.id !== 'valuationTab';
        if (title) title.textContent = tab.id === 'valuationTab' ? 'Valorizaciones' : 'Valorizaciones aprobadas';
        if (focus) tab.focus();
    }
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(tab));
        tab.addEventListener('keydown', event => {
            if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
            event.preventDefault();
            activate(tabs[(index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length], true);
        });
    });
    if (new URLSearchParams(location.search).get('pestana') === 'aprobadas') activate(document.getElementById('valuationApprovedTab'));
})();
</script>
<div class="modal fade" id="valuationAddFieldModal" tabindex="-1" aria-labelledby="valuationAddFieldTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="valuationAddFieldForm"><div class="modal-header"><h2 class="modal-title fs-5" id="valuationAddFieldTitle">Agregar campo numérico</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body"><label class="form-label" for="valuationFieldName">Nombre del campo</label><input class="form-control" id="valuationFieldName" maxlength="100" required><div class="form-text">El importe ingresado se sumará al total.</div><div class="text-danger mt-2" id="valuationFieldError" role="alert"></div></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit">Agregar campo</button></div></form></div></div>
<script>
document.getElementById('valuationAddFieldForm').addEventListener('submit', async function(event) {
    event.preventDefault(); const button = this.querySelector('[type=submit]'); const error = document.getElementById('valuationFieldError'); error.textContent = ''; button.disabled = true;
    const body = new FormData(); body.set('csrf_token', <?= json_encode(csrf_token()) ?>); body.set('accion', 'crear'); body.set('nombre', document.getElementById('valuationFieldName').value.trim());
    try { const response = await fetch(<?= json_encode(APP_URL . '/servicios/empresa_maquirenta/valorizacion_campos_adicionales.php') ?>, {method:'POST', body, credentials:'same-origin'}); const data = await response.json(); if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo agregar el campo.'); location.reload(); }
    catch (e) { error.textContent = e.message; button.disabled = false; }
});
</script>
<script type="module" src="<?= e(APP_URL . '/recursos/js/maquirenta_valorizaciones_pdf.js') ?>"></script>
<script type="module" src="<?= e(APP_URL . '/recursos/js/maquirenta_valorizaciones_cliente_pdf.js') ?>"></script>
<script>
(() => {
    document.querySelectorAll('.valuation-shifts input[name="turno"]').forEach(input => input.addEventListener('change', () => {
        if (!input.checked) return;
        const url = new URL(window.location.href);
        url.searchParams.set('turno', input.value);
        window.location.assign(url.href);
    }));
    const panel = document.getElementById('valuationPanel');
    const equipmentFilter = document.getElementById('valuationEquipmentFilter');
    const normalizeEquipment = value => value.trim().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es').replace(/\s+/g, ' ');
    const selectedEquipment = new Set();
    equipmentFilter?.addEventListener('click', event => {
        const selected = event.target.closest('[data-equipment-filter]');
        if (!selected || !equipmentFilter.contains(selected)) return;
        const value = normalizeEquipment(selected.dataset.equipmentFilter);
        if (!value) {
            selectedEquipment.clear();
        } else if (selectedEquipment.has(value)) {
            selectedEquipment.delete(value);
        } else {
            selectedEquipment.add(value);
        }
        equipmentFilter.querySelectorAll('[data-equipment-filter]').forEach(button => {
            const equipment = normalizeEquipment(button.dataset.equipmentFilter);
            button.setAttribute('aria-pressed', String(equipment ? selectedEquipment.has(equipment) : selectedEquipment.size === 0));
        });
        panel.querySelectorAll('[data-valuation-date]').forEach(header => {
            const rows = [...panel.querySelectorAll('.valuation-equipment')].filter(row => row.dataset.group === header.dataset.valuationDate);
            const visible = rows.filter(row => selectedEquipment.size === 0 || selectedEquipment.has(normalizeEquipment(row.dataset.equipment || '')));
            const sharedRow = rows.find(row => row.querySelector('[data-day-total]'));
            if (sharedRow && visible.length) {
                [...sharedRow.querySelectorAll('td[rowspan]')].forEach(cell => {
                    cell.rowSpan = visible.length;
                    visible[0].appendChild(cell);
                });
            }
            rows.forEach(row => { row.hidden = !visible.includes(row); });
            header.hidden = visible.length === 0;
        });
        update();
    });
    const periodMode = document.getElementById('valuationPeriodMode');
    const periodMonth = document.getElementById('valuationMonth');
    const periodMonthField = document.getElementById('valuationMonthField');
    const periodRange = document.getElementById('valuationPeriodRange');
    const periodDates = [document.getElementById('valuationFrom'), document.getElementById('valuationTo')];
    periodMode.addEventListener('change', () => {
        const byRange = periodMode.value === 'rango';
        periodMonthField.hidden = byRange;
        periodMonth.required = !byRange;
        periodRange.hidden = !byRange;
        periodDates.forEach(input => { input.disabled = !byRange; input.required = byRange; });
    });
    const saveStatus = document.getElementById('valuationSaveStatus');
    const saveUrl = <?= json_encode(APP_URL . '/servicios/empresa_maquirenta/valorizaciones.php') ?>;
    const csrfToken = <?= json_encode(csrf_token()) ?>;
    const format = new Intl.NumberFormat('es-PE', {style:'currency',currency:'PEN'});
    const value = input => Math.max(0, Number(input?.value) || 0);
    const countAll = panel.querySelector('[data-count-all]');
    const countedInputs = () => [...panel.querySelectorAll('[data-counted]')].filter(input => !input.closest('tr').hidden);
    const syncCountAll = () => {
        if (!countAll) return;
        const inputs = countedInputs();
        const included = inputs.filter(input => input.checked).length;
        countAll.checked = inputs.length > 0 && included === inputs.length;
        countAll.indeterminate = included > 0 && included < inputs.length;
        countAll.title = included === inputs.length ? 'Excluir todos los registros visibles' : 'Incluir todos los registros visibles';
    };
    const setIncluded = (row, included) => {
        const checkbox = row.querySelector('[data-counted]');
        checkbox.checked = included;
        checkbox.title = included ? 'Incluido: desmarcar para excluir' : 'Excluido: marcar para contabilizar';
        row.classList.toggle('is-blocked', !included);
        row.querySelectorAll('[data-hours], [data-mobilization], [data-equipment-rate], [data-supervisor-rate], [data-equipment-cost], [data-equipment-name], [data-extra-field]').forEach(input => { input.disabled = !included; });
    };
    const update = () => {
        let monthTotal = 0;
        panel.querySelectorAll('[data-valuation-date]').forEach(header => {
            const date = header.dataset.valuationDate;
            const rows = [...panel.querySelectorAll('.valuation-equipment')].filter(row => row.dataset.group === date);
            const included = rows.filter(row => row.querySelector('[data-counted]').checked);
            let equipmentTotal = 0;
            let mobilizationTotal = 0; let extraTotal = 0;
            rows.forEach(row => {
                const costInput = row.querySelector('[data-equipment-cost]');
                const calculated = value(row.querySelector('[data-hours]')) * value(row.querySelector('[data-equipment-rate]'));
                if (costInput.dataset.override !== '1' && document.activeElement !== costInput) costInput.value = calculated.toFixed(2);
                const cost = row.querySelector('[data-counted]').checked ? (costInput.dataset.override === '1' ? value(costInput) : calculated) : 0;
                equipmentTotal += cost;
                if (row.querySelector('[data-counted]').checked) { mobilizationTotal += value(row.querySelector('[data-mobilization]')); row.querySelectorAll('[data-extra-field]').forEach(input => { extraTotal += value(input); }); }
            });
            const supervisorHours = included.length ? Math.max(...included.map(row => value(row.querySelector('[data-hours]')))) : 0;
            const sharedRow = rows.find(row => row.querySelector('[data-supervisor-cost]'));
            const supervisorInput = sharedRow.querySelector('[data-supervisor-cost]');
            const calculatedSupervisor = included.length ? supervisorHours * value(included[0].querySelector('[data-supervisor-rate]')) : 0;
            if (supervisorInput.dataset.override !== '1' && document.activeElement !== supervisorInput) supervisorInput.value = calculatedSupervisor.toFixed(2);
            const supervisorCost = included.length ? (supervisorInput.dataset.override === '1' ? value(supervisorInput) : calculatedSupervisor) : 0;
            const totalInput = sharedRow.querySelector('[data-day-total]');
            const calculatedTotal = included.length ? equipmentTotal + mobilizationTotal + extraTotal + supervisorCost - value(sharedRow.querySelector('[data-discount]')) : 0;
            const overriddenTotal = Number(totalInput.dataset.baseOverride || 0) + extraTotal;
            if (document.activeElement !== totalInput) totalInput.value = (totalInput.dataset.override === '1' ? overriddenTotal : calculatedTotal).toFixed(2);
            const dayTotal = included.length ? (totalInput.dataset.override === '1' ? overriddenTotal : calculatedTotal) : 0;
            const dayBlocked = included.length === 0;
            const supervisorCell = sharedRow.querySelector('[data-supervisor-cost]');
            const discountCell = sharedRow.querySelector('[data-day-discount-cell]');
            const totalCell = sharedRow.querySelector('[data-day-total]');
            [supervisorCell, discountCell, totalCell].forEach(cell => cell.classList.toggle('is-day-blocked', dayBlocked));
            discountCell.querySelector('[data-discount]').disabled = dayBlocked;
            supervisorInput.disabled = dayBlocked;
            totalInput.disabled = dayBlocked;
            if (!header.hidden) monthTotal += dayTotal;
        });
        const total = document.getElementById('valuationMonthTotal');
        if (total) total.textContent = format.format(monthTotal);
        syncCountAll();
    };
    panel.addEventListener('input', event => {
        if (event.target.matches('[data-supervisor-rate]')) {
            const source = event.target.closest('.valuation-equipment');
            panel.querySelectorAll('.valuation-equipment').forEach(row => {
                if (row.dataset.group === source.dataset.group && row !== source) row.querySelector('[data-supervisor-rate]').value = event.target.value;
            });
        }
        if (event.target.matches('[data-hours], [data-mobilization], [data-equipment-rate], [data-supervisor-rate], [data-discount], [data-equipment-cost], [data-supervisor-cost], [data-day-total], [data-extra-field]')) update();
    });
    panel.querySelectorAll('[data-hours], [data-equipment-rate], [data-supervisor-rate], [data-discount], [data-observations], [data-mobilization], [data-equipment-name]').forEach(input => {
        input.dataset.savedValue = input.value;
    });
    panel.addEventListener('change', async event => {
        if (!event.target.matches('[data-count-all]')) return;
        const included = countAll.checked;
        const inputs = countedInputs();
        const records = {ventanilla: [], santa_rosa: []};
        inputs.forEach(input => {
            const row = input.closest('.valuation-equipment');
            records[row.dataset.site].push(Number(row.dataset.sourceId));
            input.disabled = true;
        });
        countAll.disabled = true;
        saveStatus.classList.remove('is-error');
        saveStatus.textContent = 'Guardando cambios…';
        const body = new FormData();
        body.set('csrf_token', csrfToken);
        body.set('campo', 'bloqueo_masivo');
        body.set('valor', included ? '0' : '1');
        body.set('registros', JSON.stringify(records));
        try {
            const response = await fetch(saveUrl, {method: 'POST', body, credentials: 'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudieron guardar los cambios.');
            inputs.forEach(input => setIncluded(input.closest('.valuation-equipment'), included));
            update();
            saveStatus.textContent = '';
            <?php if (!$showExcluded): ?>if (!included) window.location.reload();<?php endif; ?>
        } catch (error) {
            syncCountAll();
            saveStatus.textContent = error.message || 'No se pudieron guardar los cambios.';
            saveStatus.classList.add('is-error');
        } finally {
            inputs.forEach(input => { input.disabled = false; });
            countAll.disabled = false;
        }
    });
    panel.addEventListener('change', async event => {
        const checkbox = event.target;
        if (!checkbox.matches('[data-counted]')) return;
        const row = checkbox.closest('.valuation-equipment');
        const included = checkbox.checked;
        checkbox.disabled = true;
        if (countAll) countAll.disabled = true;
        saveStatus.classList.remove('is-error');
        saveStatus.textContent = 'Guardando cambio…';
        const body = new FormData();
        body.set('csrf_token', csrfToken);
        body.set('sede', row.dataset.site);
        body.set('charla_id', row.dataset.sourceId);
        body.set('campo', 'bloqueado');
        body.set('valor', included ? '0' : '1');
        try {
            const response = await fetch(saveUrl, {method: 'POST', body, credentials: 'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el cambio.');
            setIncluded(row, included);
            update();
            saveStatus.textContent = '';
            <?php if (!$showExcluded): ?>if (!included) window.location.reload();<?php endif; ?>
        } catch (error) {
            checkbox.checked = !included;
            saveStatus.textContent = error.message || 'No se pudo guardar el cambio.';
            saveStatus.classList.add('is-error');
        } finally {
            checkbox.disabled = false;
            if (countAll) countAll.disabled = false;
        }
    });
    panel.addEventListener('change', async event => {
        const input = event.target;
        if (!input.matches('[data-hours], [data-equipment-rate], [data-supervisor-rate], [data-discount], [data-observations], [data-mobilization], [data-equipment-name]')) return;
        const row = input.closest('.valuation-equipment');
        const isSupervisor = input.matches('[data-supervisor-rate]');
        const isText = input.matches('[data-observations], [data-equipment-name]');
        if (input.matches('[data-equipment-name]')) input.value = input.value.trim();
        const related = isSupervisor
            ? [...panel.querySelectorAll('.valuation-equipment')].filter(item => item.dataset.group === row.dataset.group).map(item => item.querySelector('[data-supervisor-rate]'))
            : [input];
        if (!input.checkValidity() || (input.matches('[data-equipment-name]') && !input.value) || (!isText && !input.matches('[data-mobilization]') && input.value.trim() === '')) {
            related.forEach(item => { item.value = item.dataset.savedValue; });
            update();
            saveStatus.textContent = 'Ingrese un valor válido.';
            saveStatus.classList.add('is-error');
            return;
        }
        const body = new FormData();
        body.set('csrf_token', csrfToken);
        body.set('sede', row.dataset.site);
        body.set('charla_id', row.dataset.sourceId);
        body.set('campo', input.matches('[data-equipment-name]') ? 'nombre_equipo' : isSupervisor ? 'tarifa_supervisor' : input.matches('[data-hours]') ? 'horas_trabajo' : input.matches('[data-equipment-rate]') ? 'tarifa_equipo' : input.matches('[data-discount]') ? 'descuento' : input.matches('[data-mobilization]') ? 'movilizacion_desmovilizacion' : 'observaciones');
        body.set('valor', input.value);
        related.forEach(item => { item.disabled = true; });
        saveStatus.classList.remove('is-error');
        saveStatus.textContent = 'Guardando cambio…';
        try {
            const response = await fetch(saveUrl, {method: 'POST', body, credentials: 'same-origin', keepalive: true});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el cambio.');
            const displayValue = isText || result.value === '' ? result.value : String(Number(result.value));
            related.forEach(item => { item.value = displayValue; item.dataset.savedValue = displayValue; });
            if (input.matches('[data-equipment-name]')) {
                row.dataset.equipment = displayValue;
                if (equipmentFilter && ![...equipmentFilter.querySelectorAll('[data-equipment-filter]')].some(button => normalizeEquipment(button.dataset.equipmentFilter) === normalizeEquipment(displayValue))) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'valuation-equipment-chip';
                    button.dataset.equipmentFilter = displayValue;
                    button.setAttribute('aria-pressed', 'false');
                    button.textContent = displayValue;
                    equipmentFilter.appendChild(button);
                }
            }
            if (input.matches('[data-mobilization]')) update();
            saveStatus.textContent = 'Cambio guardado.';
        } catch (error) {
            related.forEach(item => { item.value = item.dataset.savedValue; });
            update();
            saveStatus.textContent = error.message || 'No se pudo guardar el cambio.';
            saveStatus.classList.add('is-error');
        } finally {
            related.forEach(item => { item.disabled = false; });
        }
    });
    panel.addEventListener('change', async event => {
        const input = event.target;
        if (!input.matches('[data-extra-field]')) return;
        const row = input.closest('.valuation-equipment');
        if (!input.checkValidity()) { input.value = input.dataset.savedValue; update(); saveStatus.textContent = 'Ingrese un importe v?lido.'; saveStatus.classList.add('is-error'); return; }
        const body = new FormData();
        body.set('csrf_token', csrfToken); body.set('accion', 'valor'); body.set('sede', row.dataset.site);
        body.set('charla_id', row.dataset.sourceId); body.set('campo_id', input.dataset.extraField); body.set('valor', input.value.trim());
        input.disabled = true; saveStatus.classList.remove('is-error'); saveStatus.textContent = 'Guardando cambio?';
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/servicios/empresa_maquirenta/valorizacion_campos_adicionales.php') ?>, {method:'POST', body, credentials:'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el importe.');
            input.dataset.savedValue = input.value; saveStatus.textContent = 'Cambio guardado.';
        } catch (error) { input.value = input.dataset.savedValue; saveStatus.textContent = error.message; saveStatus.classList.add('is-error'); }
        finally { input.disabled = !row.querySelector('[data-counted]').checked; update(); }
    });
    panel.addEventListener('change', async event => {
        const input = event.target;
        if (!input.matches('[data-equipment-cost], [data-supervisor-cost], [data-day-total]')) return;
        if (!input.checkValidity()) {
            input.value = input.dataset.savedValue;
            saveStatus.textContent = 'Ingrese un importe válido.';
            saveStatus.classList.add('is-error');
            return;
        }
        const row = input.closest('.valuation-equipment');
        const field = input.matches('[data-equipment-cost]') ? 'costo_equipo' : input.matches('[data-supervisor-cost]') ? 'costo_supervisor' : 'total';
        const body = new FormData();
        body.set('csrf_token', csrfToken);
        body.set('sede', row.dataset.site);
        body.set('charla_id', row.dataset.sourceId);
        body.set('campo', field);
        const rawOverride = input.value.trim();
        const extraSum = field === 'total' ? [...panel.querySelectorAll('.valuation-equipment')].filter(item => item.dataset.group === row.dataset.group && item.querySelector('[data-counted]').checked).reduce((sum, item) => sum + [...item.querySelectorAll('[data-extra-field]')].reduce((n, extra) => n + value(extra), 0), 0) : 0;
        if (field === 'total' && rawOverride !== '' && Number(rawOverride) < extraSum) { input.value = input.dataset.savedValue; saveStatus.textContent = 'El total no puede ser menor que los campos adicionales.'; saveStatus.classList.add('is-error'); return; }
        const savedOverride = field === 'total' && rawOverride !== '' ? (Number(rawOverride) - extraSum).toFixed(2) : rawOverride;
        body.set('valor', savedOverride);
        input.disabled = true;
        saveStatus.classList.remove('is-error');
        saveStatus.textContent = 'Guardando ajuste…';
        try {
            const response = await fetch(saveUrl, {method: 'POST', body, credentials: 'same-origin'});
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'No se pudo guardar el ajuste.');
            input.dataset.override = rawOverride === '' ? '0' : '1';
            if (field === 'total') input.dataset.baseOverride = savedOverride;
            input.blur();
            update();
            input.dataset.savedValue = input.value;
            saveStatus.textContent = 'Ajuste guardado. Deje el campo vacío para volver al cálculo automático.';
        } catch (error) {
            input.value = input.dataset.savedValue;
            update();
            saveStatus.textContent = error.message || 'No se pudo guardar el ajuste.';
            saveStatus.classList.add('is-error');
        } finally {
            input.disabled = false;
        }
    });
    panel.querySelectorAll('[data-day-total]').forEach(input => { input.dataset.baseOverride = input.value; });
    panel.querySelectorAll('[data-extra-field]').forEach(input => { input.dataset.savedValue = input.value; });
    update();
    panel.querySelectorAll('[data-equipment-cost], [data-supervisor-cost], [data-day-total]').forEach(input => { input.dataset.savedValue = input.value; });
})();
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
