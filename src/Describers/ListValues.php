<?php

namespace IonDonos\Reconcile\Describers;

use Illuminate\Support\Collection;
use Spatie\LaravelData\Contracts\BaseData;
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
     * Adds items under the number they have in the other list, unless that number is taken or both lists just count.
     *
     * @param  array<array-key, mixed>  $items
     * @param  array<array-key, mixed>  $other
     * @param  list<int>  $positions  of the items to add, in the other list
     * @return array<array-key, mixed>
     */
    public static function add(array $items, array $other, array $positions): array
    {
        $isCounting = array_is_list($items) && array_is_list($other);
        $keys = array_keys($other);

        foreach ($positions as $position) {
            $key = $keys[$position];

            if ($isCounting || array_key_exists($key, $items)) {
                $items[] = $other[$key];
            } else {
                $items[$key] = $other[$key];
            }
        }

        return $items;
    }

    /**
     * A list of the declared type. It is only of the class of the kept list when that fits, as a lazy value can give any
     * kind of list.
     *
     * @param  array<array-key, mixed>  $items
     */
    public static function make(string $type, string $itemClass, mixed $kept, array $items): mixed
    {
        $fits = $kept instanceof $type;

        return match (true) {
            $kept instanceof DataCollection && $fits => new ($kept::class)($kept->dataClass, $items),
            is_a($type, DataCollection::class, true) && is_a($itemClass, BaseData::class, true) => new $type($itemClass, $items),
            is_a($type, Collection::class, true) => $kept instanceof Collection && $fits ? new ($kept::class)($items) : new $type($items),
            default => $items,
        };
    }
}
