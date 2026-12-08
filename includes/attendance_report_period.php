<?php
declare(strict_types=1);

function attendance_report_valid_date(string $value): bool
{
    if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $value)) return false;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/** El límite incluye ambos extremos del período. */
function attendance_report_valid_period(string $from, string $to): bool
{
    return attendance_report_valid_date($from) && attendance_report_valid_date($to)
        && $from <= $to
        && (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days < 366;
}

/** Cuenta días calendario, incluyendo los dos extremos. */
function attendance_purchase_range_days(string $from, string $to): int
{
    if (!attendance_report_valid_period($from, $to)) throw new InvalidArgumentException('Rango de compra inválido.');
    return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
}
