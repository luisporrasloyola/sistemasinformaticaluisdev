<?php
declare(strict_types=1);

/** La posici?n final se calcula despu?s de retirar el elemento de origen. */
function pmi_order_destination(array $items, int $index, string $direction, bool $dragMove, int $targetId, string $targetKind, string $placement): int
{
    if (!$dragMove) return $index + ($direction === 'up' ? -1 : 1);
    $targetIndex = null;
    foreach ($items as $offset => $item) {
        if ((int) $item['id'] === $targetId && $item['kind'] === $targetKind) { $targetIndex = $offset; break; }
    }
    if ($targetIndex === null) throw new RuntimeException('El destino no pertenece al mismo grupo. Actualice la lista.');
    if ($targetIndex === $index) return $index;
    return $targetIndex - ($index < $targetIndex ? 1 : 0) + ($placement === 'after' ? 1 : 0);
}

function pmi_order_insert(array $items, int $index, int $destination): array
{
    $moving = array_splice($items, $index, 1);
    array_splice($items, $destination, 0, $moving);
    return $items;
}

/** Ordena los registros por catálogo dentro de sus espacios, conservando las posiciones de las carpetas. */
function pmi_order_catalog_records(array $items): array
{
    $records = array_values(array_filter($items, static fn(array $item): bool => $item['kind'] === 'record'));
    usort($records, static fn(array $left, array $right): int =>
        ((int) $left['catalog_order'] ?: PHP_INT_MAX) <=> ((int) $right['catalog_order'] ?: PHP_INT_MAX));
    $index = 0;
    foreach ($items as &$item) {
        if ($item['kind'] === 'record') {
            $item = $records[$index++];
        }
    }
    return $items;
}

