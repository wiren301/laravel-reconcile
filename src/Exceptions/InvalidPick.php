<?php

namespace IonDonos\Reconcile\Exceptions;

final class InvalidPick extends ReconcileException
{
    public static function because(string $path, string $reason): self
    {
        return new self(sprintf('Invalid pick at %s: %s.', $path, $reason));
    }
}
