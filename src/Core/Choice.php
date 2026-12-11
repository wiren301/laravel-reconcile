<?php

namespace IonDonos\Reconcile\Core;

use IonDonos\Reconcile\Exceptions\InvalidPick;

enum Choice: string
{
    case Keep = 'keep';
    case Take = 'take';
    case Leave = 'leave';
    case Delete = 'delete';

    /**
     * Reads a choice that came from outside, such as a page that sent its picks.
     *
     * @internal
     */
    public static function read(mixed $value, string $path): self
    {
        return (is_string($value) ? self::tryFrom($value) : null) ?? throw InvalidPick::because($path, 'unknown choice');
    }
}
