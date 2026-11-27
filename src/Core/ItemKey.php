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
        return implode(',', $this->values);
    }

    public function id(): string
    {
        return json_encode($this->values, JSON_THROW_ON_ERROR);
    }
}
