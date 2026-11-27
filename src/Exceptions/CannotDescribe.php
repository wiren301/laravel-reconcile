<?php

namespace IonDonos\Reconcile\Exceptions;

final class CannotDescribe extends ReconcileException
{
    public static function field(string $class, string $property, string $reason): self
    {
        return new self(sprintf('%s: cannot describe %s, %s.', $class, $property, $reason));
    }
}
