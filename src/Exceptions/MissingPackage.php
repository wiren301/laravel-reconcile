<?php

namespace IonDonos\Reconcile\Exceptions;

final class MissingPackage extends ReconcileException
{
    /** @internal */
    public static function for(string $package, string $feature): self
    {
        return new self(sprintf('%s needs the %s package. Install it with: composer require %s', $feature, $package, $package));
    }
}
