<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/attendance_report_period.php';
foreach ([['2026-12-07','2026-12-07',1],['2026-12-07','2026-12-13',7],['2026-12-30','2027-01-02',4],['2028-02-28','2028-03-01',3]] as [$from,$to,$days]) {
    if (attendance_purchase_range_days($from,$to)!==$days) throw new RuntimeException('Conteo incorrecto: '.$from);
}
foreach ([['2026-12-08','2026-12-07'],['2026-02-30','2026-03-01'],['2024-01-01','2025-01-01']] as [$from,$to]) {
    try { attendance_purchase_range_days($from,$to); throw new RuntimeException('Rango inválido aceptado.'); } catch (InvalidArgumentException) {}
}
echo "Rangos de compra: 7 comprobaciones correctas.\n";
