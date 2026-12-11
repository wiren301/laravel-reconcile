<?php

namespace IonDonos\Reconcile\Exceptions;

final class StaleMerge extends ReconcileException
{
    /** @internal */
    public static function for(string $class, int|string $keepKey, int|string $otherKey): self
    {
        return new self(sprintf(
            'The plan to merge %s %s into %s %s is stale: one of the records or their related rows changed after it was made.',
            $class, $otherKey, $class, $keepKey,
        ));
    }
}
