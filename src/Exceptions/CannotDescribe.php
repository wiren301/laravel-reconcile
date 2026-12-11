<?php

namespace IonDonos\Reconcile\Exceptions;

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
    public static function noDescriber(string $class): self
    {
        return new self(sprintf('%s: no describer supports this class.', $class));
    }
}
