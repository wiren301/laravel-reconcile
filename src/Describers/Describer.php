<?php

namespace IonDonos\Reconcile\Describers;

use IonDonos\Reconcile\Core\Shape;
use IonDonos\Reconcile\Core\Snapshot;

interface Describer
{
    public function supports(object|string $subject): bool;

    public function shape(string $class): Shape;

    public function snapshot(object $subject): Snapshot;
}
