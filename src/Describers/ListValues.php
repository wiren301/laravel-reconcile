<?php

namespace IonDonos\Reconcile\Describers;

use Illuminate\Support\Collection;

/** @internal */
final class ListValues
{
    public static function isList(string $type): bool
    {
        return $type === 'array' || is_a($type, Collection::class, true);
    }

    /**
     * @return array<array-key, mixed>|null null for what is no list
     */
    public static function of(mixed $list): ?array
    {
        return match (true) {
            $list instanceof Collection => $list->all(),
            is_array($list) => $list,
            default => null,
        };
    }

    /**
     * The same kind of list as the original, with other items.
     *
     * @param  list<mixed>  $items
     */
    public static function like(mixed $original, array $items): mixed
    {
        return $original instanceof Collection ? new ($original::class)($items) : $items;
    }
}
