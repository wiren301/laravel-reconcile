<?php

namespace IonDonos\Reconcile\Exceptions;

use IonDonos\Reconcile\Eloquent\Conflict;

final class MergeBlocked extends ReconcileException
{
    /**
     * @param  list<Conflict>  $conflicts
     *
     * @internal
     */
    public static function because(array $conflicts): self
    {
        return new self('The merge is blocked. '.implode(' ', array_map(fn (Conflict $conflict): string => $conflict->detail, $conflicts)));
    }
}
