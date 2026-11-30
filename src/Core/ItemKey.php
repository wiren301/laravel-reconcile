<?php

namespace IonDonos\Reconcile\Core;

use Stringable;

final readonly class ItemKey implements Stringable
{
    /**
     * @param  list<string|int>  $values
     */
    public function __construct(public array $values) {}

    public function __toString(): string
    {
        if (count($this->values) === 1) {
            return (string) $this->values[0];
        }

        return implode(',', array_map(fn (string|int $value): string => addcslashes((string) $value, ',\\'), $this->values));
    }

    public function id(): string
    {
        // JSON refuses a string that isn't valid UTF-8, such as a binary key.
        return json_encode($this->values) ?: serialize($this->values);
    }
}
