<?php

namespace IonDonos\Reconcile\Core;

use Stringable;

final readonly class ItemKey implements Stringable
{
    /**
     * @param  list<string|int>  $values
     * @param  string|null  $group  the group of the item, see Snapshot
     *
     * @internal
     */
    public function __construct(public array $values, public ?string $group = null) {}

    public function __toString(): string
    {
        if (count($this->values) === 1) {
            return (string) $this->values[0];
        }

        return implode(',', array_map(fn (string|int $value): string => addcslashes((string) $value, ',\\'), $this->values));
    }

    /** @internal */
    public function id(): string
    {
        $key = $this->group === null ? $this->values : [$this->group, $this->values];

        // JSON refuses a string that isn't valid UTF-8, such as a binary key.
        return json_encode($key) ?: serialize($key);
    }

    /**
     * The key as people read it. The values alone can be the same in two groups.
     *
     * @internal
     */
    public function label(): string
    {
        return $this->group === null ? (string) $this : sprintf('%s (%s)', $this, $this->group);
    }
}
