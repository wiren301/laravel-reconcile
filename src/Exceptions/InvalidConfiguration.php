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
    public static function ownEvents(string $class): self
    {
        return new self(sprintf('%s uses LogsChanges and has a fireModelEvent() method of its own, so no change would be logged. Move that method to a parent class.', $class));
    }

    /** @internal */
    public static function unknownKey(string $class, string $key): self
    {
        return new self(sprintf('%s uses LogsChanges. The record was saved, but the model does not know its %s, so there is nothing to log the change under. Set the key before you save, or set $incrementing to true on the model when the database counts it.', $class, $key));
    }

    /** @internal */
    public static function noKey(string $class): self
    {
        return new self(sprintf('%s uses LogsChanges, but it has no key of one column to find the history of a record by. Remove the trait.', $class));
    }
}
