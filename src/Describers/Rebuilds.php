<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Core\MergePlan;

interface Rebuilds
{
    /**
     * Builds the kept object with the taken changes applied, through constructors.
     */
    public function rebuild(MergePlan $plan): object;
}
