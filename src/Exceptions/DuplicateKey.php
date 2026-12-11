<?php

namespace IonDonos\Reconcile\Exceptions;

final class DuplicateKey extends ReconcileException
{
    /** @internal */
    public static function in(string $class, string $path, string $key): self
    {
        return new self(sprintf('%s: the list at %s holds the key [%s] more than once.', $class, $path, $key));
    }
}
