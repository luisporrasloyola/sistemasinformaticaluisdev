<?php
declare(strict_types=1);

function personal_expense_is_initial_day(string $date): bool
{
    return substr($date, 8, 2) === '01' || substr($date, 8, 2) === '02';
}

/** Fechas 1 y 2 comprendidas en el periodo consultado. */
function personal_expense_initial_days(string $start, string $end): array
{
    $days = [];
    $month = new DateTimeImmutable(substr($start, 0, 7) . '-01');
    while ($month->format('Y-m-d') <= $end) {
        foreach (['01', '02'] as $day) {
            $date = $month->format('Y-m-') . $day;
            if ($date >= $start && $date <= $end) $days[] = $date;
        }
        $month = $month->modify('+1 month');
    }
    return $days;
}
