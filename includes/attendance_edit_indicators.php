<?php
declare(strict_types=1);

/** Lee en bloque las correcciones disponibles; no interpreta una marcación como edición. */
function attendance_edit_indicators(PDO $pdo, int $workerId, string $from, string $to): array
{
    $result = ['latest' => [], 'fields' => []];
    $sources = [
        ['attendance_manual_adjustments','mark_date','adjusted_by_user_id','created_at'],
        ['attendance_manual_day_overrides','mark_date','adjusted_by_user_id','updated_at'],
        ['attendance_daily_result_overrides','work_date','updated_by_user_id','updated_at'],
        ['attendance_daily_project_overrides','work_date','updated_by_user_id','updated_at'],
        ['attendance_daily_segment_projects','work_date','updated_by_user_id','updated_at'],
        ['attendance_daily_segment_locations','work_date','updated_by_user_id','updated_at'],
        ['attendance_calendar_corrections','calendar_date','adjusted_by_user_id','created_at'],
        ['attendance_worked_hour_adjustments','work_date','enabled_by_user_id','enabled_at'],
        ['attendance_worked_hour_doublings','work_date','enabled_by_user_id','enabled_at'],
        ['attendance_report_change_history','work_date','actor_id','created_at'],
    ];
    foreach ($sources as [$table,$dateColumn,$userColumn,$timeColumn]) {
        try {
            $stmt = $pdo->prepare("SELECT a.$dateColumn AS work_date,a.$timeColumn AS changed_at,u.name FROM $table a LEFT JOIN users u ON u.id=a.$userColumn WHERE a.worker_id=? AND a.$dateColumn BETWEEN ? AND ? ORDER BY a.$timeColumn DESC");
            $stmt->execute([$workerId,$from,$to]);
            foreach ($stmt as $item) {
                $date = (string)$item['work_date'];
                if (!isset($result['latest'][$date]) || (string)$item['changed_at'] > (string)$result['latest'][$date]['changed_at']) $result['latest'][$date] = $item;
            }
        } catch (PDOException $e) { if (!in_array($e->getCode(), ['42S02','42S22'], true)) throw $e; }
    }
    try {
        $stmt=$pdo->prepare('SELECT work_date,entry_mark_id,fields_json FROM attendance_manual_field_highlights WHERE worker_id=? AND work_date BETWEEN ? AND ?');
        $stmt->execute([$workerId,$from,$to]);
        foreach ($stmt as $item) $result['fields'][$item['work_date']][(int)$item['entry_mark_id']] = json_decode((string)$item['fields_json'],true) ?: [];
    } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
    foreach ([['attendance_daily_segment_projects','project'],['attendance_daily_segment_locations',null]] as [$table,$field]) {
        try {
            $stmt=$pdo->prepare("SELECT * FROM $table WHERE worker_id=? AND work_date BETWEEN ? AND ?");
            $stmt->execute([$workerId,$from,$to]);
            foreach ($stmt as $item) {
                $key=$field ?? (($item['mark_type'] ?? '') === 'entrada' ? 'entry_location' : 'exit_location');
                $result['fields'][$item['work_date']][(int)$item['entry_mark_id']][]=$key;
            }
        } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
    }
    foreach ([['attendance_daily_project_overrides','project'],['attendance_daily_result_overrides','result'],['attendance_manual_day_overrides','result']] as [$table,$field]) {
        try {
            $column = $table === 'attendance_manual_day_overrides' ? 'mark_date' : 'work_date';
            $stmt=$pdo->prepare("SELECT $column AS work_date FROM $table WHERE worker_id=? AND $column BETWEEN ? AND ?");
            $stmt->execute([$workerId,$from,$to]);
            foreach ($stmt as $item) $result['fields'][$item['work_date']][0][]=$field;
        } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
    }
    return $result;
}
