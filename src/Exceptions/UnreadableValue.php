<?php

namespace IonDonos\Reconcile\Exceptions;

use IonDonos\Reconcile\Core\FieldType;

final class UnreadableValue extends ReconcileException
{
    public static function for(string $class, string $path, FieldType $type, mixed $value): self
    {
        return new self(sprintf(
            '%s: the value at %s cannot be read as %s, it is %s.',
            $class,
            $path,
            $type->value,
            get_debug_type($value),
        ));
    }

    /**
     * A describer gave something else where the diff and the merge need a record they can compare.
     *
     * @internal
     */
    public static function noSnapshot(string $class, string $path, mixed $value): self
    {
        return new self(sprintf('%s: the record at %s has to be a Snapshot, it is %s.', $class, $path, get_debug_type($value)));
    }

    /** @internal */
    public static function notSet(string $class, string $property): self
    {
        return new self(sprintf('%s: the property %s has not been given a value yet.', $class, $property));
    }

    public static function nullNotAllowed(string $class, string $path): self
    {
        return new self(sprintf('%s: the value at %s is null, but the field may not be null.', $class, $path));
    }
}
