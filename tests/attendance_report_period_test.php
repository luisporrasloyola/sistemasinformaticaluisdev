<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/attendance_report_period.php';

$cases = [
    ['2026-12-01', '2026-12-31', true],
    ['2024-02-29', '2024-02-29', true],
    ['2026-02-29', '2026-03-01', false],
    ['2026-02-30', '2026-03-01', false],
    ['0000-01-01', '0000-01-31', false],
    ['2026-13-01', '2026-13-02', false],
    ['2026-12-31', '2026-12-01', false],
    ['2024-01-01', '2024-12-31', true],
    ['2024-01-01', '2025-01-01', false],
    ['1000-01-01', '9999-12-31', false],
];
foreach ($cases as [$from, $to, $expected]) {
    if (attendance_report_valid_period($from, $to) !== $expected) {
        throw new RuntimeException("Período incorrecto: $from / $to");
    }
}
echo count($cases) . " comprobaciones de período correctas.\n";
