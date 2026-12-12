<?php
declare(strict_types=1);

require_once __DIR__ . '/attendance_segment_time.php';

/** Divide una ventana elegible en fechas reales; no crea marcaciones. */
function attendance_segment_add_dated_window(array &$windows, int $worker, int $start, int $end): void
{
    for ($cursor = $start; $cursor < $end;) {
        $date = date('Y-m-d', $cursor);
        $next = strtotime($date . ' +1 day');
        $limit = min($end, $next);
        $windows[$worker][$date][] = [$cursor, $limit];
        $cursor = $limit;
    }
}

/**
 * Identifica ventanas autorizadas de entrada y de salida por ocurrencia de horario.
 * La autorización de entrada corresponde a la fecha en la que empezó el turno.
 */
function attendance_segment_overtime_windows(array $segments, array $scheduleDays, array $earlyAuthorizations): array
{
    $occurrences = [];
    foreach ($segments as $segment) {
        $worker = (int) $segment['worker_id'];
        $date = (string) $segment['work_date'];
        $scheduleId = (int) $segment['schedule_id'];
        $day = $scheduleDays[$scheduleId][(int) (new DateTimeImmutable($date))->format('N')] ?? null;
        if (!$day) continue;
        $scheduledEntry = (string) ($day['entry_time'] ?? $day['entry_start'] ?? '');
        $scheduledExit = (string) ($day['exit_time'] ?? $day['exit_start'] ?? '');
        $entry = strtotime((string) $segment['entry_at']);
        $exit = strtotime((string) $segment['exit_at']);
        $officialEntry = strtotime($date . ' ' . $scheduledEntry);
        $officialExit = strtotime($date . ' ' . $scheduledExit);
        if ($entry === false || $exit === false || $officialEntry === false || $officialExit === false) continue;
        if ($officialExit <= $officialEntry) $officialExit = strtotime('+1 day', $officialExit);
        $key = $worker . '|' . $date . '|' . $scheduleId;
        if (!isset($occurrences[$key])) {
            $occurrences[$key] = compact('worker', 'date', 'entry', 'exit', 'officialEntry', 'officialExit');
        } else {
            $occurrences[$key]['entry'] = min($occurrences[$key]['entry'], $entry);
            $occurrences[$key]['exit'] = max($occurrences[$key]['exit'], $exit);
        }
    }
    $early = [];
    $late = [];
    $eligible = [];
    $afterSchedule = [];
    foreach ($occurrences as $period) {
        $worker = $period['worker'];
        $date = $period['date'];
        if ($period['entry'] < $period['officialEntry']) {
            $eligible[$worker][$date] = true;
            if (!empty($earlyAuthorizations[$worker][$date])) {
                attendance_segment_add_dated_window($early, $worker, $period['entry'], $period['officialEntry']);
            }
        }
        if ($period['exit'] > $period['officialExit']) {
            for ($cursor = $period['officialExit']; $cursor < $period['exit'];) {
                $exitDate = date('Y-m-d', $cursor);
                $afterSchedule[$worker][$exitDate] = true;
                $cursor = min($period['exit'], strtotime($exitDate . ' +1 day'));
            }
            if ($period['exit'] > $period['officialExit'] + 15 * 60) {
                attendance_segment_add_dated_window($late, $worker, $period['officialExit'], $period['exit']);
            }
        }
    }
    return ['early' => $early, 'exit' => $late,
        'early_eligible' => $eligible, 'exit_after_schedule' => $afterSchedule];
}

/**
 * Consume primero la base neta de la fecha. Los minutos excedentes se asignan
 * una sola vez: entrada autorizada, salida elegible y resto por acumulación.
 */
function attendance_segment_overtime_day(array $netIntervals, int $netMinutes, int $baseMinutes,
    array $earlyWindows, array $exitWindows): array
{
    $quotaSeconds = max(0, $baseMinutes) * 60;
    $consumedSeconds = 0;
    $excess = [];
    foreach (attendance_segment_union($netIntervals) as [$start, $end]) {
        $duration = $end - $start;
        $remainingBase = max(0, $quotaSeconds - $consumedSeconds);
        if ($duration > $remainingBase) $excess[] = [$start + $remainingBase, $end];
        $consumedSeconds += $duration;
    }
    $total = max(0, $netMinutes - max(0, $baseMinutes));
    $early = min($total, intdiv(attendance_segment_intersection_seconds($excess, $earlyWindows), 60));
    $withoutEarly = attendance_segment_subtract($excess, $earlyWindows);
    $exit = min($total - $early,
        intdiv(attendance_segment_intersection_seconds($withoutEarly, $exitWindows), 60));
    return ['early_minutes' => $early, 'exit_minutes' => $exit,
        'accumulation_minutes' => $total - $early - $exit, 'total_minutes' => $total];
}

/** Calcula los candidatos una vez y los usa en el reporte diario. */
function attendance_segment_overtime_by_day(array $segments, array $scheduleDays,
    array $dailyTotals, array $earlyAuthorizations): array
{
    $windows = attendance_segment_overtime_windows($segments, $scheduleDays, $earlyAuthorizations);
    $result = [];
    foreach ($dailyTotals as $worker => $dates) {
        foreach ($dates as $date => $day) {
            if (!empty($day['break_pending'])) continue;
            $weekday = (int) (new DateTimeImmutable($date))->format('N');
            $base = $weekday === 7 ? 0 : ($weekday === 6 ? 300 : 510);
            $net = $day['net_intervals'] ?? [];
            $early = $windows['early'][$worker][$date] ?? [];
            $exit = $windows['exit'][$worker][$date] ?? [];
            $eligibleEarly = min((int) $day['net_minutes'], intdiv(attendance_segment_intersection_seconds($net, $early), 60));
            $eligibleExit = min(max(0, (int) $day['net_minutes'] - $eligibleEarly), intdiv(attendance_segment_intersection_seconds(
                attendance_segment_subtract($net, $early), $exit), 60));
            $result[$worker][$date] = attendance_segment_overtime_day(
                $net, (int) $day['net_minutes'], $base, $early, $exit
            ) + [
                'eligible_early_minutes' => $eligibleEarly,
                'eligible_exit_minutes' => $eligibleExit,
                'early_eligible' => !empty($windows['early_eligible'][$worker][$date]),
                'exit_after_schedule' => !empty($windows['exit_after_schedule'][$worker][$date]),
            ];
        }
    }
    return $result;
}
