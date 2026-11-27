<?php

namespace IonDonos\Reconcile\Exceptions;

final class ClassMismatch extends ReconcileException
{
    public static function between(string $a, string $b): self
    {
        return new self(sprintf('Cannot compare a %s with a %s.', $a, $b));
    }
}
