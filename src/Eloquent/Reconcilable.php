<?php

namespace IonDonos\Reconcile\Eloquent;

trait Reconcilable
{
    public function reconcile(Reconciliation $r): Reconciliation
    {
        return $r;
    }
}
