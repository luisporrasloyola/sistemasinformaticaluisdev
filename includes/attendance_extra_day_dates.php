<?php
declare(strict_types=1);

require_once __DIR__ . '/attendance_calendar.php';

/** Fechas extra con marcación y numeración acumulada por trabajador. */
function attendance_extra_day_dates(PDO $pdo, array $workerIds, string $from, string $through, bool $includeUpcoming = false): array
{
    $workerIds = array_values(array_unique(array_filter(array_map('intval', $workerIds))));
    $result = [];
    $programmed = [];
    if (!$workerIds || $through < $from) return ['dates' => $result, 'programmed' => $programmed, 'available' => true];
    $yesterday = (new DateTimeImmutable('today'))->modify('-1 day')->format('Y-m-d');
    $end = $includeUpcoming ? $through : min($through, $yesterday);
    if ($end < $from) return ['dates' => $result, 'programmed' => $programmed, 'available' => true];
    $scanFrom = '1900-01-01';
    $available = true;

    foreach (array_chunk($workerIds, 300) as $ids) {
        $places = implode(',', array_fill(0, count($ids), '?'));
        $byWorker = [];
        $activeByWorker = [];
        $historicalByWorker = [];
        try {
            $assignments = $pdo->prepare("SELECT worker_id, status, day_type, valid_from,
                    CASE WHEN deactivated_at IS NOT NULL
                        THEN LEAST(COALESCE(valid_until, DATE(deactivated_at)), DATE(deactivated_at))
                        ELSE valid_until END AS valid_until
                FROM attendance_assignments
                WHERE worker_id IN ($places) AND valid_from <= ?
                  AND (valid_until IS NULL OR valid_until >= ?)
                  AND (status = 1 OR deactivated_at IS NOT NULL)
                ORDER BY id");
            $assignments->execute([...$ids, $end, $scanFrom]);
            foreach ($assignments->fetchAll() as $assignment) {
                $start = max($scanFrom, (string) $assignment['valid_from']);
                $finish = min($end, (string) ($assignment['valid_until'] ?: $end));
                if ($finish < $start) continue;
                $cursor = new DateTimeImmutable($start);
                $last = new DateTimeImmutable($finish);
                while ($cursor <= $last) {
                    $id = (int) $assignment['worker_id'];
                    $date = $cursor->format('Y-m-d');
                    if ((int) $assignment['status'] === 1) {
                        $activeByWorker[$id][$date] = ($activeByWorker[$id][$date] ?? false)
                            || $assignment['day_type'] === 'extra';
                    } else {
                        $historicalByWorker[$id][$date] = $assignment['day_type'] === 'extra';
                    }
                    $cursor = $cursor->modify('+1 day');
                }
            }
            $byWorker = $historicalByWorker;
            foreach ($activeByWorker as $id => $dates) {
                foreach ($dates as $date => $isExtra) $byWorker[$id][$date] = $isExtra;
            }
        } catch (PDOException $error) {
            if (!in_array($error->getCode(), ['42S22', '42S02'], true)) throw $error;
            $available = false;
        }

        try {
            $overrides = $pdo->prepare("SELECT worker_id, work_date, day_type FROM attendance_extra_days
                WHERE worker_id IN ($places) AND work_date BETWEEN ? AND ?");
            $overrides->execute([...$ids, $scanFrom, $end]);
            $rows = $overrides->fetchAll();
        } catch (PDOException $error) {
            if ($error->getCode() === '42S22') {
                $overrides = $pdo->prepare("SELECT worker_id, work_date, 'extra' AS day_type FROM attendance_extra_days
                    WHERE worker_id IN ($places) AND work_date BETWEEN ? AND ?");
                $overrides->execute([...$ids, $scanFrom, $end]);
                $rows = $overrides->fetchAll();
            } elseif ($error->getCode() === '42S02') {
                $available = false;
                $rows = [];
            } else {
                throw $error;
            }
        }
        foreach ($rows as $row) {
            $id = (int) $row['worker_id'];
            $date = (string) $row['work_date'];
            if ($row['day_type'] === 'regular') unset($byWorker[$id][$date]);
            else $byWorker[$id][$date] = true;
        }
        $firstExtraDate = null;
        foreach ($byWorker as $dates) {
            foreach ($dates as $date => $isExtra) {
                if ($isExtra && ($firstExtraDate === null || $date < $firstExtraDate)) {
                    $firstExtraDate = $date;
                }
            }
        }
        if ($firstExtraDate === null) continue;

        $markedDates = [];
        $marks = $pdo->prepare("SELECT DISTINCT worker_id, mark_date FROM attendance_marks
            WHERE worker_id IN ($places) AND mark_date BETWEEN ? AND ?
              AND mark_type IN ('entrada', 'salida')");
        $marks->execute([...$ids, $firstExtraDate, $end]);
        foreach ($marks->fetchAll() as $mark) {
            $markedDates[(int) $mark['worker_id']][(string) $mark['mark_date']] = true;
        }
        // Un tramo nocturno cerrado también acredita su parte posterior a medianoche,
        // aunque las dos marcaciones reales conserven la fecha de inicio del turno.
        try {
            $carry = $pdo->prepare("SELECT s.worker_id,s.work_date,x.marked_at AS exit_at
                FROM attendance_work_segments s
                JOIN attendance_marks x ON x.id=s.exit_mark_id
                WHERE s.worker_id IN ($places)
                  AND s.work_date BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND ?
                  AND x.marked_at > ?");
            $carry->execute([...$ids, $firstExtraDate, $end, $firstExtraDate . ' 00:00:00']);
            foreach ($carry->fetchAll() as $segment) {
                $last = date('Y-m-d', strtotime((string) $segment['exit_at']) - 1);
                for ($spill = (new DateTimeImmutable((string) $segment['work_date']))->modify('+1 day')->format('Y-m-d');
                    $spill <= $last && $spill <= $end;
                    $spill = (new DateTimeImmutable($spill))->modify('+1 day')->format('Y-m-d')) {
                    if ($spill >= $firstExtraDate) $markedDates[(int) $segment['worker_id']][$spill] = true;
                }
            }
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') throw $error;
        }

        $companies = [];
        $workers = $pdo->prepare("SELECT id, company_id FROM workers WHERE id IN ($places)");
        $workers->execute($ids);
        foreach ($workers->fetchAll() as $worker) {
            $companies[(int) $worker['id']] = (int) $worker['company_id'];
        }
        $calendarEvents = attendance_calendar_events_between($firstExtraDate, $end);
        $manualAbsences = [];
        $absences = $pdo->prepare("SELECT worker_id, mark_date FROM attendance_manual_day_overrides
            WHERE worker_id IN ($places) AND mark_date BETWEEN ? AND ? AND attendance_status = 'falta'");
        $absences->execute([...$ids, $firstExtraDate, $end]);
        foreach ($absences->fetchAll() as $absence) {
            $manualAbsences[(int) $absence['worker_id']][(string) $absence['mark_date']] = true;
        }
        foreach ($byWorker as $id => $dates) {
            ksort($dates);
            $number = 0;
            foreach ($dates as $date => $isExtra) {
                if (!$isExtra) continue;
                if (isset($manualAbsences[$id][$date])
                    || attendance_calendar_resolve_event($calendarEvents, $date, (int) $id, $companies[(int) $id] ?? 0)) {
                    continue;
                }
                if ($date >= $from) $programmed[$id][$date] = true;
                if (!isset($markedDates[$id][$date])) continue;
                ++$number;
                if ($date >= $from) $result[$id][$date] = $number;
            }
        }
    }
    return ['dates' => $result, 'programmed' => $programmed, 'available' => $available];
}
