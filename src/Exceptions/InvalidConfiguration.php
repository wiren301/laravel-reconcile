<?php

namespace IonDonos\Reconcile\Exceptions;

final class InvalidConfiguration extends ReconcileException
{
    /** @internal */
    public static function notA(string $key, string $class, string $expected): self
    {
        return new self(sprintf('config reconcile.%s: %s is not a %s.', $key, $class, $expected));
    }

    /** @internal */
    public static function loggedTwice(string $class): self
    {
        return new self(sprintf('%s uses LogsChanges and also the LogsActivity of spatie, so every change would be logged twice. Remove one of the two.', $class));
    }

    /** @internal */
    public static function unknownKey(string $class, string $key): self
    {
        return new self(sprintf('%s uses LogsChanges. The record was saved, but the model does not know its %s, so there is nothing to log the change under. Set the key before you save.', $class, $key));
    }

    /** @internal */
    public static function noKey(string $class, string $key): self
    {
        return new self(sprintf('%s uses LogsChanges, but its table has no column %s to find the history of a record by. Remove the trait.', $class, $key));
    }
}
