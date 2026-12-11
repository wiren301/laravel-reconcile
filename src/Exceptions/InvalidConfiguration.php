<?php

namespace IonDonos\Reconcile\Exceptions;

final class InvalidConfiguration extends ReconcileException
{
    /** @internal */
    public static function notA(string $key, string $class, string $expected): self
    {
        return new self(sprintf('config reconcile.%s: %s is not a %s.', $key, $class, $expected));
    }
}
