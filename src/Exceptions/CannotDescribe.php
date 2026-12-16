<?php

namespace IonDonos\Reconcile\Exceptions;

use Throwable;

final class CannotDescribe extends ReconcileException
{
    public static function field(string $class, string $property, string $reason): self
    {
        return new self(sprintf('%s: cannot describe %s, %s.', $class, $property, $reason));
    }

    public static function class(string $class, string $reason): self
    {
        return new self(sprintf('%s: cannot describe the class, %s.', $class, $reason));
    }

    /** @internal */
    public static function notBuilt(string $class, Throwable $reason): self
    {
        return new self(sprintf('%s: a new object cannot be built from its values.', $class), previous: $reason);
    }

    /** @internal */
    public static function noDescriber(string $class): self
    {
        return new self(sprintf('%s: no describer supports this class.', $class));
    }
}
