<?php
declare(strict_types=1);

function worker_wallets_normalize(mixed $wallets): array
{
    if (is_string($wallets)) $wallets = json_decode($wallets, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($wallets) || !array_is_list($wallets) || count($wallets) > 20) throw new DomainException('La lista de billeteras digitales no es válida.');
    $result = [];
    foreach ($wallets as $wallet) {
        if (!is_array($wallet)) throw new DomainException('Revise los datos de las billeteras digitales.');
        $name = trim((string) ($wallet['name'] ?? ''));
        $number = trim((string) ($wallet['number'] ?? ''));
        if ($name === '' || $number === '' || mb_strlen($name) > 80 || mb_strlen($number) > 40) throw new DomainException('Ingrese una billetera y un número válidos.');
        $result[] = ['name' => $name, 'number' => $number];
    }
    return $result;
}
