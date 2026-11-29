<?php

namespace IonDonos\Reconcile\Exceptions;

final class CannotMerge extends ReconcileException
{
    public static function markColumnMissing(string $class): self
    {
        return new self(sprintf('%s: retire(Retire::Mark) needs a mark column.', $class));
    }
}
