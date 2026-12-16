<?php

namespace IonDonos\Reconcile\Describers;

use Illuminate\Support\Collection;
use Spatie\LaravelData\DataCollection;

/** @internal */
final class ListValues
{
    public static function isList(string $type): bool
    {
        return $type === 'array' || is_a($type, Collection::class, true) || is_a($type, DataCollection::class, true);
    }

    /**
     * @return array<array-key, mixed>|null null for what is no list
     */
    public static function of(mixed $list): ?array
    {
        return match (true) {
            $list instanceof Collection => $list->all(),
            $list instanceof DataCollection => $list->items(),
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
        return match (true) {
            $original instanceof Collection => new ($original::class)($items),
            $original instanceof DataCollection => new ($original::class)($original->dataClass, $items),
            default => $items,
        };
    }
}
